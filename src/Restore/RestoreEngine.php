<?php
/**
 * Restore orchestration engine.
 *
 * Runs pre-restore safety, archive extraction (with component filter and
 * plugin-dir exclusion), and database import. Progress is persisted for
 * polling via backupridge_get_restore_status.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Restore runs raw SQL from backup; prepared statements not applicable.
// phpcs:disable PluginCheck.Security.DirectDB -- Restore SQL is from our own export; escaping handled in export.

use BackupRidge\Archive\FullStateManifest;
use BackupRidge\Core\TaskManager;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Progress\LogManager;
use BackupRidge\Utils\DiskSpaceReserve;
use BackupRidge\Utils\HostCapabilityDetector;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\OptionPersistence;

/**
 * Restore orchestrator (REST-F-001, REST-F-003).
 *
 *
 * @since 1.0.0
 */
class RestoreEngine {

	/**
	 * Option key prefix for restore status (fallback when file missing).
	 *
	 * @var string
	 */
	private const STATUS_OPTION_PREFIX = 'backupridge_restore_status_';

	/**
	 * Filename prefix for file-based restore status (survives DB import).
	 *
	 * @var string
	 */
	private const STATUS_FILE_PREFIX = 'restore-status-';

	/**
	 * Seconds without a status write before polling shows a warning.
	 *
	 * The import normally reports once per second when SQL calls return.
	 *
	 * @var int
	 */
	public const HEARTBEAT_WARNING_SECONDS = 120;

	/**
	 * Seconds without an update during a blocking operation with no progress callback.
	 *
	 * @var int
	 */
	public const OPAQUE_HEARTBEAT_WARNING_SECONDS = 900;

	/**
	 * Status path captured before the database can change uploads settings.
	 *
	 * @var string|null
	 */
	private ?string $restore_status_path = null;

	/**
	 * Recovery for an import interrupted before its finally block finishes.
	 *
	 * @var (\Closure(): void)|null
	 */
	private ?\Closure $recover_db_import = null;

	/**
	 * WordPress core table name suffixes (longest first) for orphan-prefix detection after restore.
	 *
	 * @since 1.21.4
	 *
	 * @var array<int, string>
	 */
	private const WP_CORE_TABLE_SUFFIXES_FOR_PREFIX_CHECK = [
		'term_relationships',
		'term_taxonomy',
		'commentmeta',
		'postmeta',
		'usermeta',
		'termmeta',
		'comments',
		'options',
		'posts',
		'users',
		'terms',
		'links',
	];

	/**
	 * Task manager.
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Database backup (for pre-restore snapshot).
	 *
	 * @var DatabaseBackup
	 */
	private DatabaseBackup $db_backup;

	/**
	 * Log manager (for restore log).
	 *
	 * @var LogManager
	 */
	private LogManager $log_manager;

	/**
	 * Lock manager (guards the source job_id against concurrent backup resumption while restoring).
	 *
	 * @var LockManager
	 */
	private LockManager $lock_manager;

	/**
	 * Plugin base directory.
	 *
	 * @var string
	 */
	private string $backupridge_dir;

	/**
	 * Remote archive downloader (optional; for source=remote).
	 *
	 * @var RemoteArchiveDownloader|null
	 */
	private ?RemoteArchiveDownloader $remote_downloader;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param TaskManager                  $task_manager      Task manager.
	 * @param DatabaseBackup               $db_backup        Database backup (for pre-restore snapshot).
	 * @param LogManager                   $log_manager      Log manager.
	 * @param LockManager                  $lock_manager      Lock manager (held for the source job_id for the duration of the restore).
	 * @param string                       $backupridge_dir          Plugin base directory (e.g. wp-content/backupridge).
	 * @param RemoteArchiveDownloader|null $remote_downloader Optional. For restore from remote storage.
	 */
	public function __construct(
		TaskManager $task_manager,
		DatabaseBackup $db_backup,
		LogManager $log_manager,
		LockManager $lock_manager,
		string $backupridge_dir,
		?RemoteArchiveDownloader $remote_downloader = null
	) {
		$this->task_manager      = $task_manager;
		$this->db_backup         = $db_backup;
		$this->log_manager       = $log_manager;
		$this->lock_manager      = $lock_manager;
		$this->backupridge_dir   = $backupridge_dir;
		$this->remote_downloader = $remote_downloader;
	}

	/**
	 * Run restore for a job.
	 *
	 * @since 1.0.0
	 *
	 * @param string                    $job_id         Backup job ID.
	 * @param array<string>             $components     Components to restore (database, themes, plugins, uploads, wp_content_other, wp_core).
	 * @param array<string, mixed>      $source_options Optional. 'source' => 'local'|'remote'|'upload', 'provider_id' => string, 'upload_path' => string, 'pre_restore_snapshot' => bool (export current DB to SQL before restore; optional, can be slow), 'acknowledge_incremental_restore' => bool (required to restore a standalone incremental job; see #329).
	 * @param array<string, mixed>|null $job_override Optional. When restoring from uploaded file without a backup job (Quick Restore → Upload), pass a stub job.
	 * @return void
	 *
	 * @throws \RuntimeException If job invalid or restore fails.
	 */
	public function run( string $job_id, array $components, array $source_options = [], ?array $job_override = null ): void {
		$stop_watching = $this->watch_restore_shutdown( $job_id );
		try {
			$this->run_restore( $job_id, $components, $source_options, $job_override );
		} finally {
			$stop_watching();
		}
	}

	/**
	 * Watch for a fatal while the request owns work that cannot be resumed.
	 *
	 * @param string $job_id Backup job ID.
	 * @return \Closure(): void Disarm the handler after a normal exit.
	 */
	private function watch_restore_shutdown( string $job_id ): \Closure {
		$path                      = self::get_restore_status_file_path( $job_id );
		$this->restore_status_path = $path;
		// Release this reserve before handling an out-of-memory fatal.
		$reserve = str_repeat( ' ', 1024 * 1024 );
		register_shutdown_function(
			function () use ( $job_id, $path, &$reserve ): void {
				if ( null === $reserve ) {
					return;
				}
				$reserve = null;
				$this->record_restore_fatal( $job_id, $path, error_get_last() );
			}
		);
		return function () use ( &$reserve ): void {
			$reserve                   = null;
			$this->restore_status_path = null;
		};
	}

	/**
	 * Execute the restore with the shutdown handler armed.
	 *
	 * @param string                    $job_id         Backup job ID.
	 * @param array<string>             $components     Components to restore.
	 * @param array<string, mixed>      $source_options Restore source options.
	 * @param array<string, mixed>|null $job_override   Optional job for an uploaded backup.
	 * @return void
	 *
	 * @throws \RuntimeException If job invalid or restore fails.
	 */
	private function run_restore( string $job_id, array $components, array $source_options, ?array $job_override ): void {
		$pre_restore_snapshot = ! empty( $source_options['pre_restore_snapshot'] );
		$batched              = isset( $source_options['continuation_token'] );
		$initial_message      = $pre_restore_snapshot
			? __( 'Creating a safety copy of your database before restore...', 'backupridge' )
			: __( 'Preparing restore...', 'backupridge' );
		$this->set_restore_status( $job_id, [ 'phase' => 'safety', 'progress' => 0, 'message' => $initial_message ] );

		// Default: single-archive restore. Overwritten below for a resolvable differential chain.
		$chain_plan = [ 'mode' => 'standalone' ];

		if ( null !== $job_override ) {
			$job = $job_override;
		} else {
			$job = $this->task_manager->get_job( $job_id );
			if ( null === $job ) {
				$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => __( 'Job not found.', 'backupridge' ) ] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( __( 'Job not found.', 'backupridge' ) );
			}

			if ( 'complete' !== ( $job['status'] ?? '' ) ) {
				$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => __( 'Backup is not complete.', 'backupridge' ) ] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( __( 'Backup is not complete.', 'backupridge' ) );
			}

			// Chain-aware restore for differential backups (#339). Under the differential
			// model a restore needs exactly two archives: the baseline + the chosen
			// differential. plan_restore_chain resolves the baseline within the job's own
			// stream (#341) from the job metadata alone.
			$chain_plan = $this->plan_restore_chain( $job, $source_options );
			if ( 'error' === $chain_plan['mode'] ) {
				$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $chain_plan['error'], 'error_code' => 'incremental_baseline_missing' ] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( $chain_plan['error'] );
			}
			if ( 'legacy' === $chain_plan['mode'] && empty( $source_options['acknowledge_incremental_restore'] ) ) {
				// Pre-redesign incremental job (no resolvable baseline) or uploaded differential:
				// restoring it standalone silently produces an incomplete site (#329), so require
				// explicit acknowledgement before proceeding.
				$error = __( 'This backup only contains files that changed since an earlier full backup. Restoring it by itself will leave the site incomplete. Restore the most recent full backup first, or confirm to restore this incremental backup anyway.', 'backupridge' );
				$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error, 'error_code' => 'incremental_standalone' ] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( $error );
			}
		}

		// Hold the source job's lock for the entire restore. The DB-import step below briefly
		// rebuilds wp_options from the backup's own SQL dump before backupridge_* rows are
		// re-overlaid, which can otherwise let a concurrent request see a stale "running" copy
		// of this same job (AjaxHandler::reconcile_stale_job_if_needed) and resume it — running
		// a second, spurious BackupEngine pass that overwrites this archive mid-restore.
		if ( ! $this->lock_manager->acquire( $job_id, $batched ? 0 : 120 ) ) {
			$error = __( 'Another operation is currently active for this backup job. Please wait for it to finish before restoring.', 'backupridge' );
			$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error ] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( $error );
		}

		try {
			$source = $source_options['source'] ?? 'local';

			// the extractor, which would blame the file with "Failed to open archive" (#1391).
			if ( 'upload' !== $source && EncryptedArchiveGuard::should_refuse( $job ) ) {
				$error = EncryptedArchiveGuard::refusal_message();
				$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error, 'error_code' => EncryptedArchiveGuard::ERROR_CODE ] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( $error );
			}

			// Preflight (#886): a local archive can degrade after a successful, verified
			// backup -- storage-side corruption, retention pruning a part out from under
			// the job record, a part deleted by hand. resolve_archive_paths() below would
			// otherwise drop a missing/unreadable part silently and let extraction proceed
			// on an incomplete set. Check the job's recorded parts before touching anything.
			if ( 'local' === $source ) {
				$this->assert_archive_parts_intact( $job['archives'] ?? [], __( 'backup', 'backupridge' ) );
			}

			// Disk-space preflight (#1099): before any download or extraction. Mirrors the
			// intact-parts check above in spirit -- stop before touching or fetching anything
			// rather than fail partway through with a half-restored site.
			$this->run_restore_disk_preflight( $job_id, $job, $components, $source, $source_options );

			// Streaming download+extract+release (#1099) applies only to a standalone remote
			// restore -- see run_streaming_remote_extract()'s docblock for why chain/differential
			// restores keep the download-everything-first path. Determined here (rather than
			// inline below) so both the "no archives" check and the extraction branch agree.
			$use_streaming_download = ( 'remote' === $source && 'standalone' === $chain_plan['mode'] );

			// Resolve archives from the chosen source (local, remote download, or upload path).
			// Streaming mode resolves nothing here -- run_streaming_remote_extract() downloads,
			// extracts, and releases one part at a time further down instead.
			$archives              = [];
			$streaming_provider_id = '';
			if ( $use_streaming_download ) {
				$streaming_provider_id = $source_options['provider_id'] ?? '';
				if ( '' === $streaming_provider_id ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
					throw new \RuntimeException( __( 'Provider ID is required for restore from remote storage.', 'backupridge' ) );
				}
				$streaming_remote_paths = $job['remote_archives'][ $streaming_provider_id ] ?? null;
				if ( ! is_array( $streaming_remote_paths ) || empty( $streaming_remote_paths ) ) {
					$error = $this->build_no_archives_error( $job );
					$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error ] );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
					throw new \RuntimeException( $error );
				}
			} else {
				$archives = $this->resolve_archives_for_source( $job_id, $job, $source_options, $source );
				if ( empty( $archives ) ) {
					$error = $this->build_no_archives_error( $job );
					$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error ] );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
					throw new \RuntimeException( $error );
				}
			}

			// Format dispatch (#1226): a .wpress dataset (AIOWM export) is read with
			// WpressReader instead of ArchiveExtractor -- see is_wpress_archive_set()'s
			// docblock for why checking $archives here (rather than $archive_paths, resolved
			// later) is sufficient: AIOWM never splits into parts, so a single-file .wpress
			// archive list is unambiguous before decryption/path resolution even runs.
			$is_wpress = $this->is_wpress_archive_set( $archives );

			$backup_components = $job['backup_components'] ?? [];
			foreach ( $components as $comp ) {
				if ( empty( $backup_components[ $comp ] ) ) {
					continue; // Allow restoring subset; skip components not in backup.
				}
			}

			// Save current URLs before DB import overwrites options (for search-replace).
			$saved_current_site_url = function_exists( 'site_url' ) ? site_url() : '';
			$saved_current_home_url = function_exists( 'home_url' ) ? home_url() : '';

			// 1. Pre-restore safety (optional DB export + audit JSON).
			$snapshot_created = false;
			if ( $pre_restore_snapshot ) {
				// An external mysqldump process has no in-request progress callback.
				$this->set_restore_status( $job_id, [ 'message' => $initial_message, 'heartbeat_expected' => false ] );
				PreRestoreSafety::create_pre_restore_snapshot( $this->db_backup, $job_id, $this->backupridge_dir, $this->restore_heartbeat_callback( $job_id ) );
				$snapshot_created = true;
			}
			PreRestoreSafety::log_restore_context( $this->backupridge_dir );
			if ( $snapshot_created ) {
				$this->log_manager->log( $job_id, 'info', __( 'Pre-restore database snapshot and restore audit context saved.', 'backupridge' ) );
			} else {
				$this->log_manager->log( $job_id, 'info', __( 'Restore audit context saved (no pre-restore database snapshot).', 'backupridge' ) );
			}

			$this->set_restore_status( $job_id, [ 'phase' => 'extract', 'progress' => 15, 'message' => __( 'Extracting files...', 'backupridge' ) ] );

			// 2. Resolve archive paths (readable; decrypt to temp if backup was encrypted).
			$extract_base = $this->backupridge_dir . '/tmp/restore-' . $job_id;
			if ( ! is_dir( $extract_base ) ) {
				wp_mkdir_p( $extract_base );
			}

			$db_extract_dir = $extract_base . '/database';
			wp_mkdir_p( $db_extract_dir );

			$component_roots = $is_wpress ? $this->get_wpress_component_roots( $extract_base ) : $this->get_component_roots( $extract_base );

			if ( $use_streaming_download ) {
				$this->run_streaming_remote_extract( $job_id, $job, $components, $streaming_provider_id, $extract_base, $component_roots );
			} else {
				$archive_paths = $this->resolve_archive_paths( $archives, $job );
				// Neither applies to a .wpress archive: it is never BackupRidge-encrypted
				// embeds BackupRidge's backupridge-entries/{component}.txt identity manifest
				// -- assert_archive_entries_match_manifest() would harmlessly no-op on it anyway
				// (ZipArchive::open() fails, so $opened_any stays false), but skipping both here
				// documents that explicitly rather than relying on that fallback.
				if ( ! $is_wpress ) {
					$archive_paths = $this->maybe_decrypt_archives( $archive_paths, $job, $extract_base );
					if ( 'local' === $source ) {
						$this->assert_archive_entries_match_manifest( $archive_paths, $components, __( 'backup', 'backupridge' ) );
					}
				}

				// Chain restore (#339): resolve and decrypt the baseline's archives so it can be
				// extracted first, with the differential applied over it. Done here (inside the
				// lock) because remote sources download during resolution.
				$baseline_archive_paths = [];
				if ( 'chain' === $chain_plan['mode'] && is_array( $chain_plan['baseline_job'] ?? null ) ) {
					$baseline_job = $chain_plan['baseline_job'];
					if ( 'local' === $source ) {
						$this->assert_archive_parts_intact( $baseline_job['archives'] ?? [], __( 'baseline', 'backupridge' ) );
					}
					$baseline_source        = $this->resolve_archives_for_source( (string) $baseline_job['id'], $baseline_job, $source_options, $source );
					$baseline_archive_paths = $this->resolve_archive_paths( $baseline_source, $baseline_job );
					$baseline_archive_paths = $this->maybe_decrypt_archives( $baseline_archive_paths, $baseline_job, $extract_base . '/baseline' );
					if ( empty( $baseline_archive_paths ) ) {
						$error = $this->build_baseline_missing_error( $baseline_job );
						$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error, 'error_code' => 'incremental_baseline_missing' ] );
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
						throw new \RuntimeException( $error );
					}
					if ( 'local' === $source ) {
						$this->assert_archive_entries_match_manifest( $baseline_archive_paths, $components, __( 'baseline', 'backupridge' ) );
					}
				}

				// Format dispatch (#1226): WpressReader exposes the same extract_to()/
				// list_entries() signatures as ArchiveExtractor (duck-typed, not a shared
				// interface -- see WpressReader's class docblock), so everything below this
				// point (progress callback, baseline/differential extraction, deletion
				// reconciliation) is unchanged regardless of which one $extractor holds.
				//
				// 'components' is translated to the wpress archive's own literal top-level
				// path segments (e.g. 'database' -> 'database.sql') -- WpressReader's inclusion
				// filter matches on those, not on BackupRidge's canonical component keys.
				// $wpress_dest_base is WP_CONTENT_DIR rather than $extract_base: a wpress entry
				// whose top-level segment has no component_roots mapping (an AIOWM path this
				// reader doesn't specifically recognize) falls through to "$dest_base/$entry_path",
				// which lands it under WP_CONTENT_DIR exactly as the issue's "unknown top-level
				// segments -> WP_CONTENT_DIR" path-translation rule requires.
				$wpress_dest_base                 = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : $extract_base;
				$extractor                        = $is_wpress ? new WpressReader() : new ArchiveExtractor();
				$extract_opts                     = [
					'components'       => $is_wpress ? $this->translate_components_for_wpress( $components ) : $components,
					'exclude_prefixes' => [ 'plugins/backupridge/' ],
					'component_roots'  => $component_roots,
				];
				$extract_dest_base                = $is_wpress ? $wpress_dest_base : $extract_base;
				$throttle_last                    = 0.0;
				$extract_opts['extract_progress'] = [
					'done'     => 0,
					'total'    => 0,
					'callback' => function ( int $done, int $total ) use ( &$throttle_last, $job_id ): void {
						$now = microtime( true );
						if ( $total > 0 && $done < $total && ( $now - $throttle_last ) < 1.0 ) {
							return;
						}
						$throttle_last = $now;
						$this->lock_manager->refresh( $job_id );
						$pct           = 15 + (int) ( ( $done / max( $total, 1 ) ) * 54 );
						$pct           = min( $pct, 69 );
						$extract_inner = (int) round( ( ( $pct - 15 ) / 54 ) * 100 );
						if ( $extract_inner < 0 ) {
							$extract_inner = 0;
						}
						if ( $extract_inner > 100 ) {
							$extract_inner = 100;
						}
						$this->set_restore_status(
							$job_id,
							[
								'phase'    => 'extract',
								'progress' => $pct,
								'message'  => sprintf(
									/* translators: %d: approximate progress within the unpack step (0–100). */
									__( 'Unpacking your backup files. Please wait -- this can take a while. The screen may not update for a bit. (%d%% of this step.)', 'backupridge' ),
									$extract_inner
								),
							]
						);
					},
				];
				// Extract the baseline first (chain restore, #339), then the differential over it
				// so changed files overwrite the baseline copies.
				if ( ! empty( $baseline_archive_paths ) ) {
					$this->log_manager->log( $job_id, 'info', sprintf( 'Chain restore: extracting baseline %s before differential.', (string) ( $chain_plan['baseline_job']['id'] ?? '' ) ) );
					$extractor->extract_to( $baseline_archive_paths, $extract_dest_base, $extract_opts );
				}

				$extractor->extract_to( $archive_paths, $extract_dest_base, $extract_opts );

				// Deletion reconciliation (#339/#345): a differential ships only changed files, so
				// after extracting baseline + differential, remove files that existed in the
				// baseline but are absent from the differential's full-state manifest (i.e. deleted
				// since the baseline) so the restored tree is an exact point-in-time copy.
				if ( ! empty( $baseline_archive_paths ) ) {
					$this->reconcile_chain_deletions( $job_id, $archive_paths, $baseline_archive_paths, $components, $component_roots );
				}
			}

			$this->set_restore_status(
				$job_id,
				[
					'phase'    => 'db',
					'progress' => 70,
					'message'  => $this->format_restore_database_status_message( 0 ),
				]
			);

			// 3. Database restore.
			$manifest = $job['manifest'] ?? [];
			if ( $is_wpress ) {
				// Synthesize directly from the archive rather than trusting $job['manifest']
				// (#1226): a job discovered/registered via BackupDiscoveryService already has
				// this persisted, but a job_override built by Quick Restore -> Upload (see
				// RestoreAjaxHandler::handle_start_restore()) never goes through discovery and
				// always carries an empty manifest. Reading the archive here makes both paths
				// behave the same and keeps maybe_run_search_replace() below off the
				// just-imported (foreign-prefixed) DB for site identity -- the #722 hazard.
				$wpress_manifest = $this->synthesize_wpress_manifest( $archive_paths[0] ?? '' );
				if ( null !== $wpress_manifest ) {
					$manifest = $wpress_manifest;
				}
			}
			if ( in_array( 'database', $components, true ) ) {
				$db_file = $this->resolve_database_sql_path( $db_extract_dir, $manifest );
				if ( '' === $db_file || ! is_readable( $db_file ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
					throw new \RuntimeException( __( 'No database SQL file found in the backup archive.', 'backupridge' ) );
				}
				$db_size = filesize( $db_file );
				if ( false === $db_size || $db_size < 1 ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
					throw new \RuntimeException( __( 'Database SQL file in the backup archive is empty.', 'backupridge' ) );
				}
				// A .wpress dump's literal table names use AIOWM's own SERVMASK_PREFIX_
				// placeholder (verified against the real fixtures, tests/Fixtures/wpress/
				// README.md), not the manifest's table_prefix -- that field is the source
				// site's real, final prefix, which the dump itself never literally contains.
				// Passing it through as manifest_source_prefix here would make
				// import_sql_file() try to remap a prefix that isn't actually in the SQL,
				// leaving every table stuck under SERVMASK_PREFIX_. Passing '' instead falls
				// through to detect_sql_table_prefix() below, which -- being a plain
				// longest-common-prefix scan over the dump's own CREATE TABLE statements, not
				// a BackupRidge-specific assumption -- already detects and remaps
				// SERVMASK_PREFIX_ identifiers correctly with no wpress-specific code.
				// import_sql_file() additionally runs SqlStatementValueRemapper against the
				// same detected placeholder (#1227) to cover the value-level gap the identifier
				// scan can't reach: AIOWM also writes SERVMASK_PREFIX_ into quoted string
				// values (WordPress's own $wpdb->prefix-prefixed meta/option key convention,
				// e.g. a literal 'SERVMASK_PREFIX_capabilities' meta_key), verified against the
				// real fixtures. Absolute filesystem paths (AIOWM's other DB-dump quirk) were
				// investigated for #1227 too: the real fixtures' database.sql contains zero
				// occurrences of the source ABSPATH package.json reports, so no evidence-backed
				// path-pair mechanism could be built -- documented as a limitation rather than
				// shipped speculatively (see tests/Fixtures/wpress/README.md).
				$manifest_prefix = $is_wpress ? '' : ( $manifest['host_environment']['wordpress']['table_prefix'] ?? '' );
				if ( $batched ) {
					$this->begin_database_batches(
						$job_id,
						(string) $source_options['continuation_token'],
						[
							'path'       => $db_file,
							'size'       => $db_size,
							'prefix'     => '' !== $manifest_prefix ? $manifest_prefix : $this->detect_sql_table_prefix( $db_file ),
							'components' => $components,
							'manifest'   => $manifest,
							'site_url'   => $saved_current_site_url,
							'home_url'   => $saved_current_home_url,
							'search_replace' => false !== ( $source_options['search_replace'] ?? true ),
							'snapshot'   => $snapshot_created,
							'wpress'     => $is_wpress,
						]
					);
					return;
				}
				$this->import_sql_file( $db_file, $manifest_prefix, $job_id );
				$this->log_manager->log( $job_id, 'info', 'Database restore completed.' );
			}

			$this->finish_restore( $job_id, $components, $source_options, $manifest, $saved_current_site_url, $saved_current_home_url, $snapshot_created, $is_wpress );
		} catch ( \Throwable $e ) {
			// Status update must succeed even when the DB is broken mid-import.
			$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $e->getMessage() ] );
			try {
				$this->log_manager->log( $job_id, 'critical', $e->getMessage() );
			} catch ( \Throwable $log_error ) {
				// Best-effort — status file already persisted above.
				unset( $log_error );
			}
			throw $e;
		} finally {
			$this->lock_manager->release( $job_id, $batched );
		}
	}

	/**
	 * Verify and report the outcome of a restore after database and file writes.
	 *
	 * @param string                    $job_id                 Backup job ID.
	 * @param array<string>             $components             Restored components.
	 * @param array<string, mixed>      $source_options         Restore options.
	 * @param array<string, mixed>      $manifest               Backup manifest.
	 * @param string                    $saved_current_site_url Destination site URL.
	 * @param string                    $saved_current_home_url Destination home URL.
	 * @param bool                      $snapshot_created      Whether a safety copy was saved.
	 * @param bool                      $is_wpress             Whether the source was a .wpress archive.
	 * @param array<string, mixed>|null $staged_result URL replacement result from staging.
	 */
	private function finish_restore( string $job_id, array $components, array $source_options, array $manifest, string $saved_current_site_url, string $saved_current_home_url, bool $snapshot_created, bool $is_wpress, ?array $staged_result = null ): void {
		if ( $is_wpress ) {
			// Post-import note (#1226 / investigation doc §4): extracting plugins/ installs
			// the source site's plugin set, including all-in-one-wp-migration itself --
			// same semantics as migration-receive. Logged (not surfaced via $warnings
			// below) because $warnings drives the restore-completion UI's "Completed with
			// warnings" state (see backupridge-dashboard.js's
			// showRestoreCompletionPanel()), which would misrepresent this as something
			// having gone wrong rather than expected, routine behavior.
			$this->log_manager->log(
				$job_id,
				'info',
				__( 'This import restored the source site\'s plugins, including All-in-One WP Migration itself. Review the active plugin list after restore.', 'backupridge' )
			);
		}

		// 4. URL search-and-replace when site URL changed (REST-F-004).
		$this->set_restore_status( $job_id, [ 'phase' => 'search_replace', 'progress' => 85, 'message' => __( 'Checking for URL changes...', 'backupridge' ) ] );
		$search_replace_result = $staged_result ?? $this->maybe_run_search_replace( $job_id, $source_options, $saved_current_site_url, $saved_current_home_url, $manifest, in_array( 'database', $components, true ) );

		$warnings        = $this->verify_restore( $job_id, $components );
		$complete_status = [
			'phase'                        => 'complete',
			'progress'                     => 100,
			'message'                      => __( 'Restore complete.', 'backupridge' ),
			'pre_restore_snapshot_created' => $snapshot_created,
		];
		if ( ! empty( $warnings ) ) {
			$complete_status['warnings'] = $warnings;
		}
		// #718: manifest-less URL detection is a recovery scenario, not a hard failure —
		// surface the best-effort old/new URLs so the UI can offer a manual fix-up path.
		if ( false === $search_replace_result['manifest_reliable'] ) {
			$complete_status['search_replace'] = [
				'old_site_url' => $search_replace_result['old_site_url'],
				'new_site_url' => $search_replace_result['new_site_url'],
				'old_home_url' => $search_replace_result['old_home_url'],
				'new_home_url' => $search_replace_result['new_home_url'],
			];
		}
		$this->set_restore_status( $job_id, $complete_status );
		$this->log_manager->log( $job_id, 'info', 'Restore completed successfully.' );
	}

	/**
	 * Save immutable restore inputs before the first batch can start.
	 *
	 * @param string               $job_id Backup job ID.
	 * @param string               $token  Per-restore secret.
	 * @param array<string, mixed> $state  Restore inputs.
	 * @throws \RuntimeException If the checkpoint cannot be created.
	 */
	private function begin_database_batches( string $job_id, string $token, array $state ): void {
		$free = disk_free_space( dirname( (string) $state['path'] ) );
		if ( false !== $free && $free < (int) $state['size'] ) {
			throw new \RuntimeException( __( 'The web server reports less free disk space than the size of the database dump. Free some space before restoring.', 'backupridge' ) );
		}
		// A subsequent restore of the same backup may reuse the extraction path.
		// Preserve this run's input under an immutable, per-restore name.
		$id        = substr( hash( 'sha256', $token ), 0, 24 );
		$directory = dirname( (string) $state['path'] ) . '/batches';
		$dump      = $directory . '/' . $id . '.sql';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
		if ( ! wp_mkdir_p( $directory ) || ! $filesystem->move( (string) $state['path'], $dump ) ) {
			throw new \RuntimeException( __( 'Could not prepare an isolated database dump for this restore.', 'backupridge' ) );
		}
		$state['path'] = $dump;
		$state['id']   = $id;
		$this->write_database_batch_state( $filesystem, self::database_batch_path( $job_id, $token ), $state );
		$this->set_restore_status( $job_id, [ 'db_restore_id' => $id ] );
		$this->schedule_database_batch( $job_id, $token, 1 );
	}

	/**
	 * Write the checkpoint to a private temporary file before publishing it.
	 *
	 * @param \WP_Filesystem_Direct $filesystem Local, same-filesystem moves.
	 * @param string                $path       Restore checkpoint path.
	 * @param array<string, mixed>  $state Restore inputs.
	 * @throws \RuntimeException If the checkpoint cannot be written.
	 */
	private function write_database_batch_state( \WP_Filesystem_Direct $filesystem, string $path, array $state ): void {
		$json = wp_json_encode( $state );
		if ( '' === $path || false === $json ) {
			throw new \RuntimeException( __( 'Could not prepare the database restore checkpoint.', 'backupridge' ) );
		}
		$tmp = tempnam( dirname( $path ), 'br-restore-' );
		if ( false === $tmp ) {
			throw new \RuntimeException( __( 'Could not create the database restore checkpoint.', 'backupridge' ) );
		}
		try {
			$contents = "<?php exit; ?>\n" . $json;
			if ( strlen( $contents ) !== file_put_contents( $tmp, $contents ) || ! $filesystem->move( $tmp, $path ) ) {
				throw new \RuntimeException( __( 'Could not save the database restore checkpoint.', 'backupridge' ) );
			}
		} finally {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Locate the checkpoint using a one-way hash of the continuation secret.
	 *
	 * @param string $job_id Backup job ID.
	 * @param string $token  Per-restore secret.
	 * @return string Absolute path, or empty string on invalid input.
	 */
	private static function database_batch_path( string $job_id, string $token ): string {
		$status = self::get_restore_status_file_path( $job_id );
		if ( '' === $status || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return '';
		}
		return dirname( $status ) . '/restore-db-' . hash( 'sha256', $job_id . ':' . $token ) . '.php';
	}

	/**
	 * Schedule a fallback when the browser is closed or a worker is stopped.
	 *
	 * @param string $job_id Backup job ID.
	 * @param string $token  Per-restore secret.
	 * @param int    $delay  Seconds until the fallback becomes eligible.
	 */
	private function schedule_database_batch( string $job_id, string $token, int $delay ): void {
		$args = [ $job_id, $token ];
		if ( ! wp_next_scheduled( 'backupridge_continue_database_restore', $args ) ) {
			wp_schedule_single_event( time() + $delay, 'backupridge_continue_database_restore', $args );
		}
	}

	/**
	 * Run one batch after authenticating against the private restore checkpoint.
	 *
	 * @param string $job_id Backup job ID.
	 * @param string $token  Per-restore secret.
	 * @return bool Whether the request matched an active checkpoint.
	 * @throws \RuntimeException On corrupt or unreadable restore state.
	 */
	public function continue_database_restore( string $job_id, string $token ): bool {
		global $wpdb;
		$path = self::database_batch_path( $job_id, $token );
		if ( '' === $path || ! is_file( $path ) ) {
			return false;
		}
		if ( ! $this->lock_manager->acquire( $job_id, 0 ) ) {
			$this->schedule_database_batch( $job_id, $token, 45 );
			return true;
		}

		$site_lock = '__backupridge_staged_database_restore';
		if ( ! $this->lock_manager->acquire( $site_lock, 0 ) ) {
			$this->lock_manager->release( $job_id, true );
			$this->schedule_database_batch( $job_id, $token, 45 );
			return true;
		}
		$import          = null;
		$state           = [];
		$retryable_batch = false;
		$stop_watching   = null;
		try {
			// A competing request can finish and remove the file before this lock is acquired.
			$raw = @file_get_contents( $path );
			if ( false === $raw ) {
				return false;
			}
			$state = json_decode( substr( $raw, strlen( "<?php exit; ?>\n" ) ), true, 512, JSON_THROW_ON_ERROR );
			$db    = $wpdb->dbh;
			if ( ! is_array( $state ) ) {
				throw new \RuntimeException( __( 'Database connection not available.', 'backupridge' ) );
			}
			$import = new StagedDatabaseImport( $db, substr( hash( 'sha256', $token ), 0, 24 ) );
			$status = self::get_restore_status( $job_id );
			if ( isset( $state['id'] ) && ! hash_equals( (string) $state['id'], (string) ( $status['db_restore_id'] ?? '' ) ) ) {
				wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
				$this->discard_database_batch( $import, $state, $job_id );
				wp_delete_file( $path );
				return false;
			}
			if ( 'restore_php_fatal' === ( $status['error_code'] ?? '' ) && 'failed' === ( $status['phase'] ?? '' ) ) {
				// The published options table may differ from cached pre-restore values.
				wp_cache_flush();
				$this->discard_database_batch( $import, $state, $job_id );
				wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
				wp_delete_file( $path );
				return true;
			}
			$this->schedule_database_batch( $job_id, $token, 45 );
			if ( ! $import->is_published() ) {
				if ( 'search_replace' !== ( $status['phase'] ?? '' ) ) {
					$retryable_batch = true;
					$offset          = $this->run_database_batch( $import, (string) $state['path'], (string) $state['prefix'], $wpdb->prefix );
					$retryable_batch = false;
					if ( $import->skipped_definitions ) {
						$this->log_manager->log( $job_id, 'warning', 'Skipped view, trigger, routine or event definitions during staged database import.' );
					}
					$pct = min( 100, (int) floor( 100 * $offset / max( 1, (int) $state['size'] ) ) );
					$this->set_restore_status(
						$job_id,
						[
							'phase'          => 'db',
							'progress'       => 70 + 14 * $pct / 100,
							'db_offset'      => $offset,
							'db_retry_count' => 0,
							'db_batches'     => (int) ( $status['db_batches'] ?? 0 ) + 1,
							'message'        => sprintf(
								/* translators: %d: percentage of the database dump staged. */
								__( 'Restoring the database in batches (%d%%).', 'backupridge' ),
								$pct
							),
						]
					);
					if ( (int) ( $status['db_offset'] ?? 0 ) < (int) $state['size'] || $offset < (int) $state['size'] ) {
						wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
						$this->schedule_database_batch( $job_id, $token, 1 );
						return true;
					}
				}
				$journal = $import->state();
				$tables  = $journal['tables'];
				if ( [] === $tables ) {
					throw new \RuntimeException( __( 'The database backup contains no tables to restore.', 'backupridge' ) );
				}
				if ( null === $journal['source_urls'] ) {
					if ( $state['search_replace'] ?? true ) {
						$this->log_url_fallbacks( $job_id, $state['manifest'] );
					}
					$journal['source_urls'] = $this->read_staged_site_urls( $import, $tables ) + [ 'siteurl' => $state['site_url'], 'home' => $state['home_url'] ];
					$import->remember_source_urls( $journal['source_urls'] );
				}
				$urls  = $this->replacement_urls( [ 'imported_site_urls' => $journal['source_urls'] ], $state['site_url'], $state['home_url'], $state['manifest'] );
				$pairs = ( $state['search_replace'] ?? true ) ? $this->build_search_replace_pairs( $urls['old_site_url'], $urls['new_site_url'], $urls['old_home_url'], $urls['new_home_url'] ) : [];
				if ( $pairs ) {
					$this->set_restore_status( $job_id, [ 'phase' => 'search_replace', 'progress' => 85, 'message' => __( 'Replacing URLs in the staged database.', 'backupridge' ) ] );
					$changed         = 0;
					$skipped         = 0;
					$skipped_details = [];
					$retryable_batch = true;
					$finished        = $import->replace_urls( $pairs, 20.0, $changed, $skipped, $skipped_details );
					$retryable_batch = false;
					if ( ! $finished ) {
						$this->set_restore_status( $job_id, [ 'db_retry_count' => 0 ] );
						wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
						$this->schedule_database_batch( $job_id, $token, 1 );
						return true;
					}
				}
				$urls['ran'] = [] !== $pairs;
				if ( $pairs ) {
					$urls['pairs']   = $pairs;
					$urls['changed'] = $changed;
					$urls['skipped'] = $skipped;
					$urls['skipped_details'] = $skipped_details;
				} elseif ( false === ( $state['search_replace'] ?? true ) ) {
					$urls['manifest_reliable'] = true;
				}
				$import->record_url_result( $urls );
				$this->preserve_staged_options( $import, $tables, $state );
				$import->publish( $tables );
			}
			$published = $import->state( true );

			wp_cache_flush();
			if ( 'complete' === ( $status['phase'] ?? '' ) ) {
				wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
				wp_delete_file( $path );
				return true;
			}
			if ( ! empty( $status['db_finishing'] ) ) {
				throw new \RuntimeException( __( 'The server stopped before restore verification finished. The restored database is online. Check the restore log before retrying.', 'backupridge' ) );
			}
			// Published tables and interrupted final verification cannot be replayed as a batch.
			$stop_watching = $this->watch_restore_shutdown( $job_id );
			$this->set_restore_status( $job_id, [ 'db_finishing' => true ] );
			$this->schedule_database_batch( $job_id, $token, 45 );
			$this->log_manager->log( $job_id, 'info', 'Database restore completed.' );
			$url_result = $import->published_url_result();
			if ( isset( $url_result['pairs'], $url_result['changed'] ) ) {
				$this->log_manager->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: number of URL pairs, 2: number of changed database rows, 3: the mappings applied. */
						__( 'URL search-and-replace completed: %1$d pair(s), %2$d rows changed. %3$s', 'backupridge' ),
						count( $url_result['pairs'] ),
						$url_result['changed'],
						implode( ', ', array_map( static fn( $pair ) => esc_url_raw( $pair[0] ) . ' -> ' . esc_url_raw( $pair[1] ), $url_result['pairs'] ) )
					)
				);
			}
			foreach ( (array) ( $url_result['skipped_details']['by_table'] ?? [] ) as $table => $details ) {
				if ( '' === $details['key'] ) {
					$this->log_manager->log(
						$job_id,
						'warning',
						sprintf(
							/* translators: 1: rows skipped, 2: database table. */
							__( 'URL replacement skipped %1$d row(s) in table %2$s because the destination conflicts with a unique index. The table has no primary key.', 'backupridge' ),
							(int) $details['count'],
							sanitize_text_field( (string) $table )
						)
					);
					continue;
				}
				$key       = sanitize_text_field( (string) ( $details['key'] ?? 'row' ) );
				$identities = array_map( static fn( $id ) => $key . '=' . sanitize_text_field( (string) $id ), (array) ( $details['ids'] ?? [] ) );
				$omitted   = (int) ( $details['omitted'] ?? 0 );
				$omitted_message = $omitted
					? sprintf(
						/* translators: %d: number of row identities omitted from the restore log. */
						__( '; %d additional row identity/identities omitted by the log limit.', 'backupridge' ),
						$omitted
					)
					: '';
				$this->log_manager->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: 1: rows skipped, 2: database table, 3: capped row key/identity list, 4: omitted-row note. */
						__( 'URL replacement skipped %1$d row(s) in table %2$s because the destination conflicts with a unique index. Row identities: %3$s%4$s', 'backupridge' ),
						(int) $details['count'],
						sanitize_text_field( (string) $table ),
						$identities ? implode( ', ', $identities ) : __( 'none recorded', 'backupridge' ),
						$omitted_message
					)
				);
			}
			$this->finish_restore(
				$job_id,
				(array) $state['components'],
				[ 'imported_site_urls' => $published['source_urls'] ?? [] ],
				(array) $state['manifest'],
				(string) $state['site_url'],
				(string) $state['home_url'],
				(bool) $state['snapshot'],
				(bool) $state['wpress'],
				$url_result
			);
			wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
			wp_delete_file( $path );
			if ( is_file( (string) $state['path'] ) ) {
				wp_delete_file( (string) $state['path'] );
			}
			try {
				$import->clean_up( $published['tables'] );
			} catch ( \Throwable $cleanup_error ) {
				$this->log_manager->log( $job_id, 'warning', 'Could not remove the pre-restore tables.' );
			}
			do_action( 'backupridge_restore_completed', $job_id );
		} catch ( \Throwable $error ) {
			$attempts = (int) ( $status['db_retry_count'] ?? 0 );
			if ( $retryable_batch && $attempts < 3 && in_array( $error->getCode(), [ 1205, 1213, 2006, 2013 ], true ) ) {
				$this->log_manager->log(
					$job_id,
					'warning',
					sprintf( 'Retrying database restore batch after MySQL error %d (retry %d of 3).', $error->getCode(), $attempts + 1 )
				);
				$this->set_restore_status( $job_id, [ 'db_retry_count' => $attempts + 1 ] );
				return true;
			}
			$message = $error instanceof \mysqli_sql_exception
				? __( 'The database server could not apply this restore batch.', 'backupridge' )
				: $error->getMessage();
			self::set_failed_restore_status( $job_id, $message );
			if ( $import instanceof StagedDatabaseImport && is_array( $state ) ) {
				$this->discard_database_batch( $import, $state, $job_id );
			}
			wp_clear_scheduled_hook( 'backupridge_continue_database_restore', [ $job_id, $token ] );
			wp_delete_file( $path );
		} finally {
			if ( null !== $stop_watching ) {
				$stop_watching();
			}
			$this->lock_manager->release( $site_lock, true );
			$this->lock_manager->release( $job_id, true );
		}
		return true;
	}

	/**
	 * Stage one transactionally checkpointed batch.
	 *
	 * @param StagedDatabaseImport $import Staging session.
	 * @param string               $path   SQL dump.
	 * @param string               $source Source table prefix.
	 * @param string               $target Destination table prefix.
	 * @return int Committed byte position.
	 */
	protected function run_database_batch( StagedDatabaseImport $import, string $path, string $source, string $target ): int {
		return $import->batch( $path, $source, $target, 20.0, \Closure::fromCallable( [ $this, 'split_insert_statement_in_half' ] ) );
	}
	/**
	 * Release staging storage without deleting pre-restore copies after publication.
	 *
	 * @param StagedDatabaseImport $import Staging session.
	 * @param array<string, mixed> $state  Restore inputs.
	 * @param string               $job_id Backup job ID.
	 */
	private function discard_database_batch( StagedDatabaseImport $import, array $state, string $job_id ): void {
		try {
			$import->discard();
			if ( isset( $state['path'] ) ) {
				wp_delete_file( (string) $state['path'] );
			}
		} catch ( \Throwable $cleanup_error ) {
			$this->log_manager->log( $job_id, 'warning', 'Could not remove temporary database restore data.' );
		}
	}

	/**
	 * Read source URLs before the staged options receive destination URLs.
	 *
	 * @param StagedDatabaseImport       $import Staging session.
	 * @param array<string, string|bool> $tables Tables to publish.
	 * @return array<string, string> Original source URLs by option name.
	 */
	private function read_staged_site_urls( StagedDatabaseImport $import, array $tables ): array {
		global $wpdb;
		if ( ! isset( $tables[ $wpdb->options ] ) ) {
			return [];
		}
		$table = trim( $import->stage_name( $wpdb->options ), '`' );
		$urls  = [];
		foreach ( [ 'siteurl', 'home' ] as $option ) {
			$urls[ $option ] = (string) $wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $option )
			);
		}
		return $urls;
	}

	/**
	 * Overlay destination settings before making the staged options table live.
	 *
	 * @param StagedDatabaseImport       $import Staging session.
	 * @param array<string, string|bool> $tables Tables to publish.
	 * @param array<string, mixed>       $state  Restore inputs.
	 * @throws \RuntimeException If the options cannot be preserved.
	 */
	private function preserve_staged_options( StagedDatabaseImport $import, array $tables, array $state ): void {
		global $wpdb;
		if ( ! isset( $tables[ $wpdb->options ] ) ) {
			return;
		}
		$saved         = $this->save_plugin_options_before_import();
		$live          = $wpdb->options;
		$stage         = $import->stage_name( $live );
		$wpdb->options = trim( $stage, '`' );
		try {
			$this->restore_plugin_options_after_import( $saved );
			$this->purge_imported_backupridge_state();
			$raw    = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'active_plugins' ) );
			$active = is_string( $raw ) ? @unserialize( $raw, [ 'allowed_classes' => false ] ) : [];
			$active = is_array( $active ) ? $active : [];
			if ( defined( 'BACKUPRIDGE_PLUGIN_FILE' ) ) {
				$active[] = plugin_basename( BACKUPRIDGE_PLUGIN_FILE );
			}
			$values = [
				'active_plugins' => serialize( array_values( array_unique( $active ) ) ),
				'siteurl'        => (string) $state['site_url'],
				'home'           => (string) $state['home_url'],
			];
			foreach ( $values as $name => $value ) {
				if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $wpdb->options, $name, $value ) ) ) {
					throw new \RuntimeException( __( 'Could not preserve the destination settings for the restored database.', 'backupridge' ) );
				}
			}
		} finally {
			$wpdb->options = $live;
		}
	}

	/**
	 * Record an observed PHP fatal before attempting database recovery.
	 *
	 * @param string                                 $job_id Backup job ID.
	 * @param string                                 $path   Status file path captured before restore.
	 * @param array{type: int, message: string}|null $error  Last PHP error.
	 * @return void
	 */
	private function record_restore_fatal( string $job_id, string $path, ?array $error ): void {
		if ( null === $error || ! in_array( $error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ], true ) ) {
			return;
		}

		if ( str_starts_with( $error['message'], 'Allowed memory size' ) ) {
			$reason = __( 'Your server reached its memory limit during the restore. Review the restore log and contact your hosting provider before trying again.', 'backupridge' );
		} elseif ( str_starts_with( $error['message'], 'Maximum execution time' ) ) {
			$reason = __( 'Your server reached its time limit during the restore. Review the restore log and contact your hosting provider before trying again.', 'backupridge' );
		} else {
			$reason = __( 'Your server stopped the restore before it finished. Review the restore log and contact your hosting provider before trying again.', 'backupridge' );
		}

		$status = self::read_restore_status_file( $path );
		if ( 'complete' === ( $status['phase'] ?? '' ) ) {
			return;
		}
		$status = array_merge(
			$status,
			[ 'phase' => 'failed', 'failed_phase' => $status['failed_phase'] ?? $status['phase'] ?? '', 'error' => $reason, 'error_code' => 'restore_php_fatal' ]
		);
		self::write_restore_status_file( $path, $status );
		try {
			$this->log_manager->log( $job_id, 'critical', $error['message'] );
		} finally {
			if ( null !== $this->recover_db_import ) {
				( $this->recover_db_import )();
			}
			self::persist_restore_status_option( $job_id, $status );
		}
	}

	/**
	 * Get path to file-based restore status (survives DB import during restore).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return string Absolute path to status file.
	 */
	private static function get_restore_status_file_path( string $job_id ): string {
		$basedir = self::resolve_uploads_basedir();
		if ( '' === $basedir ) {
			return '';
		}
		// Always return the intended path when uploads exists; persist_restore_status() mkdirs
		// uploads/backupridge. Requiring the directory here prevented file writes on first run
		// and left status only in wp_options — which is wiped during DB import, so polling stuck on "pending".
		$backupridge_dir = $basedir . '/backupridge';
		$safe            = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $job_id );
		$safe            = substr( $safe, 0, 200 );
		return $backupridge_dir . '/' . self::STATUS_FILE_PREFIX . $safe . '.json';
	}

	/**
	 * Get the public URL of the restore status file for direct polling.
	 *
	 * During DB import, WordPress bootstrap fails (no DB connection), so the
	 * AJAX status endpoint is unreachable. The frontend falls back to fetching
	 * this URL directly — it serves a static JSON file with no DB dependency.
	 *
	 * @since 1.20.22
	 *
	 * @param string $job_id Job ID.
	 * @return string Status file URL, or empty string if unavailable.
	 */
	public static function get_restore_status_url( string $job_id ): string {
		$upload_dir = wp_upload_dir( null, false );
		if ( ! empty( $upload_dir['baseurl'] ) ) {
			$safe = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $job_id );
			$safe = substr( $safe, 0, 200 );
			return $upload_dir['baseurl'] . '/backupridge/' . self::STATUS_FILE_PREFIX . $safe . '.json';
		}
		return '';
	}

	/**
	 * Resolve uploads base directory without hard dependency on DB availability.
	 *
	 * During DB restore/import, wp_upload_dir() can fail when options tables are
	 * temporarily unavailable. In that case this method returns empty string and
	 * callers should fallback to option-based status.
	 *
	 * @since 1.20.9
	 *
	 * @return string Uploads base directory or empty string.
	 */
	private static function resolve_uploads_basedir(): string {
		$basedir = '';

		if ( function_exists( 'wp_upload_dir' ) ) {
			try {
				$upload_dir = wp_upload_dir();
				$has_error  = ! empty( $upload_dir['error'] );
				$basedir    = ! $has_error && isset( $upload_dir['basedir'] ) ? (string) $upload_dir['basedir'] : '';
			} catch ( \Throwable $e ) {
				// Ignore and return empty.
				unset( $e );
			}
		}

		if ( '' !== $basedir ) {
			return $basedir;
		}

		return '';
	}

	/**
	 * Get restore status for a job (file first, then option so status survives DB import).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed> Status (phase, progress, message, error).
	 */
	public static function get_restore_status( string $job_id ): array {
		$status    = self::read_restore_status( $job_id, self::get_restore_status_file_path( $job_id ) );
		$heartbeat = $status['heartbeat_at'] ?? null;
		if ( is_int( $heartbeat ) && isset( $status['phase'] ) && ! in_array( $status['phase'], [ 'complete', 'failed' ], true ) ) {
			// A staged checkpoint can sit idle until the dashboard or cron starts its next batch.
			$warning_seconds           = false === ( $status['heartbeat_expected'] ?? true ) ? self::OPAQUE_HEARTBEAT_WARNING_SECONDS : self::HEARTBEAT_WARNING_SECONDS;
			$status['heartbeat_stale'] = empty( $status['db_restore_id'] ) && time() - $heartbeat >= $warning_seconds;
		}
		return $status;
	}

	/**
	 * Read persisted status without adding information derived by polling.
	 *
	 * @param string $job_id Job ID.
	 * @param string $path   Status file path.
	 * @return array<string, mixed>
	 */
	private static function read_restore_status( string $job_id, string $path ): array {
		$status = self::read_restore_status_file( $path );
		if ( [] !== $status ) {
			return $status;
		}
		$opt = [];
		try {
			$opt = get_option( self::STATUS_OPTION_PREFIX . $job_id, [] );
		} catch ( \Throwable $e ) {
			// DB can be temporarily unavailable mid-restore; return best effort.
			unset( $e );
		}
		return is_array( $opt ) ? $opt : [];
	}

	/**
	 * Read status from the file shared with static polling.
	 *
	 * @param string $path Status file path.
	 * @return array<string, mixed>
	 */
	private static function read_restore_status_file( string $path ): array {
		if ( '' === $path || ! is_readable( $path ) ) {
			return [];
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local status file for restore polling.
		$raw     = file_get_contents( $path );
		$decoded = false === $raw ? null : json_decode( $raw, true );
		return is_array( $decoded ) && isset( $decoded['phase'] ) ? $decoded : [];
	}

	/**
	 * Persist restore status to file (and option) so polling survives DB import.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $job_id    Job ID.
	 * @param array<string, mixed> $status    Status data.
	 * @param string|null          $path      Previously resolved status file path.
	 * @param bool                 $file_only Store progress without accessing wp_options.
	 * @return void
	 */
	private static function persist_restore_status( string $job_id, array $status, ?string $path = null, bool $file_only = false ): void {
		$path    = $path ?? self::get_restore_status_file_path( $job_id );
		$current = [];
		if ( ! in_array( $status['phase'] ?? null, [ 'safety', 'starting' ], true ) ) {
			$current = $file_only ? self::read_restore_status_file( $path ) : self::read_restore_status( $job_id, $path );
		}
		if ( 'failed' === ( $status['phase'] ?? null ) && 'failed' !== ( $current['phase'] ?? null ) ) {
			$status['failed_phase'] = $current['phase'] ?? '';
		}
		if ( isset( $status['phase'] ) && ( $current['phase'] ?? null ) !== $status['phase'] ) {
			$status['heartbeat_expected'] ??= true;
		}
		$merged = array_merge( $current, $status, [ 'heartbeat_at' => time() ] );

		self::write_restore_status_file( $path, $merged );
		if ( ! $file_only ) {
			self::persist_restore_status_option( $job_id, $merged );
		}
	}

	/**
	 * Replace the status file without exposing a partial write to pollers.
	 *
	 * @param string               $path   Status file path.
	 * @param array<string, mixed> $status Status data.
	 * @return void
	 */
	private static function write_restore_status_file( string $path, array $status ): void {
		if ( '' === $path ) {
			return;
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$json = wp_json_encode( $status );
		if ( false === $json ) {
			return;
		}
		$temp = $path . '.tmp-' . uniqid();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Stage local status JSON beside the destination for atomic replacement.
		if ( strlen( $json ) === file_put_contents( $temp, $json ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of the local status file.
			if ( rename( $temp, $path ) ) {
				return;
			}
			// Windows can reject an overwrite while a static poll holds the file open.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A complete temporary write succeeded, so retry the destination under a lock.
			file_put_contents( $path, $json, LOCK_EX );
		}
		if ( is_file( $temp ) ) {
			wp_delete_file( $temp );
		}
	}

	/**
	 * Mirror status in the database when it is available.
	 *
	 * @param string               $job_id Job ID.
	 * @param array<string, mixed> $merged Status data.
	 * @return void
	 */
	private static function persist_restore_status_option( string $job_id, array $merged ): void {
		// Best-effort option persist. During DB import, wp_options may be
		// dropped/recreated causing update_option to fail; file is authoritative.
		try {
			OptionPersistence::persist_with_retry( self::STATUS_OPTION_PREFIX . $job_id, $merged, false );
		} catch ( \Throwable $e ) {
			// Swallow — file already persisted above.
			unset( $e );
		}
	}

	/**
	 * Set initial restore status before run() (so first poll sees a status).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public static function set_initial_restore_status( string $job_id ): void {
		self::persist_restore_status(
			$job_id,
			[
				'phase'                        => 'starting',
				'progress'                     => 0,
				'message'                      => __( 'Restore started.', 'backupridge' ),
				'db_offset'                    => 0,
				'db_batches'                   => 0,
				'db_restore_id'                => '',
				'db_finishing'                 => false,
				'db_retry_count'               => 0,
				'error'                        => '',
				'error_code'                   => '',
				'warnings'                     => [],
				'search_replace'               => null,
				'pre_restore_snapshot_created' => false,
			]
		);
	}

	/**
	 * Persist a failed restore status for a job.
	 *
	 * Used as a fallback by AJAX endpoints when unexpected throwables occur.
	 *
	 * @since 1.17.2
	 *
	 * @param string $job_id Job ID.
	 * @param string $error_message Error message to persist.
	 *
	 * @return void
	 */
	public static function set_failed_restore_status( string $job_id, string $error_message ): void {
		self::persist_restore_status(
			$job_id,
			[
				'phase' => 'failed',
				'error' => $error_message,
			]
		);
	}

	/**
	 * Set restore status for a job.
	 *
	 * @param string               $job_id Job ID.
	 * @param array<string, mixed> $status Status data.
	 * @return void
	 */
	protected function set_restore_status( string $job_id, array $status ): void {
		// The live SQL import replaces wp_options. WordPress can still cache the
		// old status row, so update_option retries would stall each progress tick.
		$file_only = null !== $this->recover_db_import && 'db' === ( $status['phase'] ?? null );
		self::persist_restore_status( $job_id, $status, $this->restore_status_path, $file_only );
	}

	/**
	 * Plan a chain restore for a differential backup (#339).
	 *
	 * Resolves the baseline the differential pairs with, within the job's own stream (#341),
	 * - `standalone` — not a differential (single-archive restore, or a differential whose
	 *   baseline is itself which cannot happen in practice);
	 * - `chain`      — differential with a resolvable, complete baseline (`baseline_job` set);
	 * - `legacy`     — differential with no resolvable baseline (pre-redesign job, or an
	 *   uploaded differential): fall back to the #329 acknowledged-standalone restore;
	 * - `error`      — differential whose named baseline is missing/incomplete: fail with an
	 *   actionable message (`error` set).
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $job            Job data.
	 * @param array<string, mixed> $source_options Source options.
	 * @return array{mode: string, baseline_job?: array<string, mixed>, error?: string}
	 */
	private function plan_restore_chain( array $job, array $source_options ): array {
		if ( ! TaskManager::is_differential_job( $job ) ) {
			return [ 'mode' => 'standalone' ];
		}

		$baseline_id = isset( $job['incremental_baseline_id'] ) ? (string) $job['incremental_baseline_id'] : '';
		$source      = (string) ( $source_options['source'] ?? 'local' );

		// A pre-redesign job carries no baseline id; an uploaded differential has no backup
		// job to resolve. Both fall back to the acknowledged-standalone path (#329).
		if ( '' === $baseline_id || ( $job['id'] ?? '' ) === $baseline_id || 'upload' === $source ) {
			return [ 'mode' => 'legacy' ];
		}

		$baseline = $this->task_manager->get_job( $baseline_id );
		$status   = is_array( $baseline ) ? (string) ( $baseline['status'] ?? '' ) : '';
		if ( ! is_array( $baseline ) || ( 'complete' !== $status && 'complete_with_warnings' !== $status ) ) {
			return [
				'mode'  => 'error',
				'error' => $this->build_baseline_missing_error( is_array( $baseline ) ? $baseline : [ 'id' => $baseline_id ] ),
			];
		}

		return [ 'mode' => 'chain', 'baseline_job' => $baseline ];
	}

	/**
	 * Build an actionable "baseline missing" error that names the baseline (#339).
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $baseline Baseline job (or a stub carrying its id).
	 * @return string
	 */
	private function build_baseline_missing_error( array $baseline ): string {
		$label = '';
		if ( ! empty( $baseline['backup_name'] ) && is_string( $baseline['backup_name'] ) ) {
			$label = (string) $baseline['backup_name'];
		}
		$when = (int) ( $baseline['backup_start_time'] ?? $baseline['created_at'] ?? 0 );
		if ( '' === $label && $when > 0 && function_exists( 'wp_date' ) ) {
			$label = (string) wp_date( 'Y-m-d H:i', $when );
		}
		if ( '' === $label ) {
			$label = isset( $baseline['id'] ) ? (string) $baseline['id'] : '';
		}

		return sprintf(
			/* translators: %s: baseline (full) backup label or date. */
			__( 'This differential backup depends on its baseline full backup (%s), which is missing or unreachable from the selected source. Restore or re-download that full backup first, then try again.', 'backupridge' ),
			$label
		);
	}

	/**
	 * Read the embedded self-describing full-state manifest from a set of archive parts (#345).
	 *
	 * Works from the archives alone (no wp_options), so it is portable to a new site, a
	 *
	 * @since 1.29.0
	 *
	 * @param array<int, string> $archive_paths Archive part paths.
	 * @return array<string, mixed>|null Parsed manifest, or null when absent/unreadable.
	 */
	private function read_embedded_fullstate( array $archive_paths ): ?array {
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || ! is_readable( $path ) ) {
				continue;
			}

			// ZIP — the only archive format the plugin produces (#729).
			$zip = new \ZipArchive();
			if ( true === $zip->open( $path, \ZipArchive::RDONLY ) ) {
				$content = $zip->getFromName( FullStateManifest::FILENAME );
				$zip->close();
				if ( is_string( $content ) && '' !== $content ) {
					$parsed = FullStateManifest::parse( $content );
					if ( null !== $parsed ) {
						return $parsed;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Remove files present in the baseline but absent from the differential's full state (#339).
	 *
	 * After extracting baseline + differential, any path that the baseline shipped but the
	 * differential's full-state manifest (#345) does not list was deleted since the baseline;
	 * delete it so the restored tree is an exact point-in-time copy. Reasoned entirely from
	 * (with a logged warning) if either manifest is unavailable.
	 *
	 * @since 1.29.0
	 *
	 * @param string                $job_id          Restore job id (for logging).
	 * @param array<int, string>    $diff_paths      Differential archive parts.
	 * @param array<int, string>    $baseline_paths  Baseline archive parts.
	 * @param array<int, string>    $components      Components being restored.
	 * @param array<string, string> $component_roots Component => live root directory.
	 * @return void
	 */
	private function reconcile_chain_deletions( string $job_id, array $diff_paths, array $baseline_paths, array $components, array $component_roots ): void {
		$diff_manifest     = $this->read_embedded_fullstate( $diff_paths );
		$baseline_manifest = $this->read_embedded_fullstate( $baseline_paths );
		if ( null === $diff_manifest || null === $baseline_manifest ) {
			$this->log_manager->log( $job_id, 'warning', 'Chain restore: full-state manifest unavailable; skipping deletion reconciliation (files deleted since the baseline may remain).' );
			return;
		}

		$deleted = 0;
		foreach ( $components as $component ) {
			if ( 'database' === $component || empty( $component_roots[ $component ] ) ) {
				continue;
			}
			$root       = rtrim( (string) $component_roots[ $component ], '/' );
			$keep       = array_flip( FullStateManifest::all_paths( $diff_manifest, [ $component ] ) );
			$prefix     = $component . '/';
			$prefix_len = strlen( $prefix );

			foreach ( FullStateManifest::all_paths( $baseline_manifest, [ $component ] ) as $rel ) {
				if ( isset( $keep[ $rel ] ) ) {
					continue; // Still present in the point-in-time tree.
				}
				// Map "<component>/<sub>" to the live path; reject anything that does not sit
				// under the expected component prefix (defensive against a tampered manifest).
				if ( 0 !== strncmp( $rel, $prefix, $prefix_len ) ) {
					continue;
				}
				$sub = substr( $rel, $prefix_len );
				if ( '' === $sub || false !== strpos( $sub, '..' ) ) {
					continue;
				}
				$target = $root . '/' . $sub;
				if ( is_file( $target ) || is_link( $target ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Removing a restored file to match the point-in-time tree.
					if ( @unlink( $target ) ) {
						++$deleted;
					}
				}
			}
		}

		if ( $deleted > 0 ) {
			$this->log_manager->log( $job_id, 'info', sprintf( 'Chain restore: removed %d file(s) deleted since the baseline to match the point-in-time backup.', $deleted ) );
		}
	}

	/**
	 * Resolve archive list for the chosen source (local, remote, or upload).
	 *
	 * @param string               $job_id         Job ID.
	 * @param array<string, mixed> $job            Job data.
	 * @param array<string, mixed> $source_options Source options (source, provider_id, upload_path).
	 * @param string               $source         Source key: local, remote, upload.
	 * @return array<int, string> List of archive paths to use for restore.
	 * @throws \RuntimeException If source=remote and download fails, or source=upload and path invalid.
	 */
	private function resolve_archives_for_source( string $job_id, array $job, array $source_options, string $source ): array {
		if ( 'remote' === $source ) {
			$provider_id = $source_options['provider_id'] ?? '';
			if ( '' === $provider_id ) {
				throw new \RuntimeException( __( 'Provider ID is required for restore from remote storage.', 'backupridge' ) );
			}
			if ( null === $this->remote_downloader ) {
				throw new \RuntimeException( __( 'Remote download is not available.', 'backupridge' ) );
			}
			$this->set_restore_status( $job_id, [ 'phase' => 'download', 'progress' => 5, 'message' => __( 'Downloading archives from remote storage...', 'backupridge' ) ] );
			$on_progress = function ( $downloaded_bytes, $total_bytes, $file_index, $file_count ) use ( $job_id ) {
				$n = $file_index + 1;
				// Start of file: progress 5%–14%; end of file: progress up to 15%.
				$done = $downloaded_bytes > 0;
				$p    = $file_count > 0
					? 5 + (int) round( 10 * ( $done ? $n : $file_index ) / $file_count )
					: 5;
				$p    = min( 15, max( 5, $p ) );
				$msg  = sprintf(
					/* translators: 1: current file number, 2: total file count */
					__( 'Downloading file %1$d of %2$d...', 'backupridge' ),
					$n,
					$file_count
				);
				$this->set_restore_status( $job_id, [ 'phase' => 'download', 'progress' => $p, 'message' => $msg, 'heartbeat_expected' => $done ] );
			};
			return $this->remote_downloader->download( $job, $provider_id, $on_progress, $this->restore_heartbeat_callback( $job_id ) );
		}

		if ( 'upload' === $source ) {
			$upload_path = $source_options['upload_path'] ?? '';
			if ( '' === $upload_path || ! is_readable( $upload_path ) ) {
				throw new \RuntimeException( __( 'Uploaded archive path is missing or not readable.', 'backupridge' ) );
			}
			$this->set_restore_status( $job_id, [ 'phase' => 'validating', 'progress' => 5, 'message' => __( 'Validating uploaded archive...', 'backupridge' ) ] );
			return [ $upload_path ];
		}

		// Local: use job archives; return only readable paths so empty means "none available".
		$archives = $job['archives'] ?? [];
		$list     = is_array( $archives ) ? array_values( array_filter( $archives, 'is_string' ) ) : [];
		return $this->resolve_archive_paths( $list, $job );
	}

	/**
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return string Error message.
	 */
	private function build_no_archives_error( array $job ): string {
		$remote_archives = $job['remote_archives'] ?? [];
		$has_remote      = is_array( $remote_archives ) && ! empty( $remote_archives );
		$settings        = get_option( 'backupridge_settings', [] );
		$providers       = $settings['storage_providers'] ?? [];
		$names           = [];
		if ( $has_remote ) {
			foreach ( array_keys( $remote_archives ) as $pid ) {
				$names[] = $providers[ $pid ]['name'] ?? $pid;
			}
		}
		$names_str = ! empty( $names ) ? implode( ', ', array_slice( $names, 0, 5 ) ) : '';

		if ( $has_remote && '' !== $names_str ) {
			return __( 'Local archives not found. This backup is available on remote storage. Use the restore modal to select a remote source.', 'backupridge' );
		}
		return __( 'Local archives were deleted and no remote copies are available. You can restore from an uploaded ZIP file.', 'backupridge' );
	}

	/**
	 * Conservative decompression-expansion allowance applied to the largest single archive
	 * part when estimating restore disk-space requirements (#1099). The manifest records only
	 * per-part checksums, not per-file uncompressed sizes, so an exact figure is not knowable
	 * before downloading; this is a deliberately conservative stand-in, filterable via
	 * `backupridge_restore_disk_preflight_required_bytes`, pending #1103's measured numbers
	 * from a real constrained host.
	 *
	 * @var float
	 */
	private const RESTORE_DISK_PREFLIGHT_PART_MULTIPLIER = 2.0;

	/**
	 * BackupEngine::DISK_PREFLIGHT_WARN_MULTIPLIER on the backup side.
	 *
	 * @var float
	 */
	private const RESTORE_DISK_PREFLIGHT_WARN_MULTIPLIER = 1.5;

	/**
	 * Fixed headroom added on top of the estimate, for job-status writes, decrypt temp copies,
	 * and other small transients the estimate does not itemize.
	 *
	 * @var int
	 */
	private const RESTORE_DISK_PREFLIGHT_HEADROOM_BYTES = 50 * 1024 * 1024;

	/**
	 * Disk-space preflight before downloading or extracting anything for this restore (#1099).
	 *
	 * The single biggest blocker on a near-full host is the downloaded archive; streaming
	 * download+extract+release (run_streaming_remote_extract()) bounds that to roughly one
	 * archive part rather than the whole backup, so the estimate here is built around the
	 * largest single part this restore will ever hold locally at once -- not the full archive
	 * size -- plus a rough allowance for the live database if the database component is being
	 * restored (the common case is restoring a recent backup back onto the same site, so the
	 * site's current DB size is a reasonable stand-in for the incoming one).
	 *
	 * Same graceful degradation as DiskSpaceReserve/BackupEngine's own preflight: skip (do not
	 *
	 * @since 1.40.0
	 *
	 * @param string               $job_id         Job ID (for status/log).
	 * @param array<string, mixed> $job            Job data.
	 * @param array<string>        $components     Components being restored.
	 * @param string               $source         'local'|'remote'|'upload'.
	 * @param array<string, mixed> $source_options  Restore source options (see run()).
	 * @return void
	 */
	private function run_restore_disk_preflight( string $job_id, array $job, array $components, string $source, array $source_options ): void {
		$largest_part_bytes = $this->estimate_largest_restore_part_bytes( $job, $source, $source_options );
		$db_bytes           = in_array( 'database', $components, true ) ? $this->estimate_current_db_bytes() : 0;

		$required_bytes = (int) round( $largest_part_bytes * self::RESTORE_DISK_PREFLIGHT_PART_MULTIPLIER ) + $db_bytes + self::RESTORE_DISK_PREFLIGHT_HEADROOM_BYTES;
		$required_bytes = (int) apply_filters( 'backupridge_restore_disk_preflight_required_bytes', $required_bytes, $job, $components, $source );
		if ( $required_bytes <= 0 ) {
			return;
		}

		$check_dir  = is_dir( $this->backupridge_dir . '/tmp' ) ? $this->backupridge_dir . '/tmp' : $this->backupridge_dir;
		$status     = DiskSpaceReserve::check_path( $check_dir, DiskSpaceReserve::MODE_ABSOLUTE, $required_bytes / ( 1024 * 1024 ), 0.0 );
		$free_bytes = $status['free_bytes'];

		if ( null === $free_bytes ) {
			$this->log_manager->log( $job_id, 'info', __( 'Could not determine free disk space; skipping the pre-restore disk-space check.', 'backupridge' ) );
			return;
		}

		if ( ! $status['ok'] ) {
			$error = sprintf(
				/* translators: 1: free disk space, 2: estimated space required */
				__( 'Restore preflight failed: not enough free disk space to restore -- %1$s free, approximately %2$s required. Stopping before any file on this site is touched or downloaded. Free up space, or restore from a smaller archive (e.g. excluding uploads via Quick Restore), then try again.', 'backupridge' ),
				size_format( $free_bytes, 1 ),
				size_format( $required_bytes, 1 )
			);
			$this->set_restore_status( $job_id, [ 'phase' => 'failed', 'error' => $error ] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( $error );
		}

		if ( $free_bytes < (int) ( $required_bytes * self::RESTORE_DISK_PREFLIGHT_WARN_MULTIPLIER ) ) {
			$message = sprintf(
				/* translators: 1: free disk space, 2: estimated space required */
				__( 'Low disk space before starting this restore: %1$s free, approximately %2$s required. The restore may fail partway through if the estimate is off.', 'backupridge' ),
				size_format( $free_bytes, 1 ),
				size_format( $required_bytes, 1 )
			);
			$this->log_manager->log( $job_id, 'warning', $message );
			// Reuse the existing health-advisory channel (#1098) rather than building a second
			// notification path for the same concern -- same reuse BackupEngine's own preflight makes.
			do_action( 'backupridge_health_advisory_triggered', $job_id, $message );
		}
	}

	/**
	 * Estimate the largest single archive part this restore will hold locally at once.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job            Job data.
	 * @param string               $source         'local'|'remote'|'upload'.
	 * @param array<string, mixed> $source_options Restore source options.
	 * @return int Estimated largest part size in bytes (0 if unknown).
	 */
	private function estimate_largest_restore_part_bytes( array $job, string $source, array $source_options ): int {
		if ( 'upload' === $source ) {
			$path = $source_options['upload_path'] ?? '';
			if ( '' !== $path && is_readable( $path ) ) {
				$size = @filesize( $path );
				return false !== $size ? (int) $size : 0;
			}
			return 0;
		}

		if ( 'local' === $source ) {
			$largest = 0;
			foreach ( (array) ( $job['archives'] ?? [] ) as $path ) {
				if ( ! is_string( $path ) || ! is_readable( $path ) ) {
					continue;
				}
				$size = @filesize( $path );
				if ( false !== $size && (int) $size > $largest ) {
					$largest = (int) $size;
				}
			}
			return $largest;
		}

		// Remote: nothing local to inspect yet. Use the split threshold this job actually ran
		// with (settings_snapshot, taken at backup time) as the ceiling for one part, falling
		// back to the average part size derived from the job's own recorded total when the
		// snapshot is unavailable (older jobs). Take the larger of the two estimates.
		$settings      = $job['settings_snapshot'] ?? [];
		$configured_mb = (int) ( $settings['archive_max_size_mb'] ?? 100 );
		$from_settings = max( 0, $configured_mb ) * 1024 * 1024;

		$archives_count = is_array( $job['archives'] ?? null ) ? count( $job['archives'] ) : 0;
		$total_bytes    = (int) ( $job['archive_total_bytes'] ?? 0 );
		$from_average   = $archives_count > 0 ? (int) ceil( $total_bytes / $archives_count ) : 0;

		return max( $from_settings, $from_average );
	}

	/**
	 * Estimate current live database size (data + index bytes), used as a stand-in for the
	 * incoming database's size when restoring the database component (#1099).
	 *
	 * @since 1.40.0
	 *
	 * @return int Estimated bytes (0 if $wpdb unavailable or query fails).
	 */
	private function estimate_current_db_bytes(): int {
		global $wpdb;
		if ( ! $wpdb ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- information_schema aggregate has no WP API equivalent; result is volatile per-request so caching would mislead size estimates.
		$result = $wpdb->get_var(
			'SELECT SUM(data_length + index_length)
			FROM information_schema.TABLES
			WHERE table_schema = DATABASE()'
		);
		return $result ? (int) $result : 0;
	}

	/**
	 * Stream-download, extract, and locally release each archive part in turn for a standalone
	 * remote restore (#1099) -- the disk-heavy case this issue targets. Peak local disk during
	 * the extract phase drops from "the whole downloaded archive" to roughly one part, mirroring
	 * #1095's rolling upload on the backup side.
	 *
	 * Scoped to standalone restores only. A differential (chain) restore's deletion
	 * reconciliation (reconcile_chain_deletions()) re-opens the archive after extraction to
	 * read its embedded full-state manifest, which streaming's per-part deletion would break --
	 * and a differential archive is the smaller half of a chain restore anyway, so the disk
	 * pressure this exists to relieve is concentrated in the standalone/full-backup case. See
	 * run()'s $use_streaming_download.
	 *
	 * @since 1.40.0
	 *
	 * @param string                $job_id          Job ID (for status/log/lock).
	 * @param array<string, mixed>  $job             Job data.
	 * @param array<string>         $components      Components being restored.
	 * @param string                $provider_id     Storage provider ID to download from.
	 * @param string                $extract_base    Restore extract base dir.
	 * @param array<string, string> $component_roots Component => live root directory.
	 * @return void
	 * @throws \RuntimeException If remote download is unavailable, or rethrown from download, decrypt, or extract failure.
	 */
	private function run_streaming_remote_extract( string $job_id, array $job, array $components, string $provider_id, string $extract_base, array $component_roots ): void {
		if ( null === $this->remote_downloader ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( __( 'Remote download is not available.', 'backupridge' ) );
		}

		$extract_opts = [
			'components'       => $components,
			'exclude_prefixes' => [ 'plugins/backupridge/' ],
			'component_roots'  => $component_roots,
		];

		$this->set_restore_status( $job_id, [ 'phase' => 'download', 'progress' => 15, 'message' => __( 'Downloading and unpacking your backup, one part at a time...', 'backupridge' ) ] );

		$process_part = function ( string $local_path, int $index, int $count ) use ( $job_id, $job, $extract_base, $extract_opts ): void {
			$this->extract_streamed_part( $job_id, $local_path, $index, $count, $job, $extract_base, $extract_opts );
		};

		$on_progress = function ( int $bytes ) use ( $job_id ): void {
			if ( 0 === $bytes ) {
				$this->set_restore_status(
					$job_id,
					[
						'phase'              => 'download',
						'message'            => __( 'Downloading and unpacking your backup, one part at a time...', 'backupridge' ),
						'heartbeat_expected' => false,
					]
				);
			}
		};
		$this->remote_downloader->download_streaming( $job, $provider_id, $process_part, $on_progress, $this->restore_heartbeat_callback( $job_id ) );
	}

	/**
	 * Decrypt (if needed) and extract one already-downloaded archive part -- the per-part
	 * callback for run_streaming_remote_extract() (#1099). The downloaded copy at $local_path
	 * is removed by RemoteArchiveDownloader::download_streaming() immediately after this
	 * returns; any transient decrypted copy made here is removed before returning so it never
	 * adds to the peak this streaming path exists to bound.
	 *
	 * @since 1.40.0
	 *
	 * @param string               $job_id       Job ID (for status/log/lock).
	 * @param string               $local_path   Downloaded part's local path.
	 * @param int                  $index        Zero-based part index.
	 * @param int                  $count        Total part count.
	 * @param array<string, mixed> $job          Job data (settings_snapshot for encryption).
	 * @param string               $extract_base Restore extract base dir.
	 * @param array<string, mixed> $extract_opts Base ArchiveExtractor options (components, exclude_prefixes, component_roots).
	 * @return void
	 * @throws \RuntimeException|\Throwable Rethrown from extraction failure.
	 */
	private function extract_streamed_part( string $job_id, string $local_path, int $index, int $count, array $job, string $extract_base, array $extract_opts ): void {
		$this->lock_manager->refresh( $job_id );

		$path_to_extract = $local_path;
		$decrypted_path  = null;

		$throttle_last                 = 0.0;
		$part_opts                     = $extract_opts;
		$part_opts['extract_progress'] = [
			'done'     => 0,
			'total'    => 0,
			'callback' => function ( int $done, int $total ) use ( &$throttle_last, $job_id, $index, $count ): void {
				$now = microtime( true );
				if ( $total > 0 && $done < $total && ( $now - $throttle_last ) < 1.0 ) {
					return;
				}
				$throttle_last = $now;
				$this->lock_manager->refresh( $job_id );
				$intra   = $total > 0 ? $done / $total : ( $done > 0 ? 1.0 : 0.0 );
				$overall = ( $index + $intra ) / max( 1, $count );
				$pct     = 15 + (int) round( $overall * 54 );
				$pct     = max( 15, min( 69, $pct ) );
				$this->set_restore_status(
					$job_id,
					[
						'phase'    => 'extract',
						'progress' => $pct,
						'message'  => sprintf(
							/* translators: 1: current part number, 2: total part count, 3: approximate progress within this part (0-100) */
							__( 'Downloading and unpacking part %1$d of %2$d. Please wait -- this can take a while. (%3$d%% of this part.)', 'backupridge' ),
							$index + 1,
							$count,
							(int) round( $intra * 100 )
						),
					]
				);
			},
		];

		$extractor = new ArchiveExtractor();
		$extractor->extract_to( [ $path_to_extract ], $extract_base, $part_opts );

		if ( null !== $decrypted_path && is_readable( $decrypted_path ) && function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $decrypted_path );
		}
	}

	/**
	 * Verify a job's recorded local archive parts are still present, readable, and
	 * non-empty before extraction begins (#886, split from #730's item 4).
	 *
	 * `resolve_archive_paths()` silently drops anything unreadable, so without this check
	 * a part that went missing after a fully-verified backup -- truncated by storage-side
	 * corruption, pruned by retention out from under the job record, or simply deleted by
	 * hand -- would let extraction quietly proceed on an incomplete archive set instead of
	 * failing loudly. Catching that here, before `ArchiveExtractor::extract_to()` touches
	 * anything on the target site, is the point: a bad archive discovered mid-extraction
	 * can leave the site partially overwritten with no way back.
	 *
	 * Scope note: this checks presence/readability/non-emptiness of the recorded parts
	 * only. Comparing the archive's actual entry set against a manifest (the other half of
	 * once #885 lands.
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, mixed> $recorded_paths Archive part paths recorded on the job (or
	 *                                          baseline job) at backup completion. Empty
	 *                                          means nothing recorded to check here --
	 *                                          resolve_archives_for_source()'s own
	 *                                          empty-archives error handles that case.
	 * @param string            $label          Human-readable label for this archive set
	 *                                         (e.g. "backup" or "baseline"), for the error.
	 * @return void
	 * @throws \RuntimeException When a recorded part is missing, unreadable, or empty.
	 */
	private function assert_archive_parts_intact( array $recorded_paths, string $label ): void {
		$recorded_paths = array_values( array_filter( $recorded_paths, 'is_string' ) );
		if ( empty( $recorded_paths ) ) {
			return;
		}

		$problems = [];
		foreach ( $recorded_paths as $path ) {
			if ( ! file_exists( $path ) ) {
				$problems[] = sprintf(
					/* translators: %s: archive part file path */
					__( '%s (missing)', 'backupridge' ),
					$path
				);
			} elseif ( ! is_readable( $path ) ) {
				$problems[] = sprintf(
					/* translators: %s: archive part file path */
					__( '%s (not readable)', 'backupridge' ),
					$path
				);
			} elseif ( (int) filesize( $path ) <= 0 ) {
				$problems[] = sprintf(
					/* translators: %s: archive part file path */
					__( '%s (empty)', 'backupridge' ),
					$path
				);
			}
		}

		if ( empty( $problems ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
		throw new \RuntimeException(
			sprintf(
				/* translators: 1: archive set label (e.g. "backup" or "baseline"), 2: itemized list of problems found */
				__( 'Restore preflight failed: the %1$s archive is no longer intact -- %2$s. Stopping before any file on this site is touched. This can happen if a part was deleted, truncated, or corrupted after the backup completed (for example by storage cleanup, retention pruning, or manual deletion).', 'backupridge' ),
				$label,
				implode( '; ', $problems )
			)
		);
	}

	/**
	 * Verify each archive's actual entries match its embedded per-component identity manifest (#905).
	 *
	 * The assert_archive_parts_intact() check above only confirms a recorded part is present,
	 * readable, and non-empty -- it cannot catch a part that is corrupted in a way that does not change
	 * its file size: truncated mid-write then reopened and appended to, a bit-flip a ZIP reader
	 * manifest #885 embeds inside the archive itself (backupridge-entries/{component}.txt, one
	 * archive-relative path per line) and compares it against the archive's actual entry names --
	 * the same identity-based comparison FileBackup::verify_archive_entry_identity() runs at
	 * backup time, run again here at restore time, before any file on the target site is touched.
	 *
	 * A component with no embedded manifest (archive predates #885, or the component produced
	 * no files) is skipped rather than flagged -- absence of a manifest is not evidence of
	 * corruption, only a mismatch between an existing manifest and the actual entries is. A
	 * surplus/duplicate entry is likewise not flagged, matching the tolerant handling
	 * verify_archive_entry_identity() applies at backup time (duplicate ZIP entries extract to
	 * the same path, so a restore is unaffected).
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, string> $archive_paths Resolved, decrypted archive part paths for one
	 *                                          archive set (the backup itself, or its baseline).
	 * @param array<int, string> $components    Component names being restored.
	 * @param string             $label         Human-readable label for this archive set
	 *                                         (e.g. "backup" or "baseline"), for the error.
	 * @return void
	 * @throws \RuntimeException When a file recorded in an embedded manifest is not present in
	 *                          the archive's actual entries by name.
	 */
	private function assert_archive_entries_match_manifest( array $archive_paths, array $components, string $label ): void {
		$archive_paths = array_values(
			array_filter(
				$archive_paths,
				static function ( $path ): bool {
					return is_string( $path ) && is_readable( $path );
				}
			)
		);
		if ( empty( $archive_paths ) || empty( $components ) ) {
			return;
		}

		$actual_counts = [];
		$opened_any    = false;
		foreach ( $archive_paths as $path ) {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $path, \ZipArchive::RDONLY ) ) {
				continue;
			}
			$opened_any = true;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
			$num_files = $zip->numFiles;
			for ( $i = 0; $i < $num_files; $i++ ) {
				$name = $zip->getNameIndex( $i );
				if ( false !== $name ) {
					$actual_counts[ $name ] = ( $actual_counts[ $name ] ?? 0 ) + 1;
				}
			}
			$zip->close();
		}
		if ( ! $opened_any ) {
			// None of this set's parts could be opened as a ZIP at all -- extraction below
			// will fail loudly on its own; this check has nothing to compare against and
			// must not manufacture a false pass or a false failure from an inconclusive read.
			return;
		}

		$sample_cap     = 20;
		$missing_total  = 0;
		$missing_sample = [];
		foreach ( $components as $component ) {
			if ( ! is_string( $component ) || '' === $component ) {
				continue;
			}
			$manifest_names = $this->read_embedded_entry_manifest( $archive_paths, 'backupridge-entries/' . $component . '.txt' );
			if ( null === $manifest_names ) {
				continue;
			}
			foreach ( $manifest_names as $expected_name ) {
				if ( ( $actual_counts[ $expected_name ] ?? 0 ) > 0 ) {
					--$actual_counts[ $expected_name ];
					continue;
				}
				++$missing_total;
				if ( count( $missing_sample ) < $sample_cap ) {
					$missing_sample[] = $expected_name;
				}
			}
		}

		if ( 0 === $missing_total ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
		throw new \RuntimeException(
			sprintf(
				/* translators: 1: archive set label (e.g. "backup" or "baseline"), 2: number of missing files, 3: sample of missing entry names */
				__( 'Restore preflight failed: the %1$s archive\'s contents do not match its own manifest -- %2$d file(s) recorded as archived are not present in the archive by name (examples: %3$s). Stopping before any file on this site is touched. This can happen when a part is corrupted in a way that does not change its size, such as a partial overwrite or a bit-flip a ZIP reader can still open.', 'backupridge' ),
				$label,
				$missing_total,
				implode( ', ', $missing_sample )
			)
		);
	}

	/**
	 * Read one embedded, newline-delimited entry manifest back out of an archive set (#905).
	 *
	 * Sibling to read_embedded_fullstate(): tries each part in turn (a multi-part archive
	 * embeds its metadata entries on whichever part was open when the archive closed) and
	 * returns the first match.
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, string> $archive_paths Archive part paths to search.
	 * @param string             $entry_name    Archive entry name to read (e.g.
	 *                                          "backupridge-entries/themes.txt").
	 * @return array<int, string>|null Non-empty archive-relative paths from the manifest, or
	 *                                null if no part embeds this entry.
	 */
	private function read_embedded_entry_manifest( array $archive_paths, string $entry_name ): ?array {
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || ! is_readable( $path ) ) {
				continue;
			}

			$zip = new \ZipArchive();
			if ( true === $zip->open( $path, \ZipArchive::RDONLY ) ) {
				$content = $zip->getFromName( $entry_name );
				$zip->close();
				if ( is_string( $content ) && '' !== $content ) {
					return array_values(
						array_filter(
							explode( "\n", $content ),
							static function ( string $line ): bool {
								return '' !== $line;
							}
						)
					);
				}
			}
		}

		return null;
	}

	/**
	 * Resolve archive paths (local; readable files).
	 *
	 * @param array<int, string>   $archives Archive paths from job.
	 * @param array<string, mixed> $job      Job data.
	 * @return array<int, string> Resolved paths (readable files).
	 */
	private function resolve_archive_paths( array $archives, array $job ): array {
		$resolved = [];
		foreach ( $archives as $path ) {
			if ( is_string( $path ) && is_readable( $path ) ) {
				$resolved[] = $path;
			}
		}
		return $resolved;
	}

	/**
	 * If backup was encrypted, copy archives to temp and decrypt (do not overwrite originals).
	 *
	 * @param array<int, string>   $archive_paths Resolved archive paths.
	 * @param array<string, mixed> $job           Job data (settings_snapshot may have encrypt_archive).
	 * @param string               $extract_base  Temp base dir (e.g. backupridge_dir/tmp/restore-{job_id}).
	 * @return array<int, string> Paths to use for extraction (decrypted copies or originals).
	 */
	private function maybe_decrypt_archives( array $archive_paths, array $job, string $extract_base ): array {
		$result_paths = $archive_paths;
		return $result_paths;
	}

	/**
	 * Build component roots for extraction (WP paths + temp for database).
	 *
	 * @param string $extract_base Base path for restore temp (database dir under this).
	 * @return array<string, string> Component => absolute path.
	 */
	private function get_component_roots( string $extract_base ): array {
		$roots = [
			'database' => $extract_base . '/database',
		];
		if ( defined( 'ABSPATH' ) ) {
			$roots['wp_core'] = ABSPATH;
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$roots['themes'] = get_theme_root();
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots['plugins'] = WP_PLUGIN_DIR;
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$ud = wp_upload_dir();
			if ( ! empty( $ud['basedir'] ) ) {
				$roots['uploads'] = $ud['basedir'];
			}
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots['mu_plugins'] = WPMU_PLUGIN_DIR;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots['wp_content_other'] = WP_CONTENT_DIR;
		}
		return $roots;
	}

	/**
	 * Whether the resolved archive set for this restore is a .wpress import (#1226).
	 *
	 * AIOWM never splits an export into parts (unlike BackupRidge's own multi-part ZIP
	 * format), so checking the first archive's extension is unambiguous.
	 *
	 * @since 1.41.0
	 *
	 * @param array<int, string> $archives Archive paths (job['archives'], or a single
	 *                                     uploaded/downloaded path) resolved before decryption.
	 * @return bool
	 */
	private function is_wpress_archive_set( array $archives ): bool {
		$first = $archives[0] ?? '';
		return is_string( $first ) && (bool) preg_match( '/\.wpress$/i', $first );
	}

	/**
	 * Build component roots for .wpress extraction: WP paths + a mapping for the
	 * archive's root-level database.sql entry (#1226).
	 *
	 * Unlike get_component_roots() (keyed by BackupRidge's own archive-relative component
	 * directory names, e.g. "database", "plugins"), these keys are the .wpress archive's
	 * own literal top-level path segments -- WpressReader::resolve_dest_path() maps by the
	 * entry's first path segment, and a root-level entry like "database.sql" has none (no
	 * "/" in its path), so its "first segment" is the bare filename itself. The
	 * 'database.sql' key here is deliberately a full destination *file* path, not a
	 * directory: resolve_dest_path() returns component_roots[$first] verbatim whenever the
	 * matched entry has no remaining path segments after it, which is exactly this case --
	 * see WpressReader's class docblock and the #1224 agent's design note this issue's
	 * body links to. That lands the dump at "{extract_base}/database/database.sql", which
	 * resolve_database_sql_path()'s glob('*.sql') then finds, rather than colliding with
	 * the "database" directory resolve_database_sql_path() expects to glob into.
	 *
	 * Any top-level segment with no entry here (an AIOWM path this map doesn't specifically
	 * recognize) is left unmapped on purpose: WpressReader::extract_to()'s fallback for an
	 * unmapped segment is "$dest_base/$entry_path", and the caller passes WP_CONTENT_DIR as
	 * $dest_base for a wpress extraction -- satisfying "unknown top-level segments ->
	 * WP_CONTENT_DIR" without a dedicated catch-all mapping mechanism.
	 *
	 * @since 1.41.0
	 *
	 * @param string $extract_base Base path for restore temp (database dir under this).
	 * @return array<string, string> Wpress path segment => absolute destination path.
	 */
	private function get_wpress_component_roots( string $extract_base ): array {
		$roots = [
			'database.sql' => $extract_base . '/database/database.sql',
		];
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots['plugins'] = WP_PLUGIN_DIR;
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$roots['themes'] = get_theme_root();
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$ud = wp_upload_dir();
			if ( ! empty( $ud['basedir'] ) ) {
				$roots['uploads'] = $ud['basedir'];
			}
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots['mu-plugins'] = WPMU_PLUGIN_DIR;
		}
		return $roots;
	}

	/**
	 * Translate BackupRidge's canonical component keys into the .wpress archive's own
	 * literal top-level path segments, for WpressReader::extract_to()'s 'components'
	 * inclusion filter (#1226).
	 *
	 * 'wp_core' and 'wp_content_other' have no wpress segment mapping and are silently
	 * dropped rather than mapped: a .wpress export never contains WordPress core files (so
	 * offering wp_core is already prevented upstream -- see
	 * BackupDiscoveryService::components_for_wpress() -- this is defense in depth for a
	 * job_override built by Quick Restore -> Upload, which does not know the archive format
	 * when it builds its component checklist), and "everything else" has no single literal
	 * segment name to filter on -- it is handled at the destination-mapping level instead
	 * (see get_wpress_component_roots()'s docblock), not the inclusion-filter level. No new
	 * component-selection mechanism is introduced: an empty translated list (e.g. only
	 * wp_core was requested) is not returned as "include everything" by accident here,
	 * because WpressReader treats specifically the empty array as no filter -- callers that
	 * legitimately want "no components" already fail earlier in run() ("Select at least one
	 * component to restore").
	 *
	 * @since 1.41.0
	 *
	 * @param array<int, string> $components BackupRidge canonical component keys requested for this restore.
	 * @return array<int, string> Wpress archive path segments to include.
	 */
	private function translate_components_for_wpress( array $components ): array {
		$map = [
			'database'   => 'database.sql',
			'plugins'    => 'plugins',
			'themes'     => 'themes',
			'uploads'    => 'uploads',
			'mu_plugins' => 'mu-plugins',
		];

		$segments = [];
		foreach ( $components as $component ) {
			if ( isset( $map[ $component ] ) ) {
				$segments[] = $map[ $component ];
			}
		}
		return $segments;
	}

	/**
	 * Read a .wpress archive's package.json and synthesize a BackupRidge manifest from it (#1226).
	 *
	 * @since 1.41.0
	 *
	 * @param string $archive_path Path to the .wpress file.
	 * @return array<string, mixed>|null Synthesized manifest, or null when unreadable/absent.
	 */
	private function synthesize_wpress_manifest( string $archive_path ): ?array {
		if ( '' === $archive_path || ! is_readable( $archive_path ) ) {
			return null;
		}
		try {
			return WpressManifestTranslator::synthesize_from_archive( new WpressReader(), $archive_path );
		} catch ( \Throwable $e ) {
			// Best-effort: fall back to $job['manifest'] (already assigned by the caller)
			// rather than aborting a restore whose extraction has already succeeded.
			return null;
		}
	}

	/**
	 * Save plugin options (backupridge_*) so they can be restored after DB import.
	 *
	 * The backup's SQL drops and recreates wp_options with only backup rows,
	 * which excludes backupridge_job_*, backupridge_status_*, etc. We preserve current plugin
	 * options and re-apply them after import so the backup list and settings survive.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Map of option_name => raw option_value (serialized).
	 */
	private function save_plugin_options_before_import(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return [];
		}
		$like = $wpdb->esc_like( 'backupridge_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time read for restore preserve.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return [];
		}
		$saved = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['option_name'], $row['option_value'] ) ) {
				$saved[ $row['option_name'] ] = $row['option_value'];
			}
		}
		return $saved;
	}

	/**
	 * Restore plugin options after DB import (backup list, settings, etc.).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string> $saved Map of option_name => raw option_value (serialized).
	 * @return void
	 */
	private function restore_plugin_options_after_import( array $saved ): void {
		global $wpdb;
		if ( empty( $saved ) ) {
			return;
		}
		foreach ( $saved as $option_name => $raw_value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Restore overlay after CLI import; bypasses update_option hooks (can deadlock or run slow E2E/network side effects).
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
					ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
					$option_name,
					$raw_value,
					'no'
				)
			);
			wp_cache_delete( $option_name, 'options' );
		}
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Ensure BackupRidge's own plugin file remains listed in `active_plugins` after a DB
	 * import that may have replaced the option wholesale with a foreign site's list (#1228
	 * finding, closing epic #1223's .wpress import).
	 *
	 * A .wpress import's dump reflects the SOURCE site's own activation state, which never
	 * included BackupRidge -- its plugin directory is deliberately excluded from the export
	 * (tests/Fixtures/wpress/README.md) so restore can't overwrite the live plugin's own
	 * files, but nothing previously protected the corresponding `active_plugins` DB row the
	 * same way. Without this, WordPress considers BackupRidge deactivated the moment the
	 * import finishes -- its admin pages, AJAX handlers, and the post-import notice this
	 * same restore just logged all become unreachable until a human notices and manually
	 * reactivates it. The same gap can occur for any cross-site restore of a foreign dump
	 * that didn't have BackupRidge active, not only .wpress -- this fix is format-agnostic.
	 *
	 * Everything else the import wrote to `active_plugins` (the source site's own plugin
	 * set) is left as-is; adopting it is the intended migration-style behavior (mirrors
	 * migration-receive). Only BackupRidge's own continued operability is force-preserved.
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	private function ensure_backupridge_plugin_active(): void {
		if ( ! defined( 'BACKUPRIDGE_PLUGIN_FILE' ) || ! function_exists( 'plugin_basename' ) ) {
			return;
		}

		$basename = plugin_basename( BACKUPRIDGE_PLUGIN_FILE );
		$active   = get_option( 'active_plugins', [] );
		if ( ! is_array( $active ) ) {
			$active = [];
		}
		if ( in_array( $basename, $active, true ) ) {
			return;
		}

		$active[] = $basename;
		update_option( 'active_plugins', $active );
	}

	/**
	 * Purge backupridge-originated transients and cron events left over from an imported dump.
	 *
	 * Defense in depth for #296: unlike the current-generation exporters, an imported dump
	 * may still carry `_transient_backupridge_*` markers or `backupridge_*` cron events that
	 * were live on the source site mid-backup. Left in place, the any-request/watchdog
	 * resumption machinery reads them as "a job is running" and re-dispatches it, overwriting
	 * the source archive with a fresh dump of the just-restored database.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function purge_imported_backupridge_state(): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_backupridge_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_backupridge_' ) . '%'
			)
		);

		$this->strip_backupridge_cron_events();
	}

	/**
	 * Remove backupridge_* hooks from the imported `cron` option.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function strip_backupridge_cron_events(): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cron' ),
			ARRAY_A
		);
		$raw  = is_array( $rows ) && isset( $rows[0]['option_value'] ) ? $rows[0]['option_value'] : null;
		if ( ! is_string( $raw ) || '' === $raw ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Imported option value; malformed data must not fatal the restore.
		$cron = @unserialize( $raw, [ 'allowed_classes' => false ] );
		if ( ! is_array( $cron ) ) {
			return;
		}

		$changed = false;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				if ( is_string( $hook ) && 0 === strpos( $hook, 'backupridge_' ) ) {
					unset( $cron[ $timestamp ][ $hook ] );
					$changed = true;
				}
			}
			if ( empty( $cron[ $timestamp ] ) ) {
				unset( $cron[ $timestamp ] );
			}
		}

		if ( ! $changed ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s",
				serialize( $cron ),
				'cron'
			)
		);
	}

	/**
	 * Resolve path to database dump: prefer extracted archive SQL, then manifest path.
	 *
	 * Chunked multi-part dumps (`{base}_database.sql.part{NNN}`, #492) are reassembled into a
	 * whole `.sql` file first (see reassemble_multipart_database_dumps()). When multiple *.sql
	 * files exist under the extract dir, prefer the largest (main dump).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $db_extract_dir Directory containing extracted database/*.sql.
	 * @param array<string, mixed> $manifest       Job manifest (may contain database_file).
	 * @return string Absolute path to .sql, or empty string if none found.
	 */
	private function resolve_database_sql_path( string $db_extract_dir, array $manifest ): string {
		$this->reassemble_multipart_database_dumps( $db_extract_dir );

		$glob = glob( $db_extract_dir . '/*.sql' );
		if ( is_array( $glob ) && count( $glob ) > 0 ) {
			usort(
				$glob,
				function ( $a, $b ) {
					$sa = @filesize( $a );
					$sb = @filesize( $b );
					$sa = false !== $sa ? (int) $sa : 0;
					$sb = false !== $sb ? (int) $sb : 0;
					if ( $sa === $sb ) {
						return strcmp( $a, $b );
					}
					return $sb <=> $sa;
				}
			);
			$candidate = $glob[0];
			if ( is_readable( $candidate ) ) {
				return $candidate;
			}
		}
		$manifest_path = isset( $manifest['database_file'] ) ? (string) $manifest['database_file'] : '';
		if ( '' !== $manifest_path && is_readable( $manifest_path ) ) {
			return $manifest_path;
		}
		return '';
	}

	/**
	 * Reassemble chunked database-embed parts (#492's `{base}_database.sql.part{NNN}` archive
	 * entries) into whole `.sql` files before the normal single-file selection logic in
	 * resolve_database_sql_path() runs.
	 *
	 * Only activates when `.part*` files are actually present under $db_extract_dir — backups
	 * predating #492 extract a lone `*.sql` with no parts and take this method's early return,
	 * leaving their restore path completely unchanged (#493).
	 *
	 * @since 1.0.0
	 *
	 * @param string $db_extract_dir Directory containing extracted database/* entries.
	 * @return void
	 */
	private function reassemble_multipart_database_dumps( string $db_extract_dir ): void {
		$part_files = glob( $db_extract_dir . '/*_database.sql.part*' );
		if ( ! is_array( $part_files ) || empty( $part_files ) ) {
			return;
		}

		$parts_by_base = [];
		foreach ( $part_files as $part_file ) {
			if ( ! preg_match( '/^(.+_database\.sql)\.part(\d+)$/', basename( $part_file ), $matches ) ) {
				continue;
			}
			$parts_by_base[ $matches[1] ][ (int) $matches[2] ] = $part_file;
		}

		foreach ( $parts_by_base as $base_filename => $parts ) {
			ksort( $parts, SORT_NUMERIC );
			// Regenerate on every run rather than trusting a pre-existing target: the extract
			// dir is reused across restore attempts for the same job, so a stale partial file
			// from an earlier failed attempt must not be mistaken for a complete reassembly.
			$target = $db_extract_dir . '/' . $base_filename;
			$this->concatenate_database_parts( array_values( $parts ), $target );
		}
	}

	/**
	 * Stream-concatenate ordered database dump parts into a single target file.
	 *
	 * Reads and writes in bounded chunks (mirrors ChunkedUploader::upload()'s read pattern in
	 * src/Storage/ChunkedUploader.php) so reassembly never loads a full multi-gigabyte dump into
	 * memory at once, regardless of database size.
	 *
	 * Each part is deleted as soon as it has been copied into $target (#1099): without this,
	 * peak disk during reassembly was ~2x the raw SQL size (every part plus the growing target
	 * file), on top of everything else a constrained restore is already short on. This is safe
	 * across a retry because a retry always re-extracts a fresh, complete part set from the
	 * archive (run()'s extraction step) before resolve_database_sql_path() -- and therefore
	 * this method -- runs again; reassemble_multipart_database_dumps()'s own "regenerate on
	 * every run" discipline for $target already assumes that, so deleting the consumed inputs
	 * here does not weaken it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $parts  Ordered absolute paths to dump parts.
	 * @param string             $target Absolute path to write the reassembled .sql file to.
	 * @return void
	 */
	private function concatenate_database_parts( array $parts, string $target ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming reassembly of large SQL dump parts.
		$out = fopen( $target, 'wb' );
		if ( false === $out ) {
			return;
		}
		foreach ( $parts as $part_path ) {
			if ( ! is_readable( $part_path ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read of one dump part.
			$in = fopen( $part_path, 'rb' );
			if ( false === $in ) {
				continue;
			}
			while ( ! feof( $in ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming read of one dump part.
				$chunk = fread( $in, 8 * 1024 * 1024 );
				if ( false === $chunk ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming reassembly of large SQL dump parts.
				fwrite( $out, $chunk );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen for streaming read of one dump part.
			fclose( $in );
			if ( function_exists( 'wp_delete_file' ) ) {
				wp_delete_file( $part_path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen for streaming reassembly of large SQL dump parts.
		fclose( $out );
	}

	/**
	 * Maximum SQL errors before aborting import (matches --force continuing behaviour).
	 *
	 * @var int
	 */
	private const MAX_SQL_ERRORS = 50;

	/**
	 * All-in-One WP Migration's literal table-prefix placeholder (#1227).
	 *
	 * Written by AIOWM's exporter both into backtick-quoted table identifiers
	 * (already remapped generically by {@see remap_sql_table_prefix_in_statement()}
	 * whenever {@see detect_sql_table_prefix()} detects this exact string as the
	 * dump's own prefix -- no wpress-specific identifier code needed) and into
	 * quoted string values it knows are prefix-dependent, e.g. a literal
	 * `'SERVMASK_PREFIX_capabilities'` usermeta.meta_key (WordPress's own
	 * `$wpdb->prefix . 'capabilities'` convention, echoed into a value by AIOWM).
	 * Verified against the real fixtures (tests/Fixtures/wpress/README.md).
	 * Distinctive enough that an unconditional value-level search is safe --
	 * unlike a detected cross-site BackupRidge prefix (e.g. `wp8v_`), which could
	 * coincidentally appear in real user content.
	 *
	 * @var string
	 */
	private const AIOWM_TABLE_PREFIX_PLACEHOLDER = 'SERVMASK_PREFIX_';

	/**
	 * Max tuple count per INSERT statement when splitting large multi-row VALUES.
	 *
	 * @var int
	 */
	private const INSERT_VALUES_BATCH_SIZE = 25;

	/**
	 * Apply a short pause every N SQL statements during streamed import.
	 *
	 * @var int
	 */
	private const IMPORT_PACE_EVERY_STATEMENTS = 25;

	/**
	 * Sleep duration in microseconds for paced imports.
	 *
	 * @var int
	 */
	private const IMPORT_PACE_SLEEP_USEC = 100000;

	/**
	 * Approximate maximum SQL statement size (bytes) for INSERT batch chunks.
	 *
	 * @var int
	 */
	private const INSERT_BATCH_MAX_BYTES = 131072; // 128 KiB.

	/**
	 * Pause in microseconds before each new table boundary (DROP TABLE).
	 *
	 * Gives InnoDB checkpointer time to flush redo from the previous table,
	 * preventing redo log overflow on hosts with default log capacity.
	 *
	 * @var int
	 */
	private const TABLE_BOUNDARY_PAUSE_USEC = 250000; // 250 ms — safe for MySQL 5.7+ with default log size.

	/**
	 * Pacing cadence on a measured-fast IO tier (#690): sleep every N statements
	 * instead of IMPORT_PACE_EVERY_STATEMENTS. Keeps a periodic yield while cutting
	 * the fixed pacing cost from ~4 ms/statement to ~0.04 ms/statement (together
	 * with FAST_IMPORT_PACE_SLEEP_USEC below); the latency-proportional feedback
	 * clause in execute_import_statement_with_retry() stays active either way and
	 * is what actually protects a host that turns out slower than its profile says.
	 *
	 * Values chosen from the docker-dev#110 restore-pacing sweep (2026-08, ~2M-row
	 * fixture): the default cadence cost ~8,200 s of pure sleep per restore because
	 * the plugin's own exports are single-row INSERTs (one statement per row), while
	 * the minimum expressible fixed pacing (10 ms per 1000 statements) restored the
	 * same data in ~700 s with zero failure signals (Innodb_log_waits = 0, no
	 * aborted clients, no SQL errors) at every tier measured, including 10 MB/s and
	 * a 2 MB/s defaults cell. 10 ms per 250 statements keeps an order-of-magnitude
	 * safety margin over that measured-safe floor.
	 *
	 * @var int
	 */
	private const FAST_IMPORT_PACE_EVERY_STATEMENTS = 250;

	/**
	 * Pacing sleep on a measured-fast IO tier (#690): the filter clamp's floor.
	 * See FAST_IMPORT_PACE_EVERY_STATEMENTS for the sweep evidence.
	 *
	 * @var int
	 */
	private const FAST_IMPORT_PACE_SLEEP_USEC = 10000;

	/**
	 * INSERT tuple batch ceiling on a measured-fast IO tier (#690). 4x the
	 * conservative default, half the filter clamp's maximum (200), so a measured-fast
	 * host spends fewer round-trips per row without approaching packet-size limits.
	 *
	 * @var int
	 */
	private const FAST_INSERT_VALUES_BATCH_SIZE = 100;

	/**
	 * INSERT statement byte ceiling on a measured-fast IO tier (#690). 4x the
	 * conservative default, half the filter clamp's maximum (1 MiB), well under any
	 * default max_allowed_packet.
	 *
	 * @var int
	 */
	private const FAST_INSERT_BATCH_MAX_BYTES = 524288; // 512 KiB.

	/**
	 * Redo-log capacity the TABLE_BOUNDARY_PAUSE_USEC default was calibrated against
	 * (#690): MySQL 8's default innodb_redo_log_capacity of 100 MiB. The boundary
	 * pause protects redo headroom, not disk throughput, so it scales inversely with
	 * the server's actual capacity (see scale_table_boundary_pause_usec()) rather
	 * than with the io tier.
	 *
	 * @var int
	 */
	private const REDO_CAPACITY_BASELINE_BYTES = 104857600;

	/**
	 * Floor for the redo-scaled table-boundary pause (#690): even a server with tens
	 * of GB of redo capacity keeps a token yield at table boundaries.
	 *
	 * @var int
	 */
	private const TABLE_BOUNDARY_PAUSE_MIN_USEC = 10000;

	/**
	 * Import pacing overrides resolved once per import from the measured host
	 * profile (#690): empty array = conservative defaults, keys pace_every /
	 * insert_batch_size / insert_batch_max_bytes when the measured-fast relaxation
	 * applies. Null until resolve_adaptive_import_pacing() runs.
	 *
	 * @var array<string, int>|null
	 */
	private $adaptive_import_overrides = null;

	/**
	 * Table-boundary pause resolved from the server's redo capacity at import start
	 * (#690). Null until resolved; falls back to TABLE_BOUNDARY_PAUSE_USEC when the
	 * capacity cannot be read.
	 *
	 * @var int|null
	 */
	private $resolved_boundary_pause_usec = null;

	/**
	 * Maximum reconnection attempts after connection loss during import.
	 *
	 * @var int
	 */
	private const MAX_RECONNECT_ATTEMPTS = 5;

	/**
	 * Collect backtick table names from CREATE TABLE and DROP TABLE lines in a dump.
	 *
	 * Streams the full file with a small sliding buffer so multi-gigabyte dumps stay memory-safe.
	 *
	 * @since 1.20.25
	 *
	 * @param string $path Absolute path to .sql file.
	 * @return array<int, string> Distinct table identifiers.
	 */
	private function collect_sql_table_identifiers_from_dump( string $path ): array {
		$names   = [];
		$pattern = '/(?:CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?)\s*`([^`]+)`/i';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming SQL dump for prefix detection.
		$h = fopen( $path, 'rb' );
		if ( false === $h ) {
			return [];
		}
		$buffer = '';
		while ( ! feof( $h ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming SQL dump for prefix detection.
			$chunk = fread( $h, 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$buffer .= $chunk;
			$matched = preg_match_all( $pattern, $buffer, $matches );
			if ( false !== $matched && $matched > 0 ) {
				$match_count = count( $matches[1] );
				for ( $mi = 0; $mi < $match_count; ++$mi ) {
					$names[ $matches[1][ $mi ] ] = true;
				}
			}
			$buf_len = strlen( $buffer );
			if ( $buf_len > 1048576 ) {
				$buffer = substr( $buffer, -262144 );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen for streaming SQL prefix scan.
		fclose( $h );
		return array_keys( $names );
	}

	/**
	 * Detect WordPress $table_prefix from an SQL dump for cross-site restore remapping.
	 *
	 * Plugin tables such as wp8v_aioseo_posts end with the same suffix as core (posts) but must
	 * not steal detection from the real core prefix (wp8v_). We require options, posts, and
	 * users tables to share the same candidate prefix, then take the shortest such prefix.
	 *
	 * @since 1.20.23
	 *
	 * @param string $path Absolute path to .sql file.
	 * @return string Detected prefix ending with underscore, or empty string.
	 */
	private function detect_sql_table_prefix( string $path ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$identifiers = $this->collect_sql_table_identifiers_from_dump( $path );
		if ( empty( $identifiers ) ) {
			return '';
		}
		$name_set = array_fill_keys( $identifiers, true );
		$cands    = [];
		$core_opt = 'options';
		$opt_len  = strlen( $core_opt );
		foreach ( $identifiers as $name ) {
			if ( ! is_string( $name ) || strlen( $name ) <= $opt_len ) {
				continue;
			}
			if ( ! str_ends_with( $name, $core_opt ) ) {
				continue;
			}
			$cand_prefix = substr( $name, 0, -$opt_len );
			if ( '' === $cand_prefix || ! str_ends_with( $cand_prefix, '_' ) ) {
				continue;
			}
			if ( isset( $name_set[ $cand_prefix . 'posts' ] ) && isset( $name_set[ $cand_prefix . 'users' ] ) ) {
				$cands[] = $cand_prefix;
			}
		}
		if ( empty( $cands ) ) {
			return '';
		}
		usort(
			$cands,
			function ( $a, $b ) {
				$la = strlen( $a );
				$lb = strlen( $b );
				if ( $la === $lb ) {
					return strcmp( $a, $b );
				}
				return $la <=> $lb;
			}
		);
		return $cands[0];
	}

	/**
	 * Remap backtick-quoted table names from backup prefix to current $wpdb->prefix.
	 *
	 * @since 1.20.23
	 *
	 * @param string $sql            SQL statement.
	 * @param string $source_prefix Prefix from the backup (e.g. wp8v_).
	 * @param string $target_prefix Current site prefix (e.g. wp_).
	 * @return string Statement with identifiers rewritten.
	 */
	private function remap_sql_table_prefix_in_statement( string $sql, string $source_prefix, string $target_prefix ): string {
		if ( '' === $source_prefix || $source_prefix === $target_prefix ) {
			return $sql;
		}
		$escaped = preg_quote( $source_prefix, '/' );
		$out     = preg_replace( '/`' . $escaped . '([a-zA-Z0-9_]+)`/', '`' . $target_prefix . '$1`', $sql );
		return is_string( $out ) ? $out : $sql;
	}

	/**
	 * Run lightweight checks after restore to surface likely mis-imports.
	 *
	 * @since 1.21.4
	 *
	 * @param string        $_job_id    Restore job id (reserved for future logging).
	 * @param array<string> $components Components that were restored.
	 * @return array<int, string> Human-readable warning messages.
	 */
	private function verify_restore( string $_job_id, array $components ): array {
		$warnings = [];
		if ( ! in_array( 'database', $components, true ) ) {
			return $warnings;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return $warnings;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Post-restore verification read.
		$post_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		if ( 0 === $post_count ) {
			$warnings[] = __( 'Restore verification: no posts were found in the database.', 'backupridge' );
		}

		$blogname = get_option( 'blogname', '' );
		if ( ! is_string( $blogname ) || '' === trim( $blogname ) ) {
			$warnings[] = __( 'Restore verification: site title (blogname) is empty.', 'backupridge' );
		}

		$active_plugins = get_option( 'active_plugins', [] );
		if ( ! is_array( $active_plugins ) ) {
			$active_plugins = [];
		}
		if ( [] === $active_plugins ) {
			$warnings[] = __( 'Restore verification: no active plugins are reported.', 'backupridge' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema inspection.
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		if ( ! is_array( $tables ) || [] === $tables ) {
			return $warnings;
		}
		$current         = $wpdb->prefix;
		$orphan_prefixes = [];
		$suffixes        = self::WP_CORE_TABLE_SUFFIXES_FOR_PREFIX_CHECK;
		$suffixes_count  = count( $suffixes );
		foreach ( $tables as $table ) {
			if ( ! is_string( $table ) || '' === $table ) {
				continue;
			}
			for ( $si = 0; $si < $suffixes_count; ++$si ) {
				$suffix = $suffixes[ $si ];
				$sl     = strlen( $suffix );
				if ( strlen( $table ) <= $sl ) {
					continue;
				}
				if ( substr( $table, -$sl ) !== $suffix ) {
					continue;
				}
				$candidate_prefix = substr( $table, 0, -$sl );
				if ( $candidate_prefix !== $current ) {
					$orphan_prefixes[ $candidate_prefix ] = true;
				}
				break;
			}
		}
		if ( ! empty( $orphan_prefixes ) ) {
			$list       = implode( ', ', array_keys( $orphan_prefixes ) );
			$warnings[] = sprintf(
				/* translators: %s: comma-separated table prefix fragments detected on core-like tables. */
				__( 'Restore verification: tables use a different prefix than the current site (%s). The database may still be mapped to the wrong tables.', 'backupridge' ),
				$list
			);
		}

		return $warnings;
	}

	/**
	 * User-facing database-restore status.
	 *
	 * @param int $progress_percent Progress within the database step (0–100).
	 * @return string Message for restore status JSON.
	 */
	private function format_restore_database_status_message( int $progress_percent ): string {
		if ( $progress_percent >= 100 ) {
			return __( 'Finishing your database update.', 'backupridge' );
		}
		if ( $progress_percent <= 0 ) {
			return __( 'Starting to apply your site database from the backup.', 'backupridge' );
		}
		return sprintf(
			/* translators: %d: percentage of the database step completed. */
			__( 'Applying your site database from the backup (%d%% of this step).', 'backupridge' ),
			$progress_percent
		);
	}

	/**
	 * Refresh liveness from progress-capable operations without changing their progress.
	 *
	 * @param string $job_id Restore job ID.
	 * @return \Closure(): void Heartbeat throttled to one write per second.
	 */
	private function restore_heartbeat_callback( string $job_id ): \Closure {
		$last_write = 0.0;
		return function () use ( $job_id, &$last_write ): void {
			$now = microtime( true );
			if ( $now - $last_write < 1.0 ) {
				return;
			}
			$last_write = $now;
			$this->lock_manager->refresh( $job_id );
			$this->set_restore_status( $job_id, [ 'heartbeat_expected' => true ] );
		};
	}

	/**
	 * Throttled restore status updates during SQL import (processed bytes vs file size).
	 *
	 * @since 1.21.4
	 *
	 * @param string $job_id      Restore job id (empty skips reporting).
	 * @param int    $processed   Byte offset after the last processed SQL chunk.
	 * @param int    $total_bytes SQL file size in bytes (0 skips reporting).
	 * @param float  $throttle_at Last report microtime; updated when a status is written.
	 * @return void
	 */
	private function maybe_report_db_import_progress( string $job_id, int $processed, int $total_bytes, float &$throttle_at ): void {
		if ( '' === $job_id || $total_bytes < 1 ) {
			return;
		}
		$interval = (float) apply_filters( 'backupridge_restore_db_status_throttle_seconds', 1.0, $job_id );
		if ( $interval < 0 ) {
			$interval = 0.0;
		}
		$now = microtime( true );
		if ( ( $now - $throttle_at ) < $interval ) {
			return;
		}
		$throttle_at = $now;
		$this->lock_manager->refresh( $job_id );
		$step_progress = min( 99, (int) ( ( $processed / $total_bytes ) * 100 ) );
		$pct           = 70 + (int) ( ( $processed / $total_bytes ) * 14 );
		$this->set_restore_status(
			$job_id,
			[
				'phase'    => 'db',
				'progress' => $pct,
				'message'  => $this->format_restore_database_status_message( $step_progress ),
			]
		);
	}

	/**
	 * Import SQL file by executing statements.
	 *
	 * Streams statement chunks to avoid loading the full dump in memory.
	 * Non-critical SQL errors are collected (matching mysql CLI --force
	 * behaviour) and thrown as a summary after the full file is processed
	 * so that the import finishes as completely as possible.
	 *
	 * Preserves plugin options (backupridge_*) across import so backup list and settings survive.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path                    Path to .sql file.
	 * @param string $manifest_source_prefix Source table prefix from manifest host_environment (empty = detect from SQL).
	 * @param string $job_id                  Optional. When non-empty, updates restore status during import (bytes-based progress).
	 * @return void
	 *
	 * @throws \RuntimeException If file cannot be read or too many query errors occur.
	 */
	private function import_sql_file( string $path, string $manifest_source_prefix = '', string $job_id = '' ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( __( 'Database connection not available.', 'backupridge' ) );
		}

		$total_bytes = filesize( $path );
		if ( false === $total_bytes || $total_bytes < 1 ) {
			$total_bytes = 0;
		}
		$db_throttle_at = 0.0;

		$plugin_options = $this->save_plugin_options_before_import();

		$detected_prefix = '' !== $manifest_source_prefix
			? $manifest_source_prefix
			: $this->detect_sql_table_prefix( $path );
		$target_prefix   = $wpdb->prefix;
		$remap_prefixes  = ( '' !== $detected_prefix && $detected_prefix !== $target_prefix );

		// AIOWM's SERVMASK_PREFIX_ placeholder also needs a value-level pass (#1227):
		// see AIOWM_TABLE_PREFIX_PLACEHOLDER's docblock for why this is safe to run
		// unconditionally on quoted string content, unlike a detected cross-site prefix.
		$remap_placeholder_values = ( self::AIOWM_TABLE_PREFIX_PLACEHOLDER === $detected_prefix && $detected_prefix !== $target_prefix );
		$value_remapper           = $remap_placeholder_values ? new SqlStatementValueRemapper() : null;

		$recover_db_import = function () use ( $plugin_options, $wpdb ): void {
			// Restore the local settings even after a partial import. Flush the option
			// cache before reading the imported activation state (#1228).
			$this->restore_plugin_options_after_import( $plugin_options );
			$this->purge_imported_backupridge_state();
			wp_cache_delete( 'alloptions', 'options' );
			$this->ensure_backupridge_plugin_active();
			$this->restore_db_session_after_import( $wpdb );
		};

		$this->recover_db_import = $recover_db_import;
		$sql_errors              = [];

		try {
			$this->prepare_db_session_for_import( $wpdb );
			$this->resolve_import_pacing_for_host( $wpdb, $job_id );
			$in_routine          = false;
			$reader              = new SqlStatementReader();
			$executed_statements = 0;
			$tables_imported     = 0;
			$statement_end       = 0;
			foreach ( $reader->read_statement_chunks( $path ) as $sql_chunk ) {
				$processed     = $statement_end;
				$statement_end = $reader->get_statement_end_offset();
				$this->maybe_report_db_import_progress( $job_id, $processed, $total_bytes, $db_throttle_at );
				$sql = trim( $sql_chunk );
				if ( '' === $sql ) {
					continue;
				}
				// Mysqldump emits leading "-- Table structure..." lines before DROP/CREATE in the same chunk.
				// Do not skip the whole chunk when it starts with "--" (that would skip DROP and break restore).
				$sql = preg_replace( '/^(?:\s*--[^\n]*(?:\r\n|\n|\r))+/', '', $sql );
				$sql = trim( $sql );
				if ( '' === $sql ) {
					continue;
				}
				if ( $remap_prefixes ) {
					$sql = $this->remap_sql_table_prefix_in_statement( $sql, $detected_prefix, $target_prefix );
				}
				if ( null !== $value_remapper ) {
					$sql = $value_remapper->remap( $sql, self::AIOWM_TABLE_PREFIX_PLACEHOLDER, $target_prefix );
				}
				// Skip non-executable block comments only (not MySQL /*!versioned */ statements).
				if ( preg_match( '/^\/\*(?!!)/', $sql ) ) {
					continue;
				}
				// Skip ;; (routine body terminator from DELIMITER ;; export).
				if ( ';;' === $sql ) {
					$in_routine = false;
					continue;
				}
				if ( $in_routine ) {
					continue;
				}
				// Skip CREATE FUNCTION/PROCEDURE/TRIGGER/EVENT (exported with DELIMITER ;; so body uses ;; ; mysqli cannot run them as single statements).
				if ( preg_match( '/^\s*CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?(?:FUNCTION|PROCEDURE|TRIGGER|EVENT)\s+/i', $sql ) ) {
					$in_routine = true;
					continue;
				}
				// Skip session-restore statements that can set variables to NULL (e.g. @OLD_TIME_ZONE never set in this session).
				// Also matches mysqldump conditional-comment footers: /*!40101 SET CHARACTER_SET_CLIENT=@OLD_… */.
				if ( preg_match( '/^\s*(?:\/\*!\d+\s+)?SET\s+\w+\s*=\s*@OLD_/i', $sql ) ) {
					continue;
				}
				// Skip DELIMITER (client-only; not valid for mysqli_query).
				if ( preg_match( '/^\s*DELIMITER\s+/i', $sql ) ) {
					continue;
				}
				// Keep restore writes granular: ignore mysqldump transaction wrappers
				// so large imports do not run as a single redo-heavy transaction.
				// MariaDB's mysqldump emits per-table wrappers using the compound
				// "SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;" / "SET AUTOCOMMIT=@OLD_AUTOCOMMIT;"
				// form rather than a bare "SET autocommit = 0;" -- match any statement that
				// touches the AUTOCOMMIT session var so it can never be left disabled by a
				// skipped COMMIT below, silently rolling back the last table imported (#811).
				if ( preg_match( '/^\s*SET\s+(?:@\w+\s*=\s*@@\w+\s*,\s*)?@{0,2}AUTOCOMMIT\s*=/i', $sql ) ) {
					continue;
				}
				if ( preg_match( '/^\s*START\s+TRANSACTION\b/i', $sql ) ) {
					continue;
				}
				if ( preg_match( '/^\s*COMMIT\s*;?\s*$/i', $sql ) ) {
					continue;
				}
				// Skip LOCK/UNLOCK TABLES — not needed with FOREIGN_KEY_CHECKS=0 and
				// autocommit; table locks can interfere with pacing and other connections.
				if ( preg_match( '/^\s*(?:(?:\/\*!\d+\s+)?(?:LOCK|UNLOCK))\s+TABLES\b/i', $sql ) ) {
					continue;
				}
				// MySQL 8.0.17+ rejects bare 0x (empty hex). Normalize to X'' (standard SQL empty binary).
				$sql = preg_replace( '/\b0x(?=[,\);\s]|$)/', "X''", $sql );
				$sql = preg_replace( "/\b0x''/", "X''", $sql );
				// Table boundary: pause before DROP TABLE to let the InnoDB checkpointer
				// flush redo accumulated from the previous table's writes.
				if ( preg_match( '/^\s*DROP\s+TABLE\b/i', $sql ) ) {
					if ( $tables_imported > 0 ) {
						usleep( $this->get_table_boundary_pause_usec() );
					}
					++$tables_imported;
				}
				$sql             = $this->make_options_insert_idempotent( $sql, $wpdb );
				$statement_queue = $this->split_large_insert_statement( $sql );
				while ( ! empty( $statement_queue ) ) {
					$statement_sql = array_shift( $statement_queue );
					if ( ! is_string( $statement_sql ) || '' === trim( $statement_sql ) ) {
						continue;
					}

					$result = $this->execute_import_statement_with_retry( $wpdb, $statement_sql );
					if ( false === $result ) {
						$split_retry = $this->split_insert_statement_in_half( $statement_sql );
						if ( count( $split_retry ) > 1 ) {
							$statement_queue = array_merge( $split_retry, $statement_queue );
							usleep( $this->get_import_sleep_usec() );
							continue;
						}

						$last_error   = '' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : __( 'Unknown SQL error.', 'backupridge' );
						$sql_errors[] = $last_error;
						if ( count( $sql_errors ) >= self::MAX_SQL_ERRORS ) {
							break 2;
						}
					}

					++$executed_statements;
					$this->maybe_pace_import( $executed_statements );
					$this->maybe_report_db_import_progress( $job_id, empty( $statement_queue ) ? $statement_end : $processed, $total_bytes, $db_throttle_at );
				}
			}
			if ( '' !== $job_id && $total_bytes > 0 ) {
				$this->set_restore_status(
					$job_id,
					[
						'phase'    => 'db',
						'progress' => 84,
						'message'  => $this->format_restore_database_status_message( 100 ),
					]
				);
			}
		} finally {
			try {
				$recover_db_import();
			} finally {
				$this->recover_db_import = null;
			}
		}

		$error_count = count( $sql_errors );
		if ( $error_count > 0 ) {
			$first_error = $sql_errors[0];
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: number of errors, 2: first error message */
					__( 'Database import completed with %1$d SQL error(s). First error: %2$s', 'backupridge' ),
					$error_count,
					$first_error
				)
			);
		}
	}

	/**
	 * Turn a plain `wp_options` INSERT into an upsert (#1258).
	 *
	 * `Plugin::init()` runs on every request, so a concurrent request landing between
	 * this import's `DROP TABLE wp_options`/`CREATE TABLE wp_options` and its row INSERTs
	 * (e.g. the E2E harness's own status-polling AJAX call, WP-Cron, or plain site traffic)
	 * can repopulate a default option row -- WordPress core re-registering a widget option
	 * on `widgets_init`, or the plugin's own `maybe_migrate_cron_hooks()` re-writing its
	 * migration marker while the option is momentarily absent. The dump's own INSERT for
	 * that same `option_name` then collides with the row the concurrent request already
	 * reinserted, and a plain INSERT (not an upsert) fails the whole restore. Rewriting the
	 * dump's `wp_options` inserts to upsert on the `option_name` unique key -- the same
	 * pattern already used by {@see restore_plugin_options_after_import()} -- makes the
	 * import tolerant of that race instead of failing on it.
	 *
	 * `VALUES(option_value)` resolves by column name against the target table, so this is
	 * safe whether the statement carries an explicit column list (PhpExportHandler) or not
	 * (mysqldump's default, positional form).
	 *
	 * @since 1.41.0
	 *
	 * @param string $sql   SQL statement, already prefix-remapped to the live table names.
	 * @param \wpdb  $wpdb  WordPress database object (for the live `options` table name).
	 * @return string Statement, rewritten to upsert when it is a plain `wp_options` INSERT.
	 */
	private function make_options_insert_idempotent( string $sql, \wpdb $wpdb ): string {
		if ( false !== stripos( $sql, ' ON DUPLICATE KEY UPDATE ' ) ) {
			return $sql;
		}
		$table_esc = \backupridge_esc_sql_identifier( $wpdb->options );
		if ( 1 !== preg_match( '/^\s*INSERT\s+INTO\s+' . preg_quote( $table_esc, '/' ) . '(?=[\s(])/i', $sql ) ) {
			return $sql;
		}
		$trimmed = rtrim( trim( $sql ), " \t\n\r\0\x0B;" );
		return $trimmed . ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload);';
	}

	/**
	 * Split large multi-row INSERT ... VALUES statements into smaller batches.
	 *
	 * @since 1.20.9
	 *
	 * @param string $sql SQL statement.
	 * @return array<int, string> One or more SQL statements ready for execution.
	 */
	private function split_large_insert_statement( string $sql ): array {
		if ( ! preg_match( '/^\s*INSERT\s+INTO\s+/i', $sql ) ) {
			return [ $sql ];
		}

		$trimmed = trim( $sql );
		if ( '' === $trimmed ) {
			return [ $sql ];
		}

		$statement = rtrim( $trimmed, " \t\n\r\0\x0B;" );
		$parts     = $this->extract_insert_prefix_and_values( $statement );
		if ( [] === $parts ) {
			return [ $sql ];
		}

		if ( false !== stripos( $statement, ' ON DUPLICATE KEY UPDATE ' ) ) {
			return [ $sql ];
		}

		$prefix      = $parts['prefix'];
		$values_part = trim( $parts['values'] );
		if ( '' === $values_part ) {
			return [ $sql ];
		}

		$tuples      = $this->parse_insert_value_tuples( $values_part );
		$tuple_count = count( $tuples );
		$batch_size  = $this->get_insert_batch_size();
		if ( $tuple_count <= $batch_size ) {
			return [ $sql ];
		}

		$chunks          = [];
		$batch_tuples    = [];
		$batch_bytes     = strlen( $prefix ) + 1;
		$max_batch_bytes = $this->get_insert_batch_max_bytes();
		for ( $i = 0; $i < $tuple_count; ++$i ) {
			$tuple           = $tuples[ $i ];
			$tuple_bytes     = strlen( $tuple ) + ( empty( $batch_tuples ) ? 0 : 1 );
			$batch_count     = count( $batch_tuples );
			$batch_full      = $batch_count >= $batch_size;
			$batch_oversized = ( $batch_bytes + $tuple_bytes ) > $max_batch_bytes;
			if ( ! empty( $batch_tuples ) && ( $batch_full || $batch_oversized ) ) {
				$chunks[]     = $prefix . implode( ',', $batch_tuples ) . ';';
				$batch_tuples = [];
				$batch_bytes  = strlen( $prefix ) + 1;
			}

			$batch_tuples[] = $tuple;
			$batch_bytes   += $tuple_bytes;
		}

		if ( ! empty( $batch_tuples ) ) {
			$chunks[] = $prefix . implode( ',', $batch_tuples ) . ';';
		}

		return $chunks;
	}

	/**
	 * Execute one SQL statement with retry/backoff for transient DB pressure.
	 *
	 * Handles two categories of failures:
	 * - Connection-level (server gone away, lost connection): reconnect with
	 *   exponential backoff and re-prepare session variables.
	 * - Lock/deadlock: simple backoff and retry without reconnection.
	 *
	 * @since 1.20.21
	 *
	 * @param \wpdb  $wpdb WordPress database object.
	 * @param string $statement_sql SQL statement.
	 * @return int|false Query result.
	 */
	private function execute_import_statement_with_retry( \wpdb $wpdb, string $statement_sql ) {
		$max_attempts = self::MAX_RECONNECT_ATTEMPTS;
		$attempt      = 0;
		do {
			$started = microtime( true );
			// $statement_sql is a complete SQL statement parsed from the site's own backup export file
			// (produced by PhpExportHandler / MysqldumpHandler). It is not user input — it is the
			// plugin's own output being replayed during restore. Statement types vary (INSERT, CREATE
			// TABLE, ALTER TABLE, SET, etc.) so $wpdb->prepare() cannot be applied structurally.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted backup file source; variable statement type prevents prepare() use.
			$result       = $wpdb->query( $statement_sql );
			$elapsed_usec = (int) max( 0, round( ( microtime( true ) - $started ) * 1000000 ) );
			if ( false !== $result ) {
				if ( $elapsed_usec > 250000 ) {
					usleep( min( 1000000, $this->get_import_sleep_usec() + (int) ( $elapsed_usec / 2 ) ) );
				}
				return $result;
			}

			$error_message = (string) $wpdb->last_error;
			if ( ! $this->is_retryable_import_error( $error_message ) ) {
				return false;
			}

			if ( $this->is_connection_lost_error( $error_message ) ) {
				$backoff = min( 5000000, 1000000 * (int) pow( 2, $attempt ) );
				usleep( $backoff );
				$this->try_reconnect_wpdb( $wpdb );
			} else {
				$backoff = min( 2000000, $this->get_import_sleep_usec() * ( $attempt + 1 ) * 2 );
				usleep( $backoff );
			}
			++$attempt;
		} while ( $attempt < $max_attempts );

		return false;
	}

	/**
	 * Split one INSERT statement in half by tuple count.
	 *
	 * @since 1.20.21
	 *
	 * @param string $sql INSERT statement.
	 * @return array<int, string> Two halves when splittable, otherwise original statement.
	 */
	private function split_insert_statement_in_half( string $sql ): array {
		$trimmed   = trim( $sql );
		$statement = rtrim( $trimmed, " \t\n\r\0\x0B;" );
		$parts     = $this->extract_insert_prefix_and_values( $statement );
		if ( [] === $parts ) {
			return [ $sql ];
		}
		$tuples      = $this->parse_insert_value_tuples( trim( $parts['values'] ) );
		$tuple_count = count( $tuples );
		if ( $tuple_count <= 1 ) {
			return [ $sql ];
		}
		$mid   = (int) floor( $tuple_count / 2 );
		$left  = array_slice( $tuples, 0, $mid );
		$right = array_slice( $tuples, $mid );
		if ( empty( $left ) || empty( $right ) ) {
			return [ $sql ];
		}
		return [
			$parts['prefix'] . implode( ',', $left ) . ';',
			$parts['prefix'] . implode( ',', $right ) . ';',
		];
	}

	/**
	 * Extract INSERT prefix and VALUES body.
	 *
	 * @since 1.20.21
	 *
	 * @param string $statement SQL statement without trailing semicolon.
	 * @return array<string, string> Prefix and values, or empty array when unsupported.
	 */
	private function extract_insert_prefix_and_values( string $statement ): array {
		if ( false !== stripos( $statement, ' ON DUPLICATE KEY UPDATE ' ) ) {
			return [];
		}
		$values_match = [];
		if ( 1 !== preg_match( '/^(\s*INSERT\s+INTO\s+.+?\s+VALUES\s+)(.+)$/is', $statement, $values_match ) ) {
			return [];
		}
		return [
			'prefix' => $values_match[1],
			'values' => $values_match[2],
		];
	}

	/**
	 * Determine if an import error should be retried with backoff.
	 *
	 * @since 1.20.21
	 *
	 * @param string $error_message Database error message.
	 * @return bool True when retry is appropriate.
	 */
	private function is_retryable_import_error( string $error_message ): bool {
		if ( '' === $error_message ) {
			return false;
		}
		$normalized = strtolower( $error_message );
		return false !== strpos( $normalized, 'lock wait timeout' )
			|| false !== strpos( $normalized, 'deadlock found' )
			|| false !== strpos( $normalized, 'server has gone away' )
			|| false !== strpos( $normalized, 'lost connection' )
			|| false !== strpos( $normalized, 'too many connections' )
			|| false !== strpos( $normalized, 'try restarting transaction' );
	}

	/**
	 * Determine if the error indicates a lost connection (needs reconnect).
	 *
	 * @since 1.20.22
	 *
	 * @param string $error_message Database error message.
	 * @return bool True when reconnection is needed.
	 */
	private function is_connection_lost_error( string $error_message ): bool {
		if ( '' === $error_message ) {
			return false;
		}
		$normalized = strtolower( $error_message );
		return false !== strpos( $normalized, 'server has gone away' )
			|| false !== strpos( $normalized, 'lost connection' )
			|| false !== strpos( $normalized, 'gone away' );
	}

	/**
	 * Reconnect wpdb after connection loss and re-prepare import session.
	 *
	 * @since 1.20.22
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 * @return bool True on successful reconnection.
	 */
	private function try_reconnect_wpdb( \wpdb $wpdb ): bool {
		try {
			$wpdb->close();
			$reconnected = $wpdb->db_connect( false );
			if ( false !== $reconnected ) {
				$this->prepare_db_session_for_import( $wpdb );
				return true;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return false;
	}

	/**
	 * Prepare MySQL session for bulk import with reduced per-statement overhead.
	 *
	 * Disables foreign-key and uniqueness checks so DROP/CREATE/INSERT cycles
	 * generate less redo and avoid cross-table constraint validation.
	 *
	 * @since 1.20.22
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 * @return void
	 */
	private function prepare_db_session_for_import( \wpdb $wpdb ): void {
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session setup SQL.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session setup SQL.
		$wpdb->query( 'SET UNIQUE_CHECKS = 0' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session setup SQL.
		$wpdb->query( "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session setup SQL.
		$wpdb->query( 'SET NAMES utf8mb4' );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Restore MySQL session settings after import finishes.
	 *
	 * @since 1.20.22
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 * @return void
	 */
	private function restore_db_session_after_import( \wpdb $wpdb ): void {
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session restore SQL.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static session restore SQL.
		$wpdb->query( 'SET UNIQUE_CHECKS = 1' );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Resolve import pacing from the measured host profile once per import (#690).
	 *
	 * Restore runs on the same host whose backups already measured sustained IO
	 * throughput, so the import no longer has to assume the slowest host it might
	 * ever meet. Two independent resolutions, both logged:
	 *
	 * - Fixed pacing cadence + insert batch limits: relaxed only on a *measured*
	 *   fast tier (map_io_tier_to_import_overrides()). Slow, moderate, probe-only
	 *   and unmeasured hosts keep today's conservative constants byte-for-byte —
	 *   speedup is gated on positive evidence, never on its absence.
	 * - Table-boundary pause: scaled from the server's actual InnoDB redo capacity
	 *   (scale_table_boundary_pause_usec()), because it protects redo headroom, not
	 *   disk throughput. Unreadable capacity keeps the 250 ms default.
	 *
	 * The backupridge_restore_* filters still apply on top of whatever this
	 * resolves, so operators (and the docker-dev#110 sweep) keep the final word.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $wpdb   WordPress database object.
	 * @param string $job_id Job ID for log lines; empty skips logging.
	 * @return void
	 */
	private function resolve_import_pacing_for_host( \wpdb $wpdb, string $job_id = '' ): void {
		$io                              = HostCapabilityDetector::get_effective_io_tier();
		$tier                            = isset( $io['io_tier'] ) ? (string) $io['io_tier'] : '';
		$source                          = isset( $io['io_tier_source'] ) ? (string) $io['io_tier_source'] : '';
		$this->adaptive_import_overrides = self::map_io_tier_to_import_overrides( $tier, $source );

		$capacity                           = $this->read_innodb_redo_capacity_bytes( $wpdb );
		$this->resolved_boundary_pause_usec = ( $capacity > 0 )
			? self::scale_table_boundary_pause_usec( $capacity )
			: self::TABLE_BOUNDARY_PAUSE_USEC;

		if ( '' === $job_id ) {
			return;
		}

		if ( [] !== $this->adaptive_import_overrides ) {
			$this->log_manager->log(
				$job_id,
				'info',
				sprintf(
					'Restore pacing: measured-fast IO tier (%s MB/s sustained) -- fixed pacing relaxed to %d ms every %d statements, INSERT batches up to %d tuples / %d KiB. The latency-proportional feedback pacing stays active.',
					(string) ( $io['measured_io_mbps'] ?? '?' ),
					(int) ( $this->adaptive_import_overrides['pace_sleep_usec'] / 1000 ),
					(int) $this->adaptive_import_overrides['pace_every'],
					(int) $this->adaptive_import_overrides['insert_batch_size'],
					(int) ( $this->adaptive_import_overrides['insert_batch_max_bytes'] / 1024 )
				)
			);
		} else {
			$this->log_manager->log(
				$job_id,
				'info',
				sprintf(
					'Restore pacing: conservative defaults (io tier: %s, source: %s) -- relaxation requires a measured fast tier.',
					'' !== $tier ? $tier : 'unknown',
					'' !== $source ? $source : 'unmeasured'
				)
			);
		}

		$this->log_manager->log(
			$job_id,
			'info',
			( $capacity > 0 )
				? sprintf( 'Restore pacing: table-boundary pause %d ms, scaled from InnoDB redo capacity %s.', (int) ( $this->resolved_boundary_pause_usec / 1000 ), size_format( $capacity, 0 ) )
				: 'Restore pacing: table-boundary pause 250 ms (InnoDB redo capacity unreadable; keeping the calibrated default).'
		);
	}

	/**
	 * Map an effective IO tier to import pacing overrides (#690).
	 *
	 * Pure so the tier -> pacing policy is unit-testable in isolation. Only the
	 * combination of a *fast* tier with *measured* provenance relaxes anything:
	 * a probe-sourced tier is exactly the unreliable signal #610 exists to not act
	 * on, and absence of evidence is not evidence of speed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tier   Effective io_tier (constrained|moderate|fast|'').
	 * @param string $source io_tier_source (measured|probe|'').
	 * @return array<string, int> Empty for conservative defaults, or pace_every /
	 *                            insert_batch_size / insert_batch_max_bytes overrides.
	 */
	public static function map_io_tier_to_import_overrides( string $tier, string $source ): array {
		if ( 'fast' !== $tier || HostCapabilityDetector::IO_TIER_SOURCE_MEASURED !== $source ) {
			return [];
		}
		return [
			'pace_every'             => self::FAST_IMPORT_PACE_EVERY_STATEMENTS,
			'pace_sleep_usec'        => self::FAST_IMPORT_PACE_SLEEP_USEC,
			'insert_batch_size'      => self::FAST_INSERT_VALUES_BATCH_SIZE,
			'insert_batch_max_bytes' => self::FAST_INSERT_BATCH_MAX_BYTES,
		];
	}

	/**
	 * Scale the table-boundary pause from the server's InnoDB redo capacity (#690).
	 *
	 * The 250 ms default was calibrated for MySQL 8's default 100 MiB
	 * innodb_redo_log_capacity; a server provisioned with more redo headroom needs
	 * proportionally less checkpointer catch-up time per table. Inverse-linear,
	 * clamped to [TABLE_BOUNDARY_PAUSE_MIN_USEC, TABLE_BOUNDARY_PAUSE_USEC]: a
	 * smaller-than-baseline capacity never *raises* the pause above the calibrated
	 * default (that direction has no field evidence), it only stops relaxing.
	 *
	 * @since 1.0.0
	 *
	 * @param int $redo_capacity_bytes Server redo capacity in bytes.
	 * @return int Pause in microseconds.
	 */
	public static function scale_table_boundary_pause_usec( int $redo_capacity_bytes ): int {
		if ( $redo_capacity_bytes <= 0 ) {
			return self::TABLE_BOUNDARY_PAUSE_USEC;
		}
		$scaled = (int) round( self::TABLE_BOUNDARY_PAUSE_USEC * ( self::REDO_CAPACITY_BASELINE_BYTES / $redo_capacity_bytes ) );
		return max( self::TABLE_BOUNDARY_PAUSE_MIN_USEC, min( self::TABLE_BOUNDARY_PAUSE_USEC, $scaled ) );
	}

	/**
	 * Read the server's InnoDB redo capacity, in bytes (#690).
	 *
	 * Prefers innodb_redo_log_capacity (MySQL 8.0.30+), falling back to
	 * innodb_log_file_size x innodb_log_files_in_group (older MySQL/MariaDB).
	 * Returns 0 when neither is readable — caller keeps the calibrated default.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 * @return int Redo capacity in bytes, or 0 when unreadable.
	 */
	private function read_innodb_redo_capacity_bytes( \wpdb $wpdb ): int {
		$suppress = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( "SHOW VARIABLES LIKE 'innodb_redo_log_capacity'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server variable read at import start; no caching layer applies.
		if ( isset( $row['Value'] ) && (int) $row['Value'] > 0 ) {
			$wpdb->suppress_errors( $suppress );
			return (int) $row['Value'];
		}
		$size  = $wpdb->get_row( "SHOW VARIABLES LIKE 'innodb_log_file_size'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server variable read at import start; no caching layer applies.
		$count = $wpdb->get_row( "SHOW VARIABLES LIKE 'innodb_log_files_in_group'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server variable read at import start; no caching layer applies.
		$wpdb->suppress_errors( $suppress );
		if ( isset( $size['Value'] ) && (int) $size['Value'] > 0 ) {
			$files = ( isset( $count['Value'] ) && (int) $count['Value'] > 0 ) ? (int) $count['Value'] : 1;
			return (int) $size['Value'] * $files;
		}
		return 0;
	}

	/**
	 * Pause import periodically to reduce sustained DB pressure.
	 *
	 * @since 1.20.21
	 *
	 * @param int $executed_statements Executed statement count.
	 * @return void
	 */
	private function maybe_pace_import( int $executed_statements ): void {
		$pace_every = $this->get_import_pace_every_statements();
		if ( $pace_every > 0 && 0 === $executed_statements % $pace_every ) {
			usleep( $this->get_import_sleep_usec() );
		}
	}

	/**
	 * Get INSERT batch size (safe default with filter override).
	 *
	 * @since 1.20.21
	 *
	 * @return int
	 */
	private function get_insert_batch_size(): int {
		$size = (int) ( $this->adaptive_import_overrides['insert_batch_size'] ?? self::INSERT_VALUES_BATCH_SIZE );
		if ( function_exists( 'apply_filters' ) ) {
			$size = (int) apply_filters( 'backupridge_restore_insert_batch_size', $size );
		}
		return max( 1, min( 200, $size ) );
	}

	/**
	 * Get INSERT batch max bytes (safe default with filter override).
	 *
	 * @since 1.20.21
	 *
	 * @return int
	 */
	private function get_insert_batch_max_bytes(): int {
		$bytes = (int) ( $this->adaptive_import_overrides['insert_batch_max_bytes'] ?? self::INSERT_BATCH_MAX_BYTES );
		if ( function_exists( 'apply_filters' ) ) {
			$bytes = (int) apply_filters( 'backupridge_restore_insert_batch_max_bytes', $bytes );
		}
		return max( 8192, min( 1048576, $bytes ) );
	}

	/**
	 * Get statement pacing interval (safe default with filter override).
	 *
	 * @since 1.20.21
	 *
	 * @return int
	 */
	private function get_import_pace_every_statements(): int {
		$every = (int) ( $this->adaptive_import_overrides['pace_every'] ?? self::IMPORT_PACE_EVERY_STATEMENTS );
		if ( function_exists( 'apply_filters' ) ) {
			$every = (int) apply_filters( 'backupridge_restore_import_pace_every_statements', $every );
		}
		return max( 1, min( 1000, $every ) );
	}

	/**
	 * Get pacing sleep duration in microseconds (safe default with filter override).
	 *
	 * @since 1.20.21
	 *
	 * @return int
	 */
	private function get_import_sleep_usec(): int {
		$sleep_usec = (int) ( $this->adaptive_import_overrides['pace_sleep_usec'] ?? self::IMPORT_PACE_SLEEP_USEC );
		if ( function_exists( 'apply_filters' ) ) {
			$sleep_usec = (int) apply_filters( 'backupridge_restore_import_pace_sleep_usec', $sleep_usec );
		}
		return max( 10000, min( 2000000, $sleep_usec ) );
	}

	/**
	 * Get table-boundary pause in microseconds (safe default with filter override).
	 *
	 * @since 1.20.22
	 *
	 * @return int
	 */
	private function get_table_boundary_pause_usec(): int {
		$pause = $this->resolved_boundary_pause_usec ?? self::TABLE_BOUNDARY_PAUSE_USEC;
		if ( function_exists( 'apply_filters' ) ) {
			$pause = (int) apply_filters( 'backupridge_restore_table_boundary_pause_usec', $pause );
		}
		return max( 0, min( 10000000, $pause ) );
	}

	/**
	 * Parse top-level tuple expressions from an INSERT ... VALUES string.
	 *
	 * @since 1.20.9
	 *
	 * @param string $values_part SQL after VALUES keyword.
	 * @return array<int, string> Tuple expressions (each starting with '(').
	 */
	private function parse_insert_value_tuples( string $values_part ): array {
		$tuples    = [];
		$length    = strlen( $values_part );
		$depth     = 0;
		$start     = -1;
		$in_single = false;
		$in_double = false;

		for ( $i = 0; $i < $length; ++$i ) {
			$ch = $values_part[ $i ];

			if ( ( $in_single || $in_double ) && '\\' === $ch ) {
				// Escaped char (including an escaped backslash or an escaped quote):
				// consume both bytes as a pair without inspecting the second byte,
				// same pair-consuming scan SqlStatementValueRemapper::remap() uses.
				// A single-byte "is the previous char a backslash" check misreads a
				// value ending in an escaped backslash ('...\\') as still inside the
				// string, since the closing quote's preceding byte is itself a '\'.
				++$i;
				continue;
			}

			if ( "'" === $ch && ! $in_double ) {
				$in_single = ! $in_single;
				continue;
			}

			if ( '"' === $ch && ! $in_single ) {
				$in_double = ! $in_double;
				continue;
			}

			if ( $in_single || $in_double ) {
				continue;
			}

			if ( '(' === $ch ) {
				if ( 0 === $depth ) {
					$start = $i;
				}
				++$depth;
				continue;
			}

			if ( ')' === $ch ) {
				if ( $depth > 0 ) {
					--$depth;
				}
				if ( 0 === $depth && $start >= 0 ) {
					$tuples[] = substr( $values_part, $start, $i - $start + 1 );
					$start    = -1;
				}
			}
		}

		return $tuples;
	}

	/**
	 * Run URL search-and-replace when backup site URL differs from current (REST-F-004).
	 *
	 * Prefers manifest host_environment URLs (reliable, DB-independent) over
	 * reading siteurl/home from the just-imported database.  Handles both
	 * site_url and home_url when they differ, replacing longer URLs first to
	 * avoid partial matches.  Also replaces http/https protocol variants so
	 * mixed-content references are corrected.
	 *
	 * When the restore just imported a database, the resolved old/new pair is also
	 * written directly to the siteurl/home options before the full sweep below runs
	 * (#721): import_sql_file() leaves wp_options holding the source site's own URLs,
	 * and the full sweep here can take minutes on a large site. Until it finishes,
	 * any front-end request hits redirect_canonical() and gets a genuine 301 to the
	 * source site, which browsers cache — so a user watching the restore progress
	 * screen can get stuck on a stale redirect even after the restore completes.
	 * Fixing the two options that drive canonical redirects first shrinks that
	 * window from minutes to effectively zero; the full sweep still runs afterwards
	 * for every other table.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $job_id                 Job ID.
	 * @param array<string, mixed> $source_options         Source options; 'search_replace' => false to skip.
	 * @param string               $saved_current_site_url Current site URL saved before restore.
	 * @param string               $saved_current_home_url Current home URL saved before restore.
	 * @param array<string, mixed> $manifest               Job manifest (may contain host_environment).
	 * @param bool                 $database_restored      Whether this restore just imported the database (#721 early fix-up only applies then).
	 * @return array{manifest_reliable: bool, ran: bool, old_site_url: string, new_site_url: string, old_home_url: string, new_home_url: string}
	 *     manifest_reliable is false when either URL had to fall back to the just-imported
	 *     DB option instead of the manifest (#718: the signal a manual fix-up prompt is built on).
	 */
	private function maybe_run_search_replace( string $job_id, array $source_options, string $saved_current_site_url, string $saved_current_home_url, array $manifest, bool $database_restored = false ): array {
		$no_op_result = [
			'manifest_reliable' => true,
			'ran'               => false,
			'old_site_url'      => '',
			'new_site_url'      => '',
			'old_home_url'      => '',
			'new_home_url'      => '',
		];

		if ( false === ( $source_options['search_replace'] ?? true ) ) {
			return $no_op_result;
		}

		$this->log_url_fallbacks( $job_id, $manifest );
		$result       = $this->replacement_urls( $source_options, $saved_current_site_url, $saved_current_home_url, $manifest );
		$old_site_url = $result['old_site_url'];
		$new_site_url = $result['new_site_url'];
		$old_home_url = $result['old_home_url'];
		$new_home_url = $result['new_home_url'];

		if ( $database_restored ) {
			$this->fix_up_site_urls_early( $job_id, $old_site_url, $old_home_url, $new_site_url, $new_home_url );
		}

		$pairs = $this->build_search_replace_pairs( $old_site_url, $new_site_url, $old_home_url, $new_home_url );

		if ( empty( $pairs ) ) {
			$this->log_manager->log( $job_id, 'info', __( 'URL search-and-replace skipped: URLs unchanged.', 'backupridge' ) );
			return $result;
		}

		$search_replace      = new SearchReplace();
		$total_replacements  = 0;
		$plugin_replacements = 0;
		foreach ( $pairs as $pair ) {
			$replace_result      = $search_replace->run( $pair[0], $pair[1] );
			$total_replacements += $replace_result['replacements'];

			// Also rewrite plugin (custom) tables so pushed migrations land on
			$plugin_result        = $search_replace->run_plugin_tables( $pair[0], $pair[1] );
			$plugin_replacements += $plugin_result['replacements'];
		}

		$this->log_manager->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: number of URL pairs, 2: total core-table replacements, 3: total plugin-table replacements */
				__( 'URL search-and-replace completed: %1$d pair(s), %2$d core replacements, %3$d plugin-table replacements.', 'backupridge' ),
				count( $pairs ),
				$total_replacements,
				$plugin_replacements
			)
		);

		$result['ran'] = true;
		return $result;
	}

	/**
	 * Report when a restore had to rely on imported options for its original URLs.
	 *
	 * @param string               $job_id Restore job.
	 * @param array<string, mixed> $manifest Backup manifest.
	 */
	private function log_url_fallbacks( string $job_id, array $manifest ): void {
		if ( '' === ( $manifest['host_environment']['wordpress']['site_url'] ?? '' ) ) {
			$this->log_manager->log( $job_id, 'warning', __( 'URL search-and-replace: manifest has no site_url; falling back to the just-imported siteurl option (less reliable -- a partial DB import can leave this wrong or unchanged).', 'backupridge' ) );
		}
		if ( '' === ( $manifest['host_environment']['wordpress']['home_url'] ?? '' ) ) {
			$this->log_manager->log( $job_id, 'warning', __( 'URL search-and-replace: manifest has no home_url; falling back to the just-imported home option (less reliable -- a partial DB import can leave this wrong or unchanged).', 'backupridge' ) );
		}
	}

	/**
	 * Resolve URL provenance before any destination options are overlaid.
	 *
	 * @param array<string, mixed> $source_options Restore inputs.
	 * @param string               $saved_current_site_url Destination site URL.
	 * @param string               $saved_current_home_url Destination home URL.
	 * @param array<string, mixed> $manifest Backup manifest.
	 * @return array{manifest_reliable:bool, ran:bool, old_site_url:string, new_site_url:string, old_home_url:string, new_home_url:string}
	 */
	private function replacement_urls( array $source_options, string $saved_current_site_url, string $saved_current_home_url, array $manifest ): array {
		$wp   = $manifest['host_environment']['wordpress'] ?? [];
		$site = (string) ( $wp['site_url'] ?? '' );
		$home = (string) ( $wp['home_url'] ?? '' );
		return [
			'manifest_reliable' => '' !== $site && '' !== $home,
			'ran'               => false,
			'old_site_url'      => '' !== $site ? $site : (string) ( $source_options['imported_site_urls']['siteurl'] ?? get_option( 'siteurl', '' ) ),
			'new_site_url'      => $saved_current_site_url,
			'old_home_url'      => '' !== $home ? $home : (string) ( $source_options['imported_site_urls']['home'] ?? get_option( 'home', '' ) ),
			'new_home_url'      => $saved_current_home_url,
		];
	}

	/**
	 * Directly correct siteurl/home right after a database import, ahead of the full
	 * search-and-replace sweep (#721).
	 *
	 * The database import ({@see import_sql_file()}) leaves wp_options holding the
	 * source site's own siteurl/home until the full sweep in
	 * {@see maybe_run_search_replace()} gets to those rows —
	 * which, on a large site, can take minutes. redirect_canonical() 301s any front-end
	 * request in that window to the source site, and browsers cache the redirect, so a
	 * user watching the restore progress screen can get stuck on it even after the
	 * restore finishes. Writing the two options that drive canonical redirects first
	 * closes that window immediately; every other table is still handled by the full
	 * sweep that follows.
	 *
	 * @since 1.34.0
	 *
	 * @param string $job_id       Job ID (for logging).
	 * @param string $old_site_url Resolved pre-restore site URL.
	 * @param string $old_home_url Resolved pre-restore home URL.
	 * @param string $new_site_url Current (destination) site URL.
	 * @param string $new_home_url Current (destination) home URL.
	 * @return void
	 */
	private function fix_up_site_urls_early( string $job_id, string $old_site_url, string $old_home_url, string $new_site_url, string $new_home_url ): void {
		$old_site_n = untrailingslashit( $old_site_url );
		$new_site_n = untrailingslashit( $new_site_url );
		$old_home_n = untrailingslashit( $old_home_url );
		$new_home_n = untrailingslashit( $new_home_url );

		$fixed_up = [];

		if ( '' !== $new_site_n && $old_site_n !== $new_site_n ) {
			update_option( 'siteurl', $new_site_n );
			$fixed_up[] = 'siteurl';
		}

		if ( '' !== $new_home_n && $old_home_n !== $new_home_n ) {
			update_option( 'home', $new_home_n );
			$fixed_up[] = 'home';
		}

		if ( empty( $fixed_up ) ) {
			return;
		}

		wp_cache_delete( 'alloptions', 'options' );

		$this->log_manager->log(
			$job_id,
			'info',
			sprintf(
				/* translators: %s: comma-separated list of option names ("siteurl", "home", or "siteurl, home") */
				__( 'Early URL fix-up: corrected %s immediately after the database import, ahead of the full search-and-replace sweep.', 'backupridge' ),
				implode( ', ', $fixed_up )
			)
		);
	}

	/**
	 * Build deduplicated (old → new) URL replacement pairs, longest first.
	 *
	 * Includes http/https protocol variants so mixed-content references are
	 * corrected during migration (e.g. backup had http but restore host uses https).
	 *
	 * @since 1.20.25
	 *
	 * @param string $old_site Old site URL.
	 * @param string $new_site New site URL.
	 * @param string $old_home Old home URL.
	 * @param string $new_home New home URL.
	 * @return array<int, array{0: string, 1: string}> Sorted replacement pairs.
	 */
	private function build_search_replace_pairs( string $old_site, string $new_site, string $old_home, string $new_home ): array {
		$candidates = [];

		$old_site_n = untrailingslashit( $old_site );
		$new_site_n = untrailingslashit( $new_site );
		$old_home_n = untrailingslashit( $old_home );
		$new_home_n = untrailingslashit( $new_home );

		if ( '' !== $old_site_n && '' !== $new_site_n && $old_site_n !== $new_site_n ) {
			$candidates[ $old_site_n ] = $new_site_n;
			$this->add_protocol_variant( $candidates, $old_site_n, $new_site_n );
		}

		if ( '' !== $old_home_n && '' !== $new_home_n && $old_home_n !== $new_home_n ) {
			if ( ! isset( $candidates[ $old_home_n ] ) ) {
				$candidates[ $old_home_n ] = $new_home_n;
			}
			$this->add_protocol_variant( $candidates, $old_home_n, $new_home_n );
		}

		if ( empty( $candidates ) ) {
			return [];
		}

		$pairs = [];
		foreach ( $candidates as $old => $new ) {
			$pairs[] = [ $old, $new ];
		}

		usort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b[0] ) <=> strlen( $a[0] );
			}
		);

		return $pairs;
	}

	/**
	 * Add opposite-protocol variant (http↔https) to candidate map.
	 *
	 * @since 1.20.25
	 *
	 * @param array<string, string> $candidates Reference to candidates map.
	 * @param string                $old_url    Old URL.
	 * @param string                $new_url    New URL.
	 * @return void
	 */
	private function add_protocol_variant( array &$candidates, string $old_url, string $new_url ): void {
		if ( 0 === strpos( $old_url, 'https://' ) ) {
			$http_old = 'http://' . substr( $old_url, 8 );
		} elseif ( 0 === strpos( $old_url, 'http://' ) ) {
			$http_old = 'https://' . substr( $old_url, 7 );
		} else {
			return;
		}
		if ( ! isset( $candidates[ $http_old ] ) ) {
			$candidates[ $http_old ] = $new_url;
		}
	}
}
