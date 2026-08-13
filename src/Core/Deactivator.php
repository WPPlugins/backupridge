<?php
/**
 * Plugin deactivation: clear cron events and optional cleanup.
 *
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class Deactivator
 *
 * @since 1.0.0
 */
class Deactivator {

	/**
	 * Plugin cron hooks to clear on deactivation.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private const CRON_HOOKS = [
		'backupridge_main_backup',
		'backupridge_backup_resume',
		'backupridge_backup_monitor',
		'backupridge_backup_watchdog',
		'backupridge_cleanup',
		'backupridge_health_check',
		'backupridge_scheduled_backup',
		FoundingOfferFlagChecker::CRON_HOOK,
	];

	/**
	 * Run deactivation: clear all plugin cron events.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function run(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			\wp_clear_scheduled_hook( $hook );
		}
	}
}
