<?php
/**
 * Task manager for backup jobs
 *
 * Manages job creation, state transitions, and persistence.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

use BackupRidge\Utils\HostPerformanceProfile;
use BackupRidge\Utils\OptionPersistence;

/**
 * Task manager class
 */
class TaskManager {
	/**
	 * Valid state transitions
	 *
	 * @var array<string, array<string>>
	 */
	private const VALID_TRANSITIONS = [
		'queued'                  => [ 'pending', 'aborted' ],
		'pending'                 => [ 'running', 'aborted' ],
		'running'                 => [ 'complete', 'complete_with_warnings', 'failed', 'aborted' ],
		'failed'                  => [ 'running', 'queued' ],
		'complete'                => [],
		// Not terminal: a backup whose offsite copy failed can be pushed to the destination that
		// failed without re-running the whole backup, which re-enters the upload phase (#600).
		'complete_with_warnings'  => [ 'running', 'queued' ],
		'aborted'                 => [],
	];

	/**
	 * Create a new backup job
	 *
	 *
	 * @param array<string, mixed> $data Job data.
	 * @return array<string, mixed> Created job array.
	 */
	public function create_job( array $data ): array {
		// Uniqueness: backupridge-YYYYMMDD-HHMMSS; append -1, -2, … if another job exists for the same second.
		$base   = 'backupridge-' . \gmdate( 'Ymd-His' );
		$job_id = $base;
		$n      = 0;
		while ( false !== \get_option( 'backupridge_job_' . $job_id, false ) ) {
			++$n;
			$job_id = $base . '-' . (string) $n;
		}

		$settings         = \get_option( 'backupridge_settings', [] );
		$initial_interval = (int) ( $settings['resume_interval_initial'] ?? 120 );
		$initial_interval = max( 60, min( 900, $initial_interval ) );

		// A fresh cross-job measurement of this host's real execution window (#520) beats
		// the configured/default initial interval: it comes from actual watchdog rescues
		// and slice hand-offs on this exact host, so a new job does not start optimistic
		// and re-lose the first slice(s) re-learning what a prior job already discovered.
		// Absent or stale, fall back to the configured value exactly as before.
		//
		// Two measurements, taken in bound order (#726). A tolerated window raises the
		// starting budget -- prior slices ran that long and handed off, so there is no
		// reason to start below it -- and an observed kill then overrides it outright,
		// because only the kill can cost this job a slice.
		$tolerated_window = HostPerformanceProfile::get_fresh_tolerated_window_seconds();
		if ( null !== $tolerated_window ) {
			$initial_interval = max( 60, min( 900, max( $initial_interval, $tolerated_window ) ) );
		}

		$measured_kill_window = HostPerformanceProfile::get_fresh_kill_window_seconds();
		if ( null !== $measured_kill_window ) {
			$initial_interval = max( 60, min( 900, $measured_kill_window ) );
		}

		// Token used to authenticate non-logged-in loopback requests to resume a backup.
		// WordPress nonces are user-specific, so resumptions that run as nopriv (self-call, cron) need a job-scoped token.
		$resume_token = \function_exists( 'wp_generate_password' )
			? \wp_generate_password( 24, false, false )
			: \bin2hex( \random_bytes( 16 ) );

		$snapshot = ( ! empty( $data['settings_snapshot'] ) && is_array( $data['settings_snapshot'] ) )
			? $data['settings_snapshot']
			: $settings;

		$backup_start_time = \time();
		$template_engine   = new FilenameTemplate();
		$backup_name_stem  = null;


		if ( null === $backup_name_stem ) {
			$prefix_key       = $snapshot['filename_prefix'] ?? $settings['filename_prefix'] ?? (string) \BackupRidge\Admin\SettingsManager::get_defaults()['filename_prefix'];
			$prefix           = $template_engine->resolve_prefix( $prefix_key, null, null );
			$backup_name_stem = $template_engine->build_backup_stem( $prefix, $backup_start_time );
		}

		// Unguessable archive-filename component (C-1). Backups live under a web-accessible
		// uploads path; a random suffix makes archive URLs non-enumerable even where the
		// directory deny rules do not apply (e.g. nginx ignores .htaccess). Baked into
		// backup_name_stem (the on-disk filename stem, used consistently by archiving,
		// download matching, and orphan cleanup) but kept out of backup_name so the
		// dashboard label stays clean.
		FilenamePrefixHistory::record_from_stem( $backup_name_stem );

		$archive_secret    = \bin2hex( \random_bytes( 8 ) );
		$display_name      = $backup_name_stem;
		$backup_name_stem .= '-' . $archive_secret;

		$job = [
			'id'                   => $job_id,
			'type'                 => $data['type'] ?? 'manual',
			'status'               => $data['status'] ?? 'pending',
			'current_phase'         => 'init',
			'backup_components'    => $data['backup_components'] ?? [],
			'remote_destinations'  => $data['remote_destinations'] ?? [],
			'schedule_id'          => $data['schedule_id'] ?? null,
			'note'                 => $data['note'] ?? '',
			// Set only for `type => 'pre_update'` jobs (#780): the update(s) this snapshot
			// protects (targets, initiator, request time), read back by the rollback UI
			// (#783) to render "Plugin X 1.2.3 → 1.3.0".
			'update_metadata'      => $data['update_metadata'] ?? null,
			// Set only for `type => 'pre_migration'` jobs (#323): the incoming push migration
			// this restore point protects (migration_id, source_url, request time), read back
			// by MigrationRestoreRunner to resume the migration once the snapshot lands.
			'migration_metadata'   => $data['migration_metadata'] ?? null,
			'resume_token'        => $resume_token,
			'created_at'            => \time(),
			'updated_at'            => \time(),
			'resumption_count'      => 0,
			// Restarts forced by the watchdog after a host kill, i.e. slices that never
			// reached a scheduled hand-off (#700). Kept separate from resumption_count
			// so the completion summary can report both.
			'unscheduled_restart_count' => 0,
			'resume_interval'       => $initial_interval,
			'settings_snapshot'    => $snapshot,
			'backup_name_stem'     => $backup_name_stem,
			'archive_secret'       => $archive_secret,
			'backup_start_time'    => $backup_start_time,
			'backup_name'          => $display_name,
			// Stamped so a resumption slice can detect it is running under a different
			// plugin version than the one that wrote the checkpoints it is about to trust
			// (#523/#516) and re-validate their structure instead of assuming compatibility.
			'plugin_version'       => \defined( 'BACKUPRIDGE_VERSION' ) ? (string) \BACKUPRIDGE_VERSION : '',
		];

		if ( array_key_exists( 'scheduled_for', $data ) ) {
			$job['scheduled_for'] = $data['scheduled_for'];
		}
		if ( array_key_exists( 'queued_at', $data ) ) {
			$job['queued_at'] = $data['queued_at'];
		}
		if ( array_key_exists( 'source_fingerprint', $data ) ) {
			$job['source_fingerprint'] = $data['source_fingerprint'];
		}
		// Callers importing/adopting a pre-existing archive (#429) know its true archive
		// time (e.g. filemtime(), or a provider's reported mtime) and must be able to override
		// the default "now" on both timestamps, since retention orders runs by them and a stale
		// value would misorder the backup.
		//
		// Both are needed, not just created_at: the two retention paths read different fields.
		// Local retention (Scheduler::cleanup_old_backups()) never sees adopted rows at all — it
		// filters out `type === 'import'` — but remote retention does, and
		// StorageManager::get_complete_job_run_map() takes `backup_start_time` in preference to
		// `created_at`. Leaving backup_start_time at "now" therefore makes a years-old adopted
		// archive the newest run in the *remote* pool, so it is pruned last while genuinely newer
		// backups are deleted ahead of it — the same #429 defect one field over (#462/#716).
		if ( array_key_exists( 'created_at', $data ) ) {
			$job['created_at'] = $data['created_at'];
		}
		if ( array_key_exists( 'backup_start_time', $data ) ) {
			$job['backup_start_time'] = (int) $data['backup_start_time'];
		}

		OptionPersistence::persist_with_retry( 'backupridge_job_' . $job_id, $job, false );
		\do_action( 'backupridge_backup_started', $job_id, $job );

		return $job;
	}

	/**
	 * Get a job by ID
	 *
	 * Read the row directly so dispatch and phase boundaries see the persisted job.
	 * A request's option caches can still hold an older or missing job, including
	 * across a database restore that replaced the options table (#297, #1566).
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed>|null Job array or null if not found.
	 */
	public function get_job( string $job_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dispatch must read the persisted job even when the request's option caches are stale.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'backupridge_job_' . $job_id ) );
		$job = is_string( $raw ) ? \maybe_unserialize( $raw ) : null;
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Update only the supplied job fields.
	 *
	 * @param string               $job_id Job ID.
	 * @param array<string, mixed> $data Changed fields.
	 * @param string[]             $skip_statuses Leave jobs in these states alone.
	 * @return void
	 */
	public function update_job( string $job_id, array $data, array $skip_statuses = [] ): void {
		OptionPersistence::patch_array(
			'backupridge_job_' . $job_id,
			static function ( ?array $job ) use ( $data, $skip_statuses ): ?array {
				if ( null === $job || in_array( $job['status'] ?? '', $skip_statuses, true ) ) {
					return null;
				}
				$data['updated_at'] = \time();
				return $data;
			}
		);
	}

	/**
	 * Pin a job's backup so it is excluded from every automatic retention path (#421).
	 *
	 * Delegates the authoritative state to {@see PinManager} (keyed by archive stem, not job
	 * ID) and mirrors it onto the job record's `pinned` flag for UI display only.
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed>|null Updated job array, or null if the job or its stem could not be resolved.
	 */
	public function pin_job( string $job_id ): ?array {
		return $this->set_job_pinned( $job_id, true );
	}

	/**
	 * Unpin a job's backup so it is again eligible for normal automatic retention (#421).
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed>|null Updated job array, or null if the job or its stem could not be resolved.
	 */
	public function unpin_job( string $job_id ): ?array {
		return $this->set_job_pinned( $job_id, false );
	}

	/**
	 * Set the pinned state for a job: updates the authoritative {@see PinManager} stem registry
	 * and mirrors the flag onto the job record.
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID.
	 * @param bool   $pinned True to pin, false to unpin.
	 * @return array<string, mixed>|null Updated job array, or null if the job or its stem could not be resolved.
	 */
	private function set_job_pinned( string $job_id, bool $pinned ): ?array {
		$job = $this->get_job( $job_id );
		if ( null === $job ) {
			return null;
		}

		$stem = '';
		if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
			$stem = $job['backup_name_stem'];
		} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
			$stem = $job['backup_name'];
		}
		if ( '' === $stem ) {
			return null;
		}

		if ( $pinned ) {
			PinManager::pin_stem( $stem );
		} else {
			PinManager::unpin_stem( $stem );
		}

		$this->update_job( $job_id, [ 'pinned' => $pinned ] );
		return $this->get_job( $job_id );
	}

	/**
	 * Transition job status
	 *
	 *
	 * @param string      $job_id       Job ID.
	 * @param string      $new_status   New status.
	 * @param string|null $error_message Optional error message when transitioning to 'failed'.
	 * @return bool Whether the stored status changed.
	 * @throws \RuntimeException If transition is invalid.
	 */
	public function transition_status( string $job_id, string $new_status, ?string $error_message = null ): bool {
		$already_current = false;
		$previous        = OptionPersistence::patch_array(
			'backupridge_job_' . $job_id,
			function ( ?array $job ) use ( $job_id, $new_status, $error_message, &$already_current ): ?array {
				if ( null === $job ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal diagnostic.
					throw new \RuntimeException( "Job not found: {$job_id}" );
				}

				$old_status = $job['status'] ?? 'pending';
				if ( $old_status === $new_status ) {
					$already_current = true;
					return null;
				}
				if ( ! $this->is_valid_transition( $old_status, $new_status ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal diagnostic.
					throw new \RuntimeException( "Invalid transition: {$old_status} → {$new_status}" );
				}

				$now  = \time();
				$data = [
					'status'       => $new_status,
					'updated_at'   => $now,
					// Only actual transitions move the status timestamp used by duration displays (#800).
					'completed_at' => $now,
				];
				if ( 'failed' === $new_status && null !== $error_message ) {
					$data['error_message'] = $error_message;
				}
				return $data;
			}
		);

		if ( $already_current && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( "Job {$job_id} already has status {$new_status}; skipping transition." );
		}
		if ( null === $previous ) {
			return false;
		}

		\do_action( 'backupridge_backup_status_changed', $job_id, $previous['status'] ?? 'pending', $new_status );
		return true;
	}

	/**
	 * List all jobs with pagination
	 *
	 *
	 * @param int $page     Page number (1-based).
	 * @param int $per_page Items per page.
	 * @return array<string,mixed> Array with 'jobs', 'total', 'page', 'per_page'.
	 */
	public function list_jobs( int $page = 1, int $per_page = 20 ): array {
		global $wpdb;

		// Get all job option names.
		$jobs = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan on wp_options has no WP API equivalent; caching would return stale job lists during active backup runs.
		$results = $wpdb->get_results(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'backupridge_job_%'",
			ARRAY_A
		);

		foreach ( $results as $row ) {
			$job_id = str_replace( 'backupridge_job_', '', $row['option_name'] );
			$job    = $this->get_job( $job_id );
			if ( $job ) {
				$jobs[] = $job;
			}
		}

		// Sort by created_at descending.
		usort(
			$jobs,
			function ( $a, $b ) {
				return ( $b['created_at'] ?? 0 ) <=> ( $a['created_at'] ?? 0 );
			}
		);

		$total = count( $jobs );
		$start = ( $page - 1 ) * $per_page;
		$jobs  = array_slice( $jobs, $start, $per_page );

		return [
			'jobs'     => $jobs,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		];
	}

	/**
	 * Resolve the incremental mode of a job as a canonical role.
	 *
	 * `backup_type` is overloaded (#346): scheduling uses it for scope
	 * (`files+db`|`files`|`db`) while older jobs also stored the incremental mode
	 * (`full`|`incremental`) under it. The canonical field is now `incremental_role`
	 * (`full`|`differential`). This shim reads the new field when present and falls
	 * back to the legacy `backup_type` mode for jobs persisted before the rename, so
	 * retention, restore, and the history UI never have to branch on job age.
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return string 'full' or 'differential'.
	 */
	public static function get_incremental_role( array $job ): string {
		$role = isset( $job['incremental_role'] ) ? (string) $job['incremental_role'] : '';
		if ( 'full' === $role || 'differential' === $role ) {
			return $role;
		}

		// Legacy shim: pre-#346 jobs stored the mode under backup_type.
		$legacy = isset( $job['backup_type'] ) ? (string) $job['backup_type'] : '';
		return 'incremental' === $legacy ? 'differential' : 'full';
	}

	/**
	 * Whether a job is a differential (incremental) backup, via the canonical role (#346).
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool
	 */
	public static function is_differential_job( array $job ): bool {
		return 'differential' === self::get_incremental_role( $job );
	}

	/**
	 * Get backup_name_stem values for complete "full" baseline jobs that a surviving
	 * differential still depends on, so retention never prunes a baseline out from under it.
	 *
	 * Differential model (#344/#341): a restore needs exactly two archives — the baseline
	 * and the chosen differential — so retention only has to protect the *current baseline
	 * of each stream* while a differential in that same stream still points at it via
	 * `incremental_baseline_id`. Differentials are independently prunable; a baseline becomes
	 * eligible for pruning once a newer baseline supersedes it and its dependents are gone.
	 *
	 * Precise per-stream protection is used for jobs tagged with `incremental_baseline_id`
	 * (post-#341), and only while that differential still has a surviving archive -- local or
	 * remote (#1194); a fileless differential record can no longer be restored, so it must not
	 * keep pinning its baseline. Pre-#341 legacy increments (no baseline id) fall back to the
	 * original time-ordered "protect the nearest earlier full" heuristic (#328) — over-protecting
	 * at worst, which is always safe. Consumers: Scheduler (retention), StorageManager (remote
	 * prune), BackupListAjaxHandler (manual delete, #343).
	 *
	 * @since 1.29.0
	 *
	 * @return array<int, string> Baseline stems that must not be pruned while a dependent exists.
	 */
	public function get_protected_baseline_stems(): array {
		return array_keys( $this->get_protected_baseline_details() );
	}

	/**
	 * Same protection set as {@see get_protected_baseline_stems()}, but keyed with the
	 * timestamp of the (newest, if more than one) differential that establishes protection for
	 * each baseline stem -- used to label a transitively-retained baseline distinctly in the
	 * retention preview instead of folding it into the generic "protected" reason (#416).
	 *
	 * @since 1.36.0
	 *
	 * @return array<string, int> Protected baseline stem => backup_start_time (or created_at)
	 *                            of the dependent differential that protects it.
	 */
	public function get_protected_baseline_details(): array {
		$result = $this->list_jobs( 1, 1000 );
		$jobs   = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];

		$complete   = [];
		$stem_by_id = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$status = $job['status'] ?? '';
			if ( 'complete' !== $status && 'complete_with_warnings' !== $status ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem ) {
				continue;
			}
			$id = isset( $job['id'] ) ? (string) $job['id'] : '';
			if ( '' !== $id ) {
				$stem_by_id[ $id ] = $stem;
			}
			$complete[] = [
				'id'          => $id,
				'stem'        => $stem,
				'time'        => (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 ),
				'role'        => self::get_incremental_role( $job ),
				'baseline_id' => isset( $job['incremental_baseline_id'] ) ? (string) $job['incremental_baseline_id'] : '',
				'has_archive' => self::job_has_any_archive( $job ),
			];
		}

		$protected = [];

		// Precise per-stream protection: a surviving differential protects exactly the
		// baseline job it points at (#341). A baseline whose id equals its own baseline_id
		// (a full run tags itself) does not self-protect — only a *differential* dependent does.
		// When more than one differential depends on the same baseline, attribute protection to
		// the newest one (#416) — the most relevant "required by" date to surface to the user.
		// A differential also must still be restorable-in-principle -- i.e. it has at least one
		// surviving archive, local or remote -- or the "protection" is inverted: the record that
		// justifies keeping the baseline can no longer itself be restored (#1194). Fileless
		// differentials arise from the job-start local prune (#1101), "delete local after
		// upload" (#627), or remote retention clearing remote_archives (#1105).
		foreach ( $complete as $entry ) {
			if ( 'differential' !== $entry['role'] || '' === $entry['baseline_id'] || ! $entry['has_archive'] ) {
				continue;
			}
			if ( ! isset( $stem_by_id[ $entry['baseline_id'] ] ) ) {
				continue;
			}
			$stem = $stem_by_id[ $entry['baseline_id'] ];
			if ( ! isset( $protected[ $stem ] ) || $entry['time'] > $protected[ $stem ] ) {
				$protected[ $stem ] = $entry['time'];
			}
		}

		// Legacy fallback for pre-#341 increments that carry no baseline id: protect the
		// nearest earlier full in time order, as before (#328).
		$has_legacy = false;
		foreach ( $complete as $entry ) {
			if ( 'differential' === $entry['role'] && '' === $entry['baseline_id'] ) {
				$has_legacy = true;
				break;
			}
		}
		if ( $has_legacy ) {
			usort(
				$complete,
				static function ( array $a, array $b ): int {
					return $a['time'] <=> $b['time'];
				}
			);
			$current_baseline = null;
			foreach ( $complete as $entry ) {
				if ( 'differential' === $entry['role'] && '' === $entry['baseline_id'] ) {
					if ( null !== $current_baseline ) {
						if ( ! isset( $protected[ $current_baseline ] ) || $entry['time'] > $protected[ $current_baseline ] ) {
							$protected[ $current_baseline ] = $entry['time'];
						}
					}
					continue;
				}
				if ( 'full' === $entry['role'] ) {
					$current_baseline = $entry['stem'];
				}
			}
		}

		return $protected;
	}

	/**
	 * Whether a job still has at least one surviving archive -- a local file on disk or a
	 * non-empty `remote_archives` map -- i.e. it is restorable-in-principle. Mirrors the
	 * fileless condition `BackupListAjaxHandler::format_job_for_display()` already computes
	 * for the History "No files" display (#1106), reused here to gate baseline protection (#1194).
	 *
	 * @since 1.42.2
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool
	 */
	private static function job_has_any_archive( array $job ): bool {
		$archives = $job['archives'] ?? [];
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}
		if ( is_array( $archives ) ) {
			foreach ( $archives as $path ) {
				if ( is_string( $path ) && file_exists( $path ) ) {
					return true;
				}
			}
		}

		$remote_archives = $job['remote_archives'] ?? [];
		return ! empty( $remote_archives ) && is_array( $remote_archives );
	}

	/**
	 * Whether a set of backup_components includes at least one file component, as opposed
	 * to database-only. Mirrors {@see \BackupRidge\Core\BackupEngine::has_file_components()}.
	 *
	 * @since 1.29.1
	 *
	 * @param array<string, mixed> $components Backup components.
	 * @return bool
	 */
	public static function has_file_components( array $components ): bool {
		return ! empty( $components['themes'] )
			|| ! empty( $components['plugins'] )
			|| ! empty( $components['mu_plugins'] )
			|| ! empty( $components['uploads'] )
			|| ! empty( $components['wp_content_other'] )
			|| ! empty( $components['other'] )
			|| ! empty( $components['wp_core'] )
			|| ! empty( $components['core'] );
	}

	/**
	 * Stem of the newest job in the given pool whose backup_components include at least one
	 * file component, or null if the pool has none.
	 *
	 * Retention treats every completed backup as interchangeable and evicts purely by age,
	 * with no notion of what a backup contains (#419): a frequent database-only schedule can
	 * therefore evict the infrequent full-site backups that are the only thing able to restore
	 * the site. Callers must exclude this stem from pruning the same way they already exclude
	 * {@see get_protected_baseline_stems()} — this is a minimum safety net, not full class-aware
	 * retention (which needs a partitioned pool and per-class counts; see #419 stage 2).
	 *
	 * @since 1.29.1
	 *
	 * @param array<int, array<string, mixed>> $jobs Completed jobs in the retention pool being pruned.
	 * @return string|null
	 */
	public static function find_newest_full_backup_stem( array $jobs ): ?string {
		$newest_stem = null;
		$newest_time = -1;
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$components = is_array( $job['backup_components'] ?? null ) ? $job['backup_components'] : [];
			if ( ! self::has_file_components( $components ) ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem ) {
				continue;
			}
			$time = (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 );
			if ( $time > $newest_time ) {
				$newest_time = $time;
				$newest_stem = $stem;
			}
		}
		return $newest_stem;
	}

	/**
	 * Count surviving (complete) differentials that depend on a baseline job (#343).
	 *
	 * Under the differential model a differential's only chain dependency is the baseline it
	 * points at via `incremental_baseline_id`. The manual-delete guard uses this to warn
	 * before deleting a baseline that still has dependents.
	 *
	 * @since 1.29.0
	 *
	 * @param string $baseline_job_id Baseline job id.
	 * @return int Number of complete differentials pointing at the baseline.
	 */
	public function count_dependent_differentials( string $baseline_job_id ): int {
		if ( '' === $baseline_job_id ) {
			return 0;
		}
		$result = $this->list_jobs( 1, 1000 );
		$jobs   = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];

		$count = 0;
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$status = $job['status'] ?? '';
			if ( 'complete' !== $status && 'complete_with_warnings' !== $status ) {
				continue;
			}
			if ( 'differential' !== self::get_incremental_role( $job ) ) {
				continue;
			}
			$job_baseline_id = isset( $job['incremental_baseline_id'] ) ? (string) $job['incremental_baseline_id'] : '';
			if ( $job_baseline_id === $baseline_job_id ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Get active jobs (pending or running) updated within the given seconds.
	 *
	 * Used for overlap detection: skip starting a new backup if another is active within the window.
	 *
	 * @since 1.0.0
	 *
	 * @param int $seconds Only include jobs whose updated_at is within this many seconds.
	 * @return array<int, array<string, mixed>> List of job arrays.
	 */
	public function get_active_jobs_updated_within( int $seconds ): array {
		global $wpdb;

		$cutoff = \time() - $seconds;
		$jobs   = [];
		$names  = [];

		if ( isset( $wpdb ) && $wpdb && method_exists( $wpdb, 'get_results' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan on wp_options has no WP API equivalent; caching would return stale job lists during active backup runs.
			$results = $wpdb->get_results(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'backupridge_job_%'",
				ARRAY_A
			);
			foreach ( $results as $row ) {
				$names[] = $row['option_name'];
			}
		} elseif ( class_exists( 'OptionsStore' ) && method_exists( 'OptionsStore', 'get_keys_with_prefix' ) ) {
			$names = \OptionsStore::get_keys_with_prefix( 'backupridge_job_' );
		}

		foreach ( $names as $option_name ) {
			$job_id = str_replace( 'backupridge_job_', '', $option_name );
			$job    = $this->get_job( $job_id );
			if ( null === $job ) {
				continue;
			}
			$status = $job['status'] ?? '';
			if ( ! in_array( $status, [ 'pending', 'running' ], true ) ) {
				continue;
			}
			$updated = (int) ( $job['updated_at'] ?? 0 );
			if ( $updated < $cutoff ) {
				continue;
			}
			$jobs[] = $job;
		}

		return $jobs;
	}

	/**
	 * List jobs filtered by one or more statuses, FIFO order for queue.
	 *
	 * Sorted by queued_at ASC when present, else created_at ASC.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string> $statuses Statuses to include (e.g. [ 'queued' ]).
	 * @param int           $limit    Maximum number of jobs to return (default 500).
	 * @return array<int, array<string, mixed>> List of job arrays.
	 */
	public function list_jobs_by_status( array $statuses, int $limit = 500 ): array {
		$result   = $this->list_jobs( 1, $limit );
		$jobs     = $result['jobs'] ?? [];
		$filtered = array_filter(
			$jobs,
			function ( $job ) use ( $statuses ) {
				$s = $job['status'] ?? '';
				return in_array( $s, $statuses, true );
			}
		);
		usort(
			$filtered,
			function ( $a, $b ) {
				$qa = $a['queued_at'] ?? $a['created_at'] ?? 0;
				$qb = $b['queued_at'] ?? $b['created_at'] ?? 0;
				return $qa <=> $qb;
			}
		);
		return array_values( $filtered );
	}

	/**
	 * Delete a job
	 *
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function delete_job( string $job_id ): void {
		$job = $this->get_job( $job_id );

		/**
		 * Fires before a job's upload_state option is deleted, so any multipart upload_id it
		 * still references can be aborted while it is reachable. Once the option below is
		 * gone, the upload_id can never be recovered and the multipart upload dangles
		 * (billed, invisible to list_files()) forever (#428).
		 *
		 * @since 1.30.0
		 *
		 * @param string $job_id Job ID about to be deleted.
		 */
		\do_action( 'backupridge_job_upload_state_deleting', $job_id );

		\delete_option( 'backupridge_job_' . $job_id );
		\delete_option( 'backupridge_checkpoints_' . $job_id );
		\delete_option( 'backupridge_status_' . $job_id );
		\delete_option( 'backupridge_verify_' . $job_id );
		// Removes the shared upload-state option and, for a parallel run (#272), the
		// destination-scoped option and status record each worker kept.
		$destinations = [];
		if ( is_array( $job ) && is_array( $job['remote_destinations'] ?? null ) ) {
			$destinations = $job['remote_destinations'];
		}
		\BackupRidge\Storage\UploadState::delete_for_job( $job_id, $destinations );
		\BackupRidge\Storage\ParallelUploadCoordinator::delete_worker_records( $job_id, $destinations );

		// Remove from the pinned-backups registry (#421) so a permanently deleted job's stem
		// does not linger forever in the option. Safe even if remote copies of this stem still
		// exist: once no job record references the stem, enforce_retention() already treats it
		// as an untrusted orphan and never touches it regardless of pin state.
		if ( is_array( $job ) ) {
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' !== $stem ) {
				PinManager::unpin_stem( $stem );
			}
		}

		// Clear the pending resumption event. Args must match exactly: [ job_id, count ].
		$rc = is_array( $job ) ? (int) ( $job['resumption_count'] ?? 0 ) : 0;
		\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $rc ] );
	}

	/**
	 * Check if transition is valid
	 *
	 * @param string $from Current status.
	 * @param string $to   New status.
	 * @return bool True if valid.
	 */
	private function is_valid_transition( string $from, string $to ): bool {
		return isset( self::VALID_TRANSITIONS[ $from ] ) &&
			in_array( $to, self::VALID_TRANSITIONS[ $from ], true );
	}
}
