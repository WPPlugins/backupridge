<?php
/**
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

use BackupRidge\Restore\BackupDiscoveryService;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI backup commands.
 */
class WpCliBackupCommand {

	/**
	 * Register WP-CLI commands.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command( 'backupridge backup', [ new self(), 'backup' ] );
		\WP_CLI::add_command( 'backupridge list', [ new self(), 'listing' ] );
		\WP_CLI::add_command( 'backupridge discover', [ new self(), 'discover' ] );
		\WP_CLI::add_command( 'backupridge import', [ new self(), 'import' ] );
	}

	/**
	 * Start a new backup job.
	 *
	 * Creates a job and (when possible) starts it asynchronously via the Scheduler.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>   $args Positional args (unused).
	 * @param array<string, mixed> $assoc_args Assoc args.
	 * @return void
	 */
	public function backup( array $args, array $assoc_args ): void {
		$task_manager = new TaskManager();
		$scheduler    = Plugin::get_scheduler();

		$queue = Plugin::get_job_queue_manager();
		$data  = [
			'type'              => 'manual',
			'backup_components' => [
				'database'         => true,
				'themes'           => true,
				'plugins'          => true,
				'mu_plugins'       => true,
				'uploads'          => true,
				'wp_content_other' => true,
				'wp_core'          => false,
			],
			'remote_destinations' => [ 'local' ],
		];

		// Prefer the queue manager when available (dedupe + concurrency rules).
		if ( $queue instanceof JobQueueManager ) {
			$result = $queue->request_backup(
				$data,
				[
					'start_async' => true,
				]
			);
			$job    = $result['job'] ?? null;
			if ( is_array( $job ) && isset( $job['id'] ) && class_exists( '\WP_CLI' ) ) {
				\WP_CLI::success( 'Backup job created: ' . $job['id'] );
				return;
			}
		}

		// Fallback: create a pending job.
		$job = $task_manager->create_job( $data );
		if ( $scheduler ) {
			$scheduler->schedule_monitor( $job['id'] );
			$scheduler->start_backup_async( $job['id'] );
		}

		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::success( 'Backup job created: ' . $job['id'] );
		}
	}

	/**
	 * List existing backup jobs.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>   $args Positional args (unused).
	 * @param array<string, mixed> $assoc_args Assoc args.
	 * @return void
	 */
	public function listing( array $args, array $assoc_args ): void {
		$task_manager = new TaskManager();

		$jobs = [];
		if ( isset( $GLOBALS['wpdb'] ) ) {
			$result = $task_manager->list_jobs( 1, 200 );
			$jobs   = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		} elseif ( class_exists( 'OptionsStore' ) ) {
			$keys = \OptionsStore::get_keys_with_prefix( 'backupridge_job_' );
			foreach ( $keys as $key ) {
				$job_id = str_replace( 'backupridge_job_', '', $key );
				$job    = $task_manager->get_job( $job_id );
				if ( is_array( $job ) ) {
					$jobs[] = $job;
				}
			}
		}

		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		if ( empty( $jobs ) ) {
			\WP_CLI::log( 'No backups found.' );
			return;
		}

		foreach ( $jobs as $job ) {
			$id     = isset( $job['id'] ) ? (string) $job['id'] : '';
			$status = isset( $job['status'] ) ? (string) $job['status'] : '';
			$type   = isset( $job['type'] ) ? (string) $job['type'] : '';
			\WP_CLI::log( "{$id}\t{$status}\t{$type}" );
		}
	}

	/**
	 * Scan the backups/uploads directories for archive files not yet registered as jobs, and
	 * register them -- the CLI equivalent of the Dashboard's "Discover local backups" button
	 * (#776). Closes the scriptable DR-runbook gap: after `scp`-ing archive parts into
	 * `wp-content/uploads/backupridge/backups/` on a rebuilt site, this is what turns them into
	 * a restorable job so `wp backupridge restore <job-id>` (Pro) has something to restore.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Assoc args: --adopt-foreign, --dry-run.
	 * @return void
	 */
	public function discover( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		if ( ! function_exists( 'wp_upload_dir' ) || ! isset( $GLOBALS['wpdb'] ) ) {
			\WP_CLI::warning( 'Discover requires a full WordPress runtime. Use this command from WP-CLI inside the site.' );
			return;
		}

		$dirs = $this->resolve_scan_dirs();
		if ( empty( $dirs ) ) {
			\WP_CLI::log( 'No backup directories found.' );
			return;
		}

		$service  = new BackupDiscoveryService();
		$datasets = $service->scan_dirs( $dirs );
		if ( empty( $datasets ) ) {
			\WP_CLI::log( 'No backup datasets found.' );
			return;
		}

		$adopt_foreign = ! empty( $assoc_args['adopt-foreign'] );
		$dry_run       = ! empty( $assoc_args['dry-run'] );

		$task_manager     = new TaskManager();
		$existing_result  = $task_manager->list_jobs( 1, 9999 );
		$existing         = is_array( $existing_result['jobs'] ?? null ) ? $existing_result['jobs'] : [];
		$current_site_url = function_exists( 'home_url' ) ? home_url() : '';

		$registered      = 0;
		$skipped         = 0;
		$foreign_skipped = 0;

		foreach ( $datasets as $dataset ) {
			$archive_paths = $dataset['archives'];
			if ( empty( $archive_paths ) ) {
				continue;
			}

			if ( $service->is_dataset_registered( $archive_paths, $existing ) ) {
				++$skipped;
				continue;
			}

			$is_foreign = $service->is_foreign_dataset( $dataset, $current_site_url );
			if ( $is_foreign && ! $adopt_foreign ) {
				++$foreign_skipped;
				\WP_CLI::log( 'Skipped (looks like it belongs to another site; re-run with --adopt-foreign to register it anyway): ' . $dataset['display_name'] );
				continue;
			}

			if ( $dry_run ) {
				\WP_CLI::log( ( $is_foreign ? '[foreign] ' : '' ) . 'Would register: ' . $dataset['display_name'] );
				continue;
			}

			$job_id = $service->register_dataset( $task_manager, $dataset );
			if ( '' !== $job_id ) {
				++$registered;
				\WP_CLI::log( 'Registered job ' . $job_id . ': ' . $dataset['display_name'] );
			}
		}

		if ( $dry_run ) {
			\WP_CLI::success( sprintf( 'Dry run: %d dataset(s) found, %d already registered, %d foreign (needs --adopt-foreign).', count( $datasets ), $skipped, $foreign_skipped ) );
			return;
		}

		\WP_CLI::success( sprintf( 'Registered %d backup(s). Skipped %d already registered, %d foreign (use --adopt-foreign).', $registered, $skipped, $foreign_skipped ) );
	}

	/**
	 * Register a single archive file (and its split-part siblings, if any) living outside the
	 * backups directory as a restorable job (#776) -- for a backup fetched to an arbitrary path
	 * rather than placed directly under `wp-content/uploads/backupridge/backups/`.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string>   $args       Positional args: [path].
	 * @param array<string, mixed> $assoc_args Assoc args: --adopt-foreign.
	 * @return void
	 */
	public function import( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		$path = trim( (string) ( $args[0] ?? '' ) );
		if ( '' === $path ) {
			\WP_CLI::warning( 'Usage: wp backupridge import <path> [--adopt-foreign]' );
			return;
		}
		if ( ! function_exists( 'wp_upload_dir' ) || ! isset( $GLOBALS['wpdb'] ) ) {
			\WP_CLI::warning( 'Import requires a full WordPress runtime. Use this command from WP-CLI inside the site.' );
			return;
		}
		if ( ! is_readable( $path ) || ! is_file( $path ) ) {
			\WP_CLI::warning( 'File not found or not readable: ' . $path );
			return;
		}

		$service = new BackupDiscoveryService();
		$dataset = $service->find_dataset_for_file( $path );
		if ( null === $dataset ) {
			\WP_CLI::warning( 'Not a valid BackupRidge archive: ' . $path );
			return;
		}

		$adopt_foreign    = ! empty( $assoc_args['adopt-foreign'] );
		$current_site_url = function_exists( 'home_url' ) ? home_url() : '';
		if ( $service->is_foreign_dataset( $dataset, $current_site_url ) && ! $adopt_foreign ) {
			\WP_CLI::warning( 'This archive looks like it belongs to another site. Re-run with --adopt-foreign to register it anyway.' );
			return;
		}

		$backups_dir = function_exists( 'backupridge_get_backups_dir' ) ? backupridge_get_backups_dir() : '';
		if ( '' === $backups_dir ) {
			\WP_CLI::warning( 'Backup directory not configured.' );
			return;
		}
		if ( ! is_dir( $backups_dir ) ) {
			wp_mkdir_p( $backups_dir );
		}

		// Copy (not move) into the backups directory: the source may be outside the site's
		// filesystem tree (e.g. a mounted volume) and the caller may still want the original.
		$copied_paths = [];
		foreach ( $dataset['archives'] as $archive_path ) {
			$dest = rtrim( $backups_dir, '/\\' ) . '/' . basename( $archive_path );
			if ( ! file_exists( $dest ) && ! copy( $archive_path, $dest ) ) {
				\WP_CLI::warning( 'Failed to copy ' . $archive_path . ' into the backups directory.' );
				return;
			}
			$copied_paths[] = $dest;
		}
		$dataset['archives'] = $copied_paths;

		$task_manager    = new TaskManager();
		$existing_result = $task_manager->list_jobs( 1, 9999 );
		$existing        = is_array( $existing_result['jobs'] ?? null ) ? $existing_result['jobs'] : [];
		if ( $service->is_dataset_registered( $copied_paths, $existing ) ) {
			\WP_CLI::warning( 'Already registered.' );
			return;
		}

		$job_id = $service->register_dataset( $task_manager, $dataset );
		if ( '' === $job_id ) {
			\WP_CLI::warning( 'Failed to register backup.' );
			return;
		}

		\WP_CLI::success( 'Imported as job ' . $job_id . '.' );
	}

	/**
	 * Resolve the standard scan directories: the protected uploads folder and the backups
	 * folder. Same locations {@see \BackupRidge\Admin\BackupListAjaxHandler::resolve_scan_dirs()}
	 * scans for the Dashboard's "Discover local backups" button.
	 *
	 * @since 1.34.0
	 *
	 * @return array<int, string> Existing directories to scan (uploads first, then backups).
	 */
	private function resolve_scan_dirs(): array {
		$base_dir = function_exists( 'backupridge_get_default_local_backup_path' ) ? backupridge_get_default_local_backup_path() : '';
		if ( '' === $base_dir ) {
			return [];
		}

		$uploads_dir = rtrim( $base_dir, '/\\' ) . '/uploads';
		$backups_dir = function_exists( 'backupridge_get_backups_dir' ) ? backupridge_get_backups_dir() : ( rtrim( $base_dir, '/\\' ) . '/backups' );

		$dirs = [];
		if ( is_dir( $uploads_dir ) ) {
			$dirs[] = $uploads_dir;
		}
		if ( is_dir( $backups_dir ) ) {
			$dirs[] = $backups_dir;
		}

		return $dirs;
	}
}
