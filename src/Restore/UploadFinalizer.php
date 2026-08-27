<?php
/**
 * Finalizes chunked uploads: validates files and groups backup sets.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Merge and checksum of chunked upload parts require direct file I/O.

/**
 * Validates uploaded archives and groups them into backup sets for restore.
 *
 * ZIP is BackupRidge's own creation format (#729); .wpress (All-in-One WP Migration
 * export) is accepted read-only for import (#1225's epic, #1223).
 *
 * @since 1.0.0
 */
class UploadFinalizer {

	/**
	 * Validate a file: ZIP (ZipArchive open) or .wpress (WpressReader header + variant check).
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Full path to the file.
	 *
	 * @return bool True if valid.
	 */
	public function validate_file( string $path ): bool {
		if ( ! is_readable( $path ) || ! is_file( $path ) ) {
			return false;
		}
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( 'zip' === $ext ) {
			return $this->validate_zip( $path );
		}
		if ( 'wpress' === $ext ) {
			return $this->validate_wpress( $path );
		}
		return false;
	}

	/**
	 * Validate ZIP by opening with ZipArchive.
	 *
	 * @param string $path Path to ZIP file.
	 * @return bool
	 */
	private function validate_zip( string $path ): bool {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		$zip = new \ZipArchive();
		$ok  = $zip->open( $path, \ZipArchive::RDONLY );
		if ( true !== $ok ) {
			return false;
		}
		$zip->close();
		return true;
	}

	/**
	 * Validate a .wpress archive: the header sanity check plus the encrypted/multisite/
	 * corrupt-variant check (#1225). Both are cheap even for a multi-GB archive --
	 * {@see WpressReader::assert_supported()} walks entry headers via seeks rather than
	 * reading content, so cost scales with entry count, not archive size.
	 *
	 * @since 1.41.0
	 *
	 * @param string $path Path to .wpress file.
	 * @return bool True if the archive is a supported, structurally sound .wpress export.
	 */
	private function validate_wpress( string $path ): bool {
		$reader = new WpressReader();
		if ( ! $reader->validate_header( $path ) ) {
			return false;
		}
		try {
			$reader->assert_supported( $path );
		} catch ( \RuntimeException $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Group filenames by backup set (same base name / job id).
	 *
	 * E.g. backupridge-abc.zip, backupridge-abc.part2.zip, backupridge-abc_002.zip -> one group.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $filenames List of basenames or paths.
	 *
	 * @return array<int, array<int, string>> List of groups (each group is list of filenames).
	 */
	public function group_by_naming_convention( array $filenames ): array {
		$by_base = [];
		foreach ( $filenames as $f ) {
			$base = basename( $f );
			$key  = $this->normalize_backup_set_key( $base );
			if ( ! isset( $by_base[ $key ] ) ) {
				$by_base[ $key ] = [];
			}
			$by_base[ $key ][] = $base;
		}
		foreach ( $by_base as $k => $list ) {
			sort( $by_base[ $k ] );
		}
		return array_values( $by_base );
	}

	/**
	 * Normalize one archive filename to a backup-set grouping key.
	 *
	 * Supports both split naming formats:
	 * - .partN(.zip) and .partN_(.zip)
	 * - _NNN(.zip) where NNN is a 3-digit split index
	 *
	 * @since 1.0.0
	 *
	 * @param string $base Archive filename basename.
	 * @return string Group key.
	 */
	private function normalize_backup_set_key( string $base ): string {
		$key = preg_replace(
			'/\.part\d+_?\.(zip)$/i',
			'.$1',
			$base
		);
		if ( is_string( $key ) && $key !== $base ) {
			return $key;
		}

		$key = preg_replace(
			'/_(\d{3})\.(zip)$/i',
			'.$2',
			$base
		);
		if ( is_string( $key ) ) {
			return $key;
		}

		return $base;
	}

	/**
	 * Scan upload directory, validate files, group backup sets.
	 *
	 * @since 1.0.0
	 *
	 * @param string $upload_dir Full path to uploads directory.
	 *
	 * @return array{files: array<int, array{path: string, valid: bool}>, groups: array<int, array<int, string>>} Files and grouped sets.
	 */
	public function finalize( string $upload_dir ): array {
		$files = [];
		$names = [];
		if ( ! is_dir( $upload_dir ) ) {
			return [ 'files' => [], 'groups' => [] ];
		}
		$list = glob( $upload_dir . '/*' );
		if ( ! is_array( $list ) ) {
			return [ 'files' => [], 'groups' => [] ];
		}
		foreach ( $list as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$name = basename( $path );
			if ( str_starts_with( $name, '.' ) ) {
				continue;
			}
			$valid   = $this->validate_file( $path );
			$files[] = [ 'path' => $path, 'valid' => $valid ];
			$names[] = $name;
		}
		$groups = $this->group_by_naming_convention( $names );
		return [ 'files' => $files, 'groups' => $groups ];
	}
}
