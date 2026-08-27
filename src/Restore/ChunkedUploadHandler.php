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
	private const ALLOWED_EXTENSIONS = [ 'zip', 'wpress' ];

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
	 * Validate filename extension: zip (BackupRidge's own format, #729) or wpress
	 * (All-in-One WP Migration export, read-only import, #1225's epic #1223). This is a
	 * cheap pre-chunk filename gate only -- content validation happens once assembly
	 * completes, via {@see UploadFinalizer::validate_file()}.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Original filename.
	 *
	 * @return bool True if allowed.
	 */
	public function validate_extension( string $filename ): bool {
		$ext = pathinfo( strtolower( $filename ), PATHINFO_EXTENSION );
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
	 * Get (and create) the upload directory with deny-all web-access hardening.
	 *
	 * Runs backupridge_harden_directory() on every call (idempotent) so existing installs
	 * with a legacy Apache 2.2-only .htaccess are upgraded to the dual 2.2/2.4 rules and
	 * get web.config + index.php (#935).
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute path to upload directory.
	 */
	public function get_upload_dir(): string {
		if ( \function_exists( 'backupridge_harden_directory' ) ) {
			\backupridge_harden_directory( $this->upload_dir, true );
		} elseif ( ! is_dir( $this->upload_dir ) ) {
			wp_mkdir_p( $this->upload_dir );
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
