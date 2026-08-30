<?php
/**
 * Resumption manager for backup operations
 *
 * Manages resumable backup execution with adaptive intervals.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

use BackupRidge\Contracts\ClockInterface;

/**
 * Resumption manager class
 *
 * @package BackupRidge
 * @since 1.0.0
 */
class ResumptionManager {
	/**
	 * Maximum number of consecutive resumptions without forward progress before the
	 * job is aborted as stalled. Progress is signalled by record_activity(), which
	 * every phase calls when it does real work (database export, file archiving,
	 * chunk upload, archive part transfer). This is a universal backstop against
	 * infinite resumption loops in any phase (#258); the files phase additionally has
	 * its own, earlier checkpoint-based guard. It is intentionally independent of
	 * resume_max_attempts, which is a soft threshold that does not abort the job.
	 *
	 * @var int
	 */
	private const STALL_RESUMPTION_MAX = 12;

	/**
	 * Extra safety margin (seconds) required on top of an estimated operation cost
	 * before exceeds_budget_for() reports enough budget remains (#478). Throughput
	 * estimates are approximate; this absorbs normal run-to-run variance.
	 *
	 * Public because ArchiveOperationEstimator must reserve the same margin when
	 * sizing work that this gate will later admit or refuse — sizing against a
	 * budget the gate never grants was one ingredient of the #545 livelock (#552).
	 *
	 * @var float
	 */
	public const OPERATION_BUDGET_MARGIN_SECONDS = 10.0;

	/**
	 * Number of trailing voluntary slices in the committed-throughput window (#549).
	 * The binary stall guard above only sees "any activity at all"; a livelock that
	 * commits 1–2 files per slice (#545: 460 slices over 8.5 h, a projected 40+ days)
	 * registers as healthy forever. This window instead averages what each slice
	 * actually committed and aborts when the rate stays below the floors below.
	 *
	 * @var int
	 */
	private const RATE_STALL_WINDOW = 10;

	/**
	 * Files-per-slice floor for the committed-throughput guard (#549). A full window
	 * averaging below this AND below RATE_STALL_MIN_BYTES_PER_SLICE while meaningful
	 * work remains is treated as a stall. The floors are deliberately ANDed: a site
	 * with a handful of huge media files per slice is healthy on bytes alone.
	 *
	 * @var int
	 */
	private const RATE_STALL_MIN_FILES_PER_SLICE = 10;

	/**
	 * Bytes-per-slice floor for the committed-throughput guard (#549). 1 MB.
	 *
	 * @var int
	 */
	private const RATE_STALL_MIN_BYTES_PER_SLICE = 1048576;

	/**
	 * The throughput guard only arms while more than this fraction of the phase
	 * remains (#549): the natural tail of the files phase (last files, then the
	 * finalize/embed work) legitimately commits little per slice.
	 *
	 * @var float
	 */
	private const RATE_STALL_MIN_REMAINING_FRACTION = 0.05;

	/**
	 * Hard ceiling on consecutive slices spent at resume_max_attempts (#549). The
	 * extension path past the attempt cap (#258) is deliberately open-ended for
	 * healthy-but-huge jobs, but it must not be unbounded: the #545 field job sat at
	 * the cap for 460+ slices with no escalation. Filterable via
	 * backupridge_at_limit_streak_max for sites that genuinely need more.
	 *
	 * @var int
	 */
	private const AT_LIMIT_STREAK_MAX = 200;

	/**
	 * Log the "extended (at max attempts)" line every Nth consecutive occurrence once
	 * the job has been at resume_max_attempts for a while (#522), instead of every
	 * single slice. On a large, slowly-progressing job this line can otherwise repeat
	 * hundreds of times and bury real signal (epic #516 field case: "Resumption #50
	 * extended" printed hundreds of times once the cap was hit).
	 *
	 * @var int
	 */
	private const AT_LIMIT_LOG_INTERVAL = 10;

	/**
	 * Clock instance
	 *
	 * @var ClockInterface
	 */
	private $clock;

	/**
	 * Timeout manager instance
	 *
	 * @var TimeoutManager
	 */
	private $timeout;

	/**
	 * Lock manager instance
	 *
	 * @var LockManager
	 */
	private $lock;

	/**
	 * Job ID
	 *
	 * @var string
	 */
	private $job_id = '';

	/**
	 * Resumption count
	 *
	 * @var int
	 */
	private $resumption_count = 0;

	/**
	 * How many times the watchdog has restarted this job after a slice ended without a
	 * hand-off (#700). Read-only here: Scheduler owns the increment. Exposed so the
	 * kill detectors can agree on which kill episode they are looking at (#749).
	 *
	 * @var int
	 */
	private $unscheduled_restart_count = 0;

	/**
	 * Resume interval in seconds
	 *
	 * @var int
	 */
	private $resume_interval = 120;

	/**
	 * Minimum interval in seconds
	 *
	 * @var int
	 */
	private $min_interval;

	/**
	 * Maximum interval in seconds
	 *
	 * @var int
	 */
	private $max_interval;

	/**
	 * Maximum attempts
	 *
	 * @var int
	 */
	private $max_attempts;

	/**
	 * Disk reserve mode: DiskSpaceReserve::MODE_ABSOLUTE or MODE_PERCENTAGE (#1102).
	 *
	 * @var string
	 */
	private $disk_reserve_mode = DiskSpaceReserve::MODE_ABSOLUTE;

	/**
	 * Disk reserve amount in MB (absolute mode).
	 *
	 * @var float
	 */
	private $disk_reserve_value_mb = 1024.0;

	/**
	 * Disk reserve amount in percent, 0-100 (percentage mode).
	 *
	 * @var float
	 */
	private $disk_reserve_value_percent = 10.0;

	/**
	 * User-declared host quota in MB; 0 = auto-detect via disk_total_space() (#1102).
	 *
	 * @var int
	 */
	private $disk_reserve_manual_quota_mb = 0;

	/**
	 * Result of the most recent disk_reserve_exceeded() check, for callers that need
	 *
	 */
	private $last_disk_reserve_status = null;

	/**
	 * Consecutive self-call failures counter (persisted via transient).
	 *
	 * @var int
	 */
	private $self_call_failures = 0;

	/**
	 * Last activity time
	 *
	 * @var float
	 */
	private $last_activity_time = 0.0;

	/**
	 * Cumulative count of record_activity() calls, persisted across resumptions so
	 * forward progress can be detected between stateless slices (#258).
	 *
	 * @var int
	 */
	private $activity_count = 0;

	/**
	 * Value of $activity_count at the start of the current slice (set in
	 * init_for_job). The slice made progress iff $activity_count later exceeds this.
	 *
	 * @var int
	 */
	private $activity_count_at_init = 0;

	/**
	 * Number of consecutive resumptions that made no forward progress (#258).
	 *
	 * @var int
	 */
	private $no_progress_count = 0;

	/**
	 * Unix timestamp when the current no-progress streak began (0 when not stalled).
	 * Persisted alongside no_progress_count (#539) so the "elapsed since last activity"
	 * reported in the per-segment stall warning covers the whole streak, not just the
	 * current stateless slice (each resumption is a fresh instance/request).
	 *
	 * @var int
	 */
	private $no_progress_since = 0;

	/**
	 * Number of consecutive schedule_resumption() calls that hit resume_max_attempts
	 * (#522). Persisted so the log-hygiene collapse (log the 1st and then every
	 * AT_LIMIT_LOG_INTERVAL-th occurrence) survives resumptions. Reset to 0 whenever the
	 * job is not at the limit (e.g. resume_max_attempts was raised mid-run).
	 *
	 * @var int
	 */
	private $at_limit_streak = 0;

	/**
	 * Files committed during the current slice, as reported by the phase via
	 * record_committed_progress() (#549). Slice-local: reset in init_for_job.
	 *
	 * @var int
	 */
	private $slice_committed_files = 0;

	/**
	 * Bytes committed during the current slice (#549). Slice-local.
	 *
	 * @var int
	 */
	private $slice_committed_bytes = 0;

	/**
	 * Fraction of the current phase's work still remaining (0.0–1.0), reported by
	 * the phase via set_work_remaining_fraction() (#549). Slice-local; -1.0 means the
	 * phase reported nothing this slice, which leaves the throughput guard idle
	 * (database export and upload do not report; the database-embed step of finalize
	 * does, as of #579).
	 *
	 * @var float
	 */
	private $work_remaining_fraction = -1.0;

	/**
	 * Trailing per-slice committed-progress samples (#549), newest last. Persisted to
	 * the job so the window spans stateless slices, like the binary counters above.
	 *
	 * @var array<int, array{files: int, bytes: int}>
	 */
	private $rate_stall_window = [];

	/**
	 * Whether resumption is allowed (false for one-shot exports e.g. pre-restore snapshot).
	 *
	 * @var bool
	 */
	private $allow_resumption = true;

	/**
	 * Optional logger for backup log (job_id, level, message). Set in init_for_job.
	 * Signature: (string $job_id, string $level, string $message): void
	 *
	 * @var \Closure|null
	 */
	private $job_logger = null;

	/**
	 * Constructor
	 *
	 * @param ClockInterface $clock           Clock instance.
	 * @param TimeoutManager $timeout        Timeout manager instance.
	 * @param LockManager    $lock           Lock manager instance.
	 * @param bool           $allow_resumption When false, should_resume() always returns false (one-shot mode).
	 */
	public function __construct( ClockInterface $clock, TimeoutManager $timeout, LockManager $lock, bool $allow_resumption = true ) {
		$this->clock            = $clock;
		$this->timeout          = $timeout;
		$this->lock             = $lock;
		$this->allow_resumption = $allow_resumption;
	}

	/**
	 * Initialize for a Job execution
	 *
	 * @param array<string, mixed> $job   Job array.
	 * @param \Closure|null        $logger Optional. (string $job_id, string $level, string $message): void for backup log.
	 * @return void
	 */
	public function init_for_job( array $job, ?\Closure $logger = null ): void {
		$this->job_id                    = $job['id'];
		$this->resumption_count          = (int) ( $job['resumption_count'] ?? 0 );
		$this->unscheduled_restart_count = (int) ( $job['unscheduled_restart_count'] ?? 0 );
		$this->resume_interval           = (int) ( $job['resume_interval'] ?? 120 );
		$this->job_logger                = $logger;

		$settings           = \get_option( 'backupridge_settings', [] );
		$this->min_interval = (int) ( $settings['resume_interval_min'] ?? 60 );
		$this->max_interval = (int) ( $settings['resume_interval_max'] ?? 900 );
		$this->max_attempts = (int) ( $settings['resume_max_attempts'] ?? 50 );

		$this->disk_reserve_mode            = ( DiskSpaceReserve::MODE_PERCENTAGE === ( $settings['disk_reserve_mode'] ?? '' ) )
			? DiskSpaceReserve::MODE_PERCENTAGE
			: DiskSpaceReserve::MODE_ABSOLUTE;
		$this->disk_reserve_value_mb        = (float) ( $settings['disk_reserve_value_mb'] ?? 1024 );
		$this->disk_reserve_value_percent   = (float) ( $settings['disk_reserve_value_percent'] ?? 10 );
		$this->disk_reserve_manual_quota_mb = (int) ( $settings['disk_reserve_manual_quota_mb'] ?? 0 );

		$this->last_activity_time = $this->clock->microtime();
		$this->self_call_failures = (int) \get_transient( 'backupridge_self_call_failures' );

		// Load cross-slice progress tracking so the stall guard survives hand-offs (#258).
		$this->activity_count         = (int) ( $job['activity_count'] ?? 0 );
		$this->activity_count_at_init = $this->activity_count;
		$this->no_progress_count      = (int) ( $job['no_progress_count'] ?? 0 );
		$this->no_progress_since      = (int) ( $job['no_progress_since'] ?? 0 );
		$this->at_limit_streak        = (int) ( $job['at_limit_streak'] ?? 0 );

		// Committed-throughput guard state (#549): the trailing window persists across
		// slices; the per-slice accumulators and the remaining-work fraction start fresh.
		$this->slice_committed_files   = 0;
		$this->slice_committed_bytes   = 0;
		$this->work_remaining_fraction = -1.0;
		$this->rate_stall_window       = [];
		foreach ( (array) ( $job['rate_stall_window'] ?? [] ) as $sample ) {
			if ( \is_array( $sample ) ) {
				$this->rate_stall_window[] = [
					'files' => (int) ( $sample['files'] ?? 0 ),
					'bytes' => (int) ( $sample['bytes'] ?? 0 ),
				];
			}
		}

		$slice_seconds = (int) ( $settings['resumption_slice_seconds'] ?? 0 );
		$this->timeout->init( $this->resume_interval, null, $slice_seconds );
	}

	/**
	 * Check if a resumption is needed
	 *
	 *
	 * @return bool True if resumption needed.
	 */
	public function should_resume(): bool {
		if ( ! $this->allow_resumption ) {
			return false;
		}
		return $this->timeout->is_approaching_timeout();
	}

	/**
	 * Check whether the local volume holding $path has fallen below the configured
	 * disk-space reserve (#1102): a continuously enforced floor, complementary to
	 * the one-shot #1094 preflight estimate, since actual compression ratio, site
	 * growth, and other processes on the host can all make a passed preflight wrong
	 * in the direction that matters.
	 *
	 * Callers that get true back should stop cleanly at the next safe checkpoint
	 * (mirroring how should_resume() is already handled) rather than writing on into
	 * the reserve and hitting ENOSPC. get_last_disk_reserve_status() gives the
	 * hand-off.
	 *
	 * @param string $path Directory on the volume to check (e.g. the job's temp dir).
	 */
	public function disk_reserve_exceeded( string $path ): bool {
		if ( ! $this->allow_resumption ) {
			return false;
		}
		$this->last_disk_reserve_status = DiskSpaceReserve::check_path(
			$path,
			$this->disk_reserve_mode,
			$this->disk_reserve_value_mb,
			$this->disk_reserve_value_percent,
			$this->disk_reserve_manual_quota_mb
		);
		return ! $this->last_disk_reserve_status['ok'];
	}

	/**
	 *
	 */
	public function get_last_disk_reserve_status(): ?array {
		return $this->last_disk_reserve_status;
	}

	/**
	 * Check whether an impending uninterruptible operation (archive part close,
	 * database embed) would exceed the remaining budget in this slice.
	 *
	 * Unlike should_resume(), which fires once the deadline itself is reached, this
	 * looks ahead: an operation that cannot be paused or checkpointed mid-flight (e.g.
	 * ZipArchive::close() on a large part) must not be *started* unless it can finish
	 * before the deadline. Starting it anyway risks a host kill mid-operation, which is
	 * exactly the failure mode #478 exists to prevent (root cause B, split out of #473).
	 *
	 * @since 1.0.0
	 *
	 * @param float $estimated_seconds Estimated duration of the operation (from ArchiveOperationEstimator).
	 * @return bool True if the operation should not be started right now.
	 */
	public function exceeds_budget_for( float $estimated_seconds ): bool {
		if ( ! $this->allow_resumption ) {
			return false;
		}
		return $this->timeout->get_remaining() < ( $estimated_seconds + self::OPERATION_BUDGET_MARGIN_SECONDS );
	}

	/**
	 * Get the duration (seconds) a fresh slice is granted before the deadline gate
	 * would stop it — the same window get_remaining_seconds()/exceeds_budget_for()
	 * enforce, but expressed as a budget for sizing a *future* operation rather than
	 * time left in the slice already under way.
	 *
	 * Used by ArchiveOperationEstimator::compute_max_part_bytes() and
	 * close_cost_exceeds_marginal_fraction() (#661) to size/rotate archive parts
	 * against the deadline's actual window. get_resume_interval() is the wrong input
	 * for that: it is the adaptive self-call/cron scheduling interval, which grows
	 * unboundedly across slices (adjust_interval()), while the deadline gate stays
	 * capped at resumption_slice_seconds (and effective_php_limit) regardless — so
	 * sizing against get_resume_interval() let parts grow to a cost the gate could
	 * never actually admit, one root cause of the #661 mid-close host kills.
	 *
	 * @since 1.0.0
	 * @return float Slice budget in seconds.
	 */
	public function get_slice_budget_seconds(): float {
		return $this->timeout->get_slice_budget_seconds();
	}

	/**
	 * Describe how far below the configured resumption_slice_seconds this slice's
	 * budget was narrowed, in #640's effective_limits shape (#652).
	 *
	 * Thin delegation to TimeoutManager, which owns every term of the budget; exposed
	 * here because BackupEngine records effective_limits through this manager at
	 * slice start, right after init_for_job() has fed the job's settings into
	 * TimeoutManager::init().
	 *
	 * @since 1.0.0
	 * @return array{configured: int, effective: int, bound_by: string}|null Narrowing
	 *                 record, or null when the knob is disabled or ran as configured.
	 */
	public function describe_slice_narrowing(): ?array {
		return $this->timeout->describe_slice_narrowing();
	}

	/**
	 * Get remaining time until the current slice's safety deadline.
	 *
	 * Used by ArchiveOperationEstimator::compute_embed_part_size() (#492) to size a
	 * chunked database-embed part so it comfortably fits in what is left of the
	 * current slice's budget, mirroring how exceeds_budget_for() looks ahead before
	 * starting an uninterruptible operation.
	 *
	 * @since 1.0.0
	 * @return float Remaining seconds (negative if the deadline has already passed).
	 */
	public function get_remaining_seconds(): float {
		return $this->timeout->get_remaining();
	}

	/**
	 * Get how long the current slice has been running.
	 *
	 * Exposed for FileBackup's in-flight close marker (#737): the marker has to carry
	 * the slice position a close started at, because if the host kills the process
	 * mid-close there is no later opportunity to measure it -- the next slice can only
	 * read what the dead one wrote down.
	 *
	 * @since 1.34.0
	 * @return float Elapsed seconds since this slice started.
	 */
	public function get_elapsed_seconds(): float {
		return $this->timeout->get_elapsed();
	}

	/**
	 * Record useful activity and ping PHP execution timer to avoid timeout on slow hosts.
	 *
	 * @return void
	 */
	public function record_activity(): void {
		$this->last_activity_time = $this->clock->microtime();
		++$this->activity_count;
		$this->lock->refresh( $this->job_id );
		$this->timeout->touch();
	}

	/**
	 * Record work the current slice has committed, for the throughput guard (#549).
	 *
	 * Unlike record_activity(), which is a binary "the slice did something" tick,
	 * this counts what was actually accomplished. Called per archived/accounted file
	 * by the files phase, and per uploaded chunk (or whole file, for single-shot
	 * uploads) by the upload phase (#657); by the time the slice-end guard evaluates
	 * these numbers, every voluntary hand-off path has durably flushed and
	 * checkpointed them (#470, #545). A slice killed by the host never reaches the
	 * guard, so nothing over-counted survives.
	 *
	 * @since 1.0.0
	 *
	 * @param int $files Files accounted for (archived or skipped past the checkpoint offset). 0 for uploads.
	 * @param int $bytes Bytes archived or uploaded.
	 * @return void
	 */
	public function record_committed_progress( int $files, int $bytes ): void {
		$this->slice_committed_files += max( 0, $files );
		$this->slice_committed_bytes += max( 0, $bytes );
	}

	/**
	 * Report how much of the current phase's work remains, arming the throughput
	 * guard for this slice (#549). Phases that never call this (database export,
	 * upload, finalize) leave the guard idle, so their pacing cannot false-trigger it.
	 *
	 * @since 1.0.0
	 *
	 * @param float $fraction Fraction of the phase still remaining (0.0–1.0; clamped).
	 * @return void
	 */
	public function set_work_remaining_fraction( float $fraction ): void {
		$this->work_remaining_fraction = max( 0.0, min( 1.0, $fraction ) );
	}

	/**
	 * Adjust the resumption interval adaptively
	 *
	 *
	 * @param float $min_floor_seconds Optional. Minimum resume_interval to guarantee regardless
	 *                                 of the heuristic steps below (#478) — used when the caller
	 *                                 knows a specific upcoming operation needs at least this much
	 *                                 budget (e.g. a deferred database embed). Overrides the
	 *                                 resumption_count<=2 cap and max_interval clamp, since this is
	 *                                 a correctness requirement, not a heuristic preference.
	 * @return void
	 */
	public function adjust_interval( float $min_floor_seconds = 0.0 ): void {
		$elapsed = $this->timeout->get_elapsed();

		// Step 1: Grow the interval after a slice that ran for most of its budget.
		// The voluntary deadline is (resume_interval - 30), so a deadline-bound slice
		// has elapsed ≈ 0.75–0.97 × resume_interval. The previous condition
		// ( elapsed >= resume_interval ) was therefore unreachable: the deadline always
		// stops the slice 30s short, which pinned slices near the 120s default forever
		// and produced dozens of needless resumptions on capable hosts (#257). A 0.7
		// threshold still ignores early/forced hand-offs (e.g. memory pressure) that did
		// not consume most of their budget, so those do not inflate the interval.
		if ( $elapsed >= 0.7 * $this->resume_interval ) {
			$this->resume_interval = (int) ceil( $elapsed * 1.5 );

			// This slice used most of its budget and still handed off voluntarily --
			// concrete evidence the host tolerates at least $elapsed seconds, so future
			// jobs can start from what this host has actually been observed to allow
			// (#520). Recorded against the tolerated window, never the kill window: the
			// two are opposite bounds, and until #726 this observation went into the kill
			// window, where -- being capped by the very budget that produced it -- it
			// could only ever ratchet the slice budget down.
			HostPerformanceProfile::record_tolerated_window_sample( $elapsed );
		} else {
			// Still a voluntary hand-off, just not one that also cleared the growth
			// threshold above -- and the threshold above is exactly what starved
			// kill-window recovery in the field (#1287): it self-inflates by up to
			// 1.05x its own triggering elapsed on every firing (next resume_interval =
			// 1.5x elapsed, next threshold = 0.7x that), so once a host's slices settle
			// into a steady cadence rather than growing every single time, qualifying
			// hand-offs become rare within one or two firings per run even though the
			// host keeps handing off cleanly. Recovery's own gate already runs off the
			// standing tolerated window rather than this sample's value (#1260), so this
			// hand-off is equally valid counter-evidence -- the host did not kill us --
			// without needing to also produce a tolerated-window value observation.
			HostPerformanceProfile::record_kill_window_recovery_tick();
		}

		// Step 2: Recent activity → enforce at least resume_interval_min (respects admin setting).
		$since_activity = $this->clock->microtime() - $this->last_activity_time;
		if ( $since_activity < 10 ) {
			$this->resume_interval = max( $this->resume_interval, $this->min_interval );
		}

		// Step 3: Clamp to [min, max].
		$this->resume_interval = max( $this->min_interval, min( $this->max_interval, $this->resume_interval ) );

		// Step 4: Cap at 600 for first two resumptions.
		if ( $this->resumption_count <= 2 && $this->resume_interval > 600 ) {
			$this->resume_interval = 600;
		}

		// Step 5: Enforce the caller-supplied floor last so it always wins (#478).
		if ( $min_floor_seconds > $this->resume_interval ) {
			$this->resume_interval = (int) \ceil( $min_floor_seconds );
		}
	}

	/**
	 * Update the no-progress counter for the slice that just ended and abort the job
	 * if it has resumed too many times without making forward progress.
	 *
	 * A slice is productive when record_activity() was called at least once during it;
	 * every phase calls it when it does real work. Because each slice runs in its own
	 * stateless request, the counters are persisted to the job and reloaded in
	 * init_for_job so the check spans the self-call / WP-Cron hand-offs (#258).
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 * @throws \RuntimeException When the job has stalled (no progress for STALL_RESUMPTION_MAX resumptions).
	 */
	private function detect_stall_or_abort( string $job_id ): void {
		if ( $this->activity_count > $this->activity_count_at_init ) {
			$this->no_progress_count = 0;
			$this->no_progress_since = 0;
			return;
		}

		++$this->no_progress_count;
		if ( 0 === $this->no_progress_since ) {
			$this->no_progress_since = $this->clock->time();
		}

		// Call out a no-progress segment explicitly (#539) instead of letting it pass
		// silently: without this, a stall window looks identical to normal resumption
		// boilerplate right up until the abort below, so a support engineer scrolling
		// the log cannot tell "stuck" apart from "just slow" until it is too late.
		// no_progress_since (persisted) anchors elapsed to when the streak began, not
		// just this stateless slice's own start.
		if ( null !== $this->job_logger && $this->no_progress_count < self::STALL_RESUMPTION_MAX ) {
			$elapsed = max( 0, $this->clock->time() - $this->no_progress_since );
			( $this->job_logger )(
				$job_id,
				'warning',
				\sprintf(
					/* translators: 1: consecutive resumptions with no forward progress, 2: human-readable duration since the streak began. */
					\__( 'No forward progress this segment (%1$d consecutive restarts, %2$s elapsed).', 'backupridge' ),
					$this->no_progress_count,
					DurationFormatter::format_seconds( $elapsed )
				)
			);
		}

		if ( $this->no_progress_count < self::STALL_RESUMPTION_MAX ) {
			return;
		}

		if ( null !== $this->job_logger ) {
			( $this->job_logger )(
				$job_id,
				'error',
				\sprintf(
					/* translators: %d: number of consecutive resumptions without progress. */
					\__( 'Backup stalled: no forward progress after %d consecutive resumptions; aborting.', 'backupridge' ),
					$this->no_progress_count
				)
			);
		}

		// Persist the stalled state before unwinding; the engine marks the job failed.
		$this->persist_to_job( $job_id );

		throw new \RuntimeException(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			\sprintf( 'Backup stalled: no forward progress after %d consecutive resumptions.', $this->no_progress_count )
		);
	}

	/**
	 * Evaluate the committed-throughput window for the slice that just ended and
	 * abort the job when the trailing rate stays below the floors (#549).
	 *
	 * The binary guard above is blind to "effectively stalled": a livelock that
	 * commits 1–2 files per slice ticks record_activity() and looks healthy forever
	 * (#545: 460 slices over 8.5 h, ~0.4 MB each — a projected 40+ days). Here each
	 * voluntary slice contributes what it actually committed; once the window is full
	 * and averages below both floors while meaningful work remains, the job fails
	 * with the same loud, actionable UX as the binary stall abort. The decay is
	 * logged before the abort (the rate-based sibling of the #539 no-progress line).
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 * @throws \RuntimeException When committed throughput stays below the floor for a full window.
	 */
	private function detect_throughput_stall_or_abort( string $job_id ): void {
		if ( $this->work_remaining_fraction < 0.0 ) {
			return; // Current phase reports no committed-progress data; guard stays idle.
		}

		$this->rate_stall_window[] = [
			'files' => $this->slice_committed_files,
			'bytes' => $this->slice_committed_bytes,
		];
		if ( count( $this->rate_stall_window ) > self::RATE_STALL_WINDOW ) {
			$this->rate_stall_window = array_slice( $this->rate_stall_window, -self::RATE_STALL_WINDOW );
		}

		if ( $this->work_remaining_fraction <= self::RATE_STALL_MIN_REMAINING_FRACTION ) {
			return; // Natural tail of the phase; committing little here is expected.
		}

		$samples   = count( $this->rate_stall_window );
		$avg_files = array_sum( array_column( $this->rate_stall_window, 'files' ) ) / $samples;
		$avg_bytes = array_sum( array_column( $this->rate_stall_window, 'bytes' ) ) / $samples;

		if ( $avg_files >= self::RATE_STALL_MIN_FILES_PER_SLICE || $avg_bytes >= self::RATE_STALL_MIN_BYTES_PER_SLICE ) {
			return; // Healthy on at least one axis (few huge files is fine on bytes alone).
		}

		$avg_files_str = sprintf( '%.1f', $avg_files );
		$avg_mb_str    = sprintf( '%.2f', $avg_bytes / 1048576 );
		$remaining_pct = (int) round( $this->work_remaining_fraction * 100 );

		if ( $samples < self::RATE_STALL_WINDOW ) {
			if ( null !== $this->job_logger && $samples >= self::RATE_STALL_WINDOW / 2 ) {
				( $this->job_logger )(
					$job_id,
					'warning',
					\sprintf(
						/* translators: 1: number of trailing segments, 2: average files per segment, 3: average MB per segment, 4: percent of files remaining. */
						\__( 'Low forward progress: last %1$d segments averaged %2$s files and %3$s MB committed per segment (%4$d%% of files remaining).', 'backupridge' ),
						$samples,
						$avg_files_str,
						$avg_mb_str,
						$remaining_pct
					)
				);
			}
			return;
		}

		if ( null !== $this->job_logger ) {
			( $this->job_logger )(
				$job_id,
				'error',
				\sprintf(
					/* translators: 1: number of trailing segments, 2: average files per segment, 3: average MB per segment, 4: percent of files remaining. */
					\__( 'Backup stalled: the last %1$d segments averaged only %2$s files and %3$s MB committed per segment with %4$d%% of files remaining; aborting.', 'backupridge' ),
					$samples,
					$avg_files_str,
					$avg_mb_str,
					$remaining_pct
				)
			);
		}

		// Persist the stalled state before unwinding; the engine marks the job failed.
		$this->persist_to_job( $job_id );

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
		throw new \RuntimeException(
			\sprintf(
				'Backup stalled: committed throughput below floor (avg %1$s files / %2$s MB per segment) for %3$d consecutive segments.',
				$avg_files_str,
				$avg_mb_str,
				$samples
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Schedule a resumption and terminate
	 *
	 *
	 * @param string $job_id            Job ID.
	 * @param float  $min_interval_seconds Optional. Minimum resume_interval the next slice must
	 *                                     have (#478) — pass when deferring a specific
	 *                                     uninterruptible operation.
	 *                                     Default 0.0 (no floor beyond the normal heuristics).
	 * @return void
	 * @throws ResumptionRequiredException Always thrown to unwind the call stack.
	 * @throws \RuntimeException When the job is stalled (binary or throughput guard) or has been at resume_max_attempts for AT_LIMIT_STREAK_MAX consecutive slices (#549).
	 */
	public function schedule_resumption( string $job_id, float $min_interval_seconds = 0.0 ): void {
		if ( $this->lock->is_abort_requested( $job_id ) ) {
			throw new ResumptionRequiredException( 'Abort requested; resumption not scheduled.' );
		}

		// Reaching this method at all means the slice ended with a voluntary hand-off,
		// not a host kill -- the counterpart to Scheduler::shrink_resume_interval_after_kill()
		// recording a watchdog rescue. Feeds the cross-job slice survival rate (#520).
		HostPerformanceProfile::record_slice_outcome( true );

		// Abort a job that keeps resuming without making any forward progress (#258).
		$this->detect_stall_or_abort( $job_id );

		// Abort a job whose committed throughput has decayed to near zero (#549).
		$this->detect_throughput_stall_or_abort( $job_id );

		$at_limit = $this->resumption_count >= $this->max_attempts;

		if ( ! $at_limit ) {
			++$this->resumption_count;
			// Left the "at limit" state (e.g. resume_max_attempts raised mid-run); reset
			// the streak so a later cap-hit logs its "1st occurrence" line again (#522).
			$this->at_limit_streak = 0;
		} else {
			// #578: a slice that committed real, measurable work must not count toward
			// the ceiling below, even while pinned at resume_max_attempts. The ceiling
			// exists to catch a genuine livelock (#545: 460 consecutive slices at
			// ~0.4 MB each), not a healthy job that is simply long — the field job
			// behind this fix completed uploads, wp_content_other, wp_core and 10
			// archive parts across exactly this state, and was killed while finishing.
			// Reuses the throughput guard's own floors (#549) so "productive" means the
			// same thing here as it does there. A slice the current phase never reports
			// (database export, upload, or the finalize/embed step before #579) leaves
			// slice_committed_files/bytes at zero and still counts toward the streak —
			// the safe default when nothing proves the slice did anything.
			$slice_was_productive = $this->slice_committed_files >= self::RATE_STALL_MIN_FILES_PER_SLICE
				|| $this->slice_committed_bytes >= self::RATE_STALL_MIN_BYTES_PER_SLICE;

			if ( $slice_was_productive ) {
				$this->at_limit_streak = 0;
			} else {
				++$this->at_limit_streak;
			}

			// Hard ceiling (#549): the past-the-cap extension path (#258) must not be
			// unbounded — the #545 field job sat here for 460+ consecutive slices.
			// Raising resume_max_attempts resets the streak (branch above), so the
			// error is genuinely actionable for sites that need longer.
			$streak_max = (int) \apply_filters( 'backupridge_at_limit_streak_max', self::AT_LIMIT_STREAK_MAX );
			if ( $streak_max > 0 && $this->at_limit_streak >= $streak_max ) {
				$committed_mb_str = \sprintf( '%.2f', $this->slice_committed_bytes / 1048576 );
				if ( null !== $this->job_logger ) {
					( $this->job_logger )(
						$job_id,
						'error',
						\sprintf(
							/* translators: 1: consecutive segments at the resume-attempt limit, 2: the configured resume_max_attempts value, 3: files committed in the last segment, 4: MB committed in the last segment. */
							\__( 'Backup aborted: %1$d consecutive unproductive segments at the resume attempt limit (%2$d) -- last segment committed %3$d files / %4$s MB. If this site genuinely needs longer, increase the resume_max_attempts setting.', 'backupridge' ),
							$this->at_limit_streak,
							$this->max_attempts,
							$this->slice_committed_files,
							$committed_mb_str
						)
					);
				}
				$this->persist_to_job( $job_id );
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				throw new \RuntimeException(
					\sprintf(
						'Backup aborted: %1$d consecutive unproductive resumptions at resume_max_attempts (%2$d); increase the resume_max_attempts setting if this site needs longer.',
						$this->at_limit_streak,
						$this->max_attempts
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$this->adjust_interval( $min_interval_seconds );
		// No artificial delay: non-blocking self-call runs next; WP-Cron is scheduled for now as fallback.
		// spawn_cron() below helps the fallback fire promptly when cron is enabled.
		$cron_delay_sec = 0;

		if ( ! $at_limit ) {
			\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $this->resumption_count - 1 ] );
		}

		\wp_schedule_single_event(
			\time() + $cron_delay_sec,
			'backupridge_backup_resume',
			[ $job_id, $this->resumption_count ]
		);

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			$next      = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $this->resumption_count ] );
			$count_job = 0;
			if ( \function_exists( '_get_cron_array' ) ) {
				$cron = \_get_cron_array();
				if ( \is_array( $cron ) ) {
					foreach ( $cron as $hooks ) {
						if ( isset( $hooks['backupridge_backup_resume'] ) ) {
							foreach ( $hooks['backupridge_backup_resume'] as $event ) {
								$args = isset( $event['args'] ) ? $event['args'] : [];
								if ( isset( $args[0] ) && $args[0] === $job_id ) {
									++$count_job;
								}
							}
						}
					}
				}
			}
			\backupridge_debug_log(
				\sprintf(
					'ResumptionManager schedule_resumption job=%s rc=%d at_limit=%s next_scheduled=%s backupridge_backup_resume_events_for_job=%d',
					$job_id,
					$this->resumption_count,
					$at_limit ? 'true' : 'false',
					$next ? \gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'false',
					$count_job
				)
			);
		}

		// Persist Job state (resumption_count unchanged when at_limit).
		$this->persist_to_job( $job_id );

		if ( null !== $this->job_logger ) {
			if ( $at_limit ) {
				// Log hygiene (#522): once a large, slowly-progressing job is pinned at
				// resume_max_attempts, this line would otherwise repeat identically every
				// slice — the epic #516 field case printed "Resumption #50 extended"
				// hundreds of times, burying real signal. Log the 1st occurrence, then only
				// every AT_LIMIT_LOG_INTERVAL-th occurrence, as a periodic summary.
				$should_log = 1 === $this->at_limit_streak || 0 === ( $this->at_limit_streak % self::AT_LIMIT_LOG_INTERVAL );
				if ( $should_log ) {
					if ( 1 === $this->at_limit_streak ) {
						$msg = \sprintf(
							/* translators: 1: resumption number. Extended at max attempts so backup can continue. */
							\__( 'Resumption #%1$d extended (at max attempts). Continuing immediately (self-call; WP-Cron fallback if needed).', 'backupridge' ),
							$this->resumption_count
						);
					} else {
						$msg = \sprintf(
							/* translators: 1: resumption number, 2: number of consecutive slices at the limit. Periodic summary replacing a per-slice repeat. */
							\__( 'Resumption #%1$d still extended (at max attempts) -- %2$d consecutive slices so far. Continuing immediately (self-call; WP-Cron fallback if needed).', 'backupridge' ),
							$this->resumption_count,
							$this->at_limit_streak
						);
					}
					( $this->job_logger )( $job_id, 'info', $msg );
				}
			} else {
				$msg = \sprintf(
					/* translators: 1: resumption number. */
					\__( 'Resumption #%1$d scheduled. Continuing immediately (self-call; WP-Cron fallback if needed).', 'backupridge' ),
					$this->resumption_count
				);
				( $this->job_logger )( $job_id, 'info', $msg );
			}
		}

		// Step 6: Trigger WP-Cron spawn so the scheduled event fires promptly
		// even when the self-call (Step 7) fails (DNS, firewall, LiteSpeed, etc.).
		if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
			\spawn_cron();
		}

		// Step 7: Non-blocking self-call (CORE-F-034).
		$self_call_dispatched = $this->issue_self_call( $job_id );

		// Safety-net fallback event at +60s, only when the self-call did not even dispatch
		// (DNS/connection failure) — i.e. only when we have concrete reason to believe the
		// immediate event above might not run. When the self-call dispatches successfully,
		// scheduling this unconditionally used to race a slow-but-alive worker: the worker
		// can legitimately still be mid-slice (e.g. inside a multi-minute ZipArchive::close()
		// on a slow host) 60s later, and job['resumption_count'] does not advance until the
		// worker itself finishes and calls schedule_resumption() again — so this event was
		// still accepted as "current" and ran a genuine second worker on the same job
		// (#403 sub-problem 3). WP-Cron running only periodically (e.g. external system cron
		// every minute) is exactly the scenario a failed self-call needs this net for; a
		// dispatched self-call does not.
		if ( ! $self_call_dispatched ) {
			\wp_schedule_single_event(
				\time() + 60,
				'backupridge_backup_resume',
				[ $job_id, $this->resumption_count ]
			);
			if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
				\spawn_cron();
			}
		}

		// Step 7: Terminate.
		throw new ResumptionRequiredException( 'Resumption scheduled.' );
	}

	/**
	 * Non-blocking self-call with failure logging and loopback health tracking.
	 *
	 * Tries primary URL then 127.0.0.1 fallback when loopback blocks the site URL.
	 *
	 * @param string $job_id Job ID.
	 * @return bool True if the request dispatched without an immediate WP_Error (DNS/
	 *              connection failure). Does not mean the worker finished or even started —
	 *              only that the non-blocking POST left without erroring at dispatch time.
	 */
	private function issue_self_call( string $job_id ): bool {
		$primary_url  = self::build_resume_url( $job_id, $this->resumption_count, false );
		$fallback_url = self::build_resume_url( $job_id, $this->resumption_count, true );

		$timeout = \apply_filters( 'backupridge_self_call_timeout', 0.01 );
		$args    = [
			'timeout'   => $timeout,
			'blocking'  => false,
			'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
		];
		$args    = \apply_filters( 'backupridge_self_call_args', $args );

		$result = \wp_remote_post( $primary_url, $args );
		if ( \is_wp_error( $result ) && $fallback_url !== $primary_url ) {
			$result = \wp_remote_post( $fallback_url, $args );
		}

		// Track loopback health. wp_remote_post returns WP_Error immediately on DNS/connection failure
		// even with blocking=false (the error occurs before the request body is sent).
		if ( \is_wp_error( $result ) ) {
			++$this->self_call_failures;
			\set_transient( 'backupridge_self_call_failures', $this->self_call_failures, 3600 );

			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'BackupRidge: self-call failed for job %s (attempt %d, consecutive failures: %d): %s',
						$job_id,
						$this->resumption_count,
						$this->self_call_failures,
						$result->get_error_message()
					)
				);
			}

			if ( null !== $this->job_logger ) {
				$msg = \sprintf(
					/* translators: 1: error message. Next segment will rely on WP-Cron. */
					\__( 'Self-call failed (next segment will rely on WP-Cron): %1$s', 'backupridge' ),
					$result->get_error_message()
				);
				( $this->job_logger )( $job_id, 'warning', $msg );
			}

			return false;
		}

		if ( $this->self_call_failures > 0 ) {
			$this->self_call_failures = 0;
			\delete_transient( 'backupridge_self_call_failures' );
		}

		return true;
	}

	/**
	 * Return the base URL used for loopback/self-calls (admin-ajax.php), normalized for Docker/port-mapped hosts.
	 *
	 * Applies backupridge_self_call_url filter and strips non-80 port (or uses 127.0.0.1 when $use_127).
	 * Used by the capability detector loopback test and by build_resume_url.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $use_127 When true, return http(s)://127.0.0.1 + path for shared/Docker hosts.
	 * @return string Base URL (no query string).
	 */
	public static function get_loopback_base_url( bool $use_127 = false ): string {
		$base_url = \apply_filters( 'backupridge_self_call_url', \admin_url( 'admin-ajax.php' ) );
		$parsed   = \wp_parse_url( $base_url );
		$scheme   = $parsed['scheme'] ?? 'http';
		$path     = $parsed['path'] ?? \wp_parse_url( \admin_url( 'admin-ajax.php' ), \PHP_URL_PATH );
		if ( $use_127 ) {
			return $scheme . '://127.0.0.1' . $path;
		}
		// In Docker/port-mapped setups, admin_url may be http://localhost:8081; from inside
		// the container nothing listens on 8081. Omit non-80 port so loopback can succeed.
		$host = $parsed['host'] ?? 'localhost';
		if ( ! empty( $parsed['port'] ) && 80 !== (int) $parsed['port'] ) {
			return $scheme . '://' . $host . $path;
		}
		return $base_url;
	}

	/**
	 * Build the resume-backup URL for self-call (and optional 127.0.0.1 fallback).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_count Resumption count to pass.
	 * @param bool   $use_loopback_host When true, use 127.0.0.1 and no port for shared/Docker hosts.
	 * @return string Full URL for backupridge_resume_backup.
	 */
	public static function build_resume_url( string $job_id, int $resumption_count, bool $use_loopback_host = false ): string {
		$nonce    = \wp_create_nonce( 'backupridge_resume_' . $job_id );
		$job      = \get_option( 'backupridge_job_' . $job_id, null );
		$token    = is_array( $job ) && isset( $job['resume_token'] ) && is_string( $job['resume_token'] ) ? $job['resume_token'] : '';
		$base_url = self::get_loopback_base_url( $use_loopback_host );

		$args = [
			'action'     => 'backupridge_resume_backup',
			'job_id'     => $job_id,
			'resumption' => $resumption_count,
			'security'   => $nonce,
		];
		if ( '' !== $token ) {
			$args['token'] = $token;
		}
		return \add_query_arg(
			$args,
			$base_url
		);
	}

	/**
	 * Fire a non-blocking resumption request (for watchdog and status-poll fallback).
	 *
	 * Tries primary URL then 127.0.0.1 fallback. Does not track or log; caller may log.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_count  Resumption count to pass.
	 * @return void
	 */
	public static function fire_resumption_request( string $job_id, int $resumption_count ): void {
		$primary_url  = self::build_resume_url( $job_id, $resumption_count, false );
		$fallback_url = self::build_resume_url( $job_id, $resumption_count, true );

		$timeout = \apply_filters( 'backupridge_self_call_timeout', 0.01 );
		$args    = [
			'timeout'   => $timeout,
			'blocking'  => false,
			'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
		];
		$args    = \apply_filters( 'backupridge_self_call_args', $args );

		$result = \wp_remote_post( $primary_url, $args );
		if ( \is_wp_error( $result ) && $fallback_url !== $primary_url ) {
			\wp_remote_post( $fallback_url, $args );
		}
	}

	/**
	 * Persist state to job
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function persist_to_job( string $job_id ): void {
		$job = \get_option( 'backupridge_job_' . $job_id );
		if ( ! is_array( $job ) ) {
			return;
		}

		$status = $job['status'] ?? '';
		if ( 'aborted' === $status || 'complete' === $status ) {
			return;
		}

		$job['resumption_count']  = $this->resumption_count;
		$job['resume_interval']   = $this->resume_interval;
		$job['activity_count']    = $this->activity_count;
		$job['no_progress_count'] = $this->no_progress_count;
		$job['no_progress_since'] = $this->no_progress_since;
		$job['at_limit_streak']   = $this->at_limit_streak;
		$job['rate_stall_window'] = $this->rate_stall_window;
		$job['updated_at']        = \time();
		OptionPersistence::persist_with_retry( 'backupridge_job_' . $job_id, $job, false );
	}

	/**
	 * Get resume interval
	 *
	 * @return int Resume interval in seconds.
	 */
	public function get_resume_interval(): int {
		return $this->resume_interval;
	}

	/**
	 * Get resumption count
	 *
	 * @return int Resumption count.
	 */
	public function get_resumption_count(): int {
		return $this->resumption_count;
	}

	/**
	 * Get the job's unscheduled restart count as of this slice's start (#749).
	 *
	 * Scheduler bumps this once per kill episode, immediately before it records the
	 * kill, and only then restarts the job -- so the value a restarted slice loads is
	 * the same one the watchdog used. That makes "<job id>:<this count>" an identity
	 * both kill detectors can compute for the same event without either knowing about
	 * the other. See HostPerformanceProfile::record_slice_outcome()'s $kill_key.
	 *
	 * @since 1.34.0
	 *
	 * @return int Unscheduled restart count.
	 */
	public function get_unscheduled_restart_count(): int {
		return $this->unscheduled_restart_count;
	}
}
