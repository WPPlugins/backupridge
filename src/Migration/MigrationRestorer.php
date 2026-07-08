<?php
/**
 * Migration restorer
 *
 * Thin wrapper around RestoreEngine that sets migration-specific options:
 * always applies URL search-replace, adds upload-path replacement, and runs
 * PostMigrationHealthChecker after the restore completes.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the source_options array consumed by RestoreEngine::run() and
 * provides helpers for URL normalization used during migration.
 *
 * @since 1.25.0
 */
class MigrationRestorer {

	/**
	 * Build the source_options array for RestoreEngine::run().
	 *
	 * Sets:
	 * - source        => 'upload'         (use the assembled archive on disk)
	 * - search_replace => true            (always run URL search-replace)
	 * - old_site_url  => $old_url         (source URL to replace)
	 * - new_site_url  => $new_url         (destination URL to insert)
	 * - is_migration  => true             (flag for migration-specific behaviour)
	 *
	 * @param string $old_url Source site URL (may be empty when unknown).
	 * @param string $new_url Destination site URL.
	 * @return array<string,mixed>
	 */
	public static function build_source_options( string $old_url, string $new_url ): array {
		return [
			'source'         => 'upload',
			'search_replace' => true,
			'old_site_url'   => self::normalize_url( $old_url ),
			'new_site_url'   => self::normalize_url( $new_url ),
			'is_migration'   => true,
		];
	}

	/**
	 * Remove trailing slash from a URL.
	 *
	 * Consistent with how WordPress stores siteurl/home: no trailing slash.
	 *
	 * @param string $url URL to normalize.
	 * @return string
	 */
	public static function normalize_url( string $url ): string {
		return rtrim( $url, '/' );
	}
}
