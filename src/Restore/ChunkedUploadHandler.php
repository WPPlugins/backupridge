<?php
/**
 * Chunked upload handler for backup archive assembly.
 *
 * Accepts chunked uploads (Plupload), assembles .part files, and finalizes to full archives.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Chunk assembly and temp file handling require direct I/O.

/**
 * Assembles chunked uploads into full backup archive files.
 *
 * Upload directory: {backupridge_dir}/uploads/ with .htaccess deny-all.
 * Chunks are appended to {filename}.part; on last chunk the file is renamed to final name.
 *
 * @since 1.0.0
 */
class ChunkedUploadHandler {

	/**
	 * Allowed extensions for upload (lowercase).
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_EXTENSIONS = [ 'zip', 'tar', 'gz' ];

	/**
	 * Base directory (e.g. wp-content/backupridge).
	 *
	 * @var string
	 */
	private string $backupridge_dir;

	/**
	 * Upload subdirectory (backupridge_dir/uploads).
	 *
	 * @var string
	 */
	private string $upload_dir;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $backupridge_dir Plugin base directory.
	 */
	public function __construct( string $backupridge_dir ) {
		$this->backupridge_dir = rtrim( $backupridge_dir, '/\\' );
		$this->upload_dir      = $this->backupridge_dir . '/uploads';
	}

	/**
	 * Validate filename extension (zip, tar.gz, tar, gz).
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Original filename.
	 *
	 * @return bool True if allowed.
	 */
	public function validate_extension( string $filename ): bool {
		$name = strtolower( $filename );
		if ( str_ends_with( $name, '.tar.gz' ) ) {
			return true;
		}
		$ext = pathinfo( $name, PATHINFO_EXTENSION );
		return in_array( $ext, self::ALLOWED_EXTENSIONS, true );
	}

	/**
	 * Assemble one chunk into the part file; on last chunk rename to final filename.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename   Final archive filename (e.g. backup.zip).
	 * @param int    $chunk      Zero-based chunk index.
	 * @param int    $chunks     Total number of chunks.
	 * @param string $chunk_path Temporary path to the uploaded chunk file.
	 *
	 * @return string Path to the .part file (in progress) or final file (when chunk was last).
	 */
	public function assemble_chunk( string $filename, int $chunk, int $chunks, string $chunk_path ): string {
		$dir  = $this->get_upload_dir();
		$part = $dir . '/' . $filename . '.part';
		$data = is_readable( $chunk_path ) ? file_get_contents( $chunk_path ) : '';
		$mode = ( 0 === $chunk ) ? 'wb' : 'ab';
		$fh   = fopen( $part, $mode );
		if ( false !== $fh ) {
			fwrite( $fh, $data );
			fclose( $fh );
		}
		$is_last = ( $chunks > 0 && $chunk === $chunks - 1 );
		if ( $is_last && file_exists( $part ) ) {
			$final = $dir . '/' . $filename;
			rename( $part, $final );
			return $final;
		}
		return $part;
	}

	/**
	 * Get (and create) the upload directory with .htaccess deny-all.
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute path to upload directory.
	 */
	public function get_upload_dir(): string {
		if ( ! is_dir( $this->upload_dir ) ) {
			wp_mkdir_p( $this->upload_dir );
			$htaccess = $this->upload_dir . '/.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Intentional .htaccess for uploads directory security.
				file_put_contents( $htaccess, "Deny from all\n" );
			}
		}
		return $this->upload_dir;
	}

	/**
	 * Remove all .part files in the upload directory.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function cleanup_part_files(): void {
		$dir  = $this->get_upload_dir();
		$list = glob( $dir . '/*.part' );
		if ( is_array( $list ) ) {
			foreach ( $list as $path ) {
				if ( is_file( $path ) ) {
					unlink( $path );
				}
			}
		}
	}

	/**
	 * Remove .part files older than the given age (for cron cleanup of orphaned chunks).
	 *
	 * @since 1.0.0
	 *
	 * @param int $max_age_seconds Maximum age in seconds; files older than this are deleted.
	 * @return int Number of files removed.
	 */
	public function cleanup_orphaned_part_files( int $max_age_seconds ): int {
		$dir     = $this->get_upload_dir();
		$list    = glob( $dir . '/*.part' );
		$cutoff  = time() - $max_age_seconds;
		$removed = 0;
		if ( is_array( $list ) ) {
			foreach ( $list as $path ) {
				if ( is_file( $path ) && filemtime( $path ) < $cutoff ) {
					unlink( $path );
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Remove a specific file (and its .part if present) from the upload directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Basename of the file.
	 *
	 * @return void
	 */
	public function cleanup_file( string $filename ): void {
		$dir  = $this->get_upload_dir();
		$path = $dir . '/' . $filename;
		$part = $path . '.part';
		if ( is_file( $path ) ) {
			unlink( $path );
		}
		if ( is_file( $part ) ) {
			unlink( $part );
		}
	}
}
