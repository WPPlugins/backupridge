<?php
/**
 * One-time offsite-protection card, shown on the dashboard after a user's first
 * successful backup while no remote storage destination is configured (#311).
 *
 * Rendered only when backupridge_should_show_offsite_card() is true; the caller
 * is responsible for that check.
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

$backupridge_offsite_storage_url = backupridge_get_setup_guide_url( 'storage' );
$backupridge_offsite_upgrade_url = backupridge_get_upgrade_url( 'first-backup-card' );
?>
<div class="backupridge-offsite-card" id="backupridge-offsite-card" role="region" aria-labelledby="backupridge-offsite-card-title">
	<span class="backupridge-offsite-card__icon dashicons dashicons-cloud-upload" aria-hidden="true"></span>
	<div class="backupridge-offsite-card__body">
		<p id="backupridge-offsite-card-title" class="backupridge-offsite-card__title"><?php esc_html_e( 'Your first backup is safe on this server. Now make it safe from this server.', 'backupridge' ); ?></p>
		<p class="backupridge-offsite-card__text">
			<?php esc_html_e( 'Your backup is stored on this server only. Follow the 3-2-1 rule — add an offsite copy so a server problem can never take out your only backup.', 'backupridge' ); ?>
		</p>
		<p class="backupridge-offsite-card__actions">
			<a href="<?php echo esc_url( $backupridge_offsite_storage_url ); ?>" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm"><?php esc_html_e( 'Add remote storage (S3, R2, FTP, SFTP)', 'backupridge' ); ?></a>
			<a href="<?php echo esc_url( $backupridge_offsite_upgrade_url ); ?>" class="backupridge-link" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Or let Pro upload automatically to Google Drive, Dropbox, OneDrive, or Backblaze B2 →', 'backupridge' ); ?>
			</a>
		</p>
	</div>
	<button type="button" class="backupridge-offsite-card__dismiss" id="backupridge-offsite-card-dismiss" aria-label="<?php esc_attr_e( 'Dismiss offsite backup suggestion', 'backupridge' ); ?>">
		<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
	</button>
</div>
