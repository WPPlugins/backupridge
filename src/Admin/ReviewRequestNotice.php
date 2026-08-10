<?php
/**
 * WP.org review-request admin notice (#311).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\BackupStatsTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReviewRequestNotice
 *
 * Trigger condition: at least 3 successful backups, at least 14 days since
 * activation, and no failed backup in the last 7 days (never ask right after a
 * failure). Dismissible with "Already did" / "Maybe later" (30-day snooze) /
 * permanent dismiss, tracked per user. WP.org-compliant: no incentive, no
 * gating, a plain link to the review page.
 *
 * @since 1.34.0
 */
class ReviewRequestNotice {

	/**
	 * Minimum successful backups before asking.
	 *
	 * @since 1.34.0
	 * @var int
	 */
	private const MIN_SUCCESSFUL_BACKUPS = 3;

	/**
	 * Minimum days since activation before asking.
	 *
	 * @since 1.34.0
	 * @var int
	 */
	private const MIN_DAYS_SINCE_ACTIVATION = 14;

	/**
	 * Days to stay silent after the most recent failed backup.
	 *
	 * @since 1.34.0
	 * @var int
	 */
	private const DAYS_SINCE_LAST_FAILURE = 7;

	/**
	 * Plain link to the plugin's WP.org review page.
	 *
	 * @since 1.34.0
	 * @var string
	 */
	private const REVIEW_URL = 'https://wordpress.org/support/plugin/backupridge/reviews/?rate=5#new-post';

	/**
	 * Whether the notice should render for the current user.
	 *
	 * Also suppressed while the offsite-protection card is showing, so a user
	 * never sees two conversion nudges at once (#311 acceptance).
	 *
	 * @since 1.34.0
	 *
	 * @return bool
	 */
	public static function should_show(): bool {
		$user_id = \get_current_user_id();
		if ( \get_user_meta( $user_id, 'backupridge_review_request_dismissed', true ) ) {
			return false;
		}
		$snoozed_until = (int) \get_user_meta( $user_id, 'backupridge_review_request_snoozed_until', true );
		if ( $snoozed_until > 0 && \time() < $snoozed_until ) {
			return false;
		}

		$activated_at = (int) \get_option( 'backupridge_activated_at', 0 );
		if ( $activated_at <= 0 || ( \time() - $activated_at ) < self::MIN_DAYS_SINCE_ACTIVATION * \DAY_IN_SECONDS ) {
			return false;
		}

		$stats = BackupStatsTracker::get_stats();
		if ( $stats['success_count'] < self::MIN_SUCCESSFUL_BACKUPS ) {
			return false;
		}
		if ( $stats['last_failure_at'] > 0 && ( \time() - $stats['last_failure_at'] ) < self::DAYS_SINCE_LAST_FAILURE * \DAY_IN_SECONDS ) {
			return false;
		}

		if ( \function_exists( 'backupridge_should_show_offsite_card' ) && \backupridge_should_show_offsite_card() ) {
			return false;
		}

		return true;
	}

	/**
	 * Render the notice. Caller is responsible for the should_show() and
	 * screen/capability checks (see AdminPage::maybe_show_review_request_notice()).
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public static function render(): void {
		?>
		<div class="notice notice-info backupridge-review-request-notice" id="backupridge-review-request-notice">
			<p>
				<?php esc_html_e( 'Glad BackupRidge has been keeping your site safe! A quick review helps other WordPress users find it.', 'backupridge' ); ?>
			</p>
			<p class="backupridge-review-request-notice__actions">
				<a href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Leave a review', 'backupridge' ); ?></a>
				<button type="button" class="button-link" data-backupridge-review-action="already_did"><?php esc_html_e( 'I already did', 'backupridge' ); ?></button>
				<button type="button" class="button-link" data-backupridge-review-action="snooze"><?php esc_html_e( 'Maybe later', 'backupridge' ); ?></button>
				<button type="button" class="button-link" data-backupridge-review-action="dismiss"><?php esc_html_e( 'No thanks', 'backupridge' ); ?></button>
			</p>
		</div>
		<?php
	}
}
