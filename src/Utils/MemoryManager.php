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
	 * Get this process's peak resident set size (VmHWM), in bytes.
	 *
	 * Unlike memory_get_usage(), this reflects actual OS-level memory the process has
	 * held at any point -- including buffers held by C extensions such as ZipArchive,
	 * which memory_get_usage() cannot see (#1313). Used for forensic profiling of the
	 * archive phase's real footprint, not for any live decision.
	 *
	 * @since 1.43.0
	 *
	 * @return int|null Peak RSS in bytes, or null when /proc/self/status is unreadable
	 *                   (e.g. non-Linux, or a restricted shared-hosting environment).
	 */
	public function get_peak_rss_bytes(): ?int {
		return $this->read_proc_field_kb( '/proc/self/status', 'VmHWM' );
	}

	/**
	 * Get host-wide available memory, in bytes, from /proc/meminfo's MemAvailable.
	 *
	 * This is the aggregate/account-wide signal PHP's own memory_limit cannot see
	 * (#1313): a CloudLinux LVE-capped account can exhaust its shared ceiling from the
	 * combined footprint of every concurrent process on the account (this PHP request,
	 * MySQL, other visitors' requests) while this process's own memory_limit still
	 * looks comfortable. On such hosts /proc/meminfo may already reflect the account's
	 * own ceiling rather than the physical server's full RAM.
	 *
	 * @since 1.43.0
	 *
	 * @return int|null Available bytes, or null when /proc/meminfo is unreadable.
	 */
	public function get_system_available_bytes(): ?int {
		return $this->read_proc_field_kb( '/proc/meminfo', 'MemAvailable' );
	}

	/**
	 * Get host-wide total memory, in bytes, from /proc/meminfo's MemTotal.
	 *
	 * @since 1.43.0
	 *
	 * @return int|null Total bytes, or null when /proc/meminfo is unreadable.
	 */
	public function get_system_total_bytes(): ?int {
		return $this->read_proc_field_kb( '/proc/meminfo', 'MemTotal' );
	}

	/**
	 * Whether host-wide available memory has dropped below a critical fraction of
	 * total (default 10%) -- the aggregate-pressure signal (#1313) that a per-process
	 * PHP memory_limit check cannot provide. Fails closed (false, no false alarm) when
	 * either figure is unavailable, e.g. on hosts where /proc/meminfo is unreadable
	 * (LiteSpeed, some shared hosting).
	 *
	 * @since 1.43.0
	 *
	 * @param float $threshold Fraction of total memory below which the host is
	 *                         considered critically low (default 0.10 = 10%).
	 * @return bool True when host-wide available memory is critically low.
	 */
	public function is_host_memory_critical( float $threshold = 0.10 ): bool {
		$available = $this->get_system_available_bytes();
		$total     = $this->get_system_total_bytes();
		if ( null === $available || null === $total || $total <= 0 ) {
			return false;
		}
		return ( $available / $total ) < $threshold;
	}

	/**
	 * Read one "Field:  <n> kB" line from a /proc pseudo-file and return it in bytes.
	 *
	 * @since 1.43.0
	 *
	 * @param string $path  Absolute /proc path (e.g. '/proc/meminfo').
	 * @param string $field Field name (e.g. 'MemAvailable').
	 * @return int|null Value in bytes, or null when the file is unreadable or the field is absent.
	 */
	private function read_proc_field_kb( string $path, string $field ): ?int {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- /proc pseudo-file; may become unreadable between the is_readable() check and here.
		$content = @file_get_contents( $path );
		if ( false === $content ) {
			return null;
		}
		return self::parse_proc_field_kb( $content, $field );
	}

	/**
	 * Parse a "Field:  <n> kB" line out of /proc-style content. Separated from
	 * read_proc_field_kb() so the parsing itself is unit-testable against fixture
	 * content without touching the filesystem.
	 *
	 * @since 1.43.0
	 *
	 * @param string $content Raw /proc pseudo-file content.
	 * @param string $field   Field name (e.g. 'MemAvailable').
	 * @return int|null Value in bytes, or null when the field is absent.
	 */
	private static function parse_proc_field_kb( string $content, string $field ): ?int {
		if ( ! preg_match( '/^' . preg_quote( $field, '/' ) . ':\s*(\d+)\s*kB/mi', $content, $matches ) ) {
			return null;
		}
		return (int) $matches[1] * 1024;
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
