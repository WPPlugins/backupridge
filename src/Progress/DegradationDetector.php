<?php
/**
 * Pure throughput-degradation detection math for the backup health advisor (#522).
 *
 * Detects the field-case signature from epic #516: sustained decay in per-slice
 * throughput (e.g. 4.7 -> 2.1 files/min) caused by the O(part-size) archive-rewrite
 * class of problem, even while the job is still technically making progress and the
 * ETA is still technically finite.
 *
 * be unit tested directly with a synthetic series, independent of a full backup run.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Class DegradationDetector
 *
 * @since 1.0.0
 */
class DegradationDetector {

	/**
	 * Default ratio of recent-average to earlier-average throughput below which the
	 * series is considered decaying (recent throughput dropped by at least 30%).
	 *
	 * @since 1.0.0
	 * @var float
	 */
	public const DEFAULT_DECAY_RATIO_THRESHOLD = 0.7;

	/**
	 * Minimum number of samples required before a verdict is possible. Fewer samples
	 * than this cannot distinguish normal slice-to-slice noise from real decay.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const DEFAULT_MIN_SAMPLES = 4;

	/**
	 * Minimum fraction of consecutive samples that must be non-increasing for the
	 * decay to be considered "sustained" rather than a single noisy dip.
	 *
	 * @since 1.0.0
	 * @var float
	 */
	public const DEFAULT_CONSISTENCY_THRESHOLD = 0.6;

	/**
	 * Determine whether a throughput series shows sustained degradation.
	 *
	 * Compares the average of the earlier half of the series to the average of the
	 * most recent half; a ratio at or below $decay_ratio_threshold flags a candidate
	 * decay. To rule out a single bad slice that immediately recovers, the decay must
	 * also be "sustained": at least $consistency_threshold of consecutive sample-pairs
	 * must be non-increasing.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, float|int> $rate_series             Chronological (oldest first) throughput values (e.g. files/min).
	 * @param float                 $decay_ratio_threshold    Recent/earlier average ratio at/below which decay is flagged.
	 * @param int                   $min_samples              Minimum series length required to produce a verdict.
	 * @param float                 $consistency_threshold    Minimum fraction of non-increasing consecutive steps required.
	 * @return bool True when sustained degradation is detected.
	 */
	public static function is_degrading(
		array $rate_series,
		float $decay_ratio_threshold = self::DEFAULT_DECAY_RATIO_THRESHOLD,
		int $min_samples = self::DEFAULT_MIN_SAMPLES,
		float $consistency_threshold = self::DEFAULT_CONSISTENCY_THRESHOLD
	): bool {
		$rate_series = array_values( $rate_series );
		$count       = count( $rate_series );

		if ( $count < $min_samples ) {
			return false;
		}

		$half         = (int) floor( $count / 2 );
		$early_slice  = array_slice( $rate_series, 0, $half );
		$recent_slice = array_slice( $rate_series, $count - $half );

		$early_avg = array_sum( $early_slice ) / count( $early_slice );
		if ( $early_avg <= 0 ) {
			return false;
		}

		$recent_avg = array_sum( $recent_slice ) / count( $recent_slice );
		$ratio      = $recent_avg / $early_avg;

		if ( $ratio > $decay_ratio_threshold ) {
			return false;
		}

		$non_increasing_steps = 0;
		for ( $i = 1; $i < $count; $i++ ) {
			if ( $rate_series[ $i ] <= $rate_series[ $i - 1 ] ) {
				++$non_increasing_steps;
			}
		}
		$consistency = $non_increasing_steps / ( $count - 1 );

		return $consistency >= $consistency_threshold;
	}
}
