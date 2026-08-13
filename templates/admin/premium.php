<?php
/**
 *
 * @package BackupRidge
 * @since 1.0.0
 *
 * @var string|null $message Unused (legacy); feedback uses AJAX toasts.
 * @var string|null $error   Unused (legacy).
 * @var array      $status  License status (status, last_check, masked_key, product_name, in_grace, grace_since, grace_deadline).
 * @var bool       $can_activate_license Whether the plugin can process license activation (Pro build).
 * @var bool       $show_transfer_ui Whether to show transfer-from-sites UI (at site limit).
 * @var array      $transfer_sites List of active site URLs for transfer selection.
 * @var string     $license_key_for_transfer License key when showing transfer UI.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="wrap backupridge-wrap">
	<a class="backupridge-skip-link" href="#backupridge-page-content"><?php esc_html_e( 'Skip to content', 'backupridge' ); ?></a>
	<header class="backupridge-page-header">
		<h1 class="backupridge-page-title">
			<?php backupridge_render_logo_icon(); ?>
			<?php esc_html_e( 'Pro', 'backupridge' ); ?>
			<?php backupridge_render_tier_badge(); ?>
		</h1>
		<?php backupridge_render_header_cta(); ?>
	</header>
	<hr class="wp-header-end">
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/tab-navigation.php'; ?>

	<div id="backupridge-page-content" class="backupridge-page-content">
		<?php if ( ! $premium_enabled ) : ?>
			<div class="backupridge-card backupridge-card--cta" style="margin-bottom: var(--backupridge-space-lg);">
				<h2 class="backupridge-card__title"><?php esc_html_e( 'Ready for more?', 'backupridge' ); ?></h2>
				<p class="backupridge-card__description"><?php esc_html_e( 'Compare Pro and Agency for multiple schedules, incremental backups, encryption, additional cloud providers, and easy OAuth sign-in.', 'backupridge' ); ?></p>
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
							<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Backup verification', 'backupridge' ); ?></li>
							<li class="backupridge-plan-compare__item backupridge-plan-compare__item--yes"><?php esc_html_e( 'Priority support', 'backupridge' ); ?></li>
						</ul>
					</div>
				</div>
				<p>
					<a href="<?php echo esc_url( backupridge_get_upgrade_url( 'license-page' ) ); ?>" class="backupridge-btn backupridge-btn--primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Plans & Pricing', 'backupridge' ); ?></a>
				</p>
			</div>
		<?php endif; ?>

		<div class="backupridge-card">
			<h2 class="backupridge-card__title"><?php esc_html_e( 'License', 'backupridge' ); ?></h2>
			<p class="backupridge-card__description">
				<?php esc_html_e( 'Enter your license key to enable premium features: incremental backups, advanced scheduling, cloud storage (Google Drive, Dropbox, OneDrive, Backblaze B2), backup encryption, verification, reporting, and server-side cron triggers.', 'backupridge' ); ?>
			</p>

			<?php if ( ! $can_activate_license ) : ?>
				<div class="backupridge-notice backupridge-notice--error">
					<p><?php esc_html_e( 'This build has no license server configured, so a license key cannot be activated here. Please contact support or reinstall the Pro package.', 'backupridge' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $premium_enabled && ! empty( $status['product_name'] ) ) : ?>
				<p>
					<strong><?php esc_html_e( 'Plan:', 'backupridge' ); ?></strong>
					<?php echo esc_html( $status['product_name'] ); ?>
				</p>
			<?php endif; ?>
			<p>
				<strong><?php esc_html_e( 'Status:', 'backupridge' ); ?></strong>
				<?php
				$backupridge_status_label = 'valid' === ( $status['status'] ?? '' )
					? __( 'Active', 'backupridge' )
					: ( 'expired' === ( $status['status'] ?? '' ) ? __( 'Expired', 'backupridge' ) : __( 'Inactive', 'backupridge' ) );
				echo esc_html( $backupridge_status_label );
				?>
				<?php if ( ! empty( $status['masked_key'] ) ) : ?>
					<span class="backupridge-muted">(<?php echo esc_html( $status['masked_key'] ); ?>)</span>
				<?php endif; ?>
			</p>

			<?php if ( ! empty( $status['in_grace'] ) ) : ?>
				<div class="backupridge-notice backupridge-notice--warning">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: date the license could last be verified, 2: date features remain active until. */
								__( 'License could not be re-verified since %1$s; features remain active until %2$s.', 'backupridge' ),
								! empty( $status['grace_since'] ) ? date_i18n( get_option( 'date_format' ), (int) $status['grace_since'] ) : '',
								! empty( $status['grace_deadline'] ) ? date_i18n( get_option( 'date_format' ), (int) $status['grace_deadline'] ) : ''
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $can_activate_license ) : ?>
			<form id="backupridge-license-activate-form" action="#" method="post" autocomplete="off">
				<div class="backupridge-form-group">
					<label for="backupridge_license_key" class="backupridge-form-group__label">
						<?php esc_html_e( 'License key', 'backupridge' ); ?>
					</label>
					<input type="text" id="backupridge_license_key" name="backupridge_license_key" class="backupridge-input backupridge-input--wide" value="" placeholder="<?php esc_attr_e( 'Enter your license key', 'backupridge' ); ?>" autocomplete="off">
				</div>
				<p class="backupridge-form-group">
					<button type="submit" class="backupridge-btn backupridge-btn--primary"><?php esc_html_e( 'Activate', 'backupridge' ); ?></button>
				</p>
			</form>

			<div id="backupridge-license-transfer-prompt" class="backupridge-info-box backupridge-mt-md" hidden style="display: none;">
				<p>
					<strong><?php esc_html_e( 'License is at site limit', 'backupridge' ); ?></strong><br>
					<?php esc_html_e( 'This license is already active on the maximum number of sites. Select a site to transfer from:', 'backupridge' ); ?>
				</p>
				<div class="backupridge-form-group">
					<label for="backupridge_transfer_from_select" class="backupridge-form-group__label">
						<?php esc_html_e( 'Transfer from site:', 'backupridge' ); ?>
					</label>
					<select id="backupridge_transfer_from_select" class="backupridge-input backupridge-input--wide">
						<option value=""><?php esc_html_e( 'Select a site...', 'backupridge' ); ?></option>
					</select>
				</div>
				<p class="backupridge-form-group">
					<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-license-complete-transfer-btn">
						<?php esc_html_e( 'Transfer and activate', 'backupridge' ); ?>
					</button>
					<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-license-transfer-cancel">
						<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
					</button>
				</p>
			</div>
			<?php endif; ?>

			<?php if ( $can_activate_license && $premium_enabled ) : ?>
				<hr>
				<h3><?php esc_html_e( 'Transfer License', 'backupridge' ); ?></h3>
				<p class="backupridge-card__description">
					<?php esc_html_e( 'Transfer this license to another site. The license will be deactivated on this site and activated on the new site.', 'backupridge' ); ?>
				</p>
				<form id="backupridge-transfer-form" action="#" method="post" autocomplete="off">
					<div class="backupridge-form-group">
						<label for="backupridge_transfer_site_url" class="backupridge-form-group__label">
							<?php esc_html_e( 'New Site URL', 'backupridge' ); ?>
						</label>
						<input type="url" id="backupridge_transfer_site_url" name="backupridge_transfer_site_url" class="backupridge-input backupridge-input--wide" placeholder="<?php esc_attr_e( 'https://example.com', 'backupridge' ); ?>" required>
						<p class="description">
							<?php esc_html_e( 'Enter the full URL of the site where you want to activate this license.', 'backupridge' ); ?>
						</p>
					</div>
					<p class="backupridge-form-group">
<button type="submit" class="backupridge-btn backupridge-btn--primary"><?php esc_html_e( 'Transfer License', 'backupridge' ); ?></button>
				</p>
				</form>

				<hr>
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-deactivate-license-btn" data-modal="backupridge-deactivate-modal"><?php esc_html_e( 'Deactivate', 'backupridge' ); ?></button>
			<?php endif; ?>
		</div>
	</div>
	<div class="backupridge-card backupridge-about" style="text-align: center;">
		<?php backupridge_render_logo_icon( 48, 'backupridge-about__logo' ); ?>
		<p class="backupridge-about__tagline"><?php esc_html_e( 'Backup on solid ground.', 'backupridge' ); ?></p>
		<p class="backupridge-about__description"><?php esc_html_e( 'Built in Norway by Stava Tech.', 'backupridge' ); ?></p>
		<a href="https://backupridge.com" class="backupridge-about__link" target="_blank" rel="noopener noreferrer">backupridge.com</a>
	</div>

	<div class="backupridge-modal" id="backupridge-deactivate-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title"><?php esc_html_e( 'Deactivate License', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<p><?php esc_html_e( 'Deactivate your license on this site? You can reactivate it later.', 'backupridge' ); ?></p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-cancel-btn"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-deactivate-confirm-btn"><?php esc_html_e( 'Deactivate', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/footer.php'; ?>
</div>
