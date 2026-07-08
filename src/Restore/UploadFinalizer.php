<?php
/**
 * Finalizes chunked uploads: validates files, reads TAR manifest, groups backup sets.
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
 * @since 1.0.0
 */
class UploadFinalizer {

	/**
	 * Ustar magic at offset 257 in TAR header.
	 *
	 * @var string
	 */
	private const USTAR_MAGIC = "ustar\0";

	/**
	 * Gzip magic bytes.
	 *
	 * @var string
	 */
	private const GZIP_MAGIC = "\x1f\x8b";

	/**
	 * Validate a file: ZIP (ZipArchive open), TAR (ustar header), TAR.GZ (gzip magic).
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
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$name = strtolower( basename( $path ) );
		if ( 'zip' === $ext ) {
			return $this->validate_zip( $path );
		}
		if ( 'tar' === $ext ) {
			return $this->validate_tar( $path );
		}
		if ( 'gz' === $ext || str_ends_with( $name, '.tar.gz' ) ) {
			return $this->validate_gz( $path );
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
	 * Validate TAR by checking first 512 bytes for ustar magic.
	 *
	 * @param string $path Path to TAR file.
	 * @return bool
	 */
	private function validate_tar( string $path ): bool {
		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			return false;
		}
		$header = fread( $fh, 512 );
		fclose( $fh );
		if ( strlen( $header ) < 263 ) {
			return false;
		}
		return substr( $header, 257, 6 ) === self::USTAR_MAGIC;
	}

	/**
	 * Validate GZ/TAR.GZ by checking gzip magic bytes.
	 *
	 * @param string $path Path to GZ file.
	 * @return bool
	 */
	private function validate_gz( string $path ): bool {
		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			return false;
		}
		$magic = fread( $fh, 2 );
		fclose( $fh );
		return self::GZIP_MAGIC === $magic;
	}

	/**
	 * Read backupridge-manifest.json from a TAR bundle (first entry).
	 *
	 * @since 1.0.0
	 *
	 * @param string $tar_path Full path to TAR file.
	 *
	 * @return array<string, mixed>|null Manifest data or null if not found.
	 */
	public function read_tar_manifest( string $tar_path ): ?array {
		if ( ! is_readable( $tar_path ) ) {
			return null;
		}
		if ( class_exists( 'PharData' ) ) {
			try {
				$phar  = new \PharData( $tar_path );
				$found = null;
				foreach ( $phar as $entry ) {
					if ( $entry->isFile() && 'backupridge-manifest.json' === $entry->getFilename() ) {
						$content = file_get_contents( $entry->getPathname() );
						$decoded = json_decode( $content, true );
						$found   = is_array( $decoded ) ? $decoded : null;
						break;
					}
				}
				return $found;
			} catch ( \Exception $e ) {
				return null;
			}
		}
		return $this->read_tar_manifest_manual( $tar_path );
	}

	/**
	 * Read TAR manifest by parsing headers (fallback when PharData unavailable).
	 *
	 * @param string $tar_path Path to TAR file.
	 * @return array<string, mixed>|null
	 */
	private function read_tar_manifest_manual( string $tar_path ): ?array {
		$fh = fopen( $tar_path, 'rb' );
		if ( false === $fh ) {
			return null;
		}
		while ( true ) {
			$header = fread( $fh, 512 );
			if ( strlen( $header ) < 512 ) {
				fclose( $fh );
				return null;
			}
			$name = trim( substr( $header, 0, 100 ) );
			if ( '' === $name ) {
				fclose( $fh );
				return null;
			}
			$size = (int) octdec( trim( substr( $header, 124, 12 ) ) );
			if ( 'backupridge-manifest.json' === $name && $size > 0 && $size < 1024 * 1024 ) {
				$content = fread( $fh, $size );
				$pad     = ( 512 - ( $size % 512 ) ) % 512;
				if ( $pad > 0 ) {
					fread( $fh, $pad );
				}
				fclose( $fh );
				$decoded = json_decode( $content, true );
				return is_array( $decoded ) ? $decoded : null;
			}
			$pad = ( 512 - ( $size % 512 ) ) % 512;
			fread( $fh, $size + $pad );
		}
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
	 * - .partN(.ext) and .partN_(.ext)
	 * - _NNN(.ext) where NNN is a 3-digit split index
	 *
	 * @since 1.0.0
	 *
	 * @param string $base Archive filename basename.
	 * @return string Group key.
	 */
	private function normalize_backup_set_key( string $base ): string {
		$key = preg_replace(
			'/\.part\d+_?\.(zip|tar\.gz|tar|gz)$/i',
			'.$1',
			$base
		);
		if ( is_string( $key ) && $key !== $base ) {
			return $key;
		}

		$key = preg_replace(
			'/_(\d{3})\.(zip|tar\.gz|tar|gz)$/i',
			'.$2',
			$base
		);
		if ( is_string( $key ) ) {
			return $key;
		}

		return $base;
	}

	/**
	 * Scan upload directory, validate files, read TAR manifests, group backup sets.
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
