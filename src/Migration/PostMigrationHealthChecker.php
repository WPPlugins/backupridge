<?php
/**
 * Post-migration health checker
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Runs post-migration health checks on the destination site.
 *
 * Each check returns:
 *   - name    (string) machine-readable identifier
 *   - status  (string) 'pass' | 'warn' | 'fail' | 'skip'
 *   - message (string) human-readable result
 *
 * @since 1.25.0
 */
class PostMigrationHealthChecker {

	/**
	 * Run all post-migration checks and return results.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function run(): array {
		$results = [];

		$results[] = $this->check_site_response();
		$results[] = $this->check_admin_response();
		$results[] = $this->check_db_integrity();
		$results[] = $this->check_active_plugins();

		return $results;
	}

	/**
	 * Return true if any check has status 'fail'.
	 *
	 * @param array<int,array<string,string>> $results Results from run().
	 * @return bool
	 */
	public function has_critical_failures( array $results ): bool {
		foreach ( $results as $result ) {
			if ( 'fail' === ( $result['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Individual checks
	// -------------------------------------------------------------------------

	/**
	 * Check that the site front-end returns a 2xx or 3xx response.
	 *
	 * @return array<string,string>
	 */
	private function check_site_response(): array {
		$url = function_exists( 'home_url' ) ? \home_url() : '';
		if ( '' === $url ) {
			return [ 'name' => 'site_response', 'status' => 'skip', 'message' => 'home_url() not available.' ];
		}

		$response = \wp_remote_get( $url, [ 'timeout' => 15, 'redirection' => 5 ] );
		if ( \is_wp_error( $response ) ) {
			return [
				'name'    => 'site_response',
				'status'  => 'warn',
				'message' => 'Could not reach site front-end: ' . $response->get_error_message(),
			];
		}

		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 400 ) {
			return [ 'name' => 'site_response', 'status' => 'pass', 'message' => sprintf( 'Front-end returned HTTP %d.', $code ) ];
		}

		return [
			'name'    => 'site_response',
			'status'  => 'warn',
			'message' => sprintf( 'Front-end returned unexpected HTTP %d.', $code ),
		];
	}

	/**
	 * Check that the WordPress admin URL returns a 2xx or 3xx response.
	 *
	 * @return array<string,string>
	 */
	private function check_admin_response(): array {
		$url = function_exists( 'admin_url' ) ? \admin_url() : '';
		if ( '' === $url ) {
			return [ 'name' => 'admin_response', 'status' => 'skip', 'message' => 'admin_url() not available.' ];
		}

		$response = \wp_remote_get( $url, [ 'timeout' => 15, 'redirection' => 5 ] );
		if ( \is_wp_error( $response ) ) {
			return [
				'name'    => 'admin_response',
				'status'  => 'warn',
				'message' => 'Could not reach admin: ' . $response->get_error_message(),
			];
		}

		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 400 ) {
			return [ 'name' => 'admin_response', 'status' => 'pass', 'message' => sprintf( 'Admin returned HTTP %d.', $code ) ];
		}

		return [
			'name'    => 'admin_response',
			'status'  => 'warn',
			'message' => sprintf( 'Admin returned unexpected HTTP %d.', $code ),
		];
	}

	/**
	 * Check basic database integrity (post count, blogname, active_plugins).
	 *
	 * @return array<string,string>
	 */
	private function check_db_integrity(): array {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return [ 'name' => 'db_integrity', 'status' => 'skip', 'message' => 'Database not available.' ];
		}

		$issues = [];

		// Check post count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Post-migration health check immediately after restore; WP object cache is stale and wp_count_posts() would return zero.
		$post_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		if ( 0 === $post_count ) {
			$issues[] = 'No posts found in database.';
		}

		// Check blogname is set.
		$blogname = \get_option( 'blogname', '' );
		if ( '' === $blogname ) {
			$issues[] = 'blogname option is empty.';
		}

		// Check active plugins option exists.
		$active_plugins = \get_option( 'active_plugins', null );
		if ( null === $active_plugins ) {
			$issues[] = 'active_plugins option is missing.';
		}

		if ( ! empty( $issues ) ) {
			return [
				'name'    => 'db_integrity',
				'status'  => 'warn',
				'message' => implode( ' ', $issues ),
			];
		}

		return [
			'name'    => 'db_integrity',
			'status'  => 'pass',
			'message' => sprintf( 'Database OK: %d posts, blogname set, active_plugins present.', $post_count ),
		];
	}

	/**
	 * Check that at least one plugin is active after migration.
	 *
	 * @return array<string,string>
	 */
	private function check_active_plugins(): array {
		$active = (array) \get_option( 'active_plugins', [] );

		if ( empty( $active ) ) {
			return [
				'name'    => 'active_plugins',
				'status'  => 'warn',
				'message' => 'No active plugins found after migration.',
			];
		}

		return [
			'name'    => 'active_plugins',
			'status'  => 'pass',
			'message' => sprintf( '%d plugin(s) active.', count( $active ) ),
		];
	}
}
