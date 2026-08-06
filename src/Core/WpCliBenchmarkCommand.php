<?php
/**
 * WP-CLI benchmark commands (testing/tooling only).
 *
 * Orchestration primitives used by the extreme-site benchmark harness (plugin#524 /
 * docker-dev#80, epic #516): start a job identical to a real backup, then let an
 * external loop (bin/benchmark-extreme.sh, driven from docker-dev's `make bench-extreme`)
 * drive continuation ticks via `wp cron event run --due-now`, polling status between
 * ticks with `benchmark-status`. Kept intentionally thin: all the interesting state
 * (phase, resumption count, files/bytes processed) already lives in the job and status
 * shell driver never needs a JSON parser.
 *
 * Also drives the #667 part-size-vs-wall-clock sweep (docker-dev's
 * `make part-size-sweep`): --archive-max-size-mb on benchmark-start is the sweep
 * variable, and benchmark-status's close_sample_count/close_seconds_per_mb fields are
 * ArchiveOperationEstimator's learned rate read straight from the source of truth.
 *
 * @package BackupRidge
 * @since 1.29.3
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI benchmark commands.
 */
class WpCliBenchmarkCommand {

	/**
	 * Register WP-CLI commands.
	 *
	 * @since 1.29.3
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command( 'backupridge benchmark-start', [ new self(), 'start' ] );
		\WP_CLI::add_command( 'backupridge benchmark-status', [ new self(), 'status' ] );
	}

	/**
	 * Start a benchmark backup job (same code path as a real manual backup) and print
	 * its job ID on its own line as `job_id=<id>` for the shell driver to capture.
	 *
	 * @since 1.29.3
	 *
	 * @param array<int, string>   $args Positional args (unused).
	 * @param array<string, mixed> $assoc_args Assoc args: --components (comma list; default
	 *                                          "database,uploads"), --destination (default "local"),
	 *                                          --archive-max-size-mb (optional; sets
	 *                                          archive_max_size_mb in backupridge_settings
	 *                                          before starting -- the sweep variable for the
	 *                                          #667 part-size-vs-wall-clock harness),
	 *                                          --pin-part-size (optional flag; sets
	 *                                          archive_part_size_pinned so the job bypasses
	 *                                          every derived part-size objective and actually
	 *                                          runs at the configured size -- required for a
	 *                                          valid #692 sweep, see FileBackup::$part_size_pinned).
	 * @return void
	 */
	public function start( array $args, array $assoc_args ): void {
		$components_raw  = isset( $assoc_args['components'] ) ? (string) $assoc_args['components'] : 'database,uploads';
		$components_list = array_filter( array_map( 'trim', explode( ',', $components_raw ) ) );

		$known             = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
		$backup_components = [];
		foreach ( $known as $key ) {
			$backup_components[ $key ] = in_array( $key, $components_list, true );
		}

		$destination = isset( $assoc_args['destination'] ) ? (string) $assoc_args['destination'] : 'local';

		$settings = get_option( 'backupridge_settings', [] );
		$settings = is_array( $settings ) ? $settings : [];
		if ( isset( $assoc_args['archive-max-size-mb'] ) ) {
			$settings['archive_max_size_mb'] = (int) $assoc_args['archive-max-size-mb'];
		}
		// Written on EVERY invocation, not just when a flag is present (#698): the
		// original flag-gated write let a flagless benchmark-start inherit the pin a
		// previous pinned sweep run left in settings, silently running "default
		// settings" benchmarks pinned (observed: the #692 exit-criterion-3 run built
		// ~90 MB parts on a measured-slow profile that should have floor-collapsed).
		// See FileBackup::$part_size_pinned for what pinning bypasses.
		$settings['archive_part_size_pinned'] = isset( $assoc_args['pin-part-size'] );
		update_option( 'backupridge_settings', $settings, false );

		$data = [
			'type'                => 'manual',
			'backup_components'   => $backup_components,
			'remote_destinations' => [ $destination ],
			'note'                => 'benchmark-extreme (plugin#524 / docker-dev#80)',
		];

		$queue = Plugin::get_job_queue_manager();
		$job   = null;

		if ( $queue instanceof JobQueueManager ) {
			$result = $queue->request_backup( $data, [ 'start_async' => true ] );
			$job    = $result['job'] ?? null;
		}

		if ( ! is_array( $job ) || ! isset( $job['id'] ) ) {
			$task_manager = new TaskManager();
			$job          = $task_manager->create_job( $data );
			$scheduler    = Plugin::get_scheduler();
			if ( $scheduler ) {
				$scheduler->schedule_monitor( $job['id'] );
				$scheduler->start_backup_async( $job['id'] );
			}
		}

		// A fresh, WP-CLI-only install (activated and driven entirely via `wp`, never
		// through an admin page load) never schedules the watchdog: it's only armed by
		// Scheduler::health_check(), reached via the twice-daily backupridge_health_check
		// cron tick or an admin_init visit -- neither of which a pure CLI benchmark run
		// (or a real fully-headless/automation-only site) ever triggers. Without it, a
		// job killed mid-slice (kill-window watchdog, docker-dev#80) has nothing to
		// notice the stall and re-trigger resumption, so it would sit stuck forever
		// instead of demonstrating the recovery epic #516 depends on. Calling it once
		// here is a safe, idempotent no-op on a site where it's already scheduled.
		$scheduler = Plugin::get_scheduler();
		if ( $scheduler ) {
			$scheduler->health_check();
		}

		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::log( 'job_id=' . $job['id'] );
		}
	}

	/**
	 * Print the current job + status state as flat `key=value` lines (one per line, no
	 * quoting/escaping needed since all values are plugin-controlled scalars) so a shell
	 * driver can parse it with a plain `while IFS='=' read` loop.
	 *
	 * @since 1.29.3
	 *
	 * @param array<int, string>   $args Positional args: [0] job_id.
	 * @param array<string, mixed> $assoc_args Assoc args (unused).
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$job_id = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $job_id ) {
			if ( class_exists( '\WP_CLI' ) ) {
				\WP_CLI::error( 'Usage: wp backupridge benchmark-status <job_id>' );
			}
			return;
		}

		$task_manager = new TaskManager();
		$job          = $task_manager->get_job( $job_id );
		$status       = \get_option( 'backupridge_status_' . $job_id, [] );
		$status       = is_array( $status ) ? $status : [];

		$fields = [
			'job_id'                => $job_id,
			'found'                 => is_array( $job ) ? '1' : '0',
			'status'                => is_array( $job ) ? (string) ( $job['status'] ?? '' ) : '',
			'current_phase'         => is_array( $job ) ? (string) ( $job['current_phase'] ?? '' ) : '',
			'resumption_count'      => is_array( $job ) ? (string) ( (int) ( $job['resumption_count'] ?? 0 ) ) : '0',
			'created_at'            => is_array( $job ) ? (string) ( (int) ( $job['created_at'] ?? 0 ) ) : '0',
			'updated_at'            => is_array( $job ) ? (string) ( (int) ( $job['updated_at'] ?? 0 ) ) : '0',
			'backup_name_stem'      => is_array( $job ) ? (string) ( $job['backup_name_stem'] ?? '' ) : '',
			'phase'                 => (string) ( $status['phase'] ?? '' ),
			'items_processed'       => (string) ( (int) ( $status['items_processed'] ?? 0 ) ),
			'items_total'           => (string) ( (int) ( $status['items_total'] ?? 0 ) ),
			'bytes_processed'       => (string) ( (int) ( $status['bytes_processed'] ?? 0 ) ),
			'bytes_total'           => (string) ( (int) ( $status['bytes_total'] ?? 0 ) ),
			// Estimator state (#665's sample count, #667's sweep harness): the mean
			// close throughput and how many real samples it rests on, straight from
			// the source of truth rather than reconstructed by scraping log lines.
			'close_sample_count'    => (string) \BackupRidge\Utils\ArchiveOperationEstimator::get_close_sample_count(),
			'close_seconds_per_mb'  => (string) \BackupRidge\Utils\ArchiveOperationEstimator::get_close_seconds_per_mb(),
		];

		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		foreach ( $fields as $key => $value ) {
			\WP_CLI::log( $key . '=' . $value );
		}
	}
}
