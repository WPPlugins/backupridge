<?php
/**
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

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
}
