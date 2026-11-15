<?php
/**
 * Shared wp_options row exclusion list for database exports
 *
 * @package BackupRidge
 */

namespace BackupRidge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for which wp_options rows must never be embedded in a
 * database export, so both the PHP exporter and the mysqldump exporter stay in
 * sync (see #296: a mysqldump-only exclusion drift let live job/status rows
 * survive into backups and resurrect the source job on restore).
 */
final class OptionsRowExclusion {

	/**
	 * Option_name LIKE patterns (SQL wildcards included) to exclude.
	 *
	 * @var array<int, string>
	 */
	private const LIKE_PATTERNS = [
		'backupridge_status_%',
		'backupridge_job_%',
		'backupridge_restore_status_%',
		// Transients store both the value (`_transient_...`) and its expiry
		// (`_transient_timeout_...`) as separate options rows; the leading `%`
		// after `_transient_` catches both.
		'_transient_%backupridge_dl_%',
		'_transient_%backupridge_loopback_challenge',
	];

	/**
	 * Exact option_name values to exclude.
	 *
	 * @var array<int, string>
	 */
	private const EXACT_NAMES = [
		'backupridge_encryption_key',
		'backupridge_archive_encryption_key',
		'backupridge_migration_key',
		'backupridge_migration_key_expires',
		'backupridge_migration_key_burned_hash',
		'backupridge_migration_key_burned_expires',
		'backupridge_cron_trigger_key',
	];

	/**
	 * Build a SQL WHERE-clause condition (no leading "WHERE") excluding the rows above.
	 *
	 * Safe to inline directly: all values are hardcoded constants, not user input.
	 *
	 * @param string $column Column name to filter on (default: option_name).
	 * @return string
	 */
	public static function build_sql_condition( string $column = 'option_name' ): string {
		$parts = [];
		foreach ( self::LIKE_PATTERNS as $pattern ) {
			$parts[] = "{$column} NOT LIKE '{$pattern}'";
		}
		foreach ( self::EXACT_NAMES as $name ) {
			$parts[] = "{$column} != '{$name}'";
		}
		return implode( ' AND ', $parts );
	}
}
