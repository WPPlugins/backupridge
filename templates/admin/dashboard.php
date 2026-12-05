<?php
/**
 * Dashboard Page Template
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $backupridge_ssr_history ) || ! is_array( $backupridge_ssr_history ) ) {
	$backupridge_ssr_history = [
		'jobs'        => [],
		'total'       => 0,
		'page'        => 1,
		'per_page'    => 10,
		'total_pages' => 0,
	];
}
?>

<div class="wrap backupridge-wrap">
	<a class="backupridge-skip-link" href="#backupridge-page-content"><?php esc_html_e( 'Skip to content', 'backupridge' ); ?></a>
	<!-- Page Header -->
	<header class="backupridge-page-header">
		<h1 class="backupridge-page-title">
			<?php backupridge_render_logo_icon(); ?>
			<?php esc_html_e( 'BackupRidge', 'backupridge' ); ?>
			<?php backupridge_render_tier_badge(); ?>
		</h1>
		<?php backupridge_render_header_cta(); ?>
	</header>
	<hr class="wp-header-end">
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/tab-navigation.php'; ?>

	<dialog id="backupridge-shortcuts-help-dialog" class="backupridge-command-palette" aria-labelledby="backupridge-shortcuts-help-title">
		<div class="backupridge-command-palette__panel">
			<h2 id="backupridge-shortcuts-help-title" class="backupridge-command-palette__title"><?php esc_html_e( 'Dashboard keyboard shortcuts', 'backupridge' ); ?></h2>
			<dl class="backupridge-shortcuts-help__list">
				<dt><?php esc_html_e( 'Quick navigation', 'backupridge' ); ?></dt>
				<dd><?php esc_html_e( 'Ctrl+K or ⌘K — open quick navigation from any BackupRidge screen.', 'backupridge' ); ?></dd>
				<dt><?php esc_html_e( 'This help', 'backupridge' ); ?></dt>
				<dd><?php esc_html_e( '? — show or hide this list (not while typing in a field).', 'backupridge' ); ?></dd>
				<dt><?php esc_html_e( 'Start backup', 'backupridge' ); ?></dt>
				<dd><?php esc_html_e( 'Ctrl+Enter or ⌘+Enter — run backup when the backup form is focused and the button is enabled.', 'backupridge' ); ?></dd>
				<dt><?php esc_html_e( 'Logs page', 'backupridge' ); ?></dt>
				<dd><?php esc_html_e( 'When the log file list is focused, J and K move the selection up and down (ignored while typing in a field).', 'backupridge' ); ?></dd>
			</dl>
			<p class="backupridge-command-palette__footer">
				<button type="button" class="backupridge-btn backupridge-btn--ghost" data-backupridge-close-shortcuts-help><?php esc_html_e( 'Close', 'backupridge' ); ?></button>
			</p>
		</div>
	</dialog>

	<!-- Inline Notices -->
	<div class="backupridge-notices" role="alert" aria-live="polite"></div>

	<?php
	// Same guided-landing links the wizard uses (#708), so the checklist strip
	// does not drop the user on Settings/Storage with no indication of what to do.
	$backupridge_setup_settings_url = backupridge_get_setup_guide_url( 'schedule' );
	$backupridge_setup_storage_url  = backupridge_get_setup_guide_url( 'storage' );
	?>
	<div id="backupridge-setup-checklist-strip" class="backupridge-setup-strip" hidden style="display: none;" role="region" aria-labelledby="backupridge-setup-strip-title">
		<div class="backupridge-setup-strip__inner">
			<div class="backupridge-setup-strip__head">
				<h2 id="backupridge-setup-strip-title" class="backupridge-setup-strip__title"><?php esc_html_e( 'Finish setup', 'backupridge' ); ?></h2>
				<p id="backupridge-setup-strip-progress" class="backupridge-setup-strip__progress" aria-live="polite"></p>
				<?php // Re-entry point to the guide after it was closed or skipped (#710). ?>
				<button type="button" class="backupridge-link-btn backupridge-setup-strip__open-guide" id="backupridge-setup-strip-open-guide"><?php esc_html_e( 'Open setup guide', 'backupridge' ); ?></button>
			</div>
			<ul class="backupridge-setup-strip__list">
				<li class="backupridge-setup-strip__item" data-setup-task="schedule">
					<span class="backupridge-setup-strip__check dashicons dashicons-yes" aria-hidden="true"></span>
					<span class="backupridge-setup-strip__label"><?php esc_html_e( 'Enable scheduled backups', 'backupridge' ); ?></span>
					<a href="<?php echo esc_url( $backupridge_setup_settings_url ); ?>" class="backupridge-setup-strip__cta"><?php esc_html_e( 'Settings', 'backupridge' ); ?></a>
				</li>
				<li class="backupridge-setup-strip__item" data-setup-task="storage">
					<span class="backupridge-setup-strip__check dashicons dashicons-yes" aria-hidden="true"></span>
					<span class="backupridge-setup-strip__label"><?php esc_html_e( 'Add remote storage', 'backupridge' ); ?></span>
					<a href="<?php echo esc_url( $backupridge_setup_storage_url ); ?>" class="backupridge-setup-strip__cta"><?php esc_html_e( 'Remote storage', 'backupridge' ); ?></a>
				</li>
				<li class="backupridge-setup-strip__item" data-setup-task="backup">
					<span class="backupridge-setup-strip__check dashicons dashicons-yes" aria-hidden="true"></span>
					<span class="backupridge-setup-strip__label"><?php esc_html_e( 'Run your first backup', 'backupridge' ); ?></span>
					<a href="#backupridge-backup-now-form" class="backupridge-setup-strip__cta"><?php esc_html_e( 'Back up now', 'backupridge' ); ?></a>
				</li>
			</ul>
			<button type="button" class="backupridge-setup-strip__dismiss" id="backupridge-setup-strip-dismiss" aria-label="<?php esc_attr_e( 'Dismiss setup checklist', 'backupridge' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
	</div>

	<!-- Page Content -->
	<main id="backupridge-page-content" class="backupridge-page-content" role="main">
		<!-- Dashboard loading skeleton (hidden by JS after first data load) -->
		<div id="backupridge-dashboard-loading" class="backupridge-dashboard-skeleton" aria-live="polite" aria-label="<?php esc_attr_e( 'Loading dashboard', 'backupridge' ); ?>">
			<div class="backupridge-dashboard-skeleton__spinner-wrap">
				<span class="backupridge-spinner backupridge-spinner--lg" aria-hidden="true">
					<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-dasharray="31.42 31.42" /></svg>
				</span>
				<p class="backupridge-dashboard-skeleton__label"><?php esc_html_e( 'Loading dashboard…', 'backupridge' ); ?></p>
			</div>
			<div class="backupridge-dashboard-skeleton__bars">
				<div class="backupridge-dashboard-skeleton__bar backupridge-skeleton"></div>
				<div class="backupridge-dashboard-skeleton__card backupridge-skeleton">
					<div class="backupridge-dashboard-skeleton__card-title backupridge-skeleton"></div>
					<div class="backupridge-dashboard-skeleton__line backupridge-skeleton"></div>
					<div class="backupridge-dashboard-skeleton__line backupridge-skeleton"></div>
					<div class="backupridge-dashboard-skeleton__line backupridge-skeleton backupridge-dashboard-skeleton__line--short"></div>
				</div>
				<div class="backupridge-dashboard-skeleton__card backupridge-skeleton">
					<div class="backupridge-dashboard-skeleton__card-title backupridge-skeleton"></div>
					<div class="backupridge-dashboard-skeleton__table backupridge-skeleton"></div>
				</div>
			</div>
		</div>

		<!-- Dashboard content (revealed by JS after data is ready) -->
		<div id="backupridge-dashboard-content" class="backupridge-dashboard-content" style="display: none;" aria-busy="false">
		<!-- Unified Dashboard Status (only one child visible at a time; JS switches) -->
		<div class="backupridge-dashboard-status" id="backupridge-dashboard-status">
			<!-- State A: Welcome (first install, not yet dismissed) -->
			<div class="backupridge-status-bar backupridge-status-bar--welcome" id="backupridge-status-welcome" style="display: none;">
				<div class="backupridge-status-bar__left">
					<?php backupridge_render_logo_icon( 24, 'backupridge-status-bar__brand-icon' ); ?>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Welcome to BackupRidge!', 'backupridge' ); ?></span>
					<span><?php esc_html_e( 'Create your first backup to start protecting your site.', 'backupridge' ); ?></span>
					<button type="button" class="backupridge-link-btn" id="backupridge-welcome-open-setup"><?php esc_html_e( 'Open setup guide →', 'backupridge' ); ?></button>
				</div>
				<button type="button" class="backupridge-status-bar__dismiss" id="backupridge-dismiss-welcome" aria-label="<?php esc_attr_e( 'Dismiss welcome', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>

			<!-- State B: No backups (welcome dismissed) -->
			<div class="backupridge-status-bar backupridge-status-bar--empty" id="backupridge-status-bar-empty">
				<div class="backupridge-status-bar__left">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<span><?php esc_html_e( 'No backup has been created yet.', 'backupridge' ); ?></span>
					<span><?php esc_html_e( 'Create your first backup now to protect your site.', 'backupridge' ); ?></span>
					<a href="#backupridge-backup-now-form" class="backupridge-link"><?php esc_html_e( 'Start Backup →', 'backupridge' ); ?></a>
				</div>
			</div>

			<!-- State C: Last backup info (populated by JS) -->
			<div class="backupridge-status-bar" id="backupridge-status-bar" style="display: none;">
				<div class="backupridge-status-bar__left">
					<span class="backupridge-status-bar__icon dashicons dashicons-yes-alt" id="backupridge-status-last-icon" aria-hidden="true"></span>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Last Backup:', 'backupridge' ); ?></span>
					<span class="backupridge-status-bar__value" id="backupridge-status-last-date"></span>
					<span class="backupridge-status-bar__meta" id="backupridge-status-last-ago"><?php esc_html_e( '(relative time updates with JavaScript)', 'backupridge' ); ?></span>
					<span class="backupridge-status-bar__separator" aria-hidden="true">·</span>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Status:', 'backupridge' ); ?></span>
					<span class="backupridge-status-bar__value" id="backupridge-status-last-status"></span>
					<span class="backupridge-status-bar__separator" aria-hidden="true">·</span>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Size:', 'backupridge' ); ?></span>
					<span class="backupridge-status-bar__value" id="backupridge-status-size"></span>
					<span class="backupridge-status-bar__separator" aria-hidden="true">·</span>
					<span class="backupridge-status-bar__label" id="backupridge-status-archives"></span>
				</div>
				<div class="backupridge-status-bar__right">
					<span class="backupridge-status-bar__icon dashicons dashicons-clock" aria-hidden="true"></span>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Next:', 'backupridge' ); ?></span>
					<a class="backupridge-status-bar__help-link" href="<?php echo esc_url( backupridge_get_docs_url() . '#wp-cron' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Schedule depends on WP-Cron. On low-traffic sites, configure system cron for reliability.', 'backupridge' ); ?>" aria-label="<?php esc_attr_e( 'Learn about WP-Cron reliability and system cron setup', 'backupridge' ); ?>">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
					</a>
					<span class="backupridge-status-bar__value" id="backupridge-status-next"></span>
					<span class="backupridge-status-bar__meta" id="backupridge-status-next-eta"></span>
				</div>
			</div>

			<!-- State D: Backup running (brief indicator; detailed panel below) -->
			<div class="backupridge-status-bar backupridge-status-bar--running" id="backupridge-status-running" style="display: none;" aria-live="polite">
				<div class="backupridge-status-bar__left">
					<span class="backupridge-spinner backupridge-spinner--sm" aria-hidden="true">
						<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-dasharray="31.42 31.42" /></svg>
					</span>
					<span class="backupridge-status-bar__label"><?php esc_html_e( 'Backup in progress', 'backupridge' ); ?></span>
					<span class="backupridge-status-bar__separator" aria-hidden="true">·</span>
					<span class="backupridge-status-bar__value" id="backupridge-status-running-phase">—</span>
					<span class="backupridge-status-bar__separator" aria-hidden="true">·</span>
					<span class="backupridge-status-bar__value" id="backupridge-status-running-pct">0%</span>
				</div>
				<div class="backupridge-status-bar__right">
					<button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--sm" id="backupridge-status-running-stop-btn">
						<span class="dashicons dashicons-no" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></span>
					</button>
				</div>
			</div>
		</div>

		<?php if ( backupridge_should_show_offsite_card() ) : ?>
			<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/offsite-protection-card.php'; ?>
		<?php endif; ?>

		<!-- Section 2: Manual backup form -->
		<div class="backupridge-card backupridge-card--backup-now" id="backupridge-backup-now-form">
			<h2 class="backupridge-card__title">
				<span class="dashicons dashicons-backup" aria-hidden="true"></span>
				<?php esc_html_e( 'Start Backup', 'backupridge' ); ?>
			</h2>

			<!-- Form disabled overlay (shown when backup is running) -->
			<div id="backupridge-form-overlay" class="backupridge-form-overlay" style="display: none;" aria-hidden="true">
				<div class="backupridge-form-overlay__content">
					<span class="dashicons dashicons-backup" aria-hidden="true"></span>
					<p class="backupridge-form-overlay__message"><?php esc_html_e( 'A backup is currently in progress. Please wait for it to complete before starting a new backup.', 'backupridge' ); ?></p>
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-form-overlay__scroll" id="backupridge-form-overlay-scroll-progress">
						<?php esc_html_e( 'Scroll to backup progress', 'backupridge' ); ?>
						<span aria-hidden="true">↓</span>
					</button>
				</div>
			</div>

			<form id="backupridge-backup-form" class="backupridge-backup-form">
				<fieldset class="backupridge-form-group">
					<legend class="backupridge-form-group__label"><?php esc_html_e( 'What to back up:', 'backupridge' ); ?></legend>
					<div class="backupridge-form-group__actions">
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-components-select-all"><?php esc_html_e( 'Select all', 'backupridge' ); ?></button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-components-database-only"><?php esc_html_e( 'Database only', 'backupridge' ); ?></button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-components-files-only"><?php esc_html_e( 'Files only', 'backupridge' ); ?></button>
					</div>
					<div class="backupridge-component-groups" id="backupridge-component-groups">
						<div class="backupridge-component-group backupridge-component-group--essential">
							<p class="backupridge-component-group__heading"><?php esc_html_e( 'Essential', 'backupridge' ); ?></p>
							<p class="backupridge-component-group__hint"><?php esc_html_e( 'Most sites need these on every backup.', 'backupridge' ); ?></p>
							<div class="backupridge-checkbox-group">
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'All WordPress database tables (posts, users, settings, and plugin data).', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="database" checked>
									<span><?php esc_html_e( 'Database', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'Installed themes under wp-content/themes.', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="themes" checked>
									<span><?php esc_html_e( 'Themes', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'Regular plugins under wp-content/plugins (not must-use plugins).', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="plugins" checked>
									<span><?php esc_html_e( 'Plugins', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'Media library and uploads under wp-content/uploads.', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="uploads" checked>
									<span><?php esc_html_e( 'Uploads', 'backupridge' ); ?></span>
								</label>
							</div>
						</div>
						<div class="backupridge-component-group backupridge-component-group--additional">
							<p class="backupridge-component-group__heading"><?php esc_html_e( 'Additional', 'backupridge' ); ?></p>
							<p class="backupridge-component-group__hint"><?php esc_html_e( 'Optional paths for a fuller site copy. Hover a label for details.', 'backupridge' ); ?></p>
							<div class="backupridge-checkbox-group">
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'Must-use plugins under wp-content/mu-plugins (always loaded; not listed in the Plugins screen).', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="mu_plugins" checked>
									<span><?php esc_html_e( 'Must-Use Plugins', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'Other files under wp-content not covered above (caches, vendor folders, custom directories, languages, etc.).', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="wp_content_other" checked>
									<span><?php esc_html_e( 'Other wp-content', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox" title="<?php esc_attr_e( 'WordPress root, wp-admin, and wp-includes. May duplicate code you can re-download; include if you want a full tree for restore.', 'backupridge' ); ?>">
									<input type="checkbox" name="components[]" value="wp_core" checked>
									<span><?php esc_html_e( 'WordPress core', 'backupridge' ); ?></span>
								</label>
							</div>
						</div>
					</div>
				</fieldset>

				<fieldset class="backupridge-form-group">
					<legend class="backupridge-form-group__label"><?php esc_html_e( 'Where to store:', 'backupridge' ); ?></legend>
					<div class="backupridge-checkbox-group">
						<label class="backupridge-checkbox">
							<input type="checkbox" name="destinations[]" value="local" checked>
							<span><?php esc_html_e( 'Local Storage', 'backupridge' ); ?></span>
						</label>
						<!-- Remote providers will be injected here via JavaScript -->
					</div>
					<p class="backupridge-form-group__help">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: URL to the Remote Storage admin screen. */
								__( 'Add remote storage in Settings → <a class="backupridge-dashboard-storage-help-link" href="%s">Remote Storage</a>.', 'backupridge' ),
								esc_url( admin_url( 'admin.php?page=backupridge-storage' ) )
							),
							[
								'a' => [
									'class' => true,
									'href'  => true,
								],
							]
						);
						?>
					</p>
				</fieldset>

				<div class="backupridge-form-group">
					<label for="backupridge-backup-note" class="backupridge-form-group__label">
						<?php esc_html_e( 'Note (optional):', 'backupridge' ); ?>
					</label>
					<input
						type="text"
						id="backupridge-backup-note"
						name="note"
						class="backupridge-input"
						maxlength="255"
						placeholder="<?php esc_attr_e( 'e.g., Before plugin update', 'backupridge' ); ?>"
					>
				</div>

				<div class="backupridge-form-group">
					<button type="submit" class="backupridge-btn backupridge-btn--primary backupridge-btn--lg">
						<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Start Backup', 'backupridge' ); ?></span>
					</button>
				</div>
			</form>
		</div>

		<!-- Section 3: Active Backup Panel (Hidden Initially) -->
		<div class="backupridge-card backupridge-card--active-backup" id="backupridge-active-backup-panel" style="display: none;" aria-live="polite" tabindex="-1">
			<h2 class="backupridge-card__title">
				<?php esc_html_e( 'Backup in Progress', 'backupridge' ); ?>
			</h2>

			<!-- Completion notice (shown when backup finishes, persistent) -->
			<div id="backupridge-completion-notice" class="backupridge-notice backupridge-notice--success" style="display: none;" role="alert" aria-live="assertive"></div>

			<!-- Completion summary (shown when backup completes successfully) -->
			<?php
			$backupridge_completion_help_original = __( 'Estimated total size of the selected components (database and files) before compression, based on what was scanned.', 'backupridge' );
			$backupridge_completion_help_archive  = __( 'Size of the generated backup archive on disk (single file or combined size of split parts), after compression.', 'backupridge' );
			?>
			<div id="backupridge-completion-summary" class="backupridge-completion-summary" style="display: none;" role="region" aria-label="Backup Summary">
				<div class="backupridge-completion-summary__header">
					<?php backupridge_render_logo_icon( 24, 'backupridge-completion-summary__icon' ); ?>
					<h3 class="backupridge-completion-summary__title"><?php esc_html_e( 'Backup Complete', 'backupridge' ); ?></h3>
				</div>
				<div class="backupridge-completion-summary__content">
					<div class="backupridge-completion-summary__stat">
						<span class="backupridge-completion-summary__stat-label backupridge-completion-summary__stat-label--with-help">
							<span class="backupridge-completion-summary__stat-label-text"><?php esc_html_e( 'Original size:', 'backupridge' ); ?></span>
							<button
								type="button"
								class="backupridge-completion-summary__help"
								title="<?php echo esc_attr( $backupridge_completion_help_original ); ?>"
								aria-label="<?php echo esc_attr( $backupridge_completion_help_original ); ?>"
							>
								<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							</button>
						</span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-size-on-disk">—</span>
					</div>
					<div class="backupridge-completion-summary__stat">
						<span class="backupridge-completion-summary__stat-label backupridge-completion-summary__stat-label--with-help">
							<span class="backupridge-completion-summary__stat-label-text"><?php esc_html_e( 'Archive size:', 'backupridge' ); ?></span>
							<button
								type="button"
								class="backupridge-completion-summary__help"
								title="<?php echo esc_attr( $backupridge_completion_help_archive ); ?>"
								aria-label="<?php echo esc_attr( $backupridge_completion_help_archive ); ?>"
							>
								<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							</button>
						</span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-size">—</span>
					</div>
					<div class="backupridge-completion-summary__stat" id="backupridge-summary-compression-row" style="display: none;">
						<span class="backupridge-completion-summary__stat-label"><?php esc_html_e( 'Compression:', 'backupridge' ); ?></span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-compression">—</span>
					</div>
					<div class="backupridge-completion-summary__stat">
						<span class="backupridge-completion-summary__stat-label"><?php esc_html_e( 'Files Processed:', 'backupridge' ); ?></span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-files">—</span>
					</div>
					<div class="backupridge-completion-summary__stat">
						<span class="backupridge-completion-summary__stat-label"><?php esc_html_e( 'Duration:', 'backupridge' ); ?></span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-duration">—</span>
					</div>
					<div class="backupridge-completion-summary__stat">
						<span class="backupridge-completion-summary__stat-label"><?php esc_html_e( 'Archive Parts:', 'backupridge' ); ?></span>
						<span class="backupridge-completion-summary__stat-value" id="backupridge-summary-parts">—</span>
					</div>
					<details class="backupridge-completion-summary__explainer backupridge-mt-sm">
						<summary class="backupridge-completion-summary__explainer-summary"><?php esc_html_e( 'What do these sizes mean?', 'backupridge' ); ?></summary>
						<p class="backupridge-text-secondary backupridge-text-small backupridge-mb-0">
							<?php
							echo esc_html( $backupridge_completion_help_original . ' ' . $backupridge_completion_help_archive );
							?>
						</p>
						<?php
						$backupridge_completion_docs_url = function_exists( 'backupridge_get_docs_url' ) ? backupridge_get_docs_url() : '';
						if ( '' !== $backupridge_completion_docs_url ) :
							?>
						<p class="backupridge-text-secondary backupridge-text-small backupridge-mb-0 backupridge-mt-sm">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: %s: Documentation URL. */
									__( 'More detail: <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a>.', 'backupridge' ),
									esc_url( $backupridge_completion_docs_url )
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
						<?php endif; ?>
					</details>
				</div>
			</div>

			<!-- Progress Bar Layer 1: Overall Progress (F1, F5, F8) -->
			<div class="backupridge-progress-section">
				<span id="backupridge-progress-heading" class="backupridge-progress-section__heading" data-overall-label="<?php esc_attr_e( 'Overall', 'backupridge' ); ?>" data-overall-tooltip="<?php esc_attr_e( 'Based on estimated workload per phase.', 'backupridge' ); ?>" title="<?php esc_attr_e( 'Based on estimated workload per phase.', 'backupridge' ); ?>"><?php esc_html_e( 'Overall', 'backupridge' ); ?></span>
				<div class="backupridge-progress" role="progressbar" aria-labelledby="backupridge-progress-heading" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
					<div class="backupridge-progress__fill" style="width: 0%;">
						<span class="backupridge-progress__label">0%</span>
					</div>
				</div>
			</div>

			<!-- Progress Bar Layer 2: Phase Timeline (F5, F8) -->
			<span class="backupridge-phase-timeline__heading"><?php esc_html_e( 'Phases', 'backupridge' ); ?></span>
			<div class="backupridge-phase-timeline">
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--init" data-phase="init">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--db" data-phase="db">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--files" data-phase="files">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--archive" data-phase="archive">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--upload" data-phase="upload">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
				<div class="backupridge-phase-timeline__segment backupridge-phase-timeline__segment--finalize" data-phase="finalize">
					<div class="backupridge-phase-timeline__fill"></div>
				</div>
			</div>

			<!-- Phase Labels -->
			<div class="backupridge-phase-labels">
				<span class="backupridge-phase-label" data-phase="init"><?php esc_html_e( 'Setup', 'backupridge' ); ?></span>
				<span class="backupridge-phase-label" data-phase="db"><?php esc_html_e( 'Database', 'backupridge' ); ?></span>
				<span class="backupridge-phase-label" data-phase="files"><?php esc_html_e( 'Files', 'backupridge' ); ?></span>
				<span class="backupridge-phase-label" data-phase="archive"><?php esc_html_e( 'Archive', 'backupridge' ); ?></span>
				<span class="backupridge-phase-label" data-phase="upload"><?php esc_html_e( 'Upload', 'backupridge' ); ?></span>
				<span class="backupridge-phase-label" data-phase="finalize"><?php esc_html_e( 'Finish', 'backupridge' ); ?></span>
			</div>

			<!-- Status Detail Grid -->
			<div class="backupridge-status-details">
				<div class="backupridge-status-details__left">
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'Phase:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-phase"><?php esc_html_e( 'Initializing...', 'backupridge' ); ?></span>
					</div>
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'Current:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-current">—</span>
					</div>
					<div class="backupridge-status-detail">
						<strong title="<?php esc_attr_e( 'Total files across all components in this backup', 'backupridge' ); ?>"><?php esc_html_e( 'Files:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-processed">0 / 0</span>
					</div>
					<div class="backupridge-status-detail">
						<strong title="<?php esc_attr_e( 'Total source data read across all components (before compression)', 'backupridge' ); ?>"><?php esc_html_e( 'Data (source):', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-data">0 B / 0 B</span>
					</div>
					<div class="backupridge-status-detail" id="backupridge-status-uploaded-row" style="display: none;">
						<strong title="<?php esc_attr_e( 'Archive parts and data sent to remote destinations so far this phase', 'backupridge' ); ?>"><?php esc_html_e( 'Uploaded:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-uploaded">—</span>
					</div>
				</div>
				<div class="backupridge-status-details__right">
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'Speed:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-speed">—</span>
					</div>
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'Elapsed:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-elapsed">0s</span>
					</div>
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'ETA:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-eta"><?php esc_html_e( 'Calculating...', 'backupridge' ); ?></span>
					</div>
					<div class="backupridge-status-detail">
						<strong><?php esc_html_e( 'Resumptions:', 'backupridge' ); ?></strong>
						<span class="backupridge-status-detail__value" id="backupridge-status-resumptions">— / —</span>
					</div>
				</div>
			</div>

			<!-- #1083: Per-destination upload breakdown, expandable. Hidden by single-destination
			     jobs and collapsed to the plain Uploaded row above whenever upload_destinations_total
			     is absent, 0, or 1 (backupridge-progress.js). -->
			<div id="backupridge-upload-destinations" class="backupridge-upload-destinations" style="display: none;">
				<button type="button" id="backupridge-upload-destinations-toggle" class="backupridge-upload-destinations__toggle" aria-expanded="false" aria-controls="backupridge-upload-destinations-list">
					<?php esc_html_e( 'Show destination breakdown', 'backupridge' ); ?>
				</button>
				<ul id="backupridge-upload-destinations-list" class="backupridge-upload-destinations__list" hidden></ul>
			</div>

			<!-- F16: Paused-between-resumptions indicator (shown when status is stale > 60s) -->
			<div id="backupridge-status-paused" class="backupridge-status-paused" style="display: none;" aria-hidden="true">
				<?php esc_html_e( 'Paused between resumptions — progress will update when the next segment runs.', 'backupridge' ); ?>
			</div>

			<!-- F17: Screen reader live region for progress announcements -->
			<div id="backupridge-status-announcer" class="backupridge-status-announcer screen-reader-text" aria-live="polite" aria-atomic="true"></div>

			<!-- Live Log Feed (F10: Simple/Technical toggle) -->
			<div class="backupridge-log-viewer-actions">
				<span class="backupridge-log-viewer-actions__label"><?php esc_html_e( 'Log:', 'backupridge' ); ?></span>
				<div class="backupridge-log-view-mode" role="group" aria-label="<?php esc_attr_e( 'Log view mode', 'backupridge' ); ?>">
					<button type="button" class="backupridge-log-view-mode__btn is-active" data-mode="simple" aria-pressed="true"><?php esc_html_e( 'Simple', 'backupridge' ); ?></button>
					<button type="button" class="backupridge-log-view-mode__btn" data-mode="technical" aria-pressed="false"><?php esc_html_e( 'Technical', 'backupridge' ); ?></button>
				</div>
			</div>
			<div class="backupridge-log-viewer backupridge-log-viewer--compact backupridge-log-viewer--simple" id="backupridge-active-backup-log" data-view-mode="simple"></div>

			<!-- Failed Backup Alert (shown when backup fails) -->
			<div id="backupridge-failed-alert" class="backupridge-failed-alert" style="display: none;" role="alert" aria-live="assertive">
				<div class="backupridge-failed-alert__content">
					<span class="backupridge-failed-alert__icon dashicons dashicons-warning" aria-hidden="true"></span>
					<div class="backupridge-failed-alert__text">
						<strong class="backupridge-failed-alert__title"><?php esc_html_e( 'Backup Failed', 'backupridge' ); ?></strong>
						<p class="backupridge-failed-alert__message" id="backupridge-failed-message"></p>
					</div>
				</div>
				<div class="backupridge-failed-alert__actions">
					<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-continue-backup-btn" title="<?php esc_attr_e( 'Resume this backup from last checkpoint (same job).', 'backupridge' ); ?>">
						<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Continue', 'backupridge' ); ?></span>
					</button>
					<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-retry-backup-btn" title="<?php esc_attr_e( 'Start a new backup with same options.', 'backupridge' ); ?>">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Retry (new backup)', 'backupridge' ); ?></span>
					</button>
					<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-view-log-from-failed-btn">
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'View Full Log', 'backupridge' ); ?></span>
					</button>
				</div>
			</div>

			<!-- Action Buttons -->
			<div class="backupridge-active-backup__actions">
				<button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--outline" id="backupridge-stop-backup-btn">
					<span class="dashicons dashicons-no" aria-hidden="true"></span>
					<span class="backupridge-btn__text"><?php esc_html_e( 'Cancel Backup', 'backupridge' ); ?></span>
				</button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-logs' ) ); ?>" class="backupridge-btn backupridge-btn--secondary">
					<?php esc_html_e( 'View Full Log →', 'backupridge' ); ?>
				</a>
			</div>
		</div>

		<!-- Section 3b: Restore points (#783, part of epic #778; pre-migration points #323). Hidden
			until populated with at least one snapshot, so sites with the feature on but no update
			history yet don't see an empty section. -->
		<div class="backupridge-card backupridge-card--restore-points" id="backupridge-restore-points-card" style="display: none;">
			<div class="backupridge-card__header">
				<h2 class="backupridge-card__title">
					<span class="dashicons dashicons-backup" aria-hidden="true"></span>
					<?php esc_html_e( 'Restore points', 'backupridge' ); ?>
				</h2>
			</div>
			<p class="backupridge-card__description">
				<?php esc_html_e( 'Snapshots taken automatically before a plugin, theme, or core update, or before an incoming push migration overwrites this site. Roll back in one click if something goes wrong.', 'backupridge' ); ?>
			</p>
			<ul class="backupridge-restore-points-list" id="backupridge-restore-points-list" aria-live="polite"></ul>
		</div>

		<!-- Section 3c: URL Search & Replace (ad-hoc tool, #718). Lives next to Restore, not
			after Backup History, since it exists to support Restore; collapsed by default
			since it's a rare, irreversible action most users never touch (#838). -->
		<div class="backupridge-collapsible backupridge-collapsible--url-search-replace" id="backupridge-url-search-replace-card">
			<button type="button" class="backupridge-collapsible__header" aria-expanded="false" aria-controls="backupridge-url-search-replace-content">
				<h2 class="backupridge-collapsible__title">
					<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
					<?php esc_html_e( 'URL Search & Replace', 'backupridge' ); ?>
				</h2>
				<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
			</button>
			<div id="backupridge-url-search-replace-content" class="backupridge-collapsible__content" role="region">
				<p class="backupridge-text-secondary backupridge-text-small">
					<?php esc_html_e( 'Replace an old domain with a new one everywhere in your database, including serialized data. Use this after moving your site, or to fix up URLs a restore did not catch.', 'backupridge' ); ?>
				</p>
				<div class="backupridge-form-group backupridge-warning-box">
					<div class="backupridge-warning-box__content">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<div>
							<p class="backupridge-m-0"><?php esc_html_e( 'This rewrites your live database directly and cannot be undone automatically. Take a backup first.', 'backupridge' ); ?></p>
						</div>
					</div>
				</div>
				<div class="backupridge-form-group">
					<label for="backupridge-url-search-replace-old"><?php esc_html_e( 'Old URL', 'backupridge' ); ?></label>
					<input type="url" id="backupridge-url-search-replace-old" class="backupridge-input" placeholder="https://old-site.example">
				</div>
				<div class="backupridge-form-group">
					<label for="backupridge-url-search-replace-new"><?php esc_html_e( 'New URL', 'backupridge' ); ?></label>
					<input type="url" id="backupridge-url-search-replace-new" class="backupridge-input" placeholder="https://new-site.example">
				</div>
				<label class="backupridge-checkbox backupridge-mb-sm" for="backupridge-url-search-replace-ack">
					<input type="checkbox" id="backupridge-url-search-replace-ack" value="1">
					<span><?php esc_html_e( 'I have a backup and understand this changes the database directly.', 'backupridge' ); ?></span>
				</label>
				<div class="backupridge-form-group">
					<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-url-search-replace-run" disabled>
						<?php esc_html_e( 'Run Search & Replace', 'backupridge' ); ?>
					</button>
					<span id="backupridge-url-search-replace-result" class="backupridge-text-secondary backupridge-text-small" role="status" aria-live="polite"></span>
				</div>
			</div>
		</div>

		<!-- Section 4: Backup History Table -->
		<div class="backupridge-card backupridge-card--history">
			<div class="backupridge-card__header">
				<h2 class="backupridge-card__title">
					<?php esc_html_e( 'Backup History', 'backupridge' ); ?>
				</h2>
				<div class="backupridge-card__actions backupridge-card__actions--history-split" role="toolbar" aria-label="<?php esc_attr_e( 'Backup history actions', 'backupridge' ); ?>">
					<div class="backupridge-history-actions__secondary" role="group" aria-label="<?php esc_attr_e( 'Import, discover, and filter', 'backupridge' ); ?>">
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-import-backup-trigger" id="backupridge-import-backup-btn">
							<span class="dashicons dashicons-upload" aria-hidden="true"></span>
							<?php esc_html_e( 'Import Backup', 'backupridge' ); ?>
						</button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-scan-backups-trigger" id="backupridge-scan-backups-btn">
							<span class="dashicons dashicons-search" aria-hidden="true"></span>
							<?php esc_html_e( 'Discover local backups', 'backupridge' ); ?>
						</button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-filter-backups-btn" aria-expanded="false">
							<span class="dashicons dashicons-filter" aria-hidden="true"></span>
							<?php esc_html_e( 'Filter', 'backupridge' ); ?>
							<span class="backupridge-filter-count" id="backupridge-filter-active-count" style="display:none" aria-label="<?php esc_attr_e( 'Active filters', 'backupridge' ); ?>"></span>
						</button>
					</div>
					<button type="button" class="backupridge-btn backupridge-btn--primary backupridge-history-actions__quick-restore" id="backupridge-quick-restore-btn">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php esc_html_e( 'Quick Restore', 'backupridge' ); ?>
					</button>
				</div>
			</div>

			<!-- Discover local backups: read-only preview, per-dataset register action (#464) -->
			<div class="backupridge-local-scan-results" id="backupridge-local-scan-results" style="display: none;"></div>

			<!-- Filter Panel (Slide-down) -->
			<div class="backupridge-filter-panel" id="backupridge-filter-panel" aria-hidden="true">
				<div class="backupridge-filter-panel__content">
					<div class="backupridge-filter-group">
						<label class="backupridge-form-group__label"><?php esc_html_e( 'Status', 'backupridge' ); ?></label>
						<div class="backupridge-checkbox-group">
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_status[]" value="complete" checked>
								<span><?php esc_html_e( 'Complete', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_status[]" value="running" checked>
								<span><?php esc_html_e( 'Running or queued', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_status[]" value="failed" checked>
								<span><?php esc_html_e( 'Failed', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_status[]" value="aborted" checked>
								<span><?php esc_html_e( 'Stopped', 'backupridge' ); ?></span>
							</label>
						</div>
					</div>
					<div class="backupridge-filter-group">
						<label class="backupridge-form-group__label"><?php esc_html_e( 'Date Range', 'backupridge' ); ?></label>
						<div class="backupridge-filter-date-range">
							<input type="date" id="backupridge-filter-date-from" class="backupridge-input backupridge-input--sm" aria-label="<?php esc_attr_e( 'From date', 'backupridge' ); ?>">
							<span><?php esc_html_e( 'to', 'backupridge' ); ?></span>
							<input type="date" id="backupridge-filter-date-to" class="backupridge-input backupridge-input--sm" aria-label="<?php esc_attr_e( 'To date', 'backupridge' ); ?>">
						</div>
					</div>
					<div class="backupridge-filter-group">
						<label class="backupridge-form-group__label"><?php esc_html_e( 'Components', 'backupridge' ); ?></label>
						<div class="backupridge-checkbox-group">
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="database">
								<span><?php esc_html_e( 'Database', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="themes">
								<span><?php esc_html_e( 'Themes', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="plugins">
								<span><?php esc_html_e( 'Plugins', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="mu_plugins">
								<span><?php esc_html_e( 'Must-Use Plugins', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="uploads">
								<span><?php esc_html_e( 'Uploads', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="wp_content_other">
								<span><?php esc_html_e( 'Other', 'backupridge' ); ?></span>
							</label>
							<label class="backupridge-checkbox">
								<input type="checkbox" name="filter_components[]" value="wp_core">
								<span><?php esc_html_e( 'Core', 'backupridge' ); ?></span>
							</label>
						</div>
					</div>
					<div class="backupridge-filter-group">
						<label class="backupridge-form-group__label"><?php esc_html_e( 'Storage', 'backupridge' ); ?></label>
						<select id="backupridge-filter-storage" class="backupridge-input backupridge-input--sm">
							<option value=""><?php esc_html_e( 'All Storage', 'backupridge' ); ?></option>
							<option value="local"><?php esc_html_e( 'Local', 'backupridge' ); ?></option>
						</select>
					</div>
					<div class="backupridge-filter-group">
						<label class="backupridge-checkbox">
							<input type="checkbox" id="backupridge-filter-show-fileless">
							<span><?php esc_html_e( 'Show backups with no files', 'backupridge' ); ?></span>
						</label>
					</div>
					<div class="backupridge-filter-actions">
						<button type="button" class="backupridge-btn backupridge-btn--primary backupridge-btn--sm" id="backupridge-filter-apply">
							<?php esc_html_e( 'Apply Filters', 'backupridge' ); ?>
						</button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-filter-clear">
							<?php esc_html_e( 'Clear', 'backupridge' ); ?>
						</button>
					</div>
				</div>
			</div>

			<!-- Inline empty state when no backups and no filters (keeps card visible) -->
			<div id="backupridge-history-empty-inline" class="backupridge-history-empty-inline" style="display: none;" aria-live="polite">
				<?php backupridge_render_logo_icon( 48, 'backupridge-history-empty-inline__icon' ); ?>
				<h3 class="backupridge-history-empty-inline__title"><?php esc_html_e( 'Your ridge is clear', 'backupridge' ); ?></h3>
				<p class="backupridge-history-empty-inline__description"><?php esc_html_e( 'Create your first backup to start protecting your site.', 'backupridge' ); ?></p>
				<a href="#backupridge-backup-now-form" class="backupridge-btn backupridge-btn--primary backupridge-btn--sm">
					<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
					<?php esc_html_e( 'Create First Backup', 'backupridge' ); ?>
				</a>
				<?php
				/*
				 * Recovery branch (#716). An empty history has two very different causes, and only
				 * one of them is "new user". The other is a site being rebuilt after a crash or
				 * host move, whose backups already exist — on their computer, on this server, or
				 * in the remote storage the old site uploaded to. That user has no reason to guess
				 * that "Find backups in this storage" on the Storage page is what rescues them, so
				 * the three routes are named here, where they actually look.
				 *
				 * The first two buttons carry the same trigger classes as the toolbar's Import /
				 * Discover buttons and are bound by the same handlers — no duplicated logic.
				 */
				?>
				<p class="backupridge-history-empty-inline__recovery-lead backupridge-text-secondary backupridge-text-small">
					<?php esc_html_e( 'Already have BackupRidge backups? Restoring or moving a site?', 'backupridge' ); ?>
				</p>
				<div class="backupridge-history-empty-inline__recovery">
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-import-backup-trigger">
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<?php esc_html_e( 'Import a backup file', 'backupridge' ); ?>
					</button>
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-scan-backups-trigger">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<?php esc_html_e( 'Scan this server', 'backupridge' ); ?>
					</button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-storage' ) ); ?>" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm">
						<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
						<?php esc_html_e( 'Find backups in remote storage', 'backupridge' ); ?>
					</a>
				</div>
			</div>

			<div id="backupridge-history-bulk-actions" class="backupridge-history-bulk-actions" style="display:none;">
				<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-history-bulk-select-all"><?php esc_html_e( 'Select All', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-history-bulk-select-none"><?php esc_html_e( 'Deselect All', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--sm" id="backupridge-history-bulk-delete"><?php esc_html_e( 'Delete Selected', 'backupridge' ); ?></button>
			</div>

			<div class="backupridge-table-container">
				<table class="backupridge-table backupridge-table--history">
					<thead>
						<tr>
							<th><input type="checkbox" id="backupridge-history-select-all" aria-label="<?php esc_attr_e( 'Select all backups', 'backupridge' ); ?>"></th>
							<th class="backupridge-sortable" data-sort="date">
								<?php esc_html_e( 'Backup', 'backupridge' ); ?>
								<span class="backupridge-sort-indicator"></span>
							</th>
							<th><?php esc_html_e( 'Components', 'backupridge' ); ?></th>
							<th class="backupridge-sortable backupridge-cell-duration" data-sort="duration">
								<?php esc_html_e( 'Duration', 'backupridge' ); ?>
								<span class="backupridge-sort-indicator"></span>
							</th>
							<th class="backupridge-sortable backupridge-cell-size" data-sort="size">
								<?php esc_html_e( 'Size', 'backupridge' ); ?>
								<span class="backupridge-sort-indicator"></span>
							</th>
							<th><?php esc_html_e( 'Storage', 'backupridge' ); ?></th>
							<th class="backupridge-sortable" data-sort="status">
								<?php esc_html_e( 'Status', 'backupridge' ); ?>
								<span class="backupridge-sort-indicator"></span>
							</th>
							<th><?php esc_html_e( 'Actions', 'backupridge' ); ?></th>
						</tr>
					</thead>
					<tbody id="backupridge-backup-history-tbody" data-ssr="<?php echo ! empty( $backupridge_ssr_history['jobs'] ) ? '1' : '0'; ?>">
						<?php
						if ( ! empty( $backupridge_ssr_history['jobs'] ) ) {
							require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/dashboard-history-ssr.php';
						}
						?>
					</tbody>
				</table>
			</div>

			<!-- Pagination (populated by JS) -->
			<div class="backupridge-table-pagination" id="backupridge-backup-pagination">
				<div class="backupridge-table-pagination__per-page">
					<label for="backupridge-pagination-per-page" class="backupridge-table-pagination__label"><?php esc_html_e( 'Show:', 'backupridge' ); ?></label>
					<select id="backupridge-pagination-per-page" class="backupridge-input backupridge-input--sm">
						<option value="10">10</option>
						<option value="25">25</option>
						<option value="50">50</option>
					</select>
				</div>
				<div class="backupridge-table-pagination__info" id="backupridge-pagination-info"></div>
				<div class="backupridge-table-pagination__controls">
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-pagination-prev" disabled>
						<?php esc_html_e( '← Previous', 'backupridge' ); ?>
					</button>
					<div class="backupridge-table-pagination__pages" id="backupridge-pagination-pages" role="navigation" aria-label="<?php esc_attr_e( 'Go to page', 'backupridge' ); ?>"></div>
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-pagination-next">
						<?php esc_html_e( 'Next →', 'backupridge' ); ?>
					</button>
				</div>
			</div>
		</div>

		<!-- Empty State: No Backups (Hidden Initially; inline empty is inside History card) -->
		<div class="backupridge-empty-state" id="backupridge-empty-state-no-backups" style="display: none;">
			<?php backupridge_render_logo_icon( 64, 'backupridge-empty-state__brand-icon' ); ?>
			<h3 class="backupridge-empty-state__title"><?php esc_html_e( 'Your ridge is clear', 'backupridge' ); ?></h3>
			<p class="backupridge-empty-state__description">
				<?php esc_html_e( 'Create your first backup to start protecting your site.', 'backupridge' ); ?>
			</p>
			<a href="#backupridge-backup-now-form" class="backupridge-btn backupridge-btn--primary">
				<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
				<?php esc_html_e( 'Create First Backup', 'backupridge' ); ?>
			</a>
			<?php // Recovery branch (#716) — see the inline empty state above for the rationale. ?>
			<p class="backupridge-empty-state__recovery-lead backupridge-text-secondary backupridge-text-small">
				<?php esc_html_e( 'Already have BackupRidge backups? Restoring or moving a site?', 'backupridge' ); ?>
			</p>
			<div class="backupridge-empty-state__recovery">
				<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-import-backup-trigger">
					<span class="dashicons dashicons-upload" aria-hidden="true"></span>
					<?php esc_html_e( 'Import a backup file', 'backupridge' ); ?>
				</button>
				<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-scan-backups-trigger">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<?php esc_html_e( 'Scan this server', 'backupridge' ); ?>
				</button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-storage' ) ); ?>" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm">
					<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
					<?php esc_html_e( 'Find backups in remote storage', 'backupridge' ); ?>
				</a>
			</div>
		</div>

		<!-- Empty State: No Matching Backups (Hidden Initially) -->
		<div class="backupridge-empty-state" id="backupridge-empty-state-no-matches" style="display: none;">
			<span class="backupridge-empty-state__icon dashicons dashicons-search" aria-hidden="true"></span>
			<h3 class="backupridge-empty-state__title"><?php esc_html_e( 'No backups match your filters', 'backupridge' ); ?></h3>
			<p class="backupridge-empty-state__description">
				<?php esc_html_e( 'Try adjusting your filter criteria or clear the filters to see all backups.', 'backupridge' ); ?>
			</p>
			<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-empty-state-clear-filters">
				<span class="dashicons dashicons-filter" aria-hidden="true"></span>
				<?php esc_html_e( 'Clear Filters', 'backupridge' ); ?>
			</button>
		</div>
	</div>

	<!-- Toast Container -->
	<div class="backupridge-toast-container" role="status" aria-live="polite"></div>

	<!-- Import Backup (Upload) Modal -->
	<div class="backupridge-modal" id="backupridge-upload-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title"><?php esc_html_e( 'Import Backup', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<div class="backupridge-upload-zone" id="backupridge-upload-zone">
					<span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span>
					<p><?php esc_html_e( 'Drop backup files here or', 'backupridge' ); ?></p>
					<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-upload-browse"><?php esc_html_e( 'Select Files', 'backupridge' ); ?></button>
					<p class="backupridge-upload-zone__hint"><?php esc_html_e( 'Accepts: .zip, .wpress', 'backupridge' ); ?></p>
				</div>
				<div id="backupridge-upload-success-state" class="backupridge-upload-success" style="display: none;">
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<h3><?php esc_html_e( 'Backup uploaded', 'backupridge' ); ?></h3>
					<p><?php esc_html_e( 'Your backup is ready. You can restore it now or upload another backup set.', 'backupridge' ); ?></p>
				</div>
				<div id="backupridge-upload-file-list" class="backupridge-upload-file-list"></div>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-upload-restore" style="display: none;"><?php esc_html_e( 'Restore now', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-upload-another" style="display: none;"><?php esc_html_e( 'Upload another', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-upload-cancel" style="display: none;"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-upload-start" style="display: none;"><?php esc_html_e( 'Upload', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-upload-close"><?php esc_html_e( 'Close', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Delete Backup Confirmation Modal -->
	<!-- Download file list modal (F-2) -->
	<div class="backupridge-modal" id="backupridge-download-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-download-modal-title"><?php esc_html_e( 'Download', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<div class="backupridge-download-modal-actions">
					<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-download-all-btn" style="display:none;">
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Download All', 'backupridge' ); ?></span>
					</button>
				</div>
				<div id="backupridge-download-file-list" class="backupridge-download-file-list"></div>
				<div id="backupridge-download-total" class="backupridge-download-total"></div>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-download-modal-close"><?php esc_html_e( 'Close', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<div class="backupridge-modal" id="backupridge-delete-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-delete-modal-title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Delete Backup', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<div class="backupridge-modal__callout backupridge-modal__callout--danger" role="alert">
					<p class="backupridge-modal__callout-title"><?php esc_html_e( 'This permanently removes the backup from your site.', 'backupridge' ); ?></p>
					<p class="backupridge-modal__callout-text"><?php esc_html_e( 'This action cannot be undone. Download anything you need to keep first.', 'backupridge' ); ?></p>
				</div>
				<p id="backupridge-delete-modal-message">
					<?php esc_html_e( 'Are you sure you want to delete this backup?', 'backupridge' ); ?>
				</p>
				<div id="backupridge-delete-select-actions" class="backupridge-delete-select-actions" style="display:none;">
					<button type="button" class="backupridge-link-btn" id="backupridge-delete-select-all"><?php esc_html_e( 'Select all', 'backupridge' ); ?></button>
					<span class="backupridge-text-secondary" aria-hidden="true">/</span>
					<button type="button" class="backupridge-link-btn" id="backupridge-delete-select-none"><?php esc_html_e( 'None', 'backupridge' ); ?></button>
				</div>
				<div id="backupridge-delete-locations" class="backupridge-form-group">
					<!-- Populated dynamically by backupridge-dashboard.js -->
				</div>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-delete-modal-cancel">
					<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
				</button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-delete-modal-confirm">
					<span class="dashicons dashicons-trash" aria-hidden="true"></span>
					<span class="backupridge-btn__text"><?php esc_html_e( 'Delete Backup', 'backupridge' ); ?></span>
				</button>
			</div>
		</div>
	</div>

	<!-- Stop Backup Confirmation Modal -->
	<div class="backupridge-modal" id="backupridge-stop-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-stop-modal-title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Stop Backup', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<p id="backupridge-stop-modal-message">
					<?php esc_html_e( 'Are you sure you want to stop the current backup?', 'backupridge' ); ?>
				</p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-stop-modal-cancel">
					<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
				</button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-stop-modal-confirm">
					<span class="dashicons dashicons-no" aria-hidden="true"></span>
					<span class="backupridge-btn__text"><?php esc_html_e( 'Cancel Backup', 'backupridge' ); ?></span>
				</button>
			</div>
		</div>
	</div>

	<!-- Restore Backup Modal (UDD §10.3) -->
	<div class="backupridge-modal" id="backupridge-restore-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-restore-modal-title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Restore Backup', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<div class="backupridge-form-group" id="backupridge-restore-quick-choice" style="display: none;">
					<strong><?php esc_html_e( 'Restore from:', 'backupridge' ); ?></strong>
					<div class="backupridge-form-group">
						<label for="backupridge-restore-quick-select" class="screen-reader-text"><?php esc_html_e( 'Select a backup or upload a file', 'backupridge' ); ?></label>
						<select id="backupridge-restore-quick-select" class="backupridge-input">
							<option value=""><?php esc_html_e( '— Select a backup —', 'backupridge' ); ?></option>
						</select>
					</div>
					<p class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm">
						<?php esc_html_e( 'Or click Restore on any backup row to choose a source (local, remote, or upload).', 'backupridge' ); ?>
					</p>
				</div>
				<div id="backupridge-restore-interactive-fields">
				<p id="backupridge-restore-modal-backup-name" class="backupridge-text-secondary"></p>
				<div class="backupridge-form-group" id="backupridge-restore-source-section" style="display: none;">
					<strong><?php esc_html_e( 'Restore source:', 'backupridge' ); ?></strong>
					<div id="backupridge-restore-source-options" class="backupridge-form-group"></div>
					<div id="backupridge-restore-upload-wrap" class="backupridge-form-group" style="display: none;">
						<label for="backupridge-restore-upload-input"><?php esc_html_e( 'Backup archive', 'backupridge' ); ?></label>
						<input type="file" id="backupridge-restore-upload-input" accept=".zip,.wpress,application/zip,application/x-zip-compressed,application/octet-stream" aria-describedby="backupridge-restore-upload-desc">
						<p id="backupridge-restore-upload-desc" class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm"><?php esc_html_e( 'Upload a backup archive (.zip, or an All-in-One WP Migration .wpress file) to restore from.', 'backupridge' ); ?></p>
					</div>
				</div>
				<div class="backupridge-form-group backupridge-restore-warning-box" id="backupridge-restore-incremental-warning" style="display: none;" hidden>
					<p class="backupridge-m-0" id="backupridge-restore-incremental-warning-text">
						<strong><?php esc_html_e( 'Incomplete backup:', 'backupridge' ); ?></strong>
						<?php esc_html_e( 'This backup only contains files that changed since an earlier full backup. Restoring it by itself will leave your site incomplete unless the full backup is restored first.', 'backupridge' ); ?>
					</p>
					<label class="backupridge-checkbox backupridge-mt-sm" id="backupridge-restore-incremental-ack-label" for="backupridge-restore-incremental-ack">
						<input type="checkbox" id="backupridge-restore-incremental-ack" value="1">
						<span><?php esc_html_e( 'I understand this backup is incomplete on its own. Restore it anyway.', 'backupridge' ); ?></span>
					</label>
				</div>
				<div class="backupridge-form-group backupridge-restore-info-box" id="backupridge-restore-incremental-plan" style="display: none;" hidden>
					<p class="backupridge-m-0">
						<strong><?php esc_html_e( 'Differential backup:', 'backupridge' ); ?></strong>
						<span id="backupridge-restore-incremental-plan-text"></span>
					</p>
				</div>
				<p class="backupridge-form-group">
					<strong><?php esc_html_e( 'Restore components:', 'backupridge' ); ?></strong>
				</p>
				<div class="backupridge-form-group" id="backupridge-restore-components">
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-database" value="database"><span><?php esc_html_e( 'Database', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-themes" value="themes"><span><?php esc_html_e( 'Themes', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-plugins" value="plugins"><span><?php esc_html_e( 'Plugins', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-mu-plugins" value="mu_plugins"><span><?php esc_html_e( 'Must-Use Plugins', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-uploads" value="uploads"><span><?php esc_html_e( 'Uploads', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-other" value="wp_content_other"><span><?php esc_html_e( 'Other wp-content', 'backupridge' ); ?></span></label>
					<label class="backupridge-checkbox"><input type="checkbox" id="backupridge-restore-core" value="wp_core"><span><?php esc_html_e( 'WordPress core', 'backupridge' ); ?></span></label>
				</div>
				<p id="backupridge-restore-db-login-hint" class="backupridge-restore-db-login-hint backupridge-text-secondary backupridge-text-small backupridge-mt-sm backupridge-mb-0" style="display: none;" hidden role="note">
					<?php esc_html_e( 'Restoring the database may sign you out when it finishes. Log in again with the admin username and password from this backup.', 'backupridge' ); ?>
				</p>
				<div class="backupridge-form-group backupridge-restore-warning-box">
					<p class="backupridge-m-0">
						<?php esc_html_e( 'This will overwrite your current site data.', 'backupridge' ); ?>
					</p>
					<label class="backupridge-checkbox backupridge-mt-sm" for="backupridge-restore-pre-snapshot">
						<input type="checkbox" id="backupridge-restore-pre-snapshot" value="1">
						<span><?php esc_html_e( 'Before starting, save a safety copy of the current database on the server (SQL file). On large sites this can take a long time.', 'backupridge' ); ?></span>
					</label>
					<p class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm backupridge-mb-0">
						<?php esc_html_e( 'Safety SQL files are stored in your BackupRidge folder on the server (pre-restore-*.sql). They are not listed in Backup History.', 'backupridge' ); ?>
					</p>
				</div>
				<div class="backupridge-form-group">
					<label for="backupridge-restore-confirm-input"><?php esc_html_e( 'Type RESTORE to confirm:', 'backupridge' ); ?></label>
					<input type="text" id="backupridge-restore-confirm-input" class="backupridge-input" autocomplete="off" placeholder="RESTORE" aria-describedby="backupridge-restore-confirm-desc">
					<p id="backupridge-restore-confirm-desc" class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm"><?php esc_html_e( 'The button below is disabled until you type RESTORE exactly.', 'backupridge' ); ?></p>
				</div>
				</div>
				<div id="backupridge-restore-progress-section" class="backupridge-restore-progress-wrap backupridge-form-group" style="display: none;" hidden>
					<div id="backupridge-restore-progress" class="backupridge-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="<?php esc_attr_e( 'Restore progress', 'backupridge' ); ?>">
						<div class="backupridge-progress__fill" id="backupridge-restore-progress-fill" style="width: 0%;"></div>
						<span class="backupridge-progress__label" id="backupridge-restore-progress-label">0%</span>
					</div>
					<div class="backupridge-phase-timeline backupridge-restore-phase-timeline" role="list" aria-label="<?php esc_attr_e( 'Restore phases', 'backupridge' ); ?>">
						<div class="backupridge-phase-timeline__segment backupridge-restore-phase-timeline__segment--snapshot" data-restore-step="0" role="listitem"></div>
						<div class="backupridge-phase-timeline__segment backupridge-restore-phase-timeline__segment--extract" data-restore-step="1" role="listitem"></div>
						<div class="backupridge-phase-timeline__segment backupridge-restore-phase-timeline__segment--db" data-restore-step="2" role="listitem"></div>
						<div class="backupridge-phase-timeline__segment backupridge-restore-phase-timeline__segment--verify" data-restore-step="3" role="listitem"></div>
						<div class="backupridge-phase-timeline__segment backupridge-restore-phase-timeline__segment--done" data-restore-step="4" role="listitem"></div>
					</div>
					<div class="backupridge-phase-labels backupridge-restore-phase-labels">
						<span class="backupridge-phase-label" data-restore-step="0"><?php esc_html_e( 'Prepare', 'backupridge' ); ?></span>
						<span class="backupridge-phase-label" data-restore-step="1"><?php esc_html_e( 'Extract', 'backupridge' ); ?></span>
						<span class="backupridge-phase-label" data-restore-step="2"><?php esc_html_e( 'Database', 'backupridge' ); ?></span>
						<span class="backupridge-phase-label" data-restore-step="3"><?php esc_html_e( 'Verify', 'backupridge' ); ?></span>
						<span class="backupridge-phase-label" data-restore-step="4"><?php esc_html_e( 'Done', 'backupridge' ); ?></span>
					</div>
					<p id="backupridge-restore-stuck-hint" class="backupridge-restore-stuck-hint backupridge-text-small backupridge-mt-sm" style="display: none;" role="status" aria-live="polite"></p>
				</div>
				<div id="backupridge-restore-completion-summary" class="backupridge-restore-completion-summary backupridge-form-group" style="display: none;" hidden>
					<div class="backupridge-restore-completion-summary__header">
						<span class="dashicons backupridge-restore-completion-summary__icon dashicons-yes-alt" id="backupridge-restore-completion-icon" aria-hidden="true"></span>
						<h3 class="backupridge-restore-completion-summary__title" id="backupridge-restore-completion-heading"><?php esc_html_e( 'Restore completed successfully', 'backupridge' ); ?></h3>
					</div>
					<p class="backupridge-text-secondary backupridge-text-small" id="backupridge-restore-completion-components-intro"><?php esc_html_e( 'Restored components:', 'backupridge' ); ?></p>
					<ul class="backupridge-restore-completion-summary__list" id="backupridge-restore-completion-components-list"></ul>
					<div id="backupridge-restore-completion-warnings-wrap" class="backupridge-restore-completion-warnings" style="display: none;">
						<p class="backupridge-restore-completion-warnings__title"><?php esc_html_e( 'Warnings', 'backupridge' ); ?></p>
						<ul class="backupridge-restore-completion-warnings__list" id="backupridge-restore-completion-warnings-list"></ul>
					</div>
					<p id="backupridge-restore-completion-pre-snapshot-note" class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm" style="display: none;" hidden></p>
					<div id="backupridge-restore-url-mismatch" class="backupridge-form-group backupridge-warning-box" style="display: none;" hidden>
						<div class="backupridge-warning-box__content">
							<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
							<div>
								<p class="backupridge-m-0" id="backupridge-restore-url-mismatch-text"></p>
								<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-mt-sm" id="backupridge-restore-url-mismatch-check">
									<?php esc_html_e( 'Check URLs now', 'backupridge' ); ?>
								</button>
							</div>
						</div>
					</div>
					<div class="backupridge-restore-completion-summary__actions">
						<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-restore-open-site"><?php esc_html_e( 'Open Site', 'backupridge' ); ?></button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-restore-go-dashboard"><?php esc_html_e( 'Reload page', 'backupridge' ); ?></button>
						<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-restore-view-log"><?php esc_html_e( 'View Log', 'backupridge' ); ?></button>
					</div>
				</div>
				<div id="backupridge-restore-status-message" class="backupridge-form-group backupridge-restore-status-detail" style="display: none;"></div>
			</div>
			<div class="backupridge-modal__footer" id="backupridge-restore-modal-footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-restore-modal-cancel">
					<?php esc_html_e( 'Cancel', 'backupridge' ); ?>
				</button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-restore-start-btn" disabled aria-describedby="backupridge-restore-confirm-desc">
					<span class="dashicons dashicons-update" aria-hidden="true"></span>
					<span class="backupridge-btn__text"><?php esc_html_e( 'Start Restore', 'backupridge' ); ?></span>
				</button>
			</div>
		</div>
	</div>

	<!-- Log Viewer Modal -->
	<div class="backupridge-modal" id="backupridge-log-modal" aria-hidden="true" aria-modal="false" role="dialog" aria-labelledby="backupridge-log-modal-title">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-log-modal-title"><?php esc_html_e( 'Backup Log', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close dialog', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<div class="backupridge-log-modal-toolbar">
					<div class="backupridge-log-modal-filters">
						<select id="backupridge-log-modal-level-filter" class="backupridge-input backupridge-input--sm" aria-label="<?php esc_attr_e( 'Filter by level', 'backupridge' ); ?>">
							<option value=""><?php esc_html_e( 'All Levels', 'backupridge' ); ?></option>
							<option value="INFO"><?php esc_html_e( 'Info', 'backupridge' ); ?></option>
							<option value="WARNING"><?php esc_html_e( 'Warning', 'backupridge' ); ?></option>
							<option value="ERROR"><?php esc_html_e( 'Error', 'backupridge' ); ?></option>
							<option value="CRITICAL"><?php esc_html_e( 'Critical', 'backupridge' ); ?></option>
						</select>
						<input type="search" id="backupridge-log-modal-search" class="backupridge-input backupridge-input--sm" placeholder="<?php esc_attr_e( 'Search logs...', 'backupridge' ); ?>" aria-label="<?php esc_attr_e( 'Search logs', 'backupridge' ); ?>">
					</div>
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-log-modal-copy">
						<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Copy', 'backupridge' ); ?></span>
					</button>
					<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-log-modal-download">
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<span class="backupridge-btn__text"><?php esc_html_e( 'Download', 'backupridge' ); ?></span>
					</button>
				</div>
				<div class="backupridge-log-viewer backupridge-log-viewer--full" id="backupridge-log-modal-content">
					<div class="backupridge-empty-state backupridge-empty-state--compact">
						<span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span>
						<p class="backupridge-empty-state__description">
							<?php esc_html_e( 'Loading log...', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Page Footer -->
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/footer.php'; ?>
</div>

<?php
$backupridge_onboarding_settings_url = backupridge_get_setup_guide_url( 'schedule' );
$backupridge_onboarding_storage_url  = backupridge_get_setup_guide_url( 'storage' );
?>
<?php // data-modal-initial-focus: start on the visible step heading, not the header Close button (#710). ?>
<div class="backupridge-modal" id="backupridge-onboarding-wizard-modal" aria-hidden="true" aria-modal="false" role="dialog" aria-labelledby="backupridge-onboarding-wizard-modal-title" data-onboarding-stepper-root data-modal-initial-focus=".backupridge-onboarding-stepper__heading">
	<div class="backupridge-modal__backdrop"></div>
	<div class="backupridge-modal__container">
		<div class="backupridge-modal__header">
			<h2 class="backupridge-modal__title" id="backupridge-onboarding-wizard-modal-title"><?php esc_html_e( 'Get started with BackupRidge', 'backupridge' ); ?></h2>
			<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
		<div class="backupridge-modal__body">
			<div class="backupridge-onboarding-stepper" data-onboarding-stepper>
				<div class="backupridge-onboarding-stepper__dots" role="tablist" aria-label="<?php esc_attr_e( 'Setup steps', 'backupridge' ); ?>">
					<?php
					for ( $backupridge_si = 0; $backupridge_si < 4; $backupridge_si++ ) {
						$backupridge_step_num = (string) ( $backupridge_si + 1 );
						?>
					<button
						type="button"
						class="backupridge-onboarding-stepper__dot<?php echo 0 === $backupridge_si ? ' is-active' : ''; ?>"
						data-onboarding-step-dot="<?php echo esc_attr( (string) $backupridge_si ); ?>"
						role="tab"
						aria-selected="<?php echo 0 === $backupridge_si ? 'true' : 'false'; ?>"
						aria-controls="backupridge-onboarding-step-<?php echo esc_attr( (string) $backupridge_si ); ?>"
						id="backupridge-onboarding-tab-<?php echo esc_attr( (string) $backupridge_si ); ?>"
						tabindex="<?php echo 0 === $backupridge_si ? '0' : '-1'; ?>"
					>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: step number 1–4. */
							echo esc_html( sprintf( __( 'Step %s', 'backupridge' ), $backupridge_step_num ) );
							?>
						</span>
						<span class="screen-reader-text" data-onboarding-dot-done hidden><?php esc_html_e( '(completed)', 'backupridge' ); ?></span>
						<span aria-hidden="true"><?php echo esc_html( $backupridge_step_num ); ?></span>
					</button>
						<?php
					}
					?>
				</div>
				<div class="backupridge-onboarding-stepper__panels">
					<section
						class="backupridge-onboarding-stepper__panel"
						id="backupridge-onboarding-step-0"
						data-onboarding-step-panel="0"
						role="tabpanel"
						aria-labelledby="backupridge-onboarding-heading-0"
					>
						<h3 class="backupridge-onboarding-stepper__heading" id="backupridge-onboarding-heading-0" tabindex="-1"><?php esc_html_e( 'Welcome', 'backupridge' ); ?></h3>
						<div data-onboarding-welcome-default>
							<p class="backupridge-onboarding-stepper__text"><?php esc_html_e( 'Let’s set up backups in a few quick steps. You can leave anytime and return from the Dashboard.', 'backupridge' ); ?></p>
							<p class="backupridge-onboarding-stepper__restore-branch">
								<button type="button" class="backupridge-link-button" data-onboarding-restore-toggle>
									<?php esc_html_e( 'I’m restoring or moving an existing site →', 'backupridge' ); ?>
								</button>
							</p>
						</div>
						<?php
						/*
						 * Restore/move branch (#774, remaining scope of #716's ask 2). A user who
						 * already has BackupRidge backups elsewhere — old host, remote storage,
						 * archives on their computer — should not be routed through the fresh-setup
						 * schedule/storage/first-backup steps. This mirrors the Backup History empty
						 * state's recovery block (#716/#732) verbatim so the copy and destinations
						 * stay a single source of truth.
						 */
						?>
						<div data-onboarding-welcome-restore hidden>
							<p class="backupridge-onboarding-stepper__text"><?php esc_html_e( 'Skip fresh setup and go straight to finding your existing backups.', 'backupridge' ); ?></p>
							<p class="backupridge-history-empty-inline__recovery-lead backupridge-text-secondary backupridge-text-small">
								<?php esc_html_e( 'Already have BackupRidge backups?', 'backupridge' ); ?>
							</p>
							<div class="backupridge-history-empty-inline__recovery">
								<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-onboarding-restore-import-btn">
									<span class="dashicons dashicons-upload" aria-hidden="true"></span>
									<?php esc_html_e( 'Import a backup file', 'backupridge' ); ?>
								</button>
								<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm" id="backupridge-onboarding-restore-scan-btn">
									<span class="dashicons dashicons-search" aria-hidden="true"></span>
									<?php esc_html_e( 'Scan this server', 'backupridge' ); ?>
								</button>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-storage' ) ); ?>" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm">
									<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
									<?php esc_html_e( 'Find backups in remote storage', 'backupridge' ); ?>
								</a>
							</div>
							<p class="backupridge-onboarding-stepper__restore-branch">
								<button type="button" class="backupridge-link-button" data-onboarding-restore-back>
									<?php esc_html_e( '← Back to setup', 'backupridge' ); ?>
								</button>
							</p>
						</div>
					</section>
					<section
						class="backupridge-onboarding-stepper__panel"
						id="backupridge-onboarding-step-1"
						data-onboarding-step-panel="1"
						data-onboarding-step-task="schedule"
						role="tabpanel"
						aria-labelledby="backupridge-onboarding-heading-1"
						hidden
					>
						<h3 class="backupridge-onboarding-stepper__heading" id="backupridge-onboarding-heading-1" tabindex="-1"><?php esc_html_e( 'Schedule backups', 'backupridge' ); ?></h3>
						<p class="backupridge-onboarding-stepper__text"><?php esc_html_e( 'Automate backups on a schedule so your site stays protected without manual runs.', 'backupridge' ); ?></p>
						<p class="backupridge-onboarding-stepper__done" data-onboarding-step-done hidden>
							<span class="dashicons dashicons-yes" aria-hidden="true"></span>
							<?php esc_html_e( 'Scheduled backups are enabled.', 'backupridge' ); ?>
						</p>
						<p class="backupridge-onboarding-stepper__cta">
							<a
								class="backupridge-btn backupridge-btn--secondary"
								href="<?php echo esc_url( $backupridge_onboarding_settings_url ); ?>"
								data-onboarding-step-cta
								data-label-default="<?php esc_attr_e( 'Open schedule in Settings', 'backupridge' ); ?>"
								data-label-review="<?php esc_attr_e( 'Review schedule', 'backupridge' ); ?>"
							><?php esc_html_e( 'Open schedule in Settings', 'backupridge' ); ?></a>
						</p>
					</section>
					<section
						class="backupridge-onboarding-stepper__panel"
						id="backupridge-onboarding-step-2"
						data-onboarding-step-panel="2"
						data-onboarding-step-task="storage"
						role="tabpanel"
						aria-labelledby="backupridge-onboarding-heading-2"
						hidden
					>
						<h3 class="backupridge-onboarding-stepper__heading" id="backupridge-onboarding-heading-2" tabindex="-1"><?php esc_html_e( 'Remote storage', 'backupridge' ); ?></h3>
						<p class="backupridge-onboarding-stepper__text"><?php esc_html_e( 'Store copies off-site (FTP, cloud, and more) so backups survive server issues.', 'backupridge' ); ?></p>
						<p class="backupridge-onboarding-stepper__done" data-onboarding-step-done hidden>
							<span class="dashicons dashicons-yes" aria-hidden="true"></span>
							<?php esc_html_e( 'A remote destination is configured.', 'backupridge' ); ?>
						</p>
						<p class="backupridge-onboarding-stepper__cta">
							<!-- Same-tab, like step 2 (#708): both hand-offs land on a guided notice with a "back to setup guide" link, so the wizard is resumable either way. -->
							<a
								class="backupridge-btn backupridge-btn--secondary"
								href="<?php echo esc_url( $backupridge_onboarding_storage_url ); ?>"
								data-onboarding-step-cta
								data-label-default="<?php esc_attr_e( 'Open Remote Storage', 'backupridge' ); ?>"
								data-label-review="<?php esc_attr_e( 'Review remote storage', 'backupridge' ); ?>"
							><?php esc_html_e( 'Open Remote Storage', 'backupridge' ); ?></a>
						</p>
					</section>
					<section
						class="backupridge-onboarding-stepper__panel"
						id="backupridge-onboarding-step-3"
						data-onboarding-step-panel="3"
						data-onboarding-step-task="backup"
						role="tabpanel"
						aria-labelledby="backupridge-onboarding-heading-3"
						hidden
					>
						<h3 class="backupridge-onboarding-stepper__heading" id="backupridge-onboarding-heading-3" tabindex="-1"><?php esc_html_e( 'Run your first backup', 'backupridge' ); ?></h3>
						<p class="backupridge-onboarding-stepper__text"><?php esc_html_e( 'When you finish this guide, we’ll scroll to the backup form so you can start immediately.', 'backupridge' ); ?></p>
						<p class="backupridge-onboarding-stepper__done" data-onboarding-step-done hidden>
							<span class="dashicons dashicons-yes" aria-hidden="true"></span>
							<?php esc_html_e( 'You have already run a backup.', 'backupridge' ); ?>
						</p>
					</section>
				</div>
			</div>
			<p class="backupridge-onboarding-wizard__help">
				<?php
				$backupridge_docs_link = sprintf(
					'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
					esc_url( backupridge_get_docs_url() ),
					esc_html__( 'Documentation', 'backupridge' )
				);
				echo wp_kses(
					sprintf(
						/* translators: %s: "Documentation" link. */
						__( 'Prefer reading? See %s for a full walkthrough.', 'backupridge' ),
						$backupridge_docs_link
					),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
		</div>
		<div class="backupridge-modal__footer backupridge-onboarding-stepper__footer">
			<button type="button" class="backupridge-btn backupridge-btn--ghost" id="backupridge-onboarding-back-btn" style="display: none;"><?php esc_html_e( 'Back', 'backupridge' ); ?></button>
			<div class="backupridge-onboarding-stepper__footer-actions">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-onboarding-skip-btn"><?php esc_html_e( 'Skip', 'backupridge' ); ?></button>
				<button
					type="button"
					class="backupridge-btn backupridge-btn--primary"
					id="backupridge-onboarding-next-btn"
					data-label-next="<?php esc_attr_e( 'Next', 'backupridge' ); ?>"
					data-label-finish="<?php esc_attr_e( 'Finish', 'backupridge' ); ?>"
				><?php esc_html_e( 'Next', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>
</div>
