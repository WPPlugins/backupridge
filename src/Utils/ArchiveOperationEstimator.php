<?php
/**
 * Throughput estimator for uninterruptible archive operations
 *
 * Learns how long ZipArchive-style close operations take on this host (seconds
 * per MB), persisted across resumptions/requests, so callers can predict whether
 * an impending close or database embed will fit in the remaining budget before
 * starting it (#478).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Archive operation throughput estimator
 *
 * @since 1.0.0
 */
class ArchiveOperationEstimator {

	/**
	 * Option key for the learned archive-part close throughput (seconds per MB).
	 *
	 * @var string
	 */
	private const CLOSE_OPTION_KEY = 'backupridge_archive_close_throughput';

	/**
	 * Option key for the learned database-embed throughput (seconds per MB).
	 *
	 * Tracked separately from close throughput: a database embed spans add_file()
	 * (read + compress) immediately followed by end_batch() with no checkpoint in
	 * between, so its per-MB cost is not the same operation as a plain part close.
	 *
	 * @var string
	 */
	private const EMBED_OPTION_KEY = 'backupridge_archive_embed_throughput';

	/**
	 * Conservative default seconds-per-MB used until a real observation is recorded.
	 * Chosen for a slow shared host (~0.5 MB/s); self-corrects once real closes are timed.
	 *
	 * @var float
	 */
	private const DEFAULT_SECONDS_PER_MB = 2.0;

	/**
	 * Minimum bytes for an observation to be recorded. Smaller closes are dominated
	 * by fixed overhead, not throughput, and would skew the per-MB estimate.
	 *
	 * @var int
	 */
	private const MIN_SAMPLE_BYTES = 100 * 1024;

	/**
	 * Get the learned seconds-per-MB for a part close (ZipArchive::close() et al).
	 *
	 * @since 1.0.0
	 * @return float Seconds per MB.
	 */
	public static function get_close_seconds_per_mb(): float {
		return self::get_seconds_per_mb( self::CLOSE_OPTION_KEY );
	}

	/**
	 * Get the learned seconds-per-MB for a database embed (add_file + end_batch).
	 *
	 * @since 1.0.0
	 * @return float Seconds per MB.
	 */
	public static function get_embed_seconds_per_mb(): float {
		return self::get_seconds_per_mb( self::EMBED_OPTION_KEY );
	}

	/**
	 * Estimate how long an operation on the given number of bytes will take.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes          Bytes the operation will act on.
	 * @param float $seconds_per_mb Seconds-per-MB rate (from get_close_seconds_per_mb() or get_embed_seconds_per_mb()).
	 * @return float Estimated seconds.
	 */
	public static function estimate_seconds( int $bytes, float $seconds_per_mb ): float {
		if ( $bytes <= 0 || $seconds_per_mb <= 0.0 ) {
			return 0.0;
		}
		return ( $bytes / ( 1024 * 1024 ) ) * $seconds_per_mb;
	}

	/**
	 * Record an observed part-close duration to refine future estimates.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes   Bytes closed (buffered/uncompressed size the close committed).
	 * @param float $seconds Wall-clock seconds the close took.
	 * @return void
	 */
	public static function record_close_duration( int $bytes, float $seconds ): void {
		self::record_duration( self::CLOSE_OPTION_KEY, $bytes, $seconds );
	}

	/**
	 * Record an observed database-embed duration to refine future estimates.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes   Database file size in bytes.
	 * @param float $seconds Wall-clock seconds the add_file()+end_batch() pair took.
	 * @return void
	 */
	public static function record_embed_duration( int $bytes, float $seconds ): void {
		self::record_duration( self::EMBED_OPTION_KEY, $bytes, $seconds );
	}

	/**
	 * Read a learned seconds-per-MB rate, falling back to the conservative default.
	 *
	 * @param string $option_key Option key to read.
	 * @return float Seconds per MB.
	 */
	private static function get_seconds_per_mb( string $option_key ): float {
		$value = (float) \get_option( $option_key, 0.0 );
		return $value > 0.0 ? $value : self::DEFAULT_SECONDS_PER_MB;
	}

	/**
	 * Update a learned seconds-per-MB rate from a fresh observation.
	 *
	 * Weighted average favoring the latest sample (60/40) so the estimate adapts to
	 * changing host conditions without being destabilized by a single outlier.
	 *
	 * @param string $option_key Option key to update.
	 * @param int    $bytes      Bytes the observed operation acted on.
	 * @param float  $seconds    Wall-clock seconds the operation took.
	 * @return void
	 */
	private static function record_duration( string $option_key, int $bytes, float $seconds ): void {
		if ( $bytes < self::MIN_SAMPLE_BYTES || $seconds <= 0.0 ) {
			return;
		}
		$observed = $seconds / ( $bytes / ( 1024 * 1024 ) );
		$existing = (float) \get_option( $option_key, 0.0 );
		$updated  = ( $existing > 0.0 ) ? ( $existing * 0.6 + $observed * 0.4 ) : $observed;
		\update_option( $option_key, $updated, false );
	}
}
