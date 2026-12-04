<?php
/**
 * AJAX handlers for backup list, download, upload, and scan endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Retention\RetentionPreviewBuilder;
use BackupRidge\Storage\ChunkedUploader;
use BackupRidge\Storage\StorageManager;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\Security;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Stream I/O in handlers requires direct file ops.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running download/upload operations.

/**
 * Handles AJAX requests for backup list, download, upload chunk/finish,
 * cancel upload, and scan/import of unregistered backups.
 *
 * @since 1.27.0
 */
class BackupListAjaxHandler extends AjaxHandler {

	/**
	 * Raw jobs (stale ones already reconciled) of the current list load, kept so the
	 * Last Backup selector (#1349) does not read every job a second time.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $loaded_raw_jobs = [];

	/**
	 * Job id => tier ('daily'|'weekly'|'monthly'|'yearly'|'protected_baseline') for the current
	 * request's job list, populated once per list load by build_retention_tier_map() and read by
	 * format_job_for_display() (#414). Empty outside GFS mode -- count mode has no tiers to badge.
	 *
	 * @var array<string, string>
	 */
	private array $retention_tier_map = [];

	/**
	 * Job id => full RetentionPreviewBuilder reason string, populated alongside
	 * $retention_tier_map (#416). Only ever non-empty for the 'protected_baseline' tier, where
	 * it carries the "(required by <date> differential)" detail the compact badge label omits
	 * -- surfaced as a tooltip on the History row (see backupridge-dashboard.js).
	 *
	 * @var array<string, string>
	 */
	private array $retention_reason_map = [];

	/**
	 * Job id => true for a job the current effective retention policy would delete on its next
	 * cleanup pass, populated alongside $retention_tier_map by build_retention_tier_map() (#1091).
	 * Unlike the tier map, this is populated in both count and GFS mode -- "this one goes next"
	 * applies regardless of which policy shape produced it. A job never appears here if it is
	 * pinned, the protected baseline, or the newest full backup: RetentionPreviewBuilder::preview()
	 * already resolves those to STATUS_KEEP before this map is built, so no separate exclusion
	 * list is needed on this side.
	 *
	 * @var array<string, true>
	 */
	private array $retention_will_delete_map = [];

	/**
	 * Job id => true for a job inside $retention_will_delete_map that also falls inside the
	 * deletion cap {@see \BackupRidge\Core\Scheduler::compute_retention_delete_candidates()}
	 * applies to the same global partition (#1055) -- i.e. one the very next cleanup pass will
	 * actually delete, not merely one currently outside the policy (#1198). A strict subset of
	 * $retention_will_delete_map: a job can be outside the policy without being in this pass's
	 * capped batch when a backlog exists.
	 *
	 * @var array<string, true>
	 */
	private array $retention_next_pass_map = [];

	/**
	 * Register wp_ajax hooks for backup list, download, upload, and scan endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_get_backup_list', [ $this, 'handle_get_backup_list' ] );
		\add_action( 'wp_ajax_backupridge_pin_backup', [ $this, 'handle_pin_backup' ] );
		\add_action( 'wp_ajax_backupridge_delete_backup', [ $this, 'handle_delete_backup' ] );
		\add_action( 'wp_ajax_backupridge_download_backup', [ $this, 'handle_download_backup' ] );
		\add_action( 'wp_ajax_backupridge_prepare_direct_downloads', [ $this, 'handle_prepare_direct_downloads' ] );
		\add_action( 'wp_ajax_backupridge_get_download_file_list', [ $this, 'handle_get_download_file_list' ] );
		\add_action( 'wp_ajax_backupridge_upload_backup_chunk', [ $this, 'handle_upload_backup_chunk' ] );
		\add_action( 'wp_ajax_backupridge_upload_backup_finish', [ $this, 'handle_upload_backup_finish' ] );
		\add_action( 'wp_ajax_backupridge_cancel_upload', [ $this, 'handle_cancel_upload' ] );
		\add_action( 'wp_ajax_backupridge_preview_local_backups', [ $this, 'handle_preview_local_backups' ] );
		\add_action( 'wp_ajax_backupridge_register_local_backup', [ $this, 'handle_register_local_backup' ] );
		\add_action( 'wp_ajax_backupridge_get_restore_points', [ $this, 'handle_get_restore_points' ] );
	}

	/**
	 * Handle get_backup_list AJAX request.
	 *
	 * @return void
	 */
	public function handle_get_backup_list(): void {
		\backupridge_verify_ajax_request();

		$page     = \absint( $_POST['page'] ?? $_GET['page'] ?? 1 );
		$per_page = \absint( $_POST['per_page'] ?? $_GET['per_page'] ?? 10 );

		$criteria = [
			'status'        => \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['status'] ?? $_GET['status'] ?? [] ) ),
			'date_from'     => \sanitize_text_field( \wp_unslash( $_POST['date_from'] ?? $_GET['date_from'] ?? '' ) ),
			'date_to'       => \sanitize_text_field( \wp_unslash( $_POST['date_to'] ?? $_GET['date_to'] ?? '' ) ),
			'components'    => \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['components'] ?? $_GET['components'] ?? [] ) ),
			'storage'       => \sanitize_text_field( \wp_unslash( $_POST['storage'] ?? $_GET['storage'] ?? '' ) ),
			'show_fileless' => filter_var( \sanitize_text_field( \wp_unslash( $_POST['show_fileless'] ?? $_GET['show_fileless'] ?? '0' ) ), FILTER_VALIDATE_BOOLEAN ),
		];
		$sort     = [
			'column'    => \sanitize_text_field( \wp_unslash( $_POST['sort_column'] ?? $_GET['sort_column'] ?? 'date' ) ),
			'direction' => \sanitize_text_field( \wp_unslash( $_POST['sort_direction'] ?? $_GET['sort_direction'] ?? 'desc' ) ),
		];
		$all_jobs = $this->load_formatted_backup_list( $criteria, $sort['column'], $sort['direction'] );

		// Apply pagination.
		$total         = \count( $all_jobs );
		$offset        = ( $page - 1 ) * $per_page;
		$jobs          = \array_slice( $all_jobs, $offset, $per_page );
		$per_for_pages = $per_page > 0 ? $per_page : 1;
		$total_pages   = (int) \ceil( $total / $per_for_pages );

		$result = [
			'jobs'            => $jobs,
			'total'           => $total,
			'page'            => $page,
			'per_page'        => $per_page,
			'total_pages'     => $total_pages,
			'has_differential' => $this->list_has_differential( $all_jobs ),
			// The dashboard status bar's job: independent of this response's sort, filter and
			// page, and chosen by the same selector as the first render (#1349).
			'last_backup'     => LastBackupSelector::select( $this->loaded_raw_jobs ),
		];

		$this->send_success( $result );
	}

	/**
	 * Handle get_restore_points AJAX request (#783, part of epic #778).
	 *
	 * Lists completed `type => 'pre_update'` jobs -- the restore points a pre-update snapshot
	 * (#780/#781) leaves behind -- and `type => 'pre_migration'` jobs (taken before an incoming
	 * push migration overwrites this site, #323), newest first, for the dashboard's
	 * "Restore points" widget.
	 * Unlike the main Backup History list, this endpoint filters server-side rather than
	 * asking the client to sift the full job list for one type.
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public function handle_get_restore_points(): void {
		\backupridge_verify_ajax_request();

		$result = $this->task_manager->list_jobs( 1, 9999 );
		$points = [];
		foreach ( $result['jobs'] as $job ) {
			$type = $job['type'] ?? '';
			if ( 'pre_update' !== $type && 'pre_migration' !== $type ) {
				continue;
			}
			$status = $job['status'] ?? '';
			if ( 'complete' !== $status && 'complete_with_warnings' !== $status ) {
				continue;
			}
			$points[] = $this->format_restore_point_for_display( $job );
		}

		\usort(
			$points,
			static function ( $a, $b ) {
				return $b['timestamp'] <=> $a['timestamp'];
			}
		);

		$this->send_success( [ 'points' => $points ] );
	}

	/**
	 * Format a `pre_update` or `pre_migration` job for the restore-points widget.
	 *
	 * @since 1.34.0
	 *
	 * @param array<string, mixed> $job Raw job data from TaskManager.
	 * @return array<string, mixed>
	 */
	private function format_restore_point_for_display( array $job ): array {
		$components_raw = \is_array( $job['backup_components'] ?? null ) ? $job['backup_components'] : [];
		$components     = [];
		// Canonical order, not insertion order: backup_components is an associative array
		// whose key order depends on how the caller built it, which would otherwise leak
		// into this endpoint's response and make it order-dependent on an implementation
		// detail no consumer should rely on.
		foreach ( [ 'database', 'plugins', 'themes', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ] as $key ) {
			if ( ! empty( $components_raw[ $key ] ) ) {
				$components[] = $key;
			}
		}

		$metadata  = \is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		$migration = \is_array( $job['migration_metadata'] ?? null ) ? $job['migration_metadata'] : [];
		$kind      = 'pre_migration' === ( $job['type'] ?? '' ) ? 'pre_migration' : 'pre_update';

		// Authoritative pin state, mirroring format_job_for_display()'s rationale: the job
		// record's own `pinned` field can be stale, PinManager's stem registry cannot.
		$pin_stem = '';
		if ( ! empty( $job['backup_name_stem'] ) && \is_string( $job['backup_name_stem'] ) ) {
			$pin_stem = $job['backup_name_stem'];
		} elseif ( ! empty( $job['backup_name'] ) && \is_string( $job['backup_name'] ) ) {
			$pin_stem = $job['backup_name'];
		}

		return [
			'job_id'             => $job['id'] ?? '',
			// Already the human-readable "Pre-update snapshot: X 1.2.3 -> 1.3.0" label built by
			// PreUpdateSnapshotManager::request_snapshot() at creation time -- no need to
			// reformat it here.
			'label'              => $job['note'] ?? '',
			'kind'               => $kind,
			'initiator'          => 'pre_migration' === $kind ? 'migration' : ( $metadata['initiator'] ?? 'interactive' ),
			// Not source_url: the migration's own URL search-and-replace rewrote it to this site's URL.
			'source_host'        => (string) ( $migration['source_host'] ?? '' ),
			'targets'            => $metadata['targets'] ?? [],
			'components'         => $components,
			'includes_database'  => \in_array( 'database', $components, true ),
			'timestamp'          => (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 ),
			'pinned'             => '' !== $pin_stem && \BackupRidge\Core\PinManager::is_stem_pinned( $pin_stem ),
			// Set by PreUpdateSnapshotStampingGuard when the update it precedes proceeded
			// while this snapshot was still archiving (#1369) -- the widget warns that the
			// restore point may contain post-update files.
			'may_include_post_update_files' => ! empty( $metadata['update_proceeded_before_complete'] ),
		];
	}

	/**
	 * Handle pin_backup AJAX request: pin or unpin a backup so it is excluded from every
	 * automatic retention path — {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()},
	 * {@see \BackupRidge\Core\Scheduler::cleanup_schedule_retention()}, and
	 * {@see \BackupRidge\Storage\StorageManager::enforce_retention()} (#421).
	 *
	 * POST: `job_id` (required), `pinned` (default true; pass '0'/'false' to unpin).
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function handle_pin_backup(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$pinned_raw = isset( $_POST['pinned'] ) ? \sanitize_text_field( \wp_unslash( $_POST['pinned'] ) ) : '1';
		$pinned     = filter_var( $pinned_raw, FILTER_VALIDATE_BOOLEAN );

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		$updated = $pinned ? $this->task_manager->pin_job( $job_id ) : $this->task_manager->unpin_job( $job_id );
		if ( null === $updated ) {
			$this->send_error( \__( 'This backup has no identifiable archive name and cannot be pinned.', 'backupridge' ), 500 );
			return;
		}

		$this->send_success(
			[
				'pinned'  => $pinned,
				'message' => $pinned
					? \__( 'Backup pinned. It will be kept forever and excluded from automatic cleanup.', 'backupridge' )
					: \__( 'Backup unpinned. It is now subject to normal retention.', 'backupridge' ),
			]
		);
	}

	/**
	 * Build backup list (formatted, filtered, sorted) for server-rendered dashboard history.
	 *
	 * Uses the same pipeline as {@see handle_get_backup_list()} without reading request globals.
	 *
	 * @since 1.22.0
	 *
	 * @param int                  $page            Page number (1-based).
	 * @param int                  $per_page        Page size.
	 * @param array<string, mixed> $filters         Filter array (status, date_from, date_to, components, storage).
	 * @param string               $sort_column     Sort column key.
	 * @param string               $sort_direction  asc or desc.
	 *
	 * @return array{jobs: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
	 */
	public function get_backup_list_ssr(
		int $page,
		int $per_page,
		array $filters,
		string $sort_column,
		string $sort_direction
	): array {
		$page     = \max( 1, $page );
		$per_page = \max( 1, $per_page );

		$allowed_columns = [ 'date', 'duration', 'size', 'status' ];
		if ( ! \in_array( $sort_column, $allowed_columns, true ) ) {
			$sort_column = 'date';
		}
		if ( ! \in_array( $sort_direction, [ 'asc', 'desc' ], true ) ) {
			$sort_direction = 'desc';
		}

		$status = [];
		if ( isset( $filters['status'] ) && \is_array( $filters['status'] ) ) {
			$status = \array_values( \array_map( 'sanitize_text_field', $filters['status'] ) );
		}
		$components = [];
		if ( isset( $filters['components'] ) && \is_array( $filters['components'] ) ) {
			$components = \array_values( \array_map( 'sanitize_text_field', $filters['components'] ) );
		}
		$criteria = [
			'status'        => $status,
			'date_from'     => isset( $filters['date_from'] ) ? \sanitize_text_field( (string) $filters['date_from'] ) : '',
			'date_to'       => isset( $filters['date_to'] ) ? \sanitize_text_field( (string) $filters['date_to'] ) : '',
			'components'    => $components,
			'storage'       => isset( $filters['storage'] ) ? \sanitize_text_field( (string) $filters['storage'] ) : '',
			'show_fileless' => ! empty( $filters['show_fileless'] ),
		];

		$all_jobs    = $this->load_formatted_backup_list( $criteria, $sort_column, $sort_direction );
		$total       = \count( $all_jobs );
		$offset      = ( $page - 1 ) * $per_page;
		$jobs        = \array_slice( $all_jobs, $offset, $per_page );
		$total_pages = (int) \ceil( $total / $per_page );

		return [
			'jobs'             => $jobs,
			'total'            => $total,
			'page'             => $page,
			'per_page'         => $per_page,
			'total_pages'      => $total_pages,
			'has_differential' => $this->list_has_differential( $all_jobs ),
		];
	}

	/**
	 * Load all jobs, reconcile, format, filter, and sort (no pagination).
	 *
	 * @param array<string, mixed> $criteria        Filter criteria (from handle_get_backup_list() or SSR).
	 * @param string               $sort_column     Sort column.
	 * @param string               $sort_direction  Sort direction.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load_formatted_backup_list( array $criteria, string $sort_column, string $sort_direction ): array {
		$all_jobs_result = $this->task_manager->list_jobs( 1, 9999 );

		$reaper = null;
		foreach ( $all_jobs_result['jobs'] as &$job ) {
			$status = $job['status'] ?? '';
			if ( 'running' === $status ) {
				$job = $this->reconcile_stale_job_if_needed( $job );
			} elseif ( 'pending' === $status ) {
				// A never-started pending job has nothing to resume; retire it once stale so
				// it stops blocking Backup Now (#1377).
				$reaper = $reaper ?? new \BackupRidge\Core\StaleJobReaper( $this->task_manager, $this->lock_manager, $this->log_manager );
				if ( $reaper->reap_if_stale( $job ) ) {
					$job = $this->task_manager->get_job( (string) $job['id'] ) ?? $job;
				}
			}
		}
		unset( $job );

		$this->loaded_raw_jobs    = $all_jobs_result['jobs'];
		$this->retention_tier_map = $this->build_retention_tier_map();

		$all_jobs = \array_map( [ $this, 'format_job_for_display' ], $all_jobs_result['jobs'] );
		$all_jobs = $this->apply_filters_with_criteria( $all_jobs, $criteria );

		return $this->apply_sorting_with_params( $all_jobs, $sort_column, $sort_direction );
	}

	/**
	 * Build the job_id => tier map used to badge Backup History rows with the GFS tier that
	 * currently keeps them (#414), and populate $retention_will_delete_map with every job the
	 * current effective policy would delete next (#1091) -- in both count and GFS mode. The tier
	 * map itself stays GFS-only: "keep last N" has no tiers to badge (matches the History UI,
	 * which shows no keep badge at all outside GFS), but a count-mode policy still has a delete
	 * set worth surfacing.
	 *
	 * Runs the same read-only preview a Settings-page Preview click would run, against the
	 * currently-saved effective policy (not unsaved form values -- this is for the already-saved
	 * history, not a what-if).
	 *
	 * Also populates $retention_reason_map with the full reason text (#416), used only for the
	 * 'protected_baseline' tier's "(required by <date> differential)" detail.
	 *
	 * @since 1.35.0
	 * @since 1.40.0 Populates $retention_will_delete_map in both count and GFS mode (#1091).
	 * @since 1.44.0 Populates $retention_next_pass_map with the capped subset of the delete set
	 *               (#1198), and surfaces the 'protected_baseline' tier in count mode too --
	 *               previously GFS-only, leaving a full kept only by a differential's baseline
	 *               dependency unannotated next to its badged differentials.
	 *
	 * @return array<string, string> job_id => 'daily'|'weekly'|'monthly'|'yearly'|'protected_baseline'.
	 */
	private function build_retention_tier_map(): array {
		$policy = SettingsManager::get_effective_retention_policy();
		$spec   = SettingsManager::get_effective_retention_spec();

		$builder = new RetentionPreviewBuilder( $this->task_manager );
		$runs    = $builder->preview( $spec, \wp_timezone() );

		$this->retention_will_delete_map = [];
		$this->retention_next_pass_map   = [];

		$map = [];
		foreach ( $runs as $run ) {
			$job_id = $run['job_id'];

			if ( RetentionPreviewBuilder::STATUS_DELETE === $run['status'] ) {
				$this->retention_will_delete_map[ $job_id ] = true;
				if ( ! empty( $run['next_pass'] ) ) {
					$this->retention_next_pass_map[ $job_id ] = true;
				}
				continue;
			}

			$reason = (string) $run['reason'];
			$tier   = $this->map_retention_reason_to_tier( $reason );
			if ( null === $tier ) {
				continue;
			}
			// Outside GFS mode, only the protected-baseline tier is worth badging: it explains
			// why a full sits unmarked next to differentials the delete-set badge above already
			// flags, while the daily/weekly/monthly/yearly tiers have no meaning without GFS.
			if ( 'protected_baseline' !== $tier && 'gfs' !== $policy['mode'] ) {
				continue;
			}
			$map[ $job_id ] = $tier;
			if ( 'protected_baseline' === $tier && 0 === \strpos( $reason, RetentionPreviewBuilder::REASON_PROTECTED_BASELINE_PREFIX ) ) {
				$this->retention_reason_map[ $job_id ] = $reason;
			}
		}
		return $map;
	}

	/**
	 * Map a RetentionPreviewBuilder/RetentionPolicy keep reason to a History-table badge tier.
	 *
	 * `keep-last` and `no-retention-policy` intentionally map to null (no badge): "kept because
	 * it's one of the newest N" is not one of the five tiers History badges (#414).
	 *
	 * @since 1.35.0
	 *
	 * @param string $reason Keep reason, e.g. 'daily 2026-07-10', 'keep-last', 'baseline protected',
	 *                       'Protected baseline (required by 2026-07-10 differential)'.
	 * @return string|null 'daily'|'weekly'|'monthly'|'yearly'|'protected_baseline'|null.
	 */
	private function map_retention_reason_to_tier( string $reason ): ?string {
		if ( RetentionPreviewBuilder::REASON_PROTECTED === $reason ) {
			return 'protected_baseline';
		}
		// Transitively-retained baseline (#416): same badge tier as the generic protected
		// reason, distinguished only in the reason text itself (shown in the Settings preview
		// table and available as a tooltip on the History badge).
		if ( 0 === \strpos( $reason, RetentionPreviewBuilder::REASON_PROTECTED_BASELINE_PREFIX ) ) {
			return 'protected_baseline';
		}
		foreach ( [ 'daily', 'weekly', 'monthly', 'yearly' ] as $tier ) {
			if ( 0 === \strpos( $reason, $tier . ' ' ) ) {
				return $tier;
			}
		}
		return null;
	}

	/**
	 * Apply filters to job list using explicit criteria.
	 *
	 * @param array<int, array<string, mixed>> $jobs Jobs array.
	 * @param array<string, mixed>             $criteria Filter criteria.
	 *
	 * @return array<int, array<string, mixed>> Filtered jobs.
	 */
	private function apply_filters_with_criteria( array $jobs, array $criteria ): array {
		$status_filter     = isset( $criteria['status'] ) && \is_array( $criteria['status'] ) ? $criteria['status'] : [];
		$date_from         = isset( $criteria['date_from'] ) ? (string) $criteria['date_from'] : '';
		$date_to           = isset( $criteria['date_to'] ) ? (string) $criteria['date_to'] : '';
		$components_filter = isset( $criteria['components'] ) && \is_array( $criteria['components'] ) ? $criteria['components'] : [];
		$storage_filter    = isset( $criteria['storage'] ) ? (string) $criteria['storage'] : '';
		$show_fileless     = ! empty( $criteria['show_fileless'] );

		// The filter offers no pending/queued box, so "Running" stands for every not-yet-finished
		// status; otherwise a stuck pending job blocking Backup Now is invisible once filters are
		// applied (#1377).
		if ( \in_array( 'running', $status_filter, true ) ) {
			$status_filter = \array_merge( $status_filter, [ 'pending', 'queued' ] );
		}

		return \array_filter(
			$jobs,
			function ( $job ) use ( $status_filter, $date_from, $date_to, $components_filter, $storage_filter, $show_fileless ) {
				if ( ! empty( $status_filter ) ) {
					$job_status = $job['status'] ?? '';
					if ( ! \in_array( $job_status, $status_filter, true ) ) {
						return false;
					}
				}

				// Pruned backups (#1106): a completed job that no longer has any files, locally
				// or remotely (archive_count 0, no storage_status -- see format_job_for_display()),
				// is not actionable (nothing to restore, verify, or download) and is hidden from
				// the default view; its log remains reachable from the Logs page regardless,
				// since the two are independently sourced. A pinned backup is never hidden here
				// even if fileless -- the user explicitly asked to keep it, so a pin that somehow
				// lost its files is exactly the kind of thing that should stay visible, not be
				// swept away by a "no files" filter.
				if ( ! $show_fileless && empty( $job['pinned'] ) ) {
					$job_status = $job['status'] ?? '';
					$is_pruned  = \in_array( $job_status, [ 'complete', 'complete_with_warnings' ], true )
						&& 0 === (int) ( $job['archive_count'] ?? 0 )
						&& empty( $job['storage_status'] );
					if ( $is_pruned ) {
						return false;
					}
				}

				if ( ! empty( $date_from ) || ! empty( $date_to ) ) {
					$created_at = (int) ( $job['created_at'] ?? 0 );
					if ( ! empty( $date_from ) ) {
						$from_ts = \strtotime( $date_from . ' 00:00:00' );
						if ( false !== $from_ts && $created_at < $from_ts ) {
							return false;
						}
					}
					if ( ! empty( $date_to ) ) {
						$to_ts = \strtotime( $date_to . ' 23:59:59' );
						if ( false !== $to_ts && $created_at > $to_ts ) {
							return false;
						}
					}
				}

				if ( ! empty( $components_filter ) ) {
					$job_components = $job['backup_components'] ?? [];
					$has_match      = false;
					foreach ( $components_filter as $comp ) {
						if ( ! empty( $job_components[ $comp ] ) ) {
							$has_match = true;
							break;
						}
					}
					if ( ! $has_match ) {
						return false;
					}
				}

				if ( ! empty( $storage_filter ) ) {
					$job_storage = $job['storage'] ?? $job['remote_destinations'] ?? [ 'local' ];
					if ( ! \is_array( $job_storage ) ) {
						$job_storage = [ 'local' ];
					}
					if ( ! \in_array( $storage_filter, $job_storage, true ) ) {
						return false;
					}
				}

				return true;
			}
		);
	}

	/**
	 * Apply sorting to job list with explicit parameters.
	 *
	 * Pinned backups (#1104) are always grouped first, ahead of unpinned ones, regardless of
	 * $sort_column/$sort_direction -- a user pins a backup specifically to keep it easy to find,
	 * which a column sort alone cannot guarantee once newer runs push it down the list. Within
	 * each group (pinned, then unpinned) the normal column sort still applies.
	 *
	 * @param array<int, array<string, mixed>> $jobs            Jobs array.
	 * @param string                           $sort_column     Sort column.
	 * @param string                           $sort_direction  asc or desc.
	 *
	 * @return array<int, array<string, mixed>> Sorted jobs.
	 */
	private function apply_sorting_with_params( array $jobs, string $sort_column, string $sort_direction ): array {
		\usort(
			$jobs,
			function ( $a, $b ) use ( $sort_column, $sort_direction ) {
				$a_pinned = ! empty( $a['pinned'] );
				$b_pinned = ! empty( $b['pinned'] );
				if ( $a_pinned !== $b_pinned ) {
					return $a_pinned ? -1 : 1;
				}

				$result = 0;

				switch ( $sort_column ) {
					case 'date':
						$a_val  = (int) ( $a['created_at'] ?? 0 );
						$b_val  = (int) ( $b['created_at'] ?? 0 );
						$result = $a_val <=> $b_val;
						break;

					case 'duration':
						$a_val  = (int) ( $a['duration_seconds'] ?? 0 );
						$b_val  = (int) ( $b['duration_seconds'] ?? 0 );
						$result = $a_val <=> $b_val;
						break;

					case 'size':
						$a_val  = (int) ( $a['size_bytes'] ?? 0 );
						$b_val  = (int) ( $b['size_bytes'] ?? 0 );
						$result = $a_val <=> $b_val;
						break;

					case 'status':
						$order  = [ 'running' => 1, 'complete' => 2, 'failed' => 3, 'aborted' => 4 ];
						$a_val  = $order[ $a['status'] ?? '' ] ?? 99;
						$b_val  = $order[ $b['status'] ?? '' ] ?? 99;
						$result = $a_val <=> $b_val;
						break;

					default:
						return 0;
				}

				return 'asc' === $sort_direction ? $result : -$result;
			}
		);

		return $jobs;
	}

	/**
	 * Format a job for display in the backup list UI.
	 *
	 * @param array<string, mixed> $job Raw job data from TaskManager.
	 * @return array<string, mixed> Job with duration, size, archive_count, storage for display.
	 */
	private function format_job_for_display( array $job ): array {
		$created = (int) ( $job['created_at'] ?? 0 );
		// completed_at is the immutable status-transition timestamp; updated_at is also
		// bumped by metadata-only edits (e.g. pin/unpin) and would make duration drift
		// on every such edit (#800). Older jobs persisted before completed_at existed
		// fall back to updated_at.
		$completed = (int) ( $job['completed_at'] ?? ( $job['updated_at'] ?? $created ) );
		$status    = $job['status'] ?? '';
		// For running jobs, use elapsed time so the table does not show a stale duration.
		if ( 'running' === $status ) {
			$duration = \time() - $created;
		} elseif ( 'queued' === $status ) {
			$duration = 0;
			if ( null !== $this->job_queue_manager ) {
				$job['queue_position'] = $this->job_queue_manager->get_queue_position( $job['id'] ?? '' );
			}
		} else {
			$duration = $completed - $created;
		}

		$size          = 0;
		$archive_count = 0;
		$archives      = $job['archives'] ?? [];
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}
		$archives = \array_values( \array_unique( \array_filter( $archives, 'is_string' ) ) );
		foreach ( $archives as $path ) {
			if ( \is_string( $path ) && \file_exists( $path ) ) {
				$size += (int) \filesize( $path );
				++$archive_count;
			}
		}

		$remote_archives = $job['remote_archives'] ?? [];
		$has_remote      = ! empty( $remote_archives ) && \is_array( $remote_archives );

		// When no local files exist: do not report archive_count from stored paths (avoids ghost entries).
		if ( 0 === $archive_count ) {
			if ( $has_remote ) {
				$job['storage_status'] = 'remote_only';
				if ( isset( $job['archive_total_bytes'] ) && (int) $job['archive_total_bytes'] > 0 ) {
					$size = (int) $job['archive_total_bytes'];
				}
				// Keep archive_count 0 so UI does not show local Download (would fail); storage_status for future restore-from-remote.
			} else {
				$size = 0;
				// Leave archive_count at 0 so UI hides Download/Restore for deleted backups.
			}
		} else {
			// Use persisted size when on-disk size is 0 but we have local files (host quirk).
			if ( 0 === $size && isset( $job['archive_total_bytes'] ) && (int) $job['archive_total_bytes'] > 0 ) {
				$size = (int) $job['archive_total_bytes'];
			}
			$job['storage_status'] = $has_remote ? 'local_and_remote' : 'local';
		}

		// Mirror the storage_status gate above (#839): only claim a local copy when one actually
		// exists on disk. Without this, a remote-only job (e.g. an adopted backup with
		// 'archives' => [] and 'remote_destinations' => [$provider_id]) reported 'local' in the
		// storage badge list alongside its real provider, even though nothing was ever local.
		$storage = $archive_count > 0 ? [ 'local' ] : [];
		if ( ! empty( $job['remote_destinations'] ) && \is_array( $job['remote_destinations'] ) ) {
			$storage = array_merge( $storage, $job['remote_destinations'] );
		}

		// Encrypted badge (#1391): stamped flag, or the backup-time settings snapshot for older
		// jobs. `encrypted_restore_blocked` is true only on a build that cannot decrypt.
		$job['encrypted']                 = \BackupRidge\Restore\EncryptedArchiveGuard::is_encrypted_job( $job );
		$job['encrypted_restore_blocked'] = \BackupRidge\Restore\EncryptedArchiveGuard::should_refuse( $job );

		$job['duration_seconds'] = $duration;
		$job['size_bytes']       = $size;
		$job['archive_count']    = $archive_count;
		$job['storage']          = \array_unique( $storage );
		$job['display_name']     = ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : (string) ( $job['id'] ?? '' );

		// Full vs Differential label for history (#340). Resolve via the canonical role shim
		// (#346) so legacy jobs read correctly; annotate a differential with its baseline date.
		$role                    = \BackupRidge\Core\TaskManager::get_incremental_role( $job );
		$job['incremental_role'] = $role;
		if ( 'differential' === $role ) {
			$baseline_id = isset( $job['incremental_baseline_id'] ) ? (string) $job['incremental_baseline_id'] : '';
			if ( '' !== $baseline_id ) {
				$baseline = $this->task_manager->get_job( $baseline_id );
				if ( \is_array( $baseline ) ) {
					$baseline_time        = (int) ( $baseline['backup_start_time'] ?? $baseline['created_at'] ?? 0 );
					$job['baseline_date'] = $baseline_time > 0 && \function_exists( 'wp_date' ) ? (string) \wp_date( 'Y-m-d H:i', $baseline_time ) : '';
				}
			}
		}

		// Pinned state (#421): resolve from the authoritative PinManager registry by stem
		// rather than only the job record's mirrored `pinned` flag, so the list always reflects
		// the current pin state even if the mirror is stale.
		$pin_stem = '';
		if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
			$pin_stem = $job['backup_name_stem'];
		} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
			$pin_stem = $job['backup_name'];
		}
		$job['pinned'] = '' !== $pin_stem && \BackupRidge\Core\PinManager::is_stem_pinned( $pin_stem );

		// GFS retention tier badge (#414): null outside GFS mode or for a run kept only via
		// keep-last/no-policy, which History does not badge (see map_retention_reason_to_tier()).
		$job_id                  = (string) ( $job['id'] ?? '' );
		$job['retention_tier']   = ( '' !== $job_id && isset( $this->retention_tier_map[ $job_id ] ) )
			? $this->retention_tier_map[ $job_id ]
			: null;
		$job['retention_reason'] = ( '' !== $job_id && isset( $this->retention_reason_map[ $job_id ] ) )
			? $this->retention_reason_map[ $job_id ]
			: null;

		// Retention delete marker (#1091): true when the current effective policy -- count or
		// GFS -- has this run outside its keep set. Never true for a pinned, protected-baseline,
		// or newest-full-backup row; those resolve to STATUS_KEEP in
		// RetentionPreviewBuilder::preview() before build_retention_tier_map() ever sees them.
		$job['retention_will_delete'] = '' !== $job_id && isset( $this->retention_will_delete_map[ $job_id ] );

		// Retention next-pass marker (#1198): a strict subset of retention_will_delete -- true
		// only when this run also falls inside the 50% deletion cap (#1055), i.e. the very next
		// cleanup pass will actually delete it. A backlogged row can be outside the policy
		// (retention_will_delete true) without being next in line yet.
		$job['retention_next_pass'] = '' !== $job_id && isset( $this->retention_next_pass_map[ $job_id ] );

		return $job;
	}

	/**
	 * Whether any job in a formatted list is a differential (#340).
	 *
	 * Used to gate the Full/Differential history pills so full-only users see no noise.
	 *
	 * @param array<int, array<string, mixed>> $jobs Formatted jobs.
	 * @return bool
	 */
	private function list_has_differential( array $jobs ): bool {
		foreach ( $jobs as $job ) {
			if ( \is_array( $job ) && 'differential' === ( $job['incremental_role'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle delete_backup AJAX request
	 *
	 *
	 * POST: `job_id` (required), `delete_local` (default true), `delete_remote` (default false),
	 * `preserve_job` (default false). When `preserve_job` is true, the job option and log file are
	 * kept so restore-from-remote can run after local archives are removed; use with `delete_remote`
	 * false for remote-restore E2E.
	 *
	 * @return void
	 */
	public function handle_delete_backup(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$delete_local_raw = isset( $_POST['delete_local'] ) ? \sanitize_text_field( \wp_unslash( $_POST['delete_local'] ) ) : '1';
		$delete_local     = filter_var( $delete_local_raw, FILTER_VALIDATE_BOOLEAN );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$delete_remote_raw = isset( $_POST['delete_remote'] ) ? \sanitize_text_field( \wp_unslash( $_POST['delete_remote'] ) ) : '';
		$delete_remote     = filter_var( $delete_remote_raw, FILTER_VALIDATE_BOOLEAN );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$preserve_job_raw = isset( $_POST['preserve_job'] ) ? \sanitize_text_field( \wp_unslash( $_POST['preserve_job'] ) ) : '';
		$preserve_job     = filter_var( $preserve_job_raw, FILTER_VALIDATE_BOOLEAN );

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$confirm_baseline_raw = isset( $_POST['confirm_delete_baseline'] ) ? \sanitize_text_field( \wp_unslash( $_POST['confirm_delete_baseline'] ) ) : '';
		$confirm_baseline     = filter_var( $confirm_baseline_raw, FILTER_VALIDATE_BOOLEAN );

		// Chain-safety guard (#343): deleting a baseline that a surviving differential still
		// depends on (#342) would silently make that differential unrestorable. Block until the
		// user explicitly confirms. Deleting a differential is always safe (never protected).
		if ( ! $confirm_baseline ) {
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' !== $stem && in_array( $stem, $this->task_manager->get_protected_baseline_stems(), true ) ) {
				$count    = $this->task_manager->count_dependent_differentials( $job_id );
				$template = ( 1 === $count )
					/* translators: %d: number of dependent differential backups. */
					? \__( 'This full backup is the baseline for %d differential backup. Deleting it will make that differential unrestorable.', 'backupridge' )
					/* translators: %d: number of dependent differential backups. */
					: \__( 'This full backup is the baseline for %d differential backups. Deleting it will make those differentials unrestorable.', 'backupridge' );
				$this->send_error(
					sprintf( $template, max( 1, $count ) ),
					409,
					[
						'error_code'      => 'baseline_has_dependents',
						'dependent_count' => $count,
					]
				);
				return;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$confirm_pinned_raw = isset( $_POST['confirm_delete_pinned'] ) ? \sanitize_text_field( \wp_unslash( $_POST['confirm_delete_pinned'] ) ) : '';
		$confirm_pinned     = filter_var( $confirm_pinned_raw, FILTER_VALIDATE_BOOLEAN );

		// Pin guard (#421): a pinned backup exists specifically to be protected from deletion,
		// so manual deletion of one requires an explicit confirm, same pattern as the
		// baseline-dependents guard above. Resolved via PinManager (authoritative), not only the
		// job record's mirrored `pinned` flag.
		if ( ! $confirm_pinned ) {
			$pin_stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$pin_stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$pin_stem = $job['backup_name'];
			}
			if ( '' !== $pin_stem && \BackupRidge\Core\PinManager::is_stem_pinned( $pin_stem ) ) {
				$this->send_error(
					\__( 'This backup is pinned (kept forever). Delete it anyway?', 'backupridge' ),
					409,
					[ 'error_code' => 'backup_pinned' ]
				);
				return;
			}
		}

		// Stop if running: set abort flag so process exits, then release lock when done.
		$status = $job['status'] ?? '';
		if ( 'running' === $status ) {
			$this->lock_manager->create_abort_flag( $job_id );
		}

		// Delete local archive files if requested.
		if ( $delete_local ) {
			foreach ( $job['archives'] ?? [] as $path ) {
				if ( \is_string( $path ) && \file_exists( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Direct file deletion required.
					@\unlink( $path );
				}
			}

			// Remove temp dir if it exists (prefer stored path; fallback for older jobs).
			$temp_dir = ! empty( $job['temp_dir'] ) ? (string) $job['temp_dir'] : '';
			if ( '' === $temp_dir ) {
				$upload_dir = \wp_upload_dir()['basedir'];
				$temp_dir   = $upload_dir . '/backupridge/tmp/' . $job_id;
			}
			if ( \is_dir( $temp_dir ) ) {
				$this->recursive_delete( $temp_dir );
			}
		}

		$remote_delete_errors = [];
		if ( $delete_remote ) {
			$remote_archives = $job['remote_archives'] ?? [];
			if ( is_array( $remote_archives ) && ! empty( $remote_archives ) ) {
				$storage_manager  = $this->create_storage_manager_for_delete();
				$providers_config = $storage_manager->get_configured_providers();
				foreach ( $remote_archives as $provider_id => $paths ) {
					if ( ! is_array( $paths ) || empty( $paths ) ) {
						continue;
					}
					$config = $providers_config[ $provider_id ] ?? null;
					if ( null === $config ) {
						if ( 'local' === $provider_id ) {
							$config = [
								'type'        => 'local',
								'enabled'     => true,
								'config'      => [],
								'remote_path' => '/backups',
							];
						} else {
							$remote_delete_errors[] = $provider_id . ': ' . \__( 'Provider not found.', 'backupridge' );
							continue;
						}
					}
					try {
						$provider = $storage_manager->instantiate_provider( $config );
						foreach ( $paths as $remote_path ) {
							if ( is_string( $remote_path ) && '' !== $remote_path ) {
								$ok = $provider->delete_file( $remote_path );
								if ( ! $ok ) {
									$remote_delete_errors[] = $provider_id . ': ' . \__( 'Failed to delete file.', 'backupridge' ) . ' ' . $remote_path;
								}
							}
						}
					} catch ( \Throwable $e ) {
						$remote_delete_errors[] = $provider_id . ': ' . $e->getMessage();
					}
				}
			}
		}

		if ( $preserve_job ) {
			if ( $delete_local ) {
				$this->task_manager->update_job( $job_id, [ 'archives' => [] ] );
			}
			$this->lock_manager->release( $job_id );
			$this->lock_manager->clear_abort_flag( $job_id );
			$this->send_success(
				[
					'message' => \__( 'Backup entry kept; local archives removed where requested. Restore from remote remains available when remote copies exist.', 'backupridge' ),
				]
			);
			return;
		}

		// Delete log file (must happen before delete_job removes the option used by get_log_path).
		$log_path = $this->log_manager->get_log_path( $job_id );
		if ( \file_exists( $log_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting log for deleted backup.
			@\unlink( $log_path );
		} elseif ( ! empty( $job['backup_name'] ) ) {
			// Fallback: log may exist under the old display-name stem (no secret suffix,
			// written by versions before backup_name_stem was used as the log filename).
			$this->log_manager->delete_log_file( (string) $job['backup_name'] );
		}

		$this->task_manager->delete_job( $job_id );
		$this->lock_manager->release( $job_id );
		$this->lock_manager->clear_abort_flag( $job_id );

		$message = \__( 'Backup deleted.', 'backupridge' );
		if ( ! empty( $remote_delete_errors ) ) {
			$message = \__( 'Backup deleted. Some remote files could not be removed:', 'backupridge' ) . ' ' . implode( '; ', array_slice( $remote_delete_errors, 0, 5 ) );
		}

		$this->send_success( [ 'message' => $message ] );
	}

	/**
	 * Create StorageManager for remote delete (and restore download). Uses same deps as create_restore_engine.
	 *
	 * @since 1.0.0
	 *
	 * @return StorageManager
	 */
	private function create_storage_manager_for_delete(): StorageManager {
		$clock            = new SystemClock();
		$timeout          = new TimeoutManager( $clock );
		$resumption       = new ResumptionManager( $clock, $timeout, $this->lock_manager, false );
		$status_manager   = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$chunked_uploader = new ChunkedUploader( $resumption, $status_manager );
		return new StorageManager( $chunked_uploader, new Security() );
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function recursive_delete( string $dir ): void {
		if ( ! \is_dir( $dir ) ) {
			return;
		}
		$files = \glob( $dir . '/*', \GLOB_MARK );
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( \is_dir( $file ) ) {
				$this->recursive_delete( $file );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Direct file deletion required.
				@\unlink( $file );
			}
		}
		\rmdir( $dir );
	}

	/**
	 * Handle download_backup AJAX request.
	 *
	 * @return void
	 */
	public function handle_download_backup(): void {
		\backupridge_verify_download_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_download_request() at method top.
		$job_id = \sanitize_text_field( \wp_unslash( $_GET['job_id'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request() at method top.
		$part = \absint( $_GET['part'] ?? 0 );

		if ( empty( $job_id ) ) {
			\wp_die( \esc_html__( 'Missing job_id.', 'backupridge' ), 400 );
		}

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job || 'complete' !== ( $job['status'] ?? '' ) ) {
			\wp_die( \esc_html__( 'Job not found or not complete.', 'backupridge' ), 404 );
		}

		$archives = $job['archives'] ?? [];
		$archives = \array_values( \array_filter( $archives, 'is_string' ) );

		// Fallback: older jobs may have archive_path but not archives array.
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}

		if ( empty( $archives ) || ! isset( $archives[ $part ] ) ) {
			\wp_die( \esc_html__( 'Archive not found.', 'backupridge' ), 404 );
		}

		$path           = $archives[ $part ];
		$archives_count = \count( $archives );
		$resolved_path  = $this->resolve_local_archive_real_path( $path, $job, $part + 1, $archives_count );
		if ( false === $resolved_path ) {
			\wp_die( \esc_html__( 'Archive file not available.', 'backupridge' ), 404 );
		}

		$filename  = \basename( $resolved_path );
		$file_size = (int) \filesize( $resolved_path );

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long-running download stream.
		set_time_limit( 0 );

		// Discard only nested buffers (e.g. from plugins), not the caller's output buffer (tests, wp-admin).
		$ob_level_before = \ob_get_level();
		while ( \ob_get_level() > $ob_level_before ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
			if ( ! @\ob_end_clean() ) {
				break;
			}
		}

		if ( ! \headers_sent() ) {
			\header( 'Content-Type: application/zip' );
			\header( 'Content-Disposition: attachment; filename="' . \esc_attr( $filename ) . '"' );
			\header( 'Content-Length: ' . (string) $file_size );
			\header( 'Cache-Control: no-cache, must-revalidate' );
			\header( 'X-Accel-Buffering: no' );
			// Keep the download URL out of referrers and search indexes (M-1).
			\header( 'Referrer-Policy: no-referrer' );
			\header( 'X-Robots-Tag: noindex, nofollow' );
		}
		$this->set_download_token_cookie();

		$settings   = $this->settings_manager->get_all();
		$rate_limit = (int) ( $settings['download_rate_limit_kbs'] ?? 0 );
		$streamer   = new \BackupRidge\Admin\DownloadFileStreamer();
		$streamer->stream( $resolved_path, $file_size, $rate_limit );
		$this->exit_after_raw_response();
	}

	/**
	 * Handle prepare_direct_downloads AJAX request.
	 *
	 * Creates a temporary web-accessible directory with symlinks (or fallback
	 * proxy) to the backup archives, returning direct download URLs that the
	 * web server will serve without any PHP involvement during the transfer.
	 *
	 * POST: job_id, security (nonce).
	 *
	 * @since 1.20.12
	 *
	 * @return void
	 */
	public function handle_prepare_direct_downloads(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			\wp_send_json_error( [ 'message' => \__( 'Missing job_id.', 'backupridge' ) ], 400 );
		}

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job || 'complete' !== ( $job['status'] ?? '' ) ) {
			\wp_send_json_error( [ 'message' => \__( 'Job not found or not complete.', 'backupridge' ) ], 404 );
		}

		$archives = $job['archives'] ?? [];
		$archives = \array_values( \array_filter( $archives, 'is_string' ) );
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}
		if ( empty( $archives ) ) {
			\wp_send_json_error( [ 'message' => \__( 'No archives found for this backup.', 'backupridge' ) ], 404 );
		}

		$archives_count = \count( $archives );
		$archive_paths  = [];
		$part_index     = 0;
		foreach ( $archives as $path ) {
			++$part_index;
			$real_path = $this->resolve_local_archive_real_path( $path, $job, $part_index, $archives_count );
			if ( false !== $real_path ) {
				$archive_paths[] = $real_path;
			}
		}

		if ( empty( $archive_paths ) ) {
			\wp_send_json_error( [ 'message' => \__( 'No local archive files available for download.', 'backupridge' ) ], 404 );
		}

		$manager = new \BackupRidge\Admin\DirectDownloadManager();
		$result  = $manager->prepare( $archive_paths );

		if ( '' !== $result['error'] ) {
			\wp_send_json_error( [ 'message' => $result['error'] ], 500 );
		}

		\wp_send_json_success(
			[
				'urls'   => $result['urls'],
				'method' => $result['method'],
				'token'  => $result['token'],
			]
		);
	}

	/**
	 * Echo back a client-supplied download_token as a cookie so the browser
	 * can detect when the download response has arrived. The client polls
	 * document.cookie for the token to dismiss the "Preparing download…" toast.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function set_download_token_cookie(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified at handler entry.
		$token = isset( $_GET['download_token'] ) ? \sanitize_text_field( \wp_unslash( $_GET['download_token'] ) ) : '';
		if ( '' === $token || \strlen( $token ) > 64 ) {
			return;
		}
		// Short-lived, same-site, HTTP-only=false so JS can read it.
		\setcookie(
			'backupridge_download',
			$token,
			[
				'expires'  => time() + 120,
				'path'     => '/',
				'secure'   => \is_ssl(),
				'httponly' => false,
				'samesite' => 'Strict',
			]
		);
	}

	/**
	 * Handle get_download_file_list AJAX request (F-2: download modal file list).
	 *
	 * Returns per-file filename, size, size_formatted, status (local|remote_only|missing), part_number;
	 * and total_size, total_size_formatted.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 * @throws \WPDieException If nonce validation fails.
	 */
	public function handle_get_download_file_list(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( '' === $job_id ) {
			$this->send_error( \__( 'Missing job_id.', 'backupridge' ), 400 );
			return;
		}

		// Allow enough time for multi-part backup file list (filesize/manifest per part).
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional for long-running file-list request.
			@set_time_limit( 120 );
		}

		try {
			$this->handle_get_download_file_list_inner( $job_id );
		} catch ( \WPDieException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				backupridge_debug_log( 'get_download_file_list: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
			}
			$this->send_error( \__( 'Could not load file list. Please try again or check the backup.', 'backupridge' ), 500 );
		}
	}

	/**
	 * Inner logic for get_download_file_list (called from try-catch so we always return JSON).
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function handle_get_download_file_list_inner( string $job_id ): void {
		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job || 'complete' !== ( $job['status'] ?? '' ) ) {
			$this->send_error( \__( 'Job not found or not complete.', 'backupridge' ), 404 );
			return;
		}

		$archives = $job['archives'] ?? [];
		$archives = \array_values( \array_filter( $archives, 'is_string' ) );
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}
		if ( empty( $archives ) ) {
			$this->send_success(
				[
					'files'                => [],
					'total_size'           => 0,
					'total_size_formatted' => \function_exists( 'size_format' ) ? \size_format( 0, 2 ) : '0 B',
				]
			);
			return;
		}

		$backup_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $backup_dir ) {
			$this->send_error( \__( 'Invalid configuration.', 'backupridge' ), 500 );
			return;
		}

		$remote_archives = $job['remote_archives'] ?? [];
		if ( ! \is_array( $remote_archives ) ) {
			$remote_archives = [];
		}
		// Flatten to a set of basenames or paths that exist on at least one remote.
		$remote_paths_set = [];
		foreach ( $remote_archives as $paths ) {
			if ( \is_array( $paths ) ) {
				foreach ( $paths as $p ) {
					if ( \is_string( $p ) ) {
						$remote_paths_set[ $p ]              = true;
						$remote_paths_set[ \basename( $p ) ] = true;
					}
				}
			}
		}

		$files      = [];
		$total_size = 0;
		$part_index = 0;
		$part_count = count( $archives );
		$stem       = ! empty( $job['backup_name_stem'] ) ? (string) $job['backup_name_stem'] : '';
		foreach ( $archives as $path ) {
			++$part_index;
			$filename = \basename( $path );
			// Resolve path: support full paths or relative/basename stored in job.
			$real_path = \realpath( $path );
			if ( false === $real_path && '' !== $path && ! \preg_match( '#^[a-zA-Z]:[/\\\\]|^/#', $path ) ) {
				$candidate = $backup_dir . '/' . \ltrim( $path, '/' );
				$real_path = \realpath( $candidate );
			}
			if ( false === $real_path && '' !== $filename ) {
				$real_path = \realpath( $backup_dir . '/' . $filename );
			}
			// Fallback: job may store tmp paths (deleted after finalize) or mixed; resolve by stem + part index.
			if ( false === $real_path && '' !== $stem ) {
				$ext = \pathinfo( $path, PATHINFO_EXTENSION );
				if ( '' === $ext ) {
					$ext = 'zip';
				}
				$seq_suffix = $part_count > 1 ? '_' . \str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) : '';
				$candidate  = $backup_dir . '/' . $stem . $seq_suffix . '.' . $ext;
				$real_path  = \realpath( $candidate );
			}
			$is_local = false !== $real_path && \is_readable( $real_path ) && \str_starts_with( $real_path . '/', $backup_dir . '/' );
			if ( $is_local ) {
				$filename = \basename( $real_path );
			}
			$size = 0;
			if ( $is_local ) {
				$size        = (int) \filesize( $real_path );
				$total_size += $size;
				$status      = 'local';
			} else {
				$on_remote = isset( $remote_paths_set[ $path ] ) || isset( $remote_paths_set[ $filename ] );
				$status    = $on_remote ? 'remote_only' : 'missing';
			}
			$files[] = [
				'filename'         => $filename,
				'size'             => $size,
				'size_formatted'   => \function_exists( 'size_format' ) ? \size_format( $size, 2 ) : ( (string) $size . ' B' ),
				'status'           => $status,
				'part_number'     => $part_index,
			];
		}

		// When some parts are remote_only we don't have local sizes; use job total if available.
		$job_total = (int) ( $job['size_bytes'] ?? 0 );
		if ( 0 < $job_total && 0 === $total_size ) {
			$total_size = $job_total;
		}

		$this->send_success(
			[
				'files'                => $files,
				'total_size'           => $total_size,
				'total_size_formatted' => \function_exists( 'size_format' ) ? \size_format( $total_size, 2 ) : ( (string) $total_size . ' B' ),
			]
		);
	}

	/**
	 * Get BUR base directory for uploads.
	 *
	 * @return string
	 */
	private function get_backupridge_upload_base_dir(): string {
		if ( \function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$path = backupridge_get_default_local_backup_path();
			if ( '' !== $path ) {
				return $path;
			}
		}
		if ( \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir = \backupridge_get_uploads_basedir();
			return '' !== $basedir ? $basedir . '/backupridge' : '';
		}
		return '';
	}

	/**
	 * Resolve a job archive entry to a readable real path under the local backup directory.
	 *
	 * Matches handle_get_download_file_list_inner() so single-part downloads
	 * work when the job stores basenames, relative paths, or stem-based filenames.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $path                 Path as stored on the job.
	 * @param array<string, mixed> $job                  Job data (may include backup_name_stem).
	 * @param int                  $part_index_one_based 1-based index of this part within archives.
	 * @param int                  $part_count           Total number of archive parts.
	 *
	 * @return string|false Real path, or false if not found or outside backup directory.
	 */
	private function resolve_local_archive_real_path( string $path, array $job, int $part_index_one_based, int $part_count ): string|false {
		$backup_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $backup_dir ) {
			return false;
		}

		$filename  = \basename( $path );
		$real_path = \realpath( $path );
		if ( false === $real_path && '' !== $path && ! \preg_match( '#^[a-zA-Z]:[/\\\\]|^/#', $path ) ) {
			$candidate = $backup_dir . '/' . \ltrim( $path, '/' );
			$real_path = \realpath( $candidate );
		}
		if ( false === $real_path && '' !== $filename ) {
			$real_path = \realpath( $backup_dir . '/' . $filename );
		}

		$stem = ! empty( $job['backup_name_stem'] ) ? (string) $job['backup_name_stem'] : '';
		if ( false === $real_path && '' !== $stem ) {
			$ext = \pathinfo( $path, PATHINFO_EXTENSION );
			if ( '' === $ext ) {
				$ext = 'zip';
			}
			$seq_suffix = $part_count > 1 ? '_' . \str_pad( (string) $part_index_one_based, 3, '0', STR_PAD_LEFT ) : '';
			$candidate  = $backup_dir . '/' . $stem . $seq_suffix . '.' . $ext;
			$real_path  = \realpath( $candidate );
		}

		if ( false === $real_path || ! \is_readable( $real_path ) ) {
			return false;
		}

		if ( ! \str_starts_with( $real_path . '/', $backup_dir . '/' ) ) {
			return false;
		}

		return $real_path;
	}

	/**
	 * Handle upload_backup_chunk AJAX request (Plupload chunk receiver).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_upload_backup_chunk(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request(). Name from POST or from uploaded file.
		$filename = isset( $_POST['name'] ) ? \sanitize_file_name( \wp_unslash( $_POST['name'] ) ) : '';
		if ( '' === $filename && ! empty( $_FILES['file']['name'] ) ) {
			$filename = \sanitize_file_name( \wp_unslash( $_FILES['file']['name'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$chunk = \absint( $_POST['chunk'] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$chunks = \absint( $_POST['chunks'] ?? 0 );
		if ( '' === $filename || $chunks < 1 ) {
			$this->send_error( \__( 'Missing or invalid chunk parameters.', 'backupridge' ), 400 );
			return;
		}
		$chunk_path = '';
		// $_FILES['file']['tmp_name'] is a server-assigned filesystem path, not user input.
		// is_uploaded_file() validates it was uploaded via HTTP POST; sanitize_text_field() would
		// corrupt a filesystem path, so it is not applied. The path is only used to move the file.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is a server-set path; is_uploaded_file() validates provenance; sanitize_text_field would corrupt the path.
		if ( ! empty( $_FILES['file']['tmp_name'] ) && \is_uploaded_file( (string) $_FILES['file']['tmp_name'] ) ) {
			$chunk_path = (string) $_FILES['file']['tmp_name'];
		}
		if ( '' === $chunk_path ) {
			$this->send_error( \__( 'No chunk file received.', 'backupridge' ), 400 );
			return;
		}
		$backupridge_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $backupridge_dir ) {
			$this->send_error( \__( 'Upload directory not configured.', 'backupridge' ), 500 );
			return;
		}
		$handler = new \BackupRidge\Restore\ChunkedUploadHandler( $backupridge_dir );
		if ( ! $handler->validate_extension( $filename ) ) {
			$this->send_error( \__( 'Invalid file type. Only .zip and .wpress archives are supported.', 'backupridge' ), 400 );
			return;
		}
		$result_path = $handler->assemble_chunk( $filename, $chunk, $chunks, $chunk_path );
		\wp_send_json_success( [ 'path' => $result_path, 'chunk' => $chunk, 'chunks' => $chunks ] );
	}

	/**
	 * Handle upload_backup_finish AJAX request (finalize after all chunks uploaded).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_upload_backup_finish(): void {
		\backupridge_verify_ajax_request();
		$backupridge_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $backupridge_dir ) {
			$this->send_error( \__( 'Upload directory not configured.', 'backupridge' ), 500 );
			return;
		}
		$handler    = new \BackupRidge\Restore\ChunkedUploadHandler( $backupridge_dir );
		$upload_dir = $handler->get_upload_dir();
		$finalizer  = new \BackupRidge\Restore\UploadFinalizer();
		$result     = $finalizer->finalize( $upload_dir );

		$created_job_ids        = $this->register_uploaded_backup_sets( $result, $upload_dir );
		$result['created_jobs'] = $created_job_ids;
		\wp_send_json_success( $result );
	}

	/**
	 * Register uploaded backup sets into backup history and move files into backups directory.
	 *
	 * The Import Backup UI uploads archives into the protected uploads directory. To make them
	 * appear in Backup History (and be restorable via the normal "local" source), we move them
	 * into the standard backups directory and create a synthetic completed job for each set.
	 *
	 * @since 1.16.1
	 *
	 * @param array<string, mixed> $finalize_result Result from UploadFinalizer::finalize().
	 * @param string               $upload_dir      Full path to the protected uploads directory.
	 * @return array<int, string> List of created job IDs.
	 */
	private function register_uploaded_backup_sets( array $finalize_result, string $upload_dir ): array {
		if ( '' === $upload_dir || ! is_dir( $upload_dir ) ) {
			return [];
		}

		$groups = $finalize_result['groups'] ?? [];
		$files  = $finalize_result['files'] ?? [];
		if ( ! is_array( $groups ) || ! is_array( $files ) ) {
			return [];
		}

		$valid_by_name = [];
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$path  = $file['path'] ?? '';
			$valid = $file['valid'] ?? false;
			if ( is_string( $path ) && '' !== $path ) {
				$valid_by_name[ basename( $path ) ] = (bool) $valid;
			}
		}

		$backups_dir = '';
		if ( \function_exists( 'backupridge_get_backups_dir' ) ) {
			$backups_dir = \backupridge_get_backups_dir();
		} elseif ( \function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$base        = \backupridge_get_default_local_backup_path();
			$backups_dir = '' !== $base ? rtrim( $base, '/\\' ) . '/backups' : '';
		} elseif ( \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir     = \backupridge_get_uploads_basedir();
			$backups_dir = '' !== $basedir ? $basedir . '/backupridge/backups' : '';
		}
		if ( '' === $backups_dir ) {
			return [];
		}
		if ( ! is_dir( $backups_dir ) ) {
			\wp_mkdir_p( $backups_dir );
		}

		$created = [];
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group ) ) {
				continue;
			}

			// Unguessable archive-filename component (#973), matching the random suffix
			// plugin-generated backups already carry (see TaskManager::create_job()). Imported
			// archives otherwise keep the uploader's original (site/date-derived) filename,
			// which is guessable — the only defense on nginx, where the deny-all rules that
			// protect this dir on Apache/IIS do nothing. One suffix per group so all parts of a
			// split archive keep sharing a stem (derive_import_backup_stem() below).
			$import_suffix = \bin2hex( \random_bytes( 8 ) );

			$archive_paths = [];
			foreach ( $group as $name ) {
				if ( ! is_string( $name ) || '' === $name ) {
					continue;
				}
				if ( empty( $valid_by_name[ $name ] ) ) {
					continue;
				}

				$src = rtrim( $upload_dir, '/\\' ) . '/' . $name;
				if ( ! is_readable( $src ) || ! is_file( $src ) ) {
					continue;
				}

				$dest_name = $this->apply_import_filename_suffix( $name, $import_suffix );
				$dest      = rtrim( $backups_dir, '/\\' ) . '/' . $dest_name;
				if ( ! file_exists( $dest ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moving local uploaded archives into backups directory.
					@rename( $src, $dest );
				}

				if ( is_readable( $dest ) ) {
					$archive_paths[] = $dest;
				}
			}

			if ( empty( $archive_paths ) ) {
				continue;
			}

			$manifest          = $this->resolve_manifest_for_dataset( $archive_paths, $backups_dir );
			$backup_components = $this->components_from_manifest( $manifest );

			$stem       = $this->derive_import_backup_stem( $archive_paths );
			$display    = '' !== $stem ? $stem : __( 'Imported backup', 'backupridge' );
			$archive_ts = $this->derive_import_created_at( $archive_paths );

			$job = $this->task_manager->create_job(
				[
					'type'              => 'import',
					'status'            => 'complete',
					'backup_components' => $backup_components,
					'remote_destinations' => [ 'local' ],
					// See register_dataset_as_import_job() for why both timestamps use archive
					// mtime rather than import time (#429).
					'created_at'        => $archive_ts,
					'backup_start_time' => $archive_ts,
					'note'              => sprintf(
						/* translators: %s: imported backup name */
						__( 'Imported: %s', 'backupridge' ),
						$display
					),
				]
			);

			$job_id = $job['id'] ?? '';
			if ( is_string( $job_id ) && '' !== $job_id ) {
				$this->task_manager->update_job(
					$job_id,
					[
						'archives'      => $archive_paths,
						'storage'       => [ 'local' ],
						'backup_name'   => $display,
						'backup_name_stem' => $stem,
						// Persist the archive's own manifest (#722) so RestoreEngine can prefer
						// host_environment site_url/home_url/table_prefix over re-reading the
						// just-imported (possibly partially-failed) DB.
						'manifest'      => $manifest ?? [],
					]
				);
				$created[] = $job_id;
			}
		}

		return $created;
	}

	/**
	 * Handle cancel_upload AJAX request (clean up .part files).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_cancel_upload(): void {
		\backupridge_verify_ajax_request();
		$backupridge_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $backupridge_dir ) {
			\wp_send_json_success();
		}
		$handler = new \BackupRidge\Restore\ChunkedUploadHandler( $backupridge_dir );
		$handler->get_upload_dir();
		$handler->cleanup_part_files();
		\wp_send_json_success();
	}

	/**
	 * Handle preview_local_backups AJAX request (#464) — read-only scan of the local backup
	 * folders, classified per dataset, for the "Discover local backups" panel.
	 *
	 * Supersedes the old scan-and-register-everything-in-one-click behavior (#875 replaced that
	 * with a skip-and-report gate for foreign datasets; this finishes the job by porting the whole
	 * flow onto the same preview-then-act model the remote orphan panel already uses —
	 * {@see \BackupRidge\Admin\StorageAjaxHandler::handle_scan_remote_orphans()}). Nothing is
	 * written here; each returned item carries a `foreign` flag so the UI can offer the right
	 * per-dataset action, and {@see handle_register_local_backup()} re-derives everything
	 * server-side rather than trusting what this response carried.
	 *
	 * @since 1.36.0
	 *
	 * @return void
	 */
	public function handle_preview_local_backups(): void {
		\backupridge_verify_ajax_request();
		$this->send_success( $this->preview_local_backup_datasets() );
	}

	/**
	 * Handle register_local_backup AJAX request (#464) — register one previously-previewed local
	 * dataset as a completed `import` job.
	 *
	 * The dataset is re-located by re-scanning the local backup folders and matching on `stem`
	 * (never on client-supplied archive paths), the same discipline
	 * {@see \BackupRidge\Admin\StorageAjaxHandler::handle_adopt_remote_backup()} applies to remote
	 * group keys. A foreign-classified dataset always requires explicit confirmation — mirroring
	 * {@see \BackupRidge\Admin\StorageAjaxHandler::handle_adopt_foreign_backup()} — since, like the
	 * remote case, it's always a guess about who it belongs to, never a threshold to cross. Unlike
	 * remote adopt there is no retention-pool warning to fold in: `type => 'import'` jobs are
	 * excluded from local retention entirely (see
	 * {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}), so registering locally can never
	 * push a real backup out of the pool.
	 *
	 * @since 1.36.0
	 *
	 * @return void
	 */
	public function handle_register_local_backup(): void {
		\backupridge_verify_ajax_request();

		$stem = \sanitize_text_field( \wp_unslash( $_POST['stem'] ?? '' ) );
		if ( '' === $stem ) {
			$this->send_error( __( 'Missing stem.', 'backupridge' ), 400 );
			return;
		}

		$result = $this->register_local_backup_by_stem( $stem, ! empty( $_POST['confirmed'] ) );

		if ( isset( $result['error'] ) ) {
			$this->send_error( (string) $result['message'], (int) $result['code'] );
			return;
		}

		$this->send_success( $result );
	}

	/**
	 * Re-locate one previewed local dataset by stem and either register it or answer that
	 * confirmation is required — the testable body of {@see handle_register_local_backup()}
	 * (kept private and unit-tested via reflection, matching this class's existing convention for
	 * {@see preview_local_backup_datasets()}).
	 *
	 * @since 1.36.0
	 *
	 * @param string $stem      Dataset stem, as returned by {@see preview_local_backup_datasets()}.
	 * @param bool   $confirmed Whether the caller has already confirmed a foreign-dataset warning.
	 * @return array<string, mixed> On success: `job_id` + `message`. Foreign, unconfirmed:
	 *                              `requires_confirmation` + `message`. On failure: `error` => true,
	 *                              `message`, `code`.
	 */
	private function register_local_backup_by_stem( string $stem, bool $confirmed ): array {
		$dirs = $this->resolve_scan_dirs();
		if ( empty( $dirs ) ) {
			return [
				'error'   => true,
				'message' => __( 'Backup directory not configured.', 'backupridge' ),
				'code'    => 404,
			];
		}

		$service = new \BackupRidge\Restore\BackupDiscoveryService();
		$dataset = null;
		foreach ( $service->scan_dirs( $dirs ) as $candidate ) {
			$archive_paths = $candidate['archives'];
			if ( is_array( $archive_paths ) && $service->derive_import_backup_stem( $archive_paths ) === $stem ) {
				$dataset = $candidate;
				break;
			}
		}

		if ( null === $dataset ) {
			return [
				'error'   => true,
				'message' => __( 'This backup is no longer on disk — it may already have been added, or removed.', 'backupridge' ),
				'code'    => 409,
			];
		}

		$existing = $this->get_all_jobs_for_scan();
		if ( $service->is_dataset_registered( $dataset['archives'], $existing ) ) {
			return [
				'error'   => true,
				'message' => __( 'This backup is already in Backup History.', 'backupridge' ),
				'code'    => 409,
			];
		}

		$current_site_url = \function_exists( 'home_url' ) ? \home_url() : '';
		if ( $service->is_foreign_dataset( $dataset, $current_site_url ) && ! $confirmed ) {
			return [
				'requires_confirmation' => true,
				'message'               => __( 'This archive\'s name does not match this site\'s backups — it may belong to a different site, or this site used different filename settings when it was created. Only continue if you recognize this as your own backup.', 'backupridge' ),
			];
		}

		$job_id = $service->register_dataset( $this->task_manager, $dataset );
		if ( '' === $job_id ) {
			return [
				'error'   => true,
				'message' => __( 'Could not add this backup to Backup History.', 'backupridge' ),
				'code'    => 500,
			];
		}

		return [
			'job_id'  => $job_id,
			'message' => __( 'Backup added to Backup History.', 'backupridge' ),
		];
	}

	/**
	 * Resolve the standard scan directories: the protected uploads folder and the backups
	 * folder. Shared with `wp backupridge discover` (#776), which scans the same locations.
	 *
	 * @since 1.34.0
	 *
	 * @return array<int, string> Existing directories to scan (uploads first, then backups).
	 */
	public function resolve_scan_dirs(): array {
		$base_dir = $this->get_backupridge_upload_base_dir();
		if ( '' === $base_dir ) {
			return [];
		}

		$uploads_dir = rtrim( $base_dir, '/\\' ) . '/uploads';
		$backups_dir = \function_exists( 'backupridge_get_backups_dir' ) ? \backupridge_get_backups_dir() : ( rtrim( $base_dir, '/\\' ) . '/backups' );

		$dirs = [];
		if ( is_dir( $uploads_dir ) ) {
			$dirs[] = $uploads_dir;
		}
		if ( is_dir( $backups_dir ) ) {
			$dirs[] = $backups_dir;
		}

		return $dirs;
	}

	/**
	 * Scan both uploads/ and backups/ for datasets and build a read-only preview (#464): each
	 * unregistered dataset's stem (the key {@see handle_register_local_backup()} re-locates it
	 * by), display name, archive mtime, part count, total size, and whether its embedded manifest
	 * points at another site.
	 *
	 * @since 1.36.0 Replaces the old scan_and_register_unregistered_backup_datasets(), which wrote
	 *               immediately instead of previewing.
	 *
	 * @return array<string, mixed> Preview summary.
	 */
	private function preview_local_backup_datasets(): array {
		$dirs = $this->resolve_scan_dirs();
		if ( empty( $dirs ) ) {
			return [
				'items'   => [],
				'skipped' => 0,
				'message' => __( 'Backup directory not configured.', 'backupridge' ),
			];
		}

		$service  = new \BackupRidge\Restore\BackupDiscoveryService();
		$datasets = $service->scan_dirs( $dirs );
		if ( empty( $datasets ) ) {
			return [
				'items'   => [],
				'skipped' => 0,
				'message' => __( 'No backup datasets found.', 'backupridge' ),
			];
		}

		$existing         = $this->get_all_jobs_for_scan();
		$current_site_url = \function_exists( 'home_url' ) ? \home_url() : '';

		$items   = [];
		$skipped = 0;

		foreach ( $datasets as $dataset ) {
			$archive_paths = $dataset['archives'];
			if ( ! is_array( $archive_paths ) || empty( $archive_paths ) ) {
				continue;
			}

			if ( $service->is_dataset_registered( $archive_paths, $existing ) ) {
				++$skipped;
				continue;
			}

			$stem = $service->derive_import_backup_stem( $archive_paths );
			if ( '' === $stem ) {
				continue;
			}

			$items[] = [
				'stem'         => $stem,
				'display_name' => (string) $dataset['display_name'],
				'modified'     => $service->derive_import_created_at( $archive_paths ),
				'part_count'   => count( $archive_paths ),
				'total_size'   => $this->calculate_dataset_total_size( $archive_paths ),
				'foreign'      => $service->is_foreign_dataset( $dataset, $current_site_url ),
			];
		}

		return [
			'items'   => $items,
			'skipped' => $skipped,
		];
	}

	/**
	 * Sum the on-disk size of a dataset's archive parts, for the Discover preview's size column
	 * (#464). Best-effort: an unreadable part contributes 0 rather than failing the whole preview.
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @return int Total size in bytes.
	 */
	private function calculate_dataset_total_size( array $archive_paths ): int {
		$total = 0;
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) ) {
				continue;
			}
			$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort; unreadable files contribute 0.
			if ( false !== $size ) {
				$total += $size;
			}
		}
		return $total;
	}

	/**
	 * Get all existing jobs for scan comparisons.
	 *
	 * In production, jobs are discovered via TaskManager::list_jobs() (DB query).
	 * In unit tests, `$wpdb` may be unavailable; the test harness provides `OptionsStore`
	 * to list options by prefix.
	 *
	 * @since 1.16.1
	 *
	 * @return array<int, array<string, mixed>> Job arrays.
	 */
	private function get_all_jobs_for_scan(): array {
		if ( class_exists( 'OptionsStore' ) ) {
			$keys = \OptionsStore::get_keys_with_prefix( 'backupridge_job_' );
			$jobs = [];
			foreach ( $keys as $key ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				$job_id = str_replace( 'backupridge_job_', '', $key );
				$job    = $this->task_manager->get_job( $job_id );
				if ( is_array( $job ) ) {
					$jobs[] = $job;
				}
			}
			return $jobs;
		}

		$existing_jobs = $this->task_manager->list_jobs( 1, 9999 );
		return is_array( $existing_jobs['jobs'] ?? null ) ? $existing_jobs['jobs'] : [];
	}

	/**
	 * Resolve the full backupridge manifest for a dataset (#722).
	 *
	 * Priority:
	 * - ZIP archive manifest (`backupridge-manifest.json` at the archive root)
	 * - Sidecar `{stem}_manifest.json` in the same directory
	 *
	 * Returns the whole parsed manifest (not just `backup_components`) so callers can
	 * persist it on the job and let RestoreEngine prefer its `host_environment`
	 * site_url/home_url/table_prefix over re-reading the just-imported DB.
	 *
	 * @since 1.16.1
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @param string             $dir          Directory for sidecar manifest lookup.
	 * @return array<string, mixed>|null Parsed manifest, or null when unavailable.
	 */
	private function resolve_manifest_for_dataset( array $archive_paths, string $dir ): ?array {
		// ZIP archives embed backupridge-manifest.json at the root.
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || '' === $path || ! preg_match( '/\.zip$/i', $path ) ) {
				continue;
			}

			$zip_manifest = $this->read_zip_manifest( $path );
			if ( is_array( $zip_manifest ) ) {
				return $zip_manifest;
			}
		}

		$first = $archive_paths[0] ?? '';
		$stem  = $this->guess_dataset_stem_from_filename( basename( (string) $first ) );
		if ( '' !== $stem ) {
			$sidecar = rtrim( $dir, '/\\' ) . '/' . $stem . '_manifest.json';
			if ( is_readable( $sidecar ) ) {
				$decoded = json_decode( (string) file_get_contents( $sidecar ), true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}

		return null;
	}

	/**
	 * Detect backup components from a resolved manifest.
	 *
	 * Fallback: assume all components available (best-effort for manual uploads, or
	 * archives whose manifest doesn't declare `backup_components`/`components`).
	 *
	 * @since 1.16.1
	 *
	 * @param array<string, mixed>|null $manifest Manifest resolved via resolve_manifest_for_dataset().
	 * @return array<string, bool> Component map.
	 */
	private function components_from_manifest( ?array $manifest ): array {
		$all_true  = [
			'database'         => true,
			'themes'           => true,
			'plugins'          => true,
			'mu_plugins'       => true,
			'uploads'          => true,
			'wp_content_other' => true,
			'wp_core'          => true,
		];
		$all_false = [
			'database'         => false,
			'themes'           => false,
			'plugins'          => false,
			'mu_plugins'       => false,
			'uploads'          => false,
			'wp_content_other' => false,
			'wp_core'          => false,
		];

		if ( is_array( $manifest ) ) {
			$from = $manifest['backup_components'] ?? $manifest['components'] ?? null;
			if ( is_array( $from ) ) {
				return $this->normalize_component_map( $from, $all_false );
			}
		}

		return $all_true;
	}

	/**
	 * Normalize a component map against known keys.
	 *
	 * @since 1.16.1
	 *
	 * @param array<int|string, mixed> $raw Raw component array (associative map, or a list of component-key strings).
	 * @param array<string, bool>      $defaults Default map (also defines allowed keys).
	 * @return array<string, bool> Normalized map.
	 */
	private function normalize_component_map( array $raw, array $defaults ): array {
		$out = $defaults;

		// Manifest sometimes encodes components as a list of component keys. Compare the actual
		// keys against a 0-based sequence directly rather than (int)-casting each key: casting a
		// non-numeric string key (e.g. 'database') truncates to 0, which spuriously matches
		// index 0 whenever $raw has exactly one entry, misreading an associative single-component
		// override as a list and silently discarding it (#776).
		$is_list = array_keys( $raw ) === range( 0, count( $raw ) - 1 );
		if ( $is_list ) {
			foreach ( $raw as $value ) {
				if ( is_string( $value ) && array_key_exists( $value, $defaults ) ) {
					$out[ $value ] = true;
				}
			}
			return $out;
		}

		// Otherwise treat as an associative map of booleans.
		foreach ( array_keys( $defaults ) as $k ) {
			if ( array_key_exists( $k, $raw ) ) {
				$out[ $k ] = (bool) $raw[ $k ];
			}
		}

		return $out;
	}

	/**
	 * Read an embedded backupridge-manifest.json from a ZIP archive.
	 *
	 * @since 1.16.1
	 *
	 * @param string $zip_path Path to ZIP file.
	 * @return array<string, mixed>|null Parsed manifest array.
	 */
	private function read_zip_manifest( string $zip_path ): ?array {
		if ( ! is_readable( $zip_path ) ) {
			return null;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}

		$zip = new \ZipArchive();
		$res = $zip->open( $zip_path, \ZipArchive::RDONLY );
		if ( true !== $res ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
		$num_files = $zip->numFiles;
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}

			$name = (string) $stat['name'];
			if ( '' === $name ) {
				continue;
			}

			$normalized = \trim( \str_replace( '\\', '/', $name ), '/' );
			if ( 'backupridge-manifest.json' !== $normalized ) {
				continue;
			}

			$content = $zip->getFromIndex( $i );
			$zip->close();
			if ( false === $content ) {
				return null;
			}
			$decoded = json_decode( (string) $content, true );
			return is_array( $decoded ) ? $decoded : null;
		}

		$zip->close();
		return null;
	}

	/**
	 * Guess dataset stem from a part filename.
	 *
	 * Matches the filename template `${stem}_${NNN}.zip` and returns `stem`. Also strips
	 * a bare `.wpress` extension (#1225): AIOWM exports never split into `_NNN` parts, so
	 * only the single-file case applies there.
	 *
	 * @since 1.16.1
	 *
	 * @param string $filename Archive filename.
	 * @return string Stem or empty string.
	 */
	private function guess_dataset_stem_from_filename( string $filename ): string {
		if ( preg_match( '/^(?P<stem>.+)_\d{3}\.zip$/i', $filename, $m ) ) {
			return (string) $m['stem'];
		}
		$stem = preg_replace( '/\.(?:zip|wpress)$/i', '', $filename );
		return is_string( $stem ) ? $stem : '';
	}

	/**
	 * Insert a random suffix into an uploaded archive's filename before moving it into the
	 * backups directory (#973).
	 *
	 * Preserves the two grouping conventions {@see UploadFinalizer::normalize_backup_set_key()}
	 * understands so the suffixed name still groups and stems correctly downstream (this class's
	 * own {@see derive_import_backup_stem()} and {@see StorageManager::derive_retention_run_key()}
	 * both key on the `{stem}_NNN.zip` / `{stem}.zip` shapes):
	 *
	 * - split parts `{stem}_NNN.zip`   -> `{stem}-{suffix}_NNN.zip`
	 * - legacy split parts `{stem}.partN(_).zip` -> `{stem}-{suffix}.partN(_).zip`
	 * - unsplit `{stem}.zip`           -> `{stem}-{suffix}.zip`
	 * - unsplit `{stem}.wpress`        -> `{stem}-{suffix}.wpress` (#1225: AIOWM exports
	 *   never split into `_NNN`/`.partN` parts, so only this last pattern applies to them,
	 *   but the extension is matched in all three so a `.wpress` name never falls through
	 *   to the bare `{filename}-{suffix}` case below, which would append the suffix after
	 *   the extension and break the file's format detection.)
	 *
	 * @since 1.41.0
	 *
	 * @param string $filename Original uploaded basename.
	 * @param string $suffix   Random suffix shared by every file in the dataset's group.
	 * @return string Suffixed basename.
	 */
	private function apply_import_filename_suffix( string $filename, string $suffix ): string {
		if ( preg_match( '/^(?P<stem>.+)_(?P<idx>\d{3})\.(?P<ext>zip|wpress)$/i', $filename, $m ) ) {
			return $m['stem'] . '-' . $suffix . '_' . $m['idx'] . '.' . $m['ext'];
		}

		if ( preg_match( '/^(?P<stem>.+)(?P<part>\.part\d+_?)\.(?P<ext>zip|wpress)$/i', $filename, $m ) ) {
			return $m['stem'] . '-' . $suffix . $m['part'] . '.' . $m['ext'];
		}

		if ( preg_match( '/^(?P<stem>.+)\.(?P<ext>zip|wpress)$/i', $filename, $m ) ) {
			return $m['stem'] . '-' . $suffix . '.' . $m['ext'];
		}

		return $filename . '-' . $suffix;
	}

	/**
	 * Derive the canonical `backup_name_stem` for an adopted/imported dataset.
	 *
	 * Routes through {@see StorageManager::derive_retention_run_key()} — the same helper
	 * {@see StorageManager::get_retention_run_key_from_identifier()} uses to group remote
	 * files into backup runs — so an adopted archive's stem always matches the run key
	 * retention computes for it. Before this fix the two adopters each computed the stem a
	 * different, incompatible way (#429 item 3), so a backup adopted via the upload path was
	 * classified as an orphan against its own archives on every retention pass.
	 *
	 * @since 1.30.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths (parts share one stem).
	 * @return string Canonical stem, or empty string if no usable path is present.
	 */
	private function derive_import_backup_stem( array $archive_paths ): string {
		$first = $archive_paths[0] ?? '';
		if ( ! is_string( $first ) || '' === $first ) {
			return '';
		}
		return StorageManager::derive_retention_run_key( basename( $first ) );
	}

	/**
	 * Derive the `created_at` timestamp for an adopted/imported job from its archive files'
	 * actual mtimes, rather than the moment it was adopted (#429 item 2).
	 *
	 * Retention sorts oldest-first on `created_at`, so stamping "now" makes a years-old
	 * adopted archive sort as the site's newest backup — it is pruned last while genuinely
	 * newer backups are deleted ahead of it, and local retention's ordering then disagrees
	 * with remote retention (which sorts on the provider's real `modified` time for the same
	 * archive). Uses the oldest part's mtime so a multi-part archive's timestamp reflects when
	 * the run started, not when its last part happened to be written.
	 *
	 * @since 1.30.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @return int Unix timestamp; falls back to the current time if no mtime is readable.
	 */
	private function derive_import_created_at( array $archive_paths ): int {
		$oldest = null;
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || '' === $path ) {
				continue;
			}
			$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort; missing/unreadable files fall back below.
			if ( false === $mtime ) {
				continue;
			}
			if ( null === $oldest || $mtime < $oldest ) {
				$oldest = $mtime;
			}
		}
		return null !== $oldest ? $oldest : \time();
	}
}
