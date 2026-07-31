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
	 * Format seconds as a human-readable duration (e.g. "14m 22s", "2h 5m").
	 *
	 * @since 1.0.0
	 *
	 * @param int $seconds Elapsed seconds.
	 * @return string Formatted duration.
	 */
	public static function format_seconds( int $seconds ): string {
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
