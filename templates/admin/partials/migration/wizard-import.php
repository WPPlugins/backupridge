<?php
/**
 *
 * Package export + import: user uploads an existing backup archive and this
 * wizard orchestrates the import with URL search-replace.
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="backupridge-migration-import-wizard" id="backupridge-migration-import-wizard">
	<h2 class="backupridge-section-title">
		<span class="dashicons dashicons-upload" aria-hidden="true"></span>
		<?php esc_html_e( 'Import Migration Package', 'backupridge' ); ?>
	</h2>
	<p class="backupridge-section-description">
		<?php esc_html_e( 'Upload a backup archive exported from another site. BackupRidge will restore it here and automatically replace the old domain with this site\'s URL.', 'backupridge' ); ?>
	</p>

	<div class="backupridge-migration-import-wizard__steps" data-backupridge-migration-wizard>

		<!-- Step 1: Upload or select archive -->
		<div class="backupridge-migration-import-wizard__step" data-step="upload" data-backupridge-migration-step="upload">
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( '1. Select Archive', 'backupridge' ); ?>
			</h3>

			<div class="backupridge-migration-import-wizard__upload-area" id="backupridge-migration-upload-area">
				<p><?php esc_html_e( 'Upload a .zip or .tar.gz backup archive from the source site.', 'backupridge' ); ?></p>
				<label class="backupridge-btn backupridge-btn--secondary" for="backupridge-migration-file-input">
					<span class="dashicons dashicons-upload" aria-hidden="true"></span>
					<?php esc_html_e( 'Choose File', 'backupridge' ); ?>
					<input
						type="file"
						id="backupridge-migration-file-input"
						class="backupridge-migration-import-wizard__file-input"
						accept=".zip,.tar.gz,.gz"
						data-backupridge-migration-file
					/>
				</label>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'Large archives are sent in chunks and can be paused and resumed.', 'backupridge' ); ?>
				</p>
			</div>

			<div class="backupridge-migration-import-wizard__or-divider" aria-hidden="true">
				<span><?php esc_html_e( 'or', 'backupridge' ); ?></span>
			</div>

			<p>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--ghost"
					data-backupridge-migration-select-backup
				>
					<?php esc_html_e( 'Select from existing backups', 'backupridge' ); ?>
				</button>
			</p>
		</div>

		<!-- Step 2: Enter source URL -->
		<div class="backupridge-migration-import-wizard__step" data-step="source-url" data-backupridge-migration-step="source-url" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( '2. Source URL', 'backupridge' ); ?>
			</h3>

			<div class="backupridge-form-group">
				<label class="backupridge-form-group__label" for="backupridge-migration-source-url">
					<?php esc_html_e( 'Source site URL', 'backupridge' ); ?>
				</label>
				<input
					type="url"
					id="backupridge-migration-source-url"
					name="backupridge_migration_source_url"
					class="backupridge-input backupridge-migration-import-wizard__source-url"
					placeholder="https://old-site.example.com"
					data-backupridge-migration-source-url
				/>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'The URL of the site this backup came from. Used to replace URLs in the database. Pre-filled from the archive manifest when available.', 'backupridge' ); ?>
				</p>
			</div>
		</div>

		<!-- Step 3: Configure -->
		<div class="backupridge-migration-import-wizard__step" data-step="configure" data-backupridge-migration-step="configure" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( '3. Configure', 'backupridge' ); ?>
			</h3>

			<fieldset class="backupridge-form-group">
				<legend class="backupridge-form-group__label">
					<?php esc_html_e( 'Components to import', 'backupridge' ); ?>
				</legend>
				<?php
				$backupridge_migration_components = [
					'database'        => __( 'Database', 'backupridge' ),
					'themes'          => __( 'Themes', 'backupridge' ),
					'plugins'         => __( 'Plugins', 'backupridge' ),
					'uploads'         => __( 'Uploads (media)', 'backupridge' ),
					'wp_content_other' => __( 'Other wp-content', 'backupridge' ),
				];
				foreach ( $backupridge_migration_components as $backupridge_component_key => $backupridge_component_label ) :
					?>
				<label class="backupridge-checkbox-label">
					<input
						type="checkbox"
						name="backupridge_migration_components[]"
						value="<?php echo esc_attr( $backupridge_component_key ); ?>"
						checked
						data-backupridge-migration-component
					/>
					<?php echo esc_html( $backupridge_component_label ); ?>
				</label>
				<?php endforeach; ?>
			</fieldset>

			<div class="backupridge-form-group">
				<label class="backupridge-checkbox-label">
					<input
						type="checkbox"
						id="backupridge-migration-pre-snapshot"
						name="backupridge_migration_pre_snapshot"
						checked
						data-backupridge-migration-pre-snapshot
					/>
					<?php esc_html_e( 'Create pre-migration snapshot (recommended)', 'backupridge' ); ?>
				</label>
				<p class="backupridge-form-group__help">
					<?php esc_html_e( 'Backs up the current database before importing. Lets you roll back if something goes wrong.', 'backupridge' ); ?>
				</p>
			</div>
		</div>

		<!-- Step 4: Pre-flight -->
		<div class="backupridge-migration-import-wizard__step" data-step="preflight" data-backupridge-migration-step="preflight" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( '4. Pre-flight Check', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-preflight-results" data-backupridge-preflight-results>
				<p class="backupridge-muted"><?php esc_html_e( 'Running checks…', 'backupridge' ); ?></p>
			</div>
		</div>

		<!-- Step 5: Confirm -->
		<div class="backupridge-migration-import-wizard__step" data-step="confirm" data-backupridge-migration-step="confirm" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( '5. Confirm', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-import-wizard__summary" data-backupridge-migration-summary></div>
			<button
				type="button"
				class="backupridge-btn backupridge-btn--primary backupridge-migration-import-wizard__start-btn"
				data-backupridge-start-migration
			>
				<?php esc_html_e( 'Start Migration', 'backupridge' ); ?>
			</button>
		</div>

		<!-- Step 6: Progress -->
		<div class="backupridge-migration-import-wizard__step" data-step="progress" data-backupridge-migration-step="progress" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( 'Migration in Progress', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-progress-panel" data-backupridge-migration-progress>
				<div class="backupridge-progress-bar" role="progressbar" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">
					<div class="backupridge-progress-bar__fill" style="width: 0%"></div>
				</div>
				<p class="backupridge-progress-panel__message" data-backupridge-migration-progress-message>
					<?php esc_html_e( 'Starting…', 'backupridge' ); ?>
				</p>
			</div>
		</div>

		<!-- Step 7: Completion -->
		<div class="backupridge-migration-import-wizard__step" data-step="complete" data-backupridge-migration-step="complete" hidden>
			<h3 class="backupridge-migration-import-wizard__step-title">
				<?php esc_html_e( 'Migration Complete', 'backupridge' ); ?>
			</h3>
			<div class="backupridge-migration-import-wizard__health-checks" data-backupridge-migration-health-checks></div>
			<a
				href="#"
				class="backupridge-btn backupridge-btn--primary"
				target="_blank"
				rel="noopener noreferrer"
				data-backupridge-migration-view-site
			>
				<?php esc_html_e( 'View migrated site', 'backupridge' ); ?>
			</a>
		</div>

	</div><!-- /.backupridge-migration-import-wizard__steps -->

	<!-- Wizard navigation -->
	<div class="backupridge-migration-import-wizard__nav" data-backupridge-migration-nav>
		<button type="button" class="backupridge-btn backupridge-btn--ghost" data-backupridge-migration-prev hidden>
			<?php esc_html_e( '&larr; Back', 'backupridge' ); ?>
		</button>
		<button type="button" class="backupridge-btn backupridge-btn--secondary" data-backupridge-migration-next>
			<?php esc_html_e( 'Next &rarr;', 'backupridge' ); ?>
		</button>
	</div>
</div>
