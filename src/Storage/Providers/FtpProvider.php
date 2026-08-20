<?php
/**
 * FTP Storage Provider
 *
 * Stores backup archives on a remote FTP server.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

use BackupRidge\Storage\AbstractProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Class FtpProvider
 *
 * Implements FTP/FTPS file operations for remote backup storage.
 *
 * @since 1.0.0
 */
class FtpProvider extends AbstractProvider {

	/**
	 * FTP functions wrapper for testability.
	 *
	 * @since 1.0.0
	 * @var FtpFunctions
	 */
	private FtpFunctions $ftp;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 *                                     Required: 'host', 'username', 'password'.
	 * @param FtpFunctions|null    $ftp    FTP functions wrapper (for testing).
	 */
	public function __construct( array $config, ?FtpFunctions $ftp = null ) {
		parent::__construct( $config );
		$this->validate_config( [ 'host', 'username', 'password' ] );
		$this->ftp = $ftp ?? new FtpFunctions();
	}

	/**
	 * Test FTP connection.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if connection, login, and directory listing succeed.
	 */
	public function test_connection(): bool {
		try {
			$conn = $this->connect();
			$pwd  = $this->ftp->pwd( $conn );
			$this->ftp->close( $conn );
			return false !== $pwd;
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Upload a file via FTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $local_path  Local file path.
	 * @param string $remote_path Remote file path.
	 * @return bool True on success.
	 */
	public function upload_file( string $local_path, string $remote_path ): bool {
		try {
			$conn        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );

			// Ensure remote directory exists.
			$this->ensure_remote_dir( $conn, dirname( $full_remote ) );

			$result = $this->ftp->put( $conn, $full_remote, $local_path, FTP_BINARY );
			$this->ftp->close( $conn );
			return $result;
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Download a file via FTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @param string $local_path  Local file path.
	 * @return bool True on success.
	 */
	public function download_file( string $remote_path, string $local_path ): bool {
		try {
			$conn        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );
			$result      = $this->ftp->get( $conn, $local_path, $full_remote, FTP_BINARY );
			$this->ftp->close( $conn );
			return $result;
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Delete a file via FTP.
	 *
	 * `ftp_delete()` gives no error detail, only a bool -- a failed delete followed by
	 * `ftp_size()` reporting -1 ("doesn't exist") is the one signal the protocol exposes for
	 * "already gone", so that's treated as success rather than failure, same reasoning as
	 * {@see \BackupRidge\Storage\Providers\OneDriveProvider::delete_file()} (#1150/#1161):
	 * without this, a group that lost its first part on a prior (partially failed) retention
	 * pass wedges permanently. (A server that doesn't support the SIZE command also reports -1
	 * for a file that does exist; this is a best-effort signal given what ftp_delete() exposes,
	 * not a guarantee.)
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @return bool True on success (including "already gone").
	 */
	public function delete_file( string $remote_path ): bool {
		$this->last_delete_error = '';

		try {
			$conn        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );
			$result      = $this->ftp->delete( $conn, $full_remote );
			if ( ! $result ) {
				$result = -1 === $this->ftp->size( $conn, $full_remote );
				if ( ! $result ) {
					$this->last_delete_error = 'FTP delete failed (file still present or server error).';
				}
			}
			$this->ftp->close( $conn );
			return $result;
		} catch ( \RuntimeException $e ) {
			$this->last_delete_error = $e->getMessage();
			return false;
		}
	}

	/**
	 * List files in a directory via FTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Sub-path (empty for configured remote_path).
	 * @return array<int, array{name: string, size: int, modified: string}> File info array.
	 */
	public function list_files( string $path = '' ): array {
		try {
			$conn     = $this->connect();
			$list_dir = '' !== $path ? $this->build_remote_path( $path ) : $this->get_ftp_remote_path();
			$rawlist  = $this->ftp->rawlist( $conn, $list_dir );
			$this->ftp->close( $conn );

			if ( false === $rawlist ) {
				return [];
			}

			return $this->parse_rawlist( $rawlist );
		} catch ( \RuntimeException $e ) {
			return [];
		}
	}

	/**
	 * Get storage quota. FTP has no standard quota API.
	 *
	 * @since 1.0.0
	 *
	 * @return null Always null for FTP.
	 */
	public function get_quota(): ?array {
		return null;
	}

	/**
	 * Connect to the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @return \FTP\Connection FTP connection resource.
	 *
	 * @throws \RuntimeException If connection or login fails.
	 */
	private function connect() {
		$host    = (string) $this->config['host'];
		$port    = (int) ( $this->config['port'] ?? 21 );
		$ssl     = (bool) ( $this->config['ssl'] ?? false );
		$passive = (bool) ( $this->config['passive'] ?? true );
		$timeout = (int) ( $this->config['timeout'] ?? 30 );

		$conn = $ssl
			? $this->ftp->ssl_connect( $host, $port, $timeout )
			: $this->ftp->connect( $host, $port, $timeout );

		if ( false === $conn ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
			throw new \RuntimeException(
				sprintf( 'Failed to connect to FTP server %s:%d', $host, $port )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( ! $this->ftp->login( $conn, (string) $this->config['username'], (string) $this->config['password'] ) ) {
			$this->ftp->close( $conn );
			throw new \RuntimeException( 'FTP login failed' );
		}

		$this->ftp->pasv( $conn, $passive );

		return $conn;
	}

	/**
	 * Build a full remote path from the configured base.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative_path Relative path.
	 * @return string Full remote path.
	 */
	private function build_remote_path( string $relative_path ): string {
		$base = $this->get_ftp_remote_path();
		return rtrim( $base, '/' ) . '/' . ltrim( $relative_path, '/' );
	}

	/**
	 * Get the configured remote path.
	 *
	 * @since 1.0.0
	 *
	 * @return string Remote path.
	 */
	private function get_ftp_remote_path(): string {
		return (string) ( $this->config['remote_path'] ?? '/' );
	}

	/**
	 * Ensure a remote directory exists (create recursively if needed).
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @param string          $dir  Directory path.
	 */
	private function ensure_remote_dir( $conn, string $dir ): void {
		$normalized = trim( $dir );
		if ( '' === $normalized || '/' === $normalized ) {
			return;
		}

		// If path is absolute, start from root to keep behaviour consistent.
		if ( '/' === $normalized[0] ) {
			$this->ftp->chdir( $conn, '/' );
		}

		$parts = explode( '/', trim( $normalized, '/' ) );
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			if ( $this->ftp->chdir( $conn, $part ) ) {
				continue;
			}

			// Suppress errors — directory may already exist due to parallel runs.
			@$this->ftp->mkdir( $conn, $part );
			$this->ftp->chdir( $conn, $part );
		}
	}

	/**
	 * Parse FTP rawlist output into structured file info.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $rawlist Raw listing strings.
	 * @return array<int, array{name: string, size: int, modified: string}> File info array.
	 */
	private function parse_rawlist( array $rawlist ): array {
		$files = [];

		foreach ( $rawlist as $line ) {
			// Skip directory entries (lines starting with 'd').
			if ( str_starts_with( $line, 'd' ) ) {
				continue;
			}

			// Unix-style: -rw-r--r-- 1 user group 12345 Jan 15 10:30 filename.zip.
			// phpcs:ignore WordPress.WP.AlternativeFunctions -- Regex parsing of FTP output.
			if ( preg_match( '/^-\S+\s+\d+\s+\S+\s+\S+\s+(\d+)\s+(\S+\s+\S+\s+\S+)\s+(.+)$/', $line, $matches ) ) {
				$files[] = [
					'name'     => $matches[3],
					'size'     => (int) $matches[1],
					'modified' => $matches[2],
				];
			}
		}

		return $files;
	}
}
