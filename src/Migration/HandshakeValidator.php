<?php
/**
 * Handshake validator — pre-flight checks for site migration
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Runs pre-flight checks on source and destination sites before a migration begins.
 *
 * Each check returns an associative array with:
 *   - name    (string) machine-readable identifier
 *   - status  (string) 'pass' | 'warn' | 'fail'
 *   - message (string) human-readable explanation
 *
 * @since 1.25.0
 */
class HandshakeValidator {

	/**
	 * Run pre-flight checks on the destination site.
	 *
	 * @param array<string,mixed> $source_info Info sent by source in handshake payload
	 *                                         (may include 'estimated_size_bytes', 'source_php_version').
	 * @return array<int,array<string,string>>
	 */
	public static function check_destination( array $source_info = [] ): array {
		$checks = [];

		$checks[] = self::check_php_version( (string) ( $source_info['source_php_version'] ?? '' ) );
		$checks[] = self::check_disk_space( (int) ( $source_info['estimated_size_bytes'] ?? 0 ) );
		$checks[] = self::check_memory_limit();
		$checks[] = self::check_db_permissions();
		$checks[] = self::check_writable_paths();

		return $checks;
	}

	/**
	 * Run pre-flight checks on the source site.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function check_source(): array {
		$checks = [];

		$checks[] = self::check_php_version();
		$checks[] = self::check_curl_extension();
		$checks[] = self::check_openssl_extension();
		$checks[] = self::check_memory_limit();

		return $checks;
	}

	/**
	 * Return true if any check in the array has status 'fail'.
	 *
	 * @param array<int,array<string,string>> $checks Checks array.
	 * @return bool
	 */
	public static function has_blocking_failures( array $checks ): bool {
		foreach ( $checks as $check ) {
			if ( 'fail' === ( $check['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Individual checks
	// -------------------------------------------------------------------------

	/**
	 * Check PHP version, optionally comparing against source site version.
	 *
	 * @param string $source_php_version Optional: PHP version on the source site.
	 * @return array<string,string>
	 */
	private static function check_php_version( string $source_php_version = '' ): array {
		$current = PHP_VERSION;

		if ( version_compare( $current, '8.0.0', '<' ) ) {
			return [
				'name'    => 'php_version',
				'status'  => 'fail',
				'message' => sprintf( 'PHP 8.0+ required; found %s', $current ),
			];
		}

		if ( '' !== $source_php_version && version_compare( $current, $source_php_version, '<' ) ) {
			return [
				'name'    => 'php_version',
				'status'  => 'warn',
				'message' => sprintf(
					'Destination PHP %s is older than source PHP %s. Consider upgrading.',
					$current,
					$source_php_version
				),
			];
		}

		return [
			'name'    => 'php_version',
			'status'  => 'pass',
			'message' => sprintf( 'PHP %s', $current ),
		];
	}

	/**
	 * Check available disk space against the estimated archive size.
	 *
	 * @param int $estimated_size_bytes Estimated archive size in bytes from source.
	 * @return array<string,string>
	 */
	private static function check_disk_space( int $estimated_size_bytes ): array {
		$free = @disk_free_space( defined( 'ABSPATH' ) ? \ABSPATH : sys_get_temp_dir() );
		if ( false === $free ) {
			return [
				'name'    => 'disk_space',
				'status'  => 'warn',
				'message' => 'Could not determine free disk space.',
			];
		}

		$free = (int) $free;

		if ( $estimated_size_bytes > 0 ) {
			if ( $free < $estimated_size_bytes ) {
				return [
					'name'    => 'disk_space',
					'status'  => 'fail',
					'message' => sprintf(
						'Insufficient disk space: %s free, ~%s required.',
						size_format( $free ),
						size_format( $estimated_size_bytes )
					),
				];
			}
			if ( $free < (int) ( $estimated_size_bytes * 1.5 ) ) {
				return [
					'name'    => 'disk_space',
					'status'  => 'warn',
					'message' => sprintf(
						'Low disk space: %s free. Recommended: 1.5× the archive size.',
						size_format( $free )
					),
				];
			}
		}

		return [
			'name'    => 'disk_space',
			'status'  => 'pass',
			'message' => sprintf( '%s free', size_format( $free ) ),
		];
	}

	/**
	 * Check PHP memory_limit is sufficient (warn below 256M).
	 *
	 * @return array<string,string>
	 */
	private static function check_memory_limit(): array {
		$limit_str = ini_get( 'memory_limit' );
		$limit     = self::parse_memory_limit( (string) $limit_str );

		if ( $limit > 0 && $limit < 256 * 1024 * 1024 ) {
			return [
				'name'    => 'memory_limit',
				'status'  => 'warn',
				'message' => sprintf( 'PHP memory_limit is %s. Recommended: 256M or higher.', $limit_str ),
			];
		}

		return [
			'name'    => 'memory_limit',
			'status'  => 'pass',
			'message' => sprintf( 'memory_limit: %s', '' !== $limit_str ? $limit_str : 'unknown' ),
		];
	}

	/**
	 * Check database user has CREATE TABLE and DROP TABLE permissions.
	 *
	 * @return array<string,string>
	 */
	private static function check_db_permissions(): array {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return [
				'name'    => 'db_permissions',
				'status'  => 'warn',
				'message' => 'Database not available in this context.',
			];
		}

		// Temporary test table: $wpdb->prefix . 'backupridge_migration_test_' . time().
		// The name is constructed entirely from the wpdb prefix (a trusted WP constant) and a
		// Unix timestamp — no user input. CREATE/DROP TABLE require an identifier, not a value,
		// so $wpdb->prepare() cannot be used; the backtick-quoted name is safe.
		// The table is dropped immediately after the check (even on failure, see below).
		$table = esc_sql( $wpdb->prefix . 'backupridge_migration_test_' . time() );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- DDL permission probe; $table is $wpdb->prefix + timestamp only (no user input); CREATE/DROP TABLE take an identifier, not a value, so prepare() cannot be used.
		$created = $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (id INT)" );
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		if ( false === $created ) {
			return [
				'name'    => 'db_permissions',
				'status'  => 'fail',
				'message' => 'Cannot CREATE TABLE. Check database user permissions.',
			];
		}

		return [
			'name'    => 'db_permissions',
			'status'  => 'pass',
			'message' => 'CREATE TABLE / DROP TABLE permissions confirmed.',
		];
	}

	/**
	 * Check that key filesystem paths are writable.
	 *
	 * @return array<string,string>
	 */
	private static function check_writable_paths(): array {
		$paths = [
			defined( 'ABSPATH' ) ? \ABSPATH : '',
			defined( 'WP_CONTENT_DIR' ) ? \WP_CONTENT_DIR : '',
		];

		foreach ( $paths as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem is not bootstrapped during migration handshake; direct is_writable() needed for path check.
			if ( '' !== $path && ! is_writable( $path ) ) {
				return [
					'name'    => 'writable_paths',
					'status'  => 'warn',
					'message' => sprintf( 'Path may not be writable: %s', esc_html( $path ) ),
				];
			}
		}

		return [
			'name'    => 'writable_paths',
			'status'  => 'pass',
			'message' => 'Key directories are writable.',
		];
	}

	/**
	 * Check that the cURL extension is loaded.
	 *
	 * @return array<string,string>
	 */
	private static function check_curl_extension(): array {
		if ( ! extension_loaded( 'curl' ) ) {
			return [
				'name'    => 'curl_extension',
				'status'  => 'fail',
				'message' => 'cURL extension is required for push migration.',
			];
		}
		return [
			'name'    => 'curl_extension',
			'status'  => 'pass',
			'message' => 'cURL extension loaded.',
		];
	}

	/**
	 * Check that the OpenSSL extension is loaded.
	 *
	 * @return array<string,string>
	 */
	private static function check_openssl_extension(): array {
		if ( ! extension_loaded( 'openssl' ) ) {
			return [
				'name'    => 'openssl_extension',
				'status'  => 'fail',
				'message' => 'OpenSSL extension is required.',
			];
		}
		return [
			'name'    => 'openssl_extension',
			'status'  => 'pass',
			'message' => 'OpenSSL extension loaded.',
		];
	}

	/**
	 * Parse a PHP memory_limit string to bytes.
	 *
	 * @param string $val e.g. '256M', '1G', '-1'.
	 * @return int Bytes, or -1 for unlimited.
	 */
	private static function parse_memory_limit( string $val ): int {
		if ( '' === $val || '-1' === $val ) {
			return -1;
		}
		$unit  = strtolower( substr( $val, -1 ) );
		$bytes = (int) $val;
		switch ( $unit ) {
			case 'g':
				$bytes *= 1073741824;
				break;
			case 'm':
				$bytes *= 1048576;
				break;
			case 'k':
				$bytes *= 1024;
				break;
		}
		return $bytes;
	}
}
