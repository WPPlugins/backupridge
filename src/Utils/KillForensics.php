<?php
/**
 * Kill forensics: per-slice breadcrumbs the watchdog can read back after a silent kill
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Stamps a cheap "last known state" breadcrumb onto an existing checkpoint write, and
 * classifies a silently-killed slice from it (#1219).
 *
 * A silent kill (SIGKILL, no PHP-level fatal for ShutdownHandler to classify) has two
 * very different sources on shared hosting: time/load-based process killing (LiteSpeed
 * external-app killer, LVE CPU/EP enforcement) versus kernel/LVE memory enforcement
 * (PMEM), which bypasses PHP's own memory_limit accounting entirely. The two call for
 * opposite remedies -- shorter slices for the first, smaller parts/buffers for the
 * second -- so treating every silent kill as time-based risks a memory-constrained
 * host's learned kill window converging on an absurdly short ceiling that never fixes
 * the real problem.
 *
 * The breadcrumb is written by piggybacking on checkpoint writes that already happen at
 * existing hand-off moments (FileBackup::persist_checkpoints(), PhpExportHandler's
 * save_and_resume()/save_and_abort()) -- no new hot-path writes. Classification then
 * compares the slice's own peak memory against its own memory_limit at the moment it was
 * recorded, per the field calibration in #1219: a host can show PMEM faults in hours with
 * no backup running at all, so "host has PMEM faults" is not evidence about this slice --
 * only this slice's own peak-vs-limit ratio is.
 *
 * @since 1.43.0
 */
class KillForensics {

	/**
	 * Minimum ratio of peak memory to memory_limit at which a killed slice is
	 * classified memory-suspect rather than time-suspect.
	 *
	 * @var float
	 */
	private const MEMORY_SUSPECT_RATIO = 0.85;

	/**
	 * Stamp elapsed time, peak memory, the memory limit in effect, and a short activity
	 * description onto a checkpoints array, ready to be persisted by the caller.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $checkpoints     Checkpoint data to stamp (by value).
	 * @param float                $elapsed_seconds Seconds elapsed in the current slice.
	 * @param string               $activity        Short human-readable description of what was happening.
	 * @param MemoryManager|null   $memory          Optional. Defaults to a new instance (stateless).
	 * @return array<string, mixed> The checkpoints array with breadcrumb fields set.
	 */
	public static function stamp( array $checkpoints, float $elapsed_seconds, string $activity, ?MemoryManager $memory = null ): array {
		$memory = $memory ?? new MemoryManager();

		$peak = $memory->get_peak_rss_bytes();
		if ( null === $peak ) {
			// Non-Linux or /proc unreadable: fall back to PHP's own accounting, which
			// cannot see C-extension buffers (e.g. ZipArchive) but is always available.
			$peak = memory_get_peak_usage( true );
		}

		$checkpoints['last_checkpoint_elapsed_seconds']    = $elapsed_seconds;
		$checkpoints['last_checkpoint_peak_memory_bytes']  = $peak;
		$checkpoints['last_checkpoint_memory_limit_bytes'] = $memory->get_memory_limit_bytes();
		$checkpoints['last_checkpoint_activity']           = $activity;

		return $checkpoints;
	}

	/**
	 * Classify a killed slice from its last recorded breadcrumb.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $checkpoints Checkpoint data (e.g. from `backupridge_checkpoints_<job_id>`).
	 * @return array<string, mixed> {
	 *     @type bool   $available      False when no breadcrumb was recorded (nothing else is set).
	 *     @type string $classification 'memory-suspect' or 'time-suspect'.
	 *     @type float  $elapsed        Seconds elapsed at the last checkpoint.
	 *     @type int    $peak_bytes     Peak memory at the last checkpoint, in bytes.
	 *     @type int    $limit_bytes    Memory limit in effect at the last checkpoint, in bytes (-1 = unlimited).
	 *     @type string $activity       Short description of what was happening.
	 * }
	 */
	public static function classify( array $checkpoints ): array {
		$activity = $checkpoints['last_checkpoint_activity'] ?? null;
		if ( ! \is_string( $activity ) || '' === $activity ) {
			return [ 'available' => false ];
		}

		$peak  = (int) ( $checkpoints['last_checkpoint_peak_memory_bytes'] ?? 0 );
		$limit = (int) ( $checkpoints['last_checkpoint_memory_limit_bytes'] ?? -1 );

		$classification = ( $limit > 0 && $peak > 0 && ( $peak / $limit ) >= self::MEMORY_SUSPECT_RATIO )
			? 'memory-suspect'
			: 'time-suspect';

		return [
			'available'      => true,
			'classification' => $classification,
			'elapsed'        => (float) ( $checkpoints['last_checkpoint_elapsed_seconds'] ?? 0.0 ),
			'peak_bytes'     => $peak,
			'limit_bytes'    => $limit,
			'activity'       => $activity,
		];
	}

	/**
	 * Render a classification (from classify()) as a human-readable sentence fragment,
	 * suitable for appending to a watchdog log line. Empty string when unavailable.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $classification Result of classify().
	 * @return string
	 */
	public static function describe( array $classification ): string {
		if ( empty( $classification['available'] ) ) {
			return '';
		}

		$memory_suspect = 'memory-suspect' === ( $classification['classification'] ?? '' );
		$hint           = $memory_suspect
			? \__( 'memory kill likely', 'backupridge' )
			: \__( 'memory kill unlikely; consistent with host runtime limits', 'backupridge' );

		$limit_bytes = (int) ( $classification['limit_bytes'] ?? -1 );
		$limit_str   = $limit_bytes > 0 ? \size_format( $limit_bytes ) : \__( 'an unknown limit', 'backupridge' );

		return ' ' . \sprintf(
			/* translators: 1: elapsed seconds at last checkpoint, 2: peak memory (human-readable), 3: memory limit (human-readable), 4: last known activity, 5: classification hint. */
			\__( 'Last checkpoint %1$ds elapsed, peak memory %2$s of %3$s, during %4$s. %5$s.', 'backupridge' ),
			(int) round( (float) ( $classification['elapsed'] ?? 0.0 ) ),
			\size_format( (int) ( $classification['peak_bytes'] ?? 0 ) ),
			$limit_str,
			(string) ( $classification['activity'] ?? '' ),
			$hint
		);
	}

	/**
	 * Best-effort "what was happening" label for the files phase, derived from
	 * checkpoint keys already written for other purposes -- no new state.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $checkpoints    Checkpoint data.
	 * @param string               $archive_part_key Checkpoint key holding the current archive part number.
	 * @return string
	 */
	public static function describe_archive_activity( array $checkpoints, string $archive_part_key ): string {
		if ( isset( $checkpoints[ $archive_part_key ] ) && \is_numeric( $checkpoints[ $archive_part_key ] ) ) {
			return \sprintf(
				/* translators: %d: archive part number. */
				\__( 'archive part %d', 'backupridge' ),
				(int) $checkpoints[ $archive_part_key ]
			);
		}
		return \__( 'file backup', 'backupridge' );
	}

	/**
	 * Best-effort "what was happening" label for the database phase, derived from
	 * checkpoint keys already written for other purposes -- no new state.
	 *
	 * @since 1.43.0
	 *
	 * @param array<string, mixed> $checkpoints Checkpoint data.
	 * @return string
	 */
	public static function describe_db_activity( array $checkpoints ): string {
		foreach ( $checkpoints as $key => $value ) {
			if ( \is_string( $key ) && 0 === \strpos( $key, 'db_table_' ) && \is_array( $value ) && empty( $value['completed'] ) ) {
				return \sprintf(
					/* translators: %s: database table name. */
					\__( 'database export, table %s', 'backupridge' ),
					\substr( $key, \strlen( 'db_table_' ) )
				);
			}
		}
		return \__( 'database export', 'backupridge' );
	}
}
