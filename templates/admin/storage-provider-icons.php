<?php
/**
 * Inline SVG icons for storage provider type cards.
 * Full-color logos loaded from assets/icons (official brand assets).
 * FTP and SFTP use full-color SVGs from assets/icons; Local remains inline.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

$backupridge_icon_size = 32;

if ( ! function_exists( 'backupridge_load_provider_icon_svg' ) ) {
	/**
	 * Load full-color SVG from assets/icons and add card class + size.
	 *
	 * @param string $filename SVG filename (e.g. 'google-drive.svg').
	 * @param int    $size     Width/height in pixels.
	 * @return string Inline SVG markup or empty string if file missing.
	 */
	function backupridge_load_provider_icon_svg( $filename, $size = 32 ) {
		// BACKUPRIDGE_PLUGIN_DIR is defined at plugin load (backupridge.php) via
		// plugin_dir_path(); rely on it rather than a brittle dirname(__FILE__, N)
		// assumption about this template's depth below the plugin root.
		if ( ! defined( 'BACKUPRIDGE_PLUGIN_DIR' ) ) {
			return '';
		}
		$icons_dir = BACKUPRIDGE_PLUGIN_DIR . 'assets/icons/';
		$path      = $icons_dir . $filename;
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$svg = file_get_contents( $path );
		if ( $svg === false || $svg === '' ) {
			return '';
		}
		// Strip XML declaration.
		$svg = preg_replace( '/<\?xml[^?]*\?>\s*/i', '', $svg );
		$svg = trim( $svg );
		// Add class and dimensions to root <svg> (preserve existing viewBox and other attributes).
		$svg = preg_replace(
			'/^<svg(\s[^>]*)>/i',
			'<svg$1 class="backupridge-provider-type-card__svg" width="' . (int) $size . '" height="' . (int) $size . '" aria-hidden="true">',
			$svg,
			1
		);
		return $svg;
	}
}

// Full-color logos from assets/icons.
$backupridge_icon_s3      = backupridge_load_provider_icon_svg( 'amazon-s3.svg', $backupridge_icon_size );
$backupridge_icon_r2      = backupridge_load_provider_icon_svg( 'r2.svg', $backupridge_icon_size );
$backupridge_icon_gdrive  = backupridge_load_provider_icon_svg( 'google-drive.svg', $backupridge_icon_size );
$backupridge_icon_dropbox = backupridge_load_provider_icon_svg( 'dropbox.svg', $backupridge_icon_size );
$backupridge_icon_onedrive = backupridge_load_provider_icon_svg( 'onedrive.svg', $backupridge_icon_size );
$backupridge_icon_b2      = backupridge_load_provider_icon_svg( 'backblaze.svg', $backupridge_icon_size );
$backupridge_icon_ftp     = backupridge_load_provider_icon_svg( 'ftp.svg', $backupridge_icon_size );
$backupridge_icon_sftp    = backupridge_load_provider_icon_svg( 'sftp.svg', $backupridge_icon_size );

// Fallbacks if file missing (single-color placeholder).
$backupridge_fallback = '<svg class="backupridge-provider-type-card__svg" viewBox="0 0 24 24" width="' . esc_attr( $backupridge_icon_size ) . '" height="' . esc_attr( $backupridge_icon_size ) . '" aria-hidden="true" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8z"/></svg>';
$GLOBALS['backupridge_fallback'] = $backupridge_fallback;
if ( $backupridge_icon_s3 === '' ) {
	$backupridge_icon_s3 = $backupridge_fallback;
}
if ( $backupridge_icon_r2 === '' ) {
	$backupridge_icon_r2 = $backupridge_fallback;
}
if ( $backupridge_icon_gdrive === '' ) {
	$backupridge_icon_gdrive = $backupridge_fallback;
}
if ( $backupridge_icon_dropbox === '' ) {
	$backupridge_icon_dropbox = $backupridge_fallback;
}
if ( $backupridge_icon_onedrive === '' ) {
	$backupridge_icon_onedrive = $backupridge_fallback;
}
if ( $backupridge_icon_b2 === '' ) {
	$backupridge_icon_b2 = $backupridge_fallback;
}
if ( $backupridge_icon_ftp === '' ) {
	$backupridge_icon_ftp = $backupridge_fallback;
}
if ( $backupridge_icon_sftp === '' ) {
	$backupridge_icon_sftp = $backupridge_fallback;
}

// Local — folder (open-style).
$backupridge_icon_local = '<svg class="backupridge-provider-type-card__svg" viewBox="0 0 24 24" width="' . esc_attr( $backupridge_icon_size ) . '" height="' . esc_attr( $backupridge_icon_size ) . '" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>';

// Store icons in global array for function access.
$GLOBALS['backupridge_provider_icons'] = array(
	's3'      => $backupridge_icon_s3,
	'r2'      => $backupridge_icon_r2,
	'gdrive'  => $backupridge_icon_gdrive,
	'dropbox' => $backupridge_icon_dropbox,
	'onedrive' => $backupridge_icon_onedrive,
	'b2'      => $backupridge_icon_b2,
	'ftp'     => $backupridge_icon_ftp,
	'sftp'    => $backupridge_icon_sftp,
	'local'   => $backupridge_icon_local,
);
// Also store individual variables in $GLOBALS for direct access.
$GLOBALS['backupridge_icon_s3']      = $backupridge_icon_s3;
$GLOBALS['backupridge_icon_r2']      = $backupridge_icon_r2;
$GLOBALS['backupridge_icon_gdrive']  = $backupridge_icon_gdrive;
$GLOBALS['backupridge_icon_dropbox'] = $backupridge_icon_dropbox;
$GLOBALS['backupridge_icon_onedrive'] = $backupridge_icon_onedrive;
$GLOBALS['backupridge_icon_b2']      = $backupridge_icon_b2;
$GLOBALS['backupridge_icon_ftp']     = $backupridge_icon_ftp;
$GLOBALS['backupridge_icon_sftp']    = $backupridge_icon_sftp;
$GLOBALS['backupridge_icon_local']   = $backupridge_icon_local;

if ( ! function_exists( 'backupridge_get_provider_icon' ) ) {
	/**
	 * Get icon SVG for a storage provider type.
	 *
	 * @param string $type Provider type (s3, r2, gdrive, dropbox, onedrive, b2, ftp, sftp, local).
	 * @return string Icon SVG markup.
	 */
	function backupridge_get_provider_icon( $type ) {
		$type = strtolower( $type );
		// First try to get from $GLOBALS array (set after icons are defined).
		if ( isset( $GLOBALS['backupridge_provider_icons'][ $type ] ) && $GLOBALS['backupridge_provider_icons'][ $type ] !== '' ) {
			return $GLOBALS['backupridge_provider_icons'][ $type ];
		}
		// Fallback: try to access variables directly via $GLOBALS (in case array wasn't set yet).
		$var_map = array(
			's3'      => 'backupridge_icon_s3',
			'r2'      => 'backupridge_icon_r2',
			'gdrive'  => 'backupridge_icon_gdrive',
			'dropbox' => 'backupridge_icon_dropbox',
			'onedrive' => 'backupridge_icon_onedrive',
			'b2'      => 'backupridge_icon_b2',
			'ftp'     => 'backupridge_icon_ftp',
			'sftp'    => 'backupridge_icon_sftp',
			'local'   => 'backupridge_icon_local',
		);
		if ( isset( $var_map[ $type ] ) && isset( $GLOBALS[ $var_map[ $type ] ] ) && $GLOBALS[ $var_map[ $type ] ] !== '' ) {
			return $GLOBALS[ $var_map[ $type ] ];
		}
		// Final fallback.
		if ( isset( $GLOBALS['backupridge_fallback'] ) && $GLOBALS['backupridge_fallback'] !== '' ) {
			return $GLOBALS['backupridge_fallback'];
		}
		return '';
	}
}
