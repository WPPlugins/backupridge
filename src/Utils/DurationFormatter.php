<?php
/**
 * Duration formatting helper for backup logs.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Formats a whole number of seconds as a short human-readable duration.
 *
 * @since 1.0.0
 */
class DurationFormatter {

	/**
	 * Durations at or above this are reported as a single bounded string rather than
	 * a raw hour count (#548). Guards against a noisy ETA projection (e.g. built from
	 * a near-zero-throughput sample) surfacing as "178331h 25m" to a user — beyond
	 * this ceiling the exact figure is not meaningful signal anyway.
	 *
	 * @var int
	 */
	private const CAP_SECONDS = 7 * 24 * 60 * 60;

	/**
	 * Format seconds as a human-readable duration (e.g. "14m 22s", "2h 5m").
	 *
	 * Durations at or beyond {@see CAP_SECONDS} collapse to a single fixed string
	 * ("more than 7 days") instead of a raw hour count, so a noisy projection stays
	 * stable and bounded rather than swinging wildly minute to minute (#548).
	 *
	 * @since 1.0.0
	 *
	 * @param int $seconds Elapsed seconds.
	 * @return string Formatted duration.
	 */
	public static function format_seconds( int $seconds ): string {
		if ( $seconds >= self::CAP_SECONDS ) {
			return 'more than ' . (int) ( self::CAP_SECONDS / DAY_IN_SECONDS ) . ' days';
		}
		if ( $seconds < 60 ) {
			return $seconds . 's';
		}
		$minutes = (int) floor( $seconds / 60 );
		$secs    = $seconds % 60;
		if ( $minutes < 60 ) {
			return $minutes . 'm ' . $secs . 's';
		}
		$hours = (int) floor( $minutes / 60 );
		$mins  = $minutes % 60;
		return $hours . 'h ' . $mins . 'm';
	}
}
