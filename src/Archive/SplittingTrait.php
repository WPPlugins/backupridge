<?php
/**
 * Splitting trait for archive handlers
 *
 * Provides archive splitting functionality via close-then-check. Splitting is
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Trait for archive splitting functionality
 *
 *
 * @since 1.0.0
 */
trait SplittingTrait {

	/**
	 * Base archive path
	 *
	 * @var string
	 */
	protected string $base_path = '';

	/**
	 * Maximum size in bytes before splitting (compressed)
	 *
	 * @var int
	 */
	protected int $max_size = 0;

	/**
	 * Current part number (1-based)
	 *
	 * @var int
	 */
	protected int $part_number = 1;

	/**
	 * Compressed size (bytes) of the current part at the previous end_batch check,
	 * or -1 when there is no prior measurement (fresh handler, immediately after a
	 * split, or right after reopening for resumption). Used to estimate how much a
	 * single batch adds so a part can be split *before* it overshoots max_size,
	 * instead of after (#259).
	 *
	 * @var int
	 */
	protected int $size_at_last_check = -1;

	/**
	 * Tighten (or relax) the part-size ceiling for the current slice (#518).
	 *
	 * @param int $max_size_bytes New part-size ceiling in bytes (0 = unlimited).
	 * @return void
	 */
	public function set_max_size( int $max_size_bytes ): void {
		$this->max_size = max( 0, $max_size_bytes );
	}

	/**
	 * End-of-batch: close, check compressed size, reopen or open new part
	 *
	 * Implements close-then-check splitting. ZipArchive and PclZip buffer until
	 * close(), so we must close to get accurate filesize() before deciding to split.
	 *
	 * @return void
	 */
	public function end_batch(): void {
		$this->close_current_part();

		$part_path   = $this->get_part_path_for_size_check( $this->part_number );
		$actual_size = ( file_exists( $part_path ) ) ? (int) filesize( $part_path ) : 0;

		if ( $this->should_split_part( $actual_size ) ) {
			// The part just closed will never be reopened -- the next write goes to a new
			// part number, never back to this one (#1095). This is the only branch of
			// end_batch() where that is true: close_current_part() alone (the else branch
			// below) is routinely followed by reopen_current_part_for_append() for the very
			// same part, so it must not be mistaken for "this part is finished".
			do_action( 'backupridge_archive_part_finished', $part_path, $this->part_number, $actual_size, $this->count_entries( $part_path ) );
			++$this->part_number;
			$this->open_new_part();
			$this->size_at_last_check = -1; // New part has no prior measurement.
		} else {
			$this->reopen_current_part_for_append();
			$this->size_at_last_check = $actual_size;
		}
	}

	/**
	 * Force rotation to a new part regardless of the size-based split decision.
	 *
	 * Closes the current part once and opens part N+1 — the #545 escape hatch for a
	 * part whose estimated close no longer fits even a fresh slice's usable budget,
	 * where end_batch()'s size check would keep reopening it for append. The
	 * predictive-split baseline is reset exactly as after a size-based split.
	 *
	 * @return void
	 */
	public function rotate_part(): void {
		$this->close_current_part();
		// Same reasoning as end_batch()'s split branch (#1095): this part is never reopened.
		$part_path   = $this->get_part_path_for_size_check( $this->part_number );
		$actual_size = ( file_exists( $part_path ) ) ? (int) filesize( $part_path ) : 0;
		do_action( 'backupridge_archive_part_finished', $part_path, $this->part_number, $actual_size, $this->count_entries( $part_path ) );
		++$this->part_number;
		$this->open_new_part();
		$this->size_at_last_check = -1;
	}

	/**
	 * Resume onto a brand-new part, leaving the completed part untouched (#724).
	 *
	 * Restores only the state the part paths resolve from — the base path and the
	 * next part number — and opens part N+1. The completed part is never opened,
	 * so this costs the same regardless of how large it is; see the interface
	 * docblock for why that matters on formats whose reopen is O(part size). The
	 * predictive-split baseline is reset exactly as after a size-based split.
	 *
	 * @param string $base_path             Base archive path (same as passed to open() for part 1).
	 * @param int    $completed_part_number Part number (1-based) already finished on disk.
	 * @return void
	 */
	public function resume_with_new_part( string $base_path, int $completed_part_number ): void {
		$this->base_path   = $base_path;
		$this->part_number = max( 1, $completed_part_number ) + 1;
		$this->open_new_part();
		$this->size_at_last_check = -1;
	}

	/**
	 * Decide whether the current part should be closed and a new part started.
	 *
	 * ZipArchive/PclZip only expose an accurate size at close(), so size can be
	 * checked only at batch boundaries. A fixed threshold therefore lets a part
	 * overshoot max_size by up to a whole batch (observed: 528 MB parts against a
	 * 500 MB max). This splits predictively: once a prior batch size is known, it
	 * rolls to a new part as soon as adding another similarly sized batch would push
	 * the part past max_size — bounding overshoot to the variance between consecutive
	 * batches rather than a full batch. A hard 95% ceiling still forces a split (#259).
	 *
	 * @param int $actual_size Current compressed size of the part on disk (bytes).
	 * @return bool True to split to a new part; false to keep appending.
	 */
	protected function should_split_part( int $actual_size ): bool {
		if ( $this->max_size <= 0 ) {
			return false;
		}

		// Hard ceiling: never let a part get within 5% of max without splitting.
		if ( $actual_size >= (int) ( $this->max_size * 0.95 ) ) {
			return true;
		}

		// Predictive split: once a previous batch on this part has been measured,
		// roll to a new part as soon as adding another similarly sized batch would
		// push the part past max_size. Because growth (actual - baseline) is never
		// negative, this only fires as the part fills, never prematurely.
		if ( $this->size_at_last_check >= 0 ) {
			$batch_growth = max( 0, $actual_size - $this->size_at_last_check );
			if ( $actual_size + $batch_growth >= $this->max_size ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the file path for size check (after close)
	 *
	 * Default: same as get_part_path. Override in a handler whose on-disk part path
	 * differs from the path it writes to.
	 *
	 * @param int $part Part number (1-based).
	 * @return string File path.
	 */
	protected function get_part_path_for_size_check( int $part ): string {
		return $this->get_part_path( $part );
	}

	/**
	 * Get the file path for a specific part number
	 *
	 * @param int $part Part number (1-based).
	 * @return string File path.
	 */
	protected function get_part_path( int $part ): string {
		if ( 1 === $part ) {
			return $this->base_path;
		}

		$info = pathinfo( $this->base_path );
		$ext  = array_key_exists( 'extension', $info ) && '' !== (string) $info['extension'] ? '.' . $info['extension'] : '';
		return $info['dirname'] . '/' . $info['filename'] . '.part' . $part . $ext;
	}

	/**
	 * Get the number of archive parts
	 *
	 * @return int Number of parts.
	 */
	public function get_part_count(): int {
		return $this->part_number;
	}

	/**
	 * Size on disk of the current part (same path logic as end_batch split check).
	 *
	 * @return int Size in bytes; 0 if the file is missing.
	 */
	public function get_current_part_disk_size(): int {
		$part_path = $this->get_part_path_for_size_check( $this->part_number );

		return ( file_exists( $part_path ) ) ? (int) filesize( $part_path ) : 0;
	}

	/**
	 * Get paths to all archive parts
	 *
	 * @return string[] Array of file paths.
	 */
	public function get_all_part_paths(): array {
		$paths = [];
		for ( $i = 1; $i <= $this->part_number; $i++ ) {
			$path = $this->get_part_path( $i );
			if ( file_exists( $path ) ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/**
	 * Close the current archive part
	 *
	 * Must be implemented by the handler class.
	 *
	 * @return void
	 */
	abstract protected function close_current_part(): void;

	/**
	 * Open a new archive part
	 *
	 * Must be implemented by the handler class.
	 *
	 * @return void
	 */
	abstract protected function open_new_part(): void;

	/**
	 * Reopen the current archive part for appending
	 *
	 * Must be implemented by the handler class. Used when the current part
	 * is under the size limit after a batch; we continue adding to it.
	 *
	 * @return void
	 */
	abstract protected function reopen_current_part_for_append(): void;

	/**
	 * Count entries in a closed part (its ZIP central directory), or -1 when this host
	 * cannot verify it. Declared here (rather than left implicit) so end_batch()/
	 * rotate_part() can report it on the backupridge_archive_part_finished hook (#1095)
	 * without a separate interface dependency -- every concrete handler already
	 * implements this for FileBackup's own entry-count verification (#401/#402).
	 *
	 * @param string $part_path Path to a closed archive part.
	 * @return int Entry count, or -1 if this host cannot verify it.
	 */
	abstract public function count_entries( string $part_path ): int;
}
