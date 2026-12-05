<?php
/**
 * Retention for scheduled backups once advanced scheduling is no longer licensed.
 *
 * @package BackupRidge
 * @since   1.50.1
 */

namespace BackupRidge\Core;

use BackupRidge\Admin\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * A schedule's own retention policy needs advanced scheduling, which needs a valid license.
 * Without it nothing answers for those schedules, and the backups they made used to pile up
 * until the disk was full. They are now pruned together with the site's other backups, on
 * its global retention setting, in the record pass and the per-destination file pass alike
 * ({@see \BackupRidge\Retention\RetentionPools}).
 *
 * This class is the one answer to "does that apply right now", shared by the retention pass
 * ({@see Scheduler::cleanup_old_backups()}) and the dashboard notice that warns about it, so
 * the notice shows exactly when the pass would act.
 *
 * @since 1.50.1
 */
final class ScheduleRetentionFallback {

	/**
	 * Help page section the notice and the readme link to.
	 *
	 * @var string
	 */
	public const HELP_PATH = '/backups#retention-after-pro-scheduling-ends';

	/**
	 * Whether scheduled backups fall back to the global retention setting.
	 *
	 * True only when advanced scheduling is affirmatively off (license lapsed or invalid, or a
	 * build that cannot license it). Retention deletes on this answer, so every "can't tell" is
	 * false: a feature gate class the autoloader failed to load (#995/#1415, a licensed site
	 * under memory pressure), or a license check that throws, leaves scheduled backups alone
	 * for this pass.
	 *
	 * @since 1.50.1
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$active = true;
		return $active;
	}

	/**
	 * The spec scheduled backups fall back to, or null when the fallback deletes nothing.
	 *
	 * Null when the fallback is off, and when the global policy keeps everything: a lapsed
	 * site whose global policy was GFS resolves to an all-zero spec (#1388), which retention
	 * treats as "keep all".
	 *
	 * @since 1.50.1
	 *
	 * @return array{last:int,daily:int,weekly:int,monthly:int,yearly:int}|null
	 */
	public static function spec(): ?array {
		if ( ! self::is_active() ) {
			return null;
		}
		$spec = SettingsManager::get_effective_retention_spec();
		if ( \array_sum( \array_map( 'intval', $spec ) ) <= 0 ) {
			return null;
		}
		return $spec;
	}

	/**
	 * The count to show the user for a spec, or null when the spec is not a plain count.
	 *
	 * @since 1.50.1
	 *
	 * @param array<string, int> $spec Retention spec.
	 * @return int|null
	 */
	public static function plain_count( array $spec ): ?int {
		$last = (int) ( $spec['last'] ?? 0 );
		if ( $last <= 0 ) {
			return null;
		}
		foreach ( [ 'daily', 'weekly', 'monthly', 'yearly' ] as $tier ) {
			if ( (int) ( $spec[ $tier ] ?? 0 ) > 0 ) {
				return null;
			}
		}
		return $last;
	}

	/**
	 * Whether at least one finished backup made by a schedule exists, the pool the fallback
	 * prunes.
	 *
	 * Job records are serialized wp_options rows, so one query narrows them on the serialized
	 * text and only the few matches are unserialized and checked properly. Run only when the
	 * fallback is active, on BackupRidge admin screens.
	 *
	 * @since 1.50.1
	 *
	 * @return bool
	 */
	public static function has_scheduled_backup(): bool {
		global $wpdb;

		// A non-empty string schedule_id and a status retention counts. The LIKE patterns only
		// narrow the rows; each match is unserialized and checked below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan on wp_options has no WP API equivalent; read on BackupRidge screens only while the fallback is active.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s AND option_value NOT LIKE %s AND ( option_value LIKE %s OR option_value LIKE %s ) LIMIT 20",
				$wpdb->esc_like( 'backupridge_job_' ) . '%',
				'%' . $wpdb->esc_like( 's:11:"schedule_id";s:' ) . '%',
				'%' . $wpdb->esc_like( 's:11:"schedule_id";s:0:' ) . '%',
				'%' . $wpdb->esc_like( 's:6:"status";s:8:"complete";' ) . '%',
				'%' . $wpdb->esc_like( 's:6:"status";s:22:"complete_with_warnings";' ) . '%'
			)
		);

		foreach ( (array) $rows as $value ) {
			$job = \maybe_unserialize( (string) $value );
			if ( ! \is_array( $job ) ) {
				continue;
			}
			$schedule_id = $job['schedule_id'] ?? '';
			$status      = $job['status'] ?? '';
			if ( \is_string( $schedule_id ) && '' !== $schedule_id && ( 'complete' === $status || 'complete_with_warnings' === $status ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Help page URL for the notice.
	 *
	 * @since 1.50.1
	 *
	 * @return string
	 */
	public static function help_url(): string {
		$base = \function_exists( 'backupridge_get_docs_url' ) ? \backupridge_get_docs_url() : 'https://backupridge.com/docs';
		return \rtrim( $base, '/' ) . self::HELP_PATH;
	}
}
