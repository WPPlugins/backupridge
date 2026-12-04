<?php
/**
 * Plugin Name: BackupRidge
 * Plugin URI: https://backupridge.com
 * Description: Reliable WordPress backup plugin with resumable backups and remote storage
 * Version: 1.50.0
 * Author: Stava Tech
 * Author URI: https://stavatech.no
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: backupridge
 * Domain Path: /languages
 * Requires at least: 6.7
 * Requires PHP: 8.0
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

// Define plugin constants.
define( 'BACKUPRIDGE_VERSION', '1.50.0' );
define( 'BACKUPRIDGE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BACKUPRIDGE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BACKUPRIDGE_PLUGIN_FILE', __FILE__ );
define( 'BACKUPRIDGE_DOCS_URL', 'https://backupridge.com/docs' );
// Set BACKUPRIDGE_DEBUG to true in wp-config.php to enable diagnostic logging (resumption, cron, archive parts) to the PHP error log.
if ( ! defined( 'BACKUPRIDGE_DEBUG' ) ) {
	define( 'BACKUPRIDGE_DEBUG', ( defined( 'WP_DEBUG' ) && \WP_DEBUG ) );
}

register_activation_hook(
	BACKUPRIDGE_PLUGIN_FILE,
	static function (): void {
		update_option( 'backupridge_show_welcome_notice', true, false );
		// First-activation timestamp for conversion-moment gating (#311, e.g. the
		// WP.org review request's "≥14 days since activation" condition). add_option()
		// is a no-op if it already exists, so reactivating never resets the clock.
		add_option( 'backupridge_activated_at', time(), '', false );
		// Prevent automatic backups from starting immediately after install/upgrade (slow hosts can stall).
		set_transient( 'backupridge_install_upgrade_cooldown', time(), 300 );
		// Ensure a real encryption key exists for credential storage.
		\BackupRidge\Utils\Security::ensure_key();
		// Harden the data directories against direct web access (C-1) on first activation.
		if ( \function_exists( 'backupridge_harden_data_dirs' ) ) {
			\backupridge_harden_data_dirs();
			\update_option( 'backupridge_data_dirs_hardened', BACKUPRIDGE_VERSION, false );
		}
		// A brand-new site starts with scheduled success mail off (#1348); a no-op when
		// settings already exist, so updating and reactivating sites keep their mail.
		\BackupRidge\Admin\SettingsManager::mark_fresh_install();
		// Re-arm cron from the already-persisted settings (#1395): Deactivator::run() clears
		// every plugin cron event on deactivation, and nothing else re-arms them, so a
		// schedule that was active before a deactivate/reactivate cycle (most commonly a
		// re-save Settings. Plugin::get_instance()->init() below has already run by the time
		// this closure fires (WordPress includes the whole plugin file before triggering the
		// activation hook action), so Plugin::get_scheduler() is available here.
		\BackupRidge\Core\Activator::run();
	}
);

register_deactivation_hook(
	BACKUPRIDGE_PLUGIN_FILE,
	static function (): void {
		require_once BACKUPRIDGE_PLUGIN_DIR . 'vendor/autoload.php';
		\BackupRidge\Core\Deactivator::run();
	}
);

// Load plugin on all requests so resumption can be triggered from any page load or REST cron-trigger URL (CORE-F-033).
require_once BACKUPRIDGE_PLUGIN_DIR . 'vendor/autoload.php';
require_once BACKUPRIDGE_PLUGIN_DIR . 'src/functions.php';


require_once BACKUPRIDGE_PLUGIN_DIR . 'src/Core/Plugin.php';
BackupRidge\Core\Plugin::get_instance()->init();

// Run settings migrations on admin load so user settings survive plugin updates.
add_action( 'admin_init', [ \BackupRidge\Admin\SettingsManager::class, 'maybe_migrate' ] );
