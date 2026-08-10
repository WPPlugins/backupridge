<?php
/**
 * Tracks lightweight, site-wide backup outcome counters used to gate conversion
 * moments (#311): the number of successful backups and the most recent failure.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class BackupStatsTracker
 *
 * Listens to TaskManager::transition_status()'s `backupridge_backup_status_changed`
 * hook so both conversion-moment gates (offsite-protection card, WP.org review
 * request) can cheaply read a single small option instead of scanning every job
 * record in `wp_options` on every admin page load.
 *
 * @since 1.34.0
 */
class BackupStatsTracker {

	/**
	 * Option key holding the tracked counters.
	 *
	 * @since 1.34.0
	 * @var string
	 */
	public const OPTION_KEY = 'backupridge_backup_stats';

	/**
	 * Register the status-change listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_backup_status_changed', [ self::class, 'handle_status_changed' ], 10, 3 );
	}

	/**
	 * React to a job status transition: bump the success count for a terminal
	 * success, or record the failure time for a terminal failure.
	 *
	 * @since 1.34.0
	 *
	 * @param string $job_id     Job ID (unused; counters are site-wide, not per-job).
	 * @param string $old_status Status before the transition (unused).
	 * @param string $new_status Status after the transition.
	 * @return void
	 */
	public static function handle_status_changed( string $job_id, string $old_status, string $new_status ): void {
		unset( $job_id, $old_status );

		if ( \in_array( $new_status, [ 'complete', 'complete_with_warnings' ], true ) ) {
			$stats                    = self::get_stats();
			$stats['success_count']   = (int) $stats['success_count'] + 1;
			\update_option( self::OPTION_KEY, $stats, false );
			return;
		}

		if ( 'failed' === $new_status ) {
			$stats                     = self::get_stats();
			$stats['last_failure_at']  = \time();
			\update_option( self::OPTION_KEY, $stats, false );
		}
	}

	/**
	 * Get the current tracked counters.
	 *
	 * @since 1.34.0
	 *
	 * @return array{success_count: int, last_failure_at: int} Counters (defaults when unset).
	 */
	public static function get_stats(): array {
		$stats = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $stats ) ) {
			$stats = [];
		}
		return [
			'success_count'   => (int) ( $stats['success_count'] ?? 0 ),
			'last_failure_at' => (int) ( $stats['last_failure_at'] ?? 0 ),
		];
	}
}
