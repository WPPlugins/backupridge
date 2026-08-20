<?php
/**
 * Local Storage Provider
 *
 * Stores backup archives on the local filesystem.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

use BackupRidge\Storage\AbstractProvider;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streaming file operations (file_put_contents, mkdir, scandir, unlink) for local backup storage; WP_Filesystem is not available in this context and would add unnecessary overhead for server-local I/O.

/**
 * Class LocalProvider
 *
 * Implements local filesystem storage for backup archives.
 *
 * @since 1.0.0
 */
class LocalProvider extends AbstractProvider {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 *                                     Required: 'backup_dir'.
	 */
	public function __construct( array $config ) {
		parent::__construct( $config );
		$this->validate_config( [ 'backup_dir' ] );
	}

	/**
	 * Test the connection by verifying the backup directory exists and is writable.
	 *
	 * Creates the directory if it does not exist.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if the directory exists and is writable.
	 */
	public function test_connection(): bool {
		$dir = $this->get_backup_dir();

		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Direct filesystem required.
			if ( ! @mkdir( $dir, 0755, true ) ) {
				return false;
			}
		}

		return is_writable( $dir );
	}

	/**
	 * Upload (copy) a file to the backup directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $local_path  Local file path.
	 * @param string $remote_path Remote path (relative to backup_dir).
	 * @return bool True on success.
	 */
	public function upload_file( string $local_path, string $remote_path ): bool {
		if ( ! file_exists( $local_path ) ) {
			return false;
		}

		try {
			$dest = $this->resolve_path( $remote_path );
		} catch ( RuntimeException $e ) {
			return false;
		}

		// Skip copy when source and destination resolve to the same file (e.g. phase_archive
		// already moved the archive into backups/ and the upload phase points there too).
		$real_src  = \realpath( $local_path );
		$real_dest = \realpath( $dest );
		if ( false !== $real_src && false !== $real_dest && $real_src === $real_dest ) {
			return true;
		}

		// Ensure the parent directory exists.
		$dest_dir = dirname( $dest );
		if ( ! is_dir( $dest_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Direct filesystem I/O required for local backup storage; WP_Filesystem unavailable in this context.
			if ( ! mkdir( $dest_dir, 0755, true ) ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Direct filesystem I/O required for local backup storage; WP_Filesystem unavailable in this context.
		$result = copy( $local_path, $dest );

		if ( $result && file_exists( $dest ) ) {
			return filesize( $dest ) === filesize( $local_path );
		}

		return false;
	}

	/**
	 * Download (copy) a file from the backup directory to a local path.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote path (relative to backup_dir).
	 * @param string $local_path  Local file path to write to.
	 * @return bool True on success.
	 */
	public function download_file( string $remote_path, string $local_path ): bool {
		try {
			$source = $this->resolve_path( $remote_path );
		} catch ( RuntimeException $e ) {
			return false;
		}

		if ( ! file_exists( $source ) ) {
			return false;
		}

		// Ensure the parent directory of local path exists.
		$local_dir = dirname( $local_path );
		if ( ! is_dir( $local_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Direct filesystem I/O required for local backup storage; WP_Filesystem unavailable in this context.
			if ( ! mkdir( $local_dir, 0755, true ) ) {
				return false;
			}
		}

		return copy( $source, $local_path );
	}

	/**
	 * Delete a file from the backup directory.
	 *
	 * A part already gone counts as success rather than failure, same reasoning as
	 * {@see \BackupRidge\Storage\Providers\OneDriveProvider::delete_file()} (#1150/#1161):
	 * without this, a group that lost its first part on a prior (partially failed) retention
	 * pass wedges permanently.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote path (relative to backup_dir).
	 * @return bool True on success (including "already gone").
	 */
	public function delete_file( string $remote_path ): bool {
		$this->last_delete_error = '';

		try {
			$file = $this->resolve_path( $remote_path );
		} catch ( RuntimeException $e ) {
			$this->last_delete_error = $e->getMessage();
			return false;
		}

		if ( ! file_exists( $file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Direct filesystem I/O required for local backup storage; WP_Filesystem unavailable in this context.
		$result = unlink( $file );
		if ( ! $result ) {
			$this->last_delete_error = 'unlink() failed (permissions or filesystem error).';
		}
		return $result;
	}

	/**
	 * List files in the backup directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Sub-path within backup_dir (empty for root).
	 * @return array<int, array{name: string, size: int, modified: int}> Array of file info.
	 */
	public function list_files( string $path = '' ): array {
		try {
			$dir = $this->resolve_path( $path );
		} catch ( RuntimeException $e ) {
			return [];
		}

		if ( ! is_dir( $dir ) ) {
			return [];
		}

		$files = [];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- Direct filesystem I/O required for local backup storage; WP_Filesystem unavailable in this context.
		$entries = scandir( $dir );

		if ( false === $entries ) {
			return [];
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$full_path = $dir . '/' . $entry;

			if ( is_file( $full_path ) ) {
				$files[] = [
					'name'     => $entry,
					'size'     => (int) filesize( $full_path ),
					'modified' => (int) filemtime( $full_path ),
				];
			}
		}

		return $files;
	}

	/**
	 * Get storage quota information.
	 *
	 * @since 1.0.0
	 *
	 * @return array{used: int, total: int}|null Quota info or null on failure.
	 */
	public function get_quota(): ?array {
		$dir = $this->get_backup_dir();

		if ( ! is_dir( $dir ) ) {
			return null;
		}

		$free_bytes = disk_free_space( $dir );
		$total      = disk_total_space( $dir );

		if ( false === $free_bytes || false === $total ) {
			return null;
		}

		return [
			'used'  => (int) ( $total - $free_bytes ),
			'total' => (int) $total,
		];
	}

	/**
	 * Get the backup directory path.
	 *
	 * @since 1.0.0
	 *
	 * @return string Backup directory path.
	 */
	private function get_backup_dir(): string {
		return rtrim( (string) $this->config['backup_dir'], '/' );
	}

	/**
	 * Resolve a remote path to an absolute filesystem path.
	 *
	 * Prepends the configured remote_path prefix (e.g. "backups/") so that
	 * list_files, upload_file, delete_file, and download_file all operate in
	 * the same subdirectory — matching how S3Provider and FtpProvider apply
	 * starts with it (dedup) or when remote_path is empty.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote path.
	 * @return string Absolute filesystem path.
	 *
	 * @throws RuntimeException If the path traverses parent directories or escapes backup_dir.
	 */
	private function resolve_path( string $remote_path ): string {
		// Strip leading slash: AbstractProvider::get_remote_path() always returns
		// "/prefix/filename", but we resolve relative to backup_dir below. The
		// is_path_within_backup_dir() check at the end is the real security boundary.
		$remote_path = ltrim( $remote_path, '/' );
		$prefix      = ltrim( (string) ( $this->config['remote_path'] ?? '' ), '/' );

		if ( '' !== $prefix && $remote_path !== $prefix && ! str_starts_with( $remote_path, $prefix . '/' ) ) {
			$remote_path = '' !== $remote_path ? $prefix . '/' . $remote_path : $prefix;
		}

		$path_parts = array_filter(
			explode( '/', $remote_path ),
			static fn ( string $part ): bool => '' !== $part
		);
		foreach ( $path_parts as $path_part ) {
			if ( '..' === $path_part ) {
				throw new RuntimeException( 'Path traversal detected in remote path.' );
			}
		}

		$backup_dir = $this->get_backup_dir();
		$resolved   = '' !== $remote_path ? $backup_dir . '/' . $remote_path : $backup_dir;
		$normalized = wp_normalize_path( $resolved );

		if ( ! $this->is_path_within_backup_dir( $normalized, $backup_dir ) ) {
			throw new RuntimeException( 'Resolved path is outside of backup directory.' );
		}

		return $normalized;
	}

	/**
	 * Check whether a normalized path is inside backup_dir.
	 *
	 * @since 1.23.13
	 *
	 * @param string $path       Candidate normalized path.
	 * @param string $backup_dir Configured backup directory.
	 * @return bool True when candidate is within backup_dir.
	 */
	private function is_path_within_backup_dir( string $path, string $backup_dir ): bool {
		$normalized_dir = rtrim( wp_normalize_path( $backup_dir ), '/' );
		$normalized     = rtrim( $path, '/' );

		if ( $normalized === $normalized_dir ) {
			return true;
		}

		return str_starts_with( $normalized . '/', $normalized_dir . '/' );
	}
}
