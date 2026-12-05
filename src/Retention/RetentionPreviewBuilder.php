<?php
/**
 * Builds a read-only retention preview against a site's real job history.
 *
 * @package BackupRidge
 * @since 1.35.0
 */

namespace BackupRidge\Retention;

use BackupRidge\Core\PinManager;
use BackupRidge\Core\TaskManager;

defined( 'ABSPATH' ) || exit;

/**
 * Runs {@see RetentionPolicy::evaluate()} against the real, currently-completed job history for
 * a candidate spec that has not been saved yet, so a user can see exactly what a policy would
 * keep and delete before committing to it (#414).
 *
 * Mirrors the job-set construction in {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}
 * (same completed-job filter, same baseline/newest-full/pinned protections) but only ever reads
 * job records -- it never transitions, updates, or deletes anything.
 */
final class RetentionPreviewBuilder {

	/**
	 * Reason label used for a run the evaluator would delete but a protection unrelated to a
	 * differential's baseline dependency (the newest full backup, or a pinned stem) keeps.
	 *
	 * @var string
	 */
	public const REASON_PROTECTED = 'baseline protected';

	/**
	 * Prefix of the reason label used for a baseline the evaluator would have deleted but that
	 * survives only because a surviving differential still depends on it (#416) -- a
	 * transitively-retained baseline the user did not directly ask to keep. Distinct from
	 * {@see REASON_PROTECTED} so the preview and History table can surface it, and its bytes,
	 * separately from the policy's own retained set. Full text is built by
	 * {@see format_protected_baseline_reason()}: "Protected baseline (required by <date>
	 * differential)".
	 *
	 * @var string
	 */
	public const REASON_PROTECTED_BASELINE_PREFIX = 'Protected baseline (required by ';

	/**
	 * Status label for a kept run.
	 *
	 * @var string
	 */
	public const STATUS_KEEP = 'keep';

	/**
	 * Status label for a run the policy would delete.
	 *
	 * @var string
	 */
	public const STATUS_DELETE = 'delete';

	/**
	 * TaskManager instance used to read job history.
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Construct a preview builder over a given job store.
	 *
	 * @param TaskManager $task_manager TaskManager instance.
	 */
	public function __construct( TaskManager $task_manager ) {
		$this->task_manager = $task_manager;
	}

	/**
	 * Evaluate a candidate retention spec against the real completed-job history and return a
	 * per-run preview row for each run in the partition, newest first.
	 *
	 * @since 1.35.0
	 *
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $spec        Candidate (unsaved) retention spec.
	 * @param \DateTimeZone                                               $tz          Timezone used for GFS bucket math.
	 * @param string|null                                                 $schedule_id Optional. When null (default), previews the
	 *                                                                                 global partition (jobs with no schedule_id) --
	 *                                                                                 the only partition the effective policy currently
	 *                                                                                 governs. Reserved for per-schedule preview (#415);
	 *                                                                                 not used by any caller yet.
	 * @return array<int, array{job_id:string, date:int, size:int, status:string, reason:string, next_pass:bool}>
	 */
	public function preview( array $spec, \DateTimeZone $tz, ?string $schedule_id = null ): array {
		$result    = $this->task_manager->list_jobs( 1, 1000 );
		$completed = \array_filter(
			$result['jobs'],
			static function ( $job ) use ( $schedule_id ) {
				$status = $job['status'] ?? '';
				if ( 'complete' !== $status && 'complete_with_warnings' !== $status ) {
					return false;
				}
				// Adopted/imported backups and pre-update snapshots never count toward the
				// pool the effective policy governs -- matches Scheduler::cleanup_old_backups().
				if ( 'import' === ( $job['type'] ?? '' ) ) {
					return false;
				}
				if ( 'pre_update' === ( $job['type'] ?? '' ) || 'pre_migration' === ( $job['type'] ?? '' ) ) {
					return false;
				}
				$sid = $job['schedule_id'] ?? null;
				if ( null === $schedule_id ) {
					return null === $sid || '' === $sid;
				}
				return $sid === $schedule_id;
			}
		);

		// Baselines a surviving differential still depends on (#328/#342) are tracked with the
		// attribution needed to label them distinctly (#416) -- separately from the generic
		// "protected" reason used for the newest-full-backup and pinned-stem protections, which
		// have nothing to do with a differential's chain dependency.
		$protected_baseline_details = $this->task_manager->get_protected_baseline_details();

		$protected_stems = [];

		$newest_full_stem = TaskManager::find_newest_full_backup_stem( $completed );
		if ( null !== $newest_full_stem ) {
			$protected_stems[ $newest_full_stem ] = true;
		}

		foreach ( PinManager::get_pinned_stems() as $pinned_stem ) {
			$protected_stems[ $pinned_stem ] = true;
		}

		$runs       = [];
		$jobs_by_id = [];
		foreach ( $completed as $job_row ) {
			$job_id = (string) ( $job_row['id'] ?? '' );
			if ( '' === $job_id ) {
				continue;
			}
			$jobs_by_id[ $job_id ] = $job_row;
			$runs[]                = [
				'key'        => $job_id,
				'ts'         => (int) ( $job_row['backup_start_time'] ?? $job_row['created_at'] ?? 0 ),
				'is_full'    => ! TaskManager::is_differential_job( $job_row ),
				'components' => RetentionPolicy::component_set( $job_row['backup_components'] ?? [] ),
			];
		}

		$policy    = new RetentionPolicy( $spec, $tz );
		$evaluated = $policy->evaluate( $runs );

		$rows = [];
		foreach ( $runs as $run ) {
			$job_id  = $run['key'];
			$job_row = $jobs_by_id[ $job_id ];
			$stem    = (string) ( $job_row['backup_name_stem'] ?? $job_row['backup_name'] ?? '' );

			if ( isset( $evaluated['keep'][ $job_id ] ) ) {
				$status = self::STATUS_KEEP;
				$reason = $evaluated['keep'][ $job_id ];
			} elseif ( '' !== $stem && isset( $protected_baseline_details[ $stem ] ) ) {
				$status = self::STATUS_KEEP;
				$reason = self::format_protected_baseline_reason( $protected_baseline_details[ $stem ], $tz );
			} elseif ( '' !== $stem && isset( $protected_stems[ $stem ] ) ) {
				$status = self::STATUS_KEEP;
				$reason = self::REASON_PROTECTED;
			} else {
				$status = self::STATUS_DELETE;
				$reason = \__( 'would be deleted', 'backupridge' );
			}

			$rows[] = [
				'job_id'    => $job_id,
				'date'      => $run['ts'],
				'size'      => (int) ( $job_row['archive_total_bytes'] ?? 0 ),
				'status'    => $status,
				'reason'    => $reason,
				'next_pass' => false,
			];
		}

		// Deletion cap (#1055, #1198): mirrors Scheduler::compute_retention_delete_candidates()'s
		// cap on this same global partition, read-only, so the History badge can distinguish
		// "genuinely next pass" from "outside policy but deferred behind the cap" instead of
		// claiming every STATUS_DELETE row is about to go. Honors the same
		// backupridge_retention_allow_bulk_delete filter the live pass would, so a site that has
		// disabled the cap sees an accurate preview; never fires backupridge_retention_error,
		// since no pass actually ran here.
		$delete_rows = \array_values(
			\array_filter(
				$rows,
				static function ( array $row ): bool {
					return self::STATUS_DELETE === $row['status'];
				}
			)
		);
		\usort(
			$delete_rows,
			static function ( array $a, array $b ): int {
				return $a['date'] <=> $b['date'];
			}
		);
		$delete_ids_oldest_first = \array_column( $delete_rows, 'job_id' );

		$partition_size = \count( $runs );
		$next_pass_ids  = $delete_ids_oldest_first;
		if ( $partition_size > 0 && \count( $delete_ids_oldest_first ) > ( $partition_size * 0.5 ) ) {
			$allow_bulk = (bool) \apply_filters( 'backupridge_retention_allow_bulk_delete', false, $delete_ids_oldest_first, $runs );
			if ( ! $allow_bulk ) {
				$next_pass_ids = \array_slice( $delete_ids_oldest_first, 0, (int) \floor( $partition_size * 0.5 ) );
			}
		}
		$next_pass_lookup = \array_fill_keys( $next_pass_ids, true );

		foreach ( $rows as &$row ) {
			$row['next_pass'] = isset( $next_pass_lookup[ $row['job_id'] ] );
		}
		unset( $row );

		\usort(
			$rows,
			static function ( array $a, array $b ): int {
				if ( $a['date'] !== $b['date'] ) {
					return $b['date'] <=> $a['date'];
				}
				return \strcmp( $b['job_id'], $a['job_id'] );
			}
		);

		return $rows;
	}

	/**
	 * Build the distinct reason label for a transitively-retained baseline (#416): a baseline
	 * the policy's own tiers would have dropped, but that survives because a surviving
	 * differential still depends on it. Intentionally left untranslated, like the GFS tier
	 * reasons (`daily 2026-07-10`, `keep-last`, ...) it sits alongside — these reason strings
	 * double as identifiers matched by {@see \BackupRidge\Admin\BackupListAjaxHandler::map_retention_reason_to_tier()}
	 * to badge History rows, so keeping them stable across locales keeps that matching correct.
	 *
	 * @since 1.36.0
	 *
	 * @param int           $differential_ts Timestamp of the differential that requires this baseline.
	 * @param \DateTimeZone $tz              Timezone used for the displayed date (matches GFS bucket math).
	 * @return string
	 */
	private static function format_protected_baseline_reason( int $differential_ts, \DateTimeZone $tz ): string {
		$date = ( new \DateTimeImmutable( '@' . $differential_ts ) )->setTimezone( $tz );
		return self::REASON_PROTECTED_BASELINE_PREFIX . $date->format( 'Y-m-d' ) . ' differential)';
	}
}
