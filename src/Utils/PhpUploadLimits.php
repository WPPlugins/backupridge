<?php
/**
 * PHP INI limits for import backup (chunked Plupload) uploads.
 *
 * Derives a safe maximum chunk size from upload_max_filesize and post_max_size
 * so settings stay within what PHP will accept per request.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Computes effective import upload chunk limits from PHP configuration.
 *
 * @since 1.0.0
 */
class PhpUploadLimits {

	/**
	 * Estimated multipart overhead (fields, boundaries) in bytes.
	 *
	 * @var int
	 */
	private const MULTIPART_OVERHEAD_BYTES = 524288;

	/**
	 * Maximum chunk size allowed by plugin settings (MB).
	 *
	 * @var int
	 */
	private const PLUGIN_MAX_CHUNK_MB = 100;

	/**
	 * Parse a PHP ini size string (e.g. 8M, 512K, 1024) to bytes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Value from ini_get.
	 *
	 * @return int Bytes, or 0 if empty/invalid.
	 */
	public static function parse_ini_bytes( string $value ): int {
		$value = \trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}

		$last = \strtolower( \substr( $value, -1 ) );
		$num  = (int) $value;

		switch ( $last ) {
			case 'g':
				return $num * 1024 * 1024 * 1024;
			case 'm':
				return $num * 1024 * 1024;
			case 'k':
				return $num * 1024;
			default:
				// Numeric only: PHP documents this as bytes.
				return 0 < $num ? $num : 0;
		}
	}

	/**
	 * Effective maximum chunk size (MB) for dashboard import uploads.
	 *
	 * Single source of truth: min(per-file limit, POST body budget minus multipart overhead),
	 * capped at the plugin's maximum setting (100 MB).
	 *
	 * @since 1.0.0
	 *
	 * @param int $upload_bytes Bytes from upload_max_filesize (0 = treat as unlimited).
	 * @param int $post_bytes   Bytes from post_max_size (0 = treat as unlimited).
	 *
	 * @return int Megabytes between 1 and PLUGIN_MAX_CHUNK_MB.
	 */
	public static function effective_max_chunk_mb_from_bytes( int $upload_bytes, int $post_bytes ): int {
		$upload_budget = $upload_bytes > 0 ? $upload_bytes : PHP_INT_MAX;
		$post_budget   = $post_bytes > 0 ? \max( 0, $post_bytes - self::MULTIPART_OVERHEAD_BYTES ) : PHP_INT_MAX;
		$effective     = \min( $upload_budget, $post_budget );

		if ( $effective <= 0 || $effective >= PHP_INT_MAX ) {
			return self::PLUGIN_MAX_CHUNK_MB;
		}

		$mb = (int) \floor( $effective / ( 1024 * 1024 ) );

		return \max( 1, \min( self::PLUGIN_MAX_CHUNK_MB, $mb ) );
	}

	/**
	 * Read current PHP limits and return structured data for settings/UI.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Keys: upload_max_filesize, post_max_size (raw ini),
	 *                              upload_max_bytes, post_max_bytes, effective_max_chunk_mb.
	 */
	public static function get_import_chunk_limits(): array {
		$upload_ini = (string) \ini_get( 'upload_max_filesize' );
		$post_ini   = (string) \ini_get( 'post_max_size' );
		$upload_b   = self::parse_ini_bytes( $upload_ini );
		$post_b     = self::parse_ini_bytes( $post_ini );
		$eff_mb     = self::effective_max_chunk_mb_from_bytes( $upload_b, $post_b );

		return [
			'upload_max_filesize'    => $upload_ini,
			'post_max_size'          => $post_ini,
			'upload_max_bytes'       => $upload_b,
			'post_max_bytes'         => $post_b,
			'effective_max_chunk_mb' => $eff_mb,
		];
	}
}
