<?php
/**
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Class ProDownloadNotice
 *
 * no hint that Pro ships as a separate plugin file. This notice points them at
 * the "Already bought Pro?" download box added to templates/admin/gopro.php.
 * Dismissible, tracked per user, permanent once dismissed.
 *
 * @since 1.43.1
 */
class ProDownloadNotice {

	/**
	 * build check lives in the caller (see AdminPage::maybe_show_pro_download_notice())
	 *
	 * @since 1.43.1
	 *
	 * @return bool
	 */
	public static function should_show(): bool {
		return ! \get_user_meta( \get_current_user_id(), 'backupridge_pro_download_notice_dismissed', true );
	}

	/**
	 * Render the notice. Caller is responsible for the should_show()/capability/
	 * screen checks (see AdminPage::maybe_show_pro_download_notice()).
	 *
	 * @since 1.43.1
	 *
	 * @return void
	 */
	public static function render(): void {
		$download_url = \admin_url( 'admin.php?page=backupridge-gopro' ) . '#backupridge-pro-download-box';
		?>
		<div class="notice notice-info backupridge-pro-download-notice" id="backupridge-pro-download-notice">
			<p>
				<?php esc_html_e( 'Bought Pro?', 'backupridge' ); ?>
				<a href="<?php echo esc_url( $download_url ); ?>"><?php esc_html_e( 'Install the Pro plugin', 'backupridge' ); ?> &rarr;</a>
			</p>
			<p class="backupridge-pro-download-notice__actions">
				<button type="button" class="button-link" data-backupridge-dismiss-pro-download-notice><?php esc_html_e( 'Dismiss', 'backupridge' ); ?></button>
			</p>
		</div>
		<?php
	}
}
