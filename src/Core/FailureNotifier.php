<?php
/**
 * Notifies on job failures declared outside BackupEngine's own process.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class FailureNotifier
 *
 * `TaskManager::transition_status()` fires `backupridge_backup_status_changed` on every
 * transition, including the two failure paths that never went through BackupEngine's own
 * catch block: `Scheduler::run_watchdog()` giving up after `WATCHDOG_MAX_RETRIES` with no
 * progress, and `ShutdownHandler` reacting to an OOM or other fatal PHP error. Neither path
 * previously sent the configured failure email/webhook, so a scheduled backup that the host
 * killed outright — the case `email_on_failure` most exists for — failed silently (#1025).
 *
 * This listener reacts to `* -> failed` on that hook and routes through the same
 * {@see BackupEngine::send_failure_notification()} / {@see BackupEngine::cleanup_temp_files()}
 * logic the engine's own catch block already uses, so every failure path (engine, watchdog,
 * shutdown) agrees on what "notify and clean up a failed job" means.
 *
 * @since 1.37.1
 */
class FailureNotifier {

	/**
	 * Register the status-change listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.37.1
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_backup_status_changed', [ self::class, 'on_status_changed' ], 10, 3 );
	}

	/**
	 * React to a job status transition: on `* -> failed`, send the configured failure
	 * notification and clean up the job's temp directory.
	 *
	 * `$task_manager` and `$mailer` are optional purely so tests can invoke this directly
	 * with test doubles instead of going through the real `do_action()` — `register()`
	 * hooks this with only 3 args, so production calls always get the defaults.
	 *
	 * @since 1.37.1
	 *
	 * @param string           $job_id       Job ID.
	 * @param string           $old_status   Status before the transition (unused).
	 * @param string           $new_status   Status after the transition.
	 * @param TaskManager|null $task_manager Optional task manager override for testing.
	 * @param callable|null    $mailer       Optional mailer override for testing: (string $to, string $subject, string $body): void.
	 * @return void
	 */
	public static function on_status_changed( string $job_id, string $old_status, string $new_status, ?TaskManager $task_manager = null, ?callable $mailer = null ): void {
		unset( $old_status );

		if ( 'failed' !== $new_status || '' === $job_id ) {
			return;
		}

		$task_manager = $task_manager ?? new TaskManager();
		$job          = $task_manager->get_job( $job_id );
		if ( ! \is_array( $job ) || empty( $job ) ) {
			return;
		}

		BackupEngine::send_failure_notification( $job, $mailer );

		try {
			BackupEngine::cleanup_temp_files( $job );
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_temp_cleanup_error', $e->getMessage() );
		}
	}
}
