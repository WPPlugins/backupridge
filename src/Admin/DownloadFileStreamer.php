<?php
/**
 * Streams a file to output with optional chunking and rate limiting.
 *
 * Used by the download backup handler for large files to avoid timeouts
 * and to allow configurable download rate limiting.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streaming large backup files requires direct readfile/fopen/fread.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit required for long-running download streams.

/**
 * Streams file content to a handle (e.g. php://output) with optional chunking and rate limit.
 *
 * @since 1.0.0
 */
class DownloadFileStreamer {

	/**
	 * Default chunk size for streaming (64 KB keeps peak RSS low on memory-constrained hosts).
	 *
	 * @var int
	 */
	private const DEFAULT_CHUNK = 65536;

	/**
	 * Flush + connection check interval: every N chunks (~8 MB at 64 KB).
	 *
	 * @var int
	 */
	private const CHUNKS_PER_FLUSH = 128;

	/**
	 * Stream file to the given handle.
	 *
	 * Cleans all output buffers, disables the execution time limit, and streams
	 * in small chunks with periodic flush + connection-abort checks.
	 *
	 * @since 1.0.0
	 *
	 * @param string        $path           Absolute path to the file.
	 * @param int           $file_size      File size in bytes.
	 * @param int           $rate_limit_kbs Rate limit in KB/s (0 = unlimited).
	 * @param resource|null $output_handle Optional. Stream handle to write to; default php://output (for testing pass a stream).
	 * @return void
	 */
	public function stream( string $path, int $file_size, int $rate_limit_kbs = 0, $output_handle = null ): void {
		$chunk_size     = (int) apply_filters( 'backupridge_download_chunk_size', self::DEFAULT_CHUNK );
		$rate_limit_kbs = (int) apply_filters( 'backupridge_download_rate_limit', $rate_limit_kbs );

		set_time_limit( 0 );

		$owns_handle = false;
		if ( null === $output_handle ) {
			// Pop only nested buffers (plugins); keep caller buffers (PHPUnit output capture, wp-admin).
			$ob_level_before = ob_get_level();
			while ( ob_get_level() > $ob_level_before ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
				if ( ! @ob_end_clean() ) {
					break;
				}
			}
			$output_handle = fopen( 'php://output', 'wb' );
			if ( false === $output_handle ) {
				return;
			}
			$owns_handle = true;
		}

		$is_output = $this->is_php_output( $output_handle );

		$effective_chunk = ( $rate_limit_kbs > 0 )
			? min( $chunk_size, $rate_limit_kbs * 1024 )
			: $chunk_size;

		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			if ( $owns_handle ) {
				fclose( $output_handle );
			}
			return;
		}

		$chunk_count = 0;
		while ( ! feof( $fh ) ) {
			$data = fread( $fh, $effective_chunk );
			if ( false === $data || '' === $data ) {
				break;
			}
			if ( ! $this->safe_write( $output_handle, $data ) ) {
				break;
			}
			++$chunk_count;

			if ( 0 === $chunk_count % self::CHUNKS_PER_FLUSH && $is_output ) {
				flush();
				if ( connection_aborted() ) {
					break;
				}
			}

			if ( $rate_limit_kbs > 0 ) {
				usleep( 1000000 );
			}
		}

		fclose( $fh );
		if ( $owns_handle && is_resource( $output_handle ) ) {
			fclose( $output_handle );
		}
	}

	/**
	 * Write data handling partial writes.
	 *
	 * @since 1.20.9
	 *
	 * @param resource $handle Stream handle.
	 * @param string   $data   Data to write.
	 *
	 * @return bool True on success, false on failure.
	 */
	private function safe_write( $handle, string $data ): bool {
		$length = strlen( $data );
		if ( 0 === $length ) {
			return true;
		}

		$offset = 0;
		while ( $offset < $length ) {
			$chunk   = substr( $data, $offset );
			$written = fwrite( $handle, $chunk );
			if ( false === $written || 0 === $written ) {
				return false;
			}
			$offset += $written;
		}

		return true;
	}

	/**
	 * Check whether a stream handle is php://output.
	 *
	 * @since 1.20.9
	 *
	 * @param resource $handle Stream handle.
	 *
	 * @return bool True if handle writes to php://output.
	 */
	private function is_php_output( $handle ): bool {
		if ( ! is_resource( $handle ) ) {
			return false;
		}
		$meta = stream_get_meta_data( $handle );
		return isset( $meta['uri'] ) && 'php://output' === $meta['uri'];
	}
}
