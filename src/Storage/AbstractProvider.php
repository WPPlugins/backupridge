<?php
/**
 * Abstract Storage Provider
 *
 * Base class for all storage providers. Defines the contract and common functionality.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Class AbstractProvider
 *
 * All storage providers SHALL extend this class and implement the abstract methods.
 *
 * @since 1.0.0
 */
abstract class AbstractProvider {

	/**
	 * Provider configuration array.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>
	 */
	protected array $config;

	/**
	 * Detail behind the most recent multipart-upload failure, for diagnostics.
	 *
	 * Multipart completion (and initiation/part-upload) methods return bool per
	 * {@see \BackupRidge\Contracts\MultipartUploadInterface}, which loses the HTTP status/body or
	 * WP_Error that explains *why*. A failed R2 CompleteMultipartUpload logged only the archive
	 * part's filename, with no way to tell a transient network blip from a rejected part list
	 * apart -- exactly the gap #598 could not get past (#598).
	 *
	 * @since 1.34.0
	 * @var string
	 */
	protected string $last_multipart_error = '';

	/**
	 * Get the detail behind the most recent multipart-upload failure.
	 *
	 * Empty string when the last attempt succeeded or none has been made yet. Every provider
	 * (S3, Dropbox, B2, GDrive, OneDrive) captures this on failure as of #1040; for GDrive and
	 * OneDrive the real completion/finalize call is the last {@see \BackupRidge\Contracts\MultipartUploadInterface::upload_part()}
	 * PUT rather than {@see \BackupRidge\Contracts\MultipartUploadInterface::complete_multipart_upload()}
	 * itself, so it is set there instead.
	 *
	 * @since 1.34.0
	 *
	 * @return string Error detail, or '' if none captured.
	 */
	public function get_last_multipart_error(): string {
		return $this->last_multipart_error;
	}

	/**
	 * Detail behind the most recent delete_file() failure, for diagnostics.
	 *
	 * `delete_file()` returns bool per this class's abstract contract, which loses the HTTP
	 * status/body or WP_Error that explains *why* a deletion failed -- the same gap #1040
	 * closed for multipart uploads via {@see self::$last_multipart_error}, on the deletion
	 * path this time (#1150).
	 *
	 * @since 1.40.0
	 * @var string
	 */
	protected string $last_delete_error = '';

	/**
	 * Get the detail behind the most recent delete_file() failure.
	 *
	 * Empty string when the last delete_file() call succeeded, none has been made yet, or
	 * the provider does not capture this detail.
	 *
	 * @since 1.40.0
	 *
	 * @return string Error detail, or '' if none captured.
	 */
	public function get_last_delete_error(): string {
		return $this->last_delete_error;
	}

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 */
	public function __construct( array $config ) {
		$this->config = $config;
		if ( isset( $this->config['remote_path'] ) && \is_string( $this->config['remote_path'] ) && \function_exists( 'backupridge_normalize_storage_remote_path' ) ) {
			$raw = (string) $this->config['remote_path'];
			if ( '' !== trim( $raw ) ) {
				$this->config['remote_path'] = \backupridge_normalize_storage_remote_path( $raw, $raw );
			}
		}
	}

	/**
	 * Test the connection to the remote storage.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if connection is successful.
	 */
	abstract public function test_connection(): bool;

	/**
	 * Upload a file to the remote storage.
	 *
	 * @since 1.0.0
	 *
	 * @param string $local_path  Local file path.
	 * @param string $remote_path Remote file path.
	 * @return bool True on success.
	 */
	abstract public function upload_file( string $local_path, string $remote_path ): bool;

	/**
	 * Download a file from the remote storage.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @param string $local_path  Local file path to write to.
	 * @return bool True on success.
	 */
	abstract public function download_file( string $remote_path, string $local_path ): bool;

	/**
	 * Delete a file from the remote storage.
	 *
	 * A part already absent on the remote (a 404 on delete, or an equivalent "not found" on a
	 * provider that has to resolve a name to an ID first) should count as success, not failure
	 * -- {@see \BackupRidge\Storage\StorageManager::enforce_retention()} aborts the rest of a
	 * split backup's group the first time a part fails to delete, so treating "already gone" as
	 * a failure turns one interrupted pass into a permanent wedge on every later pass (#1150).
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @return bool True on success, including when the file was already gone.
	 */
	abstract public function delete_file( string $remote_path ): bool;

	/**
	 * List files at a remote path.
	 *
	 * page-count ceiling) and must throw rather than return an empty array when the request
	 * itself fails (auth failure, non-2xx response, etc.) — an empty array must mean "the path
	 * is genuinely empty", never "the request errored". Callers that want a soft failure
	 * (e.g. connection tests) should catch the exception explicitly; {@see \BackupRidge\Storage\StorageManager::enforce_retention()}
	 * already does this so a listing failure surfaces via `backupridge_retention_error` instead
	 * of silently no-op'ing retention (#427).
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Remote path to list (empty string for root).
	 * @return array<int, array<string, mixed>> Array of file info arrays.
	 *
	 * @throws \RuntimeException If the listing request fails.
	 */
	abstract public function list_files( string $path = '' ): array;

	/**
	 * List files at this provider's legacy pre-scoped-folder location, if the provider has one.
	 *
	 * Most providers have always resolved uploads/listing from `remote_path` directly and have no
	 * such thing. GDrive/OneDrive are the exception: before #990 they hardcoded uploads to the
	 * account root regardless of `remote_path`, so a site that configured a named folder only
	 * after #990 shipped can have archives stranded at the root that {@see list_files()}'s
	 * scoped listing will never see again (#1032). Overridden by
	 * {@see \BackupRidge\Storage\Providers\GDriveProvider} and
	 * {@see \BackupRidge\Storage\Providers\OneDriveProvider}; every other provider keeps this
	 * no-op default.
	 *
	 * Deliberately separate from {@see list_files()} rather than folded into it: this is a slow,
	 * whole-account listing callers must opt into explicitly (StorageManager's orphan-review path
	 * only, never the automatic per-job/per-cron retention pass), not something that should run on
	 * every retention check.
	 *
	 * @since 1.40.0
	 *
	 * @return array<int, array<string, mixed>> Array of file info arrays; empty if the provider
	 *                                           has no separate legacy location, or none is found.
	 *
	 * @throws \RuntimeException If the listing request fails.
	 */
	public function list_legacy_root_files(): array {
		return [];
	}

	/**
	 * Get storage quota information.
	 *
	 * @since 1.0.0
	 *
	 * @return array{used: int, total: int}|null Quota info or null if unsupported.
	 */
	abstract public function get_quota(): ?array;

	/**
	 * Whether this provider supports chunked/multipart uploads.
	 *
	 * Override in subclasses that implement MultipartUploadInterface.
	 *
	 * @since 1.0.0
	 *
	 * @return bool False by default.
	 */
	public function supports_chunked_upload(): bool {
		return false;
	}

	/**
	 * Minimum size in bytes for every multipart part except the last, or 0 for none.
	 *
	 * Override in subclasses whose service enforces a minimum part size — the
	 * S3-family (S3/R2/B2) rejects parts under 5 MiB at CompleteMultipartUpload,
	 * after all data has been uploaded (#959).
	 *
	 * @since 1.37.0
	 *
	 * @return int Minimum part size in bytes; 0 by default.
	 */
	public function min_part_bytes(): int {
		return 0;
	}

	/**
	 * Required alignment in bytes for multipart parts except the last, or 0 for none.
	 *
	 * Override in subclasses whose service requires aligned part sizes (OneDrive:
	 * 320 KiB multiples; Google Drive: 256 KiB multiples) (#959).
	 *
	 * @since 1.37.0
	 *
	 * @return int Part size alignment in bytes; 0 by default.
	 */
	public function part_size_multiple_bytes(): int {
		return 0;
	}

	/**
	 * Build a full remote path for a given filename.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename The filename to append.
	 * @return string Full remote path.
	 */
	public function get_remote_path( string $filename ): string {
		$base = rtrim( $this->config['remote_path'] ?? '/backups', '/' );
		return $base . '/' . $filename;
	}

	/**
	 * Validate that all required configuration fields are present.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $required_fields List of required field names.
	 * @return void
	 *
	 * @throws \InvalidArgumentException If a required field is missing or empty.
	 */
	protected function validate_config( array $required_fields ): void {
		foreach ( $required_fields as $field ) {
			if ( ! isset( $this->config[ $field ] ) || '' === $this->config[ $field ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages caught by AjaxHandler and returned as JSON; never echoed directly.
				if ( 'refresh_token' === $field ) {
					throw new \InvalidArgumentException(
						\__( 'Authorization required. Click the Connect button to sign in with your cloud account before saving or testing the connection.', 'backupridge' )
					);
				}
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: %s: field name */
						\__( 'Missing required configuration field: %s', 'backupridge' ),
						$field
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/**
	 * Get a configuration value with an optional default.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key     Configuration key.
	 * @param mixed  $default Default value if key is not set.
	 * @return mixed Configuration value.
	 */
	protected function get_config( string $key, mixed $default = null ): mixed {
		return $this->config[ $key ] ?? $default;
	}

	/**
	 * Human-readable label for this destination, for admin-facing messages (notices, job
	 * log entries) that need to name which storage provider they're about (#424).
	 *
	 * Falls back to the configured type, then the class name, so a destination missing its
	 * user-set name still gets an identifiable label rather than an empty string.
	 *
	 * @since 1.35.2
	 *
	 * @return string
	 */
	public function get_display_name(): string {
		$name = isset( $this->config['name'] ) && is_string( $this->config['name'] ) ? \trim( $this->config['name'] ) : '';
		if ( '' !== $name ) {
			return $name;
		}
		$type = isset( $this->config['type'] ) && is_string( $this->config['type'] ) ? \trim( $this->config['type'] ) : '';
		return '' !== $type ? $type : static::class;
	}
}
