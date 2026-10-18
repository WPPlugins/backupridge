<?php
/**
 * "Site rescued" admin notice (#1013, part of self-healing epic #1009).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\RescueRecordStore;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteRescuedNotice
 *
 * The UX finish for the loopback rollback (#1010) and crash sentinel (#1011)
 * mechanisms: neither can tell the admin what it just did on the request where it
 * happened (the loopback case reloads into whatever page the admin was already on;
 * the sentinel case follows a fatal, where nothing can render). This notice is
 * purely pull-based against {@see RescueRecordStore} instead, so it surfaces on
 * whatever admin page the user next loads.
 *
 * Dismissal is per-record (per user, tracked on the record itself via
 * `dismissed_by_user`), not a single permanent flag like {@see ReviewRequestNotice}:
 * a new rescue after a dismissed one must still show.
 *
 * @since 1.41.0
 */
class SiteRescuedNotice {

	/**
	 * Whether the notice should render for the given user.
	 *
	 * @since 1.41.0
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function should_show( int $user_id ): bool {
		return null !== RescueRecordStore::get_most_recent_undismissed( $user_id );
	}

	/**
	 * Render the notice for the given user's most recent undismissed rescue record.
	 * Caller is responsible for the should_show()/capability/screen checks (see
	 * AdminPage::maybe_show_site_rescued_notice()).
	 *
	 * @since 1.41.0
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function render( int $user_id ): void {
		$record = RescueRecordStore::get_most_recent_undismissed( $user_id );
		if ( null === $record ) {
			return;
		}

		$description = RescueRecordStore::describe( $record );
		$what_broke  = $description['what_broke'];

		$action_message = 'plugin_deactivated' === ( $record['action_taken'] ?? '' )
			? \sprintf(
				/* translators: %s: what broke, e.g. "Akismet 1.0 → 1.1" */
				\__( 'BackupRidge noticed a fatal error after a background update (%s) and deactivated the plugin to keep the site up.', 'backupridge' ),
				$what_broke
			)
			: \sprintf(
				/* translators: %s: what broke, e.g. "Akismet 1.0 → 1.1" */
				\__( 'BackupRidge noticed the site was unreachable after an update (%s) and restored the previous files automatically.', 'backupridge' ),
				$what_broke
			);

		$restore_point_url = \add_query_arg(
			'restore_point',
			\rawurlencode( (string) $record['job_id'] ),
			\admin_url( 'admin.php?page=backupridge-dashboard' )
		) . '#backupridge-restore-points-card';
		NoticeRenderer::render(
			[
				'title'       => \__( 'BackupRidge: your site was rescued after an update', 'backupridge' ),
				'severity'    => 'warning',
				'id'          => 'backupridge-site-rescued-notice',
				'class'       => 'backupridge-site-rescued-notice',
				'attrs'       => [ 'data-job-id' => (string) $record['job_id'] ],
				'details'     => [
					$action_message . ' ' . \__( 'The database was not touched -- only files.', 'backupridge' ),
				],
				'recorded_at' => (int) ( $record['detected_at'] ?? 0 ),
				'actions'     => [
					[
						'label'   => \__( 'Open restore point', 'backupridge' ),
						'url'     => $restore_point_url,
						'primary' => true,
					],
					[
						'label'  => \__( 'Dismiss', 'backupridge' ),
						'button' => true,
						'link'   => true,
						'attrs'  => [ 'data-backupridge-dismiss-rescue' => true ],
					],
				],
			]
		);
	}
}
