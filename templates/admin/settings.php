<?php
/**
 * Settings Page Template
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
			<?php esc_html_e( 'Settings', 'backupridge' ); ?>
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
		<form id="backupridge-settings-form" class="backupridge-settings-form">
			<div class="backupridge-form-group backupridge-settings-search">
				<label for="backupridge-settings-search" class="backupridge-form-group__label"><?php esc_html_e( 'Search settings', 'backupridge' ); ?></label>
				<input type="search" id="backupridge-settings-search" class="backupridge-input" placeholder="<?php esc_attr_e( 'Search by section, field, or help text...', 'backupridge' ); ?>" autocomplete="off">
				<p class="backupridge-form-group__help" id="backupridge-settings-search-summary" aria-live="polite"></p>
			</div>
			<div class="backupridge-settings-cluster" aria-labelledby="backupridge-settings-cluster-core-heading">
				<h2 id="backupridge-settings-cluster-core-heading" class="backupridge-settings-cluster__heading"><?php esc_html_e( 'Core backup', 'backupridge' ); ?></h2>
			<!-- Section 1: Schedule (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-schedule">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Schedule', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-schedule" class="backupridge-collapsible__content" role="region">
					<?php
					backupridge_render_setup_guide_notice(
						'schedule',
						__( 'Turn on automatic backups below, pick a frequency, then save. Return to the Dashboard to continue setup.', 'backupridge' )
					);
					?>
					<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
					<div class="backupridge-warning-box backupridge-schedule-wp-cron-disabled-notice" role="status">
						<div class="backupridge-warning-box__content">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<div>
								<h4><?php esc_html_e( 'WP-Cron is disabled on this site', 'backupridge' ); ?></h4>
								<p>
									<?php esc_html_e( 'The DISABLE_WP_CRON constant is set, so WordPress will not run scheduled events from web traffic alone. Use the system cron URL in this section, or run wp-cron.php from your server\'s task scheduler, so scheduled backups can run reliably.', 'backupridge' ); ?>
								</p>
							</div>
						</div>
					</div>
					<?php endif; ?>
					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-schedule-enabled">
							<input type="checkbox" id="backupridge-schedule-enabled" name="schedule_enabled" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Enable automatic backups', 'backupridge' ); ?></span>
						</label>
					</div>

					<div class="backupridge-form-group">
						<fieldset>
							<legend class="backupridge-form-group__label"><?php esc_html_e( 'Schedule format', 'backupridge' ); ?></legend>
							<div class="backupridge-radio-group backupridge-radio-group--inline">
								<label class="backupridge-radio">
									<input type="radio" name="schedule_timing_mode" value="preset" id="backupridge-schedule-timing-preset" checked>
									<span><?php esc_html_e( 'Preset', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-radio" id="backupridge-schedule-cron-option">
									<input type="radio" name="schedule_timing_mode" value="cron" id="backupridge-schedule-timing-cron">
									<span><?php esc_html_e( 'Cron expression', 'backupridge' ); ?></span>
								</label>
							</div>
						</fieldset>
					</div>

					<div id="backupridge-schedule-preset-wrap" class="backupridge-schedule-preset-wrap">
						<div class="backupridge-form-group backupridge-schedule-preset-toolbar">
							<div class="backupridge-schedule-preset-panel">
								<div class="backupridge-schedule-preset-toolbar__grid">
										<span class="backupridge-schedule-field-group__title backupridge-schedule-grid__freq-title"><?php esc_html_e( 'Frequency', 'backupridge' ); ?></span>
										<span class="backupridge-schedule-field-group__title backupridge-schedule-grid__time-title" id="backupridge-schedule-start-time-label"><?php esc_html_e( 'Start time', 'backupridge' ); ?></span>
										<div class="backupridge-schedule-grid__when-stack">
											<div class="backupridge-schedule-field backupridge-schedule-field--frequency">
												<label for="backupridge-schedule-frequency" class="backupridge-sr-only">
													<?php esc_html_e( 'Frequency', 'backupridge' ); ?>
												</label>
												<select id="backupridge-schedule-frequency" name="schedule_frequency" class="backupridge-input backupridge-input--schedule-frequency" aria-describedby="backupridge-schedule-datetime-help">
												<option value="backupridge_hourly"><?php esc_html_e( 'Every hour', 'backupridge' ); ?></option>
												<option value="backupridge_2hours"><?php esc_html_e( 'Every 2 hours', 'backupridge' ); ?></option>
												<option value="backupridge_4hours"><?php esc_html_e( 'Every 4 hours', 'backupridge' ); ?></option>
												<option value="backupridge_6hours"><?php esc_html_e( 'Every 6 hours', 'backupridge' ); ?></option>
												<option value="backupridge_8hours"><?php esc_html_e( 'Every 8 hours', 'backupridge' ); ?></option>
												<option value="backupridge_12hours"><?php esc_html_e( 'Every 12 hours', 'backupridge' ); ?></option>
												<option value="backupridge_daily" selected><?php esc_html_e( 'Daily', 'backupridge' ); ?></option>
												<option value="backupridge_weekly"><?php esc_html_e( 'Weekly', 'backupridge' ); ?></option>
												<option value="backupridge_fortnightly"><?php esc_html_e( 'Fortnightly', 'backupridge' ); ?></option>
												<option value="backupridge_monthly"><?php esc_html_e( 'Monthly', 'backupridge' ); ?></option>
												</select>
											</div>
											<div class="backupridge-schedule-day-slot" id="backupridge-schedule-day-slot">
												<div class="backupridge-schedule-field backupridge-schedule-field--weekday" id="backupridge-schedule-weekday-wrap" style="display: none;">
													<label for="backupridge-schedule-weekday" class="backupridge-form-group__label backupridge-schedule-field__sub-label">
														<?php esc_html_e( 'Day', 'backupridge' ); ?>
													</label>
													<select id="backupridge-schedule-weekday" name="schedule_weekday" class="backupridge-input backupridge-input--schedule-frequency">
													<?php
													$backupridge_weekdays = array(
														1 => __( 'Monday', 'backupridge' ),
														2 => __( 'Tuesday', 'backupridge' ),
														3 => __( 'Wednesday', 'backupridge' ),
														4 => __( 'Thursday', 'backupridge' ),
														5 => __( 'Friday', 'backupridge' ),
														6 => __( 'Saturday', 'backupridge' ),
														7 => __( 'Sunday', 'backupridge' ),
													);
													foreach ( $backupridge_weekdays as $backupridge_dow => $backupridge_day_label ) {
														printf(
															'<option value="%d">%s</option>',
															(int) $backupridge_dow,
															esc_html( $backupridge_day_label )
														);
													}
													?>
													</select>
												</div>
												<div class="backupridge-schedule-field backupridge-schedule-field--monthday" id="backupridge-schedule-monthday-wrap" style="display: none;">
													<label for="backupridge-schedule-month-day" class="backupridge-form-group__label backupridge-schedule-field__sub-label">
														<?php esc_html_e( 'Day', 'backupridge' ); ?>
													</label>
													<select id="backupridge-schedule-month-day" name="schedule_month_day" class="backupridge-input backupridge-input--schedule-frequency">
													<?php
													for ( $backupridge_md = 1; $backupridge_md <= 31; $backupridge_md++ ) {
														$backupridge_md_label = (string) $backupridge_md;
														if ( $backupridge_md >= 29 ) {
															/* translators: %d: day of month (29, 30, or 31). */
															$backupridge_md_label = sprintf( __( '%d (or last day)', 'backupridge' ), $backupridge_md );
														}
														printf(
															'<option value="%s">%s</option>',
															esc_attr( (string) $backupridge_md ),
															esc_html( $backupridge_md_label )
														);
													}
													?>
													</select>
												</div>
											</div>
										</div>
										<div class="backupridge-schedule-grid__time-stack">
										<input type="hidden" name="schedule_start_time" id="backupridge-schedule-start-time" value="00:00">
										<div class="backupridge-schedule-time-controls">
											<div class="backupridge-segmented backupridge-segmented--schedule-format" role="radiogroup" aria-label="<?php esc_attr_e( 'Clock format', 'backupridge' ); ?>">
												<label class="backupridge-segmented__option">
													<input type="radio" name="schedule_time_format" value="24h" id="backupridge-schedule-time-format-24h" class="backupridge-segmented__input" checked>
													<span class="backupridge-segmented__visual"><?php esc_html_e( '24h', 'backupridge' ); ?></span>
												</label>
												<label class="backupridge-segmented__option">
													<input type="radio" name="schedule_time_format" value="12h" id="backupridge-schedule-time-format-12h" class="backupridge-segmented__input">
													<span class="backupridge-segmented__visual"><?php esc_html_e( '12h', 'backupridge' ); ?></span>
												</label>
											</div>
											<div class="backupridge-time-picker-shell" dir="ltr">
												<div class="backupridge-time-picker backupridge-time-picker--grouped backupridge-schedule-time-picker" id="backupridge-schedule-time-picker-row" role="group" aria-labelledby="backupridge-schedule-start-time-label">
													<span id="backupridge-schedule-hour-24-wrap" class="backupridge-time-picker__field">
														<label for="backupridge-schedule-hour-24" class="backupridge-sr-only"><?php esc_html_e( 'Hour (24-hour)', 'backupridge' ); ?></label>
														<select id="backupridge-schedule-hour-24" class="backupridge-input backupridge-input--narrow" autocomplete="off">
															<?php
															for ( $backupridge_h = 0; $backupridge_h < 24; $backupridge_h++ ) {
																$backupridge_hv = sprintf( '%02d', $backupridge_h );
																echo '<option value="' . esc_attr( $backupridge_hv ) . '">' . esc_html( $backupridge_hv ) . '</option>';
															}
															?>
														</select>
													</span>
													<span id="backupridge-schedule-hour-12-wrap" class="backupridge-time-picker__field" hidden>
														<label for="backupridge-schedule-hour-12" class="backupridge-sr-only"><?php esc_html_e( 'Hour (12-hour)', 'backupridge' ); ?></label>
														<select id="backupridge-schedule-hour-12" class="backupridge-input backupridge-input--narrow" autocomplete="off">
															<?php
															for ( $backupridge_h12 = 1; $backupridge_h12 <= 12; $backupridge_h12++ ) {
																echo '<option value="' . esc_attr( (string) $backupridge_h12 ) . '">' . esc_html( (string) $backupridge_h12 ) . '</option>';
															}
															?>
														</select>
													</span>
													<span class="backupridge-time-picker__separator" aria-hidden="true">:</span>
													<span class="backupridge-time-picker__field">
														<label for="backupridge-schedule-minute" class="backupridge-sr-only"><?php esc_html_e( 'Minute', 'backupridge' ); ?></label>
														<select id="backupridge-schedule-minute" class="backupridge-input backupridge-input--narrow" autocomplete="off">
															<?php
															for ( $backupridge_m = 0; $backupridge_m < 60; $backupridge_m++ ) {
																$backupridge_mv = sprintf( '%02d', $backupridge_m );
																echo '<option value="' . esc_attr( $backupridge_mv ) . '">' . esc_html( $backupridge_mv ) . '</option>';
															}
															?>
														</select>
													</span>
													<span id="backupridge-schedule-ampm-wrap" class="backupridge-time-picker__field backupridge-time-picker__field--ampm" hidden>
														<label for="backupridge-schedule-ampm" class="backupridge-sr-only"><?php esc_html_e( 'AM or PM', 'backupridge' ); ?></label>
														<select id="backupridge-schedule-ampm" class="backupridge-input backupridge-input--narrow" autocomplete="off">
															<option value="am"><?php esc_html_e( 'AM', 'backupridge' ); ?></option>
															<option value="pm"><?php esc_html_e( 'PM', 'backupridge' ); ?></option>
														</select>
													</span>
												</div>
											</div>
										</div>
										</div>
								</div>
									<div class="backupridge-schedule-preset-toolbar__full-width-help backupridge-schedule-datetime-help-stack">
										<p class="backupridge-form-group__help backupridge-schedule-datetime-help" id="backupridge-schedule-datetime-help">
											<?php esc_html_e( 'Uses your WordPress timezone.', 'backupridge' ); ?>
										</p>
										<p class="backupridge-form-group__help backupridge-schedule-datetime-help backupridge-schedule-datetime-help--extended" id="backupridge-schedule-datetime-help-extended" hidden>
											<?php esc_html_e( 'For weekly or monthly schedules, choose the calendar day. If a month has fewer days than selected, the backup runs on the last day of that month.', 'backupridge' ); ?>
										</p>
									</div>
								</div>
							</div>
						</div>

					<div id="backupridge-schedule-cron-wrap" class="backupridge-schedule-cron-wrap" style="display: none;">
						<div class="backupridge-form-group backupridge-schedule-preset-toolbar backupridge-schedule-cron-toolbar">
							<div class="backupridge-schedule-preset-panel backupridge-schedule-cron-panel">
								<label for="backupridge-schedule-cron-expression" class="backupridge-form-group__label">
									<?php esc_html_e( 'Cron expression', 'backupridge' ); ?>
								</label>
								<input type="text" id="backupridge-schedule-cron-expression" name="schedule_cron_expression" class="backupridge-input backupridge-input--medium backupridge-input--schedule-cron" autocomplete="off" placeholder="0 3 * * *">
								<p class="backupridge-form-group__help backupridge-mb-0">
									<?php esc_html_e( 'Five fields: minute, hour, day of month, month, day of week. Uses your WordPress timezone.', 'backupridge' ); ?>
								</p>
							</div>
						</div>
					</div>

					<div class="backupridge-form-group backupridge-schedule-scope-wrap">
						<div class="backupridge-schedule-preset-panel backupridge-schedule-scope-panel">
							<div class="backupridge-schedule-options-row backupridge-schedule-options-row--scope">
								<div class="backupridge-form-group backupridge-form-group--schedule-backup">
									<fieldset>
										<legend class="backupridge-form-group__label"><?php esc_html_e( 'Back up:', 'backupridge' ); ?></legend>
										<div class="backupridge-radio-group backupridge-radio-group--inline">
											<label class="backupridge-radio">
												<input type="radio" name="schedule_backup_type" value="files+db" checked>
												<span><?php esc_html_e( 'Files + Database', 'backupridge' ); ?></span>
											</label>
											<label class="backupridge-radio">
												<input type="radio" name="schedule_backup_type" value="files">
												<span><?php esc_html_e( 'Files only', 'backupridge' ); ?></span>
											</label>
											<label class="backupridge-radio">
												<input type="radio" name="schedule_backup_type" value="db">
												<span><?php esc_html_e( 'Database only', 'backupridge' ); ?></span>
											</label>
										</div>
									</fieldset>
								</div>
								<div class="backupridge-form-group backupridge-form-group--schedule-storage">
									<fieldset id="backupridge-schedule-storage-group">
										<legend class="backupridge-form-group__label"><?php esc_html_e( 'Storage:', 'backupridge' ); ?></legend>
										<div class="backupridge-checkbox-group">
											<label class="backupridge-checkbox">
												<input type="checkbox" name="schedule_storage[]" value="local" checked>
												<span><?php esc_html_e( 'Local', 'backupridge' ); ?></span>
											</label>
											<!-- Remote providers injected via JS -->
										</div>
									</fieldset>
								</div>
							</div>
						</div>
					</div>

					<?php
					$backupridge_settings_next_run        = get_option( 'backupridge_settings', [] );
					$backupridge_schedule_enabled_initial = ! empty( $backupridge_settings_next_run['schedule_enabled'] );
					?>
					<div class="backupridge-form-group">
						<label class="backupridge-form-group__label">
							<?php esc_html_e( 'Next scheduled run:', 'backupridge' ); ?>
						</label>
						<p class="backupridge-schedule-next-run-value<?php echo esc_attr( $backupridge_schedule_enabled_initial ? '' : ' is-disabled' ); ?>" id="backupridge-next-run-display">
							<?php if ( $backupridge_schedule_enabled_initial ) : ?>
								<?php esc_html_e( 'Calculating...', 'backupridge' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Disabled', 'backupridge' ); ?>
							<?php endif; ?>
						</p>
					</div>

					<div class="backupridge-form-group backupridge-schedule-actions-group">
						<button type="button" id="backupridge-trigger-cron-btn" class="backupridge-btn backupridge-btn--primary">
							<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Run scheduled backup now', 'backupridge' ); ?></span>
						</button>
						<button type="button" id="backupridge-test-cron-btn" class="backupridge-btn backupridge-btn--secondary">
							<span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Test WP-Cron', 'backupridge' ); ?></span>
						</button>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'If the next backup is overdue, click "Run scheduled backup now" to trigger it. Use "Test WP-Cron" to verify cron is working.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group backupridge-info-box backupridge-info-box--dismissable" id="backupridge-cron-test-results" style="display: none;">
						<div class="backupridge-info-box__content">
							<h4><?php esc_html_e( 'Cron Test Results', 'backupridge' ); ?></h4>
							<button type="button" class="backupridge-info-box__dismiss" aria-label="<?php esc_attr_e( 'Dismiss', 'backupridge' ); ?>">
								<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
							</button>
						</div>
						<div id="backupridge-cron-test-output"></div>
					</div>

					<!-- Advanced Schedules (Pro adds multiple schedules) -->
					<div class="backupridge-advanced-schedules-wrap" id="backupridge-advanced-schedules-wrap" aria-label="<?php esc_attr_e( 'Backup schedules', 'backupridge' ); ?>">
							<?php
							backupridge_render_feature_offer(
								array(
									'id'          => 'backupridge-schedules-offer-prompt',
									'class'       => 'backupridge-offer--schedules',
									'icon'        => 'dashicons-calendar-alt',
									'label'       => __( 'Multiple backup schedules', 'backupridge' ),
									'description' => __( 'Run more than one automatic job—each with its own timetable, scope, and storage.', 'backupridge' ),
									'features'    => array(
										__( 'Separate schedules for different workloads (for example daily files and weekly database-only).', 'backupridge' ),
										__( 'Optional custom cron expressions when you need exact timing.', 'backupridge' ),
										__( 'Per-schedule components, storage targets, and retention.', 'backupridge' ),
									),
									'campaign'    => 'offer-schedules',
								)
							);
							?>
					</div>

					<div class="backupridge-form-group backupridge-warning-box" id="backupridge-cron-warning" style="display: none;">
						<div class="backupridge-warning-box__content">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'WP-Cron Limitation:', 'backupridge' ); ?></strong>
								<p><?php esc_html_e( 'WP-Cron only runs when your site receives visitors. For reliable backups on production sites, we recommend setting up system cron.', 'backupridge' ); ?></p>
								<p>
									<a href="<?php echo esc_url( backupridge_get_docs_url() . '#wp-cron' ); ?>" target="_blank" rel="noopener noreferrer">
										<?php esc_html_e( 'View setup instructions', 'backupridge' ); ?>
									</a>
								</p>
							</div>
						</div>
					</div>

					<div class="backupridge-collapsible backupridge-collapsible--nested backupridge-collapsible--system-cron" data-default="closed">
						<button type="button" class="backupridge-collapsible__header backupridge-collapsible__header--sub" aria-expanded="false" aria-controls="backupridge-section-system-cron">
							<h3 class="backupridge-collapsible__title backupridge-collapsible__title--sub"><?php esc_html_e( 'System cron (resumption trigger)', 'backupridge' ); ?></h3>
							<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
						</button>
						<div id="backupridge-section-system-cron" class="backupridge-collapsible__content" role="region">
							<div class="backupridge-form-group backupridge-form-group--system-cron">
								<p class="backupridge-form-group__help">
									<?php esc_html_e( 'If you use DISABLE_WP_CRON or your host blocks loopback, call this endpoint every 1–2 minutes from system cron, sending the cron key in the X-BackupRidge-Cron-Key header. Each call runs one backup segment in the same request (no loopback needed). The request may take up to 2–3 minutes; use a long timeout (e.g. 300s) so it is not killed.', 'backupridge' ); ?>
								</p>
								<code class="backupridge-code-block" id="backupridge-cron-trigger-url" style="display: block; word-break: break-all; padding: 0.5rem; background: #f0f0f1; border-radius: 4px; margin: 0.5rem 0;">
									<?php echo esc_url( backupridge_get_cron_trigger_url() ); ?>
								</code>
								<button type="button" id="backupridge-copy-cron-url-btn" class="backupridge-btn backupridge-btn--secondary">
									<?php esc_html_e( 'Copy URL', 'backupridge' ); ?>
								</button>
								<p class="backupridge-form-group__help">
									<?php esc_html_e( 'Cron key (sent in the X-BackupRidge-Cron-Key header — keep it secret):', 'backupridge' ); ?>
								</p>
								<code class="backupridge-code-block" id="backupridge-cron-trigger-key" style="display: block; word-break: break-all; padding: 0.5rem; background: #f0f0f1; border-radius: 4px; margin: 0.5rem 0;">
									<?php echo esc_html( backupridge_get_cron_trigger_key() ); ?>
								</code>
								<p class="backupridge-form-group__help">
									<?php esc_html_e( 'Example crontab (sends the key via header; 300s timeout so the in-request segment can finish):', 'backupridge' ); ?>
								</p>
								<code class="backupridge-code-block" id="backupridge-cron-trigger-example" style="display: block; word-break: break-all; padding: 0.5rem; background: #f0f0f1; border-radius: 4px; margin: 0.5rem 0;">
									* * * * * curl -s --max-time 300 -H '<?php echo esc_html( backupridge_cron_trigger_header() ); ?>: <?php echo esc_html( backupridge_get_cron_trigger_key() ); ?>' '<?php echo esc_url( backupridge_get_cron_trigger_url() ); ?>' &gt;/dev/null 2&gt;&amp;1
								</code>
								<button type="button" id="backupridge-copy-crontab-example-btn" class="backupridge-btn backupridge-btn--secondary">
									<?php esc_html_e( 'Copy crontab', 'backupridge' ); ?>
								</button>
								<p class="backupridge-form-group__help" style="margin-top: 0.75rem;">
									<?php esc_html_e( 'If the key was exposed or you need to rotate it, regenerate it. The previous key will stop working; update your crontab with the new key.', 'backupridge' ); ?>
								</p>
								<button type="button" id="backupridge-regenerate-cron-key-btn" class="backupridge-btn backupridge-btn--secondary">
									<span class="dashicons dashicons-update" aria-hidden="true"></span>
									<span><?php esc_html_e( 'Regenerate API key', 'backupridge' ); ?></span>
								</button>
							</div>
						</div>
					</div>
				</div>
			</div>

			<!-- Section 2: Backup Scope (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-scope">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Backup Scope', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-scope" class="backupridge-collapsible__content" role="region">
						<?php
						backupridge_render_feature_offer(
							array(
								'id'          => 'backupridge-incremental-feature-offer',
								'class'       => 'backupridge-offer--incremental',
								'icon'        => 'dashicons-update',
								'label'       => __( 'Incremental backups', 'backupridge' ),
								'description' => __( 'After the first full backup, only changed files are included—ideal for large sites.', 'backupridge' ),
								'features'    => array(
									__( 'Shorter runs when only part of the site changes.', 'backupridge' ),
									__( 'Less disk use and less to upload to remote storage.', 'backupridge' ),
									__( 'Complements long retention and frequent schedules.', 'backupridge' ),
								),
								'campaign'    => 'offer-incremental',
							)
						);
						?>

					<div class="backupridge-form-group">
						<fieldset>
							<legend class="backupridge-form-group__label"><?php esc_html_e( 'Components:', 'backupridge' ); ?></legend>
							<div class="backupridge-checkbox-group">
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="themes" checked>
									<span><?php esc_html_e( 'Themes', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="plugins" checked>
									<span><?php esc_html_e( 'Plugins', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="mu_plugins" checked>
									<span><?php esc_html_e( 'Must-Use Plugins', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="uploads" checked>
									<span><?php esc_html_e( 'Uploads', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="wp_content_other" checked>
									<span><?php esc_html_e( 'Other wp-content', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="wp_core" checked>
									<span><?php esc_html_e( 'WordPress core', 'backupridge' ); ?></span>
								</label>
								<label class="backupridge-checkbox">
									<input type="checkbox" name="components[]" value="database" checked>
									<span><?php esc_html_e( 'Database', 'backupridge' ); ?></span>
								</label>
							</div>
						</fieldset>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-custom-exclusions" class="backupridge-form-group__label">
							<?php esc_html_e( 'Custom exclusion patterns:', 'backupridge' ); ?>
						</label>
						<textarea id="backupridge-custom-exclusions" name="custom_exclusion_patterns" class="backupridge-input" rows="5" placeholder="/\.log$/i"></textarea>
						<div class="backupridge-exclusion-presets" id="backupridge-exclusion-presets" role="group" aria-label="<?php esc_attr_e( 'Add common exclusion patterns', 'backupridge' ); ?>">
							<?php
							$backupridge_exclusion_presets = array(
								array(
									'label'   => __( 'Log files', 'backupridge' ),
									'pattern' => '/\.log$/i',
								),
								array(
									'label'   => __( 'WP cache', 'backupridge' ),
									'pattern' => '#/wp-content/cache/#',
								),
								array(
									'label'   => __( 'WP upgrade', 'backupridge' ),
									'pattern' => '#/wp-content/upgrade/#',
								),
								array(
									'label'   => __( 'node_modules', 'backupridge' ),
									'pattern' => '#/node_modules/#',
								),
								array(
									'label'   => __( '.git', 'backupridge' ),
									'pattern' => '#/\.git/#',
								),
								array(
									'label'   => __( '.svn', 'backupridge' ),
									'pattern' => '#/\.svn/#',
								),
								array(
									'label'   => __( 'vendor', 'backupridge' ),
									'pattern' => '#/vendor/#',
								),
							);
							foreach ( $backupridge_exclusion_presets as $backupridge_preset ) {
								$backupridge_preset_pattern = $backupridge_preset['pattern'];
								?>
							<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-exclusion-preset" data-exclusion-pattern="<?php echo esc_attr( $backupridge_preset_pattern ); ?>" title="<?php echo esc_attr( $backupridge_preset_pattern ); ?>">
								<?php echo esc_html( $backupridge_preset['label'] ); ?>
							</button>
							<?php } ?>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'PCRE regular expressions, one per line. Defaults include common cache and VCS paths; clear and save to keep no custom patterns.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-exclude-large-files" class="backupridge-form-group__label">
							<?php esc_html_e( 'Exclude files larger than:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-exclude-large-files" name="exclude_files_larger_than_mb" class="backupridge-input" min="0" value="0">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'MB', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Enter 0 to include files of any size (no limit). Any number greater than 0 skips individual files larger than that many megabytes.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>

			<!-- Section 3: Archive (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-archive">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Archive', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-archive" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group">
						<label for="backupridge-archive-max-size" class="backupridge-form-group__label">
							<?php esc_html_e( 'Maximum archive size:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-archive-max-size" name="archive_max_size_mb" class="backupridge-input" min="25" value="100">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'MB', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Archives larger than this will be split into multiple parts. Minimum: 25 MB.', 'backupridge' ); ?>
						</p>
						<?php \BackupRidge\Admin\AdminPage::render_archive_max_size_disclosure(); ?>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-compression-level" class="backupridge-form-group__label">
							<?php esc_html_e( 'Compression level:', 'backupridge' ); ?>
						</label>
						<input type="range" id="backupridge-compression-level" name="compression_level" class="backupridge-input" min="0" max="9" value="5" step="1">
						<div class="backupridge-range-labels" aria-hidden="true">
							<?php for ( $backupridge_i = 0; $backupridge_i <= 9; $backupridge_i++ ) : ?>
							<span style="--i:<?php echo (int) $backupridge_i; ?>"><?php echo esc_html( (string) $backupridge_i ); ?></span>
							<?php endfor; ?>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Current value:', 'backupridge' ); ?>
							<strong id="backupridge-compression-level-value">5</strong>
							<span id="backupridge-compression-level-desc" class="backupridge-compression-level-desc" aria-live="polite"></span>
							<span class="backupridge-compression-level-hint"> &mdash;
								<?php esc_html_e( '0 = fastest (store), 9 = smallest archive (slowest).', 'backupridge' ); ?>
							</span>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-skip-compression" class="backupridge-form-group__label">
							<?php esc_html_e( 'Skip compression for:', 'backupridge' ); ?>
						</label>
						<input type="text" id="backupridge-skip-compression" name="skip_compression_extensions" class="backupridge-input" value="jpg,jpeg,png,gif,zip,rar,7z,tar,gz,bz2" placeholder="jpg,jpeg,png" autocomplete="off">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Already-compressed files are stored without compression to save time. Add extensions below or type a comma-separated list.', 'backupridge' ); ?>
						</p>
						<div class="backupridge-skip-compression-presets" id="backupridge-skip-compression-presets" role="group" aria-label="<?php esc_attr_e( 'Add file extension to skip list', 'backupridge' ); ?>">
							<?php
							$backupridge_skip_ext_presets = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'zip', 'mp4', 'mp3', 'pdf', 'gz' ];
							foreach ( $backupridge_skip_ext_presets as $backupridge_skip_ext ) {
								?>
							<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-skip-compression-preset" data-skip-ext="<?php echo esc_attr( $backupridge_skip_ext ); ?>" title="<?php echo esc_attr( sprintf( /* translators: %s: file extension */ __( 'Add .%s', 'backupridge' ), $backupridge_skip_ext ) ); ?>">.<?php echo esc_html( $backupridge_skip_ext ); ?></button>
								<?php
							}
							?>
						</div>
					</div>

					<div class="backupridge-form-group" id="backupridge-filename-prefix-setting">
						<label for="backupridge-filename-prefix" class="backupridge-form-group__label">
							<?php esc_html_e( 'Backup filename prefix:', 'backupridge' ); ?>
						</label>
						<select id="backupridge-filename-prefix" name="filename_prefix" class="backupridge-input">
							<option value="site_url"><?php esc_html_e( 'Site URL (hostname, default)', 'backupridge' ); ?></option>
							<option value="backupridge"><?php esc_html_e( 'backupridge', 'backupridge' ); ?></option>
							<option value="site_name"><?php esc_html_e( 'Site name', 'backupridge' ); ?></option>
						</select>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Filename format: prefix_YYYYMMDD_HHMMSS.zip (or _001, _002 for multi-part).', 'backupridge' ); ?>
						</p>
						<div id="backupridge-filename-prefix-preview-wrap" class="backupridge-form-group__preview">
							<span class="backupridge-form-group__preview-label"><?php esc_html_e( 'Preview:', 'backupridge' ); ?></span>
							<output id="backupridge-filename-prefix-preview" class="backupridge-filename-preview" for="backupridge-filename-prefix"></output>
						</div>
						<?php
						backupridge_render_feature_offer(
							array(
								'id'          => 'backupridge-filename-templates-feature-offer',
								'class'       => 'backupridge-offer--filename-templates',
								'icon'        => 'dashicons-media-text',
								'label'       => __( 'BackupRidge Pro: advanced archive naming', 'backupridge' ),
								'description' => __( 'This WordPress.org release uses a simple backup filename prefix (hostname, site name, or "backupridge") with a fixed date and time pattern. BackupRidge Pro is a separate plugin with its own full filename template editor, extra placeholder tokens, and related options.', 'backupridge' ),
								'features'    => array(
									__( 'Pro ships a dedicated template field and preview separate from the free prefix picker.', 'backupridge' ),
									__( 'Additional tokens (for example schedule and WordPress version) are available in Pro.', 'backupridge' ),
									__( 'Install Pro from the vendor site when you need that workflow alongside the free backup engine.', 'backupridge' ),
								),
								'campaign'    => 'offer-filename-templates',
							)
						);
						?>
					</div>

						<?php
						backupridge_render_feature_offer(
							array(
								'id'          => 'backupridge-encryption-feature-offer',
								'class'       => 'backupridge-offer--encryption',
								'icon'        => 'dashicons-shield',
								'label'       => __( 'Encrypt backup archives', 'backupridge' ),
								'description' => __( 'Optional AES-256 encryption adds protection for archives at rest and in transit.', 'backupridge' ),
								'features'    => array(
									__( 'Encrypt full backup archives with AES-256.', 'backupridge' ),
									__( 'Helps safeguard sensitive sites if storage is ever exposed.', 'backupridge' ),
									__( 'Works with your existing local and remote storage workflow.', 'backupridge' ),
								),
								'campaign'    => 'offer-encryption',
							)
						);
						?>

					<?php
					$backupridge_current_local_path = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
					$backupridge_uploads_basedir    = \function_exists( 'backupridge_get_uploads_basedir' ) ? \backupridge_get_uploads_basedir() : '';
					$backupridge_local_prefix       = '' !== $backupridge_uploads_basedir ? $backupridge_uploads_basedir . '/backupridge/' : 'wp-content/uploads/backupridge/';
					$backupridge_current_settings   = \get_option( 'backupridge_settings', [] );
					$backupridge_local_subdir       = isset( $backupridge_current_settings['local_backup_subdirectory'] ) ? (string) $backupridge_current_settings['local_backup_subdirectory'] : '';
					?>
					<div class="backupridge-form-group" id="backupridge-default-local-path-setting">
						<label for="backupridge-local-backup-subdirectory" class="backupridge-form-group__label">
							<?php esc_html_e( 'Default local backup location', 'backupridge' ); ?>
						</label>
						<p class="backupridge-form-group__help backupridge-mb-sm" id="backupridge-current-local-path-display">
							<strong><?php esc_html_e( 'Current path:', 'backupridge' ); ?></strong>
							<code class="backupridge-code" id="backupridge-current-local-path-value"><?php echo esc_html( $backupridge_current_local_path ); ?></code>
						</p>
						<div class="backupridge-local-path-row">
							<span class="backupridge-local-path-row__prefix"><code><?php echo esc_html( $backupridge_local_prefix ); ?></code></span>
							<input type="text" id="backupridge-local-backup-subdirectory" name="local_backup_subdirectory" class="backupridge-input backupridge-local-path-row__input" value="<?php echo esc_attr( $backupridge_local_subdir ); ?>" placeholder="<?php esc_attr_e( 'optional-subfolder', 'backupridge' ); ?>" autocomplete="off" aria-describedby="backupridge-local-path-validation backupridge-default-local-path-help">
							<button type="button" id="backupridge-validate-local-backup-subdirectory-btn" class="button button-secondary backupridge-local-path-row__btn">
								<?php esc_html_e( 'Check subfolder', 'backupridge' ); ?>
							</button>
						</div>
						<p class="backupridge-form-group__help backupridge-form-group__help--status" id="backupridge-local-path-validation" role="status" aria-live="polite"></p>
						<p class="backupridge-form-group__help" id="backupridge-default-local-path-help">
							<?php esc_html_e( 'Optional subfolder under wp-content/uploads/backupridge/. Leave empty to use the default. Letters, numbers, dashes, underscores, and forward slashes only; no .. segments.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>

			<!-- Section 4: Database (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-database">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Database', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-database" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group" id="backupridge-db-method-php-only-setting">
						<input type="hidden" name="db_method" value="php">
						<span class="backupridge-form-group__label"><?php esc_html_e( 'Export method:', 'backupridge' ); ?></span>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'This build always exports the database using PHP (no shell access required).', 'backupridge' ); ?>
						</p>
						<?php
						backupridge_render_feature_offer(
							array(
								'id'          => 'backupridge-mysqldump-feature-offer',
								'class'       => 'backupridge-offer--mysqldump',
								'icon'        => 'dashicons-database-export',
								'label'       => __( 'mysqldump export', 'backupridge' ),
								'description' => __( 'Export the database with the native mysqldump binary instead of the PHP exporter -- faster on large databases.', 'backupridge' ),
								'features'    => array(
									__( 'Shells out to mysqldump for large-database exports.', 'backupridge' ),
									__( 'Falls back to PHP export automatically if mysqldump is unavailable.', 'backupridge' ),
									__( 'Complements Pro-only advanced scheduling and incremental backups.', 'backupridge' ),
								),
								'campaign'    => 'offer-mysqldump',
							)
						);
						?>
					</div>

					<div class="backupridge-collapsible backupridge-collapsible--nested backupridge-collapsible--db-advanced" data-default="closed">
						<button type="button" class="backupridge-collapsible__header backupridge-collapsible__header--sub" aria-expanded="false" aria-controls="backupridge-section-db-advanced">
							<h3 class="backupridge-collapsible__title backupridge-collapsible__title--sub"><?php esc_html_e( 'Advanced database export tuning', 'backupridge' ); ?></h3>
							<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
						</button>
						<div id="backupridge-section-db-advanced" class="backupridge-collapsible__content" role="region">
							<div class="backupridge-form-group">
								<label for="backupridge-db-chunk-size" class="backupridge-form-group__label">
									<?php esc_html_e( 'Rows per chunk:', 'backupridge' ); ?></label>
								<input type="number" id="backupridge-db-chunk-size" name="db_chunk_size" class="backupridge-input backupridge-input--narrow" min="100" max="1000000" value="10000">
								<p class="backupridge-form-group__help">
									<?php esc_html_e( 'Number of table rows per SELECT query during PHP-based export.', 'backupridge' ); ?>
								</p>
							</div>

							<div class="backupridge-form-group">
								<label for="backupridge-db-insert-buffer" class="backupridge-form-group__label">
									<?php esc_html_e( 'INSERT buffer size:', 'backupridge' ); ?>
								</label>
								<div class="backupridge-form-group__input-row">
									<input type="number" id="backupridge-db-insert-buffer" name="db_insert_buffer_kb" class="backupridge-input" min="1" max="1024" value="50">
									<span class="backupridge-form-group__unit"><?php esc_html_e( 'KB', 'backupridge' ); ?></span>
								</div>
								<p class="backupridge-form-group__help">
									<?php esc_html_e( 'Size of the INSERT statement buffer before flushing to file.', 'backupridge' ); ?>
								</p>
							</div>
						</div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-db-table-exclusions" class="backupridge-form-group__label">
							<?php esc_html_e( 'Table exclusions:', 'backupridge' ); ?>
						</label>
						<input type="text" id="backupridge-db-table-exclusions" name="db_table_exclusions" class="backupridge-input" placeholder="table1,table2" autocomplete="off">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Comma-separated table names to always exclude from backup.', 'backupridge' ); ?>
						</p>
						<button type="button" id="backupridge-list-db-tables-btn" class="backupridge-btn backupridge-btn--secondary backupridge-mt-sm">
							<span class="dashicons dashicons-list-view" aria-hidden="true"></span>
							<span><?php esc_html_e( 'List database tables', 'backupridge' ); ?></span>
						</button>
						<div id="backupridge-db-tables-list-wrap" class="backupridge-db-tables-list-wrap backupridge-mt-sm" style="display: none;">
							<p id="backupridge-db-tables-hint" class="backupridge-form-group__help backupridge-mb-sm"><?php esc_html_e( 'Click a table name to append it to the exclusions field. Remove names from the field to include those tables again.', 'backupridge' ); ?></p>
							<?php
							/* translators: %d: max table names returned when the database has many tables. */
							$backupridge_db_tables_cap_note = sprintf( __( 'If your database has many tables, only the first %d names are listed here.', 'backupridge' ), 2000 );
							?>
							<p class="backupridge-form-group__help backupridge-text-secondary backupridge-mb-sm"><?php echo esc_html( $backupridge_db_tables_cap_note ); ?></p>
							<div id="backupridge-db-tables-list" class="backupridge-db-tables-list"></div>
						</div>
					</div>
				</div>
			</div>
			</div>

			<div class="backupridge-settings-cluster" aria-labelledby="backupridge-settings-cluster-performance-heading">
				<h2 id="backupridge-settings-cluster-performance-heading" class="backupridge-settings-cluster__heading"><?php esc_html_e( 'Performance & delivery', 'backupridge' ); ?></h2>

			<!-- Section 5: Resumption & Reliability (Collapsed - Advanced) -->
			<div class="backupridge-collapsible" data-default="closed">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="false" aria-controls="backupridge-section-resumption">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Resumption & Reliability', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__badge"><?php esc_html_e( 'Pro', 'backupridge' ); ?></span>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-resumption" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group backupridge-form-group--note" role="region" aria-label="<?php esc_attr_e( 'Shared hosting and performance', 'backupridge' ); ?>">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Tune how BackupRidge splits work across requests so long backups finish reliably on your host.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'About defaults and shared hosting', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'Defaults are conservative so backups work on shared hosting and restricted environments (e.g. low PHP time limits, slow I/O). Use "Auto-detect host" to probe your server and apply optimal settings, or choose a preset below.', 'backupridge' ); ?>
							</p>
						</details>
					</div>
					<div class="backupridge-form-group">
						<label class="backupridge-form-group__label">
							<?php esc_html_e( 'Host auto-detection:', 'backupridge' ); ?>
						</label>
						<button type="button" id="backupridge-apply-recommended-btn" class="backupridge-btn backupridge-btn--primary">
							<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Apply recommended settings', 'backupridge' ); ?></span>
						</button>
						<button type="button" id="backupridge-detect-host-btn" class="backupridge-btn backupridge-btn--secondary">
							<span class="dashicons dashicons-search" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Auto-detect host capabilities', 'backupridge' ); ?></span>
						</button>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( '"Apply recommended settings" detects, computes, and saves in one step. "Auto-detect host capabilities" checks PHP limits, memory, loopback, and extensions, then lets you review the results before saving.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'What the probe checks', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'Probes PHP execution limits, memory, loopback connectivity, and available extensions. Results fill the fields below — review and save. Values are for the current web request and may differ from php.ini if the server (e.g. PHP-FPM) overrides them; max_execution_time 0 means no limit.', 'backupridge' ); ?>
							</p>
						</details>
						<div id="backupridge-host-detection-results" class="backupridge-info-box backupridge-info-box--dismissable" style="display: none;">
							<div class="backupridge-info-box__content">
								<h4><?php esc_html_e( 'Detected Host Capabilities', 'backupridge' ); ?></h4>
								<button type="button" class="backupridge-info-box__dismiss" aria-label="<?php esc_attr_e( 'Dismiss', 'backupridge' ); ?>">
									<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
								</button>
							</div>
							<div id="backupridge-host-detection-explanation" class="backupridge-host-detection-explanation"></div>
							<div id="backupridge-host-detection-output"></div>
						</div>
					</div>
					<div class="backupridge-form-group">
						<label class="backupridge-form-group__label">
							<?php esc_html_e( 'Host profile:', 'backupridge' ); ?>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'What BackupRidge has learned about this host from real backup runs, and how much evidence backs each measurement.', 'backupridge' ); ?>
						</p>
						<?php \BackupRidge\Admin\AdminPage::render_host_profile_panel(); ?>
					</div>
					<div class="backupridge-form-group">
						<label for="backupridge-performance-preset" class="backupridge-form-group__label">
							<?php esc_html_e( 'Performance preset:', 'backupridge' ); ?>
						</label>
						<input type="hidden" id="backupridge-performance-preset-value" name="performance_preset" value="">
						<select id="backupridge-performance-preset" class="backupridge-input" aria-describedby="backupridge-preset-description">
							<option value=""><?php esc_html_e( '— Choose a preset —', 'backupridge' ); ?></option>
							<option value="auto_detect"><?php esc_html_e( 'Auto-detect (recommended)', 'backupridge' ); ?></option>
							<option value="low_ram"><?php esc_html_e( 'Low RAM (2–4 GB)', 'backupridge' ); ?></option>
							<option value="slow"><?php esc_html_e( 'Slow host', 'backupridge' ); ?></option>
							<option value="io_constrained"><?php esc_html_e( 'IO-constrained (≤10 MB/s)', 'backupridge' ); ?></option>
							<option value="large_site"><?php esc_html_e( 'Large site / unreliable cron', 'backupridge' ); ?></option>
							<option value="default"><?php esc_html_e( 'Default', 'backupridge' ); ?></option>
							<option value="fast"><?php esc_html_e( 'Fast host', 'backupridge' ); ?></option>
						</select>
						<p id="backupridge-preset-description" class="backupridge-form-group__help" role="status" aria-live="polite">
							<?php esc_html_e( 'Apply a preset to fill the performance-related fields below. You can then adjust and save.', 'backupridge' ); ?>
						</p>
						<p id="backupridge-performance-preset-active" class="backupridge-performance-preset-badge" role="status" aria-live="polite" hidden></p>
					</div>
					<div class="backupridge-form-group">
						<button type="button" class="backupridge-btn backupridge-btn--ghost" id="backupridge-toggle-manual-controls">
							<?php esc_html_e( 'Show manual controls', 'backupridge' ); ?>
						</button>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Advanced tuning options for experienced users.', 'backupridge' ); ?>
						</p>
					</div>
					<div id="backupridge-manual-controls" style="display: none;">
					<div class="backupridge-form-group">
						<label for="backupridge-file-batch-size" class="backupridge-form-group__label">
							<?php esc_html_e( 'File batch size:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-file-batch-size" name="file_batch_size" class="backupridge-input" min="1" max="100000" value="200">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'files per batch', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Files processed per batch before checking time. Lower on shared hosting; higher on capable servers.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'Memory notes', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'On hosts with 2–4 GB total RAM, use 75–150 to reduce system memory pressure (PHP memory limit applies only to this process; database export and other services use additional RAM).', 'backupridge' ); ?>
							</p>
						</details>
					</div>
					<div class="backupridge-form-group">
						<label for="backupridge-backup-intensity" class="backupridge-form-group__label">
							<?php esc_html_e( 'Backup intensity:', 'backupridge' ); ?>
						</label>
						<select id="backupridge-backup-intensity" name="backup_intensity" class="backupridge-input">
							<option value="unrestricted"><?php esc_html_e( 'Unrestricted (default)', 'backupridge' ); ?></option>
							<option value="light"><?php esc_html_e( 'Light pacing', 'backupridge' ); ?></option>
							<option value="moderate"><?php esc_html_e( 'Moderate pacing', 'backupridge' ); ?></option>
							<option value="aggressive"><?php esc_html_e( 'Aggressive pacing', 'backupridge' ); ?></option>
						</select>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Adds a small pause between file writes and upload chunks to yield IO/CPU to live site traffic during a backup. Unrestricted = no pause. Applied automatically when the IO-constrained preset is used.', 'backupridge' ); ?>
						</p>
					</div>
					<div class="backupridge-form-group">
						<label for="backupridge-resumption-slice-seconds" class="backupridge-form-group__label">
							<?php esc_html_e( 'Max run time per request (time-slice):', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-resumption-slice-seconds" name="resumption_slice_seconds" class="backupridge-input" min="0" max="300" value="45">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds (0 = off)', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Stop this request after N seconds and continue in a new one (avoids PHP timeouts). Use 0 to rely only on the resumption interval.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'Time-slice details', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'Each request gets a fresh time limit. The default of 45 seconds suits most shared hosting; slower hosts do better with longer segments (90-240 seconds), which the performance presets and "Auto-detect host capabilities" will suggest when your server\'s measurements call for one.', 'backupridge' ); ?>
							</p>
						</details>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-resume-interval-initial" class="backupridge-form-group__label">
							<?php esc_html_e( 'Initial resumption interval:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-resume-interval-initial" name="resume_interval_initial" class="backupridge-input" min="60" max="900" value="60">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Wait time before the first resume after a slice ends.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'When to raise this', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'Try 180–300 seconds on slow hosts or when cron is unreliable (fewer, longer segments). See documentation for troubleshooting.', 'backupridge' ); ?>
							</p>
						</details>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-resume-interval-min" class="backupridge-form-group__label">
							<?php esc_html_e( 'Minimum resumption interval:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-resume-interval-min" name="resume_interval_min" class="backupridge-input" min="60" max="900" value="60">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-resume-interval-max" class="backupridge-form-group__label">
							<?php esc_html_e( 'Maximum resumption interval:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-resume-interval-max" name="resume_interval_max" class="backupridge-input" min="60" max="900" value="900">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-resume-max-attempts" class="backupridge-form-group__label">
							<?php esc_html_e( 'Resumption attempts (soft limit):', 'backupridge' ); ?>
						</label>
						<input type="number" id="backupridge-resume-max-attempts" name="resume_max_attempts" class="backupridge-input backupridge-input--narrow" min="1" max="2000" value="500">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Soft limit, not a hard cap: once reached, the backup keeps resuming — the counter just stops rising. It never fails the job by itself. Large sites often need hundreds.', 'backupridge' ); ?>
						</p>
						<details class="backupridge-help-details">
							<summary><?php esc_html_e( 'How the limit behaves', 'backupridge' ); ?></summary>
							<p>
								<?php esc_html_e( 'Large sites may need 200–500+ resumptions. At this limit, resumption is extended (the count stays the same) so the backup can continue — this setting never fails the job on its own. A genuinely stuck backup is stopped automatically: it is failed after several consecutive resumptions that make no forward progress, and the stale-job monitor cleans up abandoned jobs. Max 2000.', 'backupridge' ); ?>
							</p>
						</details>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-overlap-window" class="backupridge-form-group__label">
							<?php esc_html_e( 'Overlap detection window:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-overlap-window" name="overlap_detection_window" class="backupridge-input" min="10" max="300" value="30">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-stale-job-threshold" class="backupridge-form-group__label">
							<?php esc_html_e( 'Stale job threshold:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-stale-job-threshold" name="stale_job_threshold" class="backupridge-input" min="300" max="3600" value="900">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Time of inactivity before a job is considered stuck.', 'backupridge' ); ?>
						</p>
					</div>
					</div>
				</div>
			</div>

			<!-- Section 6: Upload (Collapsed - Advanced) -->
			<div class="backupridge-collapsible" data-default="closed">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="false" aria-controls="backupridge-section-upload">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Upload', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__badge"><?php esc_html_e( 'Pro', 'backupridge' ); ?></span>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-upload" class="backupridge-collapsible__content" role="region">
					<?php
					$backupridge_php_upload_limits = \BackupRidge\Utils\PhpUploadLimits::get_import_chunk_limits();
					$backupridge_upload_chunk_max  = (int) ( $backupridge_php_upload_limits['effective_max_chunk_mb'] ?? 100 );
					$backupridge_upload_input_max  = min( 100, max( 1, $backupridge_upload_chunk_max ) );
					?>
					<div class="backupridge-form-group">
						<label for="backupridge-upload-chunk-size" class="backupridge-form-group__label">
							<?php esc_html_e( 'Upload chunk size:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-upload-chunk-size" name="upload_chunk_size_mb" class="backupridge-input" min="1" max="<?php echo esc_attr( (string) $backupridge_upload_input_max ); ?>" value="5" data-php-max-chunk-mb="<?php echo esc_attr( (string) $backupridge_upload_chunk_max ); ?>">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'MB', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help" id="backupridge-upload-chunk-limits-help">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: Maximum recommended chunk size in MB (integer), 2: PHP upload_max_filesize, 3: PHP post_max_size */
									__( 'Import Backup sends each chunk over admin-ajax. This server can use up to %1$d MB per chunk (PHP upload_max_filesize %2$s, post_max_size %3$s). Values above this are lowered when you save.', 'backupridge' ),
									\absint( $backupridge_upload_chunk_max ),
									(string) ( $backupridge_php_upload_limits['upload_max_filesize'] ?? '' ),
									(string) ( $backupridge_php_upload_limits['post_max_size'] ?? '' )
								)
							);
							?>
						</p>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'S3-compatible destinations (S3, R2, B2) require at least 5 MB per uploaded part; smaller values are raised automatically for those destinations during upload.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-upload-max-retries" class="backupridge-form-group__label">
							<?php esc_html_e( 'Maximum upload retries:', 'backupridge' ); ?>
						</label>
						<input type="number" id="backupridge-upload-max-retries" name="upload_max_retries" class="backupridge-input backupridge-input--narrow" min="1" max="10" value="3">
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-upload-retry-delay" class="backupridge-form-group__label">
							<?php esc_html_e( 'Retry delay:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-upload-retry-delay" name="upload_retry_delay" class="backupridge-input" min="1" max="60" value="5">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-provider-upload-max-retries" class="backupridge-form-group__label">
							<?php esc_html_e( 'Provider retry attempts:', 'backupridge' ); ?>
						</label>
						<input type="number" id="backupridge-provider-upload-max-retries" name="provider_upload_max_retries" class="backupridge-input backupridge-input--narrow" min="0" max="10" value="2">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'How many times to retry the entire upload to a provider after all chunk-level retries are exhausted. Set to 0 to disable.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-provider-upload-retry-delay" class="backupridge-form-group__label">
							<?php esc_html_e( 'Provider retry delay:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-provider-upload-retry-delay" name="provider_upload_retry_delay" class="backupridge-input" min="0" max="600" value="30">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'seconds', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Seconds to wait between provider-level retry attempts.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-parallel-uploads">
							<input type="checkbox" id="backupridge-parallel-uploads" name="parallel_uploads" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Upload to destinations in parallel', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'With several remote destinations, upload to them at the same time instead of one after another, so the upload takes about as long as the slowest destination rather than all of them added together. Requires working loopback requests; if the parallel workers cannot start, the backup uploads sequentially instead.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-parallel-upload-max" class="backupridge-form-group__label">
							<?php esc_html_e( 'Parallel destinations:', 'backupridge' ); ?>
						</label>
						<input type="number" id="backupridge-parallel-upload-max" name="parallel_upload_max" class="backupridge-input backupridge-input--narrow" min="2" max="6" value="2">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Maximum destinations uploading at the same time. Each one is a separate background request using its own memory, so raise this only on hosts with headroom.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-upload-delete-local">
							<input type="checkbox" id="backupridge-upload-delete-local" name="upload_delete_local" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Delete local after upload', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help backupridge-form-group__help--warning">
							<?php esc_html_e( 'Removes the local archive once every remote destination has confirmed the upload. The local copy is kept if any destination fails, or if local storage is itself one of the destinations. Enable only if you have reliable remote storage.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-rolling-upload-enabled">
							<input type="checkbox" id="backupridge-rolling-upload-enabled" name="rolling_upload_enabled" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Low-disk mode: stream to remote when a backup would not fit locally', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help backupridge-form-group__help--warning">
							<?php esc_html_e( 'When the pre-backup disk check finds too little free space to build the whole archive locally, upload and delete each part as soon as it is ready instead of failing the backup -- only when every destination is remote (no local destination configured). This makes an otherwise-impossible backup possible on a small host, but trades away the usual safety net: if an upload fails partway through, the already-deleted earlier parts cannot be recovered locally, so this run leaves no usable backup at all rather than a complete local archive you can retry uploading. Leave off unless a backup has actually failed for lack of disk space.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>
			</div>

			<div class="backupridge-settings-cluster" aria-labelledby="backupridge-settings-cluster-lifecycle-heading">
				<h2 id="backupridge-settings-cluster-lifecycle-heading" class="backupridge-settings-cluster__heading"><?php esc_html_e( 'Retention & alerts', 'backupridge' ); ?></h2>

			<!-- Section 7: Retention (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-retention">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Retention', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-retention" class="backupridge-collapsible__content" role="region">

					<div class="backupridge-form-group" id="backupridge-retention-count-setting">
						<label for="backupridge-retention-count" class="backupridge-form-group__label">
							<?php esc_html_e( 'Keep recent backups:', 'backupridge' ); ?>
						</label>
						<input type="number" id="backupridge-retention-count" name="retention_count" class="backupridge-input backupridge-input--narrow" min="1" max="100" value="3">
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Older backups beyond this count will be automatically deleted.', 'backupridge' ); ?>
						</p>
					</div>

						<?php
						backupridge_render_feature_offer(
							array(
								'id'          => 'backupridge-retention-gfs-feature-offer',
								'class'       => 'backupridge-offer--retention-gfs',
								'icon'        => 'dashicons-backup',
								'label'       => __( 'Tiered retention (GFS)', 'backupridge' ),
								'description' => __( 'Keep a shrinking set of older backups automatically -- recent days, then weeks, months, and years -- instead of only the last N.', 'backupridge' ),
								'features'    => array(
									__( 'Daily, weekly, monthly, and yearly tiers, each with its own count.', 'backupridge' ),
									__( 'A single backup can anchor several tiers and is stored once.', 'backupridge' ),
									__( 'Preview exactly what a policy keeps and deletes before you save it.', 'backupridge' ),
								),
								'campaign'    => 'offer-retention-gfs',
							)
						);
						?>

					<div class="backupridge-form-group">
						<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-retention-preview-btn">
							<?php esc_html_e( 'Preview', 'backupridge' ); ?>
						</button>
						<div id="backupridge-retention-preview-results" class="backupridge-retention-preview-results" style="display: none;" aria-live="polite"></div>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-log-retention" class="backupridge-form-group__label">
							<?php esc_html_e( 'Log retention:', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-log-retention" name="log_retention_days" class="backupridge-input" min="1" max="365" value="30">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'days', 'backupridge' ); ?></span>
						</div>
					</div>
				</div>
			</div>

			<!-- Section: Pre-update backups (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-pre-update">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Pre-update backups', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-pre-update" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-pre-update-snapshot-enabled">
							<input type="checkbox" id="backupridge-pre-update-snapshot-enabled" name="pre_update_snapshot_enabled" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Back up before updates', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Take a quick restore point before a plugin, theme, or core update runs, so you can roll back with one click if something breaks.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-pre-update-snapshot-include-database">
							<input type="checkbox" id="backupridge-pre-update-snapshot-include-database" name="pre_update_snapshot_include_database" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Include the database', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Updates commonly run database migrations. Turn this off to protect files only.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-pre-update-snapshot-protect-themes-core">
							<input type="checkbox" id="backupridge-pre-update-snapshot-protect-themes-core" name="pre_update_snapshot_protect_themes_core" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Also protect theme and core updates', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'When off, only plugin updates get a restore point.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>

			<!-- Section: Self-healing (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-self-healing">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Self-healing', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-self-healing" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-self-healing-enabled">
							<input type="checkbox" id="backupridge-self-healing-enabled" name="self_healing_enabled" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Auto-recover when an update breaks the site', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Uses the pre-update restore point above to put the site back automatically. The database is never restored automatically -- only files.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-self-healing-loopback-enabled">
							<input type="checkbox" id="backupridge-self-healing-loopback-enabled" name="self_healing_loopback_enabled" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Roll back files after an update you triggered', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'After you click Update, BackupRidge checks that the site still responds. If it does not, the just-updated files are restored automatically.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-self-healing-sentinel-enabled">
							<input type="checkbox" id="backupridge-self-healing-sentinel-enabled" name="self_healing_sentinel_enabled" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Deactivate a plugin that crashes after a background update', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Background (automatic) updates have no one watching the result. If the site later shows a fatal error traced to a recently auto-updated plugin, BackupRidge deactivates it so the site stays up.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-self-healing-dropin-enabled">
							<input type="checkbox" id="backupridge-self-healing-dropin-enabled" name="self_healing_dropin_enabled" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Advanced: install the crash-recovery drop-in', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Registers WordPress\'s own fatal-error-handler.php mechanism for full-coverage crash detection, catching fatals earlier than the option above can. Off by default; only turn this on if a host or another plugin has not already installed one.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>

			<!-- Section 8: Notifications (Expanded) -->
			<div class="backupridge-collapsible" data-default="open">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="true" aria-controls="backupridge-section-notifications">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Notifications', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-notifications" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group">
						<label for="backupridge-notification-email" class="backupridge-form-group__label">
							<?php esc_html_e( 'Notification email:', 'backupridge' ); ?>
						</label>
						<input type="email" id="backupridge-notification-email" name="notification_email" class="backupridge-input" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="backupridge-mt-sm">
							<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-send-test-email-btn">
								<?php esc_html_e( 'Send Test Email', 'backupridge' ); ?>
							</button>
						</p>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Leave empty to use the site admin email.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-email-on-success">
							<input type="checkbox" id="backupridge-email-on-success" name="email_on_success" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Email when a manual backup succeeds', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Backup Now, WP-CLI and pre-update snapshots.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-email-on-scheduled-success">
							<input type="checkbox" id="backupridge-email-on-scheduled-success" name="email_on_scheduled_success" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Email when a scheduled backup succeeds', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Off by default: a daily schedule would send an email every day. Failed backups are emailed either way while "Email on failure" is on.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-email-on-failure">
							<input type="checkbox" id="backupridge-email-on-failure" name="email_on_failure" class="backupridge-toggle__input" checked>
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Email on failure', 'backupridge' ); ?></span>
						</label>
					</div>

					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-webhook-enabled">
							<input type="checkbox" id="backupridge-webhook-enabled" name="webhook_enabled" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Enable webhook notifications', 'backupridge' ); ?></span>
						</label>
					</div>

					<div class="backupridge-form-group" id="backupridge-webhook-url-group">
						<label for="backupridge-webhook-format" class="backupridge-form-group__label">
							<?php esc_html_e( 'Webhook format:', 'backupridge' ); ?>
						</label>
						<select id="backupridge-webhook-format" name="webhook_format" class="backupridge-input backupridge-input--select">
							<option value="generic"><?php esc_html_e( 'Generic JSON (custom integrations)', 'backupridge' ); ?></option>
							<option value="slack"><?php esc_html_e( 'Slack incoming webhook', 'backupridge' ); ?></option>
							<option value="discord"><?php esc_html_e( 'Discord webhook', 'backupridge' ); ?></option>
						</select>
						<p class="backupridge-form-group__help backupridge-mt-sm">
							<?php esc_html_e( 'Generic JSON uses a fixed field layout (job id, status, size, duration, timestamp). Slack and Discord match those services\' incoming webhook APIs.', 'backupridge' ); ?>
						</p>
						<div class="backupridge-mt-sm">
							<p class="backupridge-form-group__label"><?php esc_html_e( 'Send webhook when:', 'backupridge' ); ?></p>
							<label class="backupridge-toggle" for="backupridge-webhook-on-success">
								<input type="checkbox" id="backupridge-webhook-on-success" name="webhook_on_success" class="backupridge-toggle__input" checked>
								<span class="backupridge-toggle__track" aria-hidden="true">
									<span class="backupridge-toggle__thumb"></span>
								</span>
								<span class="backupridge-toggle__label"><?php esc_html_e( 'Backup succeeds', 'backupridge' ); ?></span>
							</label>
						</div>
						<div class="backupridge-form-group backupridge-mt-sm">
							<label class="backupridge-toggle" for="backupridge-webhook-on-failure">
								<input type="checkbox" id="backupridge-webhook-on-failure" name="webhook_on_failure" class="backupridge-toggle__input">
								<span class="backupridge-toggle__track" aria-hidden="true">
									<span class="backupridge-toggle__thumb"></span>
								</span>
								<span class="backupridge-toggle__label"><?php esc_html_e( 'Backup fails', 'backupridge' ); ?></span>
							</label>
						</div>
						<label for="backupridge-webhook-url" class="backupridge-form-group__label backupridge-mt-sm">
							<?php esc_html_e( 'Webhook URL:', 'backupridge' ); ?>
						</label>
						<input type="url" id="backupridge-webhook-url" name="webhook_url" class="backupridge-input" placeholder="https://example.com/webhook">
						<p class="backupridge-mt-sm">
							<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-test-webhook-btn">
								<?php esc_html_e( 'Send Test Webhook', 'backupridge' ); ?>
							</button>
						</p>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'When webhooks are enabled, a notification is POSTed to this URL for the outcomes you select above (success and/or failure). Test uses the same encoding as live notifications.', 'backupridge' ); ?>
						</p>
					</div>

						<?php
						backupridge_render_feature_offer(
							array(
								'id'            => 'backupridge-advanced-webhooks-feature-offer',
								'class'         => 'backupridge-offer--advanced-webhooks',
								'icon'          => 'dashicons-rss',
								'label'         => __( 'Advanced webhooks', 'backupridge' ),
								'description'   => __( 'Advanced webhooks are available in the Pro version.', 'backupridge' ),
								'features'      => array(
									__( 'Multiple webhooks, each with its own URL and notification settings.', 'backupridge' ),
									__( 'Payloads from templates with placeholders (JSON or plain text).', 'backupridge' ),
									__( 'Optional signed requests and custom HTTP headers per URL.', 'backupridge' ),
									__( 'Automatic retries on delivery failure, logged per endpoint to your backup logs.', 'backupridge' ),
								),
								'price_line'    => '',
								'campaign'      => 'offer-advanced-webhooks',
							)
						);
						?>
				</div>
			</div>
			</div>

			<div class="backupridge-settings-cluster" aria-labelledby="backupridge-settings-cluster-advanced-heading">
				<h2 id="backupridge-settings-cluster-advanced-heading" class="backupridge-settings-cluster__heading"><?php esc_html_e( 'Advanced options', 'backupridge' ); ?></h2>

			<!-- Section 9: Advanced (Collapsed - Advanced) -->
			<div class="backupridge-collapsible" data-default="closed">
				<button type="button" class="backupridge-collapsible__header" aria-expanded="false" aria-controls="backupridge-section-advanced">
					<h2 class="backupridge-collapsible__title"><?php esc_html_e( 'Pro', 'backupridge' ); ?></h2>
					<span class="backupridge-collapsible__badge"><?php esc_html_e( 'Pro', 'backupridge' ); ?></span>
					<span class="backupridge-collapsible__icon dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<div id="backupridge-section-advanced" class="backupridge-collapsible__content" role="region">
					<div class="backupridge-form-group">
						<label class="backupridge-toggle" for="backupridge-delete-on-uninstall">
							<input type="checkbox" id="backupridge-delete-on-uninstall" name="delete_data_on_uninstall" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Delete all data on uninstall', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help backupridge-form-group__help--error">
							<?php esc_html_e( 'When enabled, all backup files, settings, and logs will be permanently deleted when the plugin is uninstalled.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group" id="backupridge-delete-remote-on-uninstall-group">
						<label class="backupridge-toggle" for="backupridge-delete-remote-on-uninstall">
							<input type="checkbox" id="backupridge-delete-remote-on-uninstall" name="delete_remote_backups_on_uninstall" class="backupridge-toggle__input">
							<span class="backupridge-toggle__track" aria-hidden="true">
								<span class="backupridge-toggle__thumb"></span>
							</span>
							<span class="backupridge-toggle__label"><?php esc_html_e( 'Also delete backups on remote storage destinations', 'backupridge' ); ?></span>
						</label>
						<p class="backupridge-form-group__help backupridge-form-group__help--error">
							<?php esc_html_e( 'Off by default even when "Delete all data on uninstall" is enabled. Remote destinations (S3, FTP, etc.) are usually your offsite/DR copy -- enable this only if you want them wiped too, best-effort, on plugin removal.', 'backupridge' ); ?>
						</p>
					</div>

					<div class="backupridge-form-group">
						<label for="backupridge-download-rate-limit" class="backupridge-form-group__label">
							<?php esc_html_e( 'Download rate limit (KB/s):', 'backupridge' ); ?>
						</label>
						<div class="backupridge-form-group__input-row">
							<input type="number" id="backupridge-download-rate-limit" name="download_rate_limit_kbs" class="backupridge-input" min="0" value="0">
							<span class="backupridge-form-group__unit"><?php esc_html_e( 'KB/s (0 = unlimited)', 'backupridge' ); ?></span>
						</div>
						<p class="backupridge-form-group__help">
							<?php esc_html_e( 'Limit download speed to avoid saturating shared hosting bandwidth. Set to 0 for unlimited. Recommended: 5120 (5 MB/s) for shared hosting, 0 for VPS/dedicated.', 'backupridge' ); ?>
						</p>
					</div>
				</div>
			</div>
			</div>
			</form>
	</div>

	<!-- Sticky Save Bar -->
	<div class="backupridge-settings-save-bar" id="backupridge-settings-save-bar">
		<button type="button" class="backupridge-btn backupridge-btn--ghost" id="backupridge-reset-settings-btn">
			<?php esc_html_e( 'Reset to Defaults', 'backupridge' ); ?>
		</button>
		<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-save-settings-btn">
			<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
			<span class="backupridge-btn__text"><?php esc_html_e( 'Save Settings', 'backupridge' ); ?></span>
		</button>
	</div>

	<!-- Unsaved changes modal (when leaving Settings with dirty form) -->
	<div class="backupridge-modal" id="backupridge-unsaved-changes-modal" aria-hidden="true" aria-modal="false" role="dialog" aria-labelledby="backupridge-unsaved-changes-modal-title">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title" id="backupridge-unsaved-changes-modal-title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Unsaved changes', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body">
				<p><?php esc_html_e( 'You have unsaved changes. Discard them and leave?', 'backupridge' ); ?></p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-unsaved-changes-stay"><?php esc_html_e( 'Stay', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--primary" id="backupridge-unsaved-changes-discard"><?php esc_html_e( 'Discard', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Reset confirmation modal -->
	<div class="backupridge-modal" id="backupridge-reset-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title"><?php esc_html_e( 'Reset to Defaults', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body backupridge-modal__body--warning">
				<p class="backupridge-modal__warning-intro">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<?php esc_html_e( 'This will reset ALL settings to their factory defaults and save immediately.', 'backupridge' ); ?>
				</p>
				<p><?php esc_html_e( 'Your current configuration will be lost, including:', 'backupridge' ); ?></p>
				<ul class="backupridge-modal__warning-list">
					<li><?php esc_html_e( 'Schedule settings (frequency, backup type)', 'backupridge' ); ?></li>
					<li><?php esc_html_e( 'Backup scope and exclusion patterns', 'backupridge' ); ?></li>
					<li><?php esc_html_e( 'Archive, database, and performance tuning', 'backupridge' ); ?></li>
					<li><?php esc_html_e( 'Notification preferences', 'backupridge' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Storage provider connections will NOT be affected.', 'backupridge' ); ?></p>
				<p><strong><?php esc_html_e( 'This action cannot be undone.', 'backupridge' ); ?></strong></p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-cancel-btn"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-reset-confirm-btn"><?php esc_html_e( 'Reset to Defaults', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Retention reduction confirmation modal (#1090): shown when a settings save would make
		retention strictly stricter -- deleting real, existing backups. Filled in by
		backupridgeAdmin.Settings.showRetentionConfirmModal() from the save response's
		retention_preview payload; nothing is saved or deleted until Confirm is clicked. -->
	<div class="backupridge-modal" id="backupridge-retention-confirm-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title">
					<span class="dashicons dashicons-warning backupridge-modal__title-icon--warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Confirm stricter backup retention', 'backupridge' ); ?>
				</h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body backupridge-modal__body--warning">
				<p class="backupridge-modal__warning-intro">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<?php esc_html_e( 'This retention change deletes backups that fall outside the new policy. This cannot be undone.', 'backupridge' ); ?>
				</p>
				<div id="backupridge-retention-confirm-preview"></div>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-modal-cancel-btn"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-retention-confirm-btn"><?php esc_html_e( 'Delete and Save', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Delete local after upload confirmation modal -->
	<div class="backupridge-modal" id="backupridge-upload-delete-local-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title"><?php esc_html_e( 'Confirm dangerous setting', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body backupridge-modal__body--warning">
				<p><?php esc_html_e( 'Delete local after upload removes local backup files after successful upload. Keep this disabled unless your remote storage is fully reliable.', 'backupridge' ); ?></p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-upload-delete-local-cancel"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-upload-delete-local-confirm"><?php esc_html_e( 'Enable', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Delete all data on uninstall confirmation modal -->
	<div class="backupridge-modal" id="backupridge-delete-on-uninstall-modal" aria-hidden="true" aria-modal="false" role="dialog">
		<div class="backupridge-modal__backdrop"></div>
		<div class="backupridge-modal__container">
			<div class="backupridge-modal__header">
				<h2 class="backupridge-modal__title"><?php esc_html_e( 'Confirm destructive setting', 'backupridge' ); ?></h2>
				<button type="button" class="backupridge-modal__close" aria-label="<?php esc_attr_e( 'Close', 'backupridge' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
			</div>
			<div class="backupridge-modal__body backupridge-modal__body--warning">
				<p><?php esc_html_e( 'Delete all data on uninstall permanently removes all backup files, logs, and settings when the plugin is removed.', 'backupridge' ); ?></p>
			</div>
			<div class="backupridge-modal__footer">
				<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-delete-on-uninstall-cancel"><?php esc_html_e( 'Cancel', 'backupridge' ); ?></button>
				<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-delete-on-uninstall-confirm"><?php esc_html_e( 'Enable', 'backupridge' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Toast Container -->
	<div class="backupridge-toast-container" role="status" aria-live="polite"></div>

	<!-- Page Footer -->
	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/footer.php'; ?>
</div>
