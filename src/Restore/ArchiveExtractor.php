<?php
/**
 * Archive extractor for restore operations.
 *
 * Opens existing ZIP archives (single or multi-part) and extracts files to
 * destination with optional component filter and exclude prefixes (e.g. skip
 * backupridge plugin directory per REST-F-003).
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Archive extraction and temp cleanup require direct I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * Extracts backup archives for restore.
 *
 *
 * @since 1.0.0
 */
class ArchiveExtractor {

	/**
	 * Default exclude prefixes (REST-F-003: do not overwrite plugin directory).
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_EXCLUDE_PREFIXES = [ 'plugins/backupridge/' ];

	/**
	 * Marker files that should be preserved when an existing destination copy
	 * cannot be overwritten.
	 *
	 * Some hosting environments lock these files by ownership/permissions. In
	 * that case we keep the existing file and continue restore.
	 *
	 * @var array<int, string>
	 */
	private const PRESERVE_ON_WRITE_FAILURE = [ '.htaccess', 'web.config', 'index.php', 'index.html' ];

	/**
	 * Filenames that must never be overwritten during restore (cross-site safety).
	 *
	 * The wp-config.php file holds DB credentials, table prefix, salts, and environment
	 * constants for the current host; restoring a backup's copy breaks the site.
	 *
	 * @since 1.20.23
	 *
	 * @var array<int, string>
	 */
	private const NEVER_OVERWRITE_FILENAMES = [ 'wp-config.php' ];

	/**
	 * Extract archives to a destination with optional filters.
	 *
	 * Each archive path is a ZIP file (e.g. from job['archives']). Entries
	 * inside use paths like "themes/...", "plugins/...", "database/...".
	 * Component roots map the first path segment to the actual filesystem path.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>   $archive_paths  List of paths to ZIP files (order for multi-part).
	 * @param string               $dest_base      Base directory when component_roots not used.
	 * @param array<string, mixed> $options        Optional. 'components' => string[], 'exclude_prefixes' => string[],
	 *                                             'component_roots' => array<string, string> (component => dest dir),
	 *                                             'extract_progress' => array{done?:int,total?:int,callback?:callable(int,int):void}
	 *                                             for restore UX (increments per ZIP central-directory index; total grows per archive).
	 * @return void
	 * @throws \RuntimeException If an archive cannot be opened or extraction fails.
	 */
	public function extract_to( array $archive_paths, string $dest_base, array $options = [] ): void {
		$components       = $options['components'] ?? [];
		$exclude_prefixes = $options['exclude_prefixes'] ?? self::DEFAULT_EXCLUDE_PREFIXES;
		$component_roots  = $options['component_roots'] ?? [];

		foreach ( $archive_paths as $archive_path ) {
			if ( ! is_readable( $archive_path ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: file path */
						__( 'Archive not readable: %s', 'backupridge' ),
						$archive_path
					)
				);
			}

			// TAR bundle (e.g. from Import Backup): extract each part on-demand, then process and delete.
			if ( str_ends_with( $archive_path, '.tar' ) ) {
				$this->extract_tar_bundle( $archive_path, $dest_base, $options );
				continue;
			}

			$zip = new \ZipArchive();
			$res = $zip->open( $archive_path, \ZipArchive::RDONLY );

			// ZIP bundle (store mode, e.g. zip -0 or ZipArchive CM_STORE): contains
			// inner backup ZIPs + optional manifest. Extract each inner archive and
			// process recursively, same approach as TAR bundles.
			if ( true === $res && $this->is_zip_bundle( $zip ) ) {
				$zip->close();
				$this->extract_zip_bundle( $archive_path, $dest_base, $options );
				continue;
			}
			if ( true !== $res ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: file path */
						__( 'Failed to open archive: %s', 'backupridge' ),
						$archive_path
					)
				);
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
			$num_files = $zip->numFiles;
			$this->extend_extract_progress_total( $options, $num_files );
			for ( $i = 0; $i < $num_files; $i++ ) {
				try {
					$stat = $zip->statIndex( $i );
					if ( false === $stat ) {
						continue;
					}

					$entry_path = $this->normalize_entry_path( $stat['name'] );
					if ( '' === $entry_path ) {
						continue;
					}

					if ( 'backupridge-manifest.json' === $entry_path ) {
						continue;
					}

					// Skip directory entries.
					if ( str_ends_with( $entry_path, '/' ) ) {
						continue;
					}

					if ( $this->should_skip_entry( $entry_path, $exclude_prefixes ) ) {
						continue;
					}

					$first_segment = $this->get_first_segment( $entry_path );
					if ( ! empty( $components ) && ! in_array( $first_segment, $components, true ) ) {
						continue;
					}

					$dest_path = $this->resolve_dest_path( $entry_path, $dest_base, $component_roots );
					if ( '' === $dest_path ) {
						continue;
					}

					if ( $this->should_skip_never_overwrite_destination( $dest_path ) ) {
						continue;
					}

					$dir = dirname( $dest_path );
					if ( ! is_dir( $dir ) ) {
						if ( ! function_exists( 'wp_mkdir_p' ) || ! wp_mkdir_p( $dir ) ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
							throw new \RuntimeException(
								sprintf(
									/* translators: %s: directory path */
									__( 'Failed to create directory: %s', 'backupridge' ),
									$dir
								)
							);
						}
					}

					$entry_name = $stat['name'];
					if ( ! $this->copy_zip_entry_to_path( $zip, $entry_name, $dest_path, $entry_path ) ) {
						if ( $this->should_preserve_existing_file( $dest_path ) ) {
							continue;
						}
						if ( $this->try_replace_locked_file_and_copy( $dest_path, $zip, $entry_name, $entry_path ) ) {
							continue;
						}
						if ( $this->is_locked_existing_file( $dest_path ) ) {
							continue;
						}
						if ( $this->should_skip_locked_content_path( $dest_path ) ) {
							continue;
						}
						throw new \RuntimeException(
							sprintf(
								/* translators: %s: file path */
								__( 'Failed to write extracted file: %s', 'backupridge' ),
								$dest_path
							)
						);
					}
				} finally {
					$this->bump_extract_progress( $options );
				}
			}

			$zip->close();
		}
	}

	/**
	 * List entry paths in the given archives (for optional UI or filtering).
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $archive_paths Paths to ZIP files.
	 * @return array<int, string> Entry paths (normalized, no trailing slash for dirs).
	 */
	public function list_entries( array $archive_paths ): array {
		$entries = [];
		foreach ( $archive_paths as $archive_path ) {
			if ( ! is_readable( $archive_path ) ) {
				continue;
			}

			$zip = new \ZipArchive();
			if ( true !== $zip->open( $archive_path, \ZipArchive::RDONLY ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
			$num_files = $zip->numFiles;
			for ( $i = 0; $i < $num_files; $i++ ) {
				$stat = $zip->statIndex( $i );
				if ( false !== $stat ) {
					$entry_path = $this->normalize_entry_path( $stat['name'] );
					if ( '' !== $entry_path && 'backupridge-manifest.json' !== $entry_path ) {
						$entries[] = $entry_path;
					}
				}
			}
			$zip->close();
		}
		return array_values( array_unique( $entries ) );
	}

	/**
	 * Normalize an entry path (forward slashes, no leading slash). Rejects zip-slip (`..`) and absolute paths.
	 *
	 * @param string $name Raw entry name from ZIP.
	 * @return string Normalized path, or empty if unsafe.
	 */
	private function normalize_entry_path( string $name ): string {
		$path = str_replace( '\\', '/', $name );
		// Reject absolute paths before trimming: trim() would turn "/abs/x" into "abs/x".
		if ( str_starts_with( $path, '/' ) ) {
			return '';
		}
		if ( preg_match( '/^[a-zA-Z]:/', $path ) ) {
			return '';
		}
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return '';
		}
		$parts = explode( '/', $path );
		$out   = [];
		foreach ( $parts as $p ) {
			if ( '' === $p || '.' === $p ) {
				continue;
			}
			if ( '..' === $p ) {
				return '';
			}
			$out[] = $p;
		}

		return implode( '/', $out );
	}

	/**
	 * Whether the entry should be skipped (exclude prefixes).
	 *
	 * @param string             $entry_path Entry path (normalized).
	 * @param array<int, string> $exclude_prefixes Prefixes to skip.
	 * @return bool True if entry should be skipped.
	 */
	private function should_skip_entry( string $entry_path, array $exclude_prefixes ): bool {
		foreach ( $exclude_prefixes as $prefix ) {
			$norm = $this->normalize_entry_path( $prefix );
			if ( '' !== $norm && ( str_starts_with( $entry_path, $norm . '/' ) || $entry_path === $norm ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the first path segment (component name).
	 *
	 * @param string $entry_path Normalized path.
	 * @return string First segment or full path if no slash.
	 */
	private function get_first_segment( string $entry_path ): string {
		$pos = strpos( $entry_path, '/' );
		if ( false === $pos ) {
			return $entry_path;
		}
		return substr( $entry_path, 0, $pos );
	}

	/**
	 * Resolve destination path for an entry.
	 *
	 * If component_roots is set, map first segment to root and append rest.
	 * Otherwise extract under dest_base preserving path.
	 *
	 * @param string                $entry_path     Normalized entry path.
	 * @param string                $dest_base      Base directory.
	 * @param array<string, string> $component_roots Map component => dest dir.
	 * @return string Absolute destination path, or empty to skip.
	 */
	private function resolve_dest_path( string $entry_path, string $dest_base, array $component_roots ): string {
		$first = $this->get_first_segment( $entry_path );
		$rest  = strlen( $first ) < strlen( $entry_path ) ? substr( $entry_path, strlen( $first ) + 1 ) : '';

		if ( isset( $component_roots[ $first ] ) ) {
			$root = rtrim( $component_roots[ $first ], '/\\' );
			return '' === $rest ? $root : $root . '/' . $rest;
		}

		return rtrim( $dest_base, '/\\' ) . '/' . $entry_path;
	}

	/**
	 * Whether an existing destination file should be preserved when writes fail.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dest_path Destination file path.
	 * @return bool True if extraction should keep existing file and continue.
	 */
	private function should_preserve_existing_file( string $dest_path ): bool {
		if ( ! is_file( $dest_path ) || is_writable( $dest_path ) ) {
			return false;
		}

		$filename = basename( $dest_path );
		return in_array( $filename, self::PRESERVE_ON_WRITE_FAILURE, true );
	}

	/**
	 * Whether extraction must skip this destination (never overwrite host config).
	 *
	 * @since 1.20.23
	 *
	 * @param string $dest_path Resolved destination path.
	 * @return bool True to skip writing this entry.
	 */
	private function should_skip_never_overwrite_destination( string $dest_path ): bool {
		$filename = basename( $dest_path );
		return in_array( $filename, self::NEVER_OVERWRITE_FILENAMES, true );
	}

	/**
	 * Replace a locked existing file and retry writing extracted content.
	 *
	 * Some hosts lock existing files by ownership/permissions. If the parent
	 * directory is writable we can remove the old file and write the new one.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $dest_path Destination file path.
	 * @param \ZipArchive $zip Open ZipArchive instance.
	 * @param string      $entry_name Raw archive entry name.
	 * @param string      $entry_path Normalized entry path (for messages).
	 * @return bool True when replacement write succeeded.
	 */
	private function try_replace_locked_file_and_copy( string $dest_path, \ZipArchive $zip, string $entry_name, string $entry_path ): bool {
		if ( ! $this->is_locked_existing_file( $dest_path ) ) {
			return false;
		}

		$dest_dir = dirname( $dest_path );
		if ( ! is_dir( $dest_dir ) || ! is_writable( $dest_dir ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback path when write failed due to locked file.
		if ( ! @unlink( $dest_path ) ) {
			return false;
		}

		return $this->copy_zip_entry_to_path( $zip, $entry_name, $dest_path, $entry_path );
	}

	/**
	 * Check whether destination points to a locked existing file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dest_path Destination file path.
	 * @return bool True when file exists and is not writable.
	 */
	private function is_locked_existing_file( string $dest_path ): bool {
		return is_file( $dest_path ) && ! is_writable( $dest_path );
	}

	/**
	 * Check whether a path is under common wp-content trees that may be locked.
	 *
	 * On some hosts plugin/theme/upload trees are owned by deployment users and
	 * are intentionally non-writable for the web server user. We skip failed
	 * writes for these trees to avoid aborting the whole restore.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dest_path Destination file path.
	 * @return bool True if write failure should be skipped for this path.
	 */
	private function should_skip_locked_content_path( string $dest_path ): bool {
		$normalized = str_replace( '\\', '/', $dest_path );
		return false !== strpos( $normalized, '/wp-content/plugins/' )
			|| false !== strpos( $normalized, '/wp-content/themes/' )
			|| false !== strpos( $normalized, '/wp-content/uploads/' )
			|| false !== strpos( $normalized, '/wp-content/mu-plugins/' );
	}

	/**
	 * Check whether an open ZipArchive is a bundle (contains inner archives).
	 *
	 * A ZIP is considered a bundle if it contains backupridge-manifest.json
	 * or if all root-level entries are .zip files (no directory structure).
	 *
	 * @since 1.20.14
	 *
	 * @param \ZipArchive $zip Open ZipArchive instance.
	 *
	 * @return bool True if the ZIP is a bundle of inner archives.
	 */
	/**
	 * Add ZIP central-directory entry count to extract progress total when a callback is set.
	 *
	 * @since 1.21.4
	 *
	 * @param array<string, mixed> $options       Extraction options (mutated).
	 * @param int                  $zip_num_files Number of entries in this archive.
	 * @return void
	 */
	private function extend_extract_progress_total( array &$options, int $zip_num_files ): void {
		if ( $zip_num_files < 1 ) {
			return;
		}
		if ( ! isset( $options['extract_progress']['callback'] ) || ! is_callable( $options['extract_progress']['callback'] ) ) {
			return;
		}
		if ( ! isset( $options['extract_progress']['total'] ) ) {
			$options['extract_progress']['total'] = 0;
		}
		$options['extract_progress']['total'] += $zip_num_files;
	}

	/**
	 * Increment extract progress done count and notify callback.
	 *
	 * @since 1.21.4
	 *
	 * @param array<string, mixed> $options Extraction options (mutated).
	 * @return void
	 */
	private function bump_extract_progress( array &$options ): void {
		if ( ! isset( $options['extract_progress']['callback'] ) || ! is_callable( $options['extract_progress']['callback'] ) ) {
			return;
		}
		if ( ! isset( $options['extract_progress']['done'] ) ) {
			$options['extract_progress']['done'] = 0;
		}
		++$options['extract_progress']['done'];
		$cb = $options['extract_progress']['callback'];
		$cb( $options['extract_progress']['done'], $options['extract_progress']['total'] );
	}

	/**
	 * Whether the zip looks like a BackupRidge multi-part bundle (manifest + flat archives).
	 *
	 * @since 1.21.4
	 *
	 * @param \ZipArchive $zip Open zip handle.
	 * @return bool True if the archive matches the bundle layout.
	 */
	private function is_zip_bundle( \ZipArchive $zip ): bool {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
		$num_files = $zip->numFiles;
		if ( 0 === $num_files ) {
			return false;
		}

		$has_manifest = false;
		$has_archives = false;
		for ( $i = 0; $i < $num_files; ++$i ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}
			$name = $stat['name'];
			if ( 'backupridge-manifest.json' === $name ) {
				$has_manifest = true;
				continue;
			}
			if ( str_contains( $name, '/' ) ) {
				return false;
			}
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( 'zip' === $ext || 'tar' === $ext ) {
				$has_archives = true;
			} else {
				return false;
			}
		}

		return $has_manifest || $has_archives;
	}

	/**
	 * Extract a TAR bundle: extract each inner archive, process recursively, clean up.
	 *
	 * @since 1.20.14
	 *
	 * @param string               $tar_path  Path to TAR bundle.
	 * @param string               $dest_base Base extraction directory.
	 * @param array<string, mixed> $options   Extraction options.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If extraction fails.
	 */
	private function extract_tar_bundle( string $tar_path, string $dest_base, array $options ): void {
		$tar_extractor = new TarPartExtractor();
		$entries       = $tar_extractor->list_entries( $tar_path );
		$tar_temp      = $dest_base . '/_tar_parts';
		if ( ! is_dir( $tar_temp ) ) {
			wp_mkdir_p( $tar_temp );
		}
		foreach ( $entries as $entry_name ) {
			if ( 'backupridge-manifest.json' === $entry_name ) {
				continue;
			}
			$extracted_path = $tar_extractor->extract_entry( $tar_path, $entry_name, $tar_temp );
			$this->extract_to( [ $extracted_path ], $dest_base, $options );
			if ( is_file( $extracted_path ) ) {
				unlink( $extracted_path );
			}
		}
		if ( is_dir( $tar_temp ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- rmdir may fail if not empty.
			@rmdir( $tar_temp );
		}
	}

	/**
	 * Extract a ZIP bundle: extract each inner archive, process recursively, clean up.
	 *
	 * @since 1.20.14
	 *
	 * @param string               $zip_path  Path to ZIP bundle.
	 * @param string               $dest_base Base extraction directory.
	 * @param array<string, mixed> $options   Extraction options.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If extraction fails.
	 */
	private function extract_zip_bundle( string $zip_path, string $dest_base, array $options ): void {
		$zip = new \ZipArchive();
		$res = $zip->open( $zip_path, \ZipArchive::RDONLY );
		if ( true !== $res ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: file path */
					__( 'Failed to open bundle archive: %s', 'backupridge' ),
					$zip_path
				)
			);
		}

		$zip_temp = $dest_base . '/_zip_bundle_parts';
		if ( ! is_dir( $zip_temp ) ) {
			wp_mkdir_p( $zip_temp );
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
		$num_files = $zip->numFiles;
		for ( $i = 0; $i < $num_files; ++$i ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}
			$name = $stat['name'];
			if ( 'backupridge-manifest.json' === $name ) {
				continue;
			}

			$part_path = $zip_temp . '/' . basename( $name );
			if ( ! $this->copy_zip_entry_to_path( $zip, $name, $part_path, $name ) ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: file path */
						__( 'Failed to extract bundle entry: %s', 'backupridge' ),
						$name
					)
				);
			}

			$this->extract_to( [ $part_path ], $dest_base, $options );

			if ( is_file( $part_path ) ) {
				unlink( $part_path );
			}
		}

		$zip->close();

		if ( is_dir( $zip_temp ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- rmdir may fail if not empty.
			@rmdir( $zip_temp );
		}
	}

	/**
	 * Copy one archive entry to destination using streams.
	 *
	 * Avoids loading entire entries into memory (large SQL/files can exceed
	 * memory_limit when using ZipArchive::getFromIndex()).
	 *
	 * @since 1.20.9
	 *
	 * @param \ZipArchive $zip Open ZipArchive instance.
	 * @param string      $entry_name Raw archive entry name.
	 * @param string      $dest_path Destination path.
	 * @param string      $entry_path Normalized entry path (for messages).
	 * @return bool True when write succeeds.
	 *
	 * @throws \RuntimeException If archive entry stream cannot be opened.
	 */
	private function copy_zip_entry_to_path( \ZipArchive $zip, string $entry_name, string $dest_path, string $entry_path ): bool {
		$source_stream = $zip->getStream( $entry_name );
		if ( false === $source_stream ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: entry name */
					__( 'Failed to read archive entry: %s', 'backupridge' ),
					$entry_path
				)
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Restore extraction; warning suppressed because caller handles false return via fallback chain.
		$dest_stream = @fopen( $dest_path, 'wb' );
		if ( false === $dest_stream ) {
			fclose( $source_stream );
			return false;
		}

		$copied = stream_copy_to_stream( $source_stream, $dest_stream );
		fclose( $source_stream );
		fclose( $dest_stream );

		return false !== $copied;
	}
}
