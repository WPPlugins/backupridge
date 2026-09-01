<?php
/**
 * Throughput estimator for uninterruptible archive operations
 *
 * Learns how long ZipArchive-style close operations take on this host (seconds
 * per MB), persisted across resumptions/requests, so callers can predict whether
 * an impending close or database embed will fit in the remaining budget before
 * starting it (#478).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Archive operation throughput estimator
 *
 * @since 1.0.0
 */
class ArchiveOperationEstimator {

	/**
	 * Option key for the learned archive-part close throughput (seconds per MB).
	 *
	 * @var string
	 */
	private const CLOSE_OPTION_KEY = 'backupridge_archive_close_throughput';

	/**
	 * Option key for the count of accepted close-duration samples ever recorded on
	 * this host, used by has_stable_close_estimate() to gate a mid-job cap recompute
	 * (#665). Deliberately host-lifetime, not per-job: a host that already has a
	 * stable estimate from prior jobs should not need to re-earn it, and a fresh host
	 * that crosses the threshold partway through its first job is exactly the case
	 * this exists to catch.
	 *
	 * @var string
	 */
	private const CLOSE_SAMPLE_COUNT_OPTION_KEY = 'backupridge_archive_close_sample_count';

	/**
	 * Number of accepted close samples after which the learned rate is trusted enough
	 * to act on mid-job rather than only at the start of the next job. Chosen from
	 * field logs: two-decimal stability in the blended rate by sample ~20, reached
	 * within the first ~2 minutes of a 4.5-hour run via the many small early closes
	 * (#665).
	 *
	 * @var int
	 */
	private const MID_JOB_STABILITY_SAMPLE_COUNT = 20;

	/**
	 * Option key for the learned database-embed throughput (seconds per MB).
	 *
	 * Tracked separately from close throughput: a database embed spans add_file()
	 * (read + compress) immediately followed by end_batch() with no checkpoint in
	 * between, so its per-MB cost is not the same operation as a plain part close.
	 *
	 * @var string
	 */
	private const EMBED_OPTION_KEY = 'backupridge_archive_embed_throughput';

	/**
	 * Conservative default seconds-per-MB used until a real observation is recorded.
	 * Chosen for a slow shared host (~0.5 MB/s); self-corrects once real closes are timed.
	 *
	 * @var float
	 */
	private const DEFAULT_SECONDS_PER_MB = 2.0;

	/**
	 * Minimum bytes for an observation to be recorded. Smaller closes are dominated
	 * by fixed overhead, not throughput, and would skew the per-MB estimate.
	 *
	 * @var int
	 */
	private const MIN_SAMPLE_BYTES = 100 * 1024;

	/**
	 * Sanity ceiling for a learned seconds-per-MB rate. Real close throughput, even on
	 * a very slow host, does not approach this; it exists to contain outliers (a
	 * mis-measured sample, a stalled request) and mis-attributed cost bases from
	 * surviving as a persisted rate that would make every future budget check
	 * pathologically conservative (#517).
	 *
	 * @var float
	 */
	private const MAX_SECONDS_PER_MB = 20.0;

	/**
	 * Floor for the dynamic part-size cap computed by compute_max_part_bytes(), so a
	 * measurement anomaly (or a genuinely very slow host) cannot fragment a backup
	 * into thousands of tiny parts. A cap this low binding in practice is a signal
	 * the host needs a streaming/append-only writer rather than closer splitting (#518).
	 *
	 * @var int
	 */
	private const MIN_PART_CAP_BYTES = 25 * 1024 * 1024;

	/**
	 * Minimum difference in estimated close cost (seconds), between a part sized at
	 * the configured max and one sized at the derived throughput target, below which
	 * recommended_part_size_bytes() will not surface a recommendation (#714,
	 * repurposed by #739 as the recommendation-significance threshold — it no
	 * longer gates anything on the binding path).
	 *
	 * Throughput_target_bytes() is deliberately eager to shrink parts under the
	 * no-fixed-cost interim model (#664) and floors at MIN_PART_CAP_BYTES whenever
	 * per-part overhead is unmeasured, regardless of how small the true optimum
	 * is. On a fast host that floor can sit well below a user's explicit max
	 * (e.g. 50 MB) even though closing a *max-sized* part there is cheap -- a
	 * fraction of a second -- so recommending the smaller derived target would buy
	 * an imperceptible amount of wall time while still suggesting the user
	 * fragment their backup into an extra object to manage/verify. This gate asks
	 * the cheaper, more direct question than modelling total job savings: does
	 * closing at the derived target actually save enough, versus closing at the
	 * configured size, to be worth suggesting? Chosen well below the
	 * tens-of-seconds closes the #663 slow-host field case pays (where the
	 * recommendation must still surface) and above the sub-second closes a fast
	 * host with a modest configured max sees (where it must not).
	 *
	 * @var float
	 */
	private const MATERIALITY_MIN_CLOSE_SECONDS = 3.0;

	/**
	 * The set of part_size_bound_by() reason codes that mean measured evidence (as
	 * opposed to the user's own configured value, 'configured') actually narrowed
	 * the effective part-size cap (#715).
	 *
	 * Exists so consumers of effective_limits.archive_max_size_mb.bound_by (e.g.
	 * SettingsDriftAdvisor's job-specific drift check, #664/#668) can recognise any
	 * evidence-backed narrowing without hardcoding the reason code(s)
	 * part_size_bound_by() currently distinguishes. Since #739 removed the
	 * throughput objective from the binding path, 'safety_cap' is the only
	 * remaining member — kept as a set (not a single constant) so a future
	 * sanctioned auto-shrink reason (e.g. a #545/#580 variant surfaced through this
	 * same field) can be added here without every consumer needing an update.
	 *
	 * @var string[]
	 */
	public const PART_SIZE_MEASURED_BOUND_REASONS = [ 'safety_cap' ];

	/**
	 * Value close_fit_tolerance_basis() returns when no evidence-backed basis
	 * exceeded the pacing slice, so the cap budgets against
	 * $slice_budget_seconds as before.
	 *
	 * @var string
	 */
	public const CLOSE_FIT_BASIS_PACING_SLICE = 'pacing_slice';

	/**
	 * Value close_fit_tolerance_basis() returns when a fresh
	 * HostPerformanceProfile tolerated window (a slice this host actually ran
	 * to completion) exceeds every other candidate, so the cap budgets against
	 * real evidence of what this host survives rather than a setting or a
	 * generic assumption.
	 *
	 * @var string
	 */
	public const CLOSE_FIT_BASIS_TOLERATED_WINDOW = 'tolerated_window';

	/**
	 * Value close_fit_tolerance_basis() returns when a fresh
	 * HostPerformanceProfile kill window (this host was observed to kill a
	 * slice at or after this many seconds) is present and overrides every
	 * other candidate — an observed kill outranks everything else here, the
	 * same precedence HostCapabilityDetector::calculate_effective_window() and
	 * TaskManager::create_job() already apply (#726).
	 *
	 * @var string
	 */
	public const CLOSE_FIT_BASIS_KILL_WINDOW = 'kill_window';

	/**
	 * Option key for the per-part upload time regression (#689): running least-squares
	 * sums for fitting per-part upload wall time W against part size S (in MB), whose
	 * intercept is the per-part *fixed* overhead c_p — multipart init/finalize,
	 * per-file HTTP round-trips, finalize verification — the quantity that actually
	 * trades off against close work when choosing a part size (see
	 * throughput_target_bytes()). Stored as an array of exponentially-forgotten sums
	 * plus a raw sample counter and the raw min/max sample size for the spread gate.
	 *
	 * @var string
	 */
	private const PART_UPLOAD_FIT_OPTION_KEY = 'backupridge_part_upload_fit';

	/**
	 * Option key for the learned average flush increment B (bytes buffered per close),
	 * the third measured input to the #689 part-size objective. Closes happen per
	 * flush increment, so a part of size P sees ~P/B closes; B is what makes total
	 * close work ≈ k·T·P/(2B) comparable against the per-part fixed cost c_p·T/P.
	 *
	 * @var string
	 */
	private const FLUSH_INCREMENT_OPTION_KEY = 'backupridge_archive_flush_increment';

	/**
	 * Minimum accepted per-part upload samples before the fitted intercept is trusted
	 * as a real per-part overhead rather than noise (#689). Evidence-gated on the same
	 * principle as has_measured_close_throughput(): until then the throughput
	 * objective keeps today's floor-collapse behavior.
	 *
	 * @var int
	 */
	private const PART_OVERHEAD_MIN_SAMPLES = 5;

	/**
	 * Minimum ratio between the largest and smallest part size seen by the upload fit
	 * before its intercept is trusted (#689). An intercept extrapolated from
	 * near-identical part sizes is numerically unstable — the regression cannot
	 * separate fixed cost from byte-proportional cost without size spread.
	 *
	 * @var float
	 */
	private const PART_OVERHEAD_MIN_SIZE_SPREAD = 1.5;

	/**
	 * Exponential forgetting factor applied to the upload-fit sums before each new
	 * sample, so the fit tracks current host/destination conditions instead of
	 * averaging over its whole lifetime (the sums would otherwise grow unboundedly
	 *
	 * @var float
	 */
	private const PART_OVERHEAD_DECAY = 0.98;

	/**
	 * Sanity ceiling for the fitted per-part fixed overhead, seconds. Same containment
	 * role as MAX_SECONDS_PER_MB: a mis-attributed slow sample (e.g. a part whose
	 * upload spanned a stall) must not persist an overhead that would push the derived
	 * part size to absurd values.
	 *
	 * @var float
	 */
	private const MAX_PART_OVERHEAD_SECONDS = 120.0;

	/**
	 * Sanity ceiling for the decaying max observed whole-part upload duration (#1304),
	 * seconds. Generous compared to MAX_PART_OVERHEAD_SECONDS on purpose: that ceiling
	 * bounds a *fixed per-part handshake overhead* extrapolated by regression, while this
	 * one bounds a directly observed wall-clock duration a real part upload took (which,
	 * on a throttled host, legitimately runs into several minutes) -- it only needs to
	 * guard against a single freak sample (e.g. a part whose upload spanned a host stall)
	 * pinning a liveness timeout absurdly high forever.
	 *
	 * @var float
	 */
	private const MAX_OBSERVED_PART_SECONDS = 1800.0;

	/**
	 * Fraction of a slice's *usable* time budget (see usable_fresh_slice_seconds())
	 * a single part close is allowed to target, leaving headroom for the rest of the
	 * slice's work (scanning, appending files, checkpoint persistence, status
	 * updates) that runs in the same window (#518, #552).
	 *
	 * @var float
	 */
	private const PART_CAP_BUDGET_FRACTION = 0.5;

	/**
	 * Fraction of a fresh slice's usable time budget beyond which a resumed part's
	 * close cost is treated as marginal-throughput collapse, not just "large" (#580).
	 *
	 * Compute_max_part_bytes() sizes new parts so one close targets
	 * PART_CAP_BUDGET_FRACTION (50%) of the usable budget, and close_exceeds_fresh_slice_budget()
	 * only escalates once a close cannot fit *any* slice at all (100%+). Between those
	 * two, a part can spend a slow host's whole resumption cycle rewriting a part that
	 * is barely growing: the field log behind this fix showed ~10 consecutive slices
	 * moving a part from 217.7 to 223.3 MB (~5.6 MB gained) while ~19 of those slices'
	 * ~21 minutes were spent inside the close alone. Rotating once the close alone
	 * would already consume more than this fraction bounds that waste to one final
	 * close per part, well before the size-based cap or the fresh-slice extreme fires.
	 *
	 * @var float
	 */
	private const MARGINAL_SPLIT_BUDGET_FRACTION = 0.3;

	/**
	 * Fixed allowance (seconds) for per-slice startup overhead — part reopen for
	 * append, scan-manifest cache load, checkpoint restore — reserved off the top of
	 * a slice's budget before sizing work against it (#552). The remaining-time
	 * check that actually gates a close (ResumptionManager::exceeds_budget_for())
	 * runs after this overhead has already been spent, so a cap that budgets
	 * against the full slice systematically overshoots what the gate will accept.
	 * Value from the #545 field log (~11 s observed on a slow shared host), rounded
	 * up for cushion.
	 *
	 * @var float
	 */
	private const SLICE_STARTUP_OVERHEAD_SECONDS = 15.0;

	/**
	 * Floor for a computed database-embed part size. Kept safely above
	 * MIN_SAMPLE_BYTES so every part's observed embed duration still qualifies as a
	 * valid throughput sample for record_embed_duration() (#491).
	 *
	 * @var int
	 */
	private const MIN_EMBED_PART_BYTES = 2 * 1024 * 1024;

	/**
	 * Ceiling for a computed database-embed part size, to avoid pathological part
	 * counts (and equally pathological per-part durations) on very fast hosts (#491).
	 *
	 * @var int
	 */
	private const MAX_EMBED_PART_BYTES = 100 * 1024 * 1024;

	/**
	 * Fraction of a slice's remaining time budget a database-embed part is allowed to
	 * target, leaving headroom for other per-slice work (checkpoint persistence,
	 * status updates, the rest of the file-batch loop) that runs in the same slice (#491).
	 *
	 * @var float
	 */
	private const EMBED_PART_BUDGET_FRACTION = 0.5;

	/**
	 * Fixed safety margin (seconds) subtracted from the usable budget before sizing a
	 * database-embed part, on top of the EMBED_PART_BUDGET_FRACTION headroom (#491).
	 *
	 * @var float
	 */
	private const EMBED_PART_MARGIN_SECONDS = 5.0;

	/**
	 * Get the learned seconds-per-MB for a part close (ZipArchive::close() et al).
	 *
	 * @since 1.0.0
	 * @return float Seconds per MB.
	 */
	public static function get_close_seconds_per_mb(): float {
		return self::get_seconds_per_mb( self::CLOSE_OPTION_KEY );
	}

	/**
	 * Whether a real close-throughput sample has ever been recorded on this host.
	 *
	 * Get_close_seconds_per_mb() always returns a usable value (falling back to
	 * DEFAULT_SECONDS_PER_MB when nothing has been recorded yet), so this is the
	 * only way for a caller (e.g. the #521 "explain this recommendation" panel) to
	 * tell a real measurement apart from the conservative default.
	 *
	 * @since 1.0.0
	 * @return bool True once at least one close duration has been recorded.
	 */
	public static function has_measured_close_throughput(): bool {
		return (float) \get_option( self::CLOSE_OPTION_KEY, 0.0 ) > 0.0;
	}

	/**
	 * Number of accepted close-duration samples ever recorded on this host.
	 *
	 * Counts real timed closes only. The Auto-detect probe seed
	 * (seed_close_throughput_from_probe()) deliberately does not advance this, which
	 * is what lets every consumer tell a synthetic starting point apart from backup
	 * evidence (#963).
	 *
	 * @since 1.0.0
	 * @return int Sample count.
	 */
	public static function get_close_sample_count(): int {
		return (int) \get_option( self::CLOSE_SAMPLE_COUNT_OPTION_KEY, 0 );
	}

	/**
	 * Seed the learned close rate from the Auto-detect zip-close probe (#666), without
	 * claiming a real observation for it (#963).
	 *
	 * The seeding itself is good: it starts a host's very first job from a realistic
	 * rate instead of the uncalibrated DEFAULT_SECONDS_PER_MB, and the #666 probe times
	 * a genuine ZipArchive close on the same basis record_close_duration() uses, so it
	 * is far better evidence than the burst-write probe it replaced. What it is *not*
	 * is sustained throughput observed across real backups -- the specific claim #610
	 * reserves the `measured` label for. Recording no sample keeps the two
	 * distinguishable: a positive rate with a zero sample count is, uniquely, a seed.
	 *
	 * @since 1.39.1
	 *
	 * @param int   $bytes   Basis bytes the probe's close rewrote.
	 * @param float $seconds Wall-clock seconds that close took.
	 * @return bool True when the seed was accepted and the rate updated.
	 */
	public static function seed_close_throughput_from_probe( int $bytes, float $seconds ): bool {
		return self::record_duration( self::CLOSE_OPTION_KEY, $bytes, $seconds );
	}

	/**
	 * Whether this host's learned close rate came only from the Auto-detect probe seed,
	 * with no real timed close behind it yet (#963).
	 *
	 * False when no rate exists at all -- "nothing measured" and "seeded" are different
	 * claims, and only the latter should be labelled `probe_seeded`.
	 *
	 * @since 1.39.1
	 * @return bool True when a rate exists but no real close sample does.
	 */
	public static function close_throughput_is_probe_seed_only(): bool {
		return self::has_measured_close_throughput() && 0 === self::get_close_sample_count();
	}

	/**
	 * Whether enough close samples have been recorded for the learned rate to be
	 * trusted mid-job, not just at the start of the next job (#665).
	 *
	 * @since 1.0.0
	 * @return bool True once MID_JOB_STABILITY_SAMPLE_COUNT samples have been recorded.
	 */
	public static function has_stable_close_estimate(): bool {
		return self::get_close_sample_count() >= self::MID_JOB_STABILITY_SAMPLE_COUNT;
	}

	/**
	 * Get the learned seconds-per-MB for a database embed (add_file + end_batch).
	 *
	 * @since 1.0.0
	 * @return float Seconds per MB.
	 */
	public static function get_embed_seconds_per_mb(): float {
		return self::get_seconds_per_mb( self::EMBED_OPTION_KEY );
	}

	/**
	 * Estimate how long an operation on the given number of bytes will take.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes          Bytes the operation will act on.
	 * @param float $seconds_per_mb Seconds-per-MB rate (from get_close_seconds_per_mb() or get_embed_seconds_per_mb()).
	 * @return float Estimated seconds.
	 */
	public static function estimate_seconds( int $bytes, float $seconds_per_mb ): float {
		if ( $bytes <= 0 || $seconds_per_mb <= 0.0 ) {
			return 0.0;
		}
		return ( $bytes / ( 1024 * 1024 ) ) * $seconds_per_mb;
	}

	/**
	 * Compute the part-size ceiling that keeps a single close-then-check rewrite
	 * (SplittingTrait::end_batch()) within a safe fraction of the current slice's
	 * time budget, given this host's measured close throughput (#518).
	 *
	 * This answers "can one close ever fit inside a fresh slice's usable budget?" —
	 * a safety question. It is the tighter of two independent objectives combined by
	 * compute_max_part_bytes(); see that method for the throughput objective it is
	 * paired with (#664).
	 *
	 * The derivation budgets against the slice's *usable* time — the budget minus
	 * the per-slice startup overhead and the safety margin the remaining-time gate
	 * (ResumptionManager::exceeds_budget_for()) adds — not the full slice budget.
	 * Budgeting against the full slice sized parts whose close could never pass the
	 * gate that would actually run it, one ingredient of the #545 livelock (#552).
	 *
	 * @since 1.0.0
	 *
	 * @param float $slice_budget_seconds Current slice's time budget in seconds.
	 * @return int Safety-derived part-size ceiling in bytes, or 0 when no meaningful
	 *             budget exists to derive one from.
	 */
	public static function compute_safety_cap_bytes( float $slice_budget_seconds ): int {
		$seconds_per_mb = self::get_close_seconds_per_mb();
		if ( $slice_budget_seconds <= 0.0 || $seconds_per_mb <= 0.0 ) {
			return 0;
		}

		$tolerance_seconds = self::close_fit_tolerance_seconds( $slice_budget_seconds );
		$usable_seconds    = self::usable_fresh_slice_seconds( $tolerance_seconds ) * self::PART_CAP_BUDGET_FRACTION;
		$cap_bytes         = (int) ( ( $usable_seconds / $seconds_per_mb ) * 1024 * 1024 );
		return max( self::MIN_PART_CAP_BYTES, $cap_bytes );
	}

	/**
	 * The seconds to actually budget the close-fit safety question against —
	 * not necessarily $slice_budget_seconds itself (#989).
	 *
	 * $slice_budget_seconds paces *hand-off cadence* (ResumptionManager) and can
	 * be a saved `resumption_slice_seconds` setting that predates this host's
	 * real, since-learned tolerance — the #680 field case: a host with
	 * max_execution_time=0 and a kill window that has *never* fired was still
	 * capped at ~25 MB because the saved slice was 45 s, when the host had
	 * separately been observed (HostPerformanceProfile) tolerating 152 s
	 * slices. #739's policy is to honour the configured archive size unless a
	 * close would cause a *serious, evidenced* failure — a stale pacing
	 * setting predicting a failure nothing has actually shown is not that
	 * evidence.
	 *
	 * Same precedence order HostCapabilityDetector::calculate_effective_window()
	 * and TaskManager::create_job() already use for the analogous "how long
	 * does this host actually tolerate a request" question (#726):
	 *
	 * 1. Start from the pacing slice.
	 * 2. A fresh tolerated window is a lower bound — this host ran at least
	 *    that long and handed off voluntarily — so it can only raise the
	 *    budget further, never lower it below what has already been proven
	 *    to work.
	 * 3. A fresh kill window is an observed ceiling and overrides everything
	 *    above: proof the host kills at (or before) that point outranks any
	 *    lower bound, because only a kill can actually cost a slice. This is
	 *    the sanctioned auto-shrink path #739 keeps — it now fires from an
	 *    observed kill instead of a predicted one.
	 *
	 * A brand-new host with no tolerated-window evidence yet still budgets
	 * against the pacing slice, exactly as before #989 — this only widens the
	 * budget where real host-tolerance evidence has actually been recorded,
	 * which a fresh host earns quickly: record_tolerated_window_sample() fires
	 * from any slice that hands off voluntarily after using most of its
	 * budget, so the very first few resumptions of a job already start
	 * building it.
	 *
	 * Deliberately does not also treat "no PHP execution-time limit reported"
	 * as evidence on its own (unlike calculate_effective_window()'s auto-detect
	 * suggestion): PHP CLI reports max_execution_time=0 by default, which is
	 * indistinguishable from a genuinely unrestricted production host from this
	 * value alone — auto-detect's one-off suggestion accepts that ambiguity for
	 * a recommendation a human reviews, but a value silently widening every
	 * slice's safety cap should not rest on it.
	 *
	 * Public since #961 for the same reason close_fit_tolerance_basis() is: a cap
	 * derived here is only valid for the number of seconds it was derived against, so
	 * the surfaces that persist the cap (FileBackup's effective_limits, and through it
	 * HostPerformanceProfile) have to persist that number with it -- otherwise a later
	 * consumer that changes the slice replays a value from a different regime.
	 *
	 * @since 1.36.3
	 *
	 * @param float $slice_budget_seconds Current slice's pacing budget in seconds.
	 * @return float Seconds to budget the close-fit safety question against.
	 */
	public static function close_fit_tolerance_seconds( float $slice_budget_seconds ): float {
		return self::describe_close_fit_tolerance( $slice_budget_seconds )['seconds'];
	}

	/**
	 * Which basis close_fit_tolerance_seconds() actually used for the current
	 * slice, so callers can name the mechanism in the job-log disclosure line
	 * when the safety cap binds (#739 rule 3, refined by #989) instead of
	 * always describing it as "this slice's time budget" — misleading once
	 * that budget can come from a learned tolerance rather than the pacing
	 * slice.
	 *
	 * @since 1.36.3
	 *
	 * @param float $slice_budget_seconds Current slice's pacing budget in seconds.
	 * @return string One of the CLOSE_FIT_BASIS_* constants.
	 */
	public static function close_fit_tolerance_basis( float $slice_budget_seconds ): string {
		return self::describe_close_fit_tolerance( $slice_budget_seconds )['basis'];
	}

	/**
	 * Human-readable phrase naming a CLOSE_FIT_BASIS_* mechanism, shared by every
	 * surface that discloses which evidence bound a part-size cap (#989): the
	 * job-log line (FileBackup) and the Settings-page "capped by ..." disclosure
	 * (#1027) must describe the same mechanism identically rather than drifting
	 * into two different wordings for one fact.
	 *
	 * @since 1.37.2
	 *
	 * @param string $basis One of the CLOSE_FIT_BASIS_* constants (unrecognised values fall back to the pacing-slice phrase).
	 * @return string Human-readable phrase.
	 */
	public static function close_fit_basis_phrase( string $basis ): string {
		$phrases = [
			self::CLOSE_FIT_BASIS_KILL_WINDOW      => __( 'a close at the configured size would not fit before this host has been observed to kill a slice', 'backupridge' ),
			self::CLOSE_FIT_BASIS_TOLERATED_WINDOW => __( 'a close at the configured size would not fit within the longest slice this host has been observed to complete', 'backupridge' ),
			self::CLOSE_FIT_BASIS_PACING_SLICE     => __( 'a single close at the configured size would not fit this slice\'s time budget', 'backupridge' ),
		];

		return $phrases[ $basis ] ?? $phrases[ self::CLOSE_FIT_BASIS_PACING_SLICE ];
	}

	/**
	 * Shared derivation behind close_fit_tolerance_seconds() and
	 * close_fit_tolerance_basis(), so the two can never disagree about which
	 * candidate actually won for the same inputs.
	 *
	 * @param float $slice_budget_seconds Current slice's pacing budget in seconds.
	 * @return array{seconds: float, basis: string}
	 */
	private static function describe_close_fit_tolerance( float $slice_budget_seconds ): array {
		$seconds = $slice_budget_seconds;
		$basis   = self::CLOSE_FIT_BASIS_PACING_SLICE;

		$tolerated = HostPerformanceProfile::get_fresh_tolerated_window_seconds();
		if ( null !== $tolerated && $tolerated > $seconds ) {
			$seconds = (float) $tolerated;
			$basis   = self::CLOSE_FIT_BASIS_TOLERATED_WINDOW;
		}

		$kill_window = HostPerformanceProfile::get_fresh_kill_window_seconds();
		if ( null !== $kill_window ) {
			$seconds = (float) $kill_window;
			$basis   = self::CLOSE_FIT_BASIS_KILL_WINDOW;
		}

		return [
			'seconds' => $seconds,
			'basis'   => $basis,
		];
	}

	/**
	 * Compute the effective part-size ceiling: the configured max, tightened only
	 * by the safety cap above (#739 policy decision).
	 *
	 * Prior to #739 this also layered a throughput objective (#664/#689) that let
	 * measured close throughput undercut a user's configured max whenever doing so
	 * minimised total close work — collapsing to MIN_PART_CAP_BYTES on any measured
	 * host under the (still-accurate for local destinations, #692) no-fixed-cost
	 * model. That silently overrode an explicit operator choice: a #739 field case
	 * had a user's own 50 MB undercut to the 25 MB floor with no failure involved.
	 * The policy decided on #739 is that the configured size — default or
	 * user-chosen — is honoured; a larger archive (fewer parts) can be the
	 * operator's deliberate preference even when a smaller one would close faster.
	 * The throughput objective's derivation (throughput_target_bytes()) still runs;
	 * it just no longer binds here. It is repurposed as a settings-dashboard
	 * *recommendation* source instead — see recommended_part_size_bytes() — never
	 * auto-applied (#668's rule).
	 *
	 * The safety cap remains: it is not an optimisation, it is the ceiling that
	 * keeps a single close from overrunning what a slice can ever complete (#518),
	 * and automatic narrowing for that reason — plus the #545/#580 reactive
	 * rotations layered on top of it elsewhere — stays in place as one of #739's
	 * sanctioned "serious issue" exceptions to honouring the configured size.
	 *
	 * @since 1.0.0
	 *
	 * @param float $slice_budget_seconds Current slice's time budget in seconds.
	 * @param int   $user_max_bytes       User-configured max part size in bytes; 0 means the
	 *                                    user requested no size-based ceiling, in which case
	 *                                    the safety cap alone applies.
	 * @return int Effective part-size ceiling in bytes.
	 */
	public static function compute_max_part_bytes( float $slice_budget_seconds, int $user_max_bytes ): int {
		$safety_cap = self::compute_safety_cap_bytes( $slice_budget_seconds );
		if ( $safety_cap <= 0 ) {
			return $user_max_bytes;
		}

		if ( $user_max_bytes <= 0 ) {
			return $safety_cap;
		}

		return min( $user_max_bytes, $safety_cap );
	}

	/**
	 * Whether an effective part-size ceiling is pinned to MIN_PART_CAP_BYTES (#742).
	 *
	 * Combined with part_size_bound_by() returning 'safety_cap' or
	 * 'throughput_objective_floor', this tells a caller that auto-detect has already
	 * narrowed the part size as far as it will go for this host -- a health-advisory
	 * remedy that points back at "Auto-detect host capabilities" would be misleading
	 * in that case, since there is nothing left for auto-detect to reduce.
	 *
	 * @since 1.0.0
	 *
	 * @param int $effective_max_size_bytes The effective ceiling compute_max_part_bytes() returned.
	 * @return bool
	 */
	public static function is_part_size_at_floor( int $effective_max_size_bytes ): bool {
		return $effective_max_size_bytes <= self::MIN_PART_CAP_BYTES;
	}

	/**
	 * The derived part size to *recommend* in the settings dashboard, or null when
	 * there is nothing worth recommending (#739).
	 *
	 * Prior to #739 this quantity (via the now-removed materiality_gated_throughput_target_bytes())
	 * fed compute_max_part_bytes() directly, letting measured evidence silently
	 * override the configured size. #739 retired that: the configured size is now
	 * always honoured by the binding path (see compute_max_part_bytes()), and this
	 * method is what the derivation is repurposed as instead — a value for a caller
	 * (SettingsDriftAdvisor) to offer through the advisory pipeline, never to apply
	 * automatically (#668's rule).
	 *
	 * Returns null until a real close has been timed (has_measured_close_throughput()) —
	 * an untimed host has no evidence to recommend anything from — or when the
	 * derived optimum equals $configured_bytes exactly (nothing to suggest).
	 *
	 * Materiality gate (#714, repurposed by #739 as the recommendation-significance
	 * threshold): a recommendation is only surfaced when closing a part at
	 * $configured_bytes and closing one at the derived target differ by more than
	 * MATERIALITY_MIN_CLOSE_SECONDS of estimated close time. This is symmetric —
	 * unlike the old binding-path gate, which only ever suppressed the "go smaller"
	 * direction, a recommendation to go *larger* (the #689 P* case on a fast host
	 * with real per-part overhead evidence) is equally worth suppressing when the
	 * saving per part is imperceptible.
	 *
	 * @since 1.0.0
	 *
	 * @param int $configured_bytes User-configured max part size in bytes; 0 means
	 *                               no size-based ceiling configured, in which case
	 *                               there is nothing to recommend against.
	 * @return int|null The recommended part size in bytes, or null when unmeasured,
	 *                  unchanged, or the difference is not material.
	 */
	public static function recommended_part_size_bytes( int $configured_bytes ): ?int {
		if ( $configured_bytes <= 0 || ! self::has_measured_close_throughput() ) {
			return null;
		}

		$target = self::throughput_target_bytes();
		if ( PHP_INT_MAX === $target || $target === $configured_bytes ) {
			return null;
		}

		$seconds_per_mb   = self::get_close_seconds_per_mb();
		$configured_close = self::estimate_seconds( $configured_bytes, $seconds_per_mb );
		$target_close     = self::estimate_seconds( $target, $seconds_per_mb );
		if ( \abs( $configured_close - $target_close ) <= self::MATERIALITY_MIN_CLOSE_SECONDS ) {
			return null;
		}

		return $target;
	}

	/**
	 * The throughput-optimal part size, per the model described on
	 * compute_max_part_bytes(). Returns PHP_INT_MAX (i.e. "no opinion") until a real
	 * close has been timed on this host, so an unmeasured host is governed by the
	 * safety cap alone.
	 *
	 * With measured close throughput but no trusted per-part overhead yet, this is
	 * #664's floor (under c_p = 0 smaller is always better). Once c_p and the flush
	 * increment B are both measured it is P* = √(2·B·c_p/k), floored at
	 * MIN_PART_CAP_BYTES (#689). Note this widens the effective cap relative to the
	 * interim floor, but never beyond compute_safety_cap_bytes() or the user's
	 * configured max — compute_max_part_bytes() still takes the min of all three, so
	 * the safety question and the throughput question stay separate (#664's
	 * structure, deliberately unchanged).
	 *
	 * @return int Throughput-optimal part size in bytes, or PHP_INT_MAX if unmeasured.
	 */
	public static function throughput_target_bytes(): int {
		return self::compute_throughput_optimum()['bytes'];
	}

	/**
	 * Whether throughput_target_bytes()'s current result is the MIN_PART_CAP_BYTES
	 * floor rather than a genuinely derived P* (#715).
	 *
	 * True both when no trusted per-part overhead exists yet (the #664 interim
	 * floor: unmeasured c_p keeps "smaller is always better") and when a real P* is
	 * derived but computes below the floor on a slow host (#689). False when close
	 * throughput has never been measured at all -- that case has no opinion
	 * (PHP_INT_MAX), which is not the same claim as "the objective is floored".
	 *
	 * Exists so callers disclosing the objective (FileBackup's part-size objective
	 * log line, #689/#715) can say "floored at X MB" instead of misrepresenting the
	 * floor constant as a derived optimum.
	 *
	 * @since 1.0.0
	 * @return bool True when the current throughput target is the floor value.
	 */
	public static function throughput_target_is_floored(): bool {
		return self::compute_throughput_optimum()['floored'];
	}

	/**
	 * The raw (pre-floor) P* computed from the model in compute_max_part_bytes(),
	 * or null when no such value could be computed at all -- either because close
	 * throughput has never been measured, or because a required input (per-part
	 * overhead, flush increment) is itself unmeasured, so the formula never ran
	 * (#715).
	 *
	 * Exists purely for disclosure (the part-size objective log line): when
	 * throughput_target_is_floored() is true and this is non-null, the operator can
	 * be shown both the genuine derived value and the floor it was clamped to,
	 * instead of the floor alone.
	 *
	 * @since 1.0.0
	 * @return int|null Raw derived optimum in bytes, or null when unavailable.
	 */
	public static function throughput_target_raw_bytes(): ?int {
		return self::compute_throughput_optimum()['raw_bytes'];
	}

	/**
	 * Shared derivation behind throughput_target_bytes(), throughput_target_is_floored()
	 * and throughput_target_raw_bytes() (#715), so none of the three can ever
	 * disagree about whether a given result is a genuine derived optimum or the
	 * floor constant.
	 *
	 * @return array{bytes: int, floored: bool, raw_bytes: int|null} The (possibly
	 *                floor-clamped) target in bytes; whether it is the
	 *                MIN_PART_CAP_BYTES floor; and the raw pre-floor value, or null
	 *                when the formula could not run at all.
	 */
	private static function compute_throughput_optimum(): array {
		if ( ! self::has_measured_close_throughput() ) {
			return [
				'bytes'     => PHP_INT_MAX,
				'floored'   => false,
				'raw_bytes' => null,
			];
		}

		$part_overhead   = self::get_part_fixed_overhead_seconds();
		$increment_bytes = self::get_average_flush_increment_bytes();
		$seconds_per_mb  = self::get_close_seconds_per_mb();
		if ( $part_overhead <= 0.0 || $increment_bytes <= 0 || $seconds_per_mb <= 0.0 ) {
			return [
				'bytes'     => self::MIN_PART_CAP_BYTES,
				'floored'   => true,
				'raw_bytes' => null,
			];
		}

		$seconds_per_byte = $seconds_per_mb / ( 1024 * 1024 );
		$optimum_bytes    = (int) sqrt( ( 2.0 * $increment_bytes * $part_overhead ) / $seconds_per_byte );

		return [
			'bytes'     => max( self::MIN_PART_CAP_BYTES, $optimum_bytes ),
			'floored'   => $optimum_bytes < self::MIN_PART_CAP_BYTES,
			'raw_bytes' => $optimum_bytes,
		];
	}

	/**
	 * Which constraint actually bound the effective part-size ceiling that
	 * compute_max_part_bytes() would return for the same inputs (#715, re-scoped by #739).
	 *
	 * Mirrors compute_max_part_bytes()'s own selection without changing it. Since
	 * #739 removed the throughput objective from the binding path, only two reasons
	 * remain possible: the user's own configured value, or the safety cap narrowing
	 * it for a serious reason (#518) — never a throughput-objective variant, because
	 * that value no longer binds anything here.
	 *
	 * @since 1.0.0
	 *
	 * @param float $slice_budget_seconds Current slice's time budget in seconds.
	 * @param int   $user_max_bytes       User-configured max part size in bytes; 0 means no
	 *                                    size-based ceiling requested.
	 * @return string One of 'configured', 'safety_cap'.
	 */
	public static function part_size_bound_by( float $slice_budget_seconds, int $user_max_bytes ): string {
		$safety_cap = self::compute_safety_cap_bytes( $slice_budget_seconds );
		if ( $safety_cap <= 0 ) {
			return 'configured';
		}

		if ( $user_max_bytes > 0 && $user_max_bytes <= $safety_cap ) {
			return 'configured';
		}

		return 'safety_cap';
	}

	/**
	 * Record one completed per-part upload (part size + wall-clock seconds) to refine
	 * the per-part fixed-overhead estimate (#689).
	 *
	 * Feeds a least-squares fit of upload time against part size whose intercept is
	 * the per-part fixed cost c_p. Only real uploads may be recorded — never probes —
	 * preserving #610's probe-vs-measured trust boundary the same way
	 * record_close_duration() does for close throughput. Multi-destination jobs pool
	 * their samples: the pooled intercept approximates one destination's fixed cost,
	 * which *under*-counts the true per-part cost of a fan-out job — the conservative
	 * direction (a smaller c_p keeps the derived cap closer to the floor). A part
	 * whose upload resumed across slices records only the resumed remainder's time;
	 * the fit tolerates that as noise (many samples, decay, non-negative clamp)
	 * rather than trying to reconstruct the split.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes   Uploaded part size in bytes.
	 * @param float $seconds Wall-clock seconds the part's upload took.
	 * @return void
	 */
	public static function record_part_upload_duration( int $bytes, float $seconds ): void {
		if ( $bytes < self::MIN_SAMPLE_BYTES || $seconds <= 0.0 ) {
			return;
		}

		$size_mb = $bytes / ( 1024 * 1024 );

		$fit = \get_option( self::PART_UPLOAD_FIT_OPTION_KEY, [] );
		$fit = \is_array( $fit ) ? $fit : [];
		$fit = \array_merge(
			[
				'n'      => 0.0,
				'sum_s'  => 0.0,
				'sum_w'  => 0.0,
				'sum_ss' => 0.0,
				'sum_sw' => 0.0,
				'count'  => 0,
				'min_s'  => 0.0,
				'max_s'  => 0.0,
				'max_w'  => 0.0,
			],
			$fit
		);

		foreach ( [ 'n', 'sum_s', 'sum_w', 'sum_ss', 'sum_sw' ] as $key ) {
			$fit[ $key ] = (float) $fit[ $key ] * self::PART_OVERHEAD_DECAY;
		}

		// Decayed rather than overwritten outright, same as the regression sums above: a max
		// observed once should fade out over time instead of pinning the liveness timeout
		// (#1304) to a single freak sample for the option's whole lifetime.
		$fit['max_w'] = max( (float) $fit['max_w'] * self::PART_OVERHEAD_DECAY, $seconds );

		$fit['n']      += 1.0;
		$fit['sum_s']  += $size_mb;
		$fit['sum_w']  += $seconds;
		$fit['sum_ss'] += $size_mb * $size_mb;
		$fit['sum_sw'] += $size_mb * $seconds;
		$fit['count']   = (int) $fit['count'] + 1;
		$fit['min_s']   = ( (float) $fit['min_s'] > 0.0 ) ? min( (float) $fit['min_s'], $size_mb ) : $size_mb;
		$fit['max_s']   = max( (float) $fit['max_s'], $size_mb );

		\update_option( self::PART_UPLOAD_FIT_OPTION_KEY, $fit, false );
	}

	/**
	 * The fitted per-part fixed upload overhead c_p in seconds, or 0.0 when there is
	 * no trustworthy estimate yet (#689).
	 *
	 * Untrustworthy means: fewer than PART_OVERHEAD_MIN_SAMPLES accepted samples, or
	 * insufficient part-size spread for the regression to separate fixed from
	 * byte-proportional cost, or a degenerate/negative fit. Returning 0.0 makes
	 * throughput_target_bytes() keep the pre-#689 floor behavior — evidence-gated
	 * widening, never widening by default.
	 *
	 * @since 1.0.0
	 * @return float Per-part fixed overhead in seconds, or 0.0 when unmeasured.
	 */
	public static function get_part_fixed_overhead_seconds(): float {
		$fit = \get_option( self::PART_UPLOAD_FIT_OPTION_KEY, [] );
		if ( ! \is_array( $fit ) || (int) ( $fit['count'] ?? 0 ) < self::PART_OVERHEAD_MIN_SAMPLES ) {
			return 0.0;
		}

		$min_s = (float) ( $fit['min_s'] ?? 0.0 );
		$max_s = (float) ( $fit['max_s'] ?? 0.0 );
		if ( $min_s <= 0.0 || $max_s / $min_s < self::PART_OVERHEAD_MIN_SIZE_SPREAD ) {
			return 0.0;
		}

		$n      = (float) ( $fit['n'] ?? 0.0 );
		$sum_s  = (float) ( $fit['sum_s'] ?? 0.0 );
		$sum_w  = (float) ( $fit['sum_w'] ?? 0.0 );
		$sum_ss = (float) ( $fit['sum_ss'] ?? 0.0 );
		$sum_sw = (float) ( $fit['sum_sw'] ?? 0.0 );

		$denominator = ( $n * $sum_ss ) - ( $sum_s * $sum_s );
		if ( $denominator <= 1e-9 ) {
			return 0.0;
		}

		$intercept = ( ( $sum_w * $sum_ss ) - ( $sum_s * $sum_sw ) ) / $denominator;

		return (float) max( 0.0, min( self::MAX_PART_OVERHEAD_SECONDS, $intercept ) );
	}

	/**
	 * The decaying max observed whole-part upload wall-clock duration in seconds, or 0.0
	 * when there is no trustworthy sample yet (#1304).
	 *
	 * Unlike {@see get_part_fixed_overhead_seconds()}'s regression intercept -- which
	 * isolates a fixed per-part handshake cost from byte-proportional transfer time --
	 * this is the largest real part upload duration actually observed, decayed the same
	 * way the regression sums are so it tracks current host conditions rather than a
	 * lifetime record. It exists for callers that need "how long can one part
	 * legitimately take on this host right now", such as the parallel-upload
	 * coordinator's worker-liveness timeout: a fixed 180s threshold sits below the
	 * measured part cadence on an IO-throttled host, so a worker whose checkpoint is
	 * still growing gets judged lost purely because a single part outran a threshold
	 * with no relationship to this host's real transfer speed.
	 *
	 * Gated on the same minimum sample count as the fixed-overhead estimate: untrustworthy
	 * means fewer than PART_OVERHEAD_MIN_SAMPLES accepted samples.
	 *
	 * @since 1.42.4
	 * @return float Seconds, or 0.0 when unmeasured.
	 */
	public static function get_max_observed_part_seconds(): float {
		$fit = \get_option( self::PART_UPLOAD_FIT_OPTION_KEY, [] );
		if ( ! \is_array( $fit ) || (int) ( $fit['count'] ?? 0 ) < self::PART_OVERHEAD_MIN_SAMPLES ) {
			return 0.0;
		}

		return (float) max( 0.0, min( self::MAX_OBSERVED_PART_SECONDS, (float) ( $fit['max_w'] ?? 0.0 ) ) );
	}

	/**
	 * The learned average flush increment B in bytes (bytes buffered per close), or 0
	 * when no close has reported its increment yet (#689).
	 *
	 * @since 1.0.0
	 * @return int Average flush increment in bytes.
	 */
	public static function get_average_flush_increment_bytes(): int {
		return (int) (float) \get_option( self::FLUSH_INCREMENT_OPTION_KEY, 0.0 );
	}

	/**
	 * Whether closing a part of the given size cannot fit even a *fresh* slice's
	 * usable budget, under the learned close throughput (#545).
	 *
	 * Compute_max_part_bytes() floors its derived cap at MIN_PART_CAP_BYTES, so on a
	 * host slow enough that even a floor-sized part's close overruns the budget, a
	 * part can sit below the size-based split threshold while every slice's
	 * remaining-time check (ResumptionManager::exceeds_budget_for()) still refuses to
	 * close it — an unbounded reopen/append loop committing almost nothing per slice
	 * (the #545 livelock). This is the caller's signal to stop reopening such a part
	 * for append and rotate to a fresh one instead: unlike the remaining-time check,
	 * it is measured against a whole fresh slice's usable budget — the best case the
	 * gate can ever offer (full budget minus startup overhead and the gate's safety
	 * margin, see usable_fresh_slice_seconds()) — so a true here can never be cured
	 * by waiting for the next slice (#552). Deliberately *not* reduced by
	 * PART_CAP_BUDGET_FRACTION: rotation asks "can this close ever pass the gate",
	 * where a close is welcome to spend the entire usable window, whereas the cap
	 * sizes parts that must share their slice with other work.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $part_bytes           Current part size on disk in bytes.
	 * @param float $slice_budget_seconds A full slice's time budget in seconds.
	 * @return bool True when the estimated close exceeds the fresh-slice usable budget.
	 */
	public static function close_exceeds_fresh_slice_budget( int $part_bytes, float $slice_budget_seconds ): bool {
		if ( $part_bytes <= 0 || $slice_budget_seconds <= 0.0 ) {
			return false;
		}
		$usable_seconds = self::usable_fresh_slice_seconds( $slice_budget_seconds );
		return self::estimate_seconds( $part_bytes, self::get_close_seconds_per_mb() ) > $usable_seconds;
	}

	/**
	 * Whether reopening a part of the given size for append is estimated to spend more
	 * than MARGINAL_SPLIT_BUDGET_FRACTION of a fresh slice's usable budget on the close
	 * alone (#580).
	 *
	 * A strictly earlier-firing sibling of close_exceeds_fresh_slice_budget(): that
	 * check only catches a part so large its close can never fit *any* slice (the
	 * #545 livelock extreme). Well before that point, a part can already be a bad
	 * trade — most of every slice paying for the close, comparatively little of it
	 * left for the file(s) that close is nominally buying room for. This is the
	 * caller's signal to rotate on that basis alone, not just size or the fresh-slice
	 * extreme.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $part_bytes           Current part size on disk in bytes.
	 * @param float $slice_budget_seconds A full slice's time budget in seconds.
	 * @return bool True when the estimated close alone exceeds the marginal fraction
	 *              of the fresh-slice usable budget.
	 */
	public static function close_cost_exceeds_marginal_fraction( int $part_bytes, float $slice_budget_seconds ): bool {
		if ( $part_bytes <= 0 || $slice_budget_seconds <= 0.0 ) {
			return false;
		}
		$usable_seconds = self::usable_fresh_slice_seconds( $slice_budget_seconds );
		if ( $usable_seconds <= 0.0 ) {
			return false;
		}
		return self::estimate_seconds( $part_bytes, self::get_close_seconds_per_mb() ) > self::MARGINAL_SPLIT_BUDGET_FRACTION * $usable_seconds;
	}

	/**
	 * The time actually available for work in a fresh slice, as the remaining-time
	 * gate (ResumptionManager::exceeds_budget_for()) will see it (#552).
	 *
	 * A slice's nominal budget is never fully available to an uninterruptible
	 * operation: per-slice startup overhead (part reopen, scan-cache load) has
	 * already elapsed by the time any close can be gated, and the gate itself
	 * requires OPERATION_BUDGET_MARGIN_SECONDS of headroom on top of the estimate.
	 * Sizing decisions made against this reduced budget are consistent with the
	 * check that will later admit or refuse the operation; sizing against the full
	 * budget produced the #545 fixed point where a cap-sized part could never be
	 * closed under the model that produced the cap.
	 *
	 * @param float $slice_budget_seconds A full slice's time budget in seconds.
	 * @return float Usable seconds, floored at zero.
	 */
	private static function usable_fresh_slice_seconds( float $slice_budget_seconds ): float {
		return max(
			0.0,
			$slice_budget_seconds - self::SLICE_STARTUP_OVERHEAD_SECONDS - ResumptionManager::OPERATION_BUDGET_MARGIN_SECONDS
		);
	}

	/**
	 * Compute the target byte size for one part of a chunked database embed (#491).
	 *
	 * Sizes the part so estimate_seconds( part_bytes, get_embed_seconds_per_mb() ) plus
	 * EMBED_PART_MARGIN_SECONDS comfortably fits under EMBED_PART_BUDGET_FRACTION of the
	 * slice's remaining time budget, then clamps the result to
	 * [MIN_EMBED_PART_BYTES, MAX_EMBED_PART_BYTES].
	 *
	 * The chosen size must be frozen for the lifetime of a job (persisted as the
	 * db_embed_part_size checkpoint) so a resumption never recomputes a different part
	 * size mid-embed from a since-changed throughput estimate. Pass the checkpointed
	 * value back in as $frozen_part_size on every call after the first; it is returned
	 * unchanged and no fresh computation is performed.
	 *
	 * @since 1.0.0
	 *
	 * @param float $remaining_seconds Remaining time budget in the current slice.
	 * @param int   $frozen_part_size  Optional. Previously computed part size for this
	 *                                 job (the db_embed_part_size checkpoint value). When
	 *                                 greater than 0, it is returned as-is.
	 * @return int Target part size in bytes.
	 */
	public static function compute_embed_part_size( float $remaining_seconds, int $frozen_part_size = 0 ): int {
		if ( $frozen_part_size > 0 ) {
			return $frozen_part_size;
		}

		$usable_seconds = ( $remaining_seconds * self::EMBED_PART_BUDGET_FRACTION ) - self::EMBED_PART_MARGIN_SECONDS;
		if ( $usable_seconds <= 0.0 ) {
			return self::MIN_EMBED_PART_BYTES;
		}

		$seconds_per_mb = self::get_embed_seconds_per_mb();
		$target_bytes   = (int) ( ( $usable_seconds / $seconds_per_mb ) * 1024 * 1024 );

		return max( self::MIN_EMBED_PART_BYTES, min( self::MAX_EMBED_PART_BYTES, $target_bytes ) );
	}

	/**
	 * Record an observed part-close duration to refine future estimates.
	 *
	 * Libzip-style close() rewrites the whole part on disk, not just what was buffered
	 * since the last flush, so $bytes must be the part's on-disk size basis (current
	 * part size plus what this close is committing) — not the buffered amount alone.
	 * Passing only buffered bytes misattributes a large full-part rewrite to a small
	 * sample, which was the root cause of the #517 throughput death spiral.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes           Basis bytes for this close: the part's on-disk size that got
	 *                               rewritten (pre-close part size plus buffered bytes committed).
	 * @param float $seconds         Wall-clock seconds the close took.
	 * @param int   $increment_bytes Optional. The buffered bytes this close committed (the flush
	 *                               increment B), fed to the #689 part-size objective's average.
	 *                               0 (default) records no increment sample — e.g. a rotation
	 *                               close with nothing buffered.
	 * @return bool True when the sample was accepted (met MIN_SAMPLE_BYTES and had a
	 *              positive duration) and the learned rate updated; false otherwise, so
	 *              a caller can avoid feeding a rejected sample to a descriptive copy of
	 *              this rate elsewhere (e.g. HostPerformanceProfile, #665).
	 */
	public static function record_close_duration( int $bytes, float $seconds, int $increment_bytes = 0 ): bool {
		if ( ! self::record_duration( self::CLOSE_OPTION_KEY, $bytes, $seconds ) ) {
			return false;
		}
		\update_option( self::CLOSE_SAMPLE_COUNT_OPTION_KEY, self::get_close_sample_count() + 1, false );

		if ( $increment_bytes > 0 ) {
			// Same 60/40 latest-favoring blend as the throughput rates, so B tracks how
			// the flush cadence actually behaves on this host (size-tiered thresholds
			// plus the 20 s safety net) rather than any one job's configuration (#689).
			$existing = (float) \get_option( self::FLUSH_INCREMENT_OPTION_KEY, 0.0 );
			$blended  = ( $existing > 0.0 ) ? ( $existing * 0.6 + $increment_bytes * 0.4 ) : (float) $increment_bytes;
			\update_option( self::FLUSH_INCREMENT_OPTION_KEY, $blended, false );
		}

		return true;
	}

	/**
	 * Record an observed database-embed duration to refine future estimates.
	 *
	 * End_batch() rewrites the whole current archive part, the same as a plain close
	 * (see record_close_duration()), so $bytes must be that part's rewrite basis --
	 * its pre-close on-disk size plus the chunk this call is committing -- not the
	 * chunk's bytes alone. Billing only the chunk understates cost once a part has
	 * accumulated prior chunks (or was already large when the embed began), which was
	 * the root cause of the #577 crawl: a small chunk's genuinely large rewrite got
	 * attributed to just that chunk's size, driving the learned rate toward the
	 * MAX_SECONDS_PER_MB ceiling and collapsing compute_embed_part_size() to its floor.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes   Basis bytes for this embed: the part's on-disk size that
	 *                       got rewritten (pre-close part size plus the chunk committed).
	 * @param float $seconds Wall-clock seconds the add_file()+end_batch() pair took.
	 * @return void
	 */
	public static function record_embed_duration( int $bytes, float $seconds ): void {
		self::record_duration( self::EMBED_OPTION_KEY, $bytes, $seconds );
	}

	/**
	 * Read a learned seconds-per-MB rate, falling back to the conservative default.
	 *
	 * @param string $option_key Option key to read.
	 * @return float Seconds per MB.
	 */
	private static function get_seconds_per_mb( string $option_key ): float {
		$value = (float) \get_option( $option_key, 0.0 );
		return $value > 0.0 ? $value : self::DEFAULT_SECONDS_PER_MB;
	}

	/**
	 * Update a learned seconds-per-MB rate from a fresh observation.
	 *
	 * Weighted average favoring the latest sample (60/40) so the estimate adapts to
	 * changing host conditions without being destabilized by a single outlier.
	 *
	 * @param string $option_key Option key to update.
	 * @param int    $bytes      Bytes the observed operation acted on.
	 * @param float  $seconds    Wall-clock seconds the operation took.
	 * @return bool True when the sample was accepted and the rate updated.
	 */
	private static function record_duration( string $option_key, int $bytes, float $seconds ): bool {
		if ( $bytes < self::MIN_SAMPLE_BYTES || $seconds <= 0.0 ) {
			return false;
		}
		$observed = $seconds / ( $bytes / ( 1024 * 1024 ) );
		$existing = (float) \get_option( $option_key, 0.0 );
		$updated  = ( $existing > 0.0 ) ? ( $existing * 0.6 + $observed * 0.4 ) : $observed;
		$updated  = min( $updated, self::MAX_SECONDS_PER_MB );
		\update_option( $option_key, $updated, false );
		return true;
	}
}
