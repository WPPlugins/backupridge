<?php
/**
 * Host environment snapshot for backup manifests
 *
 * Captures PHP, WordPress, database, and server configuration at backup time
 * so the environment can be compared when restoring on a different host.
 * Only reads constants and ini values -- no network calls or heavy I/O.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Captures a lightweight snapshot of the host environment for inclusion
 * in backup manifests. Never stores secrets (passwords, auth keys/salts).
 *
 * @since 1.0.0
 */
class HostEnvironmentSnapshot {

	/**
	 * PHP extensions relevant to backup/restore operations.
	 *
	 * @var array<int, string>
	 */
	private const RELEVANT_EXTENSIONS = [
		'zip',
		'mysqli',
		'curl',
		'openssl',
		'zlib',
		'mbstring',
		'json',
		'sodium',
		'intl',
		'exif',
		'gd',
		'imagick',
	];

	/**
	 * Capture the current host environment.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Environment snapshot (JSON-serializable, no secrets).
	 */
	public static function capture(): array {
		return [
			'php'       => self::capture_php(),
			'wordpress' => self::capture_wordpress(),
			'database'  => self::capture_database(),
			'server'    => self::capture_server(),
			'io'        => self::capture_io(),
		];
	}

	/**
	 * Capture PHP runtime information.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> PHP configuration snapshot.
	 */
	private static function capture_php(): array {
		return [
			'version'             => PHP_VERSION,
			'sapi'                => PHP_SAPI,
			'memory_limit'        => (string) \ini_get( 'memory_limit' ),
			'max_execution_time'  => (string) \ini_get( 'max_execution_time' ),
			'upload_max_filesize' => (string) \ini_get( 'upload_max_filesize' ),
			'post_max_size'       => (string) \ini_get( 'post_max_size' ),
			'max_input_vars'      => (string) \ini_get( 'max_input_vars' ),
			'extensions'          => self::capture_extensions(),
		];
	}

	/**
	 * Capture loaded status of backup-relevant PHP extensions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, bool> Extension name => loaded.
	 */
	private static function capture_extensions(): array {
		$result = [];
		foreach ( self::RELEVANT_EXTENSIONS as $ext ) {
			$result[ $ext ] = \extension_loaded( $ext );
		}
		return $result;
	}

	/**
	 * Capture WordPress configuration.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> WordPress configuration snapshot.
	 */
	private static function capture_wordpress(): array {
		return [
			'version'          => \function_exists( 'get_bloginfo' ) ? \get_bloginfo( 'version' ) : 'unknown',
			'site_url'         => \function_exists( 'site_url' ) ? \site_url() : '',
			'home_url'         => \function_exists( 'home_url' ) ? \home_url() : '',
			'abspath'          => \defined( 'ABSPATH' ) ? ABSPATH : '',
			'content_dir'      => \defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '',
			'plugin_dir'       => \defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
			'uploads_dir'      => self::get_uploads_dir(),
			'table_prefix'     => $GLOBALS['table_prefix'] ?? 'wp_',
			'locale'           => \function_exists( 'get_locale' ) ? \get_locale() : 'en_US',
			'is_multisite'     => \function_exists( 'is_multisite' ) ? \is_multisite() : false,
			'wp_debug'         => \defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_memory_limit'  => \defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'wp_max_memory_limit' => \defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : '',
			'active_theme'     => \function_exists( 'get_option' ) ? \get_option( 'stylesheet', '' ) : '',
			'active_plugins'   => self::get_active_plugins(),
		];
	}

	/**
	 * Capture database configuration (no password or credentials).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Database configuration snapshot.
	 */
	private static function capture_database(): array {
		return [
			'name'           => \defined( 'DB_NAME' ) ? DB_NAME : '',
			'host'           => \defined( 'DB_HOST' ) ? DB_HOST : '',
			'charset'        => \defined( 'DB_CHARSET' ) ? DB_CHARSET : '',
			'collate'        => \defined( 'DB_COLLATE' ) ? DB_COLLATE : '',
			'server_version' => self::get_mysql_version(),
		];
	}

	/**
	 * Capture server information.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Server configuration snapshot.
	 */
	private static function capture_server(): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via sanitize_text_field() in the same expression.
		$software = isset( $_SERVER['SERVER_SOFTWARE'] )
			? \sanitize_text_field( \wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
			: '';

		return [
			'software' => $software,
			'os'       => PHP_OS_FAMILY . ' ' . php_uname( 'r' ),
		];
	}

	/**
	 * Capture the last measured disk I/O tier, if any (#449/#591).
	 *
	 * Reads the cached result of the bounded write+read microbenchmark that
	 * `HostCapabilityDetector::test_disk_io()` runs on the manual "Auto-detect"
	 * AJAX action -- never re-probes here, since `capture()` runs during a backup
	 * and the probe must never run during a backup. If the host has never run
	 * Auto-detect, all values are null.
	 *
	 * Visible-to-user only (backup manifest inside the user's own archive, and a
	 * support bundle the admin downloads on demand) -- not telemetry, no outbound
	 * network call.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> io_tier, disk_write_mbps, disk_read_mbps, measured_at
	 *                               (string|null, float|null, float|null, string|null).
	 */
	private static function capture_io(): array {
		$cached = HostCapabilityDetector::get_cached_io_probe();

		if ( null === $cached ) {
			return [
				'io_tier'         => null,
				'disk_write_mbps' => null,
				'disk_read_mbps'  => null,
				'measured_at'     => null,
			];
		}

		return [
			'io_tier'         => $cached['io_tier'] ?? null,
			'disk_write_mbps' => $cached['disk_write_mbps'] ?? null,
			'disk_read_mbps'  => $cached['disk_read_mbps'] ?? null,
			'measured_at'     => isset( $cached['measured_at'] )
				? \gmdate( 'Y-m-d\TH:i:s\Z', (int) $cached['measured_at'] )
				: null,
		];
	}

	/**
	 * Get the uploads base directory.
	 *
	 * @since 1.0.0
	 *
	 * @return string Uploads base directory path.
	 */
	private static function get_uploads_dir(): string {
		if ( ! \function_exists( 'wp_upload_dir' ) ) {
			return '';
		}
		$upload_dir = \wp_upload_dir();
		return $upload_dir['basedir'] ?? '';
	}

	/**
	 * Get the list of active plugins (names only, no paths with secrets).
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> Active plugin basenames (e.g. 'akismet/akismet.php').
	 */
	private static function get_active_plugins(): array {
		if ( ! \function_exists( 'get_option' ) ) {
			return [];
		}
		$plugins = \get_option( 'active_plugins', [] );
		return \is_array( $plugins ) ? \array_values( $plugins ) : [];
	}

	/**
	 * Get MySQL server version string.
	 *
	 * @since 1.0.0
	 *
	 * @return string MySQL version or empty string if unavailable.
	 */
	private static function get_mysql_version(): string {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! \is_object( $GLOBALS['wpdb'] ) ) {
			return '';
		}

		$wpdb = $GLOBALS['wpdb'];

		if ( \method_exists( $wpdb, 'db_version' ) ) {
			return (string) $wpdb->db_version();
		}

		return '';
	}
}
