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
 * ZIP is the only accepted archive format (#729).
 *
 * @since 1.0.0
 */
class UploadFinalizer {

	/**
	 * Validate a file: ZIP only (ZipArchive open).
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
