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
	 * Current archive file path (without .gz extension)
	 *
	 * @var string
	 */
	private string $current_path = '';

	/**
	 * When non-empty, we reopened for append; on close we must replace this .tar.gz with the compressed result.
	 *
	 * @var string
	 */
	private string $reopen_gz_path = '';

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
	 * Open an archive file for writing
	 *
	 * @param string $file_path Path to the archive file (should end with .tar.gz).
	 * @return void
	 * @throws \RuntimeException If archive cannot be opened.
	 */
	public function open( string $file_path ): void {
		// Remove .gz extension for TAR file.
		$tar_path = preg_replace( '/\.gz$/', '', $file_path );
		if ( ! str_ends_with( $tar_path, '.tar' ) ) {
			$tar_path .= '.tar';
		}

		$this->base_path    = $file_path; // Store original path with .tar.gz.
		$this->current_path = $tar_path; // Store TAR path without .gz.
		$this->part_number  = 1;

		try {
			// Create TAR archive (will compress to .tar.gz on close).
			$this->phar = new \PharData( $tar_path );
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
				// Compress TAR to .tar.gz.
				$tar_path = $this->current_path;
				$gz_path  = $tar_path . '.gz';

				// Only compress if TAR file exists and GZ doesn't exist yet.
				if ( file_exists( $tar_path ) && ! file_exists( $gz_path ) ) {
					$this->phar->compress( \Phar::GZ );
					// Remove uncompressed TAR file.
					@unlink( $tar_path );
					// If we reopened for append, move the temp .tar.gz to the original path.
					if ( '' !== $this->reopen_gz_path ) {
						$renamed = rename( $gz_path, $this->reopen_gz_path );
						if ( ! $renamed || ! file_exists( $this->reopen_gz_path ) ) {
							$this->reopen_gz_path = '';
							throw new \RuntimeException(
								\__( 'Failed to move compressed TAR archive to final path.', 'backupridge' )
							);
						}
						$this->reopen_gz_path = '';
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
	 * Get paths to all archive parts
	 *
	 * @return string[] Array of file paths (with .tar.gz extension).
	 */
	public function get_all_part_paths(): array {
		$paths = [];
		for ( $i = 1; $i <= $this->part_number; $i++ ) {
			// Get part path using trait method, then adjust for .tar.gz.
			if ( 1 === $i ) {
				$part_path = $this->base_path; // Original path with .tar.gz.
			} else {
				// For parts > 1, construct path manually to ensure .tar.gz extension.
				$info     = pathinfo( $this->base_path );
				$filename = $info['filename'];
				// Remove .tar.gz if present in filename.
				$filename  = preg_replace( '/\.tar\.gz$/', '', $filename );
				$part_path = $info['dirname'] . '/' . $filename . '.part' . $i . '.tar.gz';
			}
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
		$info     = pathinfo( $this->base_path );
		$filename = $info['filename'];
		// Remove .tar.gz if present.
		$filename = preg_replace( '/\.tar\.gz$/', '', $filename );
		return $info['dirname'] . '/' . $filename . '.part' . $part . '.tar';
	}

	/**
	 * Get the file path for size check (after close) — returns .tar.gz path
	 *
	 * @param int $part Part number (1-based).
	 * @return string File path.
	 */
	protected function get_part_path_for_size_check( int $part ): string {
		if ( 1 === $part ) {
			return $this->base_path;
		}

		return (string) preg_replace( '/\.tar\.gz$/i', '.part' . $part . '.tar.gz', $this->base_path );
	}

	/**
	 * Reopen the current archive part for appending
	 *
	 * For TAR.GZ, we decompress .tar.gz to .tar, then open .tar for append.
	 * PharData writes to .tar; compresses to .tar.gz on close.
	 *
	 * @return void
	 * @throws \RuntimeException If archive cannot be reopened.
	 */
	protected function reopen_current_part_for_append(): void {
		$gz_path  = $this->get_part_path_for_size_check( $this->part_number );
		$tar_path = preg_replace( '/\.gz$/', '', $gz_path );

		// When resuming, work in a unique temp path so Phar never reuses the same alias (avoids "already exists").
		if ( '' !== $this->reopen_gz_path ) {
			$uniq     = 'backupridge-' . uniqid( '', true );
			$temp_gz  = sys_get_temp_dir() . '/' . $uniq . '.tar.gz';
			$temp_tar = sys_get_temp_dir() . '/' . $uniq . '.tar';
			copy( $gz_path, $temp_gz );
			$phar_gz = new \PharData( $temp_gz );
			$phar_gz->decompress();
			unset( $phar_gz );
			@unlink( $temp_gz );
			$tar_path = $temp_tar;
		} else {
			$phar_gz = new \PharData( $gz_path );
			$phar_gz->decompress();
			unset( $phar_gz );
		}

		$this->phar         = new \PharData( $tar_path );
		$this->current_path = $tar_path;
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
					// If we reopened for append, move the temp .tar.gz to the original path.
					if ( '' !== $this->reopen_gz_path ) {
						$renamed = rename( $gz_path, $this->reopen_gz_path );
						if ( ! $renamed || ! file_exists( $this->reopen_gz_path ) ) {
							$this->reopen_gz_path = '';
							throw new \RuntimeException(
								\__( 'Failed to move compressed TAR part to final path.', 'backupridge' )
							);
						}
						$this->reopen_gz_path = '';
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
		// Calculate new part path.
		$info          = pathinfo( $this->base_path );
		$new_part_path = $info['dirname'] . '/' . $info['filename'] . '.part' . $this->part_number . '.tar';

		$this->current_path = $new_part_path;

		try {
			$this->phar = new \PharData( $new_part_path );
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
		$this->base_path      = $base_path;
		$this->part_number    = max( 1, $part_number );
		$this->reopen_gz_path = $this->get_part_path_for_size_check( $this->part_number );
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
