<?php
/**
 * Migration Key Panel partial
 *
 * Destination-site panel for generating the one-time migration key that
 * authorises an incoming push migration from a source site.
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

use BackupRidge\Migration\MigrationKeyManager;

$backupridge_has_key    = MigrationKeyManager::has_active_key();
$backupridge_key_expiry = MigrationKeyManager::get_expiry();
?>
<section class="backupridge-migration-key-panel backupridge-card" id="backupridge-migration-key-panel">
	<h2 class="backupridge-card__title">
		<span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
		<?php esc_html_e( 'Incoming Migration Key', 'backupridge' ); ?>
	</h2>
	<p class="backupridge-card__description">
		<?php esc_html_e( 'Generate a one-time key to allow another site to push a migration to this one. Share this key with the source site. It expires after 24 hours and is deleted when the migration completes.', 'backupridge' ); ?>
	</p>

	<div class="backupridge-migration-key-panel__body">
		<?php if ( $backupridge_has_key ) : ?>
		<div class="backupridge-migration-key-panel__active" id="backupridge-migration-key-active">
			<div class="backupridge-form-group">
				<label class="backupridge-form-group__label" for="backupridge-migration-key-display">
					<?php esc_html_e( 'Active Migration Key', 'backupridge' ); ?>
				</label>
				<div class="backupridge-migration-key-panel__key-row">
					<input
						type="password"
						id="backupridge-migration-key-display"
						class="backupridge-input backupridge-migration-key-panel__key-input"
						readonly
						value=""
						data-backupridge-migration-key-placeholder
						autocomplete="off"
					/>
					<button
						type="button"
						class="backupridge-btn backupridge-btn--ghost backupridge-migration-key-panel__reveal-btn"
						aria-label="<?php esc_attr_e( 'Reveal migration key', 'backupridge' ); ?>"
						data-backupridge-reveal-migration-key
					>
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
					</button>
					<button
						type="button"
						class="backupridge-btn backupridge-btn--ghost backupridge-migration-key-panel__copy-btn"
						aria-label="<?php esc_attr_e( 'Copy migration key', 'backupridge' ); ?>"
						data-backupridge-copy-migration-key
					>
						<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
					</button>
				</div>
				<p class="backupridge-form-group__help">
					<?php
					printf(
						/* translators: %s: human-readable expiry time */
						esc_html__( 'Expires %s.', 'backupridge' ),
						esc_html(
							sprintf(
								/* translators: %s: date-time string */
								__( 'on %s', 'backupridge' ),
								wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $backupridge_key_expiry )
							)
						)
					);
					?>
				</p>
			</div>
			<button
				type="button"
				class="backupridge-btn backupridge-btn--secondary backupridge-migration-key-panel__regenerate-btn"
				data-backupridge-regenerate-migration-key
			>
				<?php esc_html_e( 'Regenerate Key', 'backupridge' ); ?>
			</button>
		</div>
		<?php else : ?>
		<div class="backupridge-migration-key-panel__empty" id="backupridge-migration-key-empty">
			<p class="backupridge-migration-key-panel__no-key-msg">
				<?php esc_html_e( 'No active migration key. Generate one when you are ready to receive a migration.', 'backupridge' ); ?>
			</p>
			<button
				type="button"
				class="backupridge-btn backupridge-btn--primary backupridge-migration-key-panel__generate-btn"
				id="backupridge-generate-migration-key-btn"
				data-backupridge-generate-migration-key
			>
				<span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
				<?php esc_html_e( 'Generate Migration Key', 'backupridge' ); ?>
			</button>
		</div>
		<?php endif; ?>
	</div>
</section>
