<?php
/**
 * WP.org review-request admin notice (#311).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\BackupStatsTracker;
use BackupRidge\Core\RestoreSuccessTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReviewRequestNotice
 *
 * Two independent trigger conditions, either of which is sufficient:
 *
 * - Backup history (original, #311): at least 3 successful backups, at least 14
 *   days since activation, and no failed backup in the last 7 days (never ask
 *   right after a failure).
 * - Restore success (#1336): the first successful restore or migration-receive
 *   on this install, once at least {@see MIN_MINUTES_AFTER_RESTORE} have passed
 *   so the notice never interrupts a post-restore check on the same visit.
 *
 * Both triggers share the same dismissal state, so the notice never shows twice
 * for the same user regardless of which condition fired it. Dismissible with
 * "Already did" / "Maybe later" (30-day snooze) / permanent dismiss, tracked per
 * user. WP.org-compliant: no incentive, no gating, a plain link to the review
 * page.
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
	 * Minutes to wait after the first successful restore/migration-receive before
	 * the restore trigger can fire, so the notice always lands on a later visit
	 * rather than interrupting the immediate post-restore check (#1336).
	 *
	 * @since 1.44.0
	 * @var int
	 */
	private const MIN_MINUTES_AFTER_RESTORE = 15;

	/**
	 * Plain link to the plugin's WP.org review page.
	 *
	 * No `?rate=` preselect: the form opens with no star chosen, matching the
	 * post-purchase email ask and WP.org's guidance against pressured reviews
	 * (#1347). `#new-post` still focuses the form.
	 *
	 * @since 1.34.0
	 * @var string
	 */
	private const REVIEW_URL = 'https://wordpress.org/support/plugin/backupridge/reviews/#new-post';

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
		return null !== self::evaluate_trigger();
	}

	/**
	 * Determine which trigger (if any) currently justifies showing the notice.
	 *
	 * @since 1.44.0
	 *
	 * @return string|null 'restore', 'backup_history', or null if neither applies.
	 */
	private static function evaluate_trigger(): ?string {
		$user_id = \get_current_user_id();
		if ( \get_user_meta( $user_id, 'backupridge_review_request_dismissed', true ) ) {
			return null;
		}
		$snoozed_until = (int) \get_user_meta( $user_id, 'backupridge_review_request_snoozed_until', true );
		if ( $snoozed_until > 0 && \time() < $snoozed_until ) {
			return null;
		}

		if ( \function_exists( 'backupridge_should_show_offsite_card' ) && \backupridge_should_show_offsite_card() ) {
			return null;
		}

		if ( self::restore_trigger_active() ) {
			return 'restore';
		}
		if ( self::backup_history_trigger_active() ) {
			return 'backup_history';
		}
		return null;
	}

	/**
	 * The #1336 trigger: a first successful restore/migration-receive at least
	 * {@see MIN_MINUTES_AFTER_RESTORE} minutes in the past.
	 *
	 * @since 1.44.0
	 *
	 * @return bool
	 */
	private static function restore_trigger_active(): bool {
		$completed_at = RestoreSuccessTracker::get_first_success_at();
		if ( $completed_at <= 0 ) {
			return false;
		}
		return ( \time() - $completed_at ) >= self::MIN_MINUTES_AFTER_RESTORE * \MINUTE_IN_SECONDS;
	}

	/**
	 * The original #311 trigger: enough successful backup history with no recent
	 * failure.
	 *
	 * @since 1.44.0
	 *
	 * @return bool
	 */
	private static function backup_history_trigger_active(): bool {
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
		$message = 'restore' === self::evaluate_trigger()
			? \__( 'Your restore just completed! A quick review helps other WordPress users trust BackupRidge with theirs.', 'backupridge' )
			: \__( 'Glad BackupRidge has been keeping your site safe! A quick review helps other WordPress users find it.', 'backupridge' );
		NoticeRenderer::render(
			[
				'title'    => \__( 'Enjoying BackupRidge? A quick review helps', 'backupridge' ),
				'severity' => 'info',
				'id'       => 'backupridge-review-request-notice',
				'class'    => 'backupridge-review-request-notice',
				'details'  => $message,
				'actions'  => [
					[
						'label'   => \__( 'Leave a review', 'backupridge' ),
						'url'     => self::REVIEW_URL,
						'primary' => true,
						'attrs'   => [
							'target' => '_blank',
							'rel'    => 'noopener noreferrer',
						],
					],
					[
						'label'  => \__( 'I already did', 'backupridge' ),
						'button' => true,
						'link'   => true,
						'attrs'  => [ 'data-backupridge-review-action' => 'already_did' ],
					],
					[
						'label'  => \__( 'Maybe later', 'backupridge' ),
						'button' => true,
						'link'   => true,
						'attrs'  => [ 'data-backupridge-review-action' => 'snooze' ],
					],
					[
						'label'  => \__( 'No thanks', 'backupridge' ),
						'button' => true,
						'link'   => true,
						'attrs'  => [ 'data-backupridge-review-action' => 'dismiss' ],
					],
				],
			]
		);
	}
}
