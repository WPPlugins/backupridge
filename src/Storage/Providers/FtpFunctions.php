<?php
/**
 * FTP Functions Wrapper
 *
 * Thin wrapper around PHP FTP functions to enable unit testing.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Class FtpFunctions
 *
 * Wraps PHP's built-in FTP functions for dependency injection and testability.
 *
 * @since 1.0.0
 */
class FtpFunctions {

	/**
	 * Connect to an FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host    Hostname.
	 * @param int    $port    Port number.
	 * @param int    $timeout Timeout in seconds.
	 * @return \FTP\Connection|false Connection resource or false on failure.
	 */
	public function connect( string $host, int $port = 21, int $timeout = 30 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required for storage provider.
		return \ftp_connect( $host, $port, $timeout );
	}

	/**
	 * Connect to an FTP server over SSL.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host    Hostname.
	 * @param int    $port    Port number.
	 * @param int    $timeout Timeout in seconds.
	 * @return \FTP\Connection|false Connection resource or false on failure.
	 */
	public function ssl_connect( string $host, int $port = 21, int $timeout = 30 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required for storage provider.
		return \ftp_ssl_connect( $host, $port, $timeout );
	}

	/**
	 * Login to an FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn     Connection resource.
	 * @param string          $username Username.
	 * @param string          $password Password.
	 * @return bool True on success.
	 */
	public function login( $conn, string $username, string $password ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_login( $conn, $username, $password );
	}

	/**
	 * Set passive mode.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn    Connection resource.
	 * @param bool            $passive Whether to enable passive mode.
	 * @return bool True on success.
	 */
	public function pasv( $conn, bool $passive ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_pasv( $conn, $passive );
	}

	/**
	 * Get the current working directory.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @return string|false Current directory or false on failure.
	 */
	public function pwd( $conn ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_pwd( $conn );
	}

	/**
	 * Upload a file to the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn        Connection resource.
	 * @param string          $remote_path Remote file path.
	 * @param string          $local_path  Local file path.
	 * @param int             $mode        Transfer mode (FTP_BINARY or FTP_ASCII).
	 * @return bool True on success.
	 */
	public function put( $conn, string $remote_path, string $local_path, int $mode = FTP_BINARY ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_put( $conn, $remote_path, $local_path, $mode );
	}

	/**
	 * Download a file from the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn        Connection resource.
	 * @param string          $local_path  Local file path.
	 * @param string          $remote_path Remote file path.
	 * @param int             $mode        Transfer mode.
	 * @return bool True on success.
	 */
	public function get( $conn, string $local_path, string $remote_path, int $mode = FTP_BINARY ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_get( $conn, $local_path, $remote_path, $mode );
	}

	/**
	 * Delete a file on the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn        Connection resource.
	 * @param string          $remote_path Remote file path.
	 * @return bool True on success.
	 */
	public function delete( $conn, string $remote_path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_delete( $conn, $remote_path );
	}

	/**
	 * Get the size of a remote file.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn        Connection resource.
	 * @param string          $remote_path Remote file path.
	 * @return int File size in bytes, or -1 if the file doesn't exist or the server
	 *             doesn't support the SIZE command.
	 */
	public function size( $conn, string $remote_path ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_size( $conn, $remote_path );
	}

	/**
	 * Get a detailed list of files in a directory.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @param string          $path Directory path.
	 * @return array<int, string>|false Array of listing strings or false on failure.
	 */
	public function rawlist( $conn, string $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_rawlist( $conn, $path );
	}

	/**
	 * Create a directory on the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @param string          $path Directory path.
	 * @return string|false Directory name on success, false on failure.
	 */
	public function mkdir( $conn, string $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_mkdir( $conn, $path );
	}

	/**
	 * Change the current directory on the FTP server.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @param string          $path Directory path.
	 * @return bool True on success.
	 */
	public function chdir( $conn, string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		// @phpstan-ignore-next-line -- PHP 8.1+ may pass FTP\Connection; phpstan stubs expect resource.
		return \ftp_chdir( $conn, $path );
	}

	/**
	 * Close an FTP connection.
	 *
	 * @since 1.0.0
	 *
	 * @param \FTP\Connection $conn Connection resource.
	 * @return bool True on success.
	 */
	public function close( $conn ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- FTP operations required.
		return \ftp_close( $conn );
	}
}
