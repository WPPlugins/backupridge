<?php
/**
 * Handles uploaded backup archive for restore-from-file (REST-F-002).
 *
 * Validates and stores an uploaded backup archive (.zip or .wpress) for use in restore.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Uploaded file copy/cleanup; security validated via is_uploaded_file().
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * Handles file upload of a backup archive for restore.
 *
 * @since 1.0.0
 */
class UploadedArchiveHandler {

	/**
	 * Allowed file extensions (lowercase).
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_EXTENSIONS = [ 'zip', 'wpress' ];

	/**
	 * Allowed MIME types for archive upload.
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_MIMES = [
		'application/zip',
		'application/x-zip-compressed',
		'application/octet-stream',
	];

	/**
	 * WBP base directory.
	 *
	 * @var string
	 */
	private string $backupridge_dir;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $backupridge_dir Plugin base directory (e.g. wp-content/backupridge).
	 */
	public function __construct( string $backupridge_dir ) {
		$this->backupridge_dir = $backupridge_dir;
	}

	/**
	 * Handle an uploaded file: validate, move to temp, verify archive integrity.
	 *
	 * ZIP is BackupRidge's own creation format (#729); .wpress (All-in-One WP Migration
	 * export) is accepted read-only for import (#1225's epic, #1223).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $uploaded_file $_FILES entry (name, type, tmp_name, error, size).
	 * @param string               $job_id        Job ID (for temp dir naming).
	 * @return string Path to saved archive in temp dir.
	 * @throws \RuntimeException If upload invalid or move fails.
	 */
	public function handle_upload( array $uploaded_file, string $job_id ): string {
		$error = $uploaded_file['error'] ?? UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error ) {
			throw new \RuntimeException(
				$this->upload_error_message( $error )
			);
		}

		$tmp_name = $uploaded_file['tmp_name'] ?? '';
		$name     = $uploaded_file['name'] ?? '';
		$type     = $uploaded_file['type'] ?? '';
		$size     = (int) ( $uploaded_file['size'] ?? 0 );

		if ( '' === $tmp_name || ( ! is_uploaded_file( $tmp_name ) && ! ( is_readable( $tmp_name ) && is_file( $tmp_name ) ) ) ) {
			throw new \RuntimeException(
				__( 'Invalid upload or file not received.', 'backupridge' )
			);
		}

		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, self::ALLOWED_EXTENSIONS, true ) ) {
			throw new \RuntimeException(
				__( 'Only ZIP or .wpress (All-in-One WP Migration) archive files are allowed.', 'backupridge' )
			);
		}

		$allowed    = self::ALLOWED_MIMES;
		$type_lower = strtolower( $type );
		if ( '' !== $type_lower && ! in_array( $type_lower, $allowed, true ) ) {
			throw new \RuntimeException(
				__( 'Invalid file type. Please upload a ZIP or .wpress archive.', 'backupridge' )
			);
		}

		$max_upload = \wp_max_upload_size();
		if ( $size > $max_upload ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: file size, 2: max allowed size */
					__( 'File too large (%1$s). Maximum allowed: %2$s.', 'backupridge' ),
					size_format( $size, 2 ),
					size_format( $max_upload, 2 )
				)
			);
		}

		$safe_id    = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $job_id );
		$safe_id    = substr( $safe_id, 0, 200 );
		$upload_dir = $this->backupridge_dir . '/tmp/restore-upload-' . $safe_id;
		if ( ! is_dir( $upload_dir ) ) {
			\wp_mkdir_p( $upload_dir );
		}

		$dest_name = \sanitize_file_name( $name );
		if ( '' === $dest_name ) {
			$dest_name = 'uploaded-' . uniqid() . '.' . $ext;
		}
		$dest_path = $upload_dir . '/' . $dest_name;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Copy may warn on failure.
		$moved = @copy( $tmp_name, $dest_path );
		if ( $moved && is_readable( $dest_path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up source after copy.
			@unlink( $tmp_name );
		}
		if ( ! $moved ) {
			throw new \RuntimeException(
				__( 'Failed to save uploaded file.', 'backupridge' )
			);
		}

		try {
			$this->validate_archive( $dest_path, $ext );
		} catch ( \RuntimeException $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove invalid upload.
			@unlink( $dest_path );
			throw $e;
		}

		return $dest_path;
	}

	/**
	 * Validate archive integrity based on its type.
	 *
	 * @since 1.20.14
	 *
	 * @param string $path File path.
	 * @param string $ext  Lowercase file extension ('zip' or 'wpress').
	 *
	 * @return void
	 * @throws \RuntimeException If the archive is invalid, corrupt, or an unsupported variant.
	 *                           For .wpress this is {@see WpressReader::assert_supported()}'s own
	 *                           message (e.g. the v1 encrypted/multisite rejection text) when the
	 *                           header itself is sound but the variant isn't supported (#1228: this
	 *                           used to be swallowed and replaced with the generic message below,
	 *                           so a rejected encrypted/multisite upload never told the user why).
	 */
	private function validate_archive( string $path, string $ext ): void {
		if ( 'wpress' === $ext ) {
			$this->validate_wpress( $path );
			return;
		}

		if ( 'zip' !== $ext || ! class_exists( '\ZipArchive' ) ) {
			throw new \RuntimeException(
				__( 'Uploaded file is not a valid archive or is corrupted.', 'backupridge' )
			);
		}

		$zip = new \ZipArchive();
		$res = $zip->open( $path, \ZipArchive::RDONLY );
		if ( true !== $res ) {
			throw new \RuntimeException(
				__( 'Uploaded file is not a valid archive or is corrupted.', 'backupridge' )
			);
		}
		$zip->close();
	}

	/**
	 * Validate a .wpress archive: the header sanity check plus the encrypted/multisite/
	 * corrupt-variant check (#1225). Both are cheap even for a multi-GB upload --
	 * {@see WpressReader::assert_supported()} walks entry headers via seeks rather than
	 * reading content, so cost scales with entry count, not archive size.
	 *
	 * @since 1.41.0
	 *
	 * @param string $path Path to .wpress file.
	 * @return void
	 * @throws \RuntimeException The generic "not a valid archive" message when the header
	 *                           itself is unsound (corrupt/truncated/not-wpress); otherwise
	 *                           assert_supported()'s own message verbatim (#1228).
	 */
	private function validate_wpress( string $path ): void {
		$reader = new WpressReader();
		if ( ! $reader->validate_header( $path ) ) {
			throw new \RuntimeException(
				__( 'Uploaded file is not a valid archive or is corrupted.', 'backupridge' )
			);
		}
		// Let assert_supported()'s own message (e.g. the v1 encrypted/multisite rejection
		// text) propagate to the caller as-is, rather than being replaced with the generic
		// message above.
		$reader->assert_supported( $path );
	}

	/**
	 * Get user-facing message for PHP upload error code.
	 *
	 * @param int $error UPLOAD_ERR_* constant.
	 * @return string
	 */
	private function upload_error_message( int $error ): string {
		switch ( $error ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return __( 'File exceeds maximum allowed size.', 'backupridge' );
			case UPLOAD_ERR_PARTIAL:
				return __( 'File was only partially uploaded.', 'backupridge' );
			case UPLOAD_ERR_NO_FILE:
				return __( 'No file was uploaded.', 'backupridge' );
			case UPLOAD_ERR_NO_TMP_DIR:
				return __( 'Server is missing a temporary folder.', 'backupridge' );
			case UPLOAD_ERR_CANT_WRITE:
				return __( 'Failed to write file to disk.', 'backupridge' );
			case UPLOAD_ERR_EXTENSION:
				return __( 'A server extension stopped the upload.', 'backupridge' );
			default:
				return __( 'Unknown upload error.', 'backupridge' );
		}
	}
}
