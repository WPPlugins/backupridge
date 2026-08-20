<?php
/**
 * Error handler utility
 *
 * Categorizes, logs, and tracks errors.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

/**
 * Error handler class
 */
class ErrorHandler {
	/**
	 * Error counts by category
	 *
	 * @var array<string, int>
	 */
	private $error_counts = [];

	/**
	 * Categorize an error
	 *
	 * @param string          $message   Error message.
	 * @param \Throwable|null $exception Optional exception.
	 * @return string Category: 'info', 'warning', 'error', 'disk', or 'critical'.
	 */
	public function categorize( string $message, ?\Throwable $exception = null ): string {
		// Checked ahead of the generic \RuntimeException branch below (DiskFullException
		// extends it) so a disk-full failure is greppable in logs and support bundles as
		// its own category rather than folded into generic 'error' (#1096).
		if ( $exception instanceof \BackupRidge\Utils\DiskFullException ) {
			return 'disk';
		}

		if ( null !== $exception ) {
			if ( $exception instanceof \Error ) {
				return 'critical';
			}
			if ( $exception instanceof \RuntimeException ) {
				return 'error';
			}
		}

		$lower_message = strtolower( $message );
		if ( strpos( $lower_message, 'disk is full' ) !== false || strpos( $lower_message, 'disk holding' ) !== false ) {
			return 'disk';
		}
		if ( strpos( $lower_message, 'fatal' ) !== false || strpos( $lower_message, 'critical' ) !== false ) {
			return 'critical';
		}
		if ( strpos( $lower_message, 'error' ) !== false || strpos( $lower_message, 'failed' ) !== false ) {
			return 'error';
		}
		if ( strpos( $lower_message, 'warning' ) !== false || strpos( $lower_message, 'skipped' ) !== false ) {
			return 'warning';
		}

		return 'info';
	}

	/**
	 * Log an error
	 *
	 * @param string          $category  Error category.
	 * @param string          $message   Error message.
	 * @param \Throwable|null $exception Optional exception.
	 * @return void
	 */
	public function log( string $category, string $message, ?\Throwable $exception = null ): void {
		$formatted = $this->format_error( $category, $message, $exception );
		// Skip writing to debug log during test runs to avoid cluttering output.
		$in_tests = ( defined( 'WP_TESTS_DIR' ) && WP_TESTS_DIR ) || getenv( 'WP_TESTS_DIR' ) || getenv( 'PHPUNIT' );
		if ( ! $in_tests && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( $formatted );
		}
		$this->error_counts[ $category ] = ( $this->error_counts[ $category ] ?? 0 ) + 1;
	}

	/**
	 * Get error count for a category
	 *
	 * @param string $category Error category.
	 * @return int Error count.
	 */
	public function get_error_count( string $category ): int {
		return $this->error_counts[ $category ] ?? 0;
	}

	/**
	 * Check if error count has exceeded threshold
	 *
	 * @param string $category Error category.
	 * @param int    $threshold Threshold count.
	 * @return bool True if exceeded.
	 */
	public function has_exceeded_threshold( string $category, int $threshold = 10 ): bool {
		return $this->get_error_count( $category ) > $threshold;
	}

	/**
	 * Format error message
	 *
	 * @param string          $category  Error category.
	 * @param string          $message   Error message.
	 * @param \Throwable|null $exception Optional exception.
	 * @return string Formatted error message.
	 */
	public function format_error( string $category, string $message, ?\Throwable $exception = null ): string {
		$timestamp = gmdate( 'c' );
		$formatted = "[{$timestamp}] [{$category}] {$message}";

		if ( null !== $exception ) {
			$backtrace  = $this->get_safe_backtrace( $exception );
			$formatted .= "\n" . $backtrace;
		}

		return $formatted;
	}

	/**
	 * Get safe backtrace from exception
	 *
	 * @param \Throwable $exception Exception.
	 * @return string Safe backtrace string.
	 */
	private function get_safe_backtrace( \Throwable $exception ): string {
		$trace = $exception->getTraceAsString();
		// Remove full paths for security.
		$trace = preg_replace( '/\/[^\s]+\.php/', '*.php', $trace );
		return $trace;
	}
}
