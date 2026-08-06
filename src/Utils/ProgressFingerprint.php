<?php
/**
 * Progress fingerprint helper for backup checkpoints.
 *
 * Builds a deterministic string from checkpoint data so monitors can detect
 * progress even when updated_at does not change (e.g. long-running phase).
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Progress fingerprint utility.
 *
 * Used by the stale-job monitor and watchdog to decide "did we make progress?"
 * by comparing checkpoint state (phase, archive part, component completion, batch).
 *
 * @since 1.0.0
 */
class ProgressFingerprint {

	/**
	 * Build a deterministic fingerprint from job checkpoints and upload state.
	 *
	 * Includes keys that indicate forward progress: current_phase, archive_part_*,
	 * db_* (started, complete, table offsets), files_*_complete, files_*_batch, files_*_offset.
	 * Also includes the total byte offset across all in-progress chunked uploads so that
	 * upload-phase progress is visible to the watchdog and stale-job monitor (issue #234).
	 * Any change in these yields a different string.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return string Fingerprint string; empty if no checkpoints or not an array.
	 */
	public static function get( string $job_id ): string {
		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( ! \is_array( $checkpoints ) ) {
			return '';
		}
		$base = self::from_checkpoints( $checkpoints );

		// Incorporate upload-phase byte progress so a hung chunked upload registers as stale.
		$upload_offset = self::get_upload_offset( $job_id );
		if ( $upload_offset > 0 ) {
			return $base . '|upload_offset=' . $upload_offset;
		}
		return $base;
	}

	/**
	 * Sum all chunk offsets from the upload state for a job.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return int Total bytes uploaded across all in-progress multipart uploads.
	 */
	public static function get_upload_offset( string $job_id ): int {
		$total = self::sum_offsets( \get_option( \BackupRidge\Storage\UploadState::option_name( $job_id ), [] ) );

		// A parallel run (#272) keeps each destination's offsets in its own option, so a job whose
		// workers are uploading would otherwise look completely idle to the watchdog.
		foreach ( self::job_destinations( $job_id ) as $destination ) {
			$total += self::sum_offsets( \get_option( \BackupRidge\Storage\UploadState::option_name( $job_id, $destination ), [] ) );
		}

		return $total;
	}

	/**
	 * Sum the byte offsets recorded in one upload-state array.
	 *
	 * @since 1.33.0
	 *
	 * @param mixed $state Upload state as read from an option.
	 * @return int Total bytes.
	 */
	private static function sum_offsets( $state ): int {
		if ( ! \is_array( $state ) ) {
			return 0;
		}

		$total = 0;
		foreach ( $state as $key => $entry ) {
			if ( ! \is_string( $key ) || ! \str_starts_with( $key, 'upload_' ) ) {
				continue;
			}
			if ( \is_array( $entry ) && isset( $entry['offset'] ) && \is_numeric( $entry['offset'] ) ) {
				$total += (int) $entry['offset'];
			}
		}

		return $total;
	}

	/**
	 * Destinations configured for a job, read straight from its record.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id Job ID.
	 * @return string[] Destination IDs.
	 */
	private static function job_destinations( string $job_id ): array {
		$job = \get_option( 'backupridge_job_' . $job_id, [] );
		if ( ! \is_array( $job ) || ! \is_array( $job['remote_destinations'] ?? null ) ) {
			return [];
		}

		return \array_values( \array_filter( $job['remote_destinations'], 'is_string' ) );
	}

	/**
	 * Build a deterministic fingerprint from a checkpoints array.
	 *
	 * Used by get() and by tests. Includes progress-indicating keys only.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $checkpoints Checkpoint data (e.g. from backupridge_checkpoints_{job_id}).
	 * @return string Fingerprint string; empty if no progress keys.
	 */
	public static function from_checkpoints( array $checkpoints ): string {
		$relevant = [];
		foreach ( $checkpoints as $key => $value ) {
			if ( ! \is_string( $key ) ) {
				continue;
			}
			// Progress-indicating keys: phase, archive part, db state, files component/batch/offset.
			if ( 'current_phase' === $key
				|| \str_starts_with( $key, 'archive_part_' )
				|| \str_starts_with( $key, 'db_' )
				|| \str_starts_with( $key, 'files_' ) ) {
				if ( \is_scalar( $value ) ) {
					$relevant[ $key ] = $value;
				} elseif ( \is_array( $value ) ) {
					$relevant[ $key ] = (string) \json_encode( $value, \JSON_UNESCAPED_SLASHES );
				} else {
					$relevant[ $key ] = (string) $value;
				}
			}
		}

		\ksort( $relevant );
		$parts = [];
		foreach ( $relevant as $k => $v ) {
			$parts[] = $k . '=' . $v;
		}
		return \implode( '|', $parts );
	}
}
