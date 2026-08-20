<?php
/**
 * ZipArchive handler for creating ZIP archives
 *
 * Uses PHP's ZipArchive class to create ZIP archives with compression and splitting support.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Contracts\ArchiveHandlerInterface;
use BackupRidge\Utils\DiskFullException;
use BackupRidge\Utils\DiskSpaceReserve;

/**
 * ZIP archive handler using PHP ZipArchive class
 *
 *
 * @since 1.0.0
 */
class ZipArchiveHandler implements ArchiveHandlerInterface {

	use SplittingTrait;

	/**
	 * ZipArchive instance
	 *
	 * @var \ZipArchive|null
	 */
	private ?\ZipArchive $zip = null;

	/**
	 * Current archive file path
	 *
	 * @var string
	 */
	private string $current_path = '';

	/**
	 * Compression level (0-9). Used in setCompressionName when adding files/strings.
	 *
	 * @var int
	 */
	private int $compression_level = 5;

	/**
	 * Optional factory for ZipArchive instance (for testing).
	 *
	 * @var callable|null
	 */
	private $zip_factory = null;

	/**
	 * Constructor
	 *
	 * @param int           $max_size_bytes     Maximum size in bytes before splitting.
	 * @param int           $compression_level  Compression level 0-9 (default 5).
	 * @param callable|null $zip_factory        Optional. Factory that returns a ZipArchive instance. Default null (use \ZipArchive).
	 */
	public function __construct( int $max_size_bytes, int $compression_level = 5, ?callable $zip_factory = null ) {
		$this->max_size          = $max_size_bytes;
		$this->compression_level = max( 0, min( 9, $compression_level ) );
		$this->zip_factory       = $zip_factory;
	}

	/**
	 * Open an archive file for writing
	 *
	 * @param string $file_path Path to the archive file.
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	public function open( string $file_path ): void {
		$this->base_path    = $file_path;
		$this->current_path = $file_path;
		$this->part_number  = 1;

		$this->zip = null !== $this->zip_factory ? ( $this->zip_factory )() : new \ZipArchive();
		$result    = $this->zip->open( $file_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );

		if ( true !== $result ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to open ZIP archive: %s', 'backupridge' ),
					$this->zip->getStatusString()
				)
			);
		}
	}

	/**
	 * Add a file to the archive
	 *
	 * @param string $source_path  Path to the source file.
	 * @param string $archive_path Path within the archive.
	 * @param bool   $compress     Whether to compress the file.
	 * @return bool True if written, false if skipped (source no longer exists).
	 * @throws \RuntimeException If archive is not open or file cannot be added.
	 */
	public function add_file( string $source_path, string $archive_path, bool $compress = true ): bool {
		if ( null === $this->zip ) {
			throw new \RuntimeException( __( 'Archive is not open', 'backupridge' ) );
		}

		if ( ! file_exists( $source_path ) ) {
			// Skip missing files (e.g. deleted between scan and add, or test artifacts).
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: Skipping missing file: ' . $source_path );
			}
			return false;
		}

		$compression_method = $compress ? \ZipArchive::CM_DEFLATE : \ZipArchive::CM_STORE;

		if ( $this->zip->addFile( $source_path, $archive_path ) ) {
			$this->zip->setCompressionName( $archive_path, $compression_method, $this->compression_level );
		} else {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: File path */
					__( 'Failed to add file to archive: %s', 'backupridge' ),
					$source_path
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
	 * @param bool   $compress     Whether to compress the content.
	 * @return void
	 * @throws \RuntimeException If archive is not open or content cannot be added.
	 */
	public function add_string( string $content, string $archive_path, bool $compress = true ): void {
		if ( null === $this->zip ) {
			throw new \RuntimeException( __( 'Archive is not open', 'backupridge' ) );
		}

		$compression_method = $compress ? \ZipArchive::CM_DEFLATE : \ZipArchive::CM_STORE;

		if ( ! $this->zip->addFromString( $archive_path, $content ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Archive path */
					__( 'Failed to add string to archive: %s', 'backupridge' ),
					$archive_path
				)
			);
		}

		$this->zip->setCompressionName( $archive_path, $compression_method, $this->compression_level );
	}

	/**
	 * Close the archive
	 *
	 * @return void
	 * @throws \RuntimeException If ZipArchive::close() returns false.
	 */
	public function close(): void {
		if ( null !== $this->zip ) {
			$ok = $this->zip->close();
			if ( ! $ok ) {
				$msg       = $this->zip->getStatusString();
				$this->zip = null;
				$this->throw_close_failure( $msg );
			}
			$this->zip = null;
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
	 * Close the current archive part
	 *
	 * @return void
	 * @throws \RuntimeException If ZipArchive::close() returns false.
	 */
	protected function close_current_part(): void {
		if ( null !== $this->zip ) {
			$ok = $this->zip->close();
			if ( ! $ok ) {
				$msg       = $this->zip->getStatusString();
				$this->zip = null;
				$this->throw_close_failure( $msg );
			}
			$this->zip = null;
		}
	}

	/**
	 * Turn a ZipArchive::close() failure into either a DiskFullException (#1096) --
	 * libzip returns (e.g. "Write error") is uninformative and the failure is not
	 * worth retrying -- or the original generic RuntimeException for any other cause
	 * (permissions, corrupt state, etc.), where the libzip status string is the best
	 * diagnostic available.
	 *
	 * @since 1.39.0
	 *
	 * @param string $status_string ZipArchive::getStatusString() at the time of failure.
	 * @return void
	 * @throws \RuntimeException For any other close failure.
	 */
	private function throw_close_failure( string $status_string ): void {
		$dir   = '' !== $this->current_path ? \dirname( $this->current_path ) : \sys_get_temp_dir();
		$check = DiskSpaceReserve::is_near_full( $dir );

		if ( $check['near_full'] ) {
			throw new DiskFullException(
				\sprintf(
					/* translators: 1: directory being written to, 2: free space remaining on that volume */
					\__( 'Failed to close ZIP archive: the disk holding %1$s is full (%2$s free).', 'backupridge' ),
					$dir,
					null === $check['free_bytes'] ? \__( 'unknown', 'backupridge' ) : \size_format( $check['free_bytes'], 1 )
				),
				$dir,
				$check['free_bytes']
			);
		}

		throw new \RuntimeException(
			\sprintf(
				/* translators: %s: Error message */
				\__( 'Failed to close ZIP archive: %s', 'backupridge' ),
				$status_string
			)
		);
	}

	/**
	 * Open a new archive part
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	protected function open_new_part(): void {
		$this->current_path = $this->get_part_path( $this->part_number );

		$this->zip = new \ZipArchive();
		$result    = $this->zip->open( $this->current_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );

		if ( true !== $result ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to open ZIP archive part: %s', 'backupridge' ),
					$this->zip->getStatusString()
				)
			);
		}
	}

	/**
	 * Reopen the current archive part for appending
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be reopened.
	 */
	protected function reopen_current_part_for_append(): void {
		$part_path = $this->get_part_path( $this->part_number );

		$this->zip = new \ZipArchive();
		$result    = $this->zip->open( $part_path, \ZipArchive::CREATE );

		if ( true !== $result ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to reopen ZIP archive for append: %s', 'backupridge' ),
					$this->zip->getStatusString()
				)
			);
		}
		$this->current_path = $part_path;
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
		$this->base_path    = $base_path;
		$this->part_number  = max( 1, $part_number );
		$this->current_path = $this->get_part_path( $this->part_number );

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			$parts_info = [];
			for ( $p = 1; $p <= $this->part_number + 1; $p++ ) {
				$path         = $this->get_part_path( $p );
				$parts_info[] = 'part' . $p . '=' . ( \file_exists( $path ) ? ( \filesize( $path ) . 'b' ) : 'MISSING' );
			}
			\backupridge_debug_log(
				sprintf(
					'reopen_for_resumption base_path=%s requested_part=%d current_path=%s exists=%s parts(%s)',
					$base_path,
					$part_number,
					$this->current_path,
					\file_exists( $this->current_path ) ? 'yes' : 'no',
					implode( ', ', $parts_info )
				)
			);
		}

		// Part 2+ must exist from a previous run. If missing (e.g. host cleanup, disk issue),
		// try resuming from the previous part so the backup can continue.
		if ( $this->part_number > 1 && ! file_exists( $this->current_path ) ) {
			$prev_path = $this->get_part_path( $this->part_number - 1 );
			if ( file_exists( $prev_path ) ) {
				$missing_part       = $this->part_number;
				$this->part_number  = $this->part_number - 1;
				$this->current_path = $prev_path;
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						sprintf(
							'archive part fallback: requested part %d missing, resuming from part %d (path=%s)',
							$missing_part,
							$this->part_number,
							$prev_path
						)
					);
				}
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'BackupRidge: resuming from part %d (part %d missing, possibly removed by host).',
							$this->part_number,
							$missing_part
						)
					);
				}
			} else {
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: Part file path */
						__( 'Archive part file missing; cannot resume: %s', 'backupridge' ),
						$this->current_path
					)
				);
			}
		}

		$this->zip = new \ZipArchive();
		$result    = $this->zip->open( $this->current_path, \ZipArchive::CREATE );

		if ( true !== $result ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to reopen ZIP archive for append: %s', 'backupridge' ),
					$this->zip->getStatusString()
				)
			);
		}
	}

	/**
	 * Count entries in a finished archive part, read-only.
	 *
	 * @param string $part_path Path to a finished (closed) archive part.
	 * @return int Entry count, or -1 if it could not be determined.
	 */
	public function count_entries( string $part_path ): int {
		return ZipEntryCounter::count( $part_path );
	}

	/**
	 * List entry names in a finished archive part, read-only.
	 *
	 * @param string $part_path Path to a finished (closed) archive part.
	 * @return array<int, string>|null Entry names, or null if they could not be determined.
	 */
	public function list_entry_names( string $part_path ): ?array {
		return ZipEntryLister::list_names( $part_path );
	}

	/**
	 * Number of entries the open part already contains, pending adds included.
	 *
	 * ZipArchive keeps numFiles current for adds that have not been committed yet, so
	 * this reports a replacement (re-adding a name the part already holds) before the
	 * next close, which is what lets the caller keep its entry accounting honest across
	 * a resumption that re-archives a killed slice's work (#735).
	 *
	 * @return int Entry count in the open part, or -1 when no part is open.
	 */
	public function get_open_part_entry_count(): int {
		if ( null === $this->zip ) {
			return -1;
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
		return (int) $this->zip->numFiles;
	}
}
