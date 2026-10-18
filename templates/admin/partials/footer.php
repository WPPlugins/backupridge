<?php
/**
 * Shared page footer partial for all BackupRidge admin pages.
 *
 * @package BackupRidge
 * @since 1.1.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="backupridge-page-footer">
	<?php /* translators: %s: plugin version number */ ?>
	<span class="backupridge-version"><?php echo esc_html( sprintf( __( 'BackupRidge v%s', 'backupridge' ), BACKUPRIDGE_VERSION ) ); ?></span>
	<?php if ( backupridge_is_prerelease_build() ) : ?>
		<span class="backupridge-prerelease-badge"><?php esc_html_e( 'Pre-release build', 'backupridge' ); ?></span>
	<?php endif; ?>
	<span class="backupridge-attribution"><?php esc_html_e( 'Built in Norway by Stava Tech', 'backupridge' ); ?></span>
	<a href="<?php echo esc_url( backupridge_get_docs_url() ); ?>" class="backupridge-support-link" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'backupridge' ); ?></a>
	<a href="<?php echo esc_url( backupridge_get_support_url() ); ?>" class="backupridge-support-link" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Support', 'backupridge' ); ?></a>
	<a href="<?php echo esc_url( backupridge_get_changelog_url() ); ?>" class="backupridge-support-link" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'What\'s new', 'backupridge' ); ?></a>
</div>
