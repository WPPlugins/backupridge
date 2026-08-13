<?php
/**
 * BinZip handler for creating ZIP archives
 *
 * Uses system zip binary to create ZIP archives with compression and splitting support.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- System zip and temp file cleanup require direct I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Contracts\ArchiveHandlerInterface;

/**
 * ZIP archive handler using system zip binary
 *
 *
 * @since 1.0.0
 */
class BinZipHandler implements ArchiveHandlerInterface {

	use SplittingTrait;

	/**
	 * Path to zip binary
	 *
	 * @var string
	 */
	private string $zip_binary;

	/**
	 * Current archive file path
	 *
	 * @var string
	 */
	private string $current_path = '';

	/**
	 * Constructor
	 *
	 * @param int    $max_size_bytes Maximum size in bytes before splitting.
	 * @param string $zip_binary_path Path to zip binary executable.
	 * @throws \RuntimeException If binary is not executable.
	 */
	public function __construct( int $max_size_bytes, string $zip_binary_path ) {
		$this->max_size = $max_size_bytes;

		if ( ! is_executable( $zip_binary_path ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Binary path */
					\__( 'Zip binary is not executable: %s', 'backupridge' ),
					$zip_binary_path
				)
			);
		}

		$this->zip_binary = $zip_binary_path;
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

		// Don't create the file here - let the first add operation create it.
		// The zip command will create the file if it doesn't exist.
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
		if ( empty( $this->current_path ) ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		if ( ! file_exists( $source_path ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: Skipping missing file: ' . $source_path );
			}
			return false;
		}

		// Build zip command.
		// Zip will create the archive if it doesn't exist.
		// Use -j to store just the filename (not full path).
		$cmd = sprintf(
			'cd %s && %s -q %s %s %s 2>&1',
			escapeshellarg( dirname( $source_path ) ),
			escapeshellarg( $this->zip_binary ),
			$compress ? '' : '-0', // -0 = store (no compression).
			escapeshellarg( $this->current_path ),
			escapeshellarg( basename( $source_path ) )
		);

		$output = [];
		$return = 0;
		$this->execute_zip_command( $cmd, $output, $return );

		if ( 0 !== $return ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %1$s: File path, %2$s: Error output */
					\__( 'Failed to add file to archive: %1$s. Error: %2$s', 'backupridge' ),
					$source_path,
					implode( "\n", $output )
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
		if ( empty( $this->current_path ) ) {
			throw new \RuntimeException( \__( 'Archive is not open', 'backupridge' ) );
		}

		// Create temporary file with content.
		$temp_file = sys_get_temp_dir() . '/backupridge_binzip_' . uniqid() . '.tmp';
		file_put_contents( $temp_file, $content );

		try {
			// Build zip command.
			// Zip will create the archive if it doesn't exist.
			$cmd = sprintf(
				'cd %s && %s -q %s %s %s 2>&1',
				escapeshellarg( dirname( $temp_file ) ),
				escapeshellarg( $this->zip_binary ),
				$compress ? '' : '-0',
				escapeshellarg( $this->current_path ),
				escapeshellarg( basename( $temp_file ) )
			);

			$output = [];
			$return = 0;
			$this->execute_zip_command( $cmd, $output, $return );

			if ( 0 !== $return ) {
				throw new \RuntimeException(
					sprintf(
					/* translators: %s: Error output */
						\__( 'Failed to add string to archive. Error: %s', 'backupridge' ),
						implode( "\n", $output )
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
		// No-op for binzip, file is already written.
		// Clear current path to indicate archive is closed.
		$this->current_path = '';
	}

	/**
	 * Execute zip command in Pro distribution only.
	 *
	 * @since 1.23.15
	 *
	 * @param string             $command Shell command.
	 * @param array<int, string> $output  Command output lines.
	 * @param int                $return  Exit code.
	 *
	 * @return void
	 */
	private function execute_zip_command( string $command, array &$output, int &$return ): void {
		$return = 1;
		$output = [];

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
		// No-op for binzip, file is already written. Clear path for consistency.
		$this->current_path = '';
	}

	/**
	 * Reopen the current archive part for appending
	 *
	 * For BinZip, we just restore current_path so next add_file uses the same part.
	 *
	 * @return void
	 */
	protected function reopen_current_part_for_append(): void {
		$this->current_path = $this->get_part_path( $this->part_number );
	}

	/**
	 * Open a new archive part
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	protected function open_new_part(): void {
		$this->current_path = $this->get_part_path( $this->part_number );

		// Don't create the file here - let the first add operation create it.
		// The zip command will create the file if it doesn't exist.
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
	 * The system `zip` binary keeps no in-process view of the part, so the only way to
	 * answer would be to re-read the part's central directory around every add. This
	 * handler already forks a process per file and is the fallback for hosts without
	 * the ZipArchive extension -- the slowest path there is the last one that should
	 * pay two extra full directory reads per file. Callers fall back to the
	 * re-archiving allowance recorded at an interrupted hand-off instead.
	 *
	 * @return int Always -1.
	 */
	public function get_open_part_entry_count(): int {
		return -1;
	}
}
