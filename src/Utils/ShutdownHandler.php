<?php
/**
 * Handles PHP fatal errors on shutdown (timeout, OOM, etc.) for backup jobs.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

use BackupRidge\Core\TaskManager;

/**
 * Shutdown handler for backup execution fatals.
 *
 * When a backup process dies with E_ERROR (e.g. Maximum execution time, Allowed memory size),
 * this handler releases the lock and either schedules an emergency resumption (timeout) or
 * marks the job failed (OOM or other fatal).
 *
 * @since 1.0.0
 */
class ShutdownHandler {

	/**
	 * Handle fatal error from shutdown: timeout schedules resumption; OOM/other mark failed.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null $error           Result of error_get_last() (type, message, file, line).
	 * @param string|null               $job_id          Current job ID (from transient in production).
	 * @param int                       $resumption_count Current resumption count for the job.
	 * @param TaskManager               $task_manager    Task manager instance.
	 * @param LockManager               $lock            Lock manager instance.
	 * @param callable|null             $schedule_callback Optional. Callable( string $job_id, int $next_resumption ) to schedule resumption; if null, uses wp_schedule_single_event.
	 * @return void
	 */
	public static function handle(
		?array $error,
		?string $job_id,
		int $resumption_count,
		TaskManager $task_manager,
		LockManager $lock,
		?callable $schedule_callback = null
	): void {
		if ( null === $error || ! \in_array( (int) ( $error['type'] ?? 0 ), [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
			return;
		}
		if ( ! \is_string( $job_id ) || '' === $job_id ) {
			return;
		}
		$msg = (string) ( $error['message'] ?? '' );

		// Timeout: schedule one emergency resumption, release lock, do NOT mark failed.
		if ( \strpos( $msg, 'Maximum execution time' ) !== false || \strpos( $msg, 'execution time' ) !== false ) {
			if ( null !== $schedule_callback ) {
				$schedule_callback( $job_id, $resumption_count + 1 );
			} elseif ( \function_exists( 'wp_schedule_single_event' ) ) {
				\wp_schedule_single_event( \time() + 30, 'backupridge_backup_resume', [ $job_id, $resumption_count + 1 ] );
			}
			$lock->clear_abort_flag( $job_id );
			$lock->release( $job_id );
			return;
		}

		// OOM: mark failed, release lock, write log summary.
		if ( \strpos( $msg, 'memory' ) !== false || \strpos( $msg, 'exhausted' ) !== false || \strpos( $msg, 'Allowed memory' ) !== false ) {
			$job           = $task_manager->get_job( $job_id );
			$current_phase = is_array( $job ) ? (string) ( $job['current_phase'] ?? '' ) : '';
			$message       = 'upload' === $current_phase
				? \__( 'Backup ran out of memory during upload. Try reducing the maximum archive size (Settings → Archive) so each part fits within the PHP memory limit.', 'backupridge' )
				: \__( 'Backup ran out of memory. Try reducing the file batch size in Settings (Resumption & Reliability) or excluding large files.', 'backupridge' );
			$task_manager->transition_status( $job_id, 'failed', $message );
			$lock->clear_abort_flag( $job_id );
			$lock->release( $job_id );
			$backupridge_base = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $backupridge_base && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir          = \backupridge_get_uploads_basedir();
				$backupridge_base = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$log_dir = ( '' !== $backupridge_base ) ? $backupridge_base . '/logs' : '';
			if ( '' !== $log_dir && \is_dir( $log_dir ) ) {
				$log_manager = new \BackupRidge\Progress\LogManager( $log_dir );
				$snapshot    = \get_option( 'backupridge_status_' . $job_id, [] );
				\BackupRidge\Progress\StatusManager::log_failure_summary_from_snapshot( $log_manager, $job_id, $message, \is_array( $snapshot ) ? $snapshot : [] );
			}
			return;
		}

		// Other fatal: mark failed, release lock.
		$task_manager->transition_status( $job_id, 'failed', $msg );
		$lock->clear_abort_flag( $job_id );
		$lock->release( $job_id );
	}
}
