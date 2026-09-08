<?php
/**
 * Plugin activation: reconcile cron state against persisted settings.
 *
 *
 * @package BackupRidge
 * @since 1.44.3
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class Activator
 *
 * @since 1.44.3
 */
class Activator {

	/**
	 * Run activation: reconcile cron events against the already-persisted backupridge_settings.
	 *
	 * Deactivator::run() unconditionally clears every plugin cron event on deactivation, and
	 * nothing re-arms them on activation -- so a schedule that was active before a deactivate/
	 * slug/file) never runs again until the user happens to re-save Settings (#1395). The two
	 * in-cron self-heal paths (Scheduler::execute_backup(), Scheduler::health_check()) can't
	 * help either -- they only run from inside the very events that were just cleared.
	 *
	 * Reuses Scheduler::save_schedule() -- the same method the Settings-save AJAX handler
	 * calls -- so activation gets identical self-heal behaviour to the known "toggle schedule
	 * off+save, on+save" workaround, automatically and with no admin-visible gap.
	 *
	 * @since 1.44.3
	 *
	 * @param Scheduler|null            $scheduler Scheduler to reconcile; defaults to Plugin::get_scheduler().
	 * @param array<string, mixed>|null $settings  Settings to reconcile cron against; defaults to the persisted
	 *                                              backupridge_settings merged over SettingsManager::get_defaults().
	 * @return void
	 */
	public static function run( ?Scheduler $scheduler = null, ?array $settings = null ): void {
		$scheduler = $scheduler ?? Plugin::get_scheduler();
		if ( ! $scheduler ) {
			return;
		}

		$settings ??= \array_merge(
			\BackupRidge\Admin\SettingsManager::get_defaults(),
			(array) \get_option( 'backupridge_settings', [] )
		);

		$scheduler->save_schedule( $settings );
	}
}
