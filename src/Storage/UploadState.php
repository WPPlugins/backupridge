<?php
/**
 * Upload state option naming and cleanup.
 *
 * The upload phase persists its resumption checkpoints (per-archive multipart offsets,
 * per-destination completed/failed markers) in a per-job option. When destinations upload
 * sequentially there is a single writer, so one option per job is enough.
 *
 * Parallel destination uploads (#272) run one worker process per destination, each doing its
 * own read-modify-write of that option. A shared option would lose updates: worker A reads the
 * array, worker B writes its checkpoint, worker A writes back the stale array and B's multipart
 * upload_id/offset is gone (re-upload on resume, orphaned multipart parts on S3/R2). Each
 * parallel worker therefore gets its own *scoped* option and never touches another's.
 *
 * @package BackupRidge
 * @since   1.33.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Utils\OptionPersistence;

defined( 'ABSPATH' ) || exit;

/**
 * Class UploadState
 *
 * Static helpers for naming and clearing the per-job (and per-destination) upload-state options.
 *
 * @since 1.33.0
 */
final class UploadState {

	/**
	 * Option name prefix for upload state.
	 *
	 * @since 1.33.0
	 */
	public const OPTION_PREFIX = 'backupridge_upload_state_';

	/**
	 * Separator between the job id and the destination scope in a scoped option name.
	 *
	 * Two underscores so a scoped name can never collide with an unscoped one for a different
	 * job id (job ids never contain '__').
	 *
	 * @since 1.33.0
	 */
	public const SCOPE_SEPARATOR = '__';

	/**
	 * Build the upload-state option name for a job, optionally scoped to one destination.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $scope  Optional. Destination/provider ID for a parallel worker. Empty = the
	 *                       shared (sequential) option.
	 * @return string Option name.
	 */
	public static function option_name( string $job_id, string $scope = '' ): string {
		if ( '' === $scope ) {
			return self::OPTION_PREFIX . $job_id;
		}

		return self::OPTION_PREFIX . $job_id . self::SCOPE_SEPARATOR . $scope;
	}

	/**
	 * Read the upload state for a job/scope.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $scope  Optional. Destination scope.
	 * @return array<string, mixed> Upload state (empty when unset).
	 */
	public static function read( string $job_id, string $scope = '' ): array {
		$state = \get_option( self::option_name( $job_id, $scope ), [] );

		return \is_array( $state ) ? $state : [];
	}

	/**
	 * Read the upload state for a job/scope, bypassing the request-local object cache.
	 *
	 * For readers polling state that a *different* process is writing — the parallel upload
	 * coordinator watching its workers' scoped checkpoints. A plain read() pins whatever this
	 * process saw first (even "not set") for its whole lifetime on sites without a persistent
	 * object cache, leaving the poller blind to real progress (#686).
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $scope  Optional. Destination scope.
	 * @return array<string, mixed> Upload state (empty when unset).
	 */
	public static function read_fresh( string $job_id, string $scope = '' ): array {
		$state = OptionPersistence::read_fresh( self::option_name( $job_id, $scope ), [] );

		return \is_array( $state ) ? $state : [];
	}

	/**
	 * Delete every upload-state option belonging to a job.
	 *
	 * Callers that clean up after a job (job deletion, abandoned-upload reaping) must remove the
	 * scoped worker options too, otherwise a parallel run leaves one orphaned option per
	 * destination behind in wp_options forever.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Optional. Destination IDs whose scoped state should be removed.
	 * @return void
	 */
	public static function delete_for_job( string $job_id, array $destinations = [] ): void {
		\delete_option( self::option_name( $job_id ) );

		foreach ( $destinations as $destination ) {
			if ( ! \is_string( $destination ) || '' === $destination ) {
				continue;
			}
			\delete_option( self::option_name( $job_id, $destination ) );
		}
	}

	/**
	 * Merge the shared and scoped upload states for a job into one array.
	 *
	 * Used by progress/fingerprint code that asks "did any upload make progress since last
	 * time?" — with parallel destinations the answer lives across several options.
	 *
	 * @since 1.33.0
	 *
	 * @param string   $job_id       Job ID.
	 * @param string[] $destinations Destination IDs to include.
	 * @return array<string, mixed> Merged state, scoped keys prefixed with "<destination>|".
	 */
	public static function read_merged( string $job_id, array $destinations = [] ): array {
		$merged = self::read( $job_id );

		foreach ( $destinations as $destination ) {
			if ( ! \is_string( $destination ) || '' === $destination ) {
				continue;
			}
			foreach ( self::read( $job_id, $destination ) as $key => $value ) {
				$merged[ $destination . '|' . $key ] = $value;
			}
		}

		return $merged;
	}
}
