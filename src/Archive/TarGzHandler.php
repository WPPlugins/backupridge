<?php
/**
 * TarGz handler for creating TAR.GZ archives
 *
 * Uses PHP's PharData class to create TAR archives with GZIP compression and splitting support.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- TAR creation and temp file handling require direct I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Contracts\ArchiveHandlerInterface;

/**
 * TAR.GZ archive handler using PHP PharData class
 *
 * PHP's Phar extension keeps a global, per-process registry keyed by canonical
 * file path — both for PharData::__construct() (reusing a path a second time
 * throws "a phar with that name already exists") and, less obviously, for
 * PharData::compress()'s output path (the registration it creates there is
 * NOT invalidated by a later plain filesystem rename() onto that same path,
 * so a same-process PharData read of that path can silently return stale,
 * pre-rename content even though the bytes on disk are correct). Because of
 * this, every path this class ever passes to `new PharData(...)` or
 * `->compress()` must be a freshly generated, never-before-used temp path —
 * including the very first part. The stable, externally-visible final path
 * (part_gz_path()) is only ever written to via rename() and is never itself
 * opened by this class, so a fresh read of it (by us on a later request, or
 * by calling code in this same request) always reflects the true file.
 *
 *
 * @since 1.0.0
 */
class TarGzHandler implements ArchiveHandlerInterface {

	use SplittingTrait;

	/**
	 * PharData instance
	 *
	 * @var \PharData|null
	 */
	private ?\PharData $phar = null;

	/**
	 * Current *working* archive file path (without .gz extension).
	 *
	 * Always a freshly generated temp path, never the stable final destination —
	 * see the class-level note on why the final path must never be passed to
	 * PharData directly.
	 *
	 * @var string
	 */
	private string $current_path = '';

	/**
	 * Final .tar.gz destination for the part currently in progress (e.g. the
	 * base path for part 1, or "…partN.tar.gz" for later parts). Always set
	 * before add_file()/add_string() are called; close_current_part()/close()
	 * rename the compressed working file onto this path.
	 *
	 * @var string
	 */
	private string $current_final_gz_path = '';

	/**
	 * Constructor
	 *
	 * @param int $max_size_bytes Maximum size in bytes before splitting.
	 * @throws \RuntimeException If PharData is not available.
	 */
	public function __construct( int $max_size_bytes ) {
		$this->max_size = $max_size_bytes;

		if ( ! class_exists( '\PharData' ) ) {
			throw new \RuntimeException(
				\__( 'PharData class not available. PHP Phar extension required for TAR.GZ support.', 'backupridge' )
			);
		}
	}

	/**
	 * Generate a fresh, never-before-used working .tar path for this process.
	 *
	 * @return string Temp .tar path.
	 */
	private function new_temp_tar_path(): string {
		return sys_get_temp_dir() . '/backupridge-' . uniqid( '', true ) . '.tar';
	}

	/**
	 * Open an archive file for writing
	 *
	 * @param string $file_path Path to the archive file (should end with .tar.gz).
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	public function open( string $file_path ): void {
		$this->base_path             = $file_path; // Store original path with .tar.gz.
		$this->part_number           = 1;
		$this->current_final_gz_path = $this->part_gz_path( 1 );
		$this->current_path          = $this->new_temp_tar_path();

		try {
			// Create TAR archive in a temp working path (will compress + rename to
			// current_final_gz_path on close).
			$this->phar = new \PharData( $this->current_path );
		} catch ( \Exception $e ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to open TAR archive: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Add a file to the archive
	 *
	 * @param string $source_path  Path to the source file.
	 * @param string $archive_path Path within the archive.
	 * @param bool   $compress     Whether to compress the file (ignored for TAR.GZ, always compressed).
	 * @return bool True if written, false if skipped (source no longer exists).
	 * @throws \RuntimeException If archive is not open or file cannot be added.
	 */
	public function add_file( string $source_path, string $archive_path, bool $compress = true ): bool {
		if ( null === $this->phar ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		if ( ! file_exists( $source_path ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: Skipping missing file: ' . $source_path );
			}
			return false;
		}

		try {
			$this->phar->addFile( $source_path, $archive_path );
		} catch ( \Exception $e ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to add file to archive: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}

		return true;
	}

	/**
	 * Add string content to the archive
	 *
	 * @param string $content      Content to add.
	 * @param string $archive_path Path within the archive.
	 * @param bool   $compress     Whether to compress the content (ignored for TAR.GZ).
	 * @return void
	 * @throws \RuntimeException If archive is not open or content cannot be added.
	 */
	public function add_string( string $content, string $archive_path, bool $compress = true ): void {
		if ( null === $this->phar ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		// Create temporary file with content.
		$temp_file = sys_get_temp_dir() . '/backupridge_targz_' . uniqid() . '.tmp';
		file_put_contents( $temp_file, $content );

		try {
			$this->phar->addFile( $temp_file, $archive_path );
		} catch ( \Exception $e ) {
			@unlink( $temp_file );
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to add string to archive: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}

		@unlink( $temp_file );
	}

	/**
	 * Close the archive
	 *
	 * @return void
	 * @throws \RuntimeException If compression fails.
	 */
	public function close(): void {
		if ( null !== $this->phar ) {
			try {
				// Compress the working TAR (always a temp path -- see class docblock)
				// to .tar.gz, then move it onto the real final destination.
				$tar_path = $this->current_path;
				$gz_path  = $tar_path . '.gz';

				if ( file_exists( $tar_path ) && ! file_exists( $gz_path ) ) {
					$this->phar->compress( \Phar::GZ );
					@unlink( $tar_path );
					$renamed = rename( $gz_path, $this->current_final_gz_path );
					if ( ! $renamed || ! file_exists( $this->current_final_gz_path ) ) {
						throw new \RuntimeException(
							\__( 'Failed to move compressed TAR archive to final path.', 'backupridge' )
						);
					}
				}

				$this->phar = null;
			} catch ( \Exception $e ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: Error message */
						\__( 'Failed to compress TAR archive: %s', 'backupridge' ),
						$e->getMessage()
					)
				);
			}
		}
	}

	/**
	 * Get the total size of the archive(s)
	 *
	 * @return int Size in bytes.
	 */
	public function get_size(): int {
		$total_size = 0;
		$parts      = $this->get_all_part_paths();

		foreach ( $parts as $part_path ) {
			if ( file_exists( $part_path ) ) {
				$total_size += filesize( $part_path );
			}
		}

		return $total_size;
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
	 * Canonical final (.tar.gz) path for a given part number.
	 *
	 * Derived directly from $base_path, not from pathinfo()'s filename component:
	 * pathinfo() only strips the last extension, so for a double extension like
	 * "site.tar.gz" its "filename" is "site.tar" — a naive "strip .tar.gz then
	 * append .partN.tar.gz" built on that value silently fails to match and
	 * produces "site.tar.partN.tar.gz" instead of the intended "site.partN.tar.gz".
	 * All part-path computation in this class goes through this one method so
	 * every caller agrees on the same on-disk name.
	 *
	 * @param int $part Part number (1-based).
	 * @return string Final .tar.gz path.
	 */
	private function part_gz_path( int $part ): string {
		if ( 1 === $part ) {
			return $this->base_path;
		}

		return (string) preg_replace( '/\.tar\.gz$/i', '.part' . $part . '.tar.gz', $this->base_path );
	}

	/**
	 * Get paths to all archive parts
	 *
	 * @return string[] Array of file paths (with .tar.gz extension).
	 */
	public function get_all_part_paths(): array {
		$paths = [];
		for ( $i = 1; $i <= $this->part_number; $i++ ) {
			$part_path = $this->part_gz_path( $i );
			if ( file_exists( $part_path ) ) {
				$paths[] = $part_path;
			}
		}
		return $paths;
	}

	/**
	 * Get the file path for a specific part number (override trait method for .tar.gz handling)
	 *
	 * @param int $part Part number (1-based).
	 * @return string File path.
	 */
	protected function get_part_path( int $part ): string {
		if ( 1 === $part ) {
			// Return TAR path (without .gz) for part 1.
			return $this->current_path;
		}

		// For other parts, construct path with .tar extension (will be compressed to .tar.gz).
		return (string) preg_replace( '/\.gz$/i', '', $this->part_gz_path( $part ) );
	}

	/**
	 * Get the file path for size check (after close) — returns .tar.gz path
	 *
	 * @param int $part Part number (1-based).
	 * @return string File path.
	 */
	protected function get_part_path_for_size_check( int $part ): string {
		return $this->part_gz_path( $part );
	}

	/**
	 * Reopen the current archive part for appending
	 *
	 * For TAR.GZ, we decompress .tar.gz to .tar, then open .tar for append.
	 * PharData writes to .tar; compresses to .tar.gz on close.
	 *
	 * Routes through freshly generated, never-before-used temp paths for both
	 * the transient decompress-input copy and the working tar we reopen for
	 * append -- see the class docblock for why. $current_final_gz_path (the
	 * real, stable destination) is set by open()/open_new_part()/
	 * reopen_for_resumption() before this runs and is only ever read from via
	 * copy(), never passed to PharData.
	 *
	 * Two independent uniqids are required — not one uniqid with varied
	 * extensions — because compress() later derives "<tar path>.gz" from the
	 * working tar's own path; reusing the transient decompress-input copy's
	 * stem for the working tar would make that derived path collide with the
	 * copy, even after the copy has been deleted.
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be reopened.
	 */
	protected function reopen_current_part_for_append(): void {
		$final_gz_path = $this->current_final_gz_path;

		$copy_stem = sys_get_temp_dir() . '/backupridge-' . uniqid( '', true );

		$temp_copy_gz = $copy_stem . '.tar.gz';
		// PharData::decompress() derives its output path from the input path, so this
		// intermediate name is forced -- it is renamed to $temp_work_tar below.
		$decompressed  = $copy_stem . '.tar';
		$temp_work_tar = $this->new_temp_tar_path();

		if ( ! copy( $final_gz_path, $temp_copy_gz ) ) {
			throw new \RuntimeException( \__( 'Failed to copy TAR.GZ part for reopening.', 'backupridge' ) );
		}

		try {
			$phar_gz = new \PharData( $temp_copy_gz );
			$phar_gz->decompress();
			unset( $phar_gz );
		} catch ( \Exception $e ) {
			@unlink( $temp_copy_gz );
			@unlink( $decompressed );
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to decompress TAR.GZ part for reopening: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}

		@unlink( $temp_copy_gz );

		if ( ! rename( $decompressed, $temp_work_tar ) ) {
			@unlink( $decompressed );
			throw new \RuntimeException( \__( 'Failed to prepare TAR part for reopening.', 'backupridge' ) );
		}

		try {
			$this->phar = new \PharData( $temp_work_tar );
		} catch ( \Exception $e ) {
			@unlink( $temp_work_tar );
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to reopen TAR part for appending: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}
		$this->current_path = $temp_work_tar;
	}

	/**
	 * Close the current archive part.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If compress or rename fails.
	 */
	protected function close_current_part(): void {
		if ( null !== $this->phar ) {
			try {
				$tar_path = $this->current_path;
				$gz_path  = $tar_path . '.gz';

				if ( file_exists( $tar_path ) && ! file_exists( $gz_path ) ) {
					$this->phar->compress( \Phar::GZ );
					@unlink( $tar_path );
					$renamed = rename( $gz_path, $this->current_final_gz_path );
					if ( ! $renamed || ! file_exists( $this->current_final_gz_path ) ) {
						throw new \RuntimeException(
							\__( 'Failed to move compressed TAR part to final path.', 'backupridge' )
						);
					}
				}
			} catch ( \Exception $e ) {
				// Log error but continue.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge: Failed to compress TAR part: %s', $e->getMessage() ) );
				}
			}
			$this->phar = null;
		}
	}

	/**
	 * Open a new archive part
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	protected function open_new_part(): void {
		$this->current_final_gz_path = $this->part_gz_path( $this->part_number );
		$this->current_path          = $this->new_temp_tar_path();

		try {
			$this->phar = new \PharData( $this->current_path );
		} catch ( \Exception $e ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to open TAR archive part: %s', 'backupridge' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Reopen the archive for resumption after a timeout or new request
	 *
	 * @since 1.0.0
	 *
	 * @param string $base_path   Base archive path (same as passed to open() for part 1).
	 * @param int    $part_number Current part number (1-based) to reopen for append.
	 * @return void
	 * @throws \RuntimeException If archive cannot be reopened.
	 */
	public function reopen_for_resumption( string $base_path, int $part_number ): void {
		$this->base_path             = $base_path;
		$this->part_number           = max( 1, $part_number );
		$this->current_final_gz_path = $this->part_gz_path( $this->part_number );
		$this->reopen_current_part_for_append();
	}

	/**
	 * Count entries in a finished archive part, read-only.
	 *
	 * Uses PharData's Countable implementation, which (verified) counts only leaf file
	 * entries — matching add_file()/add_string() call counts — not the intermediate
	 * directory records TAR stores for nested paths.
	 *
	 * @param string $part_path Path to a finished (closed) archive part.
	 * @return int Entry count, or -1 if it could not be determined.
	 */
	public function count_entries( string $part_path ): int {
		if ( ! file_exists( $part_path ) ) {
			return -1;
		}
		try {
			return count( new \PharData( $part_path ) );
		} catch ( \Exception $e ) {
			return -1;
		}
	}
}
