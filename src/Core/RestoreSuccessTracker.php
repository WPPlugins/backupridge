<?php
/**
 * Tracks the first successful restore or migration-receive on this install, used
 * to gate the second WP.org review-request trigger (#1336).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class RestoreSuccessTracker
 *
 * Listens for `backupridge_restore_completed` (fired only from
 * {@see \BackupRidge\Admin\RestoreAjaxHandler}'s user-initiated restore path --
 * this covers a #783 pre-update-snapshot rollback the user clicked, since that
 * also goes through the AJAX handler) and `backupridge_migration_restore_completed`
 * (fired from {@see \BackupRidge\Migration\MigrationRestoreRunner}). The automatic
 * self-healing rollback (#1010/#1011) drives `RestoreOrchestrator` directly from a
 * hook callback and never fires `backupridge_restore_completed`, so it is
 * deliberately excluded from this trigger per #1336's non-goals.
 *
 * @since 1.44.0
 */
class RestoreSuccessTracker {

	/**
	 * Option key holding the first-success timestamp.
	 *
	 * @since 1.44.0
	 * @var string
	 */
	public const OPTION_KEY = 'backupridge_first_restore_success_at';

	/**
	 * Register the completion listeners (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.44.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_restore_completed', [ self::class, 'record_first_success' ] );
		\add_action( 'backupridge_migration_restore_completed', [ self::class, 'record_first_success' ] );
	}

	/**
	 * Record the first successful restore/migration-receive. A no-op once already
	 * recorded -- add_option() never overwrites an existing value.
	 *
	 * @since 1.44.0
	 *
	 * @return void
	 */
	public static function record_first_success(): void {
		\add_option( self::OPTION_KEY, \time(), '', false );
	}

	/**
	 * Timestamp of the first successful restore/migration-receive, or 0 if none yet.
	 *
	 * @since 1.44.0
	 *
	 * @return int
	 */
	public static function get_first_success_at(): int {
		return (int) \get_option( self::OPTION_KEY, 0 );
	}
}
