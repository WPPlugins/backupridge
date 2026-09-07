<?php
/**
 * Post-update loopback health check + automatic file rollback for interactive updates.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Restore\RestoreOrchestrator;
use BackupRidge\Utils\LockManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostUpdateHealthChecker
 *
 * First half of the self-healing epic (#1009): when an admin interactively updates a
 * plugin or theme (the pre-update snapshot from #781 already ran and produced a
 * `pre_update` job just before this), do a blocking loopback request to the site's
 * front end once WordPress's own upgrader finishes. If the site does not come back
 * healthy, roll the just-updated files back to that snapshot automatically -- the same
 * restore path a user gets from the Restore Points widget (#783), just triggered
 * without a click.
 *
 * Background auto-updates (`wp_doing_cron()` true) are out of scope here: there is no
 * synchronous request to loopback-check from, so that path is the crash sentinel's
 * job (#1011).
 *
 * @since 1.41.0
 */
class PostUpdateHealthChecker {

	/**
	 * Default loopback request timeout, seconds.
	 *
	 * @since 1.41.0
	 */
	private const DEFAULT_TIMEOUT_SECONDS = 10;

	/**
	 * Register the `upgrader_process_complete` hook. Called once from Plugin::init().
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'upgrader_process_complete', [ self::class, 'handle_upgrade_complete' ], 10, 2 );
	}

	/**
	 * `upgrader_process_complete` callback.
	 *
	 * @since 1.41.0
	 *
	 * @param \WP_Upgrader         $upgrader   The upgrader instance (unused; WordPress always passes it).
	 * @param array<string, mixed> $hook_extra Upgrade context: action/type/plugin(s)/theme(s).
	 * @return void
	 */
	public static function handle_upgrade_complete( $upgrader, array $hook_extra ): void {
		unset( $upgrader );

		if ( \wp_doing_cron() ) {
			return;
		}
		if ( ! isset( $hook_extra['action'] ) || 'update' !== $hook_extra['action'] ) {
			return;
		}

		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['self_healing_enabled'] ) || empty( $settings['self_healing_loopback_enabled'] ) ) {
			return;
		}

		$targets = self::extract_targets( $hook_extra );
		if ( empty( $targets ) ) {
			return;
		}

		$task_manager = new TaskManager();
		$job          = self::find_matching_job( $task_manager, $targets, 'interactive' );
		if ( null === $job ) {
			return;
		}

		$response = \wp_remote_get(
			self::build_healthcheck_url(),
			[
				'timeout'   => (int) \apply_filters( 'backupridge_post_update_healthcheck_timeout', self::DEFAULT_TIMEOUT_SECONDS ),
				'sslverify' => false,
			]
		);

		if ( self::is_response_healthy( $response ) ) {
			return;
		}

		self::rollback( $job, $task_manager );
	}

	/**
	 * Extract update targets (type + slug) from an `upgrader_process_complete`
	 * `$hook_extra` array. Mirrors the target shape {@see PreUpdateSnapshotManager}
	 * stamps on the job (plugin targets keyed by directory slug, matching the
	 * Plugins-screen `data-slug` the JS sends when requesting the snapshot).
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $hook_extra Upgrade context.
	 * @return array<int, array{type: string, slug: string}>
	 */
	public static function extract_targets( array $hook_extra ): array {
		$type    = (string) ( $hook_extra['type'] ?? '' );
		$targets = [];

		if ( 'plugin' === $type ) {
			$basenames = ! empty( $hook_extra['plugins'] ) && \is_array( $hook_extra['plugins'] )
				? $hook_extra['plugins']
				: ( ! empty( $hook_extra['plugin'] ) ? [ $hook_extra['plugin'] ] : [] );
			foreach ( $basenames as $basename ) {
				$slug = self::plugin_slug_from_basename( (string) $basename );
				if ( '' !== $slug ) {
					$targets[] = [ 'type' => 'plugin', 'slug' => $slug ];
				}
			}
		} elseif ( 'theme' === $type ) {
			$stylesheets = ! empty( $hook_extra['themes'] ) && \is_array( $hook_extra['themes'] )
				? $hook_extra['themes']
				: ( ! empty( $hook_extra['theme'] ) ? [ $hook_extra['theme'] ] : [] );
			foreach ( $stylesheets as $stylesheet ) {
				if ( '' !== (string) $stylesheet ) {
					$targets[] = [ 'type' => 'theme', 'slug' => (string) $stylesheet ];
				}
			}
		} elseif ( 'core' === $type ) {
			$targets[] = [ 'type' => 'core', 'slug' => 'wordpress' ];
		}

		return $targets;
	}

	/**
	 * Derive a plugin's directory slug from its basename ("akismet/akismet.php" ->
	 * "akismet"). Single-file plugins (no subdirectory) fall back to the filename
	 * without extension, matching how a plugin with no directory would be identified.
	 *
	 * Public: also used by {@see \BackupRidge\Core\CrashSentinel} (#1011) to map a
	 * fatal error's file path back to a plugin slug.
	 *
	 * @since 1.41.0
	 *
	 * @param string $basename Plugin basename.
	 * @return string
	 */
	public static function plugin_slug_from_basename( string $basename ): string {
		$dir = \dirname( $basename );
		if ( '.' !== $dir && '' !== $dir ) {
			return $dir;
		}
		return \basename( $basename, '.php' );
	}

	/**
	 * Terminal-success statuses: {@see find_matching_job()}'s default, and the health
	 * check / rollback path's precondition.
	 *
	 * @since 1.41.0
	 */
	private const COMPLETE_STATUSES = [ 'complete', 'complete_with_warnings' ];

	/**
	 * Non-terminal statuses: a job that hasn't finished (or failed/aborted) yet.
	 * {@see find_non_terminal_matching_job()}'s status filter (#1369).
	 *
	 * @since 1.44.2
	 */
	private const NON_TERMINAL_STATUSES = [ 'queued', 'pending', 'running' ];

	/**
	 * Find the most recent, complete `pre_update` job with the given initiator covering
	 * any of the given targets.
	 *
	 * @since 1.41.0
	 *
	 * @param TaskManager                                   $task_manager Task manager.
	 * @param array<int, array{type: string, slug: string}> $targets      Targets from extract_targets().
	 * @param string                                        $initiator    'interactive' or 'auto_update'.
	 * @return array<string, mixed>|null
	 */
	public static function find_matching_job( TaskManager $task_manager, array $targets, string $initiator = 'interactive' ): ?array {
		return self::find_job_matching( $task_manager, $targets, $initiator, self::COMPLETE_STATUSES );
	}

	/**
	 * Find the most recent, non-terminal (still `queued`/`pending`/`running`) `pre_update`
	 * job with the given initiator covering any of the given targets -- i.e. a snapshot
	 * the update it precedes has outrun (#1369).
	 *
	 * @since 1.44.2
	 *
	 * @param TaskManager                                   $task_manager Task manager.
	 * @param array<int, array{type: string, slug: string}> $targets      Targets from extract_targets().
	 * @param string                                        $initiator    'interactive' or 'auto_update'.
	 * @return array<string, mixed>|null
	 */
	public static function find_non_terminal_matching_job( TaskManager $task_manager, array $targets, string $initiator = 'interactive' ): ?array {
		return self::find_job_matching( $task_manager, $targets, $initiator, self::NON_TERMINAL_STATUSES );
	}

	/**
	 * Shared job-list scan behind {@see find_matching_job()} and
	 * {@see find_non_terminal_matching_job()}.
	 *
	 * @since 1.44.2
	 *
	 * @param TaskManager                                   $task_manager     Task manager.
	 * @param array<int, array{type: string, slug: string}> $targets          Targets to match.
	 * @param string                                        $initiator        'interactive' or 'auto_update'.
	 * @param array<int, string>                            $allowed_statuses Statuses a matching job may have.
	 * @return array<string, mixed>|null
	 */
	private static function find_job_matching( TaskManager $task_manager, array $targets, string $initiator, array $allowed_statuses ): ?array {
		$result = $task_manager->list_jobs( 1, 50 );
		foreach ( $result['jobs'] ?? [] as $job ) {
			if ( self::job_matches_targets( $job, $targets, $initiator, $allowed_statuses ) ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Whether a job is a `pre_update` snapshot in one of `$allowed_statuses`, with the
	 * given initiator, covering at least one of the given targets.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed>                          $job              Job record.
	 * @param array<int, array{type: string, slug: string}> $targets          Targets to match.
	 * @param string                                        $initiator        'interactive' or 'auto_update'.
	 * @param array<int, string>                            $allowed_statuses Statuses a matching job may have.
	 * @return bool
	 */
	public static function job_matches_targets( array $job, array $targets, string $initiator = 'interactive', array $allowed_statuses = self::COMPLETE_STATUSES ): bool {
		if ( 'pre_update' !== ( $job['type'] ?? '' ) ) {
			return false;
		}
		$status = $job['status'] ?? '';
		if ( ! \in_array( $status, $allowed_statuses, true ) ) {
			return false;
		}
		$metadata = is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		if ( ( $metadata['initiator'] ?? '' ) !== $initiator ) {
			return false;
		}
		$job_targets = is_array( $metadata['targets'] ?? null ) ? $metadata['targets'] : [];
		foreach ( $job_targets as $job_target ) {
			if ( ! is_array( $job_target ) ) {
				continue;
			}
			foreach ( $targets as $target ) {
				if ( ( $job_target['type'] ?? '' ) === $target['type'] && ( $job_target['slug'] ?? '' ) === $target['slug'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a wp_remote_get()-shaped result counts as "site is up".
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed>|\WP_Error $response wp_remote_get() return value.
	 * @return bool
	 */
	public static function is_response_healthy( $response ): bool {
		if ( \is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) \wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 400;
	}

	/**
	 * Build the front-end URL to loopback-check. Strips a non-80 port the way
	 * {@see \BackupRidge\Utils\ResumptionManager::get_loopback_base_url()} does for
	 * self-calls, since nothing inside a Docker/port-mapped container can reach the
	 * host's mapped port.
	 *
	 * @since 1.41.0
	 *
	 * @return string
	 */
	private static function build_healthcheck_url(): string {
		$home   = \home_url( '/' );
		$parsed = \wp_parse_url( $home );
		$scheme = $parsed['scheme'] ?? 'http';
		$host   = $parsed['host'] ?? 'localhost';
		$path   = $parsed['path'] ?? '/';
		$url    = ( ! empty( $parsed['port'] ) && 80 !== (int) $parsed['port'] )
			? $scheme . '://' . $host . $path
			: $home;
		return (string) \apply_filters( 'backupridge_post_update_healthcheck_url', $url );
	}

	/**
	 * Roll the job's file component(s) back, record the rescue, and notify.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $job          The matching pre_update job.
	 * @param TaskManager          $task_manager Task manager.
	 * @return void
	 */
	private static function rollback( array $job, TaskManager $task_manager ): void {
		$job_id            = (string) ( $job['id'] ?? '' );
		$backup_components = is_array( $job['backup_components'] ?? null ) ? $job['backup_components'] : [];
		$components        = array_values(
			array_filter(
				[ 'plugins', 'themes', 'wp_core' ],
				static function ( $component ) use ( $backup_components ) {
					return ! empty( $backup_components[ $component ] );
				}
			)
		);
		if ( '' === $job_id || empty( $components ) ) {
			return;
		}

		$backupridge_dir = \wp_upload_dir()['basedir'] . '/backupridge';
		\wp_mkdir_p( $backupridge_dir . '/logs' );
		$log_manager  = new LogManager( $backupridge_dir . '/logs' );
		$lock_manager = new LockManager( $backupridge_dir . '/locks' );
		$engine       = RestoreOrchestrator::build_restore_engine( $task_manager, $lock_manager, $log_manager, new SettingsManager() );
		RestoreOrchestrator::start_restore( $engine, $job_id, $components, [ 'source' => 'local' ] );

		$metadata = is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		$targets  = is_array( $metadata['targets'] ?? null ) ? $metadata['targets'] : [];
		$target   = $targets[0] ?? [];

		$rescue_record = RescueRecordStore::record(
			[
				'job_id'       => $job_id,
				'mechanism'    => 'loopback',
				'target'       => $target,
				'action_taken' => 'files_restored',
			]
		);

		$log_manager->log( $job_id, 'warning', \__( 'Auto-rollback: the site did not respond after this update, so BackupRidge restored the pre-update files automatically.', 'backupridge' ) );

		\do_action(
			'backupridge_send_webhook',
			array_merge(
				$job,
				[
					'status'       => 'site_rescued',
					'mechanism'    => $rescue_record['mechanism'],
					'action_taken' => $rescue_record['action_taken'],
					'target'       => $rescue_record['target'],
				]
			),
			'site_rescued'
		);

		RescueEmailNotifier::send( $rescue_record, ( new SettingsManager() )->get_all() );
	}
}
