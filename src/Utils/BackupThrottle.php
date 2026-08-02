<?php
/**
 * Cooperative backup throttle
 *
 * Configurable inter-operation pacing (usleep-based) between file writes and
 * upload chunks, so a backup yields IO/CPU to live site traffic instead of
 * running flat-out. In-process and portable -- no privileged calls or shelled
 * out commands (proc_nice/ionice are tracked separately, #590) -- and
 * dovetails with the existing resumption slice model: a paused slice just
 * does less work per request, it never blocks past a single usleep() call
 * (#449/#589).
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Maps the user-facing "backup intensity" setting to a pause duration.
 *
 * @since 1.0.0
 */
class BackupThrottle {

	/**
	 * Pause duration in milliseconds per intensity level. 'unrestricted' is 0 (no pacing).
	 *
	 * @var array<string, int>
	 */
	private const PAUSE_MS_BY_INTENSITY = [
		'unrestricted' => 0,
		'light'        => 5,
		'moderate'     => 20,
		'aggressive'   => 50,
	];

	/**
	 * Get the pause duration for an intensity level, in microseconds (usleep() units).
	 *
	 * Unknown/unrecognized intensities pause 0 -- a stale or corrupt setting value must
	 * never silently throttle a backup.
	 *
	 * @since 1.0.0
	 *
	 * @param string $intensity One of 'unrestricted', 'light', 'moderate', 'aggressive'.
	 * @return int Pause duration in microseconds.
	 */
	public static function pause_microseconds( string $intensity ): int {
		return ( self::PAUSE_MS_BY_INTENSITY[ $intensity ] ?? 0 ) * 1000;
	}

	/**
	 * Pause for the configured intensity, if any. No-op for 'unrestricted' or an
	 * unrecognized value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $intensity One of 'unrestricted', 'light', 'moderate', 'aggressive'.
	 * @return void
	 */
	public static function maybe_pause( string $intensity ): void {
		$micro = self::pause_microseconds( $intensity );
		if ( $micro > 0 ) {
			\usleep( $micro );
		}
	}
}
