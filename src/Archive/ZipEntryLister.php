<?php
/**
 * Shared read-only ZIP entry name lister, used by all ZIP-format archive handlers
 * to enumerate a finished part's contents by name regardless of which writer
 * produced it.
 *
 * @package BackupRidge
 * @since 1.36.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Lists entry names in a finished ZIP part without assuming which extension wrote it.
 *
 * Sibling to ZipEntryCounter (#885): counting entries alone cannot distinguish "every
 * file present once" from "one file present N times masking N missing ones" -- that
 * requires the names themselves. Uses the same ZipArchive-first, PclZip-fallback read
 * path as ZipEntryCounter so name enumeration works on any host that could have
 * written the archive in the first place.
 *
 * @since 1.36.0
 */
class ZipEntryLister {

	/**
	 * List entry names in a ZIP file, read-only.
	 *
	 * @param string $part_path Path to the ZIP file.
	 * @return array<int, string>|null Entry names, or null if they could not be
	 *             listed (missing file, corrupt archive, or no ZIP-reading
	 *             capability available on this host).
	 */
	public static function list_names( string $part_path ): ?array {
		if ( ! file_exists( $part_path ) ) {
			return null;
		}

		if ( class_exists( '\ZipArchive' ) ) {
			$zip = new \ZipArchive();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- ZipArchive API, not raw file I/O.
			if ( true === $zip->open( $part_path, \ZipArchive::RDONLY ) ) {
				$names = [];
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					$name = $zip->getNameIndex( $i );
					if ( is_string( $name ) ) {
						$names[] = $name;
					}
				}
				$zip->close();
				return $names;
			}
		}

		return self::list_via_pclzip( $part_path );
	}

	/**
	 * Fallback entry name listing using the WordPress-bundled pure-PHP PclZip class,
	 * for hosts without the ZipArchive extension (the same hosts that fall back to
	 * BinZipHandler/PclZipHandler for writing).
	 *
	 * @param string $part_path Path to the ZIP file.
	 * @return array<int, string>|null Entry names, or null if PclZip is unavailable
	 *             or the archive can't be read.
	 */
	private static function list_via_pclzip( string $part_path ): ?array {
		$pclzip_file = defined( 'ABSPATH' ) ? ABSPATH . 'wp-admin/includes/class-pclzip.php' : '';
		if ( '' === $pclzip_file || ! file_exists( $pclzip_file ) ) {
			return null;
		}

		require_once $pclzip_file;
		if ( ! class_exists( 'PclZip' ) ) {
			return null;
		}

		$pclzip = new \PclZip( $part_path );
		$list   = $pclzip->listContent();
		if ( ! is_array( $list ) ) {
			return null;
		}

		$names = [];
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['filename'] ) && is_string( $entry['filename'] ) ) {
				$names[] = $entry['filename'];
			}
		}
		return $names;
	}
}
