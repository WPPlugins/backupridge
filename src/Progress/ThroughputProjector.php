<?php
/**
 * Pure throughput/ETA projection math for the backup health advisor (#522).
 *
 * math can be unit tested directly, independent of a full backup run.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Class ThroughputProjector
 *
 * Aggregates per-slice throughput samples into a rolling rate and projects a
 * completion ETA from that rate and the remaining work.
 *
 * @since 1.0.0
 */
class ThroughputProjector {

	/**
	 * Compute the rolling files/min and bytes/min rate from recent throughput samples.
	 *
	 * Each sample represents one measured slice: the work done and wall-clock time
	 * spent since the previous sample. Aggregating sum(delta)/sum(duration) over the
	 * window (rather than averaging each sample's own rate) keeps the result correct
	 * even when samples span uneven durations.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{files_delta?: int, bytes_delta?: int, duration_seconds?: float}> $samples Chronological (oldest first) throughput samples.
	 * @param int                                                                               $window  Number of most recent samples to include (0 or negative = all).
	 * @return array{files_per_minute: float, bytes_per_minute: float}
	 */
	public static function rolling_throughput( array $samples, int $window = 5 ): array {
		if ( $window > 0 && count( $samples ) > $window ) {
			$samples = array_slice( $samples, -$window );
		}

		$files_total    = 0;
		$bytes_total    = 0;
		$duration_total = 0.0;

		foreach ( $samples as $sample ) {
			$files_total    += (int) ( $sample['files_delta'] ?? 0 );
			$bytes_total    += (int) ( $sample['bytes_delta'] ?? 0 );
			$duration_total += (float) ( $sample['duration_seconds'] ?? 0 );
		}

		if ( $duration_total <= 0 ) {
			return [
				'files_per_minute' => 0.0,
				'bytes_per_minute' => 0.0,
			];
		}

		return [
			'files_per_minute' => ( $files_total / $duration_total ) * 60.0,
			'bytes_per_minute' => ( $bytes_total / $duration_total ) * 60.0,
		];
	}

	/**
	 * Project the number of seconds remaining given a remaining amount of work and a rate.
	 *
	 * @since 1.0.0
	 *
	 * @param float $remaining_units Remaining units of work (bytes or files).
	 * @param float $units_per_minute Current rate, in units/min.
	 * @return int|null Projected seconds remaining, or null when the rate is zero/negative
	 *                  or there is nothing left to do.
	 */
	public static function project_eta_seconds( float $remaining_units, float $units_per_minute ): ?int {
		if ( $units_per_minute <= 0 || $remaining_units <= 0 ) {
			return null;
		}

		$minutes_remaining = $remaining_units / $units_per_minute;
		return (int) ceil( $minutes_remaining * 60.0 );
	}

	/**
	 * Whether a sample window carries enough evidence to project an ETA from (#548).
	 *
	 * A rate built from very few samples, or from samples spanning only a short
	 * wall-clock window, can swing by orders of magnitude between calls (e.g. one
	 * slice that committed 2 files vs. the next that committed 40). Requiring a
	 * minimum sample count *and* a minimum total duration before publishing an ETA
	 * keeps projections from being derived off effectively single-point data.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{duration_seconds?: float}> $samples             Chronological throughput samples.
	 * @param int                                         $min_samples         Minimum number of samples required.
	 * @param float                                       $min_duration_seconds Minimum total duration (seconds) the samples must span.
	 * @param int                                         $window              Number of most recent samples to consider (0 or negative = all), matching {@see rolling_throughput()}.
	 * @return bool
	 */
	public static function has_sufficient_evidence( array $samples, int $min_samples, float $min_duration_seconds, int $window = 0 ): bool {
		if ( $window > 0 && count( $samples ) > $window ) {
			$samples = array_slice( $samples, -$window );
		}

		if ( count( $samples ) < $min_samples ) {
			return false;
		}

		$duration_total = 0.0;
		foreach ( $samples as $sample ) {
			$duration_total += (float) ( $sample['duration_seconds'] ?? 0 );
		}

		return $duration_total >= $min_duration_seconds;
	}
}
