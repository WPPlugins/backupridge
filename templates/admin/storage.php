<?php
/**
 * Remote Storage Page Template
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="wrap backupridge-wrap">
	<a class="backupridge-skip-link" href="#backupridge-page-content"><?php esc_html_e( 'Skip to content', 'backupridge' ); ?></a>
	<!-- Page Header -->
	<header class="backupridge-page-header">
		<h1 class="backupridge-page-title">
			<?php backupridge_render_logo_icon(); ?>
			<?php esc_html_e( 'Remote Storage', 'backupridge' ); ?>
			<?php backupridge_render_tier_badge(); ?>
		</h1>
		<?php backupridge_render_header_cta(); ?>
	</header>
	<hr class="wp-header-end">
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/tab-navigation.php'; ?>

	<!-- Inline Notices -->
	<div class="backupridge-notices" role="alert" aria-live="polite"></div>

	<!-- Page Content -->
	<div id="backupridge-page-content" class="backupridge-page-content">
		<?php
		backupridge_render_setup_guide_notice(
			'storage',
			__( 'Add a provider below so backups are copied off-site. Return to the Dashboard to continue setup.', 'backupridge' )
		);
		?>
		<noscript>
			<div class="backupridge-notice backupridge-notice--warning">
				<?php esc_html_e( 'Remote Storage requires JavaScript to manage providers on this page.', 'backupridge' ); ?>
			</div>
		</noscript>
		<!-- Grid header with heading + Add button (visible when providers exist; hidden by default until JS shows it) -->
		<div class="backupridge-storage-grid-header" id="backupridge-storage-grid-header" style="display: none;">
			<h3 class="backupridge-storage-grid-header__title"><?php esc_html_e( 'Configured providers', 'backupridge' ); ?></h3>
			<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-add-storage-btn" data-modal="backupridge-storage-modal">
				<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
				<?php esc_html_e( 'Add provider', 'backupridge' ); ?>
			</button>
		</div>
		<!-- Provider Cards Grid (populated by JS from backupridgeAdmin.settings.storage_providers; hidden until JS runs so empty state shows by default with no flash) -->
		<div class="backupridge-storage-grid" id="backupridge-storage-grid" style="display: none;"></div>

		<!-- Empty State (visible when no providers; hidden by JS when storage_providers exist) -->
		<div class="backupridge-empty-state" id="backupridge-empty-state-no-storage">
			<span class="backupridge-empty-state__icon dashicons dashicons-cloud" aria-hidden="true"></span>
			<h3 class="backupridge-empty-state__title"><?php esc_html_e( 'No remote storage configured', 'backupridge' ); ?></h3>
			<p class="backupridge-empty-state__description">
				<?php esc_html_e( 'Add a remote storage provider to automatically upload backups off-site.', 'backupridge' ); ?>
			</p>
			<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-add-storage-empty-btn" data-modal="backupridge-storage-modal">
				<span class="dashicons dashicons-plus-alt" aria-hidden="true"></span>
				<?php esc_html_e( 'Add Storage Provider', 'backupridge' ); ?>
			</button>
		</div>
		<!--
			Local temporary files (#621): the local counterpart to the per-provider orphan scan.
			Leftover job working directories are swept automatically after 12 hours; this panel is
			for seeing what is sitting there now and reclaiming it immediately.
		-->
		<section class="backupridge-temp-dirs" id="backupridge-temp-dirs" aria-labelledby="backupridge-temp-dirs-title">
			<div class="backupridge-temp-dirs__header">
				<div>
					<h3 class="backupridge-temp-dirs__title" id="backupridge-temp-dirs-title"><?php esc_html_e( 'Local temporary files', 'backupridge' ); ?></h3>
					<p class="backupridge-temp-dirs__description backupridge-text-secondary">
						<?php esc_html_e( 'Backups build their archives in a working directory before uploading. A run killed by the host can leave one behind; leftovers are removed automatically after 12 hours, or you can reclaim the space here.', 'backupridge' ); ?>
					</p>
				</div>
				<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-scan-temp-dirs">
					<?php esc_html_e( 'Scan temporary files', 'backupridge' ); ?>
				</button>
			</div>
			<div class="backupridge-temp-dirs__results" id="backupridge-temp-dirs-results" style="display: none;"></div>
		</section>

			<?php
			backupridge_render_feature_offer(
				array(
					'id'          => 'backupridge-storage-multi-feature-offer',
					'class'       => 'backupridge-offer--multi-storage',
					'icon'        => 'dashicons-admin-site-alt3',
					'label'       => __( 'More cloud providers in Pro', 'backupridge' ),
					'description' => __( 'BackupRidge Pro adds Google Drive, Dropbox, OneDrive, and Backblaze B2 with easy OAuth sign-in—no manual API keys required.', 'backupridge' ),
					'features'    => array(
						__( 'Dedicated connectors for Google Drive, Dropbox, OneDrive, and Backblaze B2.', 'backupridge' ),
						__( 'OAuth sign-in where supported—connect in a few clicks without manual keys.', 'backupridge' ),
						__( 'Combine with Pro scheduling, encryption, and incremental backups.', 'backupridge' ),
					),
					'campaign'    => 'offer-multi-cloud-storage',
				)
			);
			?>
	</div>

	<!-- Toast Container -->
	<div class="backupridge-toast-container" role="status" aria-live="polite"></div>

	<!-- Remove Storage Provider Confirmation Modal -->
	<div class="backupridge-modal" id="backupridge-delete-storage-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-delete-storage-modal-title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Remove Storage Provider', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<p id="backupridge-delete-storage-modal-message">
					<?php esc_html_e( 'Remove this storage provider?', 'backupridge' ); ?>
				</p>
				<p id="backupridge-delete-storage-modal-revoke-wrap" style="display:none;">
					<label for="backupridge-delete-storage-modal-revoke">
						<input type="checkbox" id="backupridge-delete-storage-modal-revoke" checked>
						<?php esc_html_e( "Also revoke BackupRidge's access to this account", 'backupridge' ); ?>
					</label>
				</p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-delete-storage-modal-cancel">
					<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
				</button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-delete-storage-modal-confirm">
					<span class="dashicons dashicons-trash" aria-hidden="true"></span>
					<span class="backupridge-btn__text"><?php esc_html_e( 'Remove', 'backupridge' ); ?></span>
				</button>
			</div>
		</div>
	</div>

	<!-- Page Footer -->
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/footer.php'; ?>
</div>

<!-- Provider Modal (Hidden Initially) -->
<div class="backupridge-modal" id="backupridge-storage-modal" role="dialog" aria-labelledby="backupridge-storage-modal-title" aria-hidden="true">
	<div class="backupridge-modal__backdrop"></div>
	<div class="backupridge-modal__container">
		<div class="backupridge-modal__header">
			<h2 class="backupridge-modal__title" id="backupridge-storage-modal-title">
				<span id="backupridge-storage-modal-title-icon" class="backupridge-modal__title-icon" aria-hidden="true"></span>
				<span id="backupridge-storage-modal-title-text"><?php esc_html_e( 'Add Storage Provider', 'backupridge' ); ?></span>
			</h2>
			<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
		<div class="backupridge-modal__body">
			<!-- Provider Type Selection (Step 1) -->
			<div class="backupridge-modal-step" id="backupridge-modal-step-type">
				<p class="backupridge-modal-step__description">
					<?php esc_html_e( 'Select a storage provider:', 'backupridge' ); ?>
				</p>
					<?php
					$backupridge_host_req = \BackupRidge\Storage\StorageHostRequirements::get_admin_localize_data();
					if ( ! empty( $backupridge_host_req['noticeHtml'] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with wp_kses in StorageHostRequirements::get_notice_html().
						echo $backupridge_host_req['noticeHtml'];
					}
					$backupridge_storage_icons = __DIR__ . '/storage-provider-icons.php';
					if ( is_readable( $backupridge_storage_icons ) ) {
						require $backupridge_storage_icons;
					}
					if ( ! isset( $backupridge_icon_r2 ) ) {
						$backupridge_icon_r2 = '<span class="dashicons dashicons-cloud" aria-hidden="true"></span>';
					}
					if ( ! isset( $backupridge_icon_onedrive ) ) {
						$backupridge_icon_onedrive = '<span class="dashicons dashicons-cloud" aria-hidden="true"></span>';
					}
					if ( ! isset( $backupridge_icon_b2 ) ) {
						$backupridge_icon_b2 = '<span class="dashicons dashicons-cloud" aria-hidden="true"></span>';
					}
					$backupridge_icon_s3              = isset( $backupridge_icon_s3 ) ? $backupridge_icon_s3 : '<span class="dashicons dashicons-amazon" aria-hidden="true"></span>';
					$backupridge_icon_gdrive          = isset( $backupridge_icon_gdrive ) ? $backupridge_icon_gdrive : '<span class="dashicons dashicons-google" aria-hidden="true"></span>';
					$backupridge_icon_dropbox         = isset( $backupridge_icon_dropbox ) ? $backupridge_icon_dropbox : '<span class="dashicons dashicons-dropbox" aria-hidden="true"></span>';
					$backupridge_icon_ftp             = isset( $backupridge_icon_ftp ) ? $backupridge_icon_ftp : '<span class="dashicons dashicons-networking" aria-hidden="true"></span>';
					$backupridge_icon_sftp            = isset( $backupridge_icon_sftp ) ? $backupridge_icon_sftp : '<span class="dashicons dashicons-networking" aria-hidden="true"></span>';
					$backupridge_pricing_url          = backupridge_get_upgrade_url( 'storage-modal' );
					$backupridge_ftp_available        = ! empty( $backupridge_host_req['providers']['ftp']['available'] );
					$backupridge_sftp_available       = ! empty( $backupridge_host_req['providers']['sftp']['available'] );
					$backupridge_ftp_card_class       = 'backupridge-provider-type-card' . ( $backupridge_ftp_available ? '' : ' backupridge-provider-type-card--unavailable' );
					$backupridge_sftp_card_class      = 'backupridge-provider-type-card' . ( $backupridge_sftp_available ? '' : ' backupridge-provider-type-card--unavailable' );
					$backupridge_extra_provider_cards = [
						'gdrive'   => [
							'icon'  => $backupridge_icon_gdrive,
							'label' => __( 'Google Drive', 'backupridge' ),
							'aria'  => __( 'Pro feature: Google Drive — not available in Free; opens pricing in a new tab', 'backupridge' ),
						],
						'dropbox'  => [
							'icon'  => $backupridge_icon_dropbox,
							'label' => __( 'Dropbox', 'backupridge' ),
							'aria'  => __( 'Pro feature: Dropbox — not available in Free; opens pricing in a new tab', 'backupridge' ),
						],
						'onedrive' => [
							'icon'  => $backupridge_icon_onedrive,
							'label' => __( 'OneDrive', 'backupridge' ),
							'aria'  => __( 'Pro feature: OneDrive — not available in Free; opens pricing in a new tab', 'backupridge' ),
						],
						'b2'       => [
							'icon'  => $backupridge_icon_b2,
							'label' => __( 'Backblaze B2', 'backupridge' ),
							'aria'  => __( 'Pro feature: Backblaze B2 — not available in Free; opens pricing in a new tab', 'backupridge' ),
						],
					];
					?>
				<div class="backupridge-provider-type-grid backupridge-provider-type-grid--modal">
					<button type="button" class="backupridge-provider-type-card" data-type="s3">
						<span class="backupridge-provider-type-card__icon"><?php echo \wp_kses( (string) $backupridge_icon_s3, backupridge_inline_icon_allowed_html() ); ?></span>
						<span class="backupridge-provider-type-card__name"><?php esc_html_e( 'Amazon S3', 'backupridge' ); ?></span>
					</button>
					<button type="button" class="backupridge-provider-type-card" data-type="r2">
						<span class="backupridge-provider-type-card__icon"><?php echo \wp_kses( (string) $backupridge_icon_r2, backupridge_inline_icon_allowed_html() ); ?></span>
						<span class="backupridge-provider-type-card__name"><?php esc_html_e( 'Cloudflare R2', 'backupridge' ); ?></span>
					</button>
					<button type="button" class="<?php echo \esc_attr( $backupridge_ftp_card_class ); ?>" data-type="ftp"<?php echo $backupridge_ftp_available ? '' : ' disabled aria-disabled="true" data-host-unavailable="1"'; ?>>
						<span class="backupridge-provider-type-card__icon"><?php echo \wp_kses( (string) $backupridge_icon_ftp, backupridge_inline_icon_allowed_html() ); ?></span>
						<span class="backupridge-provider-type-card__name"><?php esc_html_e( 'FTP', 'backupridge' ); ?></span>
						<?php if ( ! $backupridge_ftp_available ) : ?>
						<span class="backupridge-provider-type-card__unavailable-hint"><?php echo \esc_html( (string) $backupridge_host_req['providers']['ftp']['cardHint'] ); ?></span>
						<?php endif; ?>
					</button>
					<button type="button" class="<?php echo \esc_attr( $backupridge_sftp_card_class ); ?>" data-type="sftp"<?php echo $backupridge_sftp_available ? '' : ' disabled aria-disabled="true" data-host-unavailable="1"'; ?>>
						<span class="backupridge-provider-type-card__icon"><?php echo \wp_kses( (string) $backupridge_icon_sftp, backupridge_inline_icon_allowed_html() ); ?></span>
						<span class="backupridge-provider-type-card__name"><?php esc_html_e( 'SFTP', 'backupridge' ); ?></span>
						<?php if ( ! $backupridge_sftp_available ) : ?>
						<span class="backupridge-provider-type-card__unavailable-hint"><?php echo \esc_html( (string) $backupridge_host_req['providers']['sftp']['cardHint'] ); ?></span>
						<?php endif; ?>
					</button>
					<div class="backupridge-provider-type-grid__full">
						<div class="backupridge-info-box backupridge-modal-step__pro-storage-info backupridge-modal-step__pro-storage-info--elevated" role="note">
							<span class="dashicons dashicons-cloud backupridge-modal-step__pro-storage-info-icon" aria-hidden="true"></span>
							<div class="backupridge-info-box__content">
								<p class="backupridge-modal-step__pro-storage-info-title"><?php esc_html_e( 'Need Google Drive, Dropbox, OneDrive, or Backblaze B2?', 'backupridge' ); ?></p>
								<p class="backupridge-modal-step__description backupridge-modal-step__description--compact">
									<?php
									$backupridge_store_host = 'backupridge.com';
									if ( function_exists( 'backupridge_get_store_url' ) ) {
										$backupridge_parsed_host = wp_parse_url( backupridge_get_store_url(), PHP_URL_HOST );
										if ( is_string( $backupridge_parsed_host ) && '' !== $backupridge_parsed_host ) {
											$backupridge_store_host = $backupridge_parsed_host;
										}
									}
									printf(
										/* translators: %s: Store hostname (e.g. backupridge.com). */
										esc_html__( 'Those providers use OAuth connectors in BackupRidge Pro—a separate plugin from %s.', 'backupridge' ),
										esc_html( $backupridge_store_host )
									);
									?>
								</p>
								<p class="backupridge-modal-step__pro-storage-info-foot">
									<a href="<?php echo esc_url( $backupridge_pricing_url ); ?>" class="backupridge-btn backupridge-btn--secondary backupridge-modal-step__pro-storage-info-cta" target="_blank" rel="noopener noreferrer">
										<?php esc_html_e( 'See BackupRidge Pro & pricing', 'backupridge' ); ?>
										<span class="dashicons dashicons-external backupridge-modal-step__pro-storage-info-cta-icon" aria-hidden="true"></span>
									</a>
								</p>
							</div>
						</div>
					</div>
					<?php foreach ( $backupridge_extra_provider_cards as $backupridge_ptype => $backupridge_pinfo ) : ?>
					<?php endforeach; ?>
				</div>
			</div>

			<!-- Configuration Form (Step 2) -->
			<div class="backupridge-modal-step" id="backupridge-modal-step-config" style="display: none;">
				<form id="backupridge-storage-form" class="backupridge-storage-form">
					<!-- Form fields will be injected here based on provider type -->
					<div class="backupridge-form-group">
						<label for="backupridge-storage-name" class="backupridge-form-group__label">
							<?php esc_html_e( 'Name:', 'backupridge' ); ?>
							<span class="backupridge-form-group__required">*</span>
						</label>
						<input type="text" id="backupridge-storage-name" name="name" class="backupridge-input" required>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'A friendly name to identify this storage provider.', 'backupridge' ); ?>
						</p>
					</div>

					<!-- Provider-specific fields will be injected here -->
					<div id="backupridge-storage-provider-fields"></div>

					<div class="backupridge-form-group">
						<label for="backupridge-storage-path" class="backupridge-form-group__label">
							<?php esc_html_e( 'Path:', 'backupridge' ); ?>
						</label>
						<input type="text" id="backupridge-storage-path" name="path" class="backupridge-input" value="/backups" placeholder="/backups">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Remote directory path where backups will be stored.', 'backupridge' ); ?>
						</p>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Use an absolute path starting with "/". Relative paths and ".." segments are not allowed.', 'backupridge' ); ?>
						</p>
					</div>
				</form>
			</div>
		</div>
		<div class="backupridge-modal__footer">
			<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-cancel-btn">
				<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
			</button>
			<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-back-btn" style="display: none;">
				<?php esc_html_e( '← Back', 'backupridge' ); ?>
			</button>
			<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-test-connection-btn" style="display: none;">
				<?php esc_html_e( 'Test Connection', 'backupridge' ); ?>
			</button>
			<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-modal-save-btn" style="display: none;">
				<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<span class="backupridge-btn__text"><?php esc_html_e( 'Save', 'backupridge' ); ?></span>
			</button>
		</div>
	</div>
</div>
