<?php
/**
 * System clock implementation
 *
 * Provides real system time via PHP functions.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

use BackupRidge\Contracts\ClockInterface;

/**
 * System clock implementation
 */
class SystemClock implements ClockInterface {
	/**
	 * Get current Unix timestamp
	 *
	 * @return int Current Unix timestamp
	 */
	public function time(): int {
		return \time();
	}

	/**
	 * Get current Unix timestamp with microseconds
	 *
	 * @return float Current Unix timestamp with microseconds as float
	 */
	public function microtime(): float {
		return \microtime( true );
	}
}
