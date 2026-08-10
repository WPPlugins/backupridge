<?php
/**
 * File scanner for backup operations
 *
 * Recursively scans directories and collects file information.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Scans directories recursively and collects file information
 *
 *
 * @since 1.0.0
 */
class FileScanner {

	/**
	 * Exclusion manager instance
	 *
	 * @var ExclusionManager
	 */
	private ExclusionManager $exclusions;

	/**
	 * Constructor
	 *
	 * @param ExclusionManager $exclusions Exclusion manager instance.
	 */
	public function __construct( ExclusionManager $exclusions ) {
		$this->exclusions = $exclusions;
	}

	/**
	 * Scan a directory recursively and return sorted file list
	 *
	 * @param string                $directory Directory path to scan.
	 * @param ExclusionManager|null $override Optional exclusion manager (e.g. from job settings_snapshot via with_settings). When null, uses constructor instance.
	 * @return array{files: array<int, array{path: string, size: int}>, total_bytes: int, excluded_builtin_count: int, excluded_builtin_bytes: int, excluded_builtin_files: array<int, array{path: string, size: int}>, excluded_own_storage_count: int, excluded_own_storage_bytes: int, excluded_own_storage_files: array<int, array{path: string, size: int}>, own_storage_roots: string[]} Scan results.
	 */
	public function scan( string $directory, ?ExclusionManager $override = null ): array {
		$files                      = [];
		$total_bytes                = 0;
		$excluded_builtin_count     = 0;
		$excluded_builtin_bytes     = 0;
		$excluded_builtin_files     = [];
		$excluded_own_storage_count = 0;
		$excluded_own_storage_bytes = 0;
		$excluded_own_storage_files = [];
		$directory                  = rtrim( wp_normalize_path( $directory ), '/' );
		$exclusions                 = $override ?? $this->exclusions;

		// Emitted every N filesystem entries visited so a caller can tell a long scan is
		// still moving from a stalled one, and refresh its own activity/watchdog signals
		// -- a scan pass has the same "is anything happening" ambiguity a killed slice
		// left silent for 228s in the field log that motivated this (#741).
		$progress_interval = max( 1, (int) apply_filters( 'backupridge_file_scan_progress_interval', 5000 ) );
		$scanned_count     = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator(
					$directory,
					\RecursiveDirectoryIterator::SKIP_DOTS
				),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iterator as $item ) {
				++$scanned_count;
				if ( 0 === ( $scanned_count % $progress_interval ) ) {
					do_action( 'backupridge_file_scan_progress', $directory, $scanned_count );
				}

				// LEAVES_ONLY already ensures we only get files, but verify for safety.
				if ( ! $item->isFile() ) {
					continue;
				}

				$path = wp_normalize_path( $item->getPathname() );
				// Use resolved size so symlinks count target size (matches bytes written to archive).
				$size = (int) @filesize( $path );

				if ( $exclusions->is_excluded( $path, $size ) ) {
					// Attribute specifically to built-in (plugin-shipped) patterns, not custom
					// patterns or the size limit — those are choices the user already made and
					// don't need this disclosure (#404). Own-storage matches (BackupRidge's own
					// backup/temp directories) are split into their own bucket rather than the
					// generic one, since a large figure there means leaked temp files or local
					// backup retention, not unexplained data loss the way cache/junk bloat can
					// look (#534).
					if ( $exclusions->is_excluded_by_own_storage( $path ) ) {
						++$excluded_own_storage_count;
						$excluded_own_storage_bytes  += $size;
						$excluded_own_storage_files[] = [
							'path' => $path,
							'size' => $size,
						];
					} elseif ( $exclusions->is_excluded_by_builtin( $path ) ) {
						++$excluded_builtin_count;
						$excluded_builtin_bytes  += $size;
						$excluded_builtin_files[] = [
							'path' => $path,
							'size' => $size,
						];
					}
					continue;
				}

				if ( ! $item->isReadable() ) {
					// Log warning and skip.
					do_action( 'backupridge_file_scan_warning', $path, 'File not readable' );
					continue;
				}

				$files[]      = [ 'path' => $path, 'size' => $size ];
				$total_bytes += $size;
			}
		} catch ( \UnexpectedValueException $e ) {
			do_action( 'backupridge_file_scan_warning', $directory, $e->getMessage() );
		}

		usort( $files, fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );

		return [
			'files'                      => $files,
			'total_bytes'                => $total_bytes,
			'excluded_builtin_count'     => $excluded_builtin_count,
			'excluded_builtin_bytes'     => $excluded_builtin_bytes,
			'excluded_builtin_files'     => $excluded_builtin_files,
			'excluded_own_storage_count' => $excluded_own_storage_count,
			'excluded_own_storage_bytes' => $excluded_own_storage_bytes,
			'excluded_own_storage_files' => $excluded_own_storage_files,
			// Reported alongside the files so callers can split the own-storage tally by the
			// subtree each file came from without re-deriving the roots themselves (#606).
			'own_storage_roots'          => $exclusions->get_own_storage_roots(),
		];
	}
}
