<?php
/**
 * Migration import pointer card partial
 *
 * Points users who want to import a backup package exported from another
 * site at the Dashboard's existing "Import Backup" flow, which already
 * handles split (multi-part) archives and replaces source URLs
 * automatically on restore. Replaces the old, unwired "Import Migration
 * Package" wizard (#711/#712) — that markup had no JS driver and no
 * backend entry point, and duplicated functionality Import Backup +
 * Restore already provide.
 *
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="backupridge-migration-import-pointer backupridge-card" id="backupridge-migration-import-pointer">
	<h2 class="backupridge-card__title">
		<span class="dashicons dashicons-upload" aria-hidden="true"></span>
		<?php esc_html_e( 'Importing a Package from Another Site?', 'backupridge' ); ?>
	</h2>
	<p class="backupridge-card__description">
		<?php esc_html_e( 'Upload the backup archive exported from the other site using Import Backup on the Dashboard, then restore it. Split (multi-part) archives are supported, and the old site\'s URLs are automatically replaced with this site\'s URL during restore.', 'backupridge' ); ?>
	</p>
	<p>
		<a
			href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-dashboard' ) ); ?>"
			class="backupridge-btn backupridge-btn--secondary"
			id="backupridge-migration-import-pointer-link"
		>
			<?php esc_html_e( 'Go to Dashboard', 'backupridge' ); ?>
			<span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
		</a>
	</p>
</section>
