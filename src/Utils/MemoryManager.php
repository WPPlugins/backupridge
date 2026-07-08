<?php
/**
 * Memory manager for backup operations
 *
 * Manages PHP memory limits and batch size suggestions.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

/**
 * Memory manager class
 */
class MemoryManager {
	/**
	 * Attempt to increase PHP memory limit to 256 MB
	 *
	 * @return void
	 */
	public function attempt_increase_limit(): void {
		$current = $this->get_memory_limit_bytes();
		$target  = 256 * 1024 * 1024; // 256 MB.

		if ( $current < $target ) {
			wp_raise_memory_limit( 'admin' );
		}
	}

	/**
	 * Get memory limit in bytes
	 *
	 * @return int Memory limit in bytes.
	 */
	public function get_memory_limit_bytes(): int {
		$limit = ini_get( 'memory_limit' );
		if ( '-1' === $limit ) {
			return -1; // Unlimited.
		}
		return $this->parse_size( $limit );
	}

	/**
	 * Get current memory usage
	 *
	 * @return int Current memory usage in bytes.
	 */
	public function get_current_usage(): int {
		return memory_get_usage( true );
	}

	/**
	 * Get available memory
	 *
	 * @return int Available memory in bytes.
	 */
	public function get_available(): int {
		$limit = $this->get_memory_limit_bytes();
		if ( $limit <= 0 ) {
			return PHP_INT_MAX; // Unlimited.
		}
		return max( 0, $limit - $this->get_current_usage() );
	}

	/**
	 * Check if memory is running low (less than 20% remaining)
	 *
	 * @return bool True if memory is low.
	 */
	public function is_memory_low(): bool {
		$limit = $this->get_memory_limit_bytes();
		if ( $limit <= 0 ) {
			return false; // Unlimited.
		}
		$usage = $this->get_current_usage();
		return ( $usage / $limit ) > 0.80;
	}

	/**
	 * Suggest a batch size based on available memory
	 *
	 * @param int $default_size Default batch size.
	 * @param int $item_size_estimate Estimated size per item in bytes.
	 * @return int Suggested batch size.
	 */
	public function suggest_batch_size( int $default_size, int $item_size_estimate ): int {
		if ( $this->is_memory_low() ) {
			$available = $this->get_available();
			$safe      = (int) ( $available * 0.5 ); // Use at most 50% of remaining.
			$suggested = max( 1, (int) floor( $safe / max( 1, $item_size_estimate ) ) );
			return min( $suggested, $default_size );
		}
		return $default_size;
	}

	/**
	 * Parse size string to bytes
	 *
	 * @param string $size Size string (e.g., '128M', '2G', '512K').
	 * @return int Size in bytes.
	 */
	private function parse_size( string $size ): int {
		$unit = strtolower( substr( trim( $size ), -1 ) );
		$val  = (int) $size;
		switch ( $unit ) {
			case 'g':
				return $val * 1024 * 1024 * 1024;
			case 'm':
				return $val * 1024 * 1024;
			case 'k':
				return $val * 1024;
			default:
				return $val;
		}
	}
}
