<?php
/**
 * Pre-restore safety operations (REST-F-003).
 *
 * Creates a pre-restore snapshot of the current database and logs WordPress
 * version, plugin list, and theme at the time of restore.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

use BackupRidge\Database\DatabaseBackup;

/**
 * Pre-restore safety helper.
 *
 *
 * @since 1.0.0
 */
class PreRestoreSafety {

	/**
	 * Create a pre-restore snapshot of the current database.
	 *
	 * Exports the current database to a timestamped SQL file under plugin base dir.
	 * Uses a dedicated export job id so the backup job's checkpoints and resumption
	 * state are not reused (avoids "Maximum resumption attempts exceeded" when
	 * the backup had previously hit the resumption limit).
	 *
	 * @since 1.0.0
	 *
	 * @param DatabaseBackup $db_backup Database backup instance (for export).
	 * @param string         $job_id    Job ID (restore context; used only for logging).
	 * @param string         $backupridge_dir   Plugin base directory (e.g. wp-content/backupridge).
	 * @param callable|null  $heartbeat Optional callback from the PHP exporter while it runs.
	 * @return string Path to the created snapshot file.
	 * @throws \RuntimeException If export fails.
	 */
	public static function create_pre_restore_snapshot( DatabaseBackup $db_backup, string $job_id, string $backupridge_dir, ?callable $heartbeat = null ): string {
		$timestamp = gmdate( 'Y-m-d-H-i-s' );
		$path      = $backupridge_dir . '/pre-restore-' . $timestamp . '.sql';
		$export_id = 'backupridge-pre-restore-' . $job_id . '-' . $timestamp;
		$check     = null;
		if ( null !== $heartbeat ) {
			$check = static function () use ( $heartbeat ): bool {
				$heartbeat();
				return false;
			};
		}
		return $db_backup->export( $export_id, $path, [], $check );
	}

	/**
	 * Log WordPress version, plugin list, and theme at time of restore.
	 *
	 * Writes a JSON file under plugin base dir for audit/recovery reference.
	 *
	 * @since 1.0.0
	 *
	 * @param string $backupridge_dir Plugin base directory.
	 * @return string Path to the created log file.
	 */
	public static function log_restore_context( string $backupridge_dir ): string {
		$timestamp = gmdate( 'Y-m-d-H-i-s' );
		$path      = $backupridge_dir . '/restore-log-' . $timestamp . '.json';

		$data = [
			'wp_version'     => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : '',
			'active_plugins' => function_exists( 'get_option' ) ? get_option( 'active_plugins', [] ) : [],
			'template'       => function_exists( 'get_option' ) ? get_option( 'template', '' ) : '',
			'stylesheet'     => function_exists( 'get_option' ) ? get_option( 'stylesheet', '' ) : '',
			'restore_time'   => $timestamp,
		];

		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local log file for restore audit.
		file_put_contents( $path, false !== $json ? $json : '{}' );
		return $path;
	}
}
