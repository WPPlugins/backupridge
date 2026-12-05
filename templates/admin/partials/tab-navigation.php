<?php
/**
 * Admin tab navigation.
 *
 * @package BackupRidge
 * @since 1.24.0
 */

defined( 'ABSPATH' ) || exit;

$backupridge_current_page = '';
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin menu slug from URL; capability enforced by registered submenu callbacks.
if ( isset( $_GET['page'] ) ) {
	$backupridge_current_page = sanitize_key( wp_unslash( $_GET['page'] ) );
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended

$backupridge_tabs = array(
	'backupridge-dashboard' => __( 'Dashboard', 'backupridge' ),
	'backupridge-settings'  => __( 'Settings', 'backupridge' ),
	'backupridge-migrate'   => __( 'Migrate', 'backupridge' ),
	'backupridge-storage'   => __( 'Remote Storage', 'backupridge' ),
	'backupridge-logs'      => __( 'Logs', 'backupridge' ),
);

$backupridge_pro_tab = 'backupridge-gopro';
$backupridge_tabs[ $backupridge_pro_tab ] = __( 'Pro', 'backupridge' );
$backupridge_help_url = backupridge_get_page_docs_url( $backupridge_current_page );
?>
<div class="backupridge-tab-bar">
<nav class="backupridge-tab-nav" aria-label="<?php esc_attr_e( 'BackupRidge pages', 'backupridge' ); ?>">
	<?php foreach ( $backupridge_tabs as $backupridge_slug => $backupridge_label ) : ?>
		<a
			href="<?php echo esc_url( admin_url( 'admin.php?page=' . $backupridge_slug ) ); ?>"
			class="backupridge-tab-nav__link<?php echo ( $backupridge_current_page === $backupridge_slug ) ? ' is-active' : ''; ?>"
			<?php echo ( $backupridge_current_page === $backupridge_slug ) ? 'aria-current="page"' : ''; ?>
		>
			<?php echo esc_html( $backupridge_label ); ?>
		</a>
	<?php endforeach; ?>
</nav>
<a
	href="<?php echo esc_url( $backupridge_help_url ); ?>"
	class="backupridge-tab-bar__help"
	target="_blank"
	rel="noopener noreferrer"
>
	<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
	<?php esc_html_e( 'Help', 'backupridge' ); ?>
	<span class="screen-reader-text"><?php esc_html_e( '(opens the help page for this screen in a new tab)', 'backupridge' ); ?></span>
</a>
</div>

<dialog id="backupridge-command-palette" class="backupridge-command-palette" aria-labelledby="backupridge-command-palette-title">
	<div class="backupridge-command-palette__panel">
		<h2 id="backupridge-command-palette-title" class="backupridge-command-palette__title"><?php esc_html_e( 'Quick navigation', 'backupridge' ); ?></h2>
		<p class="backupridge-command-palette__hint backupridge-text-secondary"><?php esc_html_e( 'Keyboard shortcut: Ctrl+K or ⌘K. Type to filter.', 'backupridge' ); ?></p>
		<?php if ( 'backupridge-dashboard' === $backupridge_current_page ) : ?>
			<p class="backupridge-command-palette__hint backupridge-text-secondary"><?php esc_html_e( 'Dashboard: press ? for more shortcuts.', 'backupridge' ); ?></p>
		<?php endif; ?>
		<?php if ( 'backupridge-settings' === $backupridge_current_page ) : ?>
			<p class="backupridge-command-palette__actions-top">
				<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-command-palette-focus-search">
					<?php esc_html_e( 'Search settings', 'backupridge' ); ?>
				</button>
			</p>
		<?php endif; ?>
		<label class="screen-reader-text" for="backupridge-command-palette-search"><?php esc_html_e( 'Filter commands', 'backupridge' ); ?></label>
		<input
			type="search"
			id="backupridge-command-palette-search"
			class="backupridge-command-palette__search backupridge-input"
			autocomplete="off"
			placeholder="<?php esc_attr_e( 'Type to filter…', 'backupridge' ); ?>"
		/>
		<div id="backupridge-command-palette-results" class="backupridge-command-palette__results" role="listbox" aria-labelledby="backupridge-command-palette-title"></div>
		<p id="backupridge-command-palette-empty" class="backupridge-command-palette__empty backupridge-text-secondary" hidden><?php esc_html_e( 'No matching commands.', 'backupridge' ); ?></p>
		<p class="backupridge-command-palette__footer">
			<button type="button" class="backupridge-btn backupridge-btn--ghost" data-backupridge-close-command-palette><?php esc_html_e( 'Close', 'backupridge' ); ?></button>
		</p>
	</div>
</dialog>
