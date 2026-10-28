<?php
/**
 * Stale active-job reaper
 *
 * @package BackupRidge
 * @since 1.47.0
 */

namespace BackupRidge\Core;

use BackupRidge\Progress\LogManager;
use BackupRidge\Utils\LockManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class StaleJobReaper
 *
 * Retires a `running`/`pending` job record that no process is working on any more, so it
 * every Backup Now into "queued" forever (#1377): drain_queue() only runs on a transition to a
 * terminal status, and nothing else ever moved a dead `pending` job.
 *
 * A job is stale only when, for longer than the threshold, nothing shows a worker on it: no
 * lock touch, no temp-dir write, no job-record update, no resume event and no finalize marker
 * (the same liveness signals Scheduler::run_watchdog() trusts). The job is aborted through the
 * same transition the Stop button uses, so it never counts toward the queue's
 * consecutive-failure circuit breaker.
 *
 * @since 1.47.0
 */
class StaleJobReaper {

	/**
	 * Floor for the idle threshold, in seconds. The `stale_job_threshold` setting can be as
	 * low as 60 in some presets; a job is never retired faster than the lock staleness window.
	 *
	 * @var int
	 */
	public const MIN_THRESHOLD = 300;

	/**
	 * Default idle threshold, in seconds (matches SettingsManager's stale_job_threshold).
	 *
	 * @var int
	 */
	public const DEFAULT_THRESHOLD = 900;

	/**
	 * Task manager.
	 *
	 * @var TaskManager
	 */
	private $task_manager;

	/**
	 * Lock manager.
	 *
	 * @var LockManager
	 */
	private $lock_manager;

	/**
	 * Log manager (optional; writes the reason to the job's own log).
	 *
	 * @var LogManager|null
	 */
	private $log_manager;

	/**
	 * Constructor.
	 *
	 * @param TaskManager     $task_manager Task manager.
	 * @param LockManager     $lock_manager Lock manager.
	 * @param LogManager|null $log_manager  Log manager.
	 */
	public function __construct( TaskManager $task_manager, LockManager $lock_manager, ?LogManager $log_manager = null ) {
		$this->task_manager = $task_manager;
		$this->lock_manager = $lock_manager;
		$this->log_manager  = $log_manager;
	}

	/**
	 * Whether a job record is a stale active job (pure decision, no WordPress calls).
	 *
	 * @param array<string, mixed> $job           Job record.
	 * @param int                  $now           Current Unix time.
	 * @param int                  $threshold     Idle threshold in seconds.
	 * @param int                  $last_activity Latest activity timestamp (see last_activity()).
	 * @param bool                 $alive         Live-worker evidence: a fresh lock or recent temp-dir writes.
	 * @return bool
	 */
	public static function is_stale( array $job, int $now, int $threshold, int $last_activity, bool $alive ): bool {
		if ( ! \in_array( $job['status'] ?? '', [ 'running', 'pending' ], true ) ) {
			return false;
		}
		if ( $alive ) {
			return false;
		}

		return ( $now - $last_activity ) > $threshold;
	}

	/**
	 * Latest activity timestamp of a job: its record update, a scheduled resume event (a future
	 * event counts as activity still to come), or the archive-finalize marker (#278).
	 *
	 * @param array<string, mixed> $job           Job record.
	 * @param int|null             $resume_at     Latest resume event timestamp, if any.
	 * @param int                  $finalizing_at Finalize marker timestamp, 0 when absent.
	 * @return int
	 */
	public static function last_activity( array $job, ?int $resume_at, int $finalizing_at ): int {
		return \max( (int) ( $job['updated_at'] ?? $job['created_at'] ?? 0 ), (int) $resume_at, $finalizing_at );
	}

	/**
	 * Idle threshold from plugin settings, floored at MIN_THRESHOLD.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return int
	 */
	public static function threshold_from_settings( array $settings ): int {
		$value = (int) ( $settings['stale_job_threshold'] ?? self::DEFAULT_THRESHOLD );

		return \max( self::MIN_THRESHOLD, $value );
	}

	/**
	 * Abort the job if it is stale.
	 *
	 * @param array<string, mixed> $job Job record.
	 * @return bool True when the job was aborted.
	 */
	public function reap_if_stale( array $job ): bool {
		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id || ! \in_array( $job['status'] ?? '', [ 'running', 'pending' ], true ) ) {
			return false;
		}

		$settings  = \get_option( 'backupridge_settings', [] );
		$threshold = self::threshold_from_settings( \is_array( $settings ) ? $settings : [] );
		$now       = \time();

		$last_activity = self::last_activity(
			$job,
			Scheduler::latest_resume_event_time( $job_id ),
			(int) \get_option( 'backupridge_finalizing_' . $job_id, 0 )
		);
		$alive         = $this->lock_manager->is_lock_active( $job_id, $threshold )
			|| Scheduler::archive_temp_dir_recently_written( (string) ( $job['temp_dir'] ?? '' ), $threshold );

		if ( ! self::is_stale( $job, $now, $threshold, $last_activity, $alive ) ) {
			return false;
		}

		$idle_minutes = (int) \max( 1, \round( ( $now - $last_activity ) / 60 ) );
		$message      = \sprintf(
			/* translators: %d: minutes without activity. */
			\_n(
				'Stopped automatically: this backup showed no activity for %d minute and was blocking new backups.',
				'Stopped automatically: this backup showed no activity for %d minutes and was blocking new backups.',
				$idle_minutes,
				'backupridge'
			),
			$idle_minutes
		);

		try {
			$this->task_manager->transition_status( $job_id, 'aborted', $message );
		} catch ( \RuntimeException $e ) {
			// Status moved under us (the job finished or was stopped meanwhile) — nothing to reap.
			return false;
		}

		// transition_status() keeps a message only for `failed`; store it so the status view says why.
		$this->task_manager->update_job( $job_id, [ 'error_message' => $message ] );
		Scheduler::clear_all_resume_events( $job_id );
		if ( null !== $this->log_manager ) {
			$this->log_manager->log( $job_id, 'warning', $message );
		}

		return true;
	}
}
