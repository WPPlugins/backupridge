<?php
/**
 * Detector for backups left in the pre-1.23.13 storage folder.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Class LegacyStorageDetector
 *
 * Before 1.23.13 BackupRidge stored its files in wp-content/backupridge. The 1.23.13 move
 * ({@see \BackupRidge\Core\Plugin::maybe_migrate_legacy_storage_to_uploads()}) leaves that
 * folder in place when uploads/backupridge already had files ('target_not_empty') or the
 * move failed ('failed'). Those archives have no job record, so they are not in the backup
 * list and retention never sees them: on one site they held about 13 GB (#1558).
 *
 * This class measures and reports that folder, and nothing else. It never deletes: the
 * files are not ours to judge any more (no record says what they are), so removing them is
 * the user's call, guided by the help page the dashboard notice links to.
 *
 * The scan runs on the daily `backupridge_cleanup` cron and is bounded by a file count and a
 * time budget, so a huge folder on a slow disk cannot stall the cron; a cut-short scan marks
 * its size as a lower bound.
 *
 * @since 1.49.2
 */
class LegacyStorageDetector {

	/**
	 * Option holding the last scan result: dir, bytes, files, archives, truncated, scanned_at.
	 */
	public const OPTION_KEY = 'backupridge_legacy_storage_scan';

	/**
	 * Option where the 1.23.13 move records its outcome ({@see \BackupRidge\Core\Plugin}).
	 */
	public const MIGRATION_OPTION_KEY = 'backupridge_storage_migration_v1';

	/**
	 * Help page anchor explaining how to check and remove the folder.
	 */
	public const HELP_PATH = '/troubleshooting#old-backup-folder';

	/**
	 * Default cap on files visited per scan.
	 */
	private const DEFAULT_MAX_FILES = 100000;

	/**
	 * Wall-clock budget for one scan, in seconds.
	 */
	private const TIME_BUDGET_SECONDS = 5.0;

	/**
	 * Legacy folder (wp-content/backupridge).
	 *
	 * @var string
	 */
	private string $legacy_dir;

	/**
	 * The backup folder in use today.
	 *
	 * @var string
	 */
	private string $active_dir;

	/**
	 * Files visited before the scan stops.
	 *
	 * @var int
	 */
	private int $max_files;

	/**
	 * Constructor.
	 *
	 * @since 1.49.2
	 *
	 * @param string|null $legacy_dir Legacy folder. Default WP_CONTENT_DIR/backupridge.
	 * @param string|null $active_dir Backup folder in use. Default backupridge_get_backups_dir().
	 * @param int         $max_files  Files visited before the scan stops.
	 */
	public function __construct( ?string $legacy_dir = null, ?string $active_dir = null, int $max_files = self::DEFAULT_MAX_FILES ) {
		if ( null === $legacy_dir ) {
			$legacy_dir = \defined( 'WP_CONTENT_DIR' ) ? \WP_CONTENT_DIR . '/backupridge' : '';
		}
		if ( null === $active_dir ) {
			$active_dir = \function_exists( 'backupridge_get_backups_dir' ) ? \backupridge_get_backups_dir() : '';
		}
		$this->legacy_dir = '' !== $legacy_dir ? \rtrim( \wp_normalize_path( $legacy_dir ), '/' ) : '';
		$this->active_dir = '' !== $active_dir ? \rtrim( \wp_normalize_path( $active_dir ), '/' ) : '';
		$this->max_files  = \max( 1, $max_files );
	}

	/**
	 * Daily cron entry point.
	 *
	 * @since 1.49.2
	 *
	 * @return void
	 */
	public static function run_daily_scan(): void {
		try {
			( new self() )->scan();
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'legacy storage scan failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Measure the legacy folder and store the result for the notice and the job log.
	 *
	 * Reports nothing (and clears an older result) when the folder is gone or holds no backup
	 * archive (a leftover index.php, .htaccess or log is not worth a notice), when the backup
	 * folder in use lives inside it, or while the 1.23.13 move has not run yet
	 * or is still running in the background. Never deletes or changes a file.
	 *
	 * @since 1.49.2
	 *
	 * @param int|null $now Scan time (tests). Default time().
	 * @return array{dir: string, bytes: int, files: int, archives: int, truncated: bool, scanned_at: int}|null
	 */
	public function scan( ?int $now = null ): ?array {
		$migration = (string) \get_option( self::MIGRATION_OPTION_KEY, '' );
		if ( '' === $migration || 'scheduled' === $migration ) {
			return null;
		}

		if ( '' === $this->legacy_dir || ! \is_dir( $this->legacy_dir ) || \is_link( $this->legacy_dir ) || $this->active_dir_is_inside_legacy_dir() ) {
			\delete_option( self::OPTION_KEY );
			return null;
		}

		$bytes     = 0;
		$files     = 0;
		$archives  = 0;
		$truncated = false;
		$deadline  = \microtime( true ) + self::TIME_BUDGET_SECONDS;

		// RecursiveDirectoryIterator does not descend into symlinked directories without
		// FOLLOW_SYMLINKS, and symlinked files are skipped below, so nothing outside the
		// folder is counted.
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->legacy_dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY,
			\RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		foreach ( $iterator as $item ) {
			if ( ! $item instanceof \SplFileInfo || $item->isLink() || ! $item->isFile() ) {
				continue;
			}
			if ( $files >= $this->max_files || \microtime( true ) > $deadline ) {
				$truncated = true;
				break;
			}
			++$files;
			$bytes += (int) $item->getSize();
			if ( 'zip' === \strtolower( $item->getExtension() ) ) {
				++$archives;
			}
		}

		if ( 0 === $archives ) {
			\delete_option( self::OPTION_KEY );
			return null;
		}

		$result = [
			'dir'        => $this->legacy_dir,
			'bytes'      => $bytes,
			'files'      => $files,
			'archives'   => $archives,
			'truncated'  => $truncated,
			'scanned_at' => $now ?? \time(),
		];
		\update_option( self::OPTION_KEY, $result, false );
		return $result;
	}

	/**
	 * The last stored scan, or null when there is nothing to report.
	 *
	 * Also null once the measured folder is gone, so the notice and the job-log line go away as
	 * soon as the user removes it as the help page describes, not at the next daily scan. A
	 * cheap is_dir() check; the size is only measured by the daily scan.
	 *
	 * @since 1.49.2
	 *
	 * @return array{dir: string, bytes: int, files: int, archives: int, truncated: bool, scanned_at: int}|null
	 */
	public static function get_last_scan(): ?array {
		$stored = \get_option( self::OPTION_KEY, null );
		if ( ! \is_array( $stored ) || (int) ( $stored['archives'] ?? 0 ) <= 0 ) {
			return null;
		}
		$dir = \is_string( $stored['dir'] ?? null ) ? $stored['dir'] : '';
		if ( '' === $dir || ! \is_dir( $dir ) ) {
			return null;
		}
		return [
			'dir'        => $dir,
			'bytes'      => (int) ( $stored['bytes'] ?? 0 ),
			'files'      => (int) $stored['files'],
			'archives'   => (int) ( $stored['archives'] ?? 0 ),
			'truncated'  => ! empty( $stored['truncated'] ),
			'scanned_at' => (int) ( $stored['scanned_at'] ?? 0 ),
		];
	}

	/**
	 * Human-readable size of the last scan ("at least 13 GB" when the scan was cut short).
	 *
	 * @since 1.49.2
	 *
	 * @param array{bytes: int, truncated: bool} $scan Scan result.
	 * @return string
	 */
	public static function format_size( array $scan ): string {
		$size = \size_format( $scan['bytes'], 1 );
		$size = \is_string( $size ) ? $size : $scan['bytes'] . ' B';
		/* translators: %s: a file size, e.g. "13.2 GB". */
		return $scan['truncated'] ? \sprintf( \__( 'at least %s', 'backupridge' ), $size ) : $size;
	}

	/**
	 * One job-log line about the folder, or null when there is nothing to report.
	 *
	 * @since 1.49.2
	 *
	 * @return string|null
	 */
	public static function describe_for_log(): ?string {
		$scan = self::get_last_scan();
		if ( null === $scan ) {
			return null;
		}
		return \sprintf(
			'Old backups from before 1.23.13: %s in %d file(s) in wp-content/backupridge. Retention does not manage that folder and they were not deleted; see %s',
			self::format_size( $scan ),
			$scan['files'],
			self::help_url()
		);
	}

	/**
	 * Help page explaining how to check and remove the folder.
	 *
	 * @since 1.49.2
	 *
	 * @return string
	 */
	public static function help_url(): string {
		$base = \function_exists( 'backupridge_get_docs_url' ) ? \backupridge_get_docs_url() : 'https://backupridge.com/docs';
		return \rtrim( $base, '/' ) . self::HELP_PATH;
	}

	/**
	 * Whether the backup folder in use is the legacy folder or inside it.
	 *
	 * @return bool
	 */
	private function active_dir_is_inside_legacy_dir(): bool {
		if ( '' === $this->active_dir ) {
			return false;
		}
		return 0 === \strpos( $this->active_dir . '/', $this->legacy_dir . '/' );
	}
}
