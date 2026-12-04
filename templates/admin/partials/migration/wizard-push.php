<?php
defined( 'ABSPATH' ) || exit;
/**
 * Migration push wizard partial (Method A — Pro only)
 *
 * Direct push/pull: source site pushes archive chunks directly to destination
 * over HTTPS, authenticated by a migration key generated on the destination.
 *
 *
 * @package BackupRidge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="backupridge-migration-push-wizard" id="backupridge-migration-push-wizard">
	<h2 class="backupridge-section-title">
		<span class="dashicons dashicons-migrate" aria-hidden="true"></span>
		<?php esc_html_e( 'Push to Another Site', 'backupridge' ); ?>
	</h2>
	<p class="backupridge-section-description">
		<?php esc_html_e( 'Push this site directly to another server. Enter the destination URL and the migration key generated on the destination site.', 'backupridge' ); ?>
	</p>

	<!-- Mode selector: Push / Clone to Staging / Production Push -->
	<div class="backupridge-migration-push-wizard__mode-selector" data-backupridge-push-mode-selector>
		<label class="backupridge-radio-label">
			<input
				type="radio"
				name="backupridge_push_mode"
				value="push"
				checked
				data-backupridge-push-mode="push"
			/>
			<?php esc_html_e( 'Push to Another Site', 'backupridge' ); ?>
		</label>
		<label class="backupridge-radio-label">
			<input
				type="radio"
				name="backupridge_push_mode"
				value="staging"
				data-backupridge-push-mode="staging"
			/>
			<?php esc_html_e( 'Clone to Staging', 'backupridge' ); ?>
		</label>
		<label class="backupridge-radio-label">
			<input
				type="radio"
				name="backupridge_push_mode"
				value="production"
				data-backupridge-push-mode="production"
			/>
			<?php esc_html_e( 'Push Staging to Production', 'backupridge' ); ?>
		</label>
	</div><!-- /.backupridge-migration-push-wizard__mode-selector -->

	<div class="backupridge-migration-push-wizard__steps" data-backupridge-push-wizard>

		<!-- Step 1: Select method (push to another site) -->
		<div class="backupridge-migration-push-wizard__step" data-step="connect" data-backupridge-push-step="connect">
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '1. Connect Destination', 'backupridge' ); ?>
			</h3>

			<div class="backupridge-form-group">
				<label class="backupridge-form-group__label" for="backupridge-push-destination-url">
					<?php esc_html_e( 'Destination URL', 'backupridge' ); ?>
				</label>
				<input
					type="url"
					id="backupridge-push-destination-url"
					class="backupridge-input backupridge-migration-push-wizard__destination-url"
					placeholder="https://newsite.example.com"
					data-backupridge-push-destination-url
				/>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'The URL of the site you want to migrate to. Must use HTTPS.', 'backupridge' ); ?>
				</p>
				<p
					class="backupridge-migration-push-wizard__https-warning backupridge-text-warning"
					data-backupridge-push-http-warning
					hidden
				>
					<?php esc_html_e( 'Warning: destination URL is HTTP, not HTTPS. The migration key and your full site archive — including database passwords and other secrets — would travel unencrypted. It may also be blocked by the destination site unless HTTPS enforcement is disabled there.', 'backupridge' ); ?>
				</p>
				<label
					class="backupridge-migration-push-wizard__http-ack"
					data-backupridge-push-http-ack-row
					hidden
				>
					<input type="checkbox" data-backupridge-push-http-ack />
					<?php esc_html_e( 'I understand the risk and want to proceed over plain HTTP anyway.', 'backupridge' ); ?>
				</label>
			</div>

			<div class="backupridge-form-group">
				<label class="backupridge-form-group__label" for="backupridge-push-migration-key">
					<?php esc_html_e( 'Migration Key', 'backupridge' ); ?>
				</label>
				<div class="backupridge-input-group">
					<input
						type="password"
						id="backupridge-push-migration-key"
						class="backupridge-input backupridge-migration-push-wizard__migration-key"
						placeholder="<?php esc_attr_e( 'Paste key from destination site', 'backupridge' ); ?>"
						data-backupridge-push-migration-key
						autocomplete="off"
					/>
					<button
						type="button"
						class="backupridge-btn backupridge-btn--ghost backupridge-input-group__reveal"
						data-backupridge-reveal-password
						aria-label="<?php esc_attr_e( 'Show migration key', 'backupridge' ); ?>"
					>
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
					</button>
				</div>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'Generate this key on the destination site using the "Migration Key" panel in its Migrate tab.', 'backupridge' ); ?>
				</p>
			</div>

			<div class="backupridge-migration-push-wizard__actions">
				<button
					type="button"
					class="backupridge-btn backupridge-btn--primary"
					data-backupridge-push-connect
				>
					<?php esc_html_e( 'Connect', 'backupridge' ); ?>
				</button>
			</div>
		</div><!-- /step: connect -->

		<!-- Step 2: Pre-flight report -->
		<div class="backupridge-migration-push-wizard__step" data-step="preflight" data-backupridge-push-step="preflight" hidden>
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '2. Pre-flight Check', 'backupridge' ); ?>
			</h3>
			<p class="backupridge-migration-push-wizard__step-description">
				<?php esc_html_e( 'Checking destination site compatibility before migration begins.', 'backupridge' ); ?>
			</p>
			<div
				class="backupridge-migration-push-wizard__preflight-results"
				data-backupridge-push-preflight-results
			></div>
			<div class="backupridge-migration-push-wizard__actions">
				<button
					type="button"
					class="backupridge-btn backupridge-btn--secondary"
					data-backupridge-push-back="connect"
				>
					<?php esc_html_e( '← Back', 'backupridge' ); ?>
				</button>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--primary"
					data-backupridge-push-continue="configure"
				>
					<?php esc_html_e( 'Continue', 'backupridge' ); ?>
				</button>
			</div>
		</div><!-- /step: preflight -->

		<!-- Step 3: Configure migration -->
		<div class="backupridge-migration-push-wizard__step" data-step="configure" data-backupridge-push-step="configure" hidden>
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '3. Configure', 'backupridge' ); ?>
			</h3>

			<fieldset class="backupridge-migration-push-wizard__components">
				<legend class="backupridge-form-group__label"><?php esc_html_e( 'Components to migrate', 'backupridge' ); ?></legend>
				<?php
				$backupridge_push_components = [
					'database'         => __( 'Database', 'backupridge' ),
					'themes'           => __( 'Themes', 'backupridge' ),
					'plugins'          => __( 'Plugins', 'backupridge' ),
					'uploads'          => __( 'Uploads (Media)', 'backupridge' ),
					'wp_content_other' => __( 'Other wp-content files', 'backupridge' ),
				];
				foreach ( $backupridge_push_components as $backupridge_push_key => $backupridge_push_label ) :
					?>
					<label class="backupridge-checkbox-label">
						<input
							type="checkbox"
							name="backupridge_push_component[]"
							value="<?php echo esc_attr( $backupridge_push_key ); ?>"
							checked
							data-backupridge-push-component
						/>
						<?php echo esc_html( $backupridge_push_label ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<?php
			$backupridge_push_settings     = (array) get_option( 'backupridge_settings', [] );
			$backupridge_push_pre_snapshot = ! array_key_exists( 'migration_pre_snapshot_enabled', $backupridge_push_settings )
				|| ! empty( $backupridge_push_settings['migration_pre_snapshot_enabled'] );
			?>
			<div class="backupridge-form-group">
				<label class="backupridge-checkbox-label">
					<input
						type="checkbox"
						id="backupridge-push-pre-snapshot"
						data-backupridge-push-pre-snapshot
						<?php checked( $backupridge_push_pre_snapshot ); ?>
					/>
					<?php esc_html_e( 'Create a restore point on the destination first (recommended)', 'backupridge' ); ?>
				</label>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'Before anything is overwritten, the destination backs up the parts this push replaces. To undo the migration, open BackupRidge on the destination and click Roll back under Restore points. Needs extra time and disk space on the destination; if the restore point fails, nothing is overwritten.', 'backupridge' ); ?>
				</p>
			</div>

			<!-- Staging-only post-clone actions (shown only when mode=staging) -->
			<div class="backupridge-migration-push-wizard__post-clone-actions" data-backupridge-push-staging-actions hidden>
				<fieldset>
					<legend class="backupridge-form-group__label">
						<?php esc_html_e( 'Post-clone actions (staging)', 'backupridge' ); ?>
					</legend>
					<label class="backupridge-checkbox-label">
						<input
							type="checkbox"
							name="backupridge_post_clone_action[]"
							value="prefix_blogdescription"
							checked
							data-backupridge-post-clone-action="prefix_blogdescription"
						/>
						<?php esc_html_e( 'Prefix site tagline with [STAGING]', 'backupridge' ); ?>
					</label>
					<label class="backupridge-checkbox-label">
						<input
							type="checkbox"
							name="backupridge_post_clone_action[]"
							value="disable_scheduled_backups"
							checked
							data-backupridge-post-clone-action="disable_scheduled_backups"
						/>
						<?php esc_html_e( 'Disable BackupRidge scheduled backups on staging', 'backupridge' ); ?>
					</label>
					<label class="backupridge-checkbox-label">
						<input
							type="checkbox"
							name="backupridge_post_clone_action[]"
							value="disable_email_plugins"
							checked
							data-backupridge-post-clone-action="disable_email_plugins"
						/>
						<?php esc_html_e( 'Deactivate outgoing email plugins (WP Mail SMTP etc.)', 'backupridge' ); ?>
					</label>
				</fieldset>
			</div><!-- /.backupridge-migration-push-wizard__post-clone-actions -->

			<div class="backupridge-migration-push-wizard__actions">
				<button
					type="button"
					class="backupridge-btn backupridge-btn--secondary"
					data-backupridge-push-back="preflight"
				>
					<?php esc_html_e( '← Back', 'backupridge' ); ?>
				</button>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--primary"
					data-backupridge-push-continue="confirm"
				>
					<?php esc_html_e( 'Continue', 'backupridge' ); ?>
				</button>
			</div>
		</div><!-- /step: configure -->

		<!-- Step 4: Confirm -->
		<div class="backupridge-migration-push-wizard__step" data-step="confirm" data-backupridge-push-step="confirm" hidden>
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '4. Confirm Migration', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-push-wizard__summary" data-backupridge-push-summary></div>

			<!-- Production push danger zone (shown only when mode=production) -->
			<div
				class="backupridge-migration-push-wizard__production-warning backupridge-notice backupridge-notice--error"
				data-backupridge-push-production-warning
				hidden
			>
				<p class="backupridge-migration-push-wizard__production-warning-text">
					<strong><?php esc_html_e( 'You are pushing to a PRODUCTION site.', 'backupridge' ); ?></strong>
					<?php esc_html_e( 'This will overwrite existing production data. Keep "Create a restore point on the destination first" ticked so you can roll it back.', 'backupridge' ); ?>
				</p>
				<div class="backupridge-form-group">
					<label class="backupridge-form-group__label" for="backupridge-push-production-confirm">
						<?php
						printf(
							/* translators: %s: the confirmation phrase the user must type */
							esc_html__( 'Type %s to confirm:', 'backupridge' ),
							'<strong>PUSH TO PRODUCTION</strong>'
						);
						?>
					</label>
					<input
						type="text"
						id="backupridge-push-production-confirm"
						class="backupridge-input backupridge-migration-push-wizard__production-confirm-input"
						placeholder="PUSH TO PRODUCTION"
						autocomplete="off"
						data-backupridge-push-production-confirm
					/>
				</div>
			</div><!-- /.backupridge-migration-push-wizard__production-warning -->

			<div class="backupridge-notice backupridge-notice--warning backupridge-migration-push-wizard__replace-warning">
				<span class="dashicons dashicons-warning backupridge-notice__icon" aria-hidden="true"></span>
				<p class="backupridge-notice__message">
					<?php
					printf(
						/* translators: %s: link to the Migrate help section (link text "Read how pushing works") */
						esc_html__( 'The destination site\'s content is replaced by this site. Back it up first. %s', 'backupridge' ),
						'<a href="' . esc_url( backupridge_get_migration_docs_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read how pushing works', 'backupridge' ) . '</a>'
					);
					?>
				</p>
			</div>

			<div class="backupridge-migration-push-wizard__actions">
				<button
					type="button"
					class="backupridge-btn backupridge-btn--secondary"
					data-backupridge-push-back="configure"
				>
					<?php esc_html_e( '← Back', 'backupridge' ); ?>
				</button>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--primary"
					data-backupridge-push-start
				>
					<?php esc_html_e( 'Start Migration', 'backupridge' ); ?>
				</button>
			</div>
		</div><!-- /step: confirm -->

		<!-- Step 5: Progress -->
		<div class="backupridge-migration-push-wizard__step" data-step="progress" data-backupridge-push-step="progress" hidden>
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '5. Migration in Progress', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-push-wizard__progress-bar-wrap">
				<div
					class="backupridge-progress-bar"
					role="progressbar"
					aria-valuenow="0"
					aria-valuemin="0"
					aria-valuemax="100"
					data-backupridge-push-progress-bar
				>
					<div class="backupridge-progress-bar__fill" style="width: 0%"></div>
				</div>
			</div>
			<p class="backupridge-migration-push-wizard__progress-label" data-backupridge-push-progress-label>
				<?php esc_html_e( 'Starting…', 'backupridge' ); ?>
			</p>
			<div
				class="backupridge-migration-push-wizard__log"
				data-backupridge-push-log
				aria-live="polite"
			></div>
		</div><!-- /step: progress -->

		<!-- Step 6: Complete -->
		<div class="backupridge-migration-push-wizard__step" data-step="complete" data-backupridge-push-step="complete" hidden>
			<h3 class="backupridge-migration-push-wizard__step-title">
				<?php esc_html_e( '6. Migration Complete', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-push-wizard__health-checks" data-backupridge-push-health-checks></div>
			<div class="backupridge-notice backupridge-notice--info" data-backupridge-push-restore-point hidden>
				<p>
					<?php esc_html_e( 'A restore point was saved on the destination before it was overwritten. To undo this migration, sign in to the destination\'s WordPress admin (its user accounts now match this site\'s), open BackupRidge, and click Roll back under Restore points.', 'backupridge' ); ?>
				</p>
				<p>
					<a href="#" target="_blank" rel="noopener" data-backupridge-push-restore-point-link hidden>
						<?php esc_html_e( 'Open restore points on the destination', 'backupridge' ); ?>
						<span class="dashicons dashicons-external" aria-hidden="true"></span>
					</a>
				</p>
			</div>
			<div class="backupridge-migration-push-wizard__actions">
				<a
					href="#"
					class="backupridge-btn backupridge-btn--primary"
					target="_blank"
					rel="noopener"
					data-backupridge-push-view-destination
					hidden
				>
					<?php esc_html_e( 'View Migrated Site', 'backupridge' ); ?>
					<span class="dashicons dashicons-external" aria-hidden="true"></span>
				</a>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--ghost"
					data-backupridge-push-start-over
				>
					<?php esc_html_e( 'Start Another Migration', 'backupridge' ); ?>
				</button>
			</div>
		</div><!-- /step: complete -->

	</div><!-- /.backupridge-migration-push-wizard__steps -->
</div><!-- /.backupridge-migration-push-wizard -->
