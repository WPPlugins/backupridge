<?php
/**
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap backupridge-wrap">
	<a class="backupridge-skip-link" href="#backupridge-page-content"><?php esc_html_e( 'Skip to content', 'backupridge' ); ?></a>
	<header class="backupridge-page-header">
		<h1 class="backupridge-page-title">
			<?php backupridge_render_logo_icon(); ?>
			<?php esc_html_e( 'BackupRidge Pro', 'backupridge' ); ?>
			<?php backupridge_render_tier_badge(); ?>
		</h1>
		<?php backupridge_render_header_cta(); ?>
	</header>
	<hr class="wp-header-end">
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/tab-navigation.php'; ?>

	<div id="backupridge-page-content" class="backupridge-page-content">
		<div class="backupridge-card backupridge-card--cta" style="margin-bottom: var(--backupridge-space-lg);">
			<h2 class="backupridge-card__title"><?php esc_html_e( 'Ready for more?', 'backupridge' ); ?></h2>
			<p class="backupridge-card__description"><?php esc_html_e( 'Compare Pro and Agency for multiple schedules, incremental backups, encryption, additional cloud providers, and easy OAuth sign-in.', 'backupridge' ); ?></p>
			<p class="backupridge-form-group__help backupridge-gopro-page-intro">
				<?php esc_html_e( 'This WordPress.org edition is fully functional for local and supported remote backups. Pro adds automation and enterprise features on our site.', 'backupridge' ); ?>
			</p>
			<div class="backupridge-plan-compare">
				<div class="backupridge-plan-compare__col">
					<div class="backupridge-plan-compare__name"><?php esc_html_e( 'Free', 'backupridge' ); ?></div>
					<p class="backupridge-plan-compare__price backupridge-muted">
						<?php
						/* translators: Shown as the price for the Free plan in the in-plugin comparison table. */
						esc_html_e( '$0', 'backupridge' );
						?>
					</p>
					<ul class="backupridge-plan-compare__list">
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Full site backups', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Scheduled backups', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'One-click restore', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'S3, R2, FTP, SFTP storage', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--no"><?php esc_html_e( 'Incremental backups', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--no"><?php esc_html_e( 'Encryption', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--no"><?php esc_html_e( 'Advanced scheduling', 'backupridge' ); ?></li>
					</ul>
				</div>
				<div class="backupridge-plan-compare__col backupridge-plan-compare__col--featured">
					<div class="backupridge-plan-compare__name"><?php esc_html_e( 'Personal / Business / Agency', 'backupridge' ); ?></div>
					<p class="backupridge-plan-compare__price">
						<?php
						printf(
							/* translators: %s: starting price, e.g. "$49/year". */
							esc_html__( 'From %s', 'backupridge' ),
							esc_html( backupridge_get_pro_starting_price() )
						);
						?>
					</p>
					<ul class="backupridge-plan-compare__list">
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Everything in Free', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Incremental backups', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Google Drive, Dropbox, OneDrive, B2 + OAuth', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Backup encryption', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Custom cron', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Multiple concurrent backups', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Advanced webhooks', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Backup verification', 'backupridge' ); ?></li>
						<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Priority support', 'backupridge' ); ?></li>
					</ul>
				</div>
			</div>
			<p class="backupridge-form-group__help">
				<?php esc_html_e( 'All paid plans include a 14-day money-back guarantee.', 'backupridge' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( backupridge_get_upgrade_url( 'gopro-page' ) ); ?>" class="backupridge-btn backupridge-btn--primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Plans & Pricing', 'backupridge' ); ?></a>
			</p>
		</div>

		<?php
		// UI (plugin#1387, #15); prefill it so it can be copied or used to re-download Pro.
		$backupridge_saved_license_key = get_option( 'backupridge_license_key', '' );
		$backupridge_saved_license_key = is_string( $backupridge_saved_license_key ) ? trim( $backupridge_saved_license_key ) : '';
		?>
		<div class="backupridge-card" id="backupridge-pro-download-box">
			<h2 class="backupridge-card__title"><?php esc_html_e( 'Already bought Pro?', 'backupridge' ); ?></h2>
			<p class="backupridge-card__description">
				<?php esc_html_e( 'This WordPress.org listing is the free edition. Pro ships as a separate plugin file — enter your license key below to download it.', 'backupridge' ); ?>
			</p>

			<form action="https://backupridge.com/v1/plugin/download/pro/latest" method="get" target="_blank" rel="noopener noreferrer">
				<div class="backupridge-form-group">
					<label for="backupridge-gopro-download-key" class="backupridge-form-group__label">
						<?php esc_html_e( 'License key', 'backupridge' ); ?>
					</label>
					<input type="text" id="backupridge-gopro-download-key" name="key" class="backupridge-input backupridge-input--wide" placeholder="<?php esc_attr_e( 'Enter your license key', 'backupridge' ); ?>" value="<?php echo esc_attr( $backupridge_saved_license_key ); ?>" autocomplete="off" required>
				</div>
				<p class="backupridge-form-group">
					<button type="submit" class="backupridge-btn backupridge-btn--primary"><?php esc_html_e( 'Download Pro plugin', 'backupridge' ); ?></button>
				</p>
			</form>

			<p class="backupridge-form-group__help">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL to the install-pro documentation page. */
						__( 'Can\'t find your key, or want the manual download link instead? See <a href="%s" target="_blank" rel="noopener noreferrer">Install BackupRidge Pro</a>.', 'backupridge' ),
						esc_url( 'https://backupridge.com/docs/install-pro' )
					),
					[
						'a' => [
							'href'   => [],
							'target' => [],
							'rel'    => [],
						],
					]
				);
				?>
			</p>

			<p class="backupridge-card__description"><strong><?php esc_html_e( 'After downloading:', 'backupridge' ); ?></strong></p>
			<ol class="backupridge-form-group__help">
				<li><?php esc_html_e( 'Go to Plugins → Add New → Upload Plugin.', 'backupridge' ); ?></li>
				<li><?php esc_html_e( 'Choose the downloaded file, then select "Replace current with uploaded".', 'backupridge' ); ?></li>
				<li><?php esc_html_e( 'Return to this page and activate BackupRidge Pro.', 'backupridge' ); ?></li>
			</ol>
		</div>
	</div>
</div>
