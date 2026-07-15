<?php
/**
 * Shared read-only ZIP entry counter, used by all ZIP-format archive handlers
 * to verify a finished part's contents regardless of which writer produced it.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Counts entries in a finished ZIP part without assuming which extension wrote it.
 *
 * ZipArchiveHandler, BinZipHandler, and PclZipHandler all produce standard ZIP files,
 * but the PHP ZipArchive extension (used here to read) is not guaranteed to be present
 * on every host — it is precisely the reason BinZipHandler/PclZipHandler exist as
 * fallback writers. Reading falls back to the WordPress-bundled pure-PHP PclZip class
 * so verification works on any host that could have written the archive in the first
 * place.
 *
 * @since 1.0.0
 */
class ZipEntryCounter {

	/**
	 * Count entries in a ZIP file, read-only.
	 *
	 * @param string $part_path Path to the ZIP file.
	 * @return int Entry count, or -1 if it could not be determined (missing file,
	 *             corrupt archive, or no ZIP-reading capability available on this host).
	 */
	public static function count( string $part_path ): int {
		if ( ! file_exists( $part_path ) ) {
			return -1;
		}

		if ( class_exists( '\ZipArchive' ) ) {
			$zip = new \ZipArchive();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- ZipArchive API, not raw file I/O.
			if ( true === $zip->open( $part_path, \ZipArchive::RDONLY ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
				$count = $zip->numFiles;
				$zip->close();
				return $count;
			}
		}

		return self::count_via_pclzip( $part_path );
	}

	/**
	 * Fallback entry count using the WordPress-bundled pure-PHP PclZip class, for hosts
	 * without the ZipArchive extension (the same hosts that fall back to
	 * BinZipHandler/PclZipHandler for writing).
	 *
	 * @param string $part_path Path to the ZIP file.
	 * @return int Entry count, or -1 if PclZip is unavailable or the archive can't be read.
	 */
	private static function count_via_pclzip( string $part_path ): int {
		$pclzip_file = defined( 'ABSPATH' ) ? ABSPATH . 'wp-admin/includes/class-pclzip.php' : '';
		if ( '' === $pclzip_file || ! file_exists( $pclzip_file ) ) {
			return -1;
		}

		require_once $pclzip_file;
		if ( ! class_exists( 'PclZip' ) ) {
			return -1;
		}

		$pclzip = new \PclZip( $part_path );
		$list   = $pclzip->listContent();
		if ( ! is_array( $list ) ) {
			return -1;
		}

		return count( $list );
	}
}
