<?php
/**
 * Parallel destination upload coordinator.
 *
 * The upload phase normally sends the archive set to one destination at a time, so a job with
 * three remotes waits for the *sum* of the three uploads (#272). PHP cannot overlap them inside
 * one request, so this coordinator fans the destinations out to background worker requests — one
 * process per destination, each fully resumable on its own — and waits until every destination
 * reaches a terminal state. Wall-time then approaches the slowest single destination instead of
 * the sum.
 *
 * Safety model:
 * - Opt-in (`parallel_uploads` setting, default off) and bounded (`parallel_upload_max`, default 2).
 * - Each worker owns a destination-scoped upload-state option, so no two processes read-modify-write
 *   the same checkpoint (see {@see UploadState}).
 * - Each worker holds its own lock, so a duplicate dispatch (watchdog, cron fallback) exits instead
 *   of double-uploading.
 * - Per-destination completion is recorded exactly as the sequential path records it, so a
 *   coordinator resumption never re-sends a destination that already finished.
 * - If no worker can be dispatched at all (loopback blocked), the caller falls back to the
 *   sequential upload path — parallel mode never costs a backup.
 *
 * @package BackupRidge
 * @since   1.33.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;

defined( 'ABSPATH' ) || exit;

/**
 * Class ParallelUploadCoordinator
 *
 * Dispatches and supervises one upload worker per destination.
 *
 * @since 1.33.0
 */
class ParallelUploadCoordinator {

	/**
	 * Option prefix for a worker's status record: `<prefix><job_id>__<destination>`.
	 *
	 * One writer per record (its worker), so no read-modify-write race with other destinations.
	 *
	 * @since 1.33.0
	 */
	public const WORKER_OPTION_PREFIX = 'backupridge_upload_worker_';

	/**
	 * Worker dispatched but not yet seen running.
	 *
	 * @since 1.33.0
	 */
	public const STATUS_DISPATCHED = 'dispatched';

	/**
	 * Worker is uploading (heartbeat is fresh).
	 *
	 * @since 1.33.0
	 */
	public const STATUS_RUNNING = 'running';

	/**
	 * Destination finished successfully. Terminal.
	 *
	 * @since 1.33.0
	 */
	public const STATUS_COMPLETE = 'complete';

	/**
	 * Destination failed after exhausting its retries. Terminal.
	 *
	 * @since 1.33.0
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * AJAX action a worker request is dispatched to.
	 *
	 * @since 1.33.0
	 */
	public const WORKER_ACTION = 'backupridge_upload_worker';

	/**
	 * Cron hook used as the dispatch fallback when loopback is unavailable.
	 *
	 * @since 1.33.0
	 */
	public const WORKER_CRON_HOOK = 'backupridge_upload_worker_run';

	/**
	 * Seconds without a heartbeat before a worker is considered lost and re-dispatched.
	 *
	 * Generous on purpose: a worker uploading a large multipart chunk over a slow link can be
	 * inside one blocking request for a while, and a false "lost" verdict costs a duplicate
	 * dispatch (which the worker lock rejects) rather than a wrong result.
	 *
	 * @since 1.33.0
	 */
	private const WORKER_HEARTBEAT_TIMEOUT = 180;

	/**
	 * How many times one destination may be dispatched before it is declared failed.
	 *
	 * @since 1.33.0
	 */
	private const MAX_DISPATCH_ATTEMPTS = 3;

	/**
	 * Seconds between polls of the worker records while waiting.
	 *
	 * @since 1.33.0
	 */
	private const POLL_INTERVAL = 2;

	/**
	 * Status manager (job log).
	 *
	 * @since 1.33.0
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Resumption manager of the coordinating request (activity accounting).
	 *
	 * @since 1.33.0
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Constructor.
	 *
	 * @since 1.33.0
	 *
	 * @param StatusManager     $status     Status manager.
	 * @param ResumptionManager $resumption Resumption manager of the coordinating request.
	 */
	public function __construct( StatusManager $status, ResumptionManager $resumption ) {
		$this->status     = $status;
		$this->resumption = $resumption;
	}

	/**
	 * Whether parallel destination uploads are switched on for this site.
	 *
	 * @since 1.33.0
	 *
	 * @return bool True when enabled.
	 */
	public static function is_enabled(): bool {
		$settings = \get_option( 'backupridge_settings', [] );
		$enabled  = ! empty( $settings['parallel_uploads'] );

		/**
		 * Filter whether the upload phase may fan destinations out to parallel workers.
		 *
		 * @since 1.33.0
		 *
		 * @param bool $enabled Whether parallel uploads are enabled.
		 */
		return (bool) \apply_filters( 'backupridge_parallel_uploads_enabled', $enabled );
	}

	/**
	 * Maximum number of destinations uploading at the same time.
	 *
	 * Clamped to 2..6: one is just the sequential path, and every extra concurrent worker is
	 * another PHP process holding a chunk buffer and another stream of writes against the same
	 * archive files.
	 *
	 * @since 1.33.0
	 *
	 * @return int Concurrency cap.
	 */
	public static function max_concurrency(): int {
		$settings = \get_option( 'backupridge_settings', [] );
		$default  = (int) ( SettingsManager::get_defaults()['parallel_upload_max'] ?? 2 );
		$max      = (int) ( $settings['parallel_upload_max'] ?? $default );

		/**
		 * Filter the parallel upload concurrency cap.
		 *
		 * @since 1.33.0
		 *
		 * @param int $max Maximum destinations uploading concurrently.
		 */
		$max = (int) \apply_filters( 'backupridge_parallel_upload_max', $max );

		return \max( 2, \min( 6, $max ) );
	}

	/**
	 * Option name holding one worker's status record.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $provider_id Destination ID.
	 * @return string Option name.
	 */
	public static function worker_option_name( string $job_id, string $provider_id ): string {
		return self::WORKER_OPTION_PREFIX . $job_id . UploadState::SCOPE_SEPARATOR . $provider_id;
	}

	/**
	 * Read one worker's status record.
	 *
	 * Always bypasses the request-local object cache: this record is written by a different
	 * process than the one reading it (worker vs. coordinator), and without a persistent object
	 * cache a plain get_option() would pin the first value this process saw — leaving the
	 * coordinator's poll loop blind for its whole slice (#686).
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $provider_id Destination ID.
	 * @return array<string, mixed> Record, or an empty array when the worker has never been dispatched.
	 */
	public static function read_worker( string $job_id, string $provider_id ): array {
		$record = OptionPersistence::read_fresh( self::worker_option_name( $job_id, $provider_id ), [] );

		return \is_array( $record ) ? $record : [];
	}

	/**
	 * Write one worker's status record.
	 *
	 * @since 1.33.0
	 *
	 * @param string               $job_id      Job ID.
	 * @param string               $provider_id Destination ID.
	 * @param array<string, mixed> $record      Record to store.
	 * @return void
	 */
	public static function write_worker( string $job_id, string $provider_id, array $record ): void {
		OptionPersistence::persist_with_retry( self::worker_option_name( $job_id, $provider_id ), $record, false );
	}

	/**
	 * Delete every worker status record belonging to a job.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs.
	 * @return void
	 */
	public static function delete_worker_records( string $job_id, array $destinations ): void {
		foreach ( $destinations as $destination ) {
			if ( ! \is_string( $destination ) || '' === $destination ) {
				continue;
			}
			\delete_option( self::worker_option_name( $job_id, $destination ) );
		}
	}

	/**
	 * Lock key a worker holds while it owns a destination.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $provider_id Destination ID.
	 * @return string Lock key (used as part of the lock filename, so kept filename-safe).
	 */
	public static function worker_lock_key( string $job_id, string $provider_id ): string {
		$safe = \preg_replace( '/[^A-Za-z0-9_-]/', '_', $provider_id );

		return $job_id . '-upload-' . (string) $safe;
	}

	/**
	 * Whether this job's destinations should be uploaded in parallel.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool True when the fan-out is worth attempting.
	 */
	public static function applies_to( array $job ): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}

		return \count( self::destinations_of( $job ) ) > 1;
	}

	/**
	 * Normalised destination list for a job.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return string[] Destination IDs, de-duplicated and in job order.
	 */
	public static function destinations_of( array $job ): array {
		$destinations = $job['remote_destinations'] ?? [];
		if ( ! \is_array( $destinations ) ) {
			return [];
		}

		$clean = [];
		foreach ( $destinations as $destination ) {
			if ( \is_string( $destination ) && '' !== $destination && ! \in_array( $destination, $clean, true ) ) {
				$clean[] = $destination;
			}
		}

		return $clean;
	}

	/**
	 * Run the fan-out for a job and wait until every destination is terminal.
	 *
	 * Returns the same result shape as {@see StorageManager::upload_all()} so the caller can treat
	 * both paths identically. Returns null when the fan-out could not be started at all, which the
	 * caller must treat as "upload sequentially instead" — this is the loopback-blocked fallback.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job              Job data.
	 * @param callable|null        $abort_check      Callable(): bool; true when the user requested an abort.
	 * @param callable|null        $resumption_check Callable(): bool; yields the coordinating slice (throws) when spent.
	 * @return array<string, array{success: bool, message: string, remote_paths: array<int, string>}>|null
	 *         Per-destination results, or null when no worker could be dispatched.
	 *
	 * @throws BackupAbortedException When the user aborted the job while workers were running.
	 * @throws ResumptionRequiredException When the coordinating slice must yield while workers run.
	 */
	public function run( array $job, ?callable $abort_check = null, ?callable $resumption_check = null ): ?array {
		$job_id       = (string) ( $job['id'] ?? '' );
		$destinations = self::destinations_of( $job );

		if ( '' === $job_id || \count( $destinations ) < 2 ) {
			return null;
		}

		$max_concurrent = self::max_concurrency();
		$dispatched_any = false;
		$last_heartbeat = 0;
		$last_bytes     = $this->uploaded_bytes( $job_id, $destinations );

		while ( true ) {
			if ( null !== $abort_check && $abort_check() ) {
				// Workers watch the same job abort flag and stop themselves; nothing to signal.
				throw new BackupAbortedException( 'Backup aborted by user.' );
			}

			$records   = $this->read_records( $job_id, $destinations );
			$exhausted = [];
			$pending   = [];
			$active    = 0;
			$heartbeat = 0;
			// True until some worker has actually reached the worker endpoint. While it holds, a
			// worker that never reports in means dispatch itself is not working on this host
			// (loopback blocked and cron not running), and the phase is better off sequential —
			// nothing has been uploaded by a worker yet, so falling back costs nothing.
			$never_started = true;

			foreach ( $destinations as $destination ) {
				$record = $records[ $destination ];
				$status = (string) ( $record['status'] ?? '' );

				if ( ! empty( $record['started_at'] ) ) {
					$never_started = false;
				}

				if ( self::STATUS_COMPLETE === $status || self::STATUS_FAILED === $status ) {
					continue;
				}

				$beat      = (int) ( $record['heartbeat'] ?? 0 );
				$heartbeat = \max( $heartbeat, $beat );

				if ( [] === $record ) {
					$pending[] = $destination;
					continue;
				}

				if ( $this->is_worker_lost( $record ) ) {
					$attempts = (int) ( $record['attempts'] ?? 0 );
					if ( $attempts >= self::MAX_DISPATCH_ATTEMPTS ) {
						$exhausted[] = $destination;
						continue;
					}
					$pending[] = $destination;
					continue;
				}

				++$active;
			}

			// Dispatch is not reaching the worker endpoint at all on this host: no worker has ever
			// checked in and the ones we tried are out of attempts. Nothing has been uploaded in
			// parallel, so hand the phase back and let it upload sequentially (#272 safety valve).
			if ( [] !== $exhausted && $never_started ) {
				$this->status->log(
					$job_id,
					'warning',
					\__( 'Upload phase: parallel upload workers did not start; falling back to sequential uploads.', 'backupridge' )
				);
				// Only this run's own bookkeeping: the shared option may hold markers from an
				// earlier sequential slice of this same phase, and dropping those would re-send a
				// destination that already finished.
				$this->cleanup( $job_id, $destinations );
				return null;
			}

			foreach ( $exhausted as $destination ) {
				$this->fail_worker( $job_id, $destination, $records[ $destination ] );
			}

			// Every destination reached a terminal state.
			if ( [] === $pending && 0 === $active ) {
				$results = $this->collect_results( $job_id, $destinations );
				$this->cleanup( $job_id, $destinations );

				return $results;
			}

			foreach ( $pending as $destination ) {
				if ( $active >= $max_concurrent ) {
					break;
				}
				if ( $this->dispatch( $job, $destination, $records[ $destination ] ) ) {
					$dispatched_any = true;
					++$active;
				}
			}

			// Nothing is running and nothing could be dispatched: loopback and cron are both
			// unavailable to us. Hand the phase back so it uploads sequentially rather than
			// spinning here until the job's resumption budget runs out.
			if ( 0 === $active && ! $dispatched_any ) {
				$this->status->log(
					$job_id,
					'warning',
					\__( 'Upload phase: could not start parallel upload workers; falling back to sequential uploads.', 'backupridge' )
				);
				$this->cleanup( $job_id, $destinations );
				return null;
			}

			// Only count worker progress as activity — a coordinator that reports activity for
			// merely being alive would defeat the stall detector (#490).
			if ( $heartbeat > $last_heartbeat ) {
				$last_heartbeat = $heartbeat;
				$this->resumption->record_activity();
			}

			// Bytes the workers actually committed since the last poll, so the throughput guard
			// (#549) sees a coordinating slice as productive when — and only when — the uploads
			// are moving.
			$bytes = $this->uploaded_bytes( $job_id, $destinations );
			if ( $bytes > $last_bytes ) {
				$this->resumption->record_committed_progress( 0, $bytes - $last_bytes );
				$last_bytes = $bytes;
			}

			if ( null !== $resumption_check && $resumption_check() ) {
				// The caller's check is expected to schedule the next slice and throw. If it ever
				// returns instead, unwind anyway: returning null here would send the caller into a
				// sequential upload of destinations that live workers are still uploading.
				throw new ResumptionRequiredException( 'Yielding coordinating slice while upload workers run.' );
			}

			$this->sleep_between_polls();
		}
	}

	/**
	 * Total bytes the workers have checkpointed across their scoped upload states.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs.
	 * @return int Bytes.
	 */
	private function uploaded_bytes( string $job_id, array $destinations ): int {
		$total = 0;

		foreach ( $destinations as $destination ) {
			foreach ( UploadState::read_fresh( $job_id, $destination ) as $key => $entry ) {
				if ( ! \is_string( $key ) || 0 !== \strpos( $key, 'upload_' ) || ! \is_array( $entry ) ) {
					continue;
				}
				if ( isset( $entry['offset'] ) && \is_numeric( $entry['offset'] ) ) {
					$total += (int) $entry['offset'];
				}
			}
		}

		return $total;
	}

	/**
	 * Read every destination's worker record in one pass.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs.
	 * @return array<string, array<string, mixed>> Destination ID => record.
	 */
	private function read_records( string $job_id, array $destinations ): array {
		$records = [];
		foreach ( $destinations as $destination ) {
			$records[ $destination ] = self::read_worker( $job_id, $destination );
		}

		return $records;
	}

	/**
	 * Whether a non-terminal worker has gone silent long enough to be re-dispatched.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $record Worker record.
	 * @return bool True when the worker looks lost.
	 */
	private function is_worker_lost( array $record ): bool {
		// A destination waiting out a deferred retry round (#600) is idle on purpose.
		$next_attempt = (int) ( $record['next_attempt_at'] ?? 0 );
		if ( $next_attempt > \time() ) {
			return false;
		}

		$last = (int) ( $record['heartbeat'] ?? $record['dispatched_at'] ?? 0 );
		if ( $last <= 0 ) {
			return true;
		}

		/**
		 * Filter how long a parallel upload worker may go without a heartbeat before the
		 * coordinator re-dispatches it.
		 *
		 * @since 1.33.0
		 *
		 * @param int $timeout Seconds.
		 */
		$timeout = (int) \apply_filters( 'backupridge_parallel_upload_worker_timeout', self::WORKER_HEARTBEAT_TIMEOUT );

		return ( \time() - $last ) > \max( 30, $timeout );
	}

	/**
	 * Record a destination as failed because its worker never came back.
	 *
	 * @since 1.33.0
	 *
	 * @param string               $job_id      Job ID.
	 * @param string               $destination Destination ID.
	 * @param array<string, mixed> $record      Current worker record.
	 * @return void
	 */
	private function fail_worker( string $job_id, string $destination, array $record ): void {
		$record['status']       = self::STATUS_FAILED;
		$record['message']      = \__( 'Upload worker stopped responding.', 'backupridge' );
		$record['remote_paths'] = [];
		$record['heartbeat']    = \time();
		self::write_worker( $job_id, $destination, $record );

		$this->status->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: %s: destination id */
				\__( 'Upload phase: worker for %s stopped responding after repeated attempts.', 'backupridge' ),
				$destination
			)
		);
	}

	/**
	 * Turn the worker records into upload_all()-shaped results.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs.
	 * @return array<string, array{success: bool, message: string, remote_paths: array<int, string>}> Results.
	 */
	private function collect_results( string $job_id, array $destinations ): array {
		$results = [];

		foreach ( $destinations as $destination ) {
			$record  = self::read_worker( $job_id, $destination );
			$success = self::STATUS_COMPLETE === (string) ( $record['status'] ?? '' );
			$paths   = $record['remote_paths'] ?? [];

			$results[ $destination ] = [
				'success'      => $success,
				'message'      => (string) ( $record['message'] ?? ( $success ? \__( 'Upload complete.', 'backupridge' ) : \__( 'Unknown error.', 'backupridge' ) ) ),
				'remote_paths' => \is_array( $paths ) ? \array_values( \array_filter( $paths, 'is_string' ) ) : [],
			];
		}

		return $results;
	}

	/**
	 * Remove the per-run bookkeeping once every destination is terminal.
	 *
	 * Mirrors the sequential path, which clears its completed_/failed_ markers at the end of a
	 * clean upload_all() run: a later re-run of the phase starts from a clean slate.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs.
	 * @return void
	 */
	private function cleanup( string $job_id, array $destinations ): void {
		self::delete_worker_records( $job_id, $destinations );

		foreach ( $destinations as $destination ) {
			\delete_option( UploadState::option_name( $job_id, $destination ) );
			\wp_clear_scheduled_hook( self::WORKER_CRON_HOOK, [ $job_id, $destination ] );
		}
	}

	/**
	 * Dispatch (or re-dispatch) one destination's worker.
	 *
	 * The record is written *before* the request goes out so a worker that starts instantly finds
	 * its own attempt count already recorded, and so a dispatch that never arrives still leaves a
	 * heartbeat the watchdog can age out.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job         Job data.
	 * @param string               $destination Destination ID.
	 * @param array<string, mixed> $record      Existing worker record (empty on first dispatch).
	 * @return bool True when the request was handed off (or a cron fallback was scheduled).
	 */
	private function dispatch( array $job, string $destination, array $record ): bool {
		$job_id   = (string) $job['id'];
		$attempts = (int) ( $record['attempts'] ?? 0 ) + 1;

		$record['status']        = self::STATUS_DISPATCHED;
		$record['attempts']      = $attempts;
		$record['dispatched_at'] = \time();
		$record['heartbeat']     = \time();
		self::write_worker( $job_id, $destination, $record );

		$url = $this->worker_url( $job, $destination );
		if ( '' === $url ) {
			return false;
		}

		$args = [
			'timeout'   => (float) \apply_filters( 'backupridge_self_call_timeout', 0.01 ),
			'blocking'  => false,
			'sslverify' => false,
		];
		/** This filter is documented in src/Utils/ResumptionManager.php */
		$args = \apply_filters( 'backupridge_self_call_args', $args );

		$response  = \wp_remote_post( $url, $args );
		$succeeded = ! \is_wp_error( $response );

		// Cron fallback for hosts where loopback POSTs are blocked: the worker then starts on the
		// next cron tick instead of not at all. A duplicate start is harmless — whichever process
		// arrives second fails to take the worker lock and exits.
		if ( ! \wp_next_scheduled( self::WORKER_CRON_HOOK, [ $job_id, $destination ] ) ) {
			$scheduled = \wp_schedule_single_event( \time(), self::WORKER_CRON_HOOK, [ $job_id, $destination ] );
			$succeeded = $succeeded || false !== $scheduled;
		}

		if ( $succeeded ) {
			$this->status->log(
				$job_id,
				'info',
				\sprintf(
					/* translators: 1: destination id, 2: attempt number */
					\__( 'Upload phase: dispatched parallel worker for %1$s (attempt %2$d).', 'backupridge' ),
					$destination,
					$attempts
				)
			);
		}

		return $succeeded;
	}

	/**
	 * Build the authenticated worker request URL.
	 *
	 * Reuses the job's resume token — the same secret the resumption self-call is authorised with,
	 * so no new credential is introduced.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job         Job data.
	 * @param string               $destination Destination ID.
	 * @return string URL, or an empty string when the job has no resume token to authenticate with.
	 */
	private function worker_url( array $job, string $destination ): string {
		$token = isset( $job['resume_token'] ) && \is_string( $job['resume_token'] ) ? $job['resume_token'] : '';
		if ( '' === $token ) {
			return '';
		}

		$base = ResumptionManager::get_loopback_base_url();

		return \add_query_arg(
			[
				'action'      => self::WORKER_ACTION,
				'job_id'      => \rawurlencode( (string) $job['id'] ),
				'destination' => \rawurlencode( $destination ),
				'token'       => \rawurlencode( $token ),
			],
			$base
		);
	}

	/**
	 * Pause between polls of the worker records.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	protected function sleep_between_polls(): void {
		\sleep( self::POLL_INTERVAL );
	}
}
