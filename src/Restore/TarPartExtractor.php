<?php
/**
 * On-demand TAR entry extraction for restore from uploaded TAR bundles.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- TAR part streaming requires direct file I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * Extracts single entries from a TAR file for restore (avoids extracting entire bundle).
 *
 * @since 1.0.0
 */
class TarPartExtractor {

	/**
	 * Manifest filename inside TAR bundle.
	 *
	 * @var string
	 */
	private const MANIFEST_NAME = 'backupridge-manifest.json';

	/**
	 * List entry names in the TAR (files only, no directories).
	 *
	 * @since 1.0.0
	 *
	 * @param string $tar_path Full path to TAR file.
	 *
	 * @return array<int, string> Entry names.
	 */
	public function list_entries( string $tar_path ): array {
		if ( ! is_readable( $tar_path ) ) {
			return [];
		}
		if ( class_exists( 'PharData' ) ) {
			try {
				$phar = new \PharData( $tar_path );
				$list = [];
				foreach ( $phar as $entry ) {
					if ( $entry->isFile() ) {
						$list[] = $entry->getFilename();
					}
				}
				return $list;
			} catch ( \Exception $e ) {
				return $this->list_entries_manual( $tar_path );
			}
		}
		return $this->list_entries_manual( $tar_path );
	}

	/**
	 * Extract one entry to destination directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tar_path   Full path to TAR file.
	 * @param string $entry_name Entry name (e.g. part1.zip).
	 * @param string $dest_dir   Directory to extract into.
	 *
	 * @return string Full path to the extracted file.
	 *
	 * @throws \RuntimeException If entry not found or extract fails.
	 */
	public function extract_entry( string $tar_path, string $entry_name, string $dest_dir ): string {
		if ( ! is_readable( $tar_path ) ) {
			throw new \RuntimeException( 'TAR file not readable.' );
		}
		if ( ! is_dir( $dest_dir ) ) {
			wp_mkdir_p( $dest_dir );
		}
		$dest_path = rtrim( $dest_dir, '/\\' ) . '/' . basename( $entry_name );
		if ( class_exists( 'PharData' ) ) {
			try {
				$phar = new \PharData( $tar_path );
				$phar->extractTo( $dest_dir, $entry_name, true );
				if ( ! file_exists( $dest_path ) ) {
					throw new \RuntimeException( 'Entry not found in TAR.' );
				}
				return $dest_path;
			} catch ( \Exception $e ) {
				$fallback = $this->extract_entry_manual( $tar_path, $entry_name, $dest_dir );
				if ( null !== $fallback ) {
					return $fallback;
				}
				throw new \RuntimeException( $e->getMessage(), 0, $e );
			}
		}
		$fallback = $this->extract_entry_manual( $tar_path, $entry_name, $dest_dir );
		if ( null !== $fallback ) {
			return $fallback;
		}
		throw new \RuntimeException( 'Entry not found in TAR.' );
	}

	/**
	 * Whether the TAR contains backupridge-manifest.json.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tar_path Full path to TAR file.
	 *
	 * @return bool
	 */
	public function has_manifest( string $tar_path ): bool {
		return in_array( self::MANIFEST_NAME, $this->list_entries( $tar_path ), true );
	}

	/**
	 * Read manifest JSON from TAR (same as UploadFinalizer).
	 *
	 * @since 1.0.0
	 *
	 * @param string $tar_path Full path to TAR file.
	 *
	 * @return array<string, mixed>|null Manifest data or null.
	 */
	public function read_manifest( string $tar_path ): ?array {
		$finalizer = new UploadFinalizer();
		return $finalizer->read_tar_manifest( $tar_path );
	}

	/**
	 * List entries by parsing TAR headers manually.
	 *
	 * @param string $tar_path Path to TAR.
	 * @return array<int, string>
	 */
	private function list_entries_manual( string $tar_path ): array {
		$fh = fopen( $tar_path, 'rb' );
		if ( false === $fh ) {
			return [];
		}
		$list = [];
		while ( true ) {
			$header = fread( $fh, 512 );
			if ( strlen( $header ) < 512 ) {
				fclose( $fh );
				return $list;
			}
			$name = trim( substr( $header, 0, 100 ) );
			if ( '' === $name ) {
				fclose( $fh );
				return $list;
			}
			$size = (int) octdec( trim( substr( $header, 124, 12 ) ) );
			$type = substr( $header, 156, 1 );
			if ( '0' === $type || '' === $type ) {
				$list[] = $name;
			}
			$pad = ( 512 - ( $size % 512 ) ) % 512;
			fread( $fh, $size + $pad );
		}
	}

	/**
	 * Extract one entry by manual TAR parsing.
	 *
	 * @param string $tar_path   Path to TAR.
	 * @param string $entry_name Entry to extract.
	 * @param string $dest_dir   Destination directory.
	 * @return string|null Path to extracted file or null if not found.
	 */
	private function extract_entry_manual( string $tar_path, string $entry_name, string $dest_dir ): ?string {
		$fh = fopen( $tar_path, 'rb' );
		if ( false === $fh ) {
			return null;
		}
		$dest_path = rtrim( $dest_dir, '/\\' ) . '/' . basename( $entry_name );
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
			$type = substr( $header, 156, 1 );
			if ( ( '0' === $type || '' === $type ) && $name === $entry_name ) {
				$content = fread( $fh, $size );
				$pad     = ( 512 - ( $size % 512 ) ) % 512;
				if ( $pad > 0 ) {
					fread( $fh, $pad );
				}
				fclose( $fh );
				file_put_contents( $dest_path, $content );
				return $dest_path;
			}
			$pad = ( 512 - ( $size % 512 ) ) % 512;
			fread( $fh, $size + $pad );
		}
	}
}
