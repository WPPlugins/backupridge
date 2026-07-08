<?php
/**
 * Clock interface for time abstraction
 *
 * Allows mocking time-dependent code in tests.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Contracts;

/**
 * Clock interface
 */
interface ClockInterface {
	/**
	 * Get current Unix timestamp
	 *
	 * @return int Current Unix timestamp
	 */
	public function time(): int;

	/**
	 * Get current Unix timestamp with microseconds
	 *
	 * @return float Current Unix timestamp with microseconds as float
	 */
	public function microtime(): float;
}
