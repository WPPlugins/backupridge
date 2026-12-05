<?php
/**
 * The retention pools a site's backups are pruned in.
 *
 * @package BackupRidge
 * @since   1.50.1
 */

namespace BackupRidge\Retention;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Core\ScheduleRetentionFallback;

defined( 'ABSPATH' ) || exit;

/**
 * Backups are pruned in pools, each on its own retention spec: one pool for the backups
 * without a schedule (manual backups and the main schedule), and one pool per advanced
 * schedule. The record pass ({@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}) and
 * the file pass on every destination ({@see \BackupRidge\Storage\StorageManager::enforce_retention()})
 * both build their pools here, so they keep and delete the same backups (#1567, #1568).
 *
 * @since 1.50.1
 */
final class RetentionPools {

	/**
	 * Scope of the pool of backups without a schedule.
	 *
	 * @var string
	 */
	public const UNSCHEDULED = '';

	/**
	 * Job types that never count toward or against retention: imported backups (#429),
	 * pre-update snapshots (#780) and pre-migration restore points (#323) have their own rules.
	 *
	 * @var array<int, string>
	 */
	private const EXCLUDED_TYPES = [ 'import', 'pre_update', 'pre_migration' ];

	/**
	 * Whether a job finished in a state retention counts (complete, or complete with warnings).
	 *
	 * A run that ended `complete_with_warnings` (for example one destination on the schedule
	 * failed) still holds a good local backup and counts toward retention exactly like a
	 * `complete` one (#1558).
	 *
	 * @param array<string, mixed> $job Job row.
	 * @return bool
	 */
	public static function is_countable( array $job ): bool {
		$status = $job['status'] ?? '';
		return 'complete' === $status || 'complete_with_warnings' === $status;
	}

	/**
	 * Resolve the spec of every pool the jobs fall into.
	 *
	 * Asks about every schedule found on completed jobs. A schedule answered with a spec keeps
	 * its own pool. When nobody answers for a schedule and advanced scheduling is affirmatively
	 * off, its jobs join the pool without a schedule, on the global spec (#1569). Otherwise the
	 * schedule's jobs are left alone this pass.
	 *
	 * @param array<int, array<string, mixed>> $jobs Job rows.
	 * @return array{
	 *     unscheduled: array{last:int,daily:int,weekly:int,monthly:int,yearly:int},
	 *     schedules: array<string, array{last:int,daily:int,weekly:int,monthly:int,yearly:int}>,
	 *     merged: array<int, string>,
	 *     fallback_spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}|null,
	 *     errors: array<string, string>
	 * }
	 */
	public static function resolve( array $jobs ): array {
		$schedules  = [];
		$unanswered = [];
		$errors     = [];
		foreach ( self::schedule_ids_with_completed_jobs( $jobs ) as $schedule_id ) {
			// One schedule's failing spec lookup must not stop the others from being pruned.
			try {
				/**
				 * Filters the retention spec for one schedule's job pool.
				 *
				 * global effective policy when the schedule no longer exists. Return null to
				 * leave the pool alone this pass, unless advanced scheduling is off, when the
				 * schedule's jobs join the global pool.
				 *
				 * @since 1.49.2
				 *
				 * @param array<string, int>|null $spec        Retention spec (see RetentionPolicy), or null.
				 * @param string                  $schedule_id Schedule ID found on completed jobs.
				 */
				$spec = \apply_filters( 'backupridge_schedule_retention_spec', null, $schedule_id );
				if ( \is_array( $spec ) ) {
					$schedules[ $schedule_id ] = self::normalize_spec( $spec );
				} else {
					$unanswered[] = $schedule_id;
				}
			} catch ( \Throwable $e ) {
				$errors[ $schedule_id ] = $e->getMessage();
			}
		}

		// Resolved only when needed, so a site where every schedule is answered never pays for
		// the license check. A license check that fails reads as "not off" inside spec(), so
		// the jobs stay put.
		$merged        = [];
		$fallback_spec = null;
		if ( [] !== $unanswered ) {
			$spec = ScheduleRetentionFallback::spec();
			if ( null !== $spec ) {
				$merged        = $unanswered;
				$fallback_spec = self::normalize_spec( $spec );
			}
		}

		return [
			'unscheduled'   => self::normalize_spec( SettingsManager::get_effective_retention_spec() ),
			'schedules'     => $schedules,
			'merged'        => $merged,
			'fallback_spec' => $fallback_spec,
			'errors'        => $errors,
		];
	}

	/**
	 * The pool a job is pruned in.
	 *
	 * @param array<string, mixed> $job    Job row.
	 * @param array<string, bool>  $merged Schedule id => true for schedules whose jobs joined
	 *                                     the pool without a schedule.
	 * @return string|null {@see UNSCHEDULED}, a schedule id, or null when retention never
	 *                     touches the job (not complete, or an excluded type).
	 */
	public static function scope_of( array $job, array $merged = [] ): ?string {
		if ( ! self::is_countable( $job ) ) {
			return null;
		}
		$schedule_id = $job['schedule_id'] ?? null;
		if ( \is_string( $schedule_id ) && '' !== $schedule_id && ! isset( $merged[ $schedule_id ] ) ) {
			return $schedule_id;
		}
		if ( null !== $schedule_id && ! \is_string( $schedule_id ) ) {
			return null;
		}
		if ( \in_array( $job['type'] ?? '', self::EXCLUDED_TYPES, true ) ) {
			return null;
		}
		return self::UNSCHEDULED;
	}

	/**
	 * Whether a spec keeps anything. An all-zero spec would keep nothing; its pool is left
	 * alone (RetentionPolicy fails closed the same way).
	 *
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $spec Retention spec.
	 * @return bool
	 */
	public static function has_policy( array $spec ): bool {
		return 0 < ( $spec['last'] + $spec['daily'] + $spec['weekly'] + $spec['monthly'] + $spec['yearly'] );
	}

	/**
	 * How the job log names a pool.
	 *
	 * @param string $scope     {@see UNSCHEDULED} or a schedule id.
	 * @param bool   $with_merged Whether scheduled backups joined the pool without a schedule.
	 * @return string
	 */
	public static function describe( string $scope, bool $with_merged = false ): string {
		if ( self::UNSCHEDULED !== $scope ) {
			return 'schedule ' . $scope;
		}
		return $with_merged ? 'all backups' : 'backups without a schedule';
	}

	/**
	 * Coerce a spec into the RetentionPolicy shape (missing tiers are 0).
	 *
	 * @param array<string, mixed> $spec Raw spec.
	 * @return array{last:int,daily:int,weekly:int,monthly:int,yearly:int}
	 */
	public static function normalize_spec( array $spec ): array {
		return [
			'last'    => \max( 0, (int) ( $spec['last'] ?? 0 ) ),
			'daily'   => \max( 0, (int) ( $spec['daily'] ?? 0 ) ),
			'weekly'  => \max( 0, (int) ( $spec['weekly'] ?? 0 ) ),
			'monthly' => \max( 0, (int) ( $spec['monthly'] ?? 0 ) ),
			'yearly'  => \max( 0, (int) ( $spec['yearly'] ?? 0 ) ),
		];
	}

	/**
	 * Distinct schedule ids found on completed jobs, in first-seen order.
	 *
	 * Read from the job records rather than the schedule list, so the runs of a schedule
	 * that has since been deleted are still found (#1558).
	 *
	 * @param array<int, array<string, mixed>> $jobs Job rows.
	 * @return array<int, string>
	 */
	private static function schedule_ids_with_completed_jobs( array $jobs ): array {
		$ids = [];
		foreach ( $jobs as $job ) {
			$schedule_id = $job['schedule_id'] ?? '';
			if ( ! \is_string( $schedule_id ) || '' === $schedule_id || ! self::is_countable( $job ) ) {
				continue;
			}
			$ids[ $schedule_id ] = true;
		}
		return \array_keys( $ids );
	}
}
