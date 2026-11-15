<?php
/**
 * Settings manager for loading, validating, and persisting plugin settings
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

use Cron\CronExpression;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * Manages plugin settings with defaults, validation, and persistence
 *
 */
class SettingsManager {

	/**
	 * Option key for storing settings
	 *
	 * @var string
	 */
	private const OPTION_KEY = 'backupridge_settings';

	/**
	 * Option key for storing settings schema version (integer).
	 *
	 * @var string
	 */
	private const VERSION_OPTION_KEY = 'backupridge_settings_version';

	/**
	 * Current settings schema version. Bump when adding migrations.
	 *
	 * @var int
	 */
	public const SETTINGS_VERSION = 22;

	/**
	 * Transient key for one-time notice when a legacy absolute backup path is reset.
	 *
	 * @var string
	 */
	private const LOCAL_BACKUP_SUBDIR_NOTICE_KEY = 'backupridge_local_backup_subdir_reset_notice';

	/**
	 * Option key used to store names of providers with detected encryption key mismatches.
	 *
	 * @var string
	 */
	private const KEY_MISMATCH_OPTION = 'backupridge_key_mismatch_providers';

	/**
	 * Bounds for each retention_gfs tier: key => [ min, max ]. The single source of truth for
	 * both the global GFS spec ({@see self::sanitize_retention_gfs()}) and the per-schedule GFS
	 * apart (#415).
	 *
	 * @since 1.36.0
	 * @var array<string, array{0:int,1:int}>
	 */
	public const RETENTION_GFS_BOUNDS = [
		'last'    => [ 0, 100 ],
		'daily'   => [ 0, 365 ],
		'weekly'  => [ 0, 520 ],
		'monthly' => [ 0, 120 ],
		'yearly'  => [ 0, 20 ],
	];

	/**
	 * Get default settings
	 *
	 *
	 * @return array<string, mixed> Complete default settings array
	 */
	public static function get_defaults(): array {
		return [
			// Schedule settings.
			'schedule_enabled'           => false,
			'schedule_frequency'         => 'backupridge_daily',
			'schedule_timing_mode'       => 'preset',
			'schedule_cron_expression'   => '',
			'schedule_weekday'           => 1,
			'schedule_month_day'         => 1,
			'schedule_backup_type'       => 'files+db',
			'schedule_start_time'        => '',
			'schedule_time_format'       => '24h',
			'schedule_storage'           => [ 'local' ],

			// Component selection.
			'components'              => [
				'database'         => true,
				'themes'           => true,
				'plugins'          => true,
				'mu_plugins'       => true,
				'uploads'          => true,
				'wp_content_other' => true,
				'wp_core'          => true,
			],

			// File exclusions.
			'custom_exclusion_patterns'       => [],
			// User saved an empty list on purpose; do not auto-fill defaults on migration.
			'custom_exclusion_explicit_empty' => false,
			'exclude_files_larger_than_mb' => 0,

			// Archive settings. ZIP is the only format the plugin produces (#729).
			'archive_max_size_mb'    => 100,
			'compression_level'       => 3,
			'skip_compression_extensions' => 'jpg,jpeg,png,gif,zip,rar,7z,tar,gz,bz2',

			// Database settings.
			'db_method'              => 'auto',
			'db_chunk_size'          => 10000,
			'db_insert_buffer_kb'    => 50,
			'db_table_exclusions'    => '',

			// Resume settings (conservative defaults for shared hosting compatibility).
			'resume_interval_initial' => 60,
			'resume_interval_min'     => 60,
			'resume_interval_max'     => 900,
			'resume_max_attempts'     => 50,
			'file_batch_size'         => 200,
			// Inter-operation pacing between file writes and upload chunks (#449/#589):
			// 'unrestricted' (no pause), 'light', 'moderate', 'aggressive'. Yields IO/CPU to
			// live site traffic during a backup; see Utils\BackupThrottle.
			'backup_intensity'        => 'unrestricted',
			// Max seconds per request before hand-off (self-call); keeps each request under host limit.
			'resumption_slice_seconds' => 45,

			// volume holding uploads/backupridge/tmp and .../backups, independent of the #1094
			// one-shot preflight estimate. 'absolute' is the safer default -- percentage mode
			// is more dangerous on shared hosting where disk_total_space() often reports the
			// underlying filesystem rather than the account's real quota (see
			// Utils\DiskSpaceReserve). disk_reserve_manual_quota_mb, when set, is used as the
			// percentage-mode denominator in place of the (possibly wrong) detected total.
			'disk_reserve_mode'            => 'absolute',
			'disk_reserve_value_mb'        => 1024,
			'disk_reserve_value_percent'   => 10,
			'disk_reserve_manual_quota_mb' => 0,

			// Rolling (low-disk) upload mode (#1095): upload each archive part to every
			// configured remote destination and delete it locally as soon as it closes,
			// instead of building the whole archive locally first. Off by default and only
			// ever engaged with this explicitly turned on -- a failed upload part-way through
			// a rolling backup means the earlier, already-deleted parts cannot be recovered
			// locally, trading a safe "backup failed, try again" outcome for a small chance of
			// "no usable backup" in exchange for making an otherwise-impossible backup
			// possible on a host too small to hold the whole archive at once. Requires at
			// least one non-local remote destination; refuses to engage with a local
			// destination configured (see BackupEngine's disk preflight).
			'rolling_upload_enabled' => false,

			// Job management.
			'overlap_detection_window' => 30,
			'stale_job_threshold'     => 900,
			'max_concurrent_backups'   => 1,

			// Upload settings.
			'upload_chunk_size_mb'           => 5,
			'upload_max_retries'             => 3,
			'upload_retry_delay'             => 5,
			'provider_upload_max_retries'    => 2,
			'provider_upload_retry_delay'    => 5,
			'provider_upload_max_rounds'     => 2,
			'upload_delete_local'            => false,
			// Parallel destination uploads (#272): off by default — it trades one background
			// request per destination for wall-time, and only pays off on hosts where loopback
			// self-calls work reliably.
			'parallel_uploads'               => false,
			'parallel_upload_max'            => 2,

			// Retention settings.
			'retention_count'         => 3,
			'retention_mode'          => 'count',
			'retention_gfs'           => [
				'last'    => 1,
				'daily'   => 7,
				'weekly'  => 4,
				'monthly' => 6,
				'yearly'  => 0,
			],
			'log_retention_days'      => 30,

			// Notification settings.
			'notification_email'      => '',
			// Success mail is split by trigger (#1348): a manual run's confirmation is useful,
			// but a nightly schedule would mail the owner every day. Scheduled success is
			// off for fresh installs (mark_fresh_install()); migrate_to_20 carries an existing
			// install's behaviour over.
			'email_on_success'           => true,
			'email_on_scheduled_success' => false,
			'email_on_failure'        => true,
			'webhook_enabled'        => false,
			'webhook_url'            => '',
			'webhook_format'         => 'generic',
			'webhook_on_success'     => true,
			'webhook_on_failure'     => false,

			// Data management.
			'delete_data_on_uninstall'        => false,
			// Only meaningful when delete_data_on_uninstall is true; independently off by
			// default even then -- remote destinations are typically the offsite/DR copy (#826).
			'delete_remote_backups_on_uninstall' => false,


			// Local storage settings.
			'local_backup_subdirectory' => '',

			// Storage providers (empty by default).
			'storage_providers'       => [],

			// Download: rate limit in KB/s (0 = unlimited).
			'download_rate_limit_kbs' => 0,

			'filename_prefix'        => 'site_url',


			// Migration settings.
			'migration_key_ttl_hours'        => 24,
			'migration_chunk_size_mb'        => 5,
			'migration_require_https'        => true,
			'migration_pre_snapshot_enabled' => true,
			'migration_max_history_entries'  => 20,


			// Settings UI: persisted performance preset selection.
			'performance_preset'     => '',

			// Pre-update auto-backup (#778/#781): snapshot before a plugin/theme/core update.
			// discoverable to opt out of, not opt into.
			'pre_update_snapshot_enabled'              => true,
			'pre_update_snapshot_include_database'     => true,
			'pre_update_snapshot_protect_themes_core'  => true,

			// Self-healing after a broken update (#1009/#1010): master toggle default ON
			// for the same reason as the snapshot above -- it's the payoff of taking the
			// snapshot in the first place. Sub-toggles default ON too; the DB is never
			// auto-restored regardless of these settings (loopback rollback is files-only).
			'self_healing_enabled'          => true,
			'self_healing_loopback_enabled' => true,
			'self_healing_sentinel_enabled' => true,
			// Advanced, opt-in (#1012): installs wp-content/fatal-error-handler.php. Default off --
			// unlike the two toggles above, this writes a file outside the plugin's own directory.
			'self_healing_dropin_enabled'   => false,
		];
	}

	/**
	 * Run settings migrations if stored version is behind current.
	 *
	 * Call on admin_init so user settings survive plugin updates and new keys get defaults.
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		if ( \function_exists( 'add_action' ) ) {
			\add_action( 'admin_notices', [ self::class, 'maybe_render_local_backup_subdirectory_notice' ] );
			\add_action( 'admin_notices', [ self::class, 'maybe_render_key_mismatch_notice' ] );
		}

		// Ensure a real encryption key exists; no-op when already set.
		\BackupRidge\Utils\Security::ensure_key();

		// Detect providers whose credentials were encrypted under a different key
		// (DB restore, host migration, or dev stack reset). Mark them 'key_mismatch'
		// and queue an admin notice so the user knows to re-enter credentials.
		self::detect_and_mark_key_mismatches();

		$current = self::SETTINGS_VERSION;
		$stored  = (int) \get_option( self::VERSION_OPTION_KEY, 0 );
		if ( 0 === $stored ) {
			$stored = 1;
		}
		if ( $stored >= $current ) {
			return;
		}
		for ( $v = $stored + 1; $v <= $current; $v++ ) {
			$method = 'migrate_to_' . $v;
			if ( \is_callable( [ self::class, $method ] ) ) {
				self::$method();
			}
		}
		\update_option( self::VERSION_OPTION_KEY, $current, false );
	}

	/**
	 * Migration: placeholder version for uploads-only absolute path policy.
	 *
	 * Migrate_to_9 converts and removes absolute path storage.
	 *
	 * @return void
	 */
	private static function migrate_to_8(): void {
		// Intentionally no-op; reserved for the uploads-only absolute path policy stage.
	}

	/**
	 * Migration: replace default_local_backup_path with local_backup_subdirectory.
	 *
	 * @return void
	 */
	private static function migrate_to_9(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}

		$legacy_raw = isset( $settings['default_local_backup_path'] ) ? \trim( (string) $settings['default_local_backup_path'] ) : '';
		$has_new    = isset( $settings['local_backup_subdirectory'] ) && \is_string( $settings['local_backup_subdirectory'] );
		if ( $has_new ) {
			$checked                               = \backupridge_validate_local_backup_subdirectory( (string) $settings['local_backup_subdirectory'] );
			$settings['local_backup_subdirectory'] = ! empty( $checked['ok'] ) ? (string) $checked['subdirectory'] : '';
			unset( $settings['default_local_backup_path'] );
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
			return;
		}

		$derived_subdirectory = '';
		$show_notice          = false;
		$uploads_basedir      = \function_exists( 'backupridge_get_uploads_basedir' ) ? \backupridge_get_uploads_basedir() : '';
		$uploads_base         = '' !== $uploads_basedir ? \wp_normalize_path( $uploads_basedir . '/backupridge' ) : '';
		$legacy_path          = '' !== $legacy_raw ? \rtrim( \wp_normalize_path( $legacy_raw ), '/' ) : '';
		$legacy_wp_content    = \defined( 'WP_CONTENT_DIR' ) ? \rtrim( \wp_normalize_path( \WP_CONTENT_DIR . '/backupridge' ), '/' ) : '';

		if ( '' !== $legacy_path && '' !== $uploads_base ) {
			if ( $legacy_path !== $uploads_base && 0 === \strpos( $legacy_path . '/', $uploads_base . '/' ) ) {
				$suffix = \ltrim( \substr( $legacy_path, \strlen( $uploads_base ) ), '/' );
				if ( '' !== $suffix ) {
					$checked = \backupridge_validate_local_backup_subdirectory( $suffix );
					if ( ! empty( $checked['ok'] ) ) {
						$derived_subdirectory = (string) $checked['subdirectory'];
					}
				}
			} elseif ( '' !== $legacy_wp_content && $legacy_path !== $legacy_wp_content && $legacy_path !== $uploads_base ) {
				$show_notice = true;
			}
		}

		$settings['local_backup_subdirectory'] = $derived_subdirectory;
		unset( $settings['default_local_backup_path'] );
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );

		if ( $show_notice ) {
			\set_transient( self::LOCAL_BACKUP_SUBDIR_NOTICE_KEY, '1', 3600 );
		}
	}

	/**
	 * Render one-time admin notice for legacy local backup path reset.
	 *
	 * @return void
	 */
	public static function maybe_render_local_backup_subdirectory_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$notice = \get_transient( self::LOCAL_BACKUP_SUBDIR_NOTICE_KEY );
		if ( '1' !== $notice ) {
			return;
		}

		\delete_transient( self::LOCAL_BACKUP_SUBDIR_NOTICE_KEY );
		NoticeRenderer::render(
			[
				'title'       => \__( 'BackupRidge: legacy custom backup path was reset', 'backupridge' ),
				'severity'    => 'warning',
				'dismissible' => true,
				'details'     => \__( 'BackupRidge reset a legacy custom backup path to comply with WordPress.org policy. You can set an optional subfolder under uploads/backupridge in Settings.', 'backupridge' ),
			]
		);
	}

	/**
	 * Scan all configured storage providers and mark those with undecryptable credentials
	 * as 'key_mismatch'. Stores the list of affected provider names for the admin notice.
	 *
	 * Safe to call on every admin_init (no-op when no mismatches detected).
	 *
	 * @since 1.26.3
	 *
	 * @return void
	 */
	public static function detect_and_mark_key_mismatches(): void {
		$settings  = \get_option( self::OPTION_KEY, [] );
		$providers = $settings['storage_providers'] ?? [];
		if ( ! \is_array( $providers ) || empty( $providers ) ) {
			return;
		}

		$security   = new \BackupRidge\Utils\Security();
		$mismatched = $security->detect_provider_key_mismatches( $providers );

		if ( empty( $mismatched ) ) {
			// Clear any previous mismatch record now that all credentials decrypt fine.
			\delete_option( self::KEY_MISMATCH_OPTION );
			// Reset key_mismatch status back to not_tested for previously-flagged providers.
			$changed = false;
			foreach ( $providers as $id => $p ) {
				if ( \is_array( $p ) && 'key_mismatch' === ( $p['status'] ?? '' ) ) {
					$providers[ $id ]['status'] = 'not_tested';
					$changed                    = true;
				}
			}
			if ( $changed ) {
				$settings['storage_providers'] = $providers;
				\update_option( self::OPTION_KEY, $settings, false );
			}
			return;
		}

		// Mark each mismatched provider with status 'key_mismatch' and collect their names.
		$names   = [];
		$changed = false;
		foreach ( $mismatched as $provider_id ) {
			if ( ! isset( $providers[ $provider_id ] ) ) {
				continue;
			}
			$names[] = isset( $providers[ $provider_id ]['name'] )
				? (string) $providers[ $provider_id ]['name']
				: $provider_id;
			if ( 'key_mismatch' !== ( $providers[ $provider_id ]['status'] ?? '' ) ) {
				$providers[ $provider_id ]['status'] = 'key_mismatch';
				$changed                             = true;
			}
		}

		if ( $changed ) {
			$settings['storage_providers'] = $providers;
			\update_option( self::OPTION_KEY, $settings, false );
		}

		// Persist the list of affected provider names for the notice.
		\update_option( self::KEY_MISMATCH_OPTION, $names, false );
	}

	/**
	 * Render an admin notice when storage provider credentials cannot be decrypted
	 * (encryption key mismatch after a database restore or stack reset).
	 *
	 * @since 1.26.3
	 *
	 * @return void
	 */
	public static function maybe_render_key_mismatch_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$names = \get_option( self::KEY_MISMATCH_OPTION, [] );
		if ( ! \is_array( $names ) || empty( $names ) ) {
			return;
		}

		NoticeRenderer::render(
			[
				'title'    => \__( 'BackupRidge: encryption key mismatch -- storage credentials cannot be read', 'backupridge' ),
				'severity' => 'error',
				'details'  => \sprintf(
					/* translators: %s: comma-separated list of provider names */
					\__( 'The credentials for the following storage providers could not be decrypted (the site\'s encryption key has changed since they were saved): %s. Please re-enter the credentials for each affected provider.', 'backupridge' ),
					\implode( ', ', $names )
				),
				'actions'  => [
					[
						'label'   => \__( 'Open Remote Storage', 'backupridge' ),
						'url'     => \admin_url( 'admin.php?page=backupridge-storage' ),
						'primary' => true,
					],
				],
			]
		);
	}


	/**
	 * Migration: add migration settings defaults.
	 *
	 * @return void
	 */
	private static function migrate_to_10(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		$defaults = self::get_defaults();
		$keys     = [
			'migration_key_ttl_hours',
			'migration_chunk_size_mb',
			'migration_require_https',
			'migration_pre_snapshot_enabled',
			'migration_max_history_entries',
		];
		$changed  = false;
		foreach ( $keys as $key ) {
			if ( ! \array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = $defaults[ $key ];
				$changed          = true;
			}
		}
		if ( $changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}
	}

	/**
	 * Migration: add provider-level upload retry settings.
	 *
	 * @return void
	 */
	private static function migrate_to_11(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		$defaults = self::get_defaults();
		$keys     = [ 'provider_upload_max_retries', 'provider_upload_retry_delay' ];
		$changed  = false;
		foreach ( $keys as $key ) {
			if ( ! \array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = $defaults[ $key ];
				$changed          = true;
			}
		}
		if ( $changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}
	}

	/**
	 * Migration: re-baseline incremental streams for the differential model (#344).
	 *
	 * Pre-migration manifests were forward-incremental (delta since the previous run), so
	 * their archives form an N-link chain that does not combine with the new differential
	 * logic. Clear the baseline manifest and re-baselining counters so each stream's next
	 * run is captured as a fresh full baseline; subsequent runs then diff against it.
	 *
	 *
	 * @return void
	 */
	private static function migrate_to_12(): void {
		\delete_option( 'backupridge_incremental_manifest' );
		\delete_option( 'backupridge_incremental_generation' );
	}

	/**
	 * Migration: per-stream incremental state (#341).
	 *
	 * Incremental state moved from a single global option to per-stream files
	 * (StreamStateStore). Delete the old global options (idempotent with migrate_to_12)
	 * and drop any previously written per-stream state so each stream's next run is
	 * captured as a fresh full baseline under the new keying. Pre-migration incremental
	 * jobs carry no incremental_baseline_id and are therefore treated as legacy
	 * standalone-only at restore time (the #329 warning still applies to them).
	 *
	 *
	 * @return void
	 */
	private static function migrate_to_13(): void {
		\delete_option( 'backupridge_incremental_manifest' );
		\delete_option( 'backupridge_incremental_generation' );

		if ( \class_exists( \BackupRidge\Premium\Incremental\StreamStateStore::class ) ) {
			( new \BackupRidge\Premium\Incremental\StreamStateStore() )->delete_all();
		}
	}

	/**
	 * Migration: drop the never-implemented "use custom database tables" setting (#316).
	 *
	 * The toggle had no code path that created or read dedicated tables; job data has
	 * always lived in wp_options. Remove the stale key so it stops being persisted.
	 *
	 * @return void
	 */
	private static function migrate_to_14(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) || ! \array_key_exists( 'use_custom_tables', $settings ) ) {
			return;
		}
		unset( $settings['use_custom_tables'] );
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 * Migration: reset the learned archive-close throughput (#517).
	 *
	 * Pre-fix versions recorded a full-part libzip rewrite's wall time against only
	 * the buffered bytes since the last flush, so this option can hold a rate many
	 * times any real host's throughput. Delete it so the corrected part-size-basis
	 * model (ArchiveOperationEstimator::record_close_duration()) starts clean instead
	 * of inheriting a poisoned estimate; it re-learns from the next close.
	 *
	 * @return void
	 */
	private static function migrate_to_15(): void {
		\delete_option( 'backupridge_archive_close_throughput' );
	}

	/**
	 * Migration: add provider_upload_max_rounds default (#600).
	 *
	 * The number of further upload rounds a failed destination gets across resumption slices,
	 * on top of the in-slice provider_upload_max_retries attempts.
	 *
	 * @return void
	 */
	private static function migrate_to_16(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		if ( \array_key_exists( 'provider_upload_max_rounds', $settings ) ) {
			return;
		}
		$defaults                               = self::get_defaults();
		$settings['provider_upload_max_rounds'] = $defaults['provider_upload_max_rounds'];
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 * Migration: add the parallel destination upload defaults (#272).
	 *
	 * Both default to the pre-#272 behaviour (feature off), so an existing site keeps uploading
	 * sequentially until its owner switches parallel uploads on.
	 *
	 * @return void
	 */
	private static function migrate_to_17(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		$defaults = self::get_defaults();
		$changed  = false;
		foreach ( [ 'parallel_uploads', 'parallel_upload_max' ] as $key ) {
			if ( ! \array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = $defaults[ $key ];
				$changed          = true;
			}
		}
		if ( $changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}
	}

	/**
	 * Migration: drop the archive_format setting (#729).
	 *
	 * The tar.gz format was removed entirely; ZIP is the only format the plugin produces. Sites
	 * that had saved 'tar.gz' would otherwise keep asking for a handler that no longer
	 * schedule override that carried it. Removing the key (rather than rewriting it to
	 * 'zip') is what makes the pipeline fall through to its hardcoded ZIP path.
	 *
	 * @return void
	 */
	private static function migrate_to_18(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( \is_array( $settings ) && \array_key_exists( 'archive_format', $settings ) ) {
			unset( $settings['archive_format'] );
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}

		$schedules = \get_option( 'backupridge_schedules', [] );
		if ( ! \is_array( $schedules ) ) {
			return;
		}
		$changed = false;
		foreach ( $schedules as $index => $schedule ) {
			if ( ! \is_array( $schedule ) || ! isset( $schedule['settings_override'] ) ) {
				continue;
			}
			$override = $schedule['settings_override'];
			if ( ! \is_array( $override ) || ! \array_key_exists( 'archive_format', $override ) ) {
				continue;
			}
			unset( $override['archive_format'] );
			$schedules[ $index ]['settings_override'] = $override;
			$changed                                  = true;
		}
		if ( $changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_schedules', $schedules, false );
		}
	}

	/**
	 * Migration: discard the pre-#726 learned kill window.
	 *
	 * Between #520 and #726 the stored value was a blend of two opposite bounds --
	 * observed kills and voluntary hand-offs -- and is consumed as a ceiling on the
	 * slice budget. There is no way after the fact to tell which observations produced
	 * a given number, so a value carried forward is unattributable: on a host that has
	 * never been killed it is pure tolerance data misread as a kill boundary, pinning
	 * the slice budget to whatever length the site happened to be running, with no
	 * producer able to raise it again. Sites would otherwise wait out the 45-day
	 * staleness window to recover.
	 *
	 * Deleting is the honest reset. A host that really does kill re-establishes its
	 * ceiling on the next kill -- faster than before, since #737 added a second
	 * detector -- and until then the capability probes govern, which is exactly the
	 * pre-measurement behaviour. The survival rate is left alone: it was never fed by
	 * the contaminated producer.
	 *
	 * @return void
	 */
	private static function migrate_to_19(): void {
		\delete_option( 'backupridge_host_kill_window_seconds' );
		\delete_option( 'backupridge_host_kill_window_updated' );
	}

	/**
	 * Record a fresh install's scheduled-success-mail default at activation (#1348).
	 *
	 * Called from the activation hook. If no settings have ever been stored, this is a
	 * new site, so `email_on_scheduled_success` is written as false. migrate_to_20 then
	 * leaves it alone and seeds the key only on sites that already had settings. Nothing
	 * else can tell a new site from an existing one: migrations also run on a fresh
	 * install, and a site set up and run with WP-CLI may never have stored a settings
	 *
	 * @return void
	 */
	public static function mark_fresh_install(): void {
		if ( false !== \get_option( self::OPTION_KEY, false ) ) {
			return;
		}
		\add_option( self::OPTION_KEY, [ 'email_on_scheduled_success' => false ], '', false );
	}

	/**
	 * Migration: split success mail into manual and scheduled toggles (#1348).
	 *
	 * Before #1348 one `email_on_success` toggle (default on) covered every trigger, so a
	 * nightly schedule mailed the owner daily. Fresh installs now default scheduled success
	 * off (see mark_fresh_install()), but an updating install must not silently stop getting
	 * mail it has been getting: `email_on_scheduled_success` is seeded from its stored (or
	 * defaulted) `email_on_success`.
	 *
	 * @return void
	 */
	private static function migrate_to_20(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) || \array_key_exists( 'email_on_scheduled_success', $settings ) ) {
			return;
		}
		$settings['email_on_scheduled_success'] = (bool) ( $settings['email_on_success'] ?? true );
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 * Migration: seed the filename prefix history from existing job records (#1441).
	 *
	 * {@see \BackupRidge\Core\FilenamePrefixHistory} only starts recording at job creation
	 * from this version on, so a site that changed its prefix earlier would still see its
	 * older orphans as foreign. The stems of its own job records name the prefixes it used.
	 * The current prefix is recorded too, so it stays recognized after a later change even
	 * if no backup runs in between.
	 *
	 * @return void
	 */
	private static function migrate_to_21(): void {
		$settings   = \get_option( self::OPTION_KEY, [] );
		$prefix_key = \is_array( $settings ) && \is_string( $settings['filename_prefix'] ?? null ) ? $settings['filename_prefix'] : 'backupridge';
		\BackupRidge\Core\FilenamePrefixHistory::record( ( new \BackupRidge\Core\FilenameTemplate() )->resolve_prefix( $prefix_key ) );

		try {
			$result = ( new \BackupRidge\Core\TaskManager() )->list_jobs( 1, 100000 );
		} catch ( \Throwable $e ) {
			return;
		}
		$jobs = \is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		\BackupRidge\Core\FilenamePrefixHistory::seed_from_jobs( $jobs );
	}

	/**
	 * Migration: default filename_prefix becomes 'site_url' (#1392, epic #1380).
	 *
	 * The old default was the literal 'backupridge'. Pro drives naming through
	 * filename_template, so long-time Pro users never touch the prefix and, after a
	 * downgrade, got generic non-site-identifying names. An install whose stored prefix is
	 * 'backupridge' is upgraded; a deliberate 'backupridge' choice cannot be told apart from
	 * the untouched default, so it is upgraded too (the changelog says how to choose it
	 * again). 'site_name' and 'site_url' are left alone.
	 *
	 * 'backupridge' is recorded in the prefix history first, so archives written before the
	 * flip stay this site's own in the orphan scan (#1441).
	 *
	 * @return void
	 */
	private static function migrate_to_22(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) || 'backupridge' !== ( $settings['filename_prefix'] ?? null ) ) {
			return;
		}
		\BackupRidge\Core\FilenamePrefixHistory::record( 'backupridge' );
		$settings['filename_prefix'] = 'site_url';
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 *
	 * @return void
	 */
	private static function migrate_to_2(): void {
		$defaults = self::get_defaults();
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! isset( $settings['filename_prefix'] ) || '' === $settings['filename_prefix'] ) {
			$settings['filename_prefix'] = $defaults['filename_prefix'];
		}
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 * Migration: add performance_preset default for settings UI.
	 *
	 * @return void
	 */
	private static function migrate_to_3(): void {
		$defaults = self::get_defaults();
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! isset( $settings['performance_preset'] ) ) {
			$settings['performance_preset'] = $defaults['performance_preset'];
		}
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 * Migration: pre-fill default custom exclusion patterns when still empty and not explicitly cleared.
	 *
	 * @return void
	 */
	private static function migrate_to_4(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			$settings = [];
		}
		if ( ! isset( $settings['custom_exclusion_explicit_empty'] ) ) {
			$settings['custom_exclusion_explicit_empty'] = false;
		}
		$explicit = ! empty( $settings['custom_exclusion_explicit_empty'] );
		$patterns = $settings['custom_exclusion_patterns'] ?? [];
		if ( $explicit || ( \is_array( $patterns ) && ! empty( $patterns ) ) ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
			return;
		}
		$settings['custom_exclusion_patterns']       = self::get_default_custom_exclusion_patterns();
		$settings['custom_exclusion_explicit_empty'] = false;
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
	}

	/**
	 *
	 * @return void
	 */
	private static function migrate_to_5(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( \is_array( $settings ) && isset( $settings['components'] ) && \is_array( $settings['components'] ) ) {
			$components = $settings['components'];
			$changed    = false;
			if ( \array_key_exists( 'other', $components ) ) {
				$components['wp_content_other'] = $components['other'];
				unset( $components['other'] );
				$changed = true;
			}
			if ( \array_key_exists( 'core', $components ) ) {
				$components['wp_core'] = $components['core'];
				unset( $components['core'] );
				$changed = true;
			}
			if ( $changed ) {
				$settings['components'] = $components;
				\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
			}
		}

		$schedules = \get_option( 'backupridge_schedules', [] );
		if ( ! \is_array( $schedules ) ) {
			return;
		}
		$schedules_changed = false;
		foreach ( $schedules as $schedule_id => $schedule ) {
			if ( ! \is_array( $schedule ) || ! isset( $schedule['backup_components'] ) || ! \is_array( $schedule['backup_components'] ) ) {
				continue;
			}
			$bc         = $schedule['backup_components'];
			$bc_changed = false;
			if ( \array_key_exists( 'other', $bc ) ) {
				$bc['wp_content_other'] = $bc['other'];
				unset( $bc['other'] );
				$bc_changed = true;
			}
			if ( \array_key_exists( 'core', $bc ) ) {
				$bc['wp_core'] = $bc['core'];
				unset( $bc['core'] );
				$bc_changed = true;
			}
			if ( $bc_changed ) {
				$schedules[ $schedule_id ]['backup_components'] = $bc;
				$schedules_changed                              = true;
			}
		}
		if ( $schedules_changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_schedules', $schedules, false );
		}
	}

	/**
	 * Migration: default webhook_format for existing installs.
	 *
	 * @return void
	 */
	private static function migrate_to_6(): void {
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		if ( ! isset( $settings['webhook_format'] ) ) {
			$settings['webhook_format'] = self::get_defaults()['webhook_format'];
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}
	}

	/**
	 * Migration: webhook success/failure toggles (defaults preserve prior behavior for success-only).
	 *
	 * @return void
	 */
	private static function migrate_to_7(): void {
		$defaults = self::get_defaults();
		$settings = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $settings ) ) {
			return;
		}
		$changed = false;
		if ( ! isset( $settings['webhook_on_success'] ) ) {
			$settings['webhook_on_success'] = $defaults['webhook_on_success'];
			$changed                        = true;
		}
		if ( ! isset( $settings['webhook_on_failure'] ) ) {
			$settings['webhook_on_failure'] = $defaults['webhook_on_failure'];
			$changed                        = true;
		}
		if ( $changed ) {
			\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $settings, false );
		}
	}

	/**
	 * Sensible default PCRE lines for custom exclusions (new installs and migration).
	 *
	 * @return array<int, string>
	 */
	public static function get_default_custom_exclusion_patterns(): array {
		return [
			'/\.log$/i',
			'#/wp-content/cache/#',
			'#/wp-content/upgrade/#',
			'#/node_modules/#',
			'#/\.git/#',
		];
	}

	/**
	 * Get performance presets (default, slow host, fast host).
	 *
	 * Each preset contains only the performance-related keys that differ from defaults.
	 * Used by the settings UI to apply one-click presets for I/O and resumption tuning.
	 *
	 * The settings arrays come from HostCapabilityDetector::preset_baselines() — the
	 * single source of truth shared with Auto-detect / "Apply recommended settings"
	 * and the settings-drift advisory. The two tables used to be separate copies and
	 * drifted (#960: the UI io_constrained preset gave resume_max_attempts=500 while
	 * Apply-recommended gave 50 — completed-vs-aborted odds under #549's streak
	 * abort); only labels and descriptions live here now.
	 *
	 * @return array<string, array{label: string, description: string, settings: array<string, mixed>}> Preset id => label, description, settings.
	 */
	public static function get_presets(): array {
		$baselines = \BackupRidge\Utils\HostCapabilityDetector::preset_baselines();

		return [
			'low_ram' => [
				'label'       => \__( 'Low RAM (2–4 GB)', 'backupridge' ),
				'description' => \__( 'For hosts with 2–4 GB total RAM: small file batches, time-slice handoffs, lower memory pressure (PHP + mysqldump + MySQL share RAM).', 'backupridge' ),
				'settings'    => $baselines['low_ram'],
			],
			'slow'    => [
				'label'       => \__( 'Slow host', 'backupridge' ),
				'description' => \__( 'For constrained or slow I/O: longer segments (fewer resumptions) and fewer archive parts to reduce overhead.', 'backupridge' ),
				'settings'    => $baselines['slow'],
			],
			'io_constrained' => [
				'label'       => \__( 'IO-constrained (≤10 MB/s)', 'backupridge' ),
				'description' => \__( 'For very slow disks: long segments, paced writes that yield to live site traffic, and small database and archive chunks. Trades speed for finishing reliably.', 'backupridge' ),
				'settings'    => $baselines['io_constrained'],
			],
			'large_site' => [
				'label'       => \__( 'Large site / unreliable cron', 'backupridge' ),
				'description' => \__( 'For 100k+ files or when WP-Cron is unreliable: longer segment interval, higher max resumption attempts. Use with system cron trigger if needed.', 'backupridge' ),
				'settings'    => $baselines['large_site'],
			],
			'default' => [
				'label'       => \__( 'Default', 'backupridge' ),
				'description' => \__( 'Balanced for most shared and VPS hosting.', 'backupridge' ),
				'settings'    => $baselines['default'],
			],
			'fast'    => [
				'label'       => \__( 'Fast host', 'backupridge' ),
				'description' => \__( 'For capable servers: larger chunks and buffers, higher compression, fewer checkpoints.', 'backupridge' ),
				'settings'    => $baselines['fast'],
			],
		];
	}

	/**
	 * Get all settings, merged with defaults
	 *
	 * @return array<string, mixed> Settings array with defaults applied
	 */
	public function get_all(): array {
		$saved    = \get_option( self::OPTION_KEY, [] );
		$defaults = self::get_defaults();

		// Merge saved settings with defaults.
		$merged = \array_merge( $defaults, $saved );

		if ( ! \array_key_exists( 'filename_template', $defaults ) ) {
			unset( $merged['filename_template'] );
		}

		return $merged;
	}

	/**
	 * Reset all settings to defaults and persist. Preserves storage_providers.
	 *
	 * @return array<string, mixed> The settings after reset (defaults + preserved storage_providers).
	 */
	public function reset_to_defaults(): array {
		$defaults            = self::get_defaults();
		$current             = \get_option( self::OPTION_KEY, [] );
		$preserved_providers = [];
		if ( isset( $current['storage_providers'] ) && \is_array( $current['storage_providers'] ) ) {
			$preserved_providers = $current['storage_providers'];
		}
		$new_settings = \array_merge(
			$defaults,
			[
				'storage_providers'             => $preserved_providers,
				'custom_exclusion_patterns'     => self::get_default_custom_exclusion_patterns(),
				'custom_exclusion_explicit_empty' => false,
			]
		);
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $new_settings, false );
		return $new_settings;
	}

	/**
	 * Save settings after validation
	 *
	 * @param array<string, mixed> $input Raw input settings.
	 * @return void
	 * @throws \InvalidArgumentException If validation fails.
	 */
	public function save( array $input ): void {
		$result = $this->validate( $input );

		if ( ! $result['valid'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput -- Exception messages don't need escaping.
			throw new \InvalidArgumentException(
				\__( 'Validation failed.', 'backupridge' )
			);
		}

		\BackupRidge\Utils\OptionPersistence::persist_with_retry( self::OPTION_KEY, $result['sanitized'], false );
	}

	/**
	 * Validate and sanitize settings input
	 *
	 *
	 * @param array<string, mixed> $input Raw input settings.
	 * @return array{valid: bool, errors: array<string, string>, sanitized: array<string, mixed>} Validation result.
	 */
	public function validate( array $input ): array {
		$defaults  = self::get_defaults();
		$validated = [];
		$errors    = [];

		if ( isset( $input['archive_max_size_mb'] ) ) {
			$archive_size = \absint( $input['archive_max_size_mb'] );
			if ( $archive_size < 25 ) {
				$errors['archive_max_size_mb'] = \__( 'Archive max size must be at least 25 MB.', 'backupridge' );
			} else {
				$validated['archive_max_size_mb'] = $archive_size;
			}
		}

		// Validate schedule_frequency is one of the custom intervals.
		if ( isset( $input['schedule_frequency'] ) ) {
			$valid_intervals = [
				'backupridge_hourly',
				'backupridge_2hours',
				'backupridge_4hours',
				'backupridge_6hours',
				'backupridge_8hours',
				'backupridge_12hours',
				'backupridge_daily',
				'backupridge_weekly',
				'backupridge_fortnightly',
				'backupridge_monthly',
			];
			$frequency       = \sanitize_text_field( $input['schedule_frequency'] );
			if ( \in_array( $frequency, $valid_intervals, true ) ) {
				$validated['schedule_frequency'] = $frequency;
			} else {
				$errors['schedule_frequency'] = \__( 'Invalid schedule frequency.', 'backupridge' );
			}
		}

		// Validate schedule_backup_type.
		if ( isset( $input['schedule_backup_type'] ) ) {
			$backup_type = \sanitize_text_field( $input['schedule_backup_type'] );
			if ( \in_array( $backup_type, [ 'files+db', 'files', 'db' ], true ) ) {
				$validated['schedule_backup_type'] = $backup_type;
			} else {
				$errors['schedule_backup_type'] = \__( 'Invalid backup type. Must be files+db, files, or db.', 'backupridge' );
			}
		}

		// Validate schedule_start_time (HH:MM), optional.
		if ( isset( $input['schedule_start_time'] ) ) {
			$start_time = \trim( (string) \sanitize_text_field( $input['schedule_start_time'] ) );
			if ( '' === $start_time ) {
				$validated['schedule_start_time'] = '';
			} elseif ( 1 === \preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start_time ) ) {
				$validated['schedule_start_time'] = $start_time;
			} else {
				$errors['schedule_start_time'] = \__( 'Invalid schedule start time. Use HH:MM.', 'backupridge' );
			}
		}

		// Validate schedule_time_format (24h or 12h display preference).
		if ( isset( $input['schedule_time_format'] ) ) {
			$time_format = \sanitize_text_field( (string) $input['schedule_time_format'] );
			if ( \in_array( $time_format, [ '24h', '12h' ], true ) ) {
				$validated['schedule_time_format'] = $time_format;
			} else {
				$validated['schedule_time_format'] = '24h';
			}
		}

		// Validate schedule_timing_mode (preset vs cron).
		if ( isset( $input['schedule_timing_mode'] ) ) {
			$mode = \sanitize_text_field( (string) $input['schedule_timing_mode'] );
			if ( \in_array( $mode, [ 'preset', 'cron' ], true ) ) {
				$validated['schedule_timing_mode'] = $mode;
			} else {
				$errors['schedule_timing_mode'] = \__( 'Invalid schedule timing mode.', 'backupridge' );
			}
		}

		// Validate schedule_cron_expression (5-field cron).
		if ( isset( $input['schedule_cron_expression'] ) ) {
			$validated['schedule_cron_expression'] = \trim( (string) \sanitize_text_field( $input['schedule_cron_expression'] ) );
		}

		// Validate schedule_weekday (1 = Monday .. 7 = Sunday).
		if ( isset( $input['schedule_weekday'] ) ) {
			$wd = (int) $input['schedule_weekday'];
			if ( $wd >= 1 && $wd <= 7 ) {
				$validated['schedule_weekday'] = $wd;
			} else {
				$errors['schedule_weekday'] = \__( 'Invalid day of week.', 'backupridge' );
			}
		}

		// Validate schedule_month_day (1-31).
		if ( isset( $input['schedule_month_day'] ) ) {
			$md = (int) $input['schedule_month_day'];
			if ( $md >= 1 && $md <= 31 ) {
				$validated['schedule_month_day'] = $md;
			} else {
				$errors['schedule_month_day'] = \__( 'Invalid day of month.', 'backupridge' );
			}
		}

		// Sanitize string inputs.
		$string_fields = [
			'skip_compression_extensions',
			'db_table_exclusions',
			'notification_email',
			'webhook_url',
			'filename_prefix',
			'performance_preset',
		];


		foreach ( $string_fields as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$validated[ $field ] = \sanitize_text_field( $input[ $field ] );
			}
		}

		// archive_format was removed in #729 — ZIP is the only supported format. It has no
		// validation branch and is absent from $string_fields, so a value posted by a stale
		// form or a third-party caller is never copied into $validated and is discarded.

		// Validate db_method against supported methods (fall back to default).
		if ( isset( $input['db_method'] ) ) {
			$method = \sanitize_text_field( $input['db_method'] );
			if ( \in_array( $method, [ 'auto', 'php', 'mysqldump' ], true ) ) {
				$validated['db_method'] = $method;
			} else {
				$validated['db_method'] = $defaults['db_method'];
			}
		}

		if ( isset( $validated['filename_prefix'] ) ) {
			$allowed = [ 'backupridge', 'site_url', 'site_name' ];
			if ( ! \in_array( $validated['filename_prefix'], $allowed, true ) ) {
				$validated['filename_prefix'] = $defaults['filename_prefix'];
			}
		}


		// Validate performance_preset (UI hint only).
		if ( isset( $validated['performance_preset'] ) ) {
			$allowed = [
				'',
				'auto_detect',
				'low_ram',
				'slow',
				'io_constrained',
				'large_site',
				'default',
				'fast',
			];
			if ( ! \in_array( $validated['performance_preset'], $allowed, true ) ) {
				$validated['performance_preset'] = $defaults['performance_preset'];
			}
		}

		// Webhook payload format: generic (wordpress.org); Pro adds Slack/Discord via filter.
		if ( isset( $input['webhook_format'] ) ) {
			$wf         = \sanitize_key( (string) $input['webhook_format'] );
			$wf_allowed = \BackupRidge\Utils\WebhookPayloadBuilder::get_effective_allowed_formats();
			if ( \in_array( $wf, $wf_allowed, true ) ) {
				$validated['webhook_format'] = $wf;
			} else {
				$validated['webhook_format'] = $defaults['webhook_format'];
			}
		}

		// Validate custom_exclusion_patterns (textarea sends string; accept string or array). Store as array for ExclusionManager.
		if ( isset( $input['custom_exclusion_patterns'] ) ) {
			$patterns = $input['custom_exclusion_patterns'];
			if ( \is_array( $patterns ) ) {
				$validated['custom_exclusion_patterns'] = \array_values( \array_filter( \array_map( 'sanitize_text_field', $patterns ) ) );
			} else {
				$lines                                  = \preg_split( '/\r\n|\r|\n/', (string) $patterns );
				$validated['custom_exclusion_patterns'] = \array_values( \array_filter( \array_map( 'trim', $lines ? $lines : [] ) ) );
			}
			$validated['custom_exclusion_explicit_empty'] = empty( $validated['custom_exclusion_patterns'] );
		}

		// Validate boolean fields.
		$boolean_fields = [
			'schedule_enabled',
			'upload_delete_local',
			'parallel_uploads',
			'email_on_success',
			'email_on_scheduled_success',
			'email_on_failure',
			'webhook_enabled',
			'webhook_on_success',
			'webhook_on_failure',
			'delete_data_on_uninstall',
			'delete_remote_backups_on_uninstall',
			'pre_update_snapshot_enabled',
			'pre_update_snapshot_include_database',
			'pre_update_snapshot_protect_themes_core',
			'self_healing_enabled',
			'self_healing_loopback_enabled',
			'self_healing_sentinel_enabled',
			'self_healing_dropin_enabled',
			'rolling_upload_enabled',
		];

		foreach ( $boolean_fields as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$validated[ $field ] = (bool) $input[ $field ];
			}
		}

		// Default local backup subdirectory (always under uploads/backupridge).
		if ( isset( $input['local_backup_subdirectory'] ) ) {
			$subdirectory = \sanitize_text_field( $input['local_backup_subdirectory'] );
			$subdirectory = '' !== $subdirectory ? \trim( \str_replace( '\\', '/', $subdirectory ) ) : '';
			$path_check   = \backupridge_validate_local_backup_subdirectory( $subdirectory );
			if ( empty( $path_check['ok'] ) ) {
				$path_code            = (string) $path_check['code'];
				$current_settings     = \get_option( self::OPTION_KEY, [] );
				$current_subdirectory = isset( $current_settings['local_backup_subdirectory'] ) ? (string) $current_settings['local_backup_subdirectory'] : '';
				$current_subdirectory = \trim( \str_replace( '\\', '/', $current_subdirectory ), '/' );

				// Auto-heal unchanged legacy invalid values so other settings can still be saved.
				if ( '' !== $subdirectory && $subdirectory === $current_subdirectory ) {
					$validated['local_backup_subdirectory'] = '';
				} elseif ( \in_array( $path_code, [ 'invalid_chars', 'traversal', 'too_long' ], true ) ) {
					$errors['local_backup_subdirectory'] = \__( 'Local backup subfolder is invalid. Use letters, numbers, dashes, underscores, and forward slashes only.', 'backupridge' );
					if ( \function_exists( 'add_settings_error' ) ) {
						\add_settings_error(
							'backupridge_settings',
							'local_backup_subdirectory',
							$errors['local_backup_subdirectory'],
							'error'
						);
					}
					$validated['local_backup_subdirectory'] = $current_subdirectory;
				} else {
					// Non-input failures (e.g., filesystem permission) should not block unrelated settings saves.
					$validated['local_backup_subdirectory'] = $current_subdirectory;
				}
			} else {
				$validated['local_backup_subdirectory'] = (string) $path_check['subdirectory'];
			}
		}

		// Validate components. Accept associative (comp => bool) or list of selected names (from form components[]).
		// Legacy keys other/core are accepted and normalized to wp_content_other/wp_core.
		if ( isset( $input['components'] ) && \is_array( $input['components'] ) ) {
			$valid_components        = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
			$raw                     = $input['components'];
			$raw_count               = \count( $raw );
			$is_list                 = array_keys( $raw ) === range( 0, $raw_count - 1 );
			$validated['components'] = [];
			foreach ( $valid_components as $comp ) {
				if ( $is_list ) {
					if ( 'wp_content_other' === $comp ) {
						$validated['components'][ $comp ] = \in_array( 'wp_content_other', $raw, true ) || \in_array( 'other', $raw, true );
					} elseif ( 'wp_core' === $comp ) {
						$validated['components'][ $comp ] = \in_array( 'wp_core', $raw, true ) || \in_array( 'core', $raw, true );
					} else {
						$validated['components'][ $comp ] = \in_array( $comp, $raw, true );
					}
				} elseif ( 'wp_content_other' === $comp ) {
					if ( isset( $raw['wp_content_other'] ) ) {
						$validated['components'][ $comp ] = (bool) $raw['wp_content_other'];
					} elseif ( isset( $raw['other'] ) ) {
						$validated['components'][ $comp ] = (bool) $raw['other'];
					} else {
						$validated['components'][ $comp ] = (bool) ( $defaults['components']['wp_content_other'] ?? false );
					}
				} elseif ( 'wp_core' === $comp ) {
					if ( isset( $raw['wp_core'] ) ) {
						$validated['components'][ $comp ] = (bool) $raw['wp_core'];
					} elseif ( isset( $raw['core'] ) ) {
						$validated['components'][ $comp ] = (bool) $raw['core'];
					} else {
						$validated['components'][ $comp ] = (bool) ( $defaults['components']['wp_core'] ?? false );
					}
				} else {
					$validated['components'][ $comp ] = isset( $raw[ $comp ] )
						? (bool) $raw[ $comp ]
						: (bool) ( $defaults['components'][ $comp ] ?? false );
				}
			}
		}

		// Validate numeric fields.
		$numeric_fields = [
			'exclude_files_larger_than_mb' => 0,
			'compression_level'            => 0,
			'db_chunk_size'                => 1,
			'db_insert_buffer_kb'          => 1,
			'resume_interval_initial'      => 1,
			'resume_interval_min'          => 1,
			'resume_interval_max'          => 1,
			'resume_max_attempts'          => 1,
			'file_batch_size'              => 1,
			'resumption_slice_seconds'    => 0,
			'disk_reserve_value_mb'        => 1,
			'disk_reserve_value_percent'   => 0,
			'disk_reserve_manual_quota_mb' => 0,
			'overlap_detection_window'     => 1,
			'stale_job_threshold'          => 60,
			'max_concurrent_backups'        => 1,
			'upload_chunk_size_mb'         => 1,
			'upload_max_retries'          => 0,
			'upload_retry_delay'           => 0,
			'provider_upload_max_retries'  => 0,
			'provider_upload_retry_delay'  => 0,
			'provider_upload_max_rounds'   => 0,
			'parallel_upload_max'          => 2,
			'retention_count'              => 1,
			'log_retention_days'           => 1,
			'download_rate_limit_kbs'      => 0,
			'incremental_max_generations'  => 0,
		];

		foreach ( $numeric_fields as $field => $min ) {
			if ( isset( $input[ $field ] ) ) {
				$raw                 = (int) $input[ $field ];
				$value               = ( 0 === $min && $raw < 0 ) ? 0 : \absint( $input[ $field ] );
				$validated[ $field ] = \max( $value, $min );
			}
		}

		// Validate arrays. Accept schedule_storage or schedule_storage[] (form POST).
		$schedule_storage_raw = $input['schedule_storage'] ?? $input['schedule_storage[]'] ?? null;
		if ( isset( $schedule_storage_raw ) && \is_array( $schedule_storage_raw ) ) {
			$validated['schedule_storage'] = \array_values( \array_filter( \array_map( 'sanitize_text_field', $schedule_storage_raw ) ) );
		}

		// Validate storage_providers. Sanitize every nested value before it can be
		// persisted; never copy the raw input array straight from the request.
		if ( isset( $input['storage_providers'] ) && \is_array( $input['storage_providers'] ) ) {
			$validated['storage_providers'] = $this->sanitize_storage_providers( $input['storage_providers'] );
		}

		// Validate compression_level (0-9).
		if ( isset( $validated['compression_level'] ) ) {
			if ( $validated['compression_level'] < 0 || $validated['compression_level'] > 9 ) {
				$errors['compression_level'] = \__( 'Compression level must be between 0 and 9.', 'backupridge' );
			}
		}

		// Validate file_batch_size (1-100000).
		if ( isset( $validated['file_batch_size'] ) ) {
			$validated['file_batch_size'] = min( 100000, max( 1, (int) $validated['file_batch_size'] ) );
		}

		// Validate backup_intensity (#449/#589): unknown values fall back to unrestricted
		// (no pacing) rather than erroring, since a stale/unrecognized value must never
		// silently throttle a backup.
		if ( isset( $input['backup_intensity'] ) ) {
			$valid_intensities             = [ 'unrestricted', 'light', 'moderate', 'aggressive' ];
			$intensity                     = \sanitize_text_field( (string) $input['backup_intensity'] );
			$validated['backup_intensity'] = \in_array( $intensity, $valid_intensities, true ) ? $intensity : 'unrestricted';
		}

		// Validate disk_reserve_mode (#1102): unknown values fall back to 'absolute', the
		// safer of the two -- see the default's doc comment for why percentage mode is the
		// more dangerous one to silently apply on a stale/unrecognized value.
		if ( isset( $input['disk_reserve_mode'] ) ) {
			$valid_modes                    = [ 'absolute', 'percentage' ];
			$mode                           = \sanitize_text_field( (string) $input['disk_reserve_mode'] );
			$validated['disk_reserve_mode'] = \in_array( $mode, $valid_modes, true ) ? $mode : 'absolute';
		}

		// Validate disk_reserve_value_percent (0-100).
		if ( isset( $validated['disk_reserve_value_percent'] ) ) {
			$validated['disk_reserve_value_percent'] = min( 100, max( 0, (int) $validated['disk_reserve_value_percent'] ) );
		}

		// Validate max_concurrent_backups (1-3).
		if ( isset( $input['max_concurrent_backups'] ) ) {
			// to the clamped submitted value, inside the block, only when entitled.
			// JobQueueManager::get_max_concurrent() re-checks the same gate at read time as a
			// defense-in-depth backstop (stale option, direct import).
			$validated['max_concurrent_backups'] = 1;

		}

		// Validate resumption_slice_seconds (30-300); 0 = disabled (use resume_interval only).
		if ( isset( $validated['resumption_slice_seconds'] ) ) {
			$slice                                 = (int) $validated['resumption_slice_seconds'];
			$validated['resumption_slice_seconds'] = ( 0 === $slice ) ? 0 : min( 300, max( 30, $slice ) );
		}

		// Cap numeric fields at sane upper bounds.
		$upper_bounds = [
			'archive_max_size_mb'          => 10240,
			'db_chunk_size'                => 100000,
			'db_insert_buffer_kb'          => 1024,
			'resume_interval_initial'      => 3600,
			'resume_interval_min'          => 3600,
			'resume_interval_max'          => 7200,
			'overlap_detection_window'     => 3600,
			'stale_job_threshold'          => 86400,
			'upload_chunk_size_mb'         => 100,
			'upload_max_retries'           => 50,
			'upload_retry_delay'           => 300,
			'provider_upload_max_retries'  => 10,
			'provider_upload_retry_delay'  => 600,
			'provider_upload_max_rounds'   => 10,
			'parallel_upload_max'          => 6,
			'retention_count'              => 100,
			'log_retention_days'           => 365,
			'download_rate_limit_kbs'      => 1048576,
			'exclude_files_larger_than_mb' => 10240,
			'incremental_max_generations'  => 365,
			'disk_reserve_value_mb'        => 1048576, // 1 TB.
			'disk_reserve_manual_quota_mb' => 104857600, // 100 TB.
		];
		foreach ( $upper_bounds as $field => $max ) {
			if ( isset( $validated[ $field ] ) && (int) $validated[ $field ] > $max ) {
				$validated[ $field ] = $max;
			}
		}

		// Validate retention_mode: whitelist 'count' | 'gfs'; anything else falls back to 'count'.
		if ( isset( $input['retention_mode'] ) ) {
			$mode                        = \sanitize_key( (string) $input['retention_mode'] );
			$validated['retention_mode'] = \in_array( $mode, [ 'count', 'gfs' ], true ) ? $mode : $defaults['retention_mode'];
		}

		// Validate retention_gfs: cast each key to int, clamp to bounds, strip unknown keys,
		// and fill any missing key from defaults (never let a partial/tampered payload
		// through with unbounded or absent values).
		if ( isset( $input['retention_gfs'] ) ) {
			$validated['retention_gfs'] = self::sanitize_retention_gfs( $input['retention_gfs'] );
		}

		// Cap import upload chunk size by PHP upload_max_filesize / post_max_size (chunked AJAX uploads).
		if ( isset( $validated['upload_chunk_size_mb'] ) ) {
			$php_chunk_cap = (int) ( \BackupRidge\Utils\PhpUploadLimits::get_import_chunk_limits()['effective_max_chunk_mb'] ?? 100 );
			if ( (int) $validated['upload_chunk_size_mb'] > $php_chunk_cap ) {
				$validated['upload_chunk_size_mb'] = $php_chunk_cap;
			}
		}

		// Cross-validate resume intervals: min <= initial <= max.
		$r_min     = (int) ( $validated['resume_interval_min'] ?? $defaults['resume_interval_min'] );
		$r_max     = (int) ( $validated['resume_interval_max'] ?? $defaults['resume_interval_max'] );
		$r_initial = (int) ( $validated['resume_interval_initial'] ?? $defaults['resume_interval_initial'] );
		if ( $r_min > $r_max ) {
			$validated['resume_interval_min'] = $r_max;
			$r_min                            = $r_max;
		}
		if ( $r_initial < $r_min ) {
			$validated['resume_interval_initial'] = $r_min;
		} elseif ( $r_initial > $r_max ) {
			$validated['resume_interval_initial'] = $r_max;
		}

		// Validate email if provided.
		if ( isset( $validated['notification_email'] ) && ! empty( $validated['notification_email'] ) ) {
			if ( ! \is_email( $validated['notification_email'] ) ) {
				$errors['notification_email'] = \__( 'Invalid email address.', 'backupridge' );
			}
		}

		// Validate webhook_url as a proper HTTP(S) URL when provided.
		if ( isset( $validated['webhook_url'] ) && '' !== $validated['webhook_url'] ) {
			$sanitized_url = \esc_url_raw( $validated['webhook_url'], [ 'http', 'https' ] );
			if ( '' === $sanitized_url ) {
				$errors['webhook_url'] = \__( 'Invalid webhook URL. Must be a valid HTTP or HTTPS URL.', 'backupridge' );
			} else {
				$validated['webhook_url'] = $sanitized_url;
			}
		}

		// Advanced (multi-endpoint) webhooks (#910). Sanitize/validate the raw `webhooks`
		// array unconditionally here; the reporting-license gate (strip when disabled,
		// error when explicitly attempted while unlicensed) is applied further below
		// alongside the other Pro-gated fields, matching the #848 pattern.

		// Validate at least one component selected.
		if ( isset( $validated['components'] ) ) {
			$has_component = false;
			foreach ( $validated['components'] as $enabled ) {
				if ( $enabled ) {
					$has_component = true;
					break;
				}
			}
			if ( ! $has_component ) {
				$errors['components'] = \__( 'At least one backup component must be selected.', 'backupridge' );
			}
		}

		// When using cron timing, require a valid 5-field expression.
		$timing_mode = isset( $validated['schedule_timing_mode'] ) ? $validated['schedule_timing_mode'] : $defaults['schedule_timing_mode'];
		if ( 'cron' === $timing_mode ) {
			$cron_expr = isset( $validated['schedule_cron_expression'] ) ? (string) $validated['schedule_cron_expression'] : '';
			if ( '' === \trim( $cron_expr ) || ! self::is_valid_cron_expression( $cron_expr ) ) {
				$errors['schedule_cron_expression'] = \__( 'Invalid or empty cron expression.', 'backupridge' );
			}
		}

		// Merge with defaults to ensure all fields are present.
		$sanitized = \array_merge( $defaults, $validated );

		if ( ! \array_key_exists( 'filename_template', $defaults ) ) {
			unset( $sanitized['filename_template'] );
		}


		// whole block -- both its "not Pro" and "is Pro" branches -- is deleted wholesale by
		// toggles above: unlike an explicit opt-in toggle, 'mysqldump'/'auto' never promise
		// mysqldump will run -- DatabaseBackup::export() already falls back to PHP export
		// gracefully when it can't. Erroring here would also wrongly block unrelated saves
		// (e.g. "Apply recommended settings" merges the current stored db_method back through
		// validate()) whenever a stale mysqldump/auto value from before a license lapse is
		// still on file. Silent coercion is sufficient and self-heals the stored value.
		$mysqldump_export_allowed = false;
		if ( ! $mysqldump_export_allowed && \in_array( $sanitized['db_method'] ?? '', [ 'mysqldump', 'auto' ], true ) ) {
			$sanitized['db_method'] = 'php';
		}

		// Cap resume_max_attempts at 2000 to match UI max (settings form and docs).
		if ( isset( $sanitized['resume_max_attempts'] ) ) {
			$sanitized['resume_max_attempts'] = min( 2000, max( 1, (int) $sanitized['resume_max_attempts'] ) );
		}

		// Preserve storage_providers when Settings form does not send them (Remote Storage is managed on its own page).
		// Otherwise saving Settings would overwrite backupridge_settings with defaults and wipe configured providers.
		if ( ! isset( $input['storage_providers'] ) || ! \is_array( $input['storage_providers'] ) ) {
			$current = \get_option( self::OPTION_KEY, [] );
			if ( isset( $current['storage_providers'] ) && \is_array( $current['storage_providers'] ) ) {
				$sanitized['storage_providers'] = $current['storage_providers'];
			}
		}

		// Preserve schedule_start_time when the request omits it (same merge pattern as defaults would reset to '').
		// Prevents scheduled time from being cleared by partial saves or clients that do not post the hidden field.
		if ( ! isset( $input['schedule_start_time'] ) ) {
			$current = \get_option( self::OPTION_KEY, [] );
			if ( isset( $current['schedule_start_time'] ) && \is_string( $current['schedule_start_time'] ) ) {
				$preserved = \trim( $current['schedule_start_time'] );
				if ( '' !== $preserved && 1 === \preg_match( '/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $preserved ) ) {
					$sanitized['schedule_start_time'] = $preserved;
				}
			}
		}

		// Scheduled backups require at least one storage destination.
		if ( ! empty( $sanitized['schedule_enabled'] ) ) {
			$schedule_stores = isset( $sanitized['schedule_storage'] ) && \is_array( $sanitized['schedule_storage'] )
				? $sanitized['schedule_storage']
				: [];
			if ( empty( $schedule_stores ) ) {
				$errors['schedule_storage'] = \__( 'Select at least one storage destination for scheduled backups.', 'backupridge' );
			} else {
				// Reject unavailable providers — they would silently fail at upload time.
				$all_providers = $this->get_all()['storage_providers'] ?? [];
				foreach ( $schedule_stores as $store_id ) {
					if ( 'local' === $store_id ) {
						continue;
					}
					$store        = $all_providers[ $store_id ] ?? null;
					$store_status = is_array( $store ) ? ( $store['status'] ?? '' ) : '';
					if ( 'unavailable' === $store_status || 'key_mismatch' === $store_status ) {
						$store_name                 = isset( $store['name'] ) ? (string) $store['name'] : $store_id;
						$errors['schedule_storage'] = sprintf(
							/* translators: %s: storage provider name */
							\__( 'The storage provider "%s" is currently unavailable. Test the connection to re-enable it, or deselect it from the schedule.', 'backupridge' ),
							$store_name
						);
						break;
					}
				}
			}
		}

		return [
			'valid'     => empty( $errors ),
			'errors'    => $errors,
			'sanitized' => $sanitized,
		];
	}

	/**
	 * Whether a cron expression string is valid for the cron-expression library.
	 *
	 * @param string $expression Five-field cron expression.
	 * @return bool True if valid.
	 */
	private static function is_valid_cron_expression( string $expression ): bool {
		$trimmed = \trim( $expression );
		if ( '' === $trimmed ) {
			return false;
		}
		try {
			CronExpression::factory( $trimmed );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Sanitize the storage_providers map before it is persisted.
	 *
	 * Each entry is keyed by a destination id and shaped as
	 * `[ 'type' => string, 'enabled' => bool, 'label' => string,
	 *    'remote_path' => string, 'config' => array<string,mixed> ]`.
	 * Destination ids and provider types are restricted to key-safe characters;
	 * every nested scalar is run through sanitize_text_field so no unsanitized
	 * request data can reach the options table. Non-string scalars (bools, ints)
	 * keep their type; URL endpoints are normalized with esc_url_raw.
	 *
	 * @param array<string,mixed> $providers Raw storage_providers from the request.
	 * @return array<string,array<string,mixed>> Sanitized map.
	 */
	private function sanitize_storage_providers( array $providers ): array {
		$clean = [];

		foreach ( $providers as $dest_id => $entry ) {
			if ( ! \is_array( $entry ) ) {
				continue;
			}

			$key = \sanitize_key( (string) $dest_id );
			if ( '' === $key ) {
				continue;
			}

			$out = [];

			if ( isset( $entry['type'] ) ) {
				$out['type'] = \sanitize_key( (string) $entry['type'] );
			}
			if ( \array_key_exists( 'enabled', $entry ) ) {
				$out['enabled'] = (bool) $entry['enabled'];
			}
			if ( isset( $entry['label'] ) ) {
				$out['label'] = \sanitize_text_field( (string) $entry['label'] );
			}
			if ( isset( $entry['remote_path'] ) ) {
				$out['remote_path'] = \sanitize_text_field( (string) $entry['remote_path'] );
			}
			if ( isset( $entry['config'] ) && \is_array( $entry['config'] ) ) {
				$out['config'] = $this->sanitize_storage_config_values( $entry['config'] );
			}

			// Carry forward any other scalar metadata, sanitized.
			foreach ( $entry as $entry_key => $entry_value ) {
				$entry_key = \sanitize_key( (string) $entry_key );
				if ( '' === $entry_key || isset( $out[ $entry_key ] ) ) {
					continue;
				}
				if ( \is_scalar( $entry_value ) ) {
					$out[ $entry_key ] = \is_bool( $entry_value )
						? $entry_value
						: \sanitize_text_field( (string) $entry_value );
				}
			}

			$clean[ $key ] = $out;
		}

		return $clean;
	}

	/**
	 * Recursively sanitize a provider config sub-array.
	 *
	 * Strings are run through sanitize_text_field (esc_url_raw for endpoint URLs);
	 * booleans and integers keep their type; ports are cast with absint. Encrypted
	 * credential blobs are base64 text and pass through sanitize_text_field unchanged.
	 *
	 * @param array<string,mixed> $config Raw provider config.
	 * @return array<string,mixed> Sanitized config.
	 */
	private function sanitize_storage_config_values( array $config ): array {
		$clean = [];

		foreach ( $config as $field => $value ) {
			$field = \sanitize_key( (string) $field );
			if ( '' === $field ) {
				continue;
			}

			if ( \is_array( $value ) ) {
				$clean[ $field ] = $this->sanitize_storage_config_values( $value );
				continue;
			}
			if ( \is_bool( $value ) ) {
				$clean[ $field ] = $value;
				continue;
			}
			if ( 'port' === $field ) {
				$clean[ $field ] = \absint( $value );
				continue;
			}
			if ( 'endpoint' === $field ) {
				$clean[ $field ] = \esc_url_raw( (string) $value );
				continue;
			}
			$clean[ $field ] = \sanitize_text_field( (string) $value );
		}

		return $clean;
	}

	/**
	 *
	 * Entries missing a `name` or `url` are dropped rather than erroring the whole
	 * save, matching sanitize_storage_providers()'s lenient-per-entry approach. `url`
	 * accepts HTTP. `id` is auto-generated for new entries (no `id` supplied).
	 *
	 * `secret` is encrypted at rest with the same site key used for storage provider
	 * credentials, so a plaintext signing secret never lands in a DB export dump of
	 * `wp_options` (#910 item 5) -- resubmitting an entry unchanged (its `secret`
	 * already ciphertext) is detected via a successful decrypt and left as-is rather
	 * than being encrypted a second time.
	 *
	 * @param mixed $raw Raw `webhooks` input (expected array<int,array<string,mixed>>).
	 * @return array<int,array<string,mixed>> Sanitized webhook entries.
	 */
	private function sanitize_webhooks( $raw ): array {
		if ( ! \is_array( $raw ) ) {
			return [];
		}

		$valid_events = [ 'phase_transition', 'backup_success', 'backup_failure', 'site_rescued', 'all' ];
		$security     = new \BackupRidge\Utils\Security();
		$clean        = [];

		foreach ( $raw as $entry ) {
			if ( ! \is_array( $entry ) ) {
				continue;
			}

			$name = isset( $entry['name'] ) ? \sanitize_text_field( (string) $entry['name'] ) : '';
			$url  = isset( $entry['url'] ) ? \esc_url_raw( (string) $entry['url'], [ 'https' ] ) : '';
			if ( '' === $name || '' === $url ) {
				continue;
			}

			$id = isset( $entry['id'] ) ? \sanitize_text_field( (string) $entry['id'] ) : '';
			if ( '' === $id ) {
				$id = 'wh_' . \wp_generate_uuid4();
			}

			$events = [];
			if ( isset( $entry['events'] ) && \is_array( $entry['events'] ) ) {
				foreach ( $entry['events'] as $event ) {
					$event = \sanitize_key( (string) $event );
					if ( \in_array( $event, $valid_events, true ) && ! \in_array( $event, $events, true ) ) {
						$events[] = $event;
					}
				}
			}
			if ( [] === $events ) {
				$events = [ 'all' ];
			}

			$headers = [];
			if ( isset( $entry['headers'] ) && \is_array( $entry['headers'] ) ) {
				foreach ( $entry['headers'] as $header_name => $header_value ) {
					$header_name = \sanitize_text_field( (string) $header_name );
					if ( '' === $header_name || ! \is_scalar( $header_value ) ) {
						continue;
					}
					$headers[ $header_name ] = \sanitize_text_field( (string) $header_value );
				}
			}

			$template = null;
			if ( isset( $entry['template'] ) && \is_string( $entry['template'] ) && '' !== \trim( $entry['template'] ) ) {
				$template = $entry['template'];
			}

			$secret = '';
			if ( isset( $entry['secret'] ) && \is_scalar( $entry['secret'] ) && '' !== (string) $entry['secret'] ) {
				$raw_secret = (string) $entry['secret'];
				$secret     = ( false !== $security->decrypt( $raw_secret ) ) ? $raw_secret : $security->encrypt( $raw_secret );
			}

			$clean[] = [
				'id'       => $id,
				'name'     => $name,
				'url'      => $url,
				'events'   => $events,
				'enabled'  => ! empty( $entry['enabled'] ),
				'template' => $template,
				'headers'  => $headers,
				'secret'   => $secret,
			];
		}

		return $clean;
	}

	/**
	 * Sanitize the retention_gfs nested array: cast to int, clamp to bounds, strip
	 * unknown keys, and fill any missing key from defaults.
	 *
	 * Public (not just used by validate()) so the retention preview AJAX action
	 * (#414, {@see \BackupRidge\Admin\SettingsAjaxHandler::handle_retention_preview()})
	 * can sanitize unsaved candidate form values with the exact same bounds that
	 * would apply on save, so a preview never shows numbers that save() would then
	 * silently clamp to something different.
	 *
	 * @since 1.35.0 Visibility widened from private for #414.
	 *
	 * @param mixed $raw Raw retention_gfs value from input (expected array<string,mixed>).
	 * @return array<string,int> Sanitized retention_gfs map (last/daily/weekly/monthly/yearly).
	 */
	public static function sanitize_retention_gfs( $raw ): array {
		$defaults_gfs = self::get_defaults()['retention_gfs'];

		if ( ! \is_array( $raw ) ) {
			return $defaults_gfs;
		}

		// Keys not listed in RETENTION_GFS_BOUNDS are stripped from the sanitized output.
		$clean = [];
		foreach ( self::RETENTION_GFS_BOUNDS as $key => $range ) {
			[ $min, $max ] = $range;
			$value         = \array_key_exists( $key, $raw ) ? (int) $raw[ $key ] : (int) $defaults_gfs[ $key ];
			$clean[ $key ] = \max( $min, \min( $max, $value ) );
		}

		return $clean;
	}

	/**
	 *
	 * (e.g. a lapsed license): a persisted `retention_mode = 'gfs'` is never silently replaced
	 * with a guessed count -- that would be an unannounced policy change that can delete
	 * archives GFS was keeping (plugin#1380 finding #1). Instead this fails closed to
	 * `mode: 'gfs_inactive'` with an all-zero spec, which {@see \BackupRidge\Retention\RetentionPolicy}
	 * already treats as "keep everything" (its no-policy safety net), until the user explicitly
	 * picks a count (plugin#1388). Pro build with the gate enabled and retention_mode = 'gfs':
	 * returns the stored GFS spec as before.
	 *
	 * through to the `gfs_inactive` return below, matching "a build that cannot enforce GFS
	 *
	 * @since 1.40.0 Accepts an optional `$settings` override so callers can resolve the policy a
	 *                candidate settings array (not yet, or never, persisted) would produce -- e.g.
	 *                comparing the previous and about-to-be-saved policy at save time (#1090).
	 * @since 1.44.3 Fails closed to `gfs_inactive` (keep everything) instead of silently
	 *                substituting count mode when GFS cannot be enforced (plugin#1388).
	 *
	 * @param array<string, mixed>|null $settings Optional settings to resolve against instead of the
	 *                                             currently-persisted option. Defaults to null (current).
	 * @return array{mode: string, retention_count?: int, retention_gfs?: array<string,int>} Effective retention policy.
	 */
	public static function get_effective_retention_policy( ?array $settings = null ): array {
		$settings = $settings ?? ( new self() )->get_all();
		$defaults = self::get_defaults();

		$mode  = isset( $settings['retention_mode'] ) ? (string) $settings['retention_mode'] : $defaults['retention_mode'];
		$count = isset( $settings['retention_count'] ) ? (int) $settings['retention_count'] : (int) $defaults['retention_count'];

		// persisted 'gfs' mode resolves to "keep everything", never to a guessed count.
		$gfs_inactive_policy = [
			'mode'          => 'gfs_inactive',
			'retention_gfs' => [
				'last'    => 0,
				'daily'   => 0,
				'weekly'  => 0,
				'monthly' => 0,
				'yearly'  => 0,
			],
		];


		if ( 'gfs' === $mode ) {
			return $gfs_inactive_policy;
		}

		return [
			'mode'            => 'count',
			'retention_count' => $count,
		];
	}

	/**
	 * Resolve the effective retention policy as a {@see \BackupRidge\Retention\RetentionPolicy}
	 * spec, folding count mode into the GFS spec shape (`{last: N, daily: 0, weekly: 0,
	 * monthly: 0, yearly: 0}`). This is what lets both retention call sites
	 * ({@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} and
	 * {@see \BackupRidge\Storage\StorageManager::enforce_retention()}) drive the evaluator
	 * through one code path with no `if ( gfs )` branch (#413).
	 *
	 * @since 1.30.0
	 * @since 1.40.0 Accepts an optional `$settings` override, forwarded to
	 *               {@see get_effective_retention_policy()} (#1090).
	 * @since 1.44.3 Also folds the `gfs_inactive` mode's all-zero spec through unchanged --
	 *               {@see \BackupRidge\Retention\RetentionPolicy} already treats an all-zero
	 *               spec as "keep everything" (plugin#1388).
	 *
	 * @param array<string, mixed>|null $settings Optional settings to resolve against instead of the
	 *                                             currently-persisted option. Defaults to null (current).
	 * @return array{last:int,daily:int,weekly:int,monthly:int,yearly:int} Retention spec.
	 */
	public static function get_effective_retention_spec( ?array $settings = null ): array {
		$policy = self::get_effective_retention_policy( $settings );

		if ( isset( $policy['retention_gfs'] ) ) {
			return $policy['retention_gfs'];
		}

		return [
			'last'    => (int) ( $policy['retention_count'] ?? 3 ),
			'daily'   => 0,
			'weekly'  => 0,
			'monthly' => 0,
			'yearly'  => 0,
		];
	}
}
