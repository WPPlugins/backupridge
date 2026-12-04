<?php
/**
 * Log Viewer Page Template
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
			<?php esc_html_e( 'Log Viewer', 'backupridge' ); ?>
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
		<div class="backupridge-logs-layout">
			<!-- Left Column: Log File List -->
			<div class="backupridge-logs-sidebar">
				<div class="backupridge-card">
					<h2 class="backupridge-card__title"><?php esc_html_e( 'Support Bundle', 'backupridge' ); ?></h2>
					<p class="backupridge-card__description">
						<?php esc_html_e( 'Copy or download a diagnostics report (environment, host capabilities, cron status, redacted settings) to attach to a support ticket.', 'backupridge' ); ?>
					</p>
					<div class="backupridge-support-bundle-actions">
						<button type="button" id="backupridge-support-bundle-copy-btn" class="backupridge-btn backupridge-btn--sm">
							<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
							<?php esc_html_e( 'Copy', 'backupridge' ); ?>
						</button>
						<button type="button" id="backupridge-support-bundle-download-btn" class="backupridge-btn backupridge-btn--sm">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php esc_html_e( 'Download', 'backupridge' ); ?>
						</button>
					</div>
					<details class="backupridge-support-note">
						<summary class="backupridge-support-note__title"><?php esc_html_e( 'Before you contact support', 'backupridge' ); ?></summary>
						<p class="backupridge-support-note__lead"><?php esc_html_e( 'Send these, so the first reply can solve it:', 'backupridge' ); ?></p>
						<ul class="backupridge-support-note__list">
							<li><?php esc_html_e( 'What you were doing when it went wrong.', 'backupridge' ); ?></li>
							<li><?php esc_html_e( 'What you expected to happen.', 'backupridge' ); ?></li>
							<li><?php esc_html_e( 'The exact error text, copied as it appears.', 'backupridge' ); ?></li>
							<li><?php esc_html_e( 'When it happened (date and time).', 'backupridge' ); ?></li>
							<li><?php esc_html_e( 'The support bundle: download it above.', 'backupridge' ); ?></li>
						</ul>
						<p class="backupridge-support-note__privacy"><?php esc_html_e( 'The bundle has no passwords or keys. It does show your site address, folder paths, database name and host, and active plugins. On a public forum, share only what you are happy to make public.', 'backupridge' ); ?></p>
						<p class="backupridge-support-note__link">
							<a href="<?php echo esc_url( backupridge_get_support_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Contact support', 'backupridge' ); ?><span class="backupridge-sr-only"> <?php esc_html_e( '(opens in a new tab)', 'backupridge' ); ?></span></a>
						</p>
					</details>
				</div>
				<div class="backupridge-card backupridge-card--scrollable">
					<h2 class="backupridge-card__title"><?php esc_html_e( 'Log Files', 'backupridge' ); ?></h2>

					<!-- Log File Table (scrollable list); tabindex for keyboard j/k when focused (see backupridge-logs.js). -->
					<div class="backupridge-log-files-list" id="backupridge-log-files-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Log file list', 'backupridge' ); ?>">
						<p class="backupridge-sr-only"><?php esc_html_e( 'Use arrow keys or j and k to move between log files when this list is focused.', 'backupridge' ); ?></p>
						<table class="backupridge-table backupridge-table--logs" aria-label="<?php esc_attr_e( 'Log files', 'backupridge' ); ?>">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Backup', 'backupridge' ); ?></th>
									<th><?php esc_html_e( 'Size', 'backupridge' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'backupridge' ); ?></th>
								</tr>
							</thead>
							<tbody id="backupridge-log-files-tbody">
								<!-- Populated from backupridgeAdmin.logFiles on load -->
							</tbody>
						</table>
					</div>
				</div>
			</div>

			<!-- Right Column: Log Viewer Panel -->
			<div class="backupridge-logs-viewer">
				<div class="backupridge-card">
					<div class="backupridge-card__header backupridge-card__header--with-toolbar">
						<div class="backupridge-log-viewer-header-row">
							<h2 class="backupridge-card__title" id="backupridge-log-viewer-title">
								<?php esc_html_e( 'Select a log file to view', 'backupridge' ); ?>
							</h2>
							<span id="backupridge-log-line-count" class="backupridge-badge backupridge-badge--info backupridge-badge--sm backupridge-log-line-count" style="display: none;" aria-live="polite"></span>
						</div>
						<!-- Filter current log content (search and level apply to the open log only) -->
						<div class="backupridge-log-filter-bar" aria-label="<?php esc_attr_e( 'Filter current log', 'backupridge' ); ?>">
							<input type="search" id="backupridge-log-search" class="backupridge-input backupridge-input--sm" placeholder="<?php esc_attr_e( 'Search in log...', 'backupridge' ); ?>" aria-label="<?php esc_attr_e( 'Search in current log', 'backupridge' ); ?>">
							<select id="backupridge-log-level-filter" class="backupridge-input backupridge-input--sm" aria-label="<?php esc_attr_e( 'Filter by level', 'backupridge' ); ?>">
								<option value=""><?php esc_html_e( 'All Levels', 'backupridge' ); ?></option>
								<option value="info"><?php esc_html_e( 'Info', 'backupridge' ); ?></option>
								<option value="warning"><?php esc_html_e( 'Warning', 'backupridge' ); ?></option>
								<option value="error"><?php esc_html_e( 'Error', 'backupridge' ); ?></option>
								<option value="critical"><?php esc_html_e( 'Critical', 'backupridge' ); ?></option>
							</select>
							<span id="backupridge-log-match-count" class="backupridge-log-match-count" style="display: none;" aria-live="polite"></span>
							<button type="button" id="backupridge-log-copy-btn" class="backupridge-btn backupridge-btn--icon backupridge-btn--sm" aria-label="<?php esc_attr_e( 'Copy to clipboard', 'backupridge' ); ?>" title="<?php esc_attr_e( 'Copy to clipboard', 'backupridge' ); ?>" data-backupridge-copy-icon="1">
								<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
							</button>
							<button type="button" id="backupridge-log-scroll-bottom-btn" class="backupridge-btn backupridge-btn--icon backupridge-btn--sm" aria-label="<?php esc_attr_e( 'Scroll to bottom', 'backupridge' ); ?>" title="<?php esc_attr_e( 'Scroll to bottom', 'backupridge' ); ?>">
								<span class="dashicons dashicons-arrow-down-alt" aria-hidden="true"></span>
							</button>
						</div>
					</div>

					<!-- Log Viewer Content -->
					<div class="backupridge-log-viewer" id="backupridge-log-viewer-content">
						<!-- Empty State -->
						<div class="backupridge-empty-state backupridge-empty-state--compact">
							<span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span>
							<p class="backupridge-empty-state__description">
								<?php esc_html_e( 'Select a log file from the list to view its contents.', 'backupridge' ); ?>
							</p>
						</div>

						<!-- Log Entries (Hidden Initially) -->
						<div class="backupridge-log-entries" id="backupridge-log-entries" style="display: none;">
							<!-- Log entries will be injected here -->
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Toast Container -->
	<div class="backupridge-toast-container" role="status" aria-live="polite"></div>

	<!-- Page Footer -->
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/footer.php'; ?>
</div>
