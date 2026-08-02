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
	 * A full-part rewrite's cost is ≈f(part_disk_size) (#517), so a static
	 * user-configured max part size has no way to account for a slow host or a short
	 * kill window: a part that fits the byte ceiling can still take longer to close
	 * than a slice allows. This derives a dynamic ceiling from measured throughput
	 * and the slice's own budget instead, and returns whichever ceiling (the user's
	 * or the derived one) is tighter. Callers recompute this once per slice, so a
	 * kill window that shrinks mid-job (#402) tightens the cap along with it.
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
	 * @param int   $user_max_bytes       User-configured max part size in bytes; 0 means the
	 *                                    user requested no size-based ceiling, in which case
	 *                                    the derived cap alone applies.
	 * @return int Effective part-size ceiling in bytes.
	 */
	public static function compute_max_part_bytes( float $slice_budget_seconds, int $user_max_bytes ): int {
		$seconds_per_mb = self::get_close_seconds_per_mb();
		if ( $slice_budget_seconds <= 0.0 || $seconds_per_mb <= 0.0 ) {
			return $user_max_bytes;
		}

		$usable_seconds = self::usable_fresh_slice_seconds( $slice_budget_seconds ) * self::PART_CAP_BUDGET_FRACTION;
		$cap_bytes      = (int) ( ( $usable_seconds / $seconds_per_mb ) * 1024 * 1024 );
		$cap_bytes      = max( self::MIN_PART_CAP_BYTES, $cap_bytes );

		if ( $user_max_bytes <= 0 ) {
			return $cap_bytes;
		}

		return min( $user_max_bytes, $cap_bytes );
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
	 * @param int   $bytes   Basis bytes for this close: the part's on-disk size that got
	 *                       rewritten (pre-close part size plus buffered bytes committed).
	 * @param float $seconds Wall-clock seconds the close took.
	 * @return void
	 */
	public static function record_close_duration( int $bytes, float $seconds ): void {
		self::record_duration( self::CLOSE_OPTION_KEY, $bytes, $seconds );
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
	 * @return void
	 */
	private static function record_duration( string $option_key, int $bytes, float $seconds ): void {
		if ( $bytes < self::MIN_SAMPLE_BYTES || $seconds <= 0.0 ) {
			return;
		}
		$observed = $seconds / ( $bytes / ( 1024 * 1024 ) );
		$existing = (float) \get_option( $option_key, 0.0 );
		$updated  = ( $existing > 0.0 ) ? ( $existing * 0.6 + $observed * 0.4 ) : $observed;
		$updated  = min( $updated, self::MAX_SECONDS_PER_MB );
		\update_option( $option_key, $updated, false );
	}
}
