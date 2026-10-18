<?php
/**
 * Archive availability checker for restore (REST-F-002).
 *
 * Determines which sources (local, remote providers) have a backup's archives
 * available for restore.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Checks which sources have a backup's archives available.
 *
 * @since 1.0.0
 */
class ArchiveAvailability {

	/**
	 * Check availability of a job's archives from local and remote sources.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job                    Job data (archives, remote_archives).
	 * @param array<string, mixed> $configured_providers   Providers from settings (id => config with enabled).
	 * @param string|null          $upload_dir             Optional uploads directory to detect uploaded backup sets.
	 * @return ArchiveAvailabilityResult
	 */
	public function check( array $job, array $configured_providers, ?string $upload_dir = null ): ArchiveAvailabilityResult {
		$archives = $job['archives'] ?? [];
		if ( ! is_array( $archives ) ) {
			$archives = [];
		}

		$missing_local_paths = [];
		$readable_count      = 0;
		foreach ( $archives as $path ) {
			if ( ! is_string( $path ) ) {
				continue;
			}
			if ( is_readable( $path ) ) {
				++$readable_count;
			} else {
				$missing_local_paths[] = $path;
			}
		}

		$archive_count   = count( array_filter( $archives, 'is_string' ) );
		$local_available = $archive_count > 0 && $readable_count === $archive_count;
		$local_partial   = $readable_count > 0 && $readable_count < $archive_count;

		$remote_archives = $job['remote_archives'] ?? [];
		if ( ! is_array( $remote_archives ) ) {
			$remote_archives = [];
		}

		$remote_available = [];
		foreach ( $remote_archives as $provider_id => $paths ) {
			if ( ! is_array( $paths ) || empty( $paths ) ) {
				$remote_available[ $provider_id ] = false;
				continue;
			}
			$config = $configured_providers[ $provider_id ] ?? null;
			if ( null === $config || ! ( $config['enabled'] ?? true ) ) {
				$remote_available[ $provider_id ] = false;
				continue;
			}
			// this build, so the restore/download would throw mid-flight (#1389).
			if ( ! \BackupRidge\Storage\StorageManager::is_provider_type_usable( (string) ( $config['type'] ?? '' ) ) ) {
				$remote_available[ $provider_id ] = false;
				continue;
			}
			// Provider is configured, enabled, has a usable type, and has remote paths for this job.
			$remote_available[ $provider_id ] = true;
		}

		$any_remote           = ! empty( array_filter( $remote_available ) );
		$any_source_available = $local_available || $any_remote;

		$uploaded_available = false;
		if ( null !== $upload_dir && is_dir( $upload_dir ) && is_readable( $upload_dir ) ) {
			$finalizer          = new UploadFinalizer();
			$sets               = $finalizer->finalize( $upload_dir );
			$uploaded_available = [] !== $sets;
		}

		return new ArchiveAvailabilityResult(
			$local_available,
			$local_partial,
			$remote_available,
			$any_source_available,
			$missing_local_paths,
			$uploaded_available
		);
	}
}
