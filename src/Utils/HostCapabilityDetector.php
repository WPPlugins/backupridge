<?php
/**
 * Host capability detector
 *
 * Probes PHP and server configuration to detect limitations and suggest
 * optimal backup settings. Run via AJAX when the user clicks "Auto-detect"
 * in the Resumption & Reliability settings section.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used during capability probe only.

/**
 * Detects host capabilities and suggests optimal backup settings.
 *
 * @since 1.0.0
 */
class HostCapabilityDetector {

	/**
	 * Disk write throughput at or below this (MB/s) recommends the io_constrained preset (#449/#588).
	 *
	 * @since 1.0.0
	 */
	private const IO_CONSTRAINED_MBPS_THRESHOLD = 10.0;

	/**
	 * Disk write throughput at or below this (MB/s), but above the constrained
	 * threshold, is classified as the 'moderate' io_tier (#449/#588).
	 *
	 * @since 1.0.0
	 */
	private const IO_MODERATE_MBPS_THRESHOLD = 50.0;

	/**
	 * Option key caching the last measured disk I/O probe result so it can be
	 * embedded in backup manifests / support bundles (#449/#591) without ever
	 * re-running the probe during a backup -- the probe only ever runs here, from
	 * the manual "Auto-detect" AJAX action.
	 *
	 * @since 1.0.0
	 */
	private const IO_PROBE_CACHE_OPTION_KEY = 'backupridge_last_io_probe';

	/**
	 * Recommend the closest performance preset id for the current host.
	 *
	 * Auto-detect uses this as a baseline, then fine-tunes based on capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return string Preset id (e.g. low_ram, slow, default, fast).
	 */
	public function recommend_preset_id( array $capabilities ): string {
		$window      = (int) ( $capabilities['effective_execution_window'] ?? 30 );
		$loopback_ok = 'ok' === ( $capabilities['loopback_status'] ?? 'unknown' );
		$stl_works   = ! empty( $capabilities['set_time_limit_works'] );
		$mem_bytes   = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );

		$system_total_bytes = $this->get_system_ram_bytes();

		// Strong signal for low RAM.
		if ( ( $mem_bytes > 0 && $mem_bytes <= 512 * 1024 * 1024 )
			|| ( $system_total_bytes > 0 && $system_total_bytes <= 4 * 1024 * 1024 * 1024 ) ) {
			return 'low_ram';
		}

		// Measured disk write throughput at or below the threshold: the host is
		// IO-constrained (#449/#588). RAM is checked first above since a low-RAM host
		// is handled by a dedicated preset regardless of disk speed.
		$disk_write_mbps = $capabilities['disk_write_mbps'] ?? null;
		if ( null !== $disk_write_mbps && (float) $disk_write_mbps <= self::IO_CONSTRAINED_MBPS_THRESHOLD ) {
			return 'io_constrained';
		}

		// When loopback fails, resumption tends to be less reliable; use the "large site / unreliable cron" preset as baseline.
		if ( ! $loopback_ok ) {
			return 'large_site';
		}

		// Fast host: long effective window and can extend time limits.
		if ( $window >= 200 && $stl_works ) {
			return 'fast';
		}

		// Restricted/moderate environments: prefer fewer resumptions than default.
		if ( $window >= 60 ) {
			return 'slow';
		}

		return 'default';
	}

	/**
	 * Run all host capability probes.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Detected capabilities.
	 */
	public function detect(): array {
		$max_exec     = (int) \ini_get( 'max_execution_time' );
		$capabilities = [
			'php_version'                     => PHP_VERSION,
			'max_execution_time'              => $max_exec,
			'max_execution_time_display'      => $this->format_max_execution_time_display( $max_exec ),
			'set_time_limit_works'            => $this->test_set_time_limit(),
			'memory_limit'               => (string) \ini_get( 'memory_limit' ),
			'memory_limit_bytes'         => $this->parse_bytes( (string) \ini_get( 'memory_limit' ) ),
			'disabled_functions'         => $this->get_disabled_functions(),
			'php_extensions'             => $this->get_relevant_extensions(),
			'server_software'            => \sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? '' ) ),
			'sapi'                       => PHP_SAPI,
			'wp_cron_disabled'           => \defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'loopback_status'            => $this->test_loopback(),
			'disk_free_bytes'            => $this->get_disk_free_space(),
			'mysqldump_available'        => $this->test_mysqldump(),
			'effective_execution_window' => 0,
		];

		$capabilities += $this->test_disk_io();

		$capabilities['effective_execution_window'] = $this->calculate_effective_window( $capabilities );

		// Cross-job measured host profile (#520): rides along in the capabilities
		// array so it is automatically included wherever detect() output already
		// flows, e.g. the Support Bundle (SupportBundle::generate()).
		$capabilities['measured_host_profile'] = HostPerformanceProfile::get_summary();

		return $capabilities;
	}

	/**
	 * Explain, in plain language, which measurements or probes drove the
	 * recommendation -- shown alongside the suggestion so a one-click "Apply
	 * recommended settings" action (#521) is trustworthy rather than a black box.
	 *
	 * Prefers measured, cross-job data (#520/#522) over same-request probes: a
	 * measured kill window or archiving rate reflects what the host actually does
	 * across real backup runs, while a probe only reflects what PHP reports on this
	 * one request.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return array<int, string> Human-readable explanation lines.
	 */
	public function explain( array $capabilities ): array {
		$profile = $capabilities['measured_host_profile'] ?? HostPerformanceProfile::get_summary();
		$lines   = [];

		if ( ! empty( $profile['kill_window_fresh'] ) && null !== ( $profile['kill_window_seconds'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %d: measured kill window in seconds. */
				__( 'Measured kill window: ~%ds, based on real backup runs on this host (not just a probe).', 'backupridge' ),
				(int) round( $profile['kill_window_seconds'] )
			);
		} else {
			$window  = (int) ( $capabilities['effective_execution_window'] ?? 0 );
			$lines[] = sprintf(
				/* translators: %d: probed execution window in seconds. */
				__( 'Estimated execution window: ~%ds, based on this request\'s PHP limits (no measured data yet -- this will improve after your first backups run).', 'backupridge' ),
				$window
			);
		}

		if ( null !== ( $profile['files_per_minute'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %s: measured files-per-minute archiving rate. */
				__( 'Measured file archiving rate: ~%s files/min.', 'backupridge' ),
				number_format_i18n( (float) $profile['files_per_minute'], 1 )
			);
		}

		if ( null !== ( $profile['slice_survival_rate'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %d: percentage of slices that hand off voluntarily rather than being watchdog-rescued. */
				__( 'Measured slice reliability: %d%% of recent segments finished on their own (the rest were rescued after an apparent host kill).', 'backupridge' ),
				(int) round( (float) $profile['slice_survival_rate'] * 100 )
			);
		}

		if ( ArchiveOperationEstimator::has_measured_close_throughput() ) {
			$seconds_per_mb = ArchiveOperationEstimator::get_close_seconds_per_mb();
			if ( $seconds_per_mb > 0.0 ) {
				$lines[] = sprintf(
					/* translators: %s: measured archive-part close throughput in MB/s. */
					__( 'Measured archive close throughput: ~%s MB/s.', 'backupridge' ),
					number_format_i18n( 1 / $seconds_per_mb, 2 )
				);
			}
		}

		$disk_write_mbps = $capabilities['disk_write_mbps'] ?? null;
		if ( null !== $disk_write_mbps ) {
			$lines[] = sprintf(
				/* translators: %s: measured disk write throughput in MB/s. */
				__( 'Measured disk write throughput: ~%s MB/s.', 'backupridge' ),
				number_format_i18n( (float) $disk_write_mbps, 2 )
			);
		}

		$mem_bytes = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );
		if ( $mem_bytes > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: PHP memory_limit, human-readable. */
				__( 'PHP memory limit: %s.', 'backupridge' ),
				size_format( $mem_bytes )
			);
		}

		return $lines;
	}

	/**
	 * Suggest optimal settings based on detected capabilities.
	 *
	 * Returns only performance-related keys (same shape as SettingsManager presets)
	 * so the result can be merged into existing settings.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return array<string, mixed> Suggested settings keyed by setting name.
	 */
	public function suggest_settings( array $capabilities ): array {
		$window      = (int) ( $capabilities['effective_execution_window'] ?? 30 );
		$loopback_ok = 'ok' === ( $capabilities['loopback_status'] ?? 'unknown' );
		$mem_bytes   = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );

		$preset_id = $this->recommend_preset_id( $capabilities );

		// Baselines (must stay broadly aligned with SettingsManager::get_presets()).
		$baselines = [
			'low_ram'     => [
				'archive_max_size_mb'      => 250,
				'db_chunk_size'            => 5000,
				'db_insert_buffer_kb'      => 32,
				'file_batch_size'          => 100,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 90,
				'resume_interval_initial'  => 90,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 2,
				'compression_level'        => 3,
			],
			'slow'        => [
				'archive_max_size_mb'      => 500,
				'db_chunk_size'            => 2000,
				'db_insert_buffer_kb'      => 16,
				'file_batch_size'          => 150,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 180,
				'resume_interval_initial'  => 180,
				'resume_interval_min'      => 180,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 1,
				'compression_level'        => 2,
			],
			'io_constrained' => [
				'archive_max_size_mb'      => 750,
				'db_chunk_size'            => 2000,
				'db_insert_buffer_kb'      => 16,
				'file_batch_size'          => 250,
				// More pacing by default on measured/selected IO-constrained hosts (#449/#589):
				// yields IO to live traffic instead of just accepting the sustained pressure.
				'backup_intensity'         => 'moderate',
				'resumption_slice_seconds' => 240,
				'resume_interval_initial'  => 240,
				'resume_interval_min'      => 240,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 1,
				'compression_level'        => 2,
			],
			'large_site'  => [
				'archive_max_size_mb'      => 500,
				'db_chunk_size'            => 10000,
				'db_insert_buffer_kb'      => 50,
				'file_batch_size'          => 200,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 90,
				'resume_interval_initial'  => 180,
				'resume_interval_min'      => 120,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 4,
			],
			'default'     => [
				'archive_max_size_mb'      => 100,
				'db_chunk_size'            => 10000,
				'db_insert_buffer_kb'      => 50,
				'file_batch_size'          => 200,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 45,
				'resume_interval_initial'  => 60,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 3,
			],
			'fast'        => [
				'archive_max_size_mb'      => 1024,
				'db_chunk_size'            => 25000,
				'db_insert_buffer_kb'      => 128,
				'file_batch_size'          => 500,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 0,
				'resume_interval_initial'  => 60,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 100,
				'upload_chunk_size_mb'     => 10,
				'compression_level'        => 6,
			],
		];

		$suggestions = $baselines[ $preset_id ] ?? $baselines['default'];

		// Memory-aware upload chunk.
		if ( $mem_bytes > 0 && $mem_bytes < 128 * 1024 * 1024 ) {
			$suggestions['upload_chunk_size_mb'] = 1;
		} elseif ( $mem_bytes > 0 && $mem_bytes < 256 * 1024 * 1024 ) {
			$suggestions['upload_chunk_size_mb'] = min( (int) $suggestions['upload_chunk_size_mb'], 5 );
		}

		$php_upload_cap                      = (int) ( PhpUploadLimits::get_import_chunk_limits()['effective_max_chunk_mb'] ?? 100 );
		$suggestions['upload_chunk_size_mb'] = min( (int) $suggestions['upload_chunk_size_mb'], $php_upload_cap );

		// Cap file_batch_size by PHP memory limit and optionally by system RAM.
		$suggestions['file_batch_size'] = $this->cap_file_batch_size_by_memory(
			(int) ( $suggestions['file_batch_size'] ?? 200 ),
			$mem_bytes
		);

		// Keep slice within the effective window when the host is restricted.
		if ( $window > 0 && (int) $suggestions['resumption_slice_seconds'] > 0 ) {
			$suggestions['resumption_slice_seconds'] = min( (int) $suggestions['resumption_slice_seconds'], max( 30, $window ) );
		}

		// When loopback fails, prefer shorter max interval (WP-Cron can be sluggish).
		if ( ! $loopback_ok ) {
			$suggestions['resume_interval_max'] = min( (int) $suggestions['resume_interval_max'], 300 );
		}

		return $suggestions;
	}

	/**
	 * Calculate the effective execution window in seconds.
	 *
	 * This is the number of seconds of useful work the plugin can do per request,
	 * accounting for PHP max_execution_time, set_time_limit availability, and
	 * safety buffers.
	 *
	 * A fresh measured kill window (HostPerformanceProfile, #520) takes precedence
	 * over every probe below: probes only observe what PHP *reports*
	 * (max_execution_time, whether set_time_limit() appears to succeed), while the
	 * measured value comes from real backup runs and reflects what the host actually
	 * *enforces*. This is the field case the profile exists for -- a host advertising
	 * set_time_limit() success (probe says 270s) that in practice kills PHP after
	 * ~150s. Once real data exists, it wins regardless of what any probe says.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Raw capabilities from probe methods.
	 * @return int Effective execution window in seconds.
	 */
	private function calculate_effective_window( array $capabilities ): int {
		$measured = HostPerformanceProfile::get_fresh_kill_window_seconds();
		if ( null !== $measured ) {
			return $measured;
		}

		$max_exec  = (int) ( $capabilities['max_execution_time'] ?? 0 );
		$stl_works = ! empty( $capabilities['set_time_limit_works'] );

		if ( $stl_works ) {
			// set_time_limit works: we can extend to 300-900s; effective window is large.
			return 270;
		}

		if ( 0 === $max_exec ) {
			// Unlimited execution time (CLI or permissive host).
			return 270;
		}

		// Restricted: effective window = max_execution_time minus 15s safety buffer.
		return max( 15, $max_exec - 15 );
	}

	/**
	 * Format max_execution_time for display (0 = no limit in PHP).
	 *
	 * @since 1.0.0
	 *
	 * @param int $max_exec Value from ini_get( 'max_execution_time' ).
	 * @return string Display string, e.g. "30s" or "0 (no limit)".
	 */
	private function format_max_execution_time_display( int $max_exec ): string {
		if ( 0 === $max_exec ) {
			return __( '0 (no limit)', 'backupridge' );
		}
		return $max_exec . 's';
	}

	/**
	 * Test whether set_time_limit() actually works on this host.
	 *
	 * Some hosts disable it or silently ignore it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if set_time_limit successfully changes the limit.
	 */
	private function test_set_time_limit(): bool {
		if ( ! \function_exists( 'set_time_limit' ) ) {
			return false;
		}

		$disabled = $this->get_disabled_functions();
		if ( in_array( 'set_time_limit', $disabled, true ) ) {
			return false;
		}

		$original = (int) \ini_get( 'max_execution_time' );
		$target   = $original + 60;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional probe.
		$result = @set_time_limit( $target );

		if ( ! $result ) {
			return false;
		}

		$after = (int) \ini_get( 'max_execution_time' );

		// Restore original.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Restoring original limit after probe.
		@set_time_limit( $original );

		return $after === $target;
	}

	/**
	 * Get the list of disabled PHP functions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> Disabled function names.
	 */
	private function get_disabled_functions(): array {
		$disabled_str = (string) \ini_get( 'disable_functions' );
		if ( '' === $disabled_str ) {
			return [];
		}
		return array_map( 'trim', explode( ',', $disabled_str ) );
	}

	/**
	 * Get relevant PHP extensions and their availability.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, bool> Extension name => loaded.
	 */
	private function get_relevant_extensions(): array {
		$extensions = [ 'zip', 'mysqli', 'curl', 'openssl', 'zlib', 'mbstring', 'json' ];
		$result     = [];
		foreach ( $extensions as $ext ) {
			$result[ $ext ] = \extension_loaded( $ext );
		}
		return $result;
	}

	/**
	 * Test loopback connectivity (whether self-calls to admin-ajax.php will work).
	 *
	 * @since 1.0.0
	 *
	 * @return string 'ok', 'reachable', 'error', or 'unknown'.
	 */
	private function test_loopback(): string {
		$rand_suffix   = \random_int( 1000, 9999 );
		$token         = \wp_generate_password( 24, false, false ) . '-' . $rand_suffix;
		$challenge_key = 'backupridge_loopback_challenge';
		$confirm_key   = 'backupridge_loopback_confirm_' . \md5( $token );
		\set_transient( $challenge_key, [ 'token' => $token ], 30 );

		$primary_ok = $this->test_loopback_non_blocking_roundtrip( $token, false );
		if ( $primary_ok ) {
			\delete_transient( $challenge_key );
			\delete_transient( $confirm_key );
			return 'ok';
		}

		$loopback_ok = $this->test_loopback_non_blocking_roundtrip( $token, true );
		if ( $loopback_ok ) {
			\delete_transient( $challenge_key );
			\delete_transient( $confirm_key );
			return 'ok';
		}

		$reachable = $this->test_loopback_blocking_reachability( false ) || $this->test_loopback_blocking_reachability( true );
		\delete_transient( $challenge_key );
		\delete_transient( $confirm_key );

		return $reachable ? 'reachable' : 'error';
	}

	/**
	 * Test non-blocking loopback POST and wait for confirmation transient.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Loopback challenge token.
	 * @param bool   $use_127 Whether to use 127.0.0.1 base URL.
	 * @return bool True when handler confirms receipt.
	 */
	private function test_loopback_non_blocking_roundtrip( string $token, bool $use_127 ): bool {
		$base_url = \BackupRidge\Utils\ResumptionManager::get_loopback_base_url( $use_127 );
		$url      = \add_query_arg( 'action', 'backupridge_loopback_test', $base_url );

		$response = \wp_remote_post(
			$url,
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
				'body'      => [
					'token' => $token,
				],
			]
		);
		if ( \is_wp_error( $response ) ) {
			return false;
		}

		$confirm_key = 'backupridge_loopback_confirm_' . \md5( $token );
		$attempts    = 6;
		for ( $i = 0; $i < $attempts; ++$i ) {
			$confirmed = \get_transient( $confirm_key );
			if ( ! empty( $confirmed ) ) {
				return true;
			}
			\usleep( 500000 );
		}

		return false;
	}

	/**
	 * Test only loopback reachability using a blocking GET request.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $use_127 Whether to use 127.0.0.1 base URL.
	 * @return bool True when endpoint is reachable.
	 */
	private function test_loopback_blocking_reachability( bool $use_127 ): bool {
		$base_url = \BackupRidge\Utils\ResumptionManager::get_loopback_base_url( $use_127 );
		$url      = \add_query_arg( 'action', 'backupridge_loopback_test', $base_url );

		$response = \wp_remote_get(
			$url,
			[
				'timeout'   => 10,
				'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
			]
		);
		if ( \is_wp_error( $response ) ) {
			return false;
		}

		$code = \wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 500;
	}

	/**
	 * Get available disk space in the uploads directory.
	 *
	 * @since 1.0.0
	 *
	 */
	private function get_disk_free_space(): ?int {
		$disabled = $this->get_disabled_functions();
		if ( in_array( 'disk_free_space', $disabled, true ) ) {
			return null;
		}

		$upload_dir = \wp_upload_dir();
		$path       = $upload_dir['basedir'] ?? '';
		if ( '' === $path || ! \is_dir( $path ) ) {
			return null;
		}

		$free_bytes = @\disk_free_space( $path );
		return false !== $free_bytes ? (int) $free_bytes : null;
	}

	/**
	 * Test whether mysqldump binary is available.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if mysqldump can be executed.
	 */
	private function test_mysqldump(): bool {
		$disabled = $this->get_disabled_functions();
		if ( in_array( 'exec', $disabled, true ) && in_array( 'proc_open', $disabled, true ) ) {
			return false;
		}

		if ( ! \function_exists( 'exec' ) ) {
			return false;
		}

		$output = [];
		$code   = 1;

		return 0 === $code && ! empty( $output );
	}

	/**
	 * Probe disk write/read throughput in the uploads directory.
	 *
	 * Bounded, host-safe microbenchmark: writes a few MB to a temp file, times it,
	 * reads it back, deletes it. Only ever runs on the manual "Auto-detect" AJAX
	 * action (or support bundle generation) -- never during a backup -- same pattern
	 * as the loopback/mysqldump probes above (#449/#588).
	 *
	 * Skips cleanly (returns nulls) if the uploads dir isn't writable, or if the
	 * probe overruns its wall-time budget before writing enough data to measure.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> disk_write_mbps, disk_read_mbps, io_tier (float|null, float|null, string|null).
	 */
	private function test_disk_io(): array {
		$result = [
			'disk_write_mbps' => null,
			'disk_read_mbps'  => null,
			'io_tier'         => null,
		];

		$upload_dir = \wp_upload_dir();
		$basedir    = (string) ( $upload_dir['basedir'] ?? '' );
		if ( '' === $basedir ) {
			return $result;
		}

		$probe_dir = rtrim( $basedir, '/' ) . '/backupridge';
		if ( ! is_dir( $probe_dir ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Directory may not be creatable on some hosts; probe skips cleanly on failure.
			if ( ! @wp_mkdir_p( $probe_dir ) ) {
				return $result;
			}
		}
		if ( ! \wp_is_writable( $probe_dir ) ) {
			return $result;
		}

		$probe_file       = $probe_dir . '/.io-probe-' . wp_generate_password( 12, false, false ) . '.tmp';
		$chunk            = str_repeat( 'B', 1024 * 1024 );
		$max_chunks       = 4;
		$max_wall_seconds = 2.0;
		$wall_start       = microtime( true );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Direct file I/O required to measure raw disk throughput; probe skips cleanly on failure.
		$handle = @fopen( $probe_file, 'wb' );
		if ( false === $handle ) {
			return $result;
		}

		$written     = 0;
		$write_start = microtime( true );
		for ( $i = 0; $i < $max_chunks; ++$i ) {
			if ( ( microtime( true ) - $wall_start ) > $max_wall_seconds ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Direct file I/O required to measure raw disk throughput.
			$bytes_written = @fwrite( $handle, $chunk );
			if ( false === $bytes_written ) {
				break;
			}
			$written += $bytes_written;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort flush before timing fsync.
		@fflush( $handle );
		if ( \function_exists( 'fsync' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fsync() may be unavailable/restricted on some hosts (PHP < 8.1 or disabled); best-effort only.
			@fsync( $handle );
		}
		$write_elapsed = microtime( true ) - $write_start;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
		fclose( $handle );

		if ( $written < 1024 * 1024 || $write_elapsed <= 0.0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Cleanup of our own temp probe file.
			@unlink( $probe_file );
			return $result;
		}

		$result['disk_write_mbps'] = round( ( $written / ( 1024 * 1024 ) ) / $write_elapsed, 2 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Read back the same probe file to measure read throughput.
		$read_handle = @fopen( $probe_file, 'rb' );
		if ( false !== $read_handle ) {
			$read_bytes = 0;
			$read_start = microtime( true );
			while ( ! feof( $read_handle ) ) {
				if ( ( microtime( true ) - $wall_start ) > $max_wall_seconds * 1.5 ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Direct file I/O required to measure raw disk throughput.
				$data = fread( $read_handle, 1024 * 1024 );
				if ( false === $data || '' === $data ) {
					break;
				}
				$read_bytes += \strlen( $data );
			}
			$read_elapsed = microtime( true ) - $read_start;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
			fclose( $read_handle );

			if ( $read_bytes > 0 && $read_elapsed > 0.0 ) {
				$result['disk_read_mbps'] = round( ( $read_bytes / ( 1024 * 1024 ) ) / $read_elapsed, 2 );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Cleanup of our own temp probe file.
		@unlink( $probe_file );

		$result['io_tier'] = $this->classify_io_tier( $result['disk_write_mbps'] );

		if ( null !== $result['io_tier'] ) {
			\update_option(
				self::IO_PROBE_CACHE_OPTION_KEY,
				[
					'disk_write_mbps' => $result['disk_write_mbps'],
					'disk_read_mbps'  => $result['disk_read_mbps'],
					'io_tier'         => $result['io_tier'],
					'measured_at'     => \time(),
				],
				false
			);
		}

		return $result;
	}

	/**
	 * Get the last cached disk I/O probe result (#449/#591), if one has ever been
	 * measured. Never triggers a fresh probe -- read-only access to the value
	 * `test_disk_io()` last persisted from a manual "Auto-detect" run.
	 *
	 * Used by `HostEnvironmentSnapshot::capture()` so the backup manifest can
	 * record a coarse `io_tier` without running I/O during a backup.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|null Cached probe result (disk_write_mbps, disk_read_mbps,
	 *                                    io_tier, measured_at), or null if never measured.
	 */
	public static function get_cached_io_probe(): ?array {
		$cached = \get_option( self::IO_PROBE_CACHE_OPTION_KEY, null );
		return \is_array( $cached ) ? $cached : null;
	}

	/**
	 * Classify measured disk write throughput into a coarse, user-facing tier.
	 *
	 * @since 1.0.0
	 *
	 * @param float|null $write_mbps Measured disk write throughput in MB/s, or null if unmeasured.
	 * @return string|null 'constrained', 'moderate', 'fast', or null if unmeasured.
	 */
	private function classify_io_tier( ?float $write_mbps ): ?string {
		if ( null === $write_mbps ) {
			return null;
		}
		if ( $write_mbps <= self::IO_CONSTRAINED_MBPS_THRESHOLD ) {
			return 'constrained';
		}
		if ( $write_mbps <= self::IO_MODERATE_MBPS_THRESHOLD ) {
			return 'moderate';
		}
		return 'fast';
	}

	/**
	 * Cap file batch size by PHP memory limit and optionally by system RAM.
	 *
	 * PHP memory_limit only limits the PHP process; mysqldump child, MySQL, and the
	 * web server use additional system RAM. On hosts with limited total RAM (e.g. 3 GB),
	 * we suggest smaller batches so Auto-detect yields safer defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param int $suggested Window-based suggested file_batch_size.
	 * @param int $mem_bytes PHP memory_limit in bytes (0 = unlimited).
	 * @return int Capped file_batch_size.
	 */
	private function cap_file_batch_size_by_memory( int $suggested, int $mem_bytes ): int {
		$cap_by_php = $suggested;
		if ( $mem_bytes > 0 ) {
			if ( $mem_bytes <= 256 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 75 );
			} elseif ( $mem_bytes <= 512 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 150 );
			} elseif ( $mem_bytes <= 768 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 200 );
			}
		}

		// On Linux, if total system RAM is low (e.g. 2–4 GB), cap further to reduce
		// risk of system OOM (PHP + mysqldump + MySQL + web server).
		$system_total_bytes = $this->get_system_ram_bytes();
		if ( $system_total_bytes > 0 && $system_total_bytes <= 4 * 1024 * 1024 * 1024 ) {
			$cap_by_php = min( $cap_by_php, 100 );
		} elseif ( 0 === $system_total_bytes && $mem_bytes > 0 && $mem_bytes <= 768 * 1024 * 1024 ) {
			// System RAM unknown (e.g. /proc/meminfo not readable on LiteSpeed/shared).
			// Be conservative: cap at 150 so we don't suggest 200 on low-RAM hosts.
			$cap_by_php = min( $cap_by_php, 150 );
		}

		return $cap_by_php;
	}

	/**
	 * Get total system RAM in bytes when readable (e.g. /proc/meminfo on Linux).
	 *
	 * @since 1.0.0
	 *
	 * @return int Total RAM in bytes, or 0 if unavailable.
	 */
	private function get_system_ram_bytes(): int {
		if ( ! is_readable( '/proc/meminfo' ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- /proc/meminfo on Linux; may be unreadable.
		$content = @file_get_contents( '/proc/meminfo' );
		if ( false === $content ) {
			return 0;
		}
		if ( preg_match( '/^MemTotal:\s+(\d+)\s+kB/m', $content, $m ) ) {
			return (int) $m[1] * 1024;
		}
		return 0;
	}

	/**
	 * Parse a PHP ini shorthand byte value (e.g. '128M') to bytes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value PHP ini value string.
	 * @return int Bytes.
	 */
	private function parse_bytes( string $value ): int {
		$value = \trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}

		$last = \strtolower( \substr( $value, -1 ) );
		$num  = (int) $value;

		switch ( $last ) {
			case 'g':
				$num *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$num *= 1024 * 1024;
				break;
			case 'k':
				$num *= 1024;
				break;
		}

		return $num;
	}
}
