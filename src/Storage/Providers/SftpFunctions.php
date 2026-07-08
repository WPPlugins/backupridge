<?php
/**
 * SFTP Functions Wrapper
 *
 * Thin wrapper around PHP SSH2/SFTP functions to enable unit testing.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Class SftpFunctions
 *
 * Wraps PHP's ssh2_* functions for dependency injection and testability.
 *
 * @since 1.0.0
 */
class SftpFunctions {

	/**
	 * Check if the SSH2 extension is available.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if ssh2 extension is loaded.
	 */
	public function is_available(): bool {
		return \function_exists( 'ssh2_connect' );
	}

	/**
	 * Connect to an SSH server.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host Hostname.
	 * @param int    $port Port number.
	 * @return resource|false SSH2 connection resource or false on failure.
	 */
	public function connect( string $host, int $port = 22 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required for SFTP provider.
		return \ssh2_connect( $host, $port );
	}

	/**
	 * Authenticate with a password.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $session  SSH2 session.
	 * @param string   $username Username.
	 * @param string   $password Password.
	 * @return bool True on success.
	 */
	public function auth_password( $session, string $username, string $password ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_auth_password( $session, $username, $password );
	}

	/**
	 * Authenticate with a public key.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $session     SSH2 session.
	 * @param string   $username    Username.
	 * @param string   $pubkey_file Public key file path.
	 * @param string   $privkey_file Private key file path.
	 * @param string   $passphrase  Key passphrase (optional).
	 * @return bool True on success.
	 */
	public function auth_pubkey_file( $session, string $username, string $pubkey_file, string $privkey_file, string $passphrase = '' ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_auth_pubkey_file( $session, $username, $pubkey_file, $privkey_file, $passphrase );
	}

	/**
	 * Initialize the SFTP subsystem.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $session SSH2 session.
	 * @return resource|false SFTP resource or false on failure.
	 */
	public function sftp( $session ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_sftp( $session );
	}

	/**
	 * Get stat info about a remote file.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp SFTP resource.
	 * @param string   $path Remote path.
	 * @return array<string, mixed>|false Stat array or false on failure.
	 */
	public function stat( $sftp, string $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_sftp_stat( $sftp, $path );
	}

	/**
	 * Delete a remote file.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp SFTP resource.
	 * @param string   $path Remote path.
	 * @return bool True on success.
	 */
	public function unlink( $sftp, string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_sftp_unlink( $sftp, $path );
	}

	/**
	 * Create a remote directory.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp      SFTP resource.
	 * @param string   $path      Directory path.
	 * @param int      $mode      Directory permissions.
	 * @param bool     $recursive Create parent directories.
	 * @return bool True on success.
	 */
	public function mkdir( $sftp, string $path, int $mode = 0755, bool $recursive = true ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- SSH2 operations required.
		return \ssh2_sftp_mkdir( $sftp, $path, $mode, $recursive );
	}

	/**
	 * Read a file from the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp SFTP resource.
	 * @param string   $path Remote path.
	 * @return string|false File contents or false on failure.
	 */
	public function file_get_contents( $sftp, string $path ) {
		$sftp_id = (int) $sftp;
		$stream  = "ssh2.sftp://{$sftp_id}{$path}";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading from SFTP stream.
		return \file_get_contents( $stream );
	}

	/**
	 * Write a file to the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp    SFTP resource.
	 * @param string   $path    Remote path.
	 * @param string   $content File content.
	 * @return int|false Number of bytes written or false on failure.
	 */
	public function file_put_contents( $sftp, string $path, string $content ) {
		$sftp_id = (int) $sftp;
		$stream  = "ssh2.sftp://{$sftp_id}{$path}";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to SFTP stream.
		return \file_put_contents( $stream, $content );
	}

	/**
	 * Scan a directory on the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp SFTP resource.
	 * @param string   $path Remote path.
	 * @return array<int, string>|false Array of filenames or false on failure.
	 */
	public function scandir( $sftp, string $path ) {
		$sftp_id = (int) $sftp;
		$stream  = "ssh2.sftp://{$sftp_id}{$path}";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- Scanning SFTP directory.
		return @\scandir( $stream );
	}

	/**
	 * Upload a local file to the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp       SFTP resource.
	 * @param string   $local_path Local file path.
	 * @param string   $remote_path Remote file path.
	 * @return bool True on success.
	 */
	public function upload( $sftp, string $local_path, string $remote_path ): bool {
		$sftp_id = (int) $sftp;
		$stream  = "ssh2.sftp://{$sftp_id}{$remote_path}";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local file for SFTP upload.
		$content = \file_get_contents( $local_path );
		if ( false === $content ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to SFTP stream.
		$bytes = \file_put_contents( $stream, $content );
		return false !== $bytes;
	}

	/**
	 * Download a file from the SFTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param resource $sftp        SFTP resource.
	 * @param string   $remote_path Remote file path.
	 * @param string   $local_path  Local file path.
	 * @return bool True on success.
	 */
	public function download( $sftp, string $remote_path, string $local_path ): bool {
		$content = $this->file_get_contents( $sftp, $remote_path );
		if ( false === $content ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing local file from SFTP download.
		$bytes = file_put_contents( $local_path, $content );
		return false !== $bytes;
	}
}
