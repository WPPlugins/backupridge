<?php
/**
 * Parallel upload worker: uploads one destination in its own request.
 *
 * Dispatched by {@see ParallelUploadCoordinator} (#272). A worker owns exactly one destination of
 * one job: it takes that destination's lock, uploads the job's archives through the ordinary
 * sequential upload path (so retries, checkpoints and per-part accounting behave exactly as they
 * do without parallelism), and records its outcome in its own option for the coordinator to read.
 *
 * What a worker deliberately does *not* do:
 * - touch the job record (that belongs to the coordinating BackupEngine request),
 * - write the job status option (its StatusManager is muted; it only appends to the job log),
 * - call ResumptionManager::schedule_resumption() (that would start a second engine on the job).
 *   When its slice is spent it re-dispatches *itself* and the next worker request continues from
 *   the checkpoint.
 *
 * @package BackupRidge
 * @since   1.33.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Core\TaskManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\DurationFormatter;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\Security;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class UploadWorker
 *
 * Runs one destination's upload inside a background request.
 *
 * @since 1.33.0
 */
class UploadWorker {

	/**
	 * Minimum seconds between heartbeat writes.
	 *
	 * @since 1.33.0
	 */
	private const HEARTBEAT_INTERVAL = 10;

	/**
	 * Overlap window for the per-destination lock, in seconds.
	 *
	 * @since 1.33.0
	 */
	private const LOCK_OVERLAP_WINDOW = 30;

	/**
	 * Task manager.
	 *
	 * @since 1.33.0
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Storage manager used for the destination upload.
	 *
	 * @since 1.33.0
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Chunked uploader (its yield handler is installed per run).
	 *
	 * @since 1.33.0
	 * @var ChunkedUploader
	 */
	private ChunkedUploader $uploader;

	/**
	 * Status manager (muted: job log only).
	 *
	 * @since 1.33.0
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Lock manager (per-destination worker lock, job abort flag).
	 *
	 * @since 1.33.0
	 * @var LockManager
	 */
	private LockManager $lock;

	/**
	 * Resumption manager governing this worker's slice budget.
	 *
	 * @since 1.33.0
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Unix timestamp of the last heartbeat written.
	 *
	 * @since 1.33.0
	 * @var int
	 */
	private int $last_heartbeat = 0;

	/**
	 * Worker record as last written.
	 *
	 * @since 1.33.0
	 * @var array<string, mixed>
	 */
	private array $record = [];

	/**
	 * Constructor.
	 *
	 * @since 1.33.0
	 *
	 * @param TaskManager       $task_manager    Task manager.
	 * @param StorageManager    $storage_manager Storage manager.
	 * @param ChunkedUploader   $uploader        Chunked uploader backing the storage manager.
	 * @param StatusManager     $status          Status manager (must be muted by the caller).
	 * @param LockManager       $lock            Lock manager.
	 * @param ResumptionManager $resumption      Resumption manager for this worker's slice.
	 */
	public function __construct(
		TaskManager $task_manager,
		StorageManager $storage_manager,
		ChunkedUploader $uploader,
		StatusManager $status,
		LockManager $lock,
		ResumptionManager $resumption
	) {
		$this->task_manager    = $task_manager;
		$this->storage_manager = $storage_manager;
		$this->uploader        = $uploader;
		$this->status          = $status;
		$this->lock            = $lock;
		$this->resumption      = $resumption;
	}

	/**
	 * Build a worker with its own object graph.
	 *
	 * Deliberately separate from the engine's graph in {@see \BackupRidge\Core\Plugin}: the worker
	 * request must not share a StatusManager with anything that persists job status.
	 *
	 * @since 1.33.0
	 *
	 * @return self|null Worker, or null when the plugin directories cannot be resolved.
	 */
	public static function create(): ?self {
		$base_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $base_dir ) {
			return null;
		}

		// Normally created during plugin init, but a worker request must not depend on that
		// having happened in this process — a missing locks directory would mean no mutual
		// exclusion between a re-dispatched worker and the one already running.
		\wp_mkdir_p( $base_dir . '/logs' );
		\wp_mkdir_p( $base_dir . '/locks' );

		$log_manager = new LogManager( $base_dir . '/logs' );
		$status      = new StatusManager( $log_manager );
		$status->mute_status_writes();

		$lock       = new LockManager( $base_dir . '/locks' );
		$clock      = new SystemClock();
		$timeout    = new TimeoutManager( $clock );
		$resumption = new ResumptionManager( $clock, $timeout, $lock );
		$uploader   = new ChunkedUploader( $resumption, $status );
		$storage    = new StorageManager( $uploader, new Security() );

		return new self( new TaskManager(), $storage, $uploader, $status, $lock, $resumption );
	}

	/**
	 * Upload one destination for one job.
	 *
	 * Safe to call concurrently with itself: only the process that takes the destination lock
	 * uploads, and any other process refreshes the heartbeat (proving the owner is alive) and
	 * returns.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $destination Destination (provider) ID.
	 * @return void
	 */
	public function run( string $job_id, string $destination ): void {
		$job = $this->task_manager->get_job( $job_id );
		if ( ! \is_array( $job ) ) {
			return;
		}

		if ( ! \in_array( $destination, ParallelUploadCoordinator::destinations_of( $job ), true ) ) {
			return;
		}

		if ( ! \in_array( (string) ( $job['status'] ?? '' ), [ 'running', 'pending' ], true ) ) {
			return;
		}

		$this->record = ParallelUploadCoordinator::read_worker( $job_id, $destination );
		$status       = (string) ( $this->record['status'] ?? '' );
		if ( ParallelUploadCoordinator::STATUS_COMPLETE === $status || ParallelUploadCoordinator::STATUS_FAILED === $status ) {
			return; // Already terminal; nothing for this request to do.
		}

		$lock_key = ParallelUploadCoordinator::worker_lock_key( $job_id, $destination );
		if ( ! $this->lock->acquire( $lock_key, self::LOCK_OVERLAP_WINDOW ) ) {
			// Another worker request owns this destination and is verifiably alive (that is the
			// only way acquire() refuses). Refresh the heartbeat on its behalf and reset the
			// dispatch counter so the coordinator's watchdog does not keep re-dispatching — or
			// eventually fail — a destination that is uploading normally but happens to be inside
			// one long blocking transfer.
			$this->record['status']    = ParallelUploadCoordinator::STATUS_RUNNING;
			$this->record['heartbeat'] = \time();
			$this->record['attempts']  = 0;
			ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
			return;
		}

		try {
			$this->upload( $job, $destination );
		} finally {
			$this->lock->release( $lock_key );
		}
	}

	/**
	 * Run the destination upload and record the outcome.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job         Job data.
	 * @param string               $destination Destination ID.
	 * @return void
	 */
	private function upload( array $job, string $destination ): void {
		$job_id   = (string) $job['id'];
		$lock_key = ParallelUploadCoordinator::worker_lock_key( $job_id, $destination );

		// The worker's resumption manager is initialised against its *own* lock key, not the job:
		// record_activity() then refreshes the worker lock (proving this process is alive) instead
		// of the job lock, which belongs to the coordinating request.
		$this->resumption->init_for_job(
			[
				'id'              => $lock_key,
				'resumption_count' => 0,
				'resume_interval' => (int) ( $job['resume_interval'] ?? 120 ),
			]
		);

		$this->status->init_for_job( $job );

		$this->record['status']     = ParallelUploadCoordinator::STATUS_RUNNING;
		$this->record['started_at'] = (int) ( $this->record['started_at'] ?? \time() );
		$this->record['heartbeat']  = \time();
		unset( $this->record['next_attempt_at'] );
		ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
		$this->last_heartbeat = \time();

		// Called on every chunk by ChunkedUploader, which makes it the natural heartbeat tick as
		// well as the abort check.
		$abort_check = function () use ( $job_id, $destination ): bool {
			$this->heartbeat( $job_id, $destination );

			return $this->lock->is_abort_requested( $job_id );
		};

		// A worker yields its slice by unwinding with ResumptionRequiredException — the same
		// exception the sequential path uses, so upload_all() keeps its checkpoints — and then
		// re-dispatches itself rather than the job.
		$resumption_check = function () use ( $job_id, $destination ): bool {
			if ( $this->resumption->should_resume() ) {
				$this->heartbeat( $job_id, $destination, true );
				throw new ResumptionRequiredException( 'Upload worker slice deadline reached.' );
			}

			return false;
		};

		$this->uploader->set_yield_handler(
			function () use ( $job_id, $destination ): void {
				$this->heartbeat( $job_id, $destination, true );
				throw new ResumptionRequiredException( 'Upload worker slice deadline reached mid-part.' );
			}
		);

		// #600 deferred retry rounds: instead of sleeping out the backoff inside this request, the
		// worker records when it may try again and re-dispatches itself then.
		$defer_retry = function ( array $provider_ids, int $round, int $backoff_seconds ) use ( $job_id, $destination ): void {
			unset( $provider_ids, $round );
			$this->record['next_attempt_at'] = \time() + \max( 0, $backoff_seconds );
			$this->status->log(
				$job_id,
				'info',
				\sprintf(
					/* translators: 1: destination id, 2: backoff duration */
					\__( 'Upload phase: retrying %1$s after %2$s.', 'backupridge' ),
					$destination,
					DurationFormatter::format_seconds( $backoff_seconds )
				)
			);
			$this->heartbeat( $job_id, $destination, true );

			throw new ResumptionRequiredException( 'Upload worker deferring destination retry.' );
		};

		// StorageManager::upload_all() fires this action on a clean finish regardless of caller,
		// but the coordinating BackupEngine request -- the only place that normally listens for it
		// -- never runs inside a worker request. Without a listener here, a destination a worker
		// finishes on its own is invisible at INFO level: only the in-process fallback path
		// (#996) or the sequential path ever produced this line, so a worker's own success (the
		// common case) went unrecorded (#1297).
		\add_action(
			'backupridge_upload_provider_completed',
			function ( string $provider_id, int $uploaded, int $total, int $bytes, array $meta = [] ) use ( $job_id, $destination ): void {
				if ( $provider_id !== $destination ) {
					return;
				}
				$this->status->log(
					$job_id,
					'info',
					\sprintf(
						/* translators: 1: destination id, 2: parts uploaded, 3: total parts, 4: total size, 5: duration */
						\__( 'Upload: %1$s completed -- %2$d/%3$d parts, %4$s in %5$s', 'backupridge' ),
						$provider_id,
						$uploaded,
						$total,
						\size_format( $bytes, 2 ),
						DurationFormatter::format_seconds( (int) ( $meta['seconds'] ?? 0 ) )
					)
				);
			},
			10,
			5
		);

		$single_destination                        = $job;
		$single_destination['remote_destinations'] = [ $destination ];

		try {
			$results = $this->storage_manager->upload_all(
				$single_destination,
				$abort_check,
				$resumption_check,
				$defer_retry,
				$destination
			);

			$result = $results[ $destination ] ?? [
				'success'      => false,
				'message'      => \__( 'Unknown error.', 'backupridge' ),
				'remote_paths' => [],
			];

			$this->record['status']       = ! empty( $result['success'] )
				? ParallelUploadCoordinator::STATUS_COMPLETE
				: ParallelUploadCoordinator::STATUS_FAILED;
			$this->record['message']      = (string) $result['message'];
			$this->record['remote_paths'] = \array_values( $result['remote_paths'] );
			$this->record['heartbeat']    = \time();
			ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
		} catch ( ResumptionRequiredException $e ) {
			// Slice spent (or a retry round deferred): hand off to a fresh worker request.
			$this->record['status']    = ParallelUploadCoordinator::STATUS_RUNNING;
			$this->record['heartbeat'] = \time();
			ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
			$this->schedule_continuation( $job, $destination );
		} catch ( BackupAbortedException $e ) {
			$this->record['status']    = ParallelUploadCoordinator::STATUS_FAILED;
			$this->record['message']   = \__( 'Backup aborted by user.', 'backupridge' );
			$this->record['heartbeat'] = \time();
			ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
		} catch ( \Throwable $e ) {
			$this->record['status']    = ParallelUploadCoordinator::STATUS_FAILED;
			$this->record['message']   = $e->getMessage();
			$this->record['heartbeat'] = \time();
			ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
			$this->status->log(
				$job_id,
				'error',
				\sprintf(
					/* translators: 1: destination id, 2: error message */
					\__( 'Upload phase: worker for %1$s failed -- %2$s', 'backupridge' ),
					$destination,
					$e->getMessage()
				)
			);
		} finally {
			$this->uploader->set_yield_handler( null );
		}
	}

	/**
	 * Write a throttled heartbeat so the coordinator can tell this worker is alive.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $destination Destination ID.
	 * @param bool   $force       Write even if the throttle interval has not elapsed.
	 * @return void
	 */
	private function heartbeat( string $job_id, string $destination, bool $force = false ): void {
		$now = \time();
		if ( ! $force && ( $now - $this->last_heartbeat ) < self::HEARTBEAT_INTERVAL ) {
			return;
		}

		$this->last_heartbeat      = $now;
		$this->record['status']    = ParallelUploadCoordinator::STATUS_RUNNING;
		$this->record['heartbeat'] = $now;
		ParallelUploadCoordinator::write_worker( $job_id, $destination, $this->record );
	}

	/**
	 * Dispatch the next request for this worker after a slice hand-off.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job         Job data.
	 * @param string               $destination Destination ID.
	 * @return void
	 */
	private function schedule_continuation( array $job, string $destination ): void {
		$job_id  = (string) $job['id'];
		$when    = (int) ( $this->record['next_attempt_at'] ?? 0 );
		$delayed = $when > \time();

		if ( ! $delayed ) {
			$token = isset( $job['resume_token'] ) && \is_string( $job['resume_token'] ) ? $job['resume_token'] : '';
			if ( '' !== $token ) {
				$url = \add_query_arg(
					[
						'action'      => ParallelUploadCoordinator::WORKER_ACTION,
						'job_id'      => \rawurlencode( $job_id ),
						'destination' => \rawurlencode( $destination ),
						'token'       => \rawurlencode( $token ),
					],
					ResumptionManager::get_loopback_base_url()
				);

				$args = [
					'timeout'   => (float) \apply_filters( 'backupridge_self_call_timeout', 0.01 ),
					'blocking'  => false,
					'sslverify' => false,
				];
				/** This filter is documented in src/Utils/ResumptionManager.php */
				$args = \apply_filters( 'backupridge_self_call_args', $args );

				\wp_remote_post( $url, $args );
			}
		}

		// Cron fallback (and the delay vehicle for a deferred retry round). The coordinator's
		// watchdog re-dispatches too if neither arrives, so this is belt-and-braces.
		if ( ! \wp_next_scheduled( ParallelUploadCoordinator::WORKER_CRON_HOOK, [ $job_id, $destination ] ) ) {
			\wp_schedule_single_event(
				$delayed ? $when : \time(),
				ParallelUploadCoordinator::WORKER_CRON_HOOK,
				[ $job_id, $destination ]
			);
		}
	}
}
