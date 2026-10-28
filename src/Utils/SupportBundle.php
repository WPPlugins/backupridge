<?php
/**
 * Support Bundle assembler
 *
 * Concatenates host environment, host capabilities, cron diagnostics, and a
 * redacted settings report into a single plain-text document a user can copy
 * or download and attach to a support ticket.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles the one-click Support Bundle diagnostics report.
 *
 * @since 1.0.0
 */
class SupportBundle {

	/**
	 * Settings keys safe to include verbatim (operational tuning, no credentials/PII).
	 *
	 * Explicit allowlist rather than a blacklist: a new setting added to SettingsManager
	 * is excluded from the bundle by default until deliberately added here.
	 *
	 * @var array<int, string>
	 */
	private const SETTINGS_ALLOWLIST = [
		'schedule_enabled',
		'schedule_frequency',
		'schedule_timing_mode',
		'schedule_backup_type',
		'components',
		'archive_max_size_mb',
		'compression_level',
		'db_method',
		'db_chunk_size',
		'db_insert_buffer_kb',
		'resume_interval_initial',
		'resume_interval_min',
		'resume_interval_max',
		'resume_max_attempts',
		'file_batch_size',
		'backup_intensity',
		'resumption_slice_seconds',
		'overlap_detection_window',
		'stale_job_threshold',
		'max_concurrent_backups',
		'upload_chunk_size_mb',
		'upload_max_retries',
		'upload_retry_delay',
		'provider_upload_max_retries',
		'provider_upload_retry_delay',
		'provider_upload_max_rounds',
		'upload_delete_local',
		'retention_count',
		'log_retention_days',
		'email_on_success',
		'email_on_scheduled_success',
		'email_on_failure',
		'webhook_enabled',
		'webhook_format',
		'webhook_on_success',
		'webhook_on_failure',
		'delete_data_on_uninstall',
		'delete_remote_backups_on_uninstall',
		'incremental_enabled',
		'incremental_max_generations',
		'encrypt_archive',
		'download_rate_limit_kbs',
		'filename_prefix',
		'filename_template',
		'migration_key_ttl_hours',
		'migration_chunk_size_mb',
		'migration_require_https',
		'migration_pre_snapshot_enabled',
		'migration_max_history_entries',
		'migration_staging_disable_cron',
		'migration_staging_disable_email',
		'performance_preset',
	];

	/**
	 * Settings keys that may hold secrets or PII. Never emitted verbatim --
	 * only a "set / not set" presence marker is shown.
	 *
	 * @var array<int, string>
	 */
	private const REDACTED_PRESENCE_KEYS = [
		'notification_email',
		'webhook_url',
	];

	/**
	 * Generate the full Support Bundle as plain text.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings          Current plugin settings (SettingsManager::get_all()).
	 * @param array<string, mixed> $host_snapshot     Host environment snapshot (HostEnvironmentSnapshot::capture()).
	 * @param array<string, mixed> $host_capabilities Host capabilities (HostCapabilityDetector::detect()).
	 * @param array<string, mixed> $cron_diagnostics  Cron diagnostics (Scheduler::test_cron()), or empty if unavailable.
	 * @param array<string, mixed> $effective_limits  Tuning knobs narrowed below their configured value on the
	 *                                                 most recently completed job, keyed by knob name (#640), or
	 *                                                 empty if no job has completed yet or none were narrowed.
	 * @return string Plain-text support bundle.
	 */
	public static function generate(
		array $settings,
		array $host_snapshot,
		array $host_capabilities,
		array $cron_diagnostics = [],
		array $effective_limits = []
	): string {
		$lines = [];

		$lines[] = '=== BackupRidge Support Bundle ===';
		$lines[] = 'Generated: ' . \gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$lines[] = 'Plugin version: ' . self::get_plugin_version();
		if ( \backupridge_is_prerelease_build() ) {
			$lines[] = 'Build channel: PRE-RELEASE (not a public release)';
		}
		$lines[] = 'Edition: ' . self::get_edition();
		$lines[] = '';

		$lines[] = '--- Host Environment ---';
		$lines[] = (string) \wp_json_encode( $host_snapshot, \JSON_PRETTY_PRINT );
		$lines[] = '';

		$lines[] = '--- Host Capabilities ---';
		$lines[] = (string) \wp_json_encode( $host_capabilities, \JSON_PRETTY_PRINT );
		$lines[] = '';

		$lines[] = '--- WP-Cron Diagnostics ---';
		$lines[] = ! empty( $cron_diagnostics )
			? (string) \wp_json_encode( $cron_diagnostics, \JSON_PRETTY_PRINT )
			: \__( 'Unavailable.', 'backupridge' );
		$lines[] = '';

		$lines[] = '--- Settings (redacted) ---';
		$lines[] = (string) \wp_json_encode( self::redact_settings( $settings ), \JSON_PRETTY_PRINT );
		$lines[] = '';

		$lines[] = '--- Effective Limits (most recently completed backup) ---';
		$lines[] = ! empty( $effective_limits )
			? (string) \wp_json_encode( $effective_limits, \JSON_PRETTY_PRINT )
			: \__( 'No tuning knobs were narrowed below their configured value on the most recently completed backup.', 'backupridge' );
		$lines[] = '';

		return \implode( "\n", $lines );
	}

	/**
	 * Build a redacted settings report: allowlisted keys verbatim, known
	 * credential/PII keys as a presence marker, storage provider credentials
	 * never included.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return array<string, mixed> Redacted settings report.
	 */
	public static function redact_settings( array $settings ): array {
		$report = [];

		foreach ( self::SETTINGS_ALLOWLIST as $key ) {
			if ( \array_key_exists( $key, $settings ) ) {
				$report[ $key ] = $settings[ $key ];
			}
		}

		foreach ( self::REDACTED_PRESENCE_KEYS as $key ) {
			$report[ $key ] = empty( $settings[ $key ] )
				? \__( '(not set)', 'backupridge' )
				: \__( '(set, redacted)', 'backupridge' );
		}

		$report['storage_providers'] = self::redact_storage_providers( $settings['storage_providers'] ?? [] );

		return $report;
	}

	/**
	 * Report configured storage providers by type/status only -- never their
	 * (encrypted) credential config.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $providers Raw storage_providers setting.
	 * @return array<int, array<string, mixed>> Redacted provider summaries.
	 */
	private static function redact_storage_providers( array $providers ): array {
		$summaries = [];
		foreach ( $providers as $provider ) {
			if ( ! \is_array( $provider ) ) {
				continue;
			}
			$summaries[] = [
				'type'    => $provider['type'] ?? '',
				'enabled' => ! empty( $provider['enabled'] ),
				'status'  => $provider['status'] ?? '',
			];
		}
		return $summaries;
	}

	/**
	 * Get the running plugin version.
	 *
	 * @since 1.0.0
	 *
	 * @return string Plugin version, or 'unknown'.
	 */
	private static function get_plugin_version(): string {
		return \defined( 'BACKUPRIDGE_VERSION' ) ? \BACKUPRIDGE_VERSION : 'unknown';
	}

	/**
	 *
	 * @since 1.0.0
	 *
	 * @return string Edition label.
	 */
	private static function get_edition(): string {
		$edition = \__( 'Free', 'backupridge' );
		return $edition;
	}
}
