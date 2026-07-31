<?php
/**
 * Update guard - defers BackupRidge's own plugin update while a backup job is active.
 *
 * @package BackupRidge
 * @since 1.30.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Defers auto-updating BackupRidge while a backup job is in flight, and warns on the
 * Plugins screen if an admin tries to update manually while one is running (#523).
 *
 * A resumption slice deserializes checkpoints, scan caches, archive-part state, and
 * estimator options written by whatever code is currently loaded. If the plugin itself
 * gets swapped out mid-job (observed in the field: auto-update firing mid-flight on a
 * 20-hour job, epic #516), the next resumption slice reads that state back with
 * different code than wrote it, with no guarantee the schemas still line up.
 *
 * Only the automatic-update path is actually blocked here. `auto_update_plugin` is the
 * filter `WP_Automatic_Updater::should_update()` consults *before* it ever invokes the
 * upgrader for a given plugin (see wp-admin/includes/class-wp-automatic-updater.php) —
 * unattended updates never touch a running job's files if we simply return false from
 * this filter for our own plugin, and there is no separate `upgrader_pre_install` path
 * to also guard for the automatic case, since the upgrade is never started at all.
 * Manual updates (an admin clicking "Update Now" on the Plugins screen) are a different
 * situation: a human is present, so item 4 below only warns rather than blocking.
 *
 * WP.org policy note: Plugin Check's `plugin_updater` check (code
 * `update_modification_detected`) flags any use of `auto_update_plugin` as
 * "detected code which may be altering WordPress update routines" (see
 * https://developer.wordpress.org/plugins/wordpress-org/common-issues/#update-checker).
 * That guideline targets plugins that replace WP.org as the update source (an external
 * outright). This does none of that: WP.org remains the only source BackupRidge is ever
 * updated from, the filter only ever *delays* an update WP.org already offers, and the
 * delay is capped (get_defer_max_hours()) and self-clears the moment no job is active.
 * A consciously-accepted finding — see WPORG_SUBMISSION_CHECKLIST.md §9.
 *
 * Retry strategy: no dedicated retry hook is registered. `auto_update_plugin` is
 * re-evaluated by WordPress on every automatic-update cron pass (twice daily by
 * default), and `should_defer_update()` always reflects live job state, so once the job
 * that caused the defer reaches a terminal state, the very next automatic-update check
 * updates the plugin normally. This was chosen over scheduling a dedicated "retry now"
 * cron event because it needs no extra state, cannot itself drift out of sync with the
 * job, and the existing twice-daily cadence is what already governs every other
 * plugin's auto-update timing on this site.
 *
 * @since 1.30.0
 */
class UpdateGuard {

	/**
	 * Option name storing the Unix timestamp when the current deferral episode began.
	 *
	 * Cleared as soon as no backup job is active, so a later, unrelated job starts a
	 * fresh cap window rather than inheriting one left over from a previous deferral.
	 *
	 * @since 1.30.0
	 */
	public const DEFER_STARTED_OPTION = 'backupridge_update_defer_started_at';

	/**
	 * Register the update-lifecycle hooks. Called once from Plugin::init().
	 *
	 * `auto_update_plugin` must be registered unconditionally (it fires from WP-Cron,
	 * not just wp-admin); the plugin-row warning is admin-UI-only but harmless to
	 * register unconditionally too, since WordPress only ever fires it while rendering
	 * that specific plugin's row on the Plugins screen.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'auto_update_plugin', [ self::class, 'filter_auto_update_plugin' ], 10, 2 );
		\add_action( 'in_plugin_update_message-' . self::get_plugin_basename(), [ self::class, 'render_update_message_warning' ] );
	}

	/**
	 * `auto_update_plugin` filter callback: defer BackupRidge's own auto-update while a
	 * backup job is active (and the deferral cap has not been exceeded).
	 *
	 * @since 1.30.0
	 *
	 * @param bool|null $update Whether to auto-update the plugin (or null: use default policy).
	 * @param object    $item   Plugin update data; ->plugin is the plugin's basename.
	 * @return bool|null Unmodified $update, or false to defer.
	 */
	public static function filter_auto_update_plugin( $update, $item ) {
		if ( ! \is_object( $item ) || empty( $item->plugin ) ) {
			return $update;
		}
		if ( self::get_plugin_basename() !== $item->plugin ) {
			return $update;
		}
		if ( self::should_defer_update() ) {
			return false;
		}
		return $update;
	}

	/**
	 * Whether BackupRidge's own update should currently be deferred.
	 *
	 * Deferral is capped at {@see get_defer_max_hours()} from when a job was first seen
	 * active during a check, so a multi-day grinding job cannot pin a vulnerable version
	 * in place indefinitely (#523/#516).
	 *
	 * @since 1.30.0
	 *
	 * @return bool True if the update should be deferred right now.
	 */
	public static function should_defer_update(): bool {
		if ( ! self::has_active_job() ) {
			if ( false !== \get_option( self::DEFER_STARTED_OPTION, false ) ) {
				\delete_option( self::DEFER_STARTED_OPTION );
			}
			return false;
		}

		$started = (int) \get_option( self::DEFER_STARTED_OPTION, 0 );
		if ( $started <= 0 ) {
			$started = \time();
			\update_option( self::DEFER_STARTED_OPTION, $started, false );
		}

		$max_hours     = self::get_defer_max_hours();
		$elapsed_hours = ( \time() - $started ) / \HOUR_IN_SECONDS;
		if ( $elapsed_hours >= $max_hours ) {
			// Cap exceeded: stop deferring even though the job is still running, so a
			// security fix cannot be pinned out indefinitely by one long-running job.
			return false;
		}

		return true;
	}

	/**
	 * Maximum hours an update may be deferred for, regardless of whether a job is still
	 * active. Filterable so an admin who genuinely runs multi-day jobs can extend it.
	 *
	 * @since 1.30.0
	 *
	 * @return int Cap in hours (default 24).
	 */
	public static function get_defer_max_hours(): int {
		return (int) \apply_filters( 'backupridge_update_defer_max_hours', 24 );
	}

	/**
	 * Whether any backup job is currently pending/running.
	 *
	 * Uses {@see TaskManager::get_active_jobs_updated_within()} (the same "is a backup
	 * active right now" query {@see Scheduler} already uses for overlap detection)
	 * rather than {@see \BackupRidge\Utils\LockManager} directly: LockManager's API is
	 * keyed by a job_id the caller already knows, with no way to enumerate "any job
	 * currently locked" — and a job's lock is only held for the duration of a single
	 * resumption slice, not the (potentially 15+ minute) idle gap between slices, so
	 * checking the lock alone would miss most of a long job's actual lifetime. The
	 * window is generous (default 1 hour) relative to the largest normal resume
	 * interval (900s) so a job that is merely between slices still counts as active.
	 *
	 * @since 1.30.0
	 *
	 * @return bool True if a pending/running job was updated within the window.
	 */
	private static function has_active_job(): bool {
		$task_manager = new TaskManager();
		$window       = (int) \apply_filters( 'backupridge_update_defer_active_job_window', \HOUR_IN_SECONDS );
		$active       = $task_manager->get_active_jobs_updated_within( $window );
		return ! empty( $active );
	}

	/**
	 * `in_plugin_update_message-{$plugin}` callback: warn (not block) when an admin is
	 * looking at a manual update for BackupRidge while a job is active.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public static function render_update_message_warning(): void {
		if ( ! self::has_active_job() ) {
			return;
		}
		echo '<br><strong>' . \esc_html__( 'BackupRidge:', 'backupridge' ) . '</strong> ' .
			\esc_html__( 'A backup job is currently running. Updating now may interrupt it; consider waiting until it finishes.', 'backupridge' );
	}

	/**
	 * The plugin's basename (e.g. "backupridge/backupridge.php"), as used by the
	 * `plugin` property on auto-update items and by the `in_plugin_update_message-*`
	 * hook suffix.
	 *
	 * @since 1.30.0
	 *
	 * @return string
	 */
	private static function get_plugin_basename(): string {
		if ( \defined( 'BACKUPRIDGE_PLUGIN_FILE' ) && \function_exists( 'plugin_basename' ) ) {
			return \plugin_basename( \BACKUPRIDGE_PLUGIN_FILE );
		}
		return 'backupridge/backupridge.php';
	}
}
