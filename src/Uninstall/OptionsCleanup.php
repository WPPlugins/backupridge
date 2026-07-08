<?php
/**
 * Uninstall options cleanup helpers.
 *
 * @package BackupRidge
 * @since 1.23.13
 */

namespace BackupRidge\Uninstall;

defined( 'ABSPATH' ) || exit;

/**
 * Handle uninstall option cleanup queries.
 */
class OptionsCleanup {

	/**
	 * Delete plugin-scoped options for the current blog.
	 *
	 * @since 1.23.13
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 * @return void
	 */
	public static function delete_options_for_current_blog( \wpdb $wpdb ): void {
		$like_pattern = $wpdb->esc_like( 'backupridge_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup query.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like_pattern
			)
		);
		// Invalidate option caches after direct SQL delete so subsequent reads reflect removal.
		if ( \function_exists( 'wp_cache_delete' ) ) {
			\wp_cache_delete( 'alloptions', 'options' );
			\wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
