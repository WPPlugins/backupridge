<?php
/**
 * Kill-resilient driver for the post-completion tail.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

use BackupRidge\Progress\StatusManager;
use BackupRidge\Storage\LegacyStorageDetector;
use BackupRidge\Storage\RetentionPassRunner;
use BackupRidge\Storage\StorageManager;

/**
 * Drives the three post-completion steps -- {@see Scheduler::cleanup_old_backups()},
 * {@see Scheduler::maybe_cleanup_pre_update_snapshots()}, and
 * {@see RetentionPassRunner::start()} -- behind a persisted checkpoint and a WP-Cron watchdog,
 * mirroring RetentionPassRunner's own mechanism (#1146) one layer further out (#1241).
 *
 * Why this exists: RetentionPassRunner is only kill-survivable from its own start() call
 * onward. #1192 reordered `cleanup_old_backups()` ahead of that call so local job pruning no
 * longer depended on the remote pass ever finishing, but that placed a step with no
 * kill-protection of its own in front of the one step that had any -- and
 * `cleanup_old_backups()` -> `delete_job_with_files()` deletes a pruned job's remote archive
 * copies inline, across every configured provider, before removing its record (#409 item 4):
 * on a kill-prone host this is easily hundreds of provider API calls in a tail slice that is
 * already at max resumption attempts (#680 runs 45-58 field data). A kill landing there left
 * no state and no watchdog, so `RetentionPassRunner::start()` was never reached and the failure
 * was indistinguishable from an idle run -- systematic on the field host, not merely possible.
 *
 * Mechanism: {@see start()} persists a state option (job ID + heartbeat) and arms a watchdog
 * cron event before doing anything else, then runs the three steps in order, updating the
 * heartbeat between each. A destination-level retry inside `cleanup_old_backups()` is safe by
 * construction -- {@see StorageManager::delete_remote_archives_for_stem()} lists a provider's
 * files fresh on every call and only deletes what still matches, so re-running it after a
 * partial kill finds fewer (or no) matching files rather than erroring on ones already gone.
 * On a healthy host the tail drains inline, the state option is deleted, and the watchdog is
 * unscheduled -- zero behavior change beyond a few option writes. If the process is killed
 * mid-tail, the watchdog fires {@see resume()}, which re-enters and restarts the tail from
 * `cleanup_old_backups()` -- rescheduling itself first, so a second kill still leaves a live
 * watchdog.
 *
 * @since 1.43.0
 */
class PostCompletionTailRunner {

	/**
	 * Cron hook fired by the watchdog to re-enter an unfinished tail.
	 *
	 * @var string
	 */
	public const RESUME_HOOK = 'backupridge_post_completion_tail_resume';

	/**
	 * Option name prefix for per-job tail state ("{prefix}{job_id}").
	 *
	 * @var string
	 */
	public const OPTION_PREFIX = 'backupridge_post_completion_tail_';

	/**
	 * Seconds between watchdog checks. Matches RetentionPassRunner::WATCHDOG_DELAY so the two
	 * layers share one cadence.
	 *
	 * @var int
	 */
	public const WATCHDOG_DELAY = 120;

	/**
	 * Seconds after the last heartbeat before the tail is presumed dead and re-entered.
	 * Matches RetentionPassRunner::STALE_AFTER -- generous on purpose given the same field
	 * evidence of multi-minute single-provider operations.
	 *
	 * @var int
	 */
	public const STALE_AFTER = 600;

	/**
	 * Scheduler instance (owns cleanup_old_backups()/maybe_cleanup_pre_update_snapshots()).
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Storage manager, handed to the RetentionPassRunner step.
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage;

	/**
	 * Status manager (job log writes).
	 *
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Task manager, used to reload the job on a watchdog re-entry.
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Constructor.
	 *
	 * @param Scheduler      $scheduler    Scheduler instance.
	 * @param StorageManager $storage      Storage manager.
	 * @param StatusManager  $status       Status manager for job-log writes.
	 * @param TaskManager    $task_manager Task manager, for reloading the job on resume.
	 */
	public function __construct( Scheduler $scheduler, StorageManager $storage, StatusManager $status, TaskManager $task_manager ) {
		$this->scheduler    = $scheduler;
		$this->storage      = $storage;
		$this->status       = $status;
		$this->task_manager = $task_manager;
	}

	/**
	 * Build a runner with minimally wired dependencies for cron re-entry, where no engine
	 * instance exists. Mirrors {@see RetentionPassRunner::create_minimal()}'s wiring.
	 *
	 * @since 1.43.0
	 *
	 * @return self|null Runner, or null when a dependency cannot be wired up.
	 */
	public static function create_minimal(): ?self {
		$scheduler = Plugin::get_scheduler();
		if ( null === $scheduler ) {
			return null;
		}
		$storage = StorageManager::create_minimal();
		if ( null === $storage ) {
			return null;
		}
		try {
			$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir         = \backupridge_get_uploads_basedir();
				$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$log_manager = new \BackupRidge\Progress\LogManager( $backupridge_dir . '/logs' );
			$status      = new StatusManager( $log_manager );
		} catch ( \Exception $e ) {
			return null;
		}
		return new self( $scheduler, $storage, $status, new TaskManager() );
	}

	/**
	 * Start the post-completion tail for a just-completed job.
	 *
	 * Persists the tail state and arms the watchdog before running anything, so a kill at any
	 * later point leaves a resumable record behind.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $job Completed job data.
	 * @return void
	 */
	public function start( array $job ): void {
		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id ) {
			return;
		}

		$this->arm( $job_id );
		$this->status->log( $job_id, 'info', 'Retention cleanup: starting' );
		$this->process( $job );
	}

	/**
	 * Watchdog re-entry (callback for {@see self::RESUME_HOOK}).
	 *
	 * No state option means the tail already drained cleanly -- nothing to do. A fresh
	 * heartbeat means it may still be alive in another request, so only re-arm the watchdog; a
	 * stale one means the process died mid-tail, so re-enter and restart it.
	 *
	 * @since 1.43.0
	 *
	 * @param string $job_id Job ID the tail belongs to.
	 * @return void
	 */
	public function resume( string $job_id ): void {
		$state = \get_option( self::OPTION_PREFIX . $job_id, null );
		if ( ! \is_array( $state ) ) {
			return;
		}

		if ( ( \time() - (int) ( $state['heartbeat'] ?? 0 ) ) < self::STALE_AFTER ) {
			\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );
			return;
		}

		// Re-arm before processing: if this re-entry is killed too, the watchdog survives it.
		\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );

		$job = $this->task_manager->get_job( $job_id );
		if ( null === $job ) {
			// The job record is gone (e.g. later pruned by its own cleanup pass) -- nothing
			// left to resume the tail for.
			\delete_option( self::OPTION_PREFIX . $job_id );
			\wp_clear_scheduled_hook( self::RESUME_HOOK, [ $job_id ] );
			return;
		}

		$this->status->log( $job_id, 'info', 'Retention cleanup: resuming after a possible interruption' );
		$this->process( $job );
	}

	/**
	 * Persist tail state and arm the watchdog.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function arm( string $job_id ): void {
		\update_option(
			self::OPTION_PREFIX . $job_id,
			[
				'job_id'     => $job_id,
				'created_at' => \time(),
				'heartbeat'  => \time(),
			],
			false
		);
		\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );
	}

	/**
	 * Refresh the persisted heartbeat, if the tail state still exists.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function heartbeat( string $job_id ): void {
		$option_name = self::OPTION_PREFIX . $job_id;
		$state       = \get_option( $option_name, null );
		if ( ! \is_array( $state ) ) {
			return;
		}
		$state['heartbeat'] = \time();
		\update_option( $option_name, $state, false );
	}

	/**
	 * Run the three tail steps in order, then clear tail state.
	 *
	 * Each step keeps its own try/catch (#1241 original fix): a throw from one step must not
	 * skip the others, and is written directly to the job's own log rather than relying solely
	 * on the `backupridge_retention_error` action, which has no listener attached until
	 * RetentionPassRunner::process() runs.
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function process( array $job ): void {
		$job_id = (string) ( $job['id'] ?? '' );

		// Record retention reports one summary per pool; write it to this job's log (#1558).
		// Attached for this step only, so the daily cron's passes never land in a job's log.
		$summary_listener = function ( string $scope, array $summary ) use ( $job_id ): void {
			$this->log_records_pass_summary( $job_id, $scope, $summary );
		};
		\add_action( 'backupridge_retention_records_pass_summary', $summary_listener, 10, 2 );

		try {
			$this->scheduler->cleanup_old_backups(
				function () use ( $job_id ): void {
					$this->heartbeat( $job_id );
				}
			);
		} catch ( \Throwable $e ) {
			$this->log_tail_error( $job_id, 'cleanup_old_backups', $e );
		} finally {
			\remove_action( 'backupridge_retention_records_pass_summary', $summary_listener, 10 );
		}

		// Old pre-1.23.13 backups the daily scan found: retention cannot see them, so say so
		// where the user reads about retention (#1558). Reads the stored scan; never scans here.
		$legacy_line = LegacyStorageDetector::describe_for_log();
		if ( null !== $legacy_line ) {
			$this->status->log( $job_id, 'info', $legacy_line );
		}

		$this->heartbeat( $job_id );

		try {
			$this->scheduler->maybe_cleanup_pre_update_snapshots( $job );
		} catch ( \Throwable $e ) {
			$this->log_tail_error( $job_id, 'maybe_cleanup_pre_update_snapshots', $e );
		}

		$this->heartbeat( $job_id );

		try {
			( new RetentionPassRunner( $this->storage, $this->status ) )->start( $job );
		} catch ( \Throwable $e ) {
			$this->log_tail_error( $job_id, 'RetentionPassRunner::start', $e );
		}

		\delete_option( self::OPTION_PREFIX . $job_id );
		\wp_clear_scheduled_hook( self::RESUME_HOOK, [ $job_id ] );
	}

	/**
	 * Write one record-retention pool's summary to the job log.
	 *
	 * and stays quiet for an empty pool. A pass that deleted fewer than it planned (a remote
	 * delete was deferred, or a record would not go) is a warning.
	 *
	 * @param string               $job_id  Job ID.
	 * @param string               $scope   '' for backups without a schedule, else the schedule id.
	 * @param array<string, mixed> $summary Counts from Scheduler (runs, due, protected, planned, deleted, deferred, dry_run; fallback and spec for a pool on the global policy).
	 * @return void
	 */
	private function log_records_pass_summary( string $job_id, string $scope, array $summary ): void {
		$runs = (int) ( $summary['runs'] ?? 0 );
		if ( $runs <= 0 ) {
			return;
		}
		$planned = (int) ( $summary['planned'] ?? 0 );
		$deleted = (int) ( $summary['deleted'] ?? 0 );
		$dry_run = ! empty( $summary['dry_run'] );

		$outcome = $dry_run
			? \sprintf( 'dry run, deleted nothing (%d planned)', $planned )
			: \sprintf( 'deleted %d of %d planned', $deleted, $planned );

		// Scheduled backups pruned with the unscheduled ones on the global policy because
		// advanced scheduling is off (since 1.50.1): the line says so, with the policy.
		$fallback = '';
		if ( ! empty( $summary['fallback'] ) && \is_array( $summary['spec'] ?? null ) ) {
			$spec     = $summary['spec'];
			$count    = ScheduleRetentionFallback::plain_count( $spec );
			$fallback = \sprintf(
				'advanced scheduling is not active, so the general retention setting applied (%s): ',
				null !== $count
					? \sprintf( 'keep %d', $count )
					: \sprintf(
						'last %d, daily %d, weekly %d, monthly %d, yearly %d',
						(int) ( $spec['last'] ?? 0 ),
						(int) ( $spec['daily'] ?? 0 ),
						(int) ( $spec['weekly'] ?? 0 ),
						(int) ( $spec['monthly'] ?? 0 ),
						(int) ( $spec['yearly'] ?? 0 )
					)
			);
		}

		$this->status->log(
			$job_id,
			! $dry_run && $deleted < $planned ? 'warning' : 'info',
			\sprintf(
				'Retention (%s): %s%d backup(s), %d past the retention policy; %s, %d kept as protected, %d deferred to the next pass',
				'' === $scope ? ( '' !== $fallback ? 'all backups' : 'backups without a schedule' ) : 'schedule ' . $scope,
				$fallback,
				$runs,
				(int) ( $summary['due'] ?? 0 ),
				$outcome,
				(int) ( $summary['protected'] ?? 0 ),
				(int) ( $summary['deferred'] ?? 0 )
			)
		);
	}

	/**
	 * Write a tail step's exception to the job's own log and fire the admin-notice action.
	 *
	 * @param string     $job_id Job ID.
	 * @param string     $step   Step name for the log message.
	 * @param \Throwable $e      Caught exception.
	 * @return void
	 */
	private function log_tail_error( string $job_id, string $step, \Throwable $e ): void {
		$this->status->log(
			$job_id,
			'error',
			\sprintf( 'Post-completion %s failed: %s', $step, $e->getMessage() )
		);
		\do_action( 'backupridge_retention_error', $e->getMessage() );
	}
}
