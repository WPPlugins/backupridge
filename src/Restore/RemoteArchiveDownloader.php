<?php
/**
 * Downloads backup archives from a remote storage provider for restore (REST-F-002).
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Temp directory cleanup for downloaded archive.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Storage\StorageManager;
use BackupRidge\Progress\LogManager;

/**
 * Downloads job archives from a chosen storage provider to local temp for restore.
 *
 * @since 1.0.0
 */
class RemoteArchiveDownloader {

	/**
	 * Storage manager (for provider instantiation).
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Log manager.
	 *
	 * @var LogManager
	 */
	private LogManager $log_manager;

	/**
	 * Plugin base directory.
	 *
	 * @var string
	 */
	private string $backupridge_dir;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param StorageManager $storage_manager Storage manager.
	 * @param LogManager     $log_manager    Log manager.
	 * @param string         $backupridge_dir        Plugin base directory (e.g. wp-content/backupridge).
	 */
	public function __construct( StorageManager $storage_manager, LogManager $log_manager, string $backupridge_dir ) {
		$this->storage_manager = $storage_manager;
		$this->log_manager     = $log_manager;
		$this->backupridge_dir = $backupridge_dir;
	}

	/**
	 * Download archives from the given provider to a local temp directory.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job         Job data (remote_archives, manifest.checksums, id).
	 * @param string               $provider_id Provider ID to download from.
	 * @param callable|null        $on_progress Optional. Progress callback (downloaded_bytes, total_bytes, file_index, file_count).
	 * @return array<int, string> Local temp paths of downloaded archives (same order as job['archives']).
	 * @throws \RuntimeException If provider not found, remote_archives missing, or download/checksum fails.
	 * @throws \Throwable Rethrown from provider or filesystem operations.
	 */
	public function download( array $job, string $provider_id, ?callable $on_progress = null ): array {
		$remote_paths = $job['remote_archives'][ $provider_id ] ?? null;
		if ( ! is_array( $remote_paths ) || empty( $remote_paths ) ) {
			throw new \RuntimeException(
				__( 'No remote archive paths found for this backup and storage.', 'backupridge' )
			);
		}

		$providers = $this->storage_manager->get_configured_providers();
		$config    = $providers[ $provider_id ] ?? null;
		if ( null === $config ) {
			if ( 'local' === $provider_id ) {
				$config = [
					'type'        => 'local',
					'enabled'     => true,
					'config'      => [],
					'remote_path' => '/backups',
				];
			} else {
				throw new \RuntimeException(
					__( 'Storage provider not found.', 'backupridge' )
				);
			}
		}

		$job_id       = $job['id'] ?? '';
		$extract_base = $this->backupridge_dir . '/tmp/restore-download-' . preg_replace( '/[^a-zA-Z0-9_-]/', '_', $job_id );
		if ( ! is_dir( $extract_base ) ) {
			wp_mkdir_p( $extract_base );
		}

		$manifest    = $job['manifest'] ?? [];
		$checksums   = $manifest['checksums'] ?? [];
		$local_paths = [];
		$downloaded  = 0;
		$file_count  = count( $remote_paths );

		try {
			$provider = $this->storage_manager->instantiate_provider( $config );

			foreach ( $remote_paths as $index => $remote_path ) {
				$basename   = basename( $remote_path );
				$local_path = $extract_base . '/' . $basename;

				if ( is_callable( $on_progress ) ) {
					$on_progress( 0, 0, $index, $file_count );
				}
				$ok = $provider->download_file( $remote_path, $local_path );
				if ( ! $ok ) {
					$this->cleanup_download_dir( $extract_base );
					throw new \RuntimeException(
						sprintf(
							/* translators: %s: remote path or filename */
							__( 'Failed to download archive: %s', 'backupridge' ),
							$basename
						)
					);
				}

				$local_paths[] = $local_path;

				if ( is_array( $checksums ) && isset( $checksums[ $basename ] ) ) {
					if ( ! is_readable( $local_path ) ) {
						$this->cleanup_download_dir( $extract_base );
						throw new \RuntimeException(
							__( 'Downloaded file is not readable for checksum verification.', 'backupridge' )
						);
					}
					$hash = hash_file( 'sha256', $local_path );
					if ( false === $hash || $hash !== $checksums[ $basename ] ) {
						$this->cleanup_download_dir( $extract_base );
						throw new \RuntimeException(
							sprintf(
								/* translators: %s: filename */
								__( 'Checksum verification failed for downloaded file: %s', 'backupridge' ),
								$basename
							)
						);
					}
				} else {
					// A part absent from the map is downloaded unverified rather than failing the
					// restore (older manifests predate the map, and a usable backup beats none).
					// It is logged so an incomplete map (#601) is not silently indistinguishable
					// from a verified one — the manifest's checksums_complete flag says the same.
					$this->log_manager->log(
						$job_id,
						'warning',
						sprintf(
							/* translators: %s: filename */
							__( 'Downloaded %s without checksum verification: the backup manifest has no checksum for this part.', 'backupridge' ),
							$basename
						)
					);
				}

				++$downloaded;
				if ( is_callable( $on_progress ) ) {
					$bytes = file_exists( $local_path ) ? filesize( $local_path ) : 0;
					$on_progress( $bytes, 0, $index, $file_count );
				}
			}

			$this->log_manager->log( $job_id, 'info', sprintf( 'Downloaded %d archive(s) from provider %s.', $downloaded, $provider_id ) );
			return $local_paths;
		} catch ( \Throwable $e ) {
			$this->cleanup_download_dir( $extract_base );
			throw $e;
		}
	}

	/**
	 * Remove a download temp directory and its contents.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function cleanup_download_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( $dir . '/*', GLOB_MARK );
		if ( false !== $files ) {
			foreach ( $files as $file ) {
				if ( is_dir( $file ) ) {
					$this->cleanup_download_dir( rtrim( $file, '/\\' ) );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup temp download.
					@unlink( $file );
				}
			}
		}
		@rmdir( $dir );
	}
}
