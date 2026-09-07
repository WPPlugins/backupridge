<?php
/**
 * Flags a pre-update snapshot that a live update outran (#1369).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class PreUpdateSnapshotStampingGuard
 *
 * Always-on companion to {@see PostUpdateHealthChecker}: when `upgrader_process_complete`
 * fires for a plugin/theme/core update, checks whether the matching `pre_update` snapshot
 * (started by #781's interceptor) is still non-terminal -- i.e. the update proceeded while
 * the restore point was still archiving, typically via one of the JS interceptor's
 * fail-open fallback paths (poll cap, repeated status-poll errors, missing mainNonce,
 * double-click). When it is, the job is stamped `update_metadata.update_proceeded_before_complete`
 * so the Restore Points widget can warn that the snapshot may contain post-update files.
 *
 * Deliberately unconditional and independent of {@see PostUpdateHealthChecker}'s own
 * hook on the same action: unlike that class's loopback health check, this flag needs to
 * be accurate regardless of whether self-healing is enabled.
 *
 * @since 1.44.2
 */
class PreUpdateSnapshotStampingGuard {

	/**
	 * Register the `upgrader_process_complete` hook. Called once from Plugin::init().
	 *
	 * @since 1.44.2
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'upgrader_process_complete', [ self::class, 'handle_upgrade_complete' ], 10, 2 );
	}

	/**
	 * `upgrader_process_complete` callback.
	 *
	 * @since 1.44.2
	 *
	 * @param \WP_Upgrader         $upgrader   The upgrader instance (unused; WordPress always passes it).
	 * @param array<string, mixed> $hook_extra Upgrade context: action/type/plugin(s)/theme(s).
	 * @return void
	 */
	public static function handle_upgrade_complete( $upgrader, array $hook_extra ): void {
		unset( $upgrader );

		if ( ! isset( $hook_extra['action'] ) || 'update' !== $hook_extra['action'] ) {
			return;
		}

		$targets = PostUpdateHealthChecker::extract_targets( $hook_extra );
		if ( empty( $targets ) ) {
			return;
		}

		$initiator    = \wp_doing_cron() ? 'auto_update' : 'interactive';
		$task_manager = new TaskManager();
		$job          = PostUpdateHealthChecker::find_non_terminal_matching_job( $task_manager, $targets, $initiator );
		if ( null === $job ) {
			return;
		}

		self::stamp_job( $task_manager, $job );
	}

	/**
	 * Merge the `update_proceeded_before_complete` flag into a job's `update_metadata`
	 * without clobbering the `initiator`/`targets` already stored there.
	 *
	 * @since 1.44.2
	 *
	 * @param TaskManager          $task_manager Task manager.
	 * @param array<string, mixed> $job          The non-terminal `pre_update` job.
	 * @return void
	 */
	private static function stamp_job( TaskManager $task_manager, array $job ): void {
		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id ) {
			return;
		}

		$metadata = is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		if ( ! empty( $metadata['update_proceeded_before_complete'] ) ) {
			return;
		}

		$metadata['update_proceeded_before_complete'] = true;
		$task_manager->update_job( $job_id, [ 'update_metadata' => $metadata ] );
	}
}
