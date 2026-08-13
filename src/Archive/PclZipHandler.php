<?php
/**
 * PclZip handler for creating ZIP archives
 *
 * Uses WordPress-bundled PclZip class to create ZIP archives with compression and splitting support.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Archive creation/extraction requires direct file I/O; PclZip uses temp files.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Contracts\ArchiveHandlerInterface;

/**
 * ZIP archive handler using WordPress PclZip class
 *
 *
 * @since 1.0.0
 */
class PclZipHandler implements ArchiveHandlerInterface {

	use SplittingTrait;

	/**
	 * PclZip instance
	 *
	 * @var \PclZip|null
	 */
	private ?\PclZip $pclzip = null;

	/**
	 * Current archive file path
	 *
	 * @var string
	 */
	private string $current_path = '';

	/**
	 * Constructor
	 *
	 * @param int $max_size_bytes Maximum size in bytes before splitting.
	 * @throws \RuntimeException If PclZip is not available.
	 */
	public function __construct( int $max_size_bytes ) {
		$this->max_size = $max_size_bytes;

		// Require WordPress PclZip class.
		$pclzip_file = ABSPATH . 'wp-admin/includes/class-pclzip.php';
		if ( ! file_exists( $pclzip_file ) ) {
			throw new \RuntimeException(
				\__( 'PclZip class not available. WordPress installation may be incomplete.', 'backupridge' )
			);
		}

		require_once $pclzip_file;

		if ( ! class_exists( 'PclZip' ) ) {
			throw new \RuntimeException(
				\__( 'PclZip class not found after requiring WordPress file.', 'backupridge' )
			);
		}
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

		// Create empty archive file.
		touch( $file_path );
		$this->pclzip = new \PclZip( $file_path );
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
		if ( null === $this->pclzip ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		if ( ! file_exists( $source_path ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: Skipping missing file: ' . $source_path );
			}
			return false;
		}

		// PclZip options.
		$options = [
			PCLZIP_OPT_ADD_PATH => dirname( $archive_path ),
			PCLZIP_OPT_REMOVE_PATH => dirname( $source_path ),
		];

		// Compression: PclZip compresses by default.
		// Note: PclZip doesn't support disabling compression per-file,
		// so we always compress. This is acceptable as PclZip is a fallback.
		if ( ! $compress ) {
			// Log that compression was requested to be disabled but PclZip doesn't support it.
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: PclZip does not support disabling compression per-file' );
			}
		}

		$result = $this->pclzip->add( $source_path, $options );

		if ( 0 === $result ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Error message */
					\__( 'Failed to add file to archive: %s', 'backupridge' ),
					$this->pclzip->errorInfo( true )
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
		if ( null === $this->pclzip ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		// Create temporary file with content.
		$temp_file = sys_get_temp_dir() . '/backupridge_pclzip_' . uniqid() . '.tmp';
		file_put_contents( $temp_file, $content );

		try {
			$options = [
				PCLZIP_OPT_ADD_PATH => dirname( $archive_path ),
				PCLZIP_OPT_REMOVE_PATH => dirname( $temp_file ),
			];

			// Note: PclZip doesn't support disabling compression per-file.
			if ( ! $compress && \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: PclZip does not support disabling compression per-file' );
			}

			$result = $this->pclzip->add( $temp_file, $options );

			if ( 0 === $result ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: Error message */
						\__( 'Failed to add string to archive: %s', 'backupridge' ),
						$this->pclzip->errorInfo( true )
					)
				);
			}
		} finally {
			@unlink( $temp_file );
		}
	}

	/**
	 * Close the archive
	 *
	 * @return void
	 */
	public function close(): void {
		if ( null !== $this->pclzip ) {
			// PclZip doesn't need explicit close, but we clear the reference.
			$this->pclzip = null;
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
	 * @return void
	 */
	protected function close_current_part(): void {
		if ( null !== $this->pclzip ) {
			$this->pclzip = null;
		}
	}

	/**
	 * Reopen the current archive part for appending
	 *
	 * @return void
	 */
	protected function reopen_current_part_for_append(): void {
		$part_path          = $this->get_part_path( $this->part_number );
		$this->current_path = $part_path;
		$this->pclzip       = new \PclZip( $part_path );
	}

	/**
	 * Open a new archive part
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	protected function open_new_part(): void {
		$this->current_path = $this->get_part_path( $this->part_number );

		// Create empty archive file.
		touch( $this->current_path );
		$this->pclzip = new \PclZip( $this->current_path );
	}

	/**
	 * Reopen the archive for resumption after a timeout or new request
	 *
	 * @since 1.0.0
	 *
	 * @param string $base_path   Base archive path (same as passed to open() for part 1).
	 * @param int    $part_number Current part number (1-based) to reopen for append.
	 * @return void
	 */
	public function reopen_for_resumption( string $base_path, int $part_number ): void {
		$this->base_path   = $base_path;
		$this->part_number = max( 1, $part_number );
		$this->reopen_current_part_for_append();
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
	 * Not reported by this handler (#735).
	 *
	 * PclZip holds no queryable entry list between calls, so answering would mean a
	 * pure-PHP listContent() parse of the whole part around every add. This is the
	 * pure-PHP last-resort writer for hosts with neither ZipArchive nor a `zip`
	 * binary; callers fall back to the re-archiving allowance recorded at an
	 * interrupted hand-off instead.
	 *
	 * @return int Always -1.
	 */
	public function get_open_part_entry_count(): int {
		return -1;
	}
}
