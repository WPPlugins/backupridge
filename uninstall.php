<?php
/**
 * Uninstall handler for BackupRidge.
 *
 * Always clears scheduled cron events. Options (backupridge_*) and plugin data
 * directories (legacy wp-content/backupridge and uploads/backupridge) are only
 * removed when the persisted 'delete_data_on_uninstall' setting is true for the
 * blog being processed; otherwise settings and local backups are left in place.
 * When that setting is true and 'delete_remote_backups_on_uninstall' is also true,
 * every file on every configured remote storage destination is deleted too (best-effort,
 * before options are wiped since credentials live there); remote backups are otherwise
 * never touched, matching WP.org guidance to keep other services' data outside plugin
 * scope by default.
 *
 * @package BackupRidge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Uninstall must remove plugin data directory and files.
require_once __DIR__ . '/src/Uninstall/OptionsCleanup.php';

global $wpdb;

/**
 * Whether the current blog's persisted settings opt into full data removal on uninstall.
 *
 * Defaults to false (data survives) if the settings option is missing or malformed,
 * matching SettingsManager's own default for 'delete_data_on_uninstall'.
 *
 * @return bool
 */
$backupridge_should_delete_data_for_current_site = static function (): bool {
	$backupridge_settings = get_option( 'backupridge_settings', array() );
	return is_array( $backupridge_settings ) && ! empty( $backupridge_settings['delete_data_on_uninstall'] );
};

/**
 * Whether the current blog also opted into wiping remote-storage backups on uninstall.
 *
 * Independent, off-by-default opt-in (#826): only meaningful when
 * $backupridge_should_delete_data_for_current_site() is also true -- checking "delete all data
 * on uninstall" alone must not touch the offsite/DR copy.
 *
 * @return bool
 */
$backupridge_should_delete_remote_backups_for_current_site = static function (): bool {
	$backupridge_settings = get_option( 'backupridge_settings', array() );
	return is_array( $backupridge_settings ) && ! empty( $backupridge_settings['delete_remote_backups_on_uninstall'] );
};

/**
 * Best-effort delete every file from every configured remote storage provider for the
 * current blog. Must run before OptionsCleanup wipes 'backupridge_settings', since
 * provider credentials (storage_providers) live there.
 *
 * @return void
 */
$backupridge_delete_remote_backups_for_current_site = static function (): void {
	$backupridge_autoload = __DIR__ . '/vendor/autoload.php';
	if ( ! file_exists( $backupridge_autoload ) ) {
		return;
	}
	require_once $backupridge_autoload;
	if ( ! class_exists( \BackupRidge\Storage\StorageManager::class ) ) {
		return;
	}
	$backupridge_storage_manager = \BackupRidge\Storage\StorageManager::create_minimal();
	if ( null !== $backupridge_storage_manager ) {
		$backupridge_storage_manager->delete_all_files_for_configured_providers();
	}
};

/**
 * Remove a backupridge data directory if it exists and lies under the expected parent root.
 *
 * @param string $backupridge_dir Absolute path to .../backupridge.
 * @param string $parent_root     Absolute path that must prefix the directory (e.g. WP_CONTENT_DIR or uploads basedir).
 * @return void
 */
$backupridge_remove_dir_if_safe = static function ( string $backupridge_dir, string $parent_root ): void {
	if ( '' === $backupridge_dir || '' === $parent_root || ! is_dir( $backupridge_dir ) ) {
		return;
	}
	$rp_dir = realpath( $backupridge_dir );
	$rp_par = realpath( $parent_root );
	if ( false === $rp_dir || false === $rp_par ) {
		return;
	}
	$rp_dir_slash = trailingslashit( $rp_dir );
	$rp_par_slash = trailingslashit( $rp_par );
	if ( strpos( $rp_dir_slash, $rp_par_slash ) !== 0 ) {
		return;
	}

	// Use WP_Filesystem when available so deletion works on constrained hosts.
	if ( function_exists( 'WP_Filesystem' ) ) {
		WP_Filesystem();
		global $wp_filesystem;
		if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) ) {
			$wp_filesystem->rmdir( $rp_dir, true );
		}
		return;
	}

	// Fallback: recursive delete with standard PHP (no plugin classes).
	$backupridge_iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $rp_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $backupridge_iterator as $backupridge_item ) {
		if ( $backupridge_item->isDir() ) {
			rmdir( $backupridge_item->getRealPath() );
		} else {
			unlink( $backupridge_item->getRealPath() );
		}
	}
	rmdir( $rp_dir );
};

/**
 * Remove the current blog's backupridge data directories (legacy wp-content/backupridge
 * and uploads/backupridge, which holds local backup archives).
 *
 * @return void
 */
$backupridge_remove_data_dirs_for_current_site = static function () use ( $backupridge_remove_dir_if_safe ): void {
	$backupridge_dirs = array();
	if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
		$backupridge_dirs[] = array(
			'dir'  => WP_CONTENT_DIR . '/backupridge',
			'root' => WP_CONTENT_DIR,
		);
	}
	if ( function_exists( 'wp_upload_dir' ) ) {
		$backupridge_upload = wp_upload_dir();
		if ( empty( $backupridge_upload['error'] ) && ! empty( $backupridge_upload['basedir'] ) ) {
			$backupridge_dirs[] = array(
				'dir'  => $backupridge_upload['basedir'] . '/backupridge',
				'root' => $backupridge_upload['basedir'],
			);
		}
	}

	foreach ( $backupridge_dirs as $backupridge_entry ) {
		$backupridge_remove_dir_if_safe( $backupridge_entry['dir'], $backupridge_entry['root'] );
	}
};

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
	$backupridge_site_ids = get_sites(
		array(
			'fields' => 'ids',
		)
	);
	foreach ( $backupridge_site_ids as $backupridge_site_id ) {
		switch_to_blog( (int) $backupridge_site_id );
		if ( $backupridge_should_delete_data_for_current_site() ) {
			if ( $backupridge_should_delete_remote_backups_for_current_site() ) {
				$backupridge_delete_remote_backups_for_current_site();
			}
			\BackupRidge\Uninstall\OptionsCleanup::delete_options_for_current_blog( $wpdb );
			$backupridge_remove_data_dirs_for_current_site();
		}
		restore_current_blog();
	}
} elseif ( $backupridge_should_delete_data_for_current_site() ) {
	if ( $backupridge_should_delete_remote_backups_for_current_site() ) {
		$backupridge_delete_remote_backups_for_current_site();
	}
	\BackupRidge\Uninstall\OptionsCleanup::delete_options_for_current_blog( $wpdb );
	$backupridge_remove_data_dirs_for_current_site();
}

// Clear all scheduled cron events for BackupRidge hooks that are always scheduled without args.
$backupridge_cron_hooks = array(
	'backupridge_main_backup',
	'backupridge_cleanup',
	'backupridge_health_check',
	'backupridge_cleanup_upload_parts',
	'backupridge_backup_watchdog',
);
foreach ( $backupridge_cron_hooks as $backupridge_hook ) {
	wp_clear_scheduled_hook( $backupridge_hook );
}

// backupridge_backup_resume and backupridge_backup_monitor are always scheduled with
// job-specific args (job ID, resumption count). wp_clear_scheduled_hook() matches on
// hook name AND args together, so calling it with no args (as above) would silently
// leave every real-world instance of these two hooks in place. Sweep the cron array
// directly and remove any event for these hooks regardless of args.
if ( function_exists( '_get_cron_array' ) && function_exists( '_set_cron_array' ) ) {
	$backupridge_args_hooks = array( 'backupridge_backup_resume', 'backupridge_backup_monitor' );
	$backupridge_cron       = _get_cron_array();
	if ( is_array( $backupridge_cron ) ) {
		$backupridge_cron_changed = false;
		foreach ( $backupridge_cron as $backupridge_ts => $backupridge_hooks ) {
			foreach ( $backupridge_args_hooks as $backupridge_args_hook ) {
				if ( ! isset( $backupridge_hooks[ $backupridge_args_hook ] ) ) {
					continue;
				}
				unset( $backupridge_cron[ $backupridge_ts ][ $backupridge_args_hook ] );
				$backupridge_cron_changed = true;
			}
			if ( empty( $backupridge_cron[ $backupridge_ts ] ) ) {
				unset( $backupridge_cron[ $backupridge_ts ] );
			}
		}
		if ( $backupridge_cron_changed ) {
			_set_cron_array( $backupridge_cron );
		}
	}
}
