<?php
/**
 * SFTP Storage Provider
 *
 * Stores backup archives on a remote server via SFTP (SSH File Transfer Protocol).
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

use BackupRidge\Storage\AbstractProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Class SftpProvider
 *
 * Implements SFTP file operations for remote backup storage.
 * Requires the PHP ssh2 extension.
 *
 * @since 1.0.0
 */
class SftpProvider extends AbstractProvider {

	/**
	 * SFTP functions wrapper for testability.
	 *
	 * @since 1.0.0
	 * @var SftpFunctions
	 */
	private SftpFunctions $sftp_fn;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config  Provider configuration.
	 *                                      Required: 'host', 'username', and either 'password' or 'private_key'.
	 * @param SftpFunctions|null   $sftp_fn SFTP functions wrapper (for testing).
	 */
	public function __construct( array $config, ?SftpFunctions $sftp_fn = null ) {
		parent::__construct( $config );
		$this->validate_sftp_config();
		$this->sftp_fn = $sftp_fn ?? new SftpFunctions();
	}

	/**
	 * Test the SFTP connection.
	 *
	 * Checks the configured remote path or its nearest existing ancestor, rather
	 * than requiring the exact configured path to already exist: upload_file()
	 * creates missing directories on demand, so a not-yet-created subdirectory
	 * shouldn't fail the connection test.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if connection and authentication succeed.
	 */
	public function test_connection(): bool {
		try {
			$sftp = $this->connect();
			$path = $this->get_sftp_remote_path();
			$path = '' !== $path ? $path : '/';

			while ( true ) {
				if ( false !== $this->sftp_fn->stat( $sftp, $path ) ) {
					return true;
				}
				if ( '/' === $path ) {
					return false;
				}
				$path = dirname( $path );
			}
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Upload a file via SFTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $local_path  Local file path.
	 * @param string $remote_path Remote file path.
	 * @return bool True on success.
	 */
	public function upload_file( string $local_path, string $remote_path ): bool {
		try {
			$sftp        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );

			// Ensure remote directory exists.
			$dir = dirname( $full_remote );
			@$this->sftp_fn->mkdir( $sftp, $dir, 0755, true );

			return $this->sftp_fn->upload( $sftp, $local_path, $full_remote );
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Download a file via SFTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @param string $local_path  Local file path.
	 * @return bool True on success.
	 */
	public function download_file( string $remote_path, string $local_path ): bool {
		try {
			$sftp        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );
			return $this->sftp_fn->download( $sftp, $full_remote, $local_path );
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Delete a file via SFTP.
	 *
	 * `ssh2_sftp_unlink()` gives no error detail, only a bool -- a failed delete followed by
	 * `stat()` also failing (the one signal the protocol exposes for "doesn't exist") is
	 * treated as success rather than failure, same reasoning as
	 * {@see \BackupRidge\Storage\Providers\OneDriveProvider::delete_file()} (#1150/#1161):
	 * without this, a group that lost its first part on a prior (partially failed) retention
	 * pass wedges permanently.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @return bool True on success (including "already gone").
	 */
	public function delete_file( string $remote_path ): bool {
		$this->last_delete_error = '';

		try {
			$sftp        = $this->connect();
			$full_remote = $this->build_remote_path( $remote_path );
			if ( $this->sftp_fn->unlink( $sftp, $full_remote ) ) {
				return true;
			}
			if ( false === $this->sftp_fn->stat( $sftp, $full_remote ) ) {
				return true;
			}
			$this->last_delete_error = 'SFTP delete failed (file still present or server error).';
			return false;
		} catch ( \RuntimeException $e ) {
			$this->last_delete_error = $e->getMessage();
			return false;
		}
	}

	/**
	 * List files in a directory via SFTP.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Sub-path (empty for configured remote_path).
	 * @return array<int, array{name: string, size: int, modified: int}> File info array.
	 */
	public function list_files( string $path = '' ): array {
		try {
			$sftp     = $this->connect();
			$list_dir = '' !== $path ? $this->build_remote_path( $path ) : $this->get_sftp_remote_path();
			$entries  = $this->sftp_fn->scandir( $sftp, $list_dir );

			if ( false === $entries ) {
				return [];
			}

			$files = [];
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}

				$full_path = rtrim( $list_dir, '/' ) . '/' . $entry;
				$stat      = $this->sftp_fn->stat( $sftp, $full_path );

				if ( false === $stat ) {
					continue;
				}

				// Only include regular files (not directories).
				// S_ISREG check: file mode has 0100000 bit set.
				if ( isset( $stat['mode'] ) && ( $stat['mode'] & 0100000 ) ) {
					$files[] = [
						'name'     => $entry,
						'size'     => (int) ( $stat['size'] ?? 0 ),
						'modified' => (int) ( $stat['mtime'] ?? 0 ),
					];
				}
			}

			return $files;
		} catch ( \RuntimeException $e ) {
			return [];
		}
	}

	/**
	 * Get storage quota. SFTP has no standard quota API.
	 *
	 * @since 1.0.0
	 *
	 * @return null Always null for SFTP.
	 */
	public function get_quota(): ?array {
		return null;
	}

	/**
	 * Connect and authenticate to the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @return resource SFTP resource.
	 *
	 * @throws \RuntimeException If connection, auth, or SFTP init fails.
	 */
	private function connect() {
		$host = (string) $this->config['host'];
		$port = (int) ( $this->config['port'] ?? 22 );

		$session = $this->sftp_fn->connect( $host, $port );

		if ( false === $session ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
			throw new \RuntimeException(
				sprintf( 'Failed to connect to SFTP server %s:%d', $host, $port )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Authenticate with private key or password.
		$authenticated = false;
		$username      = (string) $this->config['username'];

		if ( ! empty( $this->config['private_key'] ) ) {
			$key_file      = (string) $this->config['private_key'];
			$pub_file      = $key_file . '.pub';
			$authenticated = $this->sftp_fn->auth_pubkey_file( $session, $username, $pub_file, $key_file );
		}

		if ( ! $authenticated && ! empty( $this->config['password'] ) ) {
			$authenticated = $this->sftp_fn->auth_password( $session, $username, (string) $this->config['password'] );
		}

		if ( ! $authenticated ) {
			throw new \RuntimeException( 'SFTP authentication failed' );
		}

		$sftp = $this->sftp_fn->sftp( $session );

		if ( false === $sftp ) {
			throw new \RuntimeException( 'Failed to initialize SFTP subsystem' );
		}

		return $sftp;
	}

	/**
	 * Validate SFTP-specific configuration.
	 *
	 * @since 1.0.0
	 *
	 * @throws \InvalidArgumentException If required fields are missing.
	 */
	private function validate_sftp_config(): void {
		$this->validate_config( [ 'host', 'username' ] );

		$has_password    = ! empty( $this->config['password'] );
		$has_private_key = ! empty( $this->config['private_key'] );

		if ( ! $has_password && ! $has_private_key ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
			throw new \InvalidArgumentException(
				\__( 'SFTP provider requires either password or private_key', 'backupridge' )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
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
		$base = $this->get_sftp_remote_path();
		return rtrim( $base, '/' ) . '/' . ltrim( $relative_path, '/' );
	}

	/**
	 * Get the configured remote path.
	 *
	 * @since 1.0.0
	 *
	 * @return string Remote path.
	 */
	private function get_sftp_remote_path(): string {
		return (string) ( $this->config['remote_path'] ?? '/' );
	}
}
