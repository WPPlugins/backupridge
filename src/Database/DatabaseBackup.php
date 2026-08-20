<?php
/**
 * Database backup orchestrator
 *
 *
 * @package BackupRidge
 */

namespace BackupRidge\Database;

use BackupRidge\Progress\StatusManager;

defined( 'ABSPATH' ) || exit;

/**
 * Database backup orchestrator class
 */
class DatabaseBackup {

	/**
	 * Mysqldump handler
	 *
	 * @var MysqldumpHandler
	 */
	private $mysqldump;

	/**
	 * PHP export handler
	 *
	 * @var PhpExportHandler
	 */
	private $php_export;

	/**
	 * Status manager
	 *
	 * @var StatusManager
	 */
	private $status;

	/**
	 * Optional settings getter (for testing). When null, uses get_option('backupridge_settings').
	 *
	 * @var callable|null
	 */
	private $get_settings;

	/**
	 * Constructor
	 *
	 * @param MysqldumpHandler $mysqldump    Mysqldump handler.
	 * @param PhpExportHandler $php_export   PHP export handler.
	 * @param StatusManager    $status       Status manager.
	 * @param callable|null    $get_settings Optional. Callable(): array for settings.
	 */
	public function __construct(
		MysqldumpHandler $mysqldump,
		PhpExportHandler $php_export,
		StatusManager $status,
		?callable $get_settings = null
	) {
		$this->mysqldump    = $mysqldump;
		$this->php_export   = $php_export;
		$this->status       = $status;
		$this->get_settings = $get_settings;
	}

	/**
	 * Export database to SQL file
	 *
	 * Uses db_method setting: auto (try mysqldump then PHP), mysqldump only, or php only.
	 * When $settings is non-empty (e.g. job settings_snapshot), it overrides global settings for this export.
	 *
	 * @param string               $job_id      Job ID (for checkpoints / resumption).
	 * @param string               $output_file Absolute path to output SQL file.
	 * @param array<string, mixed> $settings    Optional. Override settings (e.g. job settings_snapshot). When non-empty, used for db_method, db_table_exclusions, etc.
	 * @param callable|null        $abort_check Optional. Callable(): bool; when true, PHP export aborts and throws BackupAbortedException.
	 * @return string Path to the completed SQL file.
	 * @throws \RuntimeException When db_method is mysqldump, mysqldump export is licensed, and mysqldump fails.
	 */
	public function export( string $job_id, string $output_file, array $settings = [], ?callable $abort_check = null ): string {
		$resolved = ! empty( $settings ) ? array_merge( $this->get_default_db_settings(), $settings ) : $this->get_settings();
		$method   = $resolved['db_method'] ?? 'auto';

		$this->status->set_phase( 'db' );

		// regardless of a stale db_method setting from a previous Pro trial or downgrade.
		$mysqldump_allowed = false;

		if ( $mysqldump_allowed && ( 'mysqldump' === $method || 'auto' === $method ) ) {
			if ( $this->mysqldump->is_available() ) {
				$this->status->log( $job_id, 'info', 'Using mysqldump for database export' );
				$result = $this->mysqldump->export( $output_file );
				if ( $result ) {
					// Phase completion is owned exclusively by BackupEngine's phase loop
					// (#1065) -- calling complete_phase() here as well double-counted 'db'
					// in completed_phases, inflating the overall-progress weight sum.
					$this->reset_wpdb_connection_after_export();
					return $output_file;
				}
				$this->status->log( $job_id, 'warning', 'mysqldump export failed, falling back to PHP export' );
			} else {
				$this->status->log( $job_id, 'info', 'mysqldump not available, using PHP export' );
			}
			if ( 'mysqldump' === $method ) {
				throw new \RuntimeException( 'mysqldump export failed and no fallback is configured.' );
			}
		} else {
			$this->status->log( $job_id, 'info', 'Using PHP export for database export' );
		}

		$path = $this->php_export->export( $job_id, $output_file, $abort_check );
		// Phase completion is owned exclusively by BackupEngine's phase loop (#1065).
		$this->reset_wpdb_connection_after_export();
		return $path;
	}

	/**
	 * Reconnect wpdb after export so later queries are not affected by mysqli state from export.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function reset_wpdb_connection_after_export(): void {
		global $wpdb;

		if ( isset( $wpdb ) && \is_object( $wpdb ) && \method_exists( $wpdb, 'check_connection' ) ) {
			$wpdb->check_connection( false );
		}
	}

	/**
	 * Default DB settings keys (used when merging provided settings).
	 *
	 * @return array<string, mixed>
	 */
	private function get_default_db_settings(): array {
		return [
			'db_method'           => 'auto',
			'db_chunk_size'       => 10000,
			'db_insert_buffer_kb' => 50,
			'db_table_exclusions' => [],
		];
	}

	/**
	 * Get current settings (from option or injected getter)
	 *
	 * @return array<string, mixed>
	 */
	private function get_settings(): array {
		$callable = $this->get_settings;
		if ( null !== $callable ) {
			return ( $callable )();
		}
		$saved = get_option( 'backupridge_settings', [] );
		return array_merge( $this->get_default_db_settings(), is_array( $saved ) ? $saved : [] );
	}
}
