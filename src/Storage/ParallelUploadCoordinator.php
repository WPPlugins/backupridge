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
 * - A destination whose worker exhausts every dispatch attempt is not declared failed outright:
 *   the coordinating process (demonstrably alive — it is what detected the stall) takes over that
 *   one destination itself through the same sequential upload path a worker would have used,
 *   resuming from the same checkpoint. Only a failure of that in-process attempt is terminal (#996).
 * - While workers are live, a marker is kept fresh ({@see was_fanout_active_recently()}) so a host
 *   kill Scheduler's watchdog observes shortly after can be recognised as possible fan-out
 *   collateral — extra load this coordinator itself created — rather than blended into the
 *   cross-job learned kill window as a steady-state measurement of host strictness (#1056).
 *
 * @package BackupRidge
 * @since   1.33.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\HostCapabilityDetector;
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
	 * Destination's worker exhausted every dispatch attempt; the coordinating process is now
	 * uploading its remaining parts itself, in-process, through the sequential upload path.
	 *
	 * @since 1.36.3
	 */
	public const STATUS_FALLBACK = 'fallback';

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
	 * Option name prefix for the fan-out activity marker: `<prefix><job_id>`.
	 *
	 * Refreshed on every poll while at least one worker is live, so a reader outside this
	 * class (Scheduler's watchdog, #1056) can ask "was this job fanning out to parallel
	 * workers recently" in one get_option() rather than re-deriving it from every
	 * destination's own worker record. Written unconditionally whenever the setting is on
	 * and workers are active -- readers decide for themselves what staleness means to them.
	 *
	 * @since 1.38.1
	 */
	private const FANOUT_ACTIVE_OPTION_PREFIX = 'backupridge_upload_fanout_active_';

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
	 * Safety factor applied over the measured max observed part-upload duration
	 * ({@see ArchiveOperationEstimator::get_max_observed_part_seconds()}) when it exceeds
	 * WORKER_HEARTBEAT_TIMEOUT, so the derived timeout comfortably outlasts the slowest
	 * part this host has actually produced rather than sitting right at its edge (#1304:
	 * the fixed 180s threshold fired at 181-182s against parts that routinely took
	 * longer, on a host where a single slow part is the *normal* case parallel mode
	 * targets).
	 *
	 * @since 1.42.4
	 */
	private const WORKER_LIVENESS_TIMEOUT_MULTIPLIER = 1.5;

	/**
	 * Hard ceiling on the cadence-derived liveness timeout, seconds. A worker that is
	 * truly dead (not merely mid-slow-part) must still be re-dispatched in bounded time;
	 * this caps how far a measured slow-host cadence can stretch that wait.
	 *
	 * @since 1.42.4
	 */
	private const WORKER_LIVENESS_TIMEOUT_CEILING = 900;

	/**
	 * How long after the fan-out marker was last refreshed a host kill observed elsewhere
	 * (Scheduler's watchdog) can still plausibly be collateral damage from this job's own
	 * parallel workers, rather than a steady-state measurement of the host's real kill
	 * window (#1056: a host under load from the fan-out kills the *coordinating* slice
	 * itself, and that self-induced kill is indistinguishable from genuine host strictness
	 * to the watchdog that observes it). Matches WORKER_HEARTBEAT_TIMEOUT -- the same
	 * interval already used to decide how long a worker may go quiet before the fan-out
	 * itself gives up on it is a reasonable bound for how long its load can still be the
	 * cause of something else on the host dying.
	 *
	 * @since 1.38.1
	 */
	private const FANOUT_TAINT_WINDOW_SECONDS = self::WORKER_HEARTBEAT_TIMEOUT;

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
	 * Storage manager used for the in-process sequential fallback when a worker dies (#996).
	 *
	 * @since 1.36.3
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Constructor.
	 *
	 * @since 1.33.0
	 *
	 * @param StatusManager     $status          Status manager.
	 * @param ResumptionManager $resumption      Resumption manager of the coordinating request.
	 * @param StorageManager    $storage_manager Storage manager for the in-process upload fallback.
	 */
	public function __construct( StatusManager $status, ResumptionManager $resumption, StorageManager $storage_manager ) {
		$this->status          = $status;
		$this->resumption      = $resumption;
		$this->storage_manager = $storage_manager;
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
		$max = \max( 2, \min( 6, $max ) );

		// On a measured IO-constrained host, every extra concurrent worker is another PHP
		// process competing for the same throttled IO budget: field data (#1304) showed 3
		// host kills per run at the default concurrency, against zero for the same
		// destination set uploaded sequentially in the same window -- more simultaneous
		// processes cost host kills without actually speeding up individual parts. Capped
		// at the safety floor rather than disabled outright, so parallel mode still
		// overlaps two destinations instead of falling back to none.
		if ( 'constrained' === ( HostCapabilityDetector::get_effective_io_tier()['io_tier'] ?? null ) ) {
			$max = \min( $max, 2 );
		}

		return $max;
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
	 * Option name holding a job's fan-out activity marker.
	 *
	 * @since 1.38.1
	 *
	 * @param string $job_id Job ID.
	 * @return string Option name.
	 */
	private static function fanout_active_option_name( string $job_id ): string {
		return self::FANOUT_ACTIVE_OPTION_PREFIX . $job_id;
	}

	/**
	 * Whether this job's upload phase was fanning out to parallel workers recently enough
	 * that a host kill observed just now could plausibly be collateral damage from that
	 * load rather than a genuine measurement of the host's steady-state kill window
	 * (#1056).
	 *
	 * Deliberately liberal about "recently": the marker is refreshed on every poll while a
	 * worker is live, so on a host that is actually killing the coordinating slice under
	 * fan-out pressure, the marker's last refresh sits right up against the moment of
	 * death. FANOUT_TAINT_WINDOW_SECONDS exists to cover the watchdog's own detection lag
	 * (it does not notice a stalled job until it has been quiet for a while), not to widen
	 * the marker's meaning beyond "workers were genuinely running".
	 *
	 * @since 1.38.1
	 *
	 * @param string $job_id Job ID.
	 * @return bool True when fan-out activity was marked fresh within the taint window.
	 */
	public static function was_fanout_active_recently( string $job_id ): bool {
		if ( '' === $job_id ) {
			return false;
		}

		$marked = (int) \get_option( self::fanout_active_option_name( $job_id ), 0 );
		if ( $marked <= 0 ) {
			return false;
		}

		return ( \time() - $marked ) <= self::FANOUT_TAINT_WINDOW_SECONDS;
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
	 * @param callable|null        $defer_retry      Callable(string[] $provider_ids, int $round, int $backoff_seconds): void, passed
	 *                                                through to the in-process fallback upload (#996) exactly as the sequential path
	 *                                                uses it — a destination that exhausts its in-slice attempts there gets further
	 *                                                retry rounds instead of failing terminally on the spot.
	 * @return array<string, array{success: bool, message: string, remote_paths: array<int, string>}>|null
	 *         Per-destination results, or null when no worker could be dispatched.
	 *
	 * @throws BackupAbortedException When the user aborted the job while workers were running.
	 * @throws ResumptionRequiredException When the coordinating slice must yield while workers run.
	 */
	public function run( array $job, ?callable $abort_check = null, ?callable $resumption_check = null, ?callable $defer_retry = null ): ?array {
		$job_id       = (string) ( $job['id'] ?? '' );
		$destinations = self::destinations_of( $job );

		if ( '' === $job_id || \count( $destinations ) < 2 ) {
			return null;
		}

		$max_concurrent = self::max_concurrency();
		$dispatched_any = false;
		$last_heartbeat = 0;

		// Per-destination checkpoint baseline and the last time each one was observed to have
		// grown. A worker that is demonstrably still landing parts is alive regardless of how
		// stale its heartbeat looks (#1297) -- LVE-throttled hosts make a slow-but-uploading
		// worker the *normal* state on exactly the hosts this coordinator targets, and heartbeat
		// writes piggyback on the same blocking HTTP calls the throttle is slowing down.
		//
		// Seeded from the worker record's persisted `checkpoint_bytes`, not from the destination's
		// *current* bytes: a resumption yield (#680 run 81 / #1320) ends this run() call entirely
		// and the next slice constructs a brand-new coordinator, whose worker keeps uploading in
		// the gap between slices. Seeding from current bytes would fold that gap's growth into the
		// starting baseline itself, so the new slice's first poll could never see it as growth --
		// every slice after the first would judge the worker solely on heartbeat and just keep
		// incrementing its attempt count to MAX_DISPATCH_ATTEMPTS. The persisted value is the last
		// growth this or an earlier slice actually observed, so growth since then still compares
		// as growth.
		$destination_bytes  = [];
		$progress_last_seen = [];
		foreach ( $destinations as $destination ) {
			$record = self::read_worker( $job_id, $destination );
			// No prior slice has ever observed growth for this destination (including a
			// destination whose worker has never been dispatched at all) -- current bytes are
			// this run's own truthful starting point, exactly as before #1320's fix. Only once a
			// checkpoint has actually been persisted does a *later* slice need to seed from it
			// instead of from "now".
			$destination_bytes[ $destination ] = \array_key_exists( 'checkpoint_bytes', $record )
				? (int) $record['checkpoint_bytes']
				: $this->destination_uploaded_bytes( $job_id, $destination );
		}
		$last_bytes = $this->uploaded_bytes( $job_id, $destinations );

		while ( true ) {
			if ( null !== $abort_check && $abort_check() ) {
				// Workers watch the same job abort flag and stop themselves; nothing to signal.
				throw new BackupAbortedException( 'Backup aborted by user.' );
			}

			$records            = $this->read_records( $job_id, $destinations );
			$exhausted          = [];
			$exhausted_evidence = [];
			$fallback           = [];
			$pending            = [];
			$active             = 0;
			$heartbeat          = 0;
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

				if ( self::STATUS_FALLBACK === $status ) {
					// A resumed coordinator slice continues the in-process attempt it left off
					// (#996) rather than treating this destination as newly pending.
					$never_started = false;
					$fallback[]    = $destination;
					continue;
				}

				$beat      = (int) ( $record['heartbeat'] ?? 0 );
				$heartbeat = \max( $heartbeat, $beat );

				if ( [] === $record ) {
					$pending[] = $destination;
					continue;
				}

				$current_bytes = $this->destination_uploaded_bytes( $job_id, $destination );
				if ( $current_bytes > ( $destination_bytes[ $destination ] ?? 0 ) ) {
					$destination_bytes[ $destination ]  = $current_bytes;
					$progress_last_seen[ $destination ] = \time();

					// Checkpoint growth is unambiguous proof of life (#1297). Carrying dispatch
					// attempts accumulated during an earlier stale-looking gap across it would
					// eventually push a worker that is demonstrably still landing parts into the
					// in-process fallback (#996) purely because it looked lost during one or two
					// slow parts on a host where that gap routinely outruns the heartbeat timeout
					// (#1304) -- growth clears the slate so only a worker that goes quiet for
					// MAX_DISPATCH_ATTEMPTS *consecutive* checks, with no growth in between, is
					// ever treated as truly stuck.
					//
					// checkpoint_bytes is persisted on every observed growth, not only when there
					// were attempts to clear, so a *later* resumption slice's own seeding above
					// always inherits this run's last-known value instead of re-baselining to
					// whatever the checkpoint happens to be when that later slice starts (#1320).
					if ( (int) ( $record['attempts'] ?? 0 ) > 0 ) {
						$record['attempts'] = 0;
					}
					// Growth is a state change back to "alive" -- the next time this worker looks
					// lost is a fresh verdict, not a continuation of the one already logged (#1342).
					if ( ! empty( $record['lost_notified'] ) ) {
						$record['lost_notified'] = false;
					}
					$record['checkpoint_bytes'] = $current_bytes;
					$records[ $destination ]    = $record;
					self::write_worker( $job_id, $destination, $record );
				}

				if ( $this->is_worker_lost( $record, $progress_last_seen[ $destination ] ?? 0 ) ) {
					$attempts = (int) ( $record['attempts'] ?? 0 );
					if ( $attempts >= self::MAX_DISPATCH_ATTEMPTS ) {
						$exhausted[]                        = $destination;
						$exhausted_evidence[ $destination ] = $current_bytes;
						continue;
					}
					// One WARNING for the first verdict, not one per poll (#1342: 44 identical
					// lines over 47 minutes buried everything else in the log). A state change --
					// checkpoint growth above, or a fresh dispatch below -- clears the flag so the
					// *next* time this worker looks lost is logged again.
					if ( empty( $record['lost_notified'] ) ) {
						$this->log_liveness_evidence( $job_id, $destination, $record, $current_bytes );
						$record['lost_notified'] = true;
						$records[ $destination ] = $record;
						self::write_worker( $job_id, $destination, $record );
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

			// A worker that burned every dispatch attempt does not cost its destination the run:
			// the coordinating process is what detected the stall, so it is demonstrably alive on
			// this host, and can finish the upload itself through the same sequential path a
			// worker would have used (#996). Only a failure of that in-process attempt is terminal.
			foreach ( $exhausted as $destination ) {
				$this->begin_fallback( $job_id, $destination, $records[ $destination ], $exhausted_evidence[ $destination ] ?? 0 );
				$fallback[] = $destination;
			}

			// Every destination reached a terminal state.
			if ( [] === $pending && [] === $fallback && 0 === $active ) {
				$results = $this->collect_results( $job_id, $destinations );
				$this->cleanup( $job_id, $destinations );

				return $results;
			}

			// Dispatch every still-pending replacement *before* running any in-process fallback
			// below — dispatch is a cheap non-blocking HTTP fire-and-forget (#33/#1033), while a
			// fallback upload is a blocking call that can consume this entire slice (or several,
			// across resumption yields) before returning. Fallback for one destination must never
			// gate a replacement dispatch for a *different* one: a dead worker holding no other
			// resource still starved its own re-dispatch for up to 47 minutes behind a concurrent
			// fallback in the field, logging an identical "looks lost" line on every poll while it
			// waited for a turn that this ordering never gave it (#1342).
			foreach ( $pending as $destination ) {
				if ( $active >= $max_concurrent ) {
					break;
				}
				if ( $this->dispatch( $job, $destination, $records[ $destination ] ) ) {
					$dispatched_any = true;
					++$active;
				}
			}

			// Runs synchronously, in this same request — that is the point: it reuses whatever
			// slice budget is left instead of a background process that just proved unreliable.
			foreach ( $fallback as $destination ) {
				$this->run_fallback_upload( $job, $job_id, $destination, $abort_check, $resumption_check, $defer_retry );
			}

			// At least one worker is now live (surviving from an earlier poll or freshly
			// dispatched above): refresh the fan-out activity marker so a host kill observed
			// elsewhere shortly after can be recognised as possible fan-out collateral rather
			// than a steady-state host measurement (#1056). Written every poll rather than once,
			// so a coordinator whose own slice survives a long fan-out doesn't leave the marker
			// to go stale mid-run.
			if ( $active > 0 ) {
				\update_option( self::fanout_active_option_name( $job_id ), \time(), false );
			}

			// Nothing is running, nothing is falling back in-process, and nothing could be
			// dispatched: loopback and cron are both unavailable to us. Hand the phase back so it
			// uploads sequentially rather than spinning here until the resumption budget runs out.
			if ( 0 === $active && [] === $fallback && ! $dispatched_any ) {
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
	 * Bytes one destination's worker has checkpointed in its scoped upload state.
	 *
	 * @since 1.42.2
	 *
	 * @param string $job_id      Job ID.
	 * @param string $destination Destination ID.
	 * @return int Bytes.
	 */
	private function destination_uploaded_bytes( string $job_id, string $destination ): int {
		$total = 0;

		foreach ( UploadState::read_fresh( $job_id, $destination ) as $key => $entry ) {
			if ( ! \is_string( $key ) || 0 !== \strpos( $key, 'upload_' ) || ! \is_array( $entry ) ) {
				continue;
			}
			if ( isset( $entry['offset'] ) && \is_numeric( $entry['offset'] ) ) {
				$total += (int) $entry['offset'];
			}
		}

		return $total;
	}

	/**
	 * Total bytes checkpointed across every destination, including the in-process fallback path
	 * (#996) -- whose checkpoint growth the per-poll `$destination_bytes` liveness baseline in
	 * {@see run()} does not track, since a destination in {@see self::STATUS_FALLBACK} is never
	 * routed through the worker-liveness check that baseline exists for.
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
			$total += $this->destination_uploaded_bytes( $job_id, $destination );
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
	 * A worker is judged alive by whichever evidence is fresher: its own heartbeat, or its
	 * destination checkpoint having visibly grown since the coordinator last looked (#1297).
	 * Heartbeat writes piggyback on the same blocking HTTP call a slow/throttled part upload is
	 * stuck inside, so on exactly the hosts parallel mode exists for, a worker can be genuinely
	 * uploading for well over the heartbeat timeout without writing one -- checkpoint growth is
	 * proof of life the throttle cannot suppress.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $record             Worker record.
	 * @param int                  $progress_last_seen Unix timestamp the destination's checkpoint
	 *                                                  was last observed to grow, or 0 if never.
	 * @return bool True when the worker looks lost.
	 */
	private function is_worker_lost( array $record, int $progress_last_seen = 0 ): bool {
		// A destination waiting out a deferred retry round (#600) is idle on purpose.
		$next_attempt = (int) ( $record['next_attempt_at'] ?? 0 );
		if ( $next_attempt > \time() ) {
			return false;
		}

		$last = \max(
			(int) ( $record['heartbeat'] ?? $record['dispatched_at'] ?? 0 ),
			$progress_last_seen
		);
		if ( $last <= 0 ) {
			return true;
		}

		return ( \time() - $last ) > $this->effective_worker_timeout();
	}

	/**
	 * How long a worker may go without a heartbeat or checkpoint growth before it is
	 * treated as lost.
	 *
	 * Starts from the fixed WORKER_HEARTBEAT_TIMEOUT (filterable, as before), then widens
	 * to comfortably outlast the slowest part this host has actually produced when that
	 * measurement is trustworthy and larger than the fixed floor (#1304) -- a single part
	 * legitimately exceeding 180s is the normal case on the IO-throttled hosts parallel
	 * mode exists for, and the fixed threshold cannot tell that apart from a genuinely
	 * stuck worker. Bounded by WORKER_LIVENESS_TIMEOUT_CEILING so a truly dead worker is
	 * still re-dispatched in finite time.
	 *
	 * @since 1.42.4
	 *
	 * @return int Effective timeout in seconds.
	 */
	private function effective_worker_timeout(): int {
		/**
		 * Filter how long a parallel upload worker may go without a heartbeat before the
		 * coordinator re-dispatches it.
		 *
		 * @since 1.33.0
		 *
		 * @param int $timeout Seconds.
		 */
		$timeout = (int) \apply_filters( 'backupridge_parallel_upload_worker_timeout', self::WORKER_HEARTBEAT_TIMEOUT );
		$timeout = \max( 30, $timeout );

		$measured = ArchiveOperationEstimator::get_max_observed_part_seconds();
		if ( $measured > 0.0 ) {
			$timeout = \max( $timeout, (int) \ceil( $measured * self::WORKER_LIVENESS_TIMEOUT_MULTIPLIER ) );
			$timeout = \min( $timeout, self::WORKER_LIVENESS_TIMEOUT_CEILING );
		}

		return $timeout;
	}

	/**
	 * Log the evidence behind a "worker looks lost" verdict at WARNING level (#1297).
	 *
	 * Before this, a re-dispatch (or the eventual in-process fallback) was reported with no way
	 * to tell whether the worker really was dead or the coordinator misjudged a slow-but-alive
	 * one -- exactly the ambiguity that made run 76's false-negative undiagnosable from the job
	 * log alone. One line here turns every future occurrence into a diagnosis.
	 *
	 * @since 1.42.2
	 *
	 * @param string               $job_id      Job ID.
	 * @param string               $destination Destination ID.
	 * @param array<string, mixed> $record      Worker record the verdict was based on.
	 * @param int                  $bytes       Bytes checkpointed for this destination so far.
	 * @return void
	 */
	private function log_liveness_evidence( string $job_id, string $destination, array $record, int $bytes ): void {
		$heartbeat = (int) ( $record['heartbeat'] ?? $record['dispatched_at'] ?? 0 );
		$age       = $heartbeat > 0 ? ( \time() - $heartbeat ) : -1;
		$timeout   = $this->effective_worker_timeout();

		$this->status->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: 1: destination id, 2: heartbeat age in seconds (or "never"), 3: heartbeat timeout in seconds, 4: checkpointed bytes, 5: dispatch attempt count */
				\__( 'Upload phase: worker for %1$s looks lost -- last heartbeat %2$s ago (timeout %3$ds), %4$d bytes checkpointed, %5$d attempt(s) so far.', 'backupridge' ),
				$destination,
				$age >= 0 ? $age . 's' : \__( 'never', 'backupridge' ),
				$timeout,
				$bytes,
				(int) ( $record['attempts'] ?? 0 )
			)
		);
	}

	/**
	 * Move a destination whose worker exhausted every dispatch attempt into the in-process
	 * sequential fallback (#996), instead of declaring it failed outright.
	 *
	 * @since 1.36.3
	 *
	 * @param string               $job_id      Job ID.
	 * @param string               $destination Destination ID.
	 * @param array<string, mixed> $record      Current worker record.
	 * @param int                  $bytes       Bytes checkpointed for this destination so far, for
	 *                                          the liveness evidence in the warning line (#1297).
	 * @return void
	 */
	private function begin_fallback( string $job_id, string $destination, array $record, int $bytes = 0 ): void {
		$this->log_liveness_evidence( $job_id, $destination, $record, $bytes );

		$record['status']    = self::STATUS_FALLBACK;
		$record['heartbeat'] = \time();
		self::write_worker( $job_id, $destination, $record );

		$this->status->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: %s: destination id */
				\__( 'Upload phase: worker for %s stopped responding after repeated attempts; continuing in-process.', 'backupridge' ),
				$destination
			)
		);
	}

	/**
	 * Upload one destination's remaining parts in this process after its worker gave up.
	 *
	 * Reuses the exact code path a worker would have used — {@see StorageManager::upload_all()}
	 * scoped to just this destination — so the existing per-destination checkpoint (#272) picks up
	 * exactly where the dead worker left off. `$abort_check`, `$resumption_check` and
	 * `$defer_retry` are the coordinating request's own, so an abort or a yielded slice unwinds
	 * exactly as it would for a plain sequential upload; the record is left at
	 * {@see self::STATUS_FALLBACK}, so a resumed coordinator slice continues the in-process attempt
	 * rather than re-dispatching a worker that has already exhausted its attempts.
	 *
	 * @since 1.36.3
	 *
	 * @param array<string, mixed> $job              Job data.
	 * @param string               $job_id           Job ID.
	 * @param string               $destination      Destination ID.
	 * @param callable|null        $abort_check      Callable(): bool; true when the user requested an abort.
	 * @param callable|null        $resumption_check Callable(): bool; yields the coordinating slice (throws) when spent.
	 * @param callable|null        $defer_retry      Callable(string[] $provider_ids, int $round, int $backoff_seconds): void.
	 * @return void
	 *
	 * @throws BackupAbortedException When the user aborted the job.
	 * @throws ResumptionRequiredException When the coordinating slice must yield mid-upload.
	 */
	private function run_fallback_upload( array $job, string $job_id, string $destination, ?callable $abort_check, ?callable $resumption_check, ?callable $defer_retry ): void {
		$single_destination                        = $job;
		$single_destination['remote_destinations'] = [ $destination ];

		$results = $this->storage_manager->upload_all( $single_destination, $abort_check, $resumption_check, $defer_retry, $destination );

		$result = $results[ $destination ] ?? [
			'success'      => false,
			'message'      => \__( 'Unknown error.', 'backupridge' ),
			'remote_paths' => [],
		];

		$record                 = self::read_worker( $job_id, $destination );
		$record['status']       = $result['success'] ? self::STATUS_COMPLETE : self::STATUS_FAILED;
		$record['message']      = $result['message'];
		$record['remote_paths'] = \array_values( $result['remote_paths'] );
		$record['heartbeat']    = \time();
		self::write_worker( $job_id, $destination, $record );

		$this->status->log(
			$job_id,
			$result['success'] ? 'info' : 'warning',
			$result['success']
				? \sprintf(
					/* translators: %s: destination id */
					\__( 'Upload phase: in-process fallback for %s completed.', 'backupridge' ),
					$destination
				)
				: \sprintf(
					/* translators: 1: destination id, 2: error message */
					\__( 'Upload phase: in-process fallback for %1$s also failed -- %2$s', 'backupridge' ),
					$destination,
					$result['message']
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
		\delete_option( self::fanout_active_option_name( $job_id ) );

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
		$record['lost_notified'] = false;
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
