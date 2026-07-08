<?php
/**
 * Migration admin page
 *
 * Registers the "Migrate" submenu tab and renders the migration template.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the Migrate admin tab registration and rendering.
 *
 * @since 1.25.0
 */
class MigrationAdminPage {

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'admin_menu', [ $this, 'register_menu_item' ] );
	}

	/**
	 * Add "Migrate" submenu page under the BackupRidge top-level menu.
	 *
	 * Called on admin_menu hook.
	 *
	 * @return void
	 */
	public function register_menu_item(): void {
		\add_submenu_page(
			'backupridge-dashboard',
			\__( 'Migrate', 'backupridge' ),
			\__( 'Migrate', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-migrate',
			[ $this, 'render' ]
		);
	}

	/**
	 * Render the migration tab template.
	 *
	 * @return void
	 */
	public function render(): void {
		$template = \BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/migration.php';
		if ( \is_readable( $template ) ) {
			require $template;
		}
	}
}
