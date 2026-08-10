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
	 * @param array<string, mixed>|null $capabilities Optional `HostCapabilityDetector::detect()`
	 *                                                result the caller already has, so the io
	 *                                                section reports the same measurement the
	 *                                                caller does instead of reading a cache the
	 *                                                probe has not written yet (#612). Backup
	 *                                                callers pass null -- capture() must never
	 *                                                trigger a probe.
	 * @return array<string, mixed> Environment snapshot (JSON-serializable, no secrets).
	 */
	public static function capture( ?array $capabilities = null ): array {
		return [
			'php'       => self::capture_php(),
			'wordpress' => self::capture_wordpress(),
			'database'  => self::capture_database(),
			'server'    => self::capture_server(),
			'io'        => self::capture_io( $capabilities ),
		];
	}

	/**
	 * Capture PHP runtime information.
	 *
	 * `max_execution_time` comes from the snapshot TimeoutManager takes in
	 * Plugin::init(), not from a bare ini_get() (#633). Three of the four callers of
	 * capture() run mid-backup, after TimeoutManager::init() has already called
	 * set_time_limit( 900 ), so reading ini here wrote the plugin's own setting into
	 * the manifest under a key that reads as host configuration -- the same defect
	 * #611 fixed in the job log, and the reason #582's support bundle reported
	 * `max_execution_time: 0` while the job log for the same host reported 900.
	 *
	 * The plugin's own limit is still recorded, under `plugin_time_limit`, alongside
	 * the measured kill window -- which is what actually governs the run on hosts that
	 * terminate requests regardless of PHP's limits. A manifest is the durable record
	 * inside the user's archive and what a restore compares environments against, so
	 * all three belong in it, each attributed to whoever set it.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> PHP configuration snapshot.
	 */
	private static function capture_php(): array {
		$kill_window      = HostPerformanceProfile::get_kill_window_seconds();
		$tolerated_window = HostPerformanceProfile::get_tolerated_window_seconds();

		return [
			'version'                      => PHP_VERSION,
			'sapi'                         => PHP_SAPI,
			'memory_limit'                 => (string) \ini_get( 'memory_limit' ),
			'max_execution_time'           => TimeoutManager::get_host_max_execution_time(),
			'plugin_time_limit'            => TimeoutManager::get_applied_time_limit(),
			'measured_kill_window_seconds' => null !== $kill_window ? (int) \round( $kill_window ) : null,
			'tolerated_window_seconds'     => null !== $tolerated_window ? (int) \round( $tolerated_window ) : null,
			'upload_max_filesize'          => (string) \ini_get( 'upload_max_filesize' ),
			'post_max_size'                => (string) \ini_get( 'post_max_size' ),
			'max_input_vars'               => (string) \ini_get( 'max_input_vars' ),
			'extensions'                   => self::capture_extensions(),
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
	 * Capture the host's I/O tier and the evidence behind it (#449/#591/#610).
	 *
	 * Reads options only -- the cached burst-write probe from the manual "Auto-detect"
	 * AJAX action, layered under the sustained archive throughput measured across real
	 * backups. Never probes here, since `capture()` runs during a backup. If the host
	 * has neither signal yet, the values are null and `io_tier_source` records
	 * `never_measured` so the manifest states why (#660).
	 *
	 * `io_tier_source` and `probe_io_tier` are recorded alongside the tier so a
	 * manifest or support bundle shows which number the engine acted on when the two
	 * disagree, instead of leaving a bare `io_tier: fast` next to an IO-constrained
	 * configuration to be reconciled by hand (#610).
	 *
	 * When the caller has already run `detect()` in this request it passes that result
	 * in, and the probe figures from it win over the option read: the support bundle
	 * printed a null io block beside a fully populated Host Capabilities block, because
	 * `test_disk_io()` persists its cache one line *after* the snapshot read it (#612).
	 *
	 * Visible-to-user only (backup manifest inside the user's own archive, and a
	 * support bundle the admin downloads on demand) -- not telemetry, no outbound
	 * network call.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null $capabilities Live detector result, or null to read options.
	 * @return array<string, mixed> io_tier, io_tier_source, measured_io_mbps,
	 *                              disk_write_mbps, probe_io_tier, measured_at.
	 */
	private static function capture_io( ?array $capabilities = null ): array {
		$effective = HostCapabilityDetector::get_effective_io_tier();

		if ( null !== $capabilities && isset( $capabilities['io_tier'] ) ) {
			$effective = [
				'io_tier'          => $capabilities['io_tier'],
				'io_tier_source'   => $capabilities['io_tier_source'] ?? $effective['io_tier_source'],
				'measured_io_mbps' => $capabilities['measured_io_mbps'] ?? $effective['measured_io_mbps'],
				'disk_write_mbps'  => $capabilities['disk_write_mbps'] ?? $effective['disk_write_mbps'],
				'probe_io_tier'    => $capabilities['probe_io_tier'] ?? $effective['probe_io_tier'],
				'measured_at'      => self::live_measured_at( $capabilities, $effective ),
			];
		}

		// A host with no evidence of any kind (Auto-detect never run, no timed
		// archive-part close) would otherwise record six bare nulls, which read as a
		// capture failure to anyone diagnosing a slow host from the manifest. Say why
		// instead (#660). Snapshot-only: get_effective_io_tier() keeps returning a
		// null source, so no tuning path can ever match on this value.
		$source = $effective['io_tier_source'];
		if ( null === $source && null === $effective['io_tier'] ) {
			$source = HostCapabilityDetector::IO_TIER_SOURCE_NEVER_MEASURED;
		}

		return [
			'io_tier'          => $effective['io_tier'],
			'io_tier_source'   => $source,
			'measured_io_mbps' => $effective['measured_io_mbps'],
			'disk_write_mbps'  => $effective['disk_write_mbps'],
			'probe_io_tier'    => $effective['probe_io_tier'],
			'measured_at'      => null !== $effective['measured_at']
				? \gmdate( 'Y-m-d\TH:i:s\Z', (int) $effective['measured_at'] )
				: null,
		];
	}

	/**
	 * Resolve the measurement timestamp for a live detector result (#612).
	 *
	 * A live result means the probe ran in this request, so the persisted cache
	 * normally holds its timestamp. Only trust that timestamp when it belongs to the
	 * same burst measurement -- if the cache write was skipped or failed, the cached
	 * entry is an older probe, and reporting its time next to fresh numbers would be
	 * worse than reporting now.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Live detector result.
	 * @param array<string, mixed> $effective    Option-derived tier from get_effective_io_tier().
	 * @return int Measurement time as a Unix timestamp.
	 */
	private static function live_measured_at( array $capabilities, array $effective ): int {
		$is_same_measurement = null !== $effective['measured_at']
			&& ( $effective['disk_write_mbps'] ?? null ) === ( $capabilities['disk_write_mbps'] ?? null );

		return $is_same_measurement ? (int) $effective['measured_at'] : \time();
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
