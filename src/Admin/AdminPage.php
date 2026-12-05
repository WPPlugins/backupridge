<?php
/**
 * Admin page registration and asset management
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Restore\RestoreEngine;
use BackupRidge\Storage\RetentionDeleteFailureMessage;
use BackupRidge\Storage\StorageManager;


defined( 'ABSPATH' ) || exit;

/**
 * Handles admin menu registration, page callbacks, and asset enqueuing
 */
class AdminPage {

	/**
	 * Register admin menu and submenus
	 *
	 *
	 * @return void
	 */
	public function register_menu(): void {
		// Hook menu registration to admin_menu action (WordPress admin functions available here).
		\add_action( 'admin_menu', [ $this, 'register_menu_items' ] );

		// Contextual Help tab + sidebar on every BackupRidge screen (#1552).
		( new ScreenHelp() )->hooks();

		// Hook asset enqueuing.
		\add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );

		\add_action( 'admin_init', [ $this, 'handle_dismiss_storage_unavailable_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_health_advisory_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_settings_drift_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_parallel_uploads_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_downgraded_features_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_retention_error_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_approve_capped_retention_pass' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_retention_capped_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_legacy_storage_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_schedule_retention_fallback_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_dismiss_performance_suggestions_notice' ], 1 );
		\add_action( 'admin_init', [ $this, 'handle_disable_performance_suggestions_notice' ], 1 );
		\add_action( 'admin_notices', [ $this, 'maybe_show_welcome_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_update_backup_warning' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_storage_unavailable_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_health_advisory_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_settings_drift_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_parallel_uploads_suggestion_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_performance_suggestions_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_pro_download_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_review_request_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_site_rescued_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_retention_error_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_retention_capped_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_legacy_storage_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_schedule_retention_fallback_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_downgraded_gfs_retention_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_downgraded_schedules_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_free_build_license_notice' ] );
		\add_action( 'admin_notices', [ $this, 'maybe_show_downgraded_features_notice' ] );

		\add_filter(
			'plugin_action_links_' . \plugin_basename( BACKUPRIDGE_PLUGIN_FILE ),
			[ $this, 'add_plugin_action_links' ]
		);
	}

	/**
	 * Add Settings and Pro links to the plugin row on the Plugins page.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, string> $links Existing action links.
	 * @return array<int|string, string> Modified action links.
	 */
	public function add_plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			\esc_url( \admin_url( 'admin.php?page=backupridge-settings' ) ),
			\esc_html__( 'Settings', 'backupridge' )
		);

		\array_unshift( $links, $settings_link );

			$pro_link = sprintf(
				'<a href="%s" class="backupridge-plugin-link--pro" target="_blank" rel="noopener noreferrer">%s</a>',
				\esc_url( \backupridge_get_upgrade_url( 'plugin-list-link' ) ),
				\esc_html__( 'Go Pro', 'backupridge' )
			);
			\array_unshift( $links, $pro_link );

		return $links;
	}

	/**
	 * Show a one-time branded welcome notice after first activation.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function maybe_show_welcome_notice(): void {
		if ( ! \get_option( 'backupridge_show_welcome_notice' ) ) {
			return;
		}
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		\delete_option( 'backupridge_show_welcome_notice' );
		?>
		<div class="notice backupridge-welcome-notice is-dismissible">
			<div class="backupridge-welcome-notice__inner">
				<?php \backupridge_render_logo_icon( 48 ); ?>
				<div class="backupridge-welcome-notice__content">
					<h2 class="backupridge-welcome-notice__title"><?php \esc_html_e( 'Welcome to BackupRidge', 'backupridge' ); ?></h2>
					<p class="backupridge-welcome-notice__tagline"><?php \esc_html_e( 'Backup on solid ground.', 'backupridge' ); ?></p>
					<div class="backupridge-welcome-notice__steps">
						<span><strong>1.</strong> <?php \esc_html_e( 'Run your first backup', 'backupridge' ); ?></span>
						<span><strong>2.</strong> <?php \esc_html_e( 'Set a schedule', 'backupridge' ); ?></span>
						<span><strong>3.</strong> <?php \esc_html_e( 'Add cloud storage', 'backupridge' ); ?></span>
					</div>
					<a href="<?php echo \esc_url( \admin_url( 'admin.php?page=backupridge-dashboard' ) ); ?>" class="backupridge-btn backupridge-btn--primary"><?php \esc_html_e( 'Get started', 'backupridge' ); ?></a>
					<a href="<?php echo \esc_url( \backupridge_get_docs_url() ); ?>" class="backupridge-btn backupridge-btn--secondary" target="_blank" rel="noopener noreferrer"><?php \esc_html_e( 'Read the docs', 'backupridge' ); ?></a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Persist dismissal of the storage-unavailable admin notice (snooze one day).
	 *
	 * @since 1.22.0
	 *
	 * @return void
	 */
	public function handle_dismiss_storage_unavailable_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_storage_unavail'] ) || '1' !== $_GET['backupridge_dismiss_storage_unavail'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_storage_unavail' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_storage_unavail_notice_dismissed_at', \time() );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}


	/**
	 * When scheduled storage checks mark a provider unavailable, prompt reconnection (credentials may have expired).
	 *
	 * @since 1.22.0
	 *
	 * @return void
	 */
	public function maybe_show_storage_unavailable_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		$dismissed_at = (int) \get_user_meta( \get_current_user_id(), 'backupridge_storage_unavail_notice_dismissed_at', true );
		if ( $dismissed_at > 0 && ( \time() - $dismissed_at ) < \DAY_IN_SECONDS ) {
			return;
		}
		$settings  = \get_option( 'backupridge_settings', [] );
		$providers = isset( $settings['storage_providers'] ) && \is_array( $settings['storage_providers'] ) ? $settings['storage_providers'] : [];
		$labels    = [];
		foreach ( $providers as $provider_id => $config ) {
			if ( ! \is_array( $config ) ) {
				continue;
			}
			if ( isset( $config['enabled'] ) && ! $config['enabled'] ) {
				continue;
			}
			// downgrade) cannot be reconnected here; "credentials may have expired" would send the
			// user on an unfixable errand (#1389). Its own Requires-Pro card explains it instead.
			if ( ! StorageManager::is_provider_type_usable( (string) ( $config['type'] ?? '' ) ) ) {
				continue;
			}
			if ( isset( $config['status'] ) && 'unavailable' === $config['status'] ) {
				$name     = isset( $config['name'] ) ? (string) $config['name'] : '';
				$labels[] = '' !== $name ? $name : (string) $provider_id;
			}
		}
		if ( empty( $labels ) ) {
			return;
		}
		$labels      = \array_values( \array_unique( $labels ) );
		$storage_url = \admin_url( 'admin.php?page=backupridge-storage' );
		$message     = \sprintf(
			/* translators: %s: comma-separated storage destination names */
			\__( 'Remote storage may need attention (connection test failed for: %s). Credentials can expire—open Remote Storage to review or reconnect.', 'backupridge' ),
			\implode( ', ', $labels )
		);
		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_storage_unavail', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_storage_unavail'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'        => \sprintf(
					/* translators: %s: comma-separated storage destination names */
					\__( 'BackupRidge: remote storage may need attention (%s)', 'backupridge' ),
					\implode( ', ', $labels )
				),
				'severity'     => 'warning',
				'class'        => 'backupridge-storage-unavail-notice',
				'details'      => $message,
				'actions'      => [
					[
						'label' => \__( 'Remote Storage', 'backupridge' ),
						'url'   => $storage_url,
					],
					[
						'label' => \__( 'Dismiss for 24 hours', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * build only, pointing at the download box added to the Pro tab.
	 *
	 * @since 1.43.1
	 *
	 * @return void
	 */
	public function maybe_show_pro_download_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge-dashboard' ) ) {
			return;
		}
		if ( ! \BackupRidge\Admin\ProDownloadNotice::should_show() ) {
			return;
		}
		\BackupRidge\Admin\ProDownloadNotice::render();
	}

	/**
	 * Show the WP.org review-request notice (#311). Plugin pages only, never more
	 * than once per page load, and never alongside the offsite-protection card
	 * (see ReviewRequestNotice::should_show()).
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public function maybe_show_review_request_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		if ( ! \BackupRidge\Admin\ReviewRequestNotice::should_show() ) {
			return;
		}
		\BackupRidge\Admin\ReviewRequestNotice::render();
	}

	/**
	 * Show the "site rescued" notice (#1013, part of self-healing epic #1009) when
	 * the current user has an undismissed automatic rescue.
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public function maybe_show_site_rescued_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		$user_id = \get_current_user_id();
		if ( ! \BackupRidge\Admin\SiteRescuedNotice::should_show( $user_id ) ) {
			return;
		}
		\BackupRidge\Admin\SiteRescuedNotice::render( $user_id );
	}

	/**
	 * Show the backup health advisory (#522): a running backup's projected duration is
	 * unusually long, or its throughput is sustainedly decaying (the epic #516 field-case
	 * signature). Advisory only — the backup keeps running; this just surfaces it.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_show_health_advisory_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		$notice = \BackupRidge\Progress\HealthAdvisoryNotifier::get_notice();
		if ( null === $notice ) {
			return;
		}
		$settings_url = \admin_url( 'admin.php?page=backupridge-settings#backupridge-section-resumption' );

		// Explainability (#521): cite the measured kill window behind the advisory when
		// one exists. Deliberately reads only the cheap, already-persisted
		// HostPerformanceProfile summary here (no HostCapabilityDetector::detect() probe
		// round-trip) since this runs on every backupridge admin page load.
		$profile  = \BackupRidge\Utils\HostPerformanceProfile::get_summary();
		$measured = '';
		if ( ! empty( $profile['kill_window_fresh'] ) && null !== ( $profile['kill_window_seconds'] ?? null ) ) {
			$sample_count = (int) ( $profile['kill_window_sample_count'] ?? 0 );
			// Evidence weight (#1027/#1008 item 3): so an operator can distinguish a
			// ceiling well-established across hundreds of clean runs from one pinned
			// by a couple of anomalous nights, instead of the figure alone reading as
			// the host's settled character either way.
			$measured = $sample_count > 0
				? \sprintf(
					/* translators: 1: measured kill window in seconds, 2: number of kill observations, 3: date of the most recent one. */
					\_n(
						'Measured kill window on this host: ~%1$ds, based on %2$d kill observation, last on %3$s.',
						'Measured kill window on this host: ~%1$ds, based on %2$d kill observations, last on %3$s.',
						$sample_count,
						'backupridge'
					),
					(int) \round( (float) $profile['kill_window_seconds'] ),
					$sample_count,
					(string) ( $profile['kill_window_updated'] ?? '' )
				)
				: \sprintf(
					/* translators: %d: measured kill window in seconds. */
					\__( 'Measured kill window on this host: ~%ds, based on real backup runs.', 'backupridge' ),
					(int) \round( (float) $profile['kill_window_seconds'] )
				);
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_health_advisory', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_health_advisory'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'        => \__( 'BackupRidge: this host kills long backup slices -- smaller archive parts recommended', 'backupridge' ),
				'severity'     => 'warning',
				'class'        => 'backupridge-health-advisory-notice',
				'details'      => [ $notice['message'], $measured ],
				'actions'      => [
					[
						'label'   => \__( 'Apply recommended settings', 'backupridge' ),
						'button'  => true,
						'primary' => true,
						'class'   => 'backupridge-apply-recommended-settings-notice-btn',
					],
					[
						'label' => \__( 'Review performance settings', 'backupridge' ),
						'url'   => $settings_url,
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
						'class' => 'backupridge-health-advisory-notice__dismiss',
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the backup health advisory admin notice (#521/#522):
	 * deletes the HealthAdvisoryNotifier transient so the notice does not keep
	 * reappearing for a job the user has already acted on. Same GET+nonce+redirect
	 * pattern as handle_dismiss_storage_unavailable_notice().
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_dismiss_health_advisory_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_health_advisory'] ) || '1' !== $_GET['backupridge_dismiss_health_advisory'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_health_advisory' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\delete_transient( \BackupRidge\Progress\HealthAdvisoryNotifier::NOTICE_TRANSIENT );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Show a dismissible drift nudge in Settings (#521): when this host has a fresh
	 * measured kill window well under the "fast host" threshold used by
	 * HostCapabilityDetector::recommend_preset_id(), but the currently saved archive
	 * part size is large (tuned for a faster host than this one has measured out to
	 * be), the two have drifted apart. Nudges toward the one-click recommendation
	 * instead of staying silent until the next backup struggles. Evidence-driven
	 * only (measured kill window + a large configured part size): never shown on a
	 * healthy or unmeasured host.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_show_settings_drift_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge-settings' ) ) {
			return;
		}
		$dismissed_at = (int) \get_user_meta( \get_current_user_id(), 'backupridge_settings_drift_notice_dismissed_at', true );
		if ( $dismissed_at > 0 && ( \time() - $dismissed_at ) < \DAY_IN_SECONDS ) {
			return;
		}

		$profile = \BackupRidge\Utils\HostPerformanceProfile::get_summary();
		if ( empty( $profile['kill_window_fresh'] ) || null === ( $profile['kill_window_seconds'] ?? null ) ) {
			return;
		}
		$kill_window = (float) $profile['kill_window_seconds'];
		// Below the "fast host" recommend_preset_id() threshold (200s): reuse that
		// same boundary so the nudge and the recommendation engine agree on what
		// counts as a hostile host.
		if ( $kill_window >= 200.0 ) {
			return;
		}

		$settings   = \get_option( 'backupridge_settings', [] );
		$archive_mb = \is_array( $settings ) && isset( $settings['archive_max_size_mb'] ) ? (int) $settings['archive_max_size_mb'] : 100;
		// 500 MB is the "slow host" preset ceiling (SettingsManager::get_presets());
		// a measured-slow host configured well above that is the drift this nudges.
		if ( $archive_mb <= 500 ) {
			return;
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_settings_drift', '1', \admin_url( 'admin.php?page=backupridge-settings' ) ),
			'backupridge_dismiss_settings_drift'
		);
		$message     = \sprintf(
			/* translators: 1: measured kill window in seconds, 2: currently configured archive part size in MB. */
			\__( "Your host's measured kill window is ~%1\$ds, but backup archive parts are set to %2\$d MB. Recommended settings for this host are available.", 'backupridge' ),
			(int) \round( $kill_window ),
			$archive_mb
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \sprintf(
					/* translators: 1: currently configured archive part size in MB, 2: measured kill window in seconds. */
					\__( 'BackupRidge: %1$d MB archive parts are too large for this host (~%2$ds kill window)', 'backupridge' ),
					$archive_mb,
					(int) \round( $kill_window )
				),
				'severity' => 'warning',
				'class'    => 'backupridge-settings-drift-notice',
				'details'  => $message,
				'actions'  => [
					[
						'label'   => \__( 'Apply recommended settings', 'backupridge' ),
						'button'  => true,
						'primary' => true,
						'class'   => 'backupridge-apply-recommended-settings-notice-btn',
					],
					[
						'label' => \__( 'Dismiss for 24 hours', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the settings-drift admin notice (snooze one day). Same
	 * pattern as handle_dismiss_storage_unavailable_notice().
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_dismiss_settings_drift_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_settings_drift'] ) || '1' !== $_GET['backupridge_dismiss_settings_drift'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_settings_drift' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_settings_drift_notice_dismissed_at', \time() );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-settings' ) );
		exit;
	}

	/**
	 * Show a dismissible notice naming the destination and message behind the most recent
	 * retention-pass failure, backed by {@see \BackupRidge\Storage\RetentionErrorNotifier}
	 * (#424). Before this, `backupridge_retention_error` had no listener at all, so a
	 * destination whose retention pass failed on every run (expired token, revoked bucket
	 * permission) looked identical to one succeeding — storage quietly filled with nothing
	 * ever pruned, and the user found out only when an unrelated upload later failed.
	 *
	 * Dismissal is keyed to the error's own timestamp rather than a fixed snooze window: a
	 * user who dismisses today's failure should still see tomorrow's, even a day later, but
	 * must not see the same one twice.
	 *
	 * @since 1.35.2
	 *
	 * @return void
	 */
	public function maybe_show_retention_error_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$error = \BackupRidge\Storage\RetentionErrorNotifier::get_last_error();
		if ( null === $error ) {
			return;
		}

		$dismissed_time = (int) \get_user_meta( \get_current_user_id(), 'backupridge_retention_error_notice_dismissed_time', true );
		if ( $dismissed_time === $error['time'] ) {
			return;
		}

		$is_delete_failure = \in_array(
			$error['kind'],
			[ RetentionDeleteFailureMessage::KIND_DEFERRED, RetentionDeleteFailureMessage::KIND_GAVE_UP ],
			true
		);

		if ( $is_delete_failure ) {
			// A complete, user-ready text (#1525): print it as-is, then the next step.
			$details = [ $error['message'], RetentionDeleteFailureMessage::next_step() ];
		} else {
			// A fragment from a provider or the engine: wrap it, without doubling its own period.
			$fragment = \rtrim( $error['message'], " \t.!?" );
			$details  = [
				'' !== $error['provider']
					? \sprintf(
						/* translators: 1: storage destination name, 2: error message. */
						\__( 'A retention cleanup pass on "%1$s" failed: %2$s. Old backups may not be pruned there until this is resolved.', 'backupridge' ),
						$error['provider'],
						$fragment
					)
					: \sprintf(
						/* translators: %s: error message. */
						\__( 'A retention cleanup pass failed: %s. Old backups may not be pruned until this is resolved.', 'backupridge' ),
						$fragment
					),
			];
		}

		if ( RetentionDeleteFailureMessage::KIND_GAVE_UP === $error['kind'] && '' !== $error['provider'] ) {
			$title = \sprintf(
				/* translators: %s: storage destination name. */
				\__( 'BackupRidge: stopped deleting expired backups from %s', 'backupridge' ),
				$error['provider']
			);
		} elseif ( '' !== $error['provider'] ) {
			$title = \sprintf(
				/* translators: %s: storage destination name. */
				\__( 'BackupRidge: retention cleanup failed on %s', 'backupridge' ),
				$error['provider']
			);
		} else {
			$title = \__( 'BackupRidge: retention cleanup failed', 'backupridge' );
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_retention_error', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_retention_error'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'       => $title,
				'severity'    => 'warning',
				'dismissible' => true,
				'class'       => 'backupridge-retention-error-notice',
				'details'     => $details,
				'recorded_at' => $error['time'],
				'actions'     => [
					[
						'label'   => \__( 'Open Remote Storage', 'backupridge' ),
						'url'     => \admin_url( 'admin.php?page=backupridge-storage' ),
						'primary' => true,
					],
					[
						'label' => \__( 'Learn more', 'backupridge' ),
						'url'   => RetentionDeleteFailureMessage::learn_more_url(),
						'attrs' => [
							'target' => '_blank',
							'rel'    => 'noopener noreferrer',
						],
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the retention-error admin notice, keyed to that specific error's
	 * timestamp so a later failure still surfaces.
	 *
	 * @since 1.35.2
	 *
	 * @return void
	 */
	public function handle_dismiss_retention_error_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_retention_error'] ) || '1' !== $_GET['backupridge_dismiss_retention_error'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_retention_error' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$error        = \BackupRidge\Storage\RetentionErrorNotifier::get_last_error();
		$dismiss_time = null !== $error ? $error['time'] : \time();
		\update_user_meta( \get_current_user_id(), 'backupridge_retention_error_notice_dismissed_time', $dismiss_time );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Show an actionable notice for the most recent capped-but-converging retention pass,
	 * backed by {@see \BackupRidge\Storage\RetentionCappedNotifier} (#1060).
	 *
	 * Deliberately distinct from {@see maybe_show_retention_error_notice()}: the deletion cap
	 * capping a pass to the oldest half (#1055) is a legitimate backlog draining by design, not
	 * a failure needing investigation, so this names what's still deferred and offers a one-click
	 * override instead of reading as a generic warning.
	 *
	 * Dismissal is keyed to the notice's own timestamp, matching the failure notice: a user who
	 * dismisses today's still sees a later pass's, but not the same one twice.
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public function maybe_show_retention_capped_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$capped = \BackupRidge\Storage\RetentionCappedNotifier::get_last_capped();
		if ( null === $capped ) {
			return;
		}

		$dismissed_time = (int) \get_user_meta( \get_current_user_id(), 'backupridge_retention_capped_notice_dismissed_time', true );
		if ( $dismissed_time === $capped['time'] ) {
			return;
		}

		$deferred_count = \count( $capped['deferred_stems'] );
		$message        = \sprintf(
			/* translators: 1: storage destination name, 2: number of backups deleted this pass, 3: number of backups deferred, 4: comma-separated list of deferred backup names. */
			\__( 'Retention on "%1$s" is converging: this pass pruned the oldest %2$d overdue backup(s), deferring %3$d more to upcoming passes (%4$s). This is expected for a large backlog and needs no action -- or prune them all now.', 'backupridge' ),
			$capped['provider'],
			$capped['capped_count'],
			$deferred_count,
			\implode( ', ', $capped['deferred_stems'] )
		);

		$approve_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_approve_capped_retention', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_approve_capped_retention'
		);
		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_retention_capped', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_retention_capped'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'       => \sprintf(
					/* translators: 1: number of backups deferred, 2: storage destination name. */
					\_n(
						'BackupRidge: retention deferred %1$d backup on %2$s',
						'BackupRidge: retention deferred %1$d backups on %2$s',
						$deferred_count,
						'backupridge'
					),
					$deferred_count,
					$capped['provider']
				),
				'severity'    => 'info',
				'dismissible' => true,
				'class'       => 'backupridge-retention-capped-notice',
				'details'     => $message,
				'recorded_at' => $capped['time'],
				'actions'     => [
					[
						'label'   => \__( 'Prune deferred backups now', 'backupridge' ),
						'url'     => $approve_url,
						'primary' => true,
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Approve a capped retention pass (#1060): re-runs retention for the destination named in
	 * the stored notice with the deletion cap overridden for this one pass, via
	 * {@see \BackupRidge\Storage\StorageManager::approve_capped_retention_pass()}.
	 *
	 * The destination acted on comes from the server-stored notice, never from the request, so
	 * this can only ever prune the exact backlog the admin was just shown -- not an arbitrary
	 * provider_id a request could otherwise supply.
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public function handle_approve_capped_retention_pass(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_approve_capped_retention'] ) || '1' !== $_GET['backupridge_approve_capped_retention'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_approve_capped_retention' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}

		$capped = \BackupRidge\Storage\RetentionCappedNotifier::get_last_capped();
		if ( null !== $capped ) {
			$manager = \BackupRidge\Storage\StorageManager::create_minimal();
			if ( null !== $manager ) {
				$manager->approve_capped_retention_pass( $capped['provider_id'] );
			}
			\BackupRidge\Storage\RetentionCappedNotifier::clear();
		}
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Persist dismissal of the capped-retention-pass admin notice, keyed to that specific
	 * pass's timestamp so a later one still surfaces.
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public function handle_dismiss_retention_capped_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_retention_capped'] ) || '1' !== $_GET['backupridge_dismiss_retention_capped'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_retention_capped' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$capped       = \BackupRidge\Storage\RetentionCappedNotifier::get_last_capped();
		$dismiss_time = null !== $capped ? $capped['time'] : \time();
		\update_user_meta( \get_current_user_id(), 'backupridge_retention_capped_notice_dismissed_time', $dismiss_time );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Show where old pre-1.23.13 backups use disk space BackupRidge cannot manage (#1558).
	 *
	 * The 1.23.13 move left wp-content/backupridge in place on some sites; those archives
	 * have no job record, so they are missing from the backup list and retention never prunes
	 * them. {@see \BackupRidge\Storage\LegacyStorageDetector} measures the folder on the
	 * daily cron; this notice only reports it and links to the help page on checking and
	 * removing it. It offers no delete: BackupRidge never removes files it has no record of.
	 *
	 * Dismissal stores the size seen, per user: the notice stays away for that size and comes
	 * back only if the folder grows. It goes away by itself once the folder is removed.
	 *
	 * @since 1.49.2
	 *
	 * @return void
	 */
	public function maybe_show_legacy_storage_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$scan = \BackupRidge\Storage\LegacyStorageDetector::get_last_scan();
		if ( null === $scan ) {
			return;
		}
		$dismissed_bytes = (int) \get_user_meta( \get_current_user_id(), 'backupridge_legacy_storage_notice_dismissed_bytes', true );
		if ( $dismissed_bytes > 0 && $scan['bytes'] <= $dismissed_bytes ) {
			return;
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_legacy_storage', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_legacy_storage'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'       => \sprintf(
					/* translators: %s: disk space, e.g. "13 GB" or "at least 13 GB". */
					\__( 'Old BackupRidge backups from before 1.23.13 use %s in wp-content/backupridge', 'backupridge' ),
					\BackupRidge\Storage\LegacyStorageDetector::format_size( $scan )
				),
				'severity'    => 'info',
				'class'       => 'backupridge-legacy-storage-notice',
				'details'     => [
					\__( 'BackupRidge moved its backups to wp-content/uploads/backupridge in version 1.23.13. These older files stayed behind: they are not in your backup list, and retention does not delete them. BackupRidge never removes them for you.', 'backupridge' ),
				],
				'recorded_at' => $scan['scanned_at'],
				'actions'     => [
					[
						'label'   => \__( 'How to check and remove them', 'backupridge' ),
						'url'     => \BackupRidge\Storage\LegacyStorageDetector::help_url(),
						'primary' => true,
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the old-backups notice, keyed to the size it showed.
	 *
	 * @since 1.49.2
	 *
	 * @return void
	 */
	public function handle_dismiss_legacy_storage_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_legacy_storage'] ) || '1' !== $_GET['backupridge_dismiss_legacy_storage'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_legacy_storage' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$scan = \BackupRidge\Storage\LegacyStorageDetector::get_last_scan();
		\update_user_meta( \get_current_user_id(), 'backupridge_legacy_storage_notice_dismissed_bytes', null !== $scan ? \max( 1, $scan['bytes'] ) : 1 );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Warn that scheduled backups now count together with the manual ones on the general
	 * retention setting, because advanced scheduling is no longer licensed on this site.
	 *
	 * Computed live from the same answer the retention pass uses
	 * ({@see \BackupRidge\Core\ScheduleRetentionFallback::spec()}), so it shows before the first
	 * pass that deletes, not after. Hidden when that pass would delete nothing: no finished
	 * scheduled backup, or a general policy that keeps everything.
	 *
	 * Dismissal stores the policy it stated, per user: the notice comes back only if that
	 * policy changes.
	 *
	 * @since 1.50.1
	 *
	 * @return void
	 */
	public function maybe_show_schedule_retention_fallback_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		$spec = \BackupRidge\Core\ScheduleRetentionFallback::spec();
		if ( null === $spec ) {
			return;
		}
		$dismissed = (string) \get_user_meta( \get_current_user_id(), 'backupridge_schedule_retention_fallback_notice_dismissed', true );
		if ( self::schedule_retention_fallback_signature( $spec ) === $dismissed ) {
			return;
		}
		if ( ! \BackupRidge\Core\ScheduleRetentionFallback::has_scheduled_backup() ) {
			return;
		}

		$count = \BackupRidge\Core\ScheduleRetentionFallback::plain_count( $spec );
		$title = null !== $count
			? \sprintf(
				/* translators: %d: number of backups the general retention setting keeps. */
				\_n(
					'Older backups are now deleted: only your newest %d backup is kept, scheduled and manual together',
					'Older backups are now deleted: only your newest %d are kept, scheduled and manual together',
					$count,
					'backupridge'
				),
				$count
			)
			: \__( 'Older backups are now deleted: scheduled and manual backups share your general retention setting', 'backupridge' );

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_schedule_retention_fallback', '1', \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_schedule_retention_fallback'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => $title,
				'severity' => 'warning',
				'class'    => 'backupridge-schedule-retention-fallback-notice',
				'details'  => [
					\__( 'Your Pro scheduling has ended, so schedules no longer keep their own backups. Most older backups, manual ones included, are deleted with your next backup, and within a few days only the newest ones your general retention setting keeps remain. Pin any backup you want to keep: pinned backups are never deleted.', 'backupridge' ),
				],
				'actions'  => [
					[
						'label'   => \__( 'How retention works now', 'backupridge' ),
						'url'     => \BackupRidge\Core\ScheduleRetentionFallback::help_url(),
						'primary' => true,
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the scheduled-backups retention notice, keyed to the policy it stated.
	 *
	 * @since 1.50.1
	 *
	 * @return void
	 */
	public function handle_dismiss_schedule_retention_fallback_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_schedule_retention_fallback'] ) || '1' !== $_GET['backupridge_dismiss_schedule_retention_fallback'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_schedule_retention_fallback' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$spec = \BackupRidge\Core\ScheduleRetentionFallback::spec();
		\update_user_meta(
			\get_current_user_id(),
			'backupridge_schedule_retention_fallback_notice_dismissed',
			null !== $spec ? self::schedule_retention_fallback_signature( $spec ) : 'none'
		);
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Stable text for a retention spec, to remember which policy a dismissed notice stated.
	 *
	 * @param array<string, int> $spec Retention spec.
	 * @return string
	 */
	private static function schedule_retention_fallback_signature( array $spec ): string {
		$parts = [];
		foreach ( [ 'last', 'daily', 'weekly', 'monthly', 'yearly' ] as $tier ) {
			$parts[] = $tier . ':' . (int) ( $spec[ $tier ] ?? 0 );
		}
		return \implode( ',', $parts );
	}

	/**
	 * class-exists-and-licensed check {@see \BackupRidge\Admin\SettingsManager::get_effective_retention_policy()}
	 * already makes inline, factored out here so the downgrade notices below (plugin#1388, part
	 * of epic #1380) can ask the identical question for `advanced_retention` and
	 * `advanced_scheduling` without duplicating the class_exists() guard.
	 *
	 * @since 1.44.3
	 *
	 * feature active.
	 *
	 * @return bool
	 */
	private static function feature_gate_enabled( string $feature ): bool {
		return false;
	}

	/**
	 * Persistent notice (plugin#1380 finding #1 / plugin#1388): a site that saved
	 * lapse, would otherwise have that choice silently reinterpreted as count-mode-N by
	 * {@see \BackupRidge\Admin\SettingsManager::get_effective_retention_policy()} and start
	 * deleting archives GFS was keeping. That method now fails closed to keeping everything
	 * instead -- this notice is the other half: telling the admin why nothing old is being
	 * pruned, so a silent "policy accidentally became unlimited" isn't traded for a silent
	 * "policy accidentally became unlimited and nobody knows why". Deliberately has no dismiss
	 * action: it must keep showing until the admin actually picks a count (or re-licenses).
	 *
	 * @since 1.44.3
	 *
	 * @return void
	 */
	public function maybe_show_downgraded_gfs_retention_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		if ( self::feature_gate_enabled( 'advanced_retention' ) ) {
			return;
		}
		$settings = \get_option( 'backupridge_settings', [] );
		if ( ! \is_array( $settings ) || ! isset( $settings['retention_mode'] ) || 'gfs' !== $settings['retention_mode'] ) {
			return;
		}
		$settings_url = \admin_url( 'admin.php?page=backupridge-settings#backupridge-retention' );
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \__( 'BackupRidge: GFS retention is inactive -- old backups are not being pruned', 'backupridge' ),
				'severity' => 'warning',
				'class'    => 'backupridge-downgraded-gfs-retention-notice',
				'details'  => \__( 'Your Generational (GFS) retention policy requires an active Pro license and is currently inactive. To avoid deleting backups you meant to keep, old backups are NOT being automatically pruned until you choose a keep-count.', 'backupridge' ),
				'actions'  => [
					[
						'label' => \__( 'Review retention settings', 'backupridge' ),
						'url'   => $settings_url,
					],
				],
			]
		);
	}

	/**
	 * Persistent notice (plugin#1380 finding #2 / plugin#1388): a site with enabled entries in
	 * license lapse gets zero backups from those schedules forever, with nothing else to run
	 * licensed Pro build. Only the single Basic Schedule (Settings > Schedule) still runs.
	 * Deliberately has no dismiss action: silently losing every scheduled backup is exactly the
	 * failure mode this notice exists to prevent going unnoticed.
	 *
	 * @since 1.44.3
	 *
	 * @return void
	 */
	public function maybe_show_downgraded_schedules_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		if ( self::feature_gate_enabled( 'advanced_scheduling' ) ) {
			return;
		}
		$schedules = \get_option( 'backupridge_schedules', [] );
		if ( ! \is_array( $schedules ) ) {
			return;
		}
		$enabled_count = 0;
		foreach ( $schedules as $schedule ) {
			if ( \is_array( $schedule ) && ! empty( $schedule['enabled'] ) ) {
				++$enabled_count;
			}
		}
		if ( 0 === $enabled_count ) {
			return;
		}
		$settings_url = \admin_url( 'admin.php?page=backupridge-settings#backupridge-schedule' );
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \sprintf(
					/* translators: %d: number of inactive advanced schedules. */
					\_n(
						'BackupRidge: %d advanced schedule is not running',
						'BackupRidge: %d advanced schedules are not running',
						$enabled_count,
						'backupridge'
					),
					$enabled_count
				),
				'severity' => 'warning',
				'class'    => 'backupridge-downgraded-schedules-notice',
				'details'  => \sprintf(
					/* translators: %d: number of inactive advanced schedules. */
					\_n(
						'%d advanced schedule requires an active Pro license and is not running. Only the Basic Schedule below is currently active.',
						'%d advanced schedules require an active Pro license and are not running. Only the Basic Schedule below is currently active.',
						$enabled_count,
						'backupridge'
					),
					$enabled_count
				),
				'actions'  => [
					[
						'label' => \__( 'Review the Basic Schedule', 'backupridge' ),
						'url'   => $settings_url,
					],
				],
			]
		);
	}

	/**
	 * self-heal back to Pro (#995), so if it finds a cached "valid" license left over
	 * from before a downgrade -- whichever path caused it (#1415's original bug, a
	 * manual ZIP replace, or anything else) -- the site owner needs to be told
	 * directly, not left assuming Pro features are still active.
	 * one-time email/webhook counterpart. Deliberately has no dismiss action: it must
	 * keep showing until Pro is reinstalled/relicensed or the leftover license option
	 * is cleared.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public function maybe_show_free_build_license_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		if ( ! \BackupRidge\Core\FreeBuildLicenseNotifier::is_applicable() ) {
			return;
		}
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \__( 'BackupRidge: Free build running with a leftover Pro license', 'backupridge' ),
				'severity' => 'warning',
				'class'    => 'backupridge-free-build-license-notice',
				'details'  => \BackupRidge\Core\FreeBuildLicenseNotifier::message(),
			]
		);
	}

	/**
	 * User meta holding the fingerprint of the downgraded-features notice the user dismissed.
	 *
	 * @since 1.45.3
	 */
	public const DOWNGRADED_FEATURES_DISMISSED_META = 'backupridge_downgraded_features_notice_dismissed';

	/**
	 * Silent-feature-loss items still configured on a build that can no longer honour them
	 * (plugin#1387, epic #1380 findings #10/#11/#13). Covers only the notice-only findings;
	 * GFS retention and advanced schedules have their own persistent notices above.
	 *
	 * @since 1.45.3
	 *
	 * @return array<string, string> Item key => plain-language description.
	 */
	public static function get_downgraded_feature_items(): array {
		$items    = [];
		$settings = \get_option( 'backupridge_settings', [] );
		$settings = \is_array( $settings ) ? $settings : [];

		if ( ! self::feature_gate_enabled( 'reporting' ) && ! empty( $settings['webhooks'] ) && \is_array( $settings['webhooks'] ) ) {
			$enabled = 0;
			foreach ( $settings['webhooks'] as $entry ) {
				if ( \is_array( $entry ) && ! empty( $entry['enabled'] ) ) {
					++$enabled;
				}
			}
			if ( $enabled > 0 ) {
				$items['webhooks'] = \sprintf(
					/* translators: %d: number of inactive webhook endpoints. */
					\_n(
						'%d webhook endpoint is no longer being called. Only the single webhook URL in Settings still fires, so any monitoring that relied on the other endpoint has gone quiet.',
						'%d webhook endpoints are no longer being called. Only the single webhook URL in Settings still fires, so any monitoring that relied on the other endpoints has gone quiet.',
						$enabled,
						'backupridge'
					),
					$enabled
				);
			}
		}

		if ( ! self::feature_gate_enabled( 'incremental' ) && ! empty( $settings['incremental_enabled'] ) ) {
			$items['incremental'] = \__( 'Incremental backups are off, so every backup is now a full backup and uses more disk space and bandwidth. Your existing incremental backups can still be restored.', 'backupridge' );
		}

		if ( ! self::feature_gate_enabled( 'migration_push' ) && self::has_running_push_migration() ) {
			$items['migration'] = \__( 'A push migration started under Pro is still shown as running, but it can no longer make progress on this build. You can cancel it from the Migration page to clean up.', 'backupridge' );
		}

		return $items;
	}

	/**
	 * Whether a push-migration status record is still marked running.
	 *
	 * @since 1.45.3
	 *
	 * @return bool
	 */
	private static function has_running_push_migration(): bool {
		global $wpdb;
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cheap admin-notice probe, per-request.
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 20",
				$wpdb->esc_like( 'backupridge_migration_status_migpush-' ) . '%'
			)
		);
		foreach ( (array) $rows as $raw ) {
			$status = \maybe_unserialize( $raw );
			if ( \is_array( $status ) && 'running' === ( $status['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fingerprint of an affected-feature set, used for dismiss-per-fingerprint.
	 *
	 * @since 1.45.3
	 *
	 * @param string[] $keys Item keys.
	 * @return string
	 */
	public static function downgraded_features_fingerprint( array $keys ): string {
		\sort( $keys );
		return \md5( \implode( '|', $keys ) );
	}

	/**
	 * Dismissible-per-fingerprint notice naming the Pro-era settings that are still saved
	 * but no longer honoured (plugin#1387, epic #1380). Re-appears if the affected set changes.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public function maybe_show_downgraded_features_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		$items = self::get_downgraded_feature_items();
		if ( empty( $items ) ) {
			return;
		}
		$fingerprint = self::downgraded_features_fingerprint( \array_keys( $items ) );
		if ( \get_user_meta( \get_current_user_id(), self::DOWNGRADED_FEATURES_DISMISSED_META, true ) === $fingerprint ) {
			return;
		}
		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_downgraded_features_notice', $fingerprint, \admin_url( 'admin.php?page=backupridge-dashboard' ) ),
			'backupridge_dismiss_downgraded_features_notice'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'        => \__( 'BackupRidge: some Pro settings are saved but inactive on this build.', 'backupridge' ),
				'severity'     => 'warning',
				'class'        => 'backupridge-downgraded-features-notice',
				'details_list' => \array_values( $items ),
				'actions'      => [
					[
						'label'   => \__( 'Reinstall Pro', 'backupridge' ),
						'url'     => \admin_url( 'admin.php?page=backupridge-gopro' ) . '#backupridge-pro-download-box',
						'primary' => true,
					],
					[
						'label' => \__( 'Dismiss', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the downgraded-features notice for the current fingerprint.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public function handle_dismiss_downgraded_features_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_downgraded_features_notice'] ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_downgraded_features_notice' ) ) {
			return;
		}
		$fingerprint = \sanitize_text_field( \wp_unslash( $_GET['backupridge_dismiss_downgraded_features_notice'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), self::DOWNGRADED_FEATURES_DISMISSED_META, $fingerprint );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-dashboard' ) );
		exit;
	}

	/**
	 * Show a dismissible nudge to enable parallel destination uploads (#659): the
	 * default stays off (see ParallelUploadCoordinator's class doc and epic #370)
	 * until #656's loopback-dispatch coverage lands, but a site that already has a
	 * multi-destination schedule saved and a host with a proven-working loopback
	 * probe can make an informed call today instead of never hearing about the
	 * feature. Two evidence checks, both required:
	 *  - at least one saved schedule already writes to more than one destination
	 *    (the only case ParallelUploadCoordinator::applies_to() would ever act on);
	 *  - HostPerformanceProfile::is_loopback_known_good() -- a fresh, successful
	 *    HostCapabilityDetector probe, not a guess.
	 * Never shown once parallel_uploads is already on.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function maybe_show_parallel_uploads_suggestion_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge-settings' ) ) {
			return;
		}
		// Schedules only run under advanced scheduling; on a downgraded build they are
		// inert, so recommending parallel uploads for them is noise (plugin#1387, #14).
		if ( ! self::feature_gate_enabled( 'advanced_scheduling' ) ) {
			return;
		}
		$dismissed_at = (int) \get_user_meta( \get_current_user_id(), 'backupridge_parallel_uploads_notice_dismissed_at', true );
		if ( $dismissed_at > 0 && ( \time() - $dismissed_at ) < \WEEK_IN_SECONDS ) {
			return;
		}

		$settings = \get_option( 'backupridge_settings', [] );
		if ( \is_array( $settings ) && ! empty( $settings['parallel_uploads'] ) ) {
			return;
		}

		if ( ! \BackupRidge\Utils\HostPerformanceProfile::is_loopback_known_good() ) {
			return;
		}

		if ( ! self::any_schedule_has_multiple_destinations() ) {
			return;
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_parallel_uploads_notice', '1', \admin_url( 'admin.php?page=backupridge-settings' ) ),
			'backupridge_dismiss_parallel_uploads_notice'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \__( 'BackupRidge: parallel destination uploads could shorten your backups', 'backupridge' ),
				'severity' => 'info',
				'class'    => 'backupridge-parallel-uploads-notice',
				'details'  => \__( "One of your schedules backs up to more than one storage destination, and this host's self-requests (loopback) are working. Enabling parallel destination uploads can shorten backup time by uploading to multiple destinations at once.", 'backupridge' ),
				'actions'  => [
					[
						'label'   => \__( 'Review the setting', 'backupridge' ),
						'url'     => \admin_url( 'admin.php?page=backupridge-settings#backupridge-parallel-uploads' ),
						'primary' => true,
					],
					[
						'label' => \__( 'Dismiss for a week', 'backupridge' ),
						'url'   => $dismiss_url,
					],
				],
			]
		);
	}

	/**
	 * Whether any saved schedule writes to more than one storage destination, i.e.
	 * the only shape ParallelUploadCoordinator::applies_to() would act on.
	 *
	 * @since 1.33.0
	 * @return bool
	 */
	private static function any_schedule_has_multiple_destinations(): bool {
		$schedules = \get_option( 'backupridge_schedules', [] );
		if ( ! \is_array( $schedules ) ) {
			return false;
		}
		foreach ( $schedules as $schedule ) {
			if ( \is_array( $schedule ) && \count( \BackupRidge\Storage\ParallelUploadCoordinator::destinations_of( $schedule ) ) > 1 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Persist dismissal of the parallel-uploads suggestion notice (snooze one week).
	 * Same GET+nonce+redirect pattern as handle_dismiss_settings_drift_notice().
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function handle_dismiss_parallel_uploads_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_parallel_uploads_notice'] ) || '1' !== $_GET['backupridge_dismiss_parallel_uploads_notice'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_parallel_uploads_notice' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_parallel_uploads_notice_dismissed_at', \time() );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-settings' ) );
		exit;
	}

	/**
	 * Show the batched "suggestion" tier notice (#1028): every current
	 * optimization recommendation \BackupRidge\Progress\PerformanceSuggestions
	 * has on record, in one notice-info card -- deliberately never
	 * notice-warning and never emailed, so it cannot be mistaken for the
	 * degradation-tier health advisory. Evidence-driven only: nothing is shown
	 * once PerformanceSuggestions::get_current() has nothing left to suggest
	 * (the same auto-resolve principle the health-advisory pipeline uses).
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public function maybe_show_performance_suggestions_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge-settings' ) ) {
			return;
		}
		if ( \get_user_meta( \get_current_user_id(), 'backupridge_performance_suggestions_notice_disabled', true ) ) {
			return;
		}
		$dismissed_at = (int) \get_user_meta( \get_current_user_id(), 'backupridge_performance_suggestions_notice_dismissed_at', true );
		if ( $dismissed_at > 0 && ( \time() - $dismissed_at ) < ( 30 * \DAY_IN_SECONDS ) ) {
			return;
		}

		$current = \BackupRidge\Progress\PerformanceSuggestions::get_current();
		if ( null === $current ) {
			return;
		}
		$lines = \BackupRidge\Progress\PerformanceSuggestions::describe( $current['suggestions'] );
		if ( empty( $lines ) ) {
			return;
		}

		$dismiss_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_dismiss_performance_suggestions', '1', \admin_url( 'admin.php?page=backupridge-settings' ) ),
			'backupridge_dismiss_performance_suggestions'
		);
		$disable_url = \wp_nonce_url(
			\add_query_arg( 'backupridge_disable_performance_suggestions', '1', \admin_url( 'admin.php?page=backupridge-settings' ) ),
			'backupridge_disable_performance_suggestions'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'        => \sprintf(
					/* translators: %d: number of suggested settings changes. */
					\_n(
						'Performance suggestion: %d setting worth changing',
						'Performance suggestion: %d settings worth changing',
						\count( $lines ),
						'backupridge'
					),
					\count( $lines )
				),
				'severity'     => 'info',
				'class'        => 'backupridge-performance-suggestions-notice',
				'details'      => \__( 'Nothing is wrong -- your backups are working. Recent backups show this server is slower than your current settings assume, so these changes are worth considering. Each one says where its value came from:', 'backupridge' ),
				'details_list' => $lines,
				'actions'      => [
					[
						'label'   => \__( 'Apply all', 'backupridge' ),
						'button'  => true,
						'primary' => true,
						'class'   => 'backupridge-apply-recommended-settings-notice-btn',
					],
					[
						'label' => \__( 'Dismiss for 30 days', 'backupridge' ),
						'url'   => $dismiss_url,
					],
					[
						'label' => \__( "Don't suggest this again", 'backupridge' ),
						'url'   => $disable_url,
						'link'  => true,
					],
				],
			]
		);
	}

	/**
	 * Persist dismissal of the performance-suggestions notice (snooze 30 days,
	 * #1028's "long snooze" suggestion-tier contract -- longer than the
	 * parallel-uploads notice's one week since a suggestion is lower urgency
	 * than that one-off nudge).
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public function handle_dismiss_performance_suggestions_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_dismiss_performance_suggestions'] ) || '1' !== $_GET['backupridge_dismiss_performance_suggestions'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_dismiss_performance_suggestions' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_performance_suggestions_notice_dismissed_at', \time() );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-settings' ) );
		exit;
	}

	/**
	 * Persist a permanent opt-out of the performance-suggestions notice (#1028's
	 * "don't suggest this again"), distinct from the 30-day snooze above.
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public function handle_disable_performance_suggestions_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( ! isset( $_GET['backupridge_disable_performance_suggestions'] ) || '1' !== $_GET['backupridge_disable_performance_suggestions'] ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'backupridge_disable_performance_suggestions' ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_performance_suggestions_notice_disabled', '1' );
		\wp_safe_redirect( \admin_url( 'admin.php?page=backupridge-settings' ) );
		exit;
	}

	/**
	 * Show a warning on update screens when no backup has completed within the threshold.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_show_update_backup_warning(): void {
		$screen = \get_current_screen();
		if ( ! $screen || ! \in_array( $screen->id, [ 'update-core', 'plugins', 'themes' ], true ) ) {
			return;
		}
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}

		$threshold = (int) \apply_filters( 'backupridge_update_warning_threshold', 86400 );
		$threshold = \max( 0, $threshold );
		$cutoff    = \time() - $threshold;

		$task_manager = new \BackupRidge\Core\TaskManager();
		$result       = $task_manager->list_jobs( 1, 500 );
		$jobs         = $result['jobs'] ?? [];
		foreach ( $jobs as $job ) {
			if ( 'complete' !== ( $job['status'] ?? '' ) ) {
				continue;
			}
			$updated = (int) ( $job['updated_at'] ?? 0 );
			if ( $updated >= $cutoff ) {
				return;
			}
		}

		$dashboard_url = \admin_url( 'admin.php?page=backupridge-dashboard' );
		$message       = \sprintf(
			/* translators: 1: link to dashboard, 2: closing anchor tag */
			\__( 'No backup has been completed in the last 24 hours. Consider %1$screating a backup%2$s before updating.', 'backupridge' ),
			'<a href="' . \esc_url( $dashboard_url ) . '">',
			'</a>'
		);
		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'        => \__( 'BackupRidge: no backup completed in the last 24 hours', 'backupridge' ),
				'severity'     => 'warning',
				'dismissible'  => true,
				'class'        => 'backupridge-update-warning-notice',
				'details_html' => \wp_kses( $message, [ 'a' => [ 'href' => [] ] ] ),
				'actions'      => [
					[
						'label' => \__( 'Create a backup', 'backupridge' ),
						'url'   => $dashboard_url,
					],
				],
			]
		);
	}

	/**
	 * Register menu items (called on admin_menu hook)
	 *
	 * @return void
	 */
	public function register_menu_items(): void {
		// Top-level menu (position 98 = just above Yoast SEO which uses 99).
		\add_menu_page(
			\__( 'BackupRidge', 'backupridge' ),
			\__( 'BackupRidge', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-dashboard',
			[ $this, 'render_dashboard' ],
			$this->get_menu_icon_data_uri(),
			98
		);

		// Dashboard submenu (duplicate of top-level).
		\add_submenu_page(
			'backupridge-dashboard',
			\__( 'Dashboard', 'backupridge' ),
			\__( 'Dashboard', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-dashboard',
			[ $this, 'render_dashboard' ]
		);

		// Settings submenu.
		\add_submenu_page(
			'backupridge-dashboard',
			\__( 'Settings', 'backupridge' ),
			\__( 'Settings', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-settings',
			[ $this, 'render_settings' ]
		);

		// Remote Storage submenu.
		\add_submenu_page(
			'backupridge-dashboard',
			\__( 'Remote Storage', 'backupridge' ),
			\__( 'Remote Storage', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-storage',
			[ $this, 'render_storage' ]
		);

		// Logs submenu.
		\add_submenu_page(
			'backupridge-dashboard',
			\__( 'Logs', 'backupridge' ),
			\__( 'Logs', 'backupridge' ),
			\backupridge_admin_capability(),
			'backupridge-logs',
			[ $this, 'render_logs' ]
		);

			\add_submenu_page(
				'backupridge-dashboard',
				\__( 'Go Pro', 'backupridge' ),
				\__( 'Go Pro', 'backupridge' ),
				\backupridge_admin_capability(),
				'backupridge-gopro',
				[ $this, 'render_go_pro_page' ]
			);
	}

	/**
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_go_pro_page(): void {
		$gopro_template = \BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/gopro.php';
		if ( \is_readable( $gopro_template ) ) {
			require_once $gopro_template;
			return;
		}
		?>
		<div class="wrap backupridge-wrap">
			<h1 class="backupridge-page-title"><?php echo \esc_html__( 'BackupRidge Pro', 'backupridge' ); ?></h1>
			<p class="backupridge-form-group__help backupridge-gopro-page-intro">
				<?php echo \esc_html__( 'BackupRidge Pro is available on our site with multiple schedules, incremental backups, archive encryption, extra storage connectors, and more. This WordPress.org edition is fully functional for local and supported remote backups.', 'backupridge' ); ?>
			</p>
			<p>
				<a class="button button-primary" target="_blank" rel="noopener noreferrer" href="<?php echo \esc_url( \backupridge_get_upgrade_url( 'gopro-page' ) ); ?>">
					<?php echo \esc_html__( 'View BackupRidge Pro', 'backupridge' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Return data URI for the BackupRidge menu icon (mountain ridge logo).
	 *
	 * SVG is a filled shape (no stroke) to match WordPress Dashicons. 20×20
	 * viewBox with the mountain silhouette filling the icon space.
	 *
	 * @since 1.0.0
	 *
	 * @return string Data URI for use as menu icon.
	 */
	private function get_menu_icon_data_uri(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" aria-hidden="true">'
			. '<path d="M1 19L6 4L10 7L14 1L19 19Z" fill="currentColor"/>'
			. '</svg>';
		// base64_encode: WordPress menu icon API requires an SVG encoded as a data URI.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding an SVG string for a data:image URI; not obfuscating code.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Enqueue admin assets (CSS/JS) only on plugin pages
	 *
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$is_backupridge_page = ( 0 === \strpos( $hook_suffix, 'toplevel_page_backupridge' )
			|| false !== \strpos( $hook_suffix, 'backupridge-' ) );
		$is_notice_screen    = \in_array( $hook_suffix, [ 'plugins.php', 'update-core.php', 'themes.php' ], true );

		// Load admin CSS on plugin pages and update/install screens where notices can appear.
		if ( ! $is_backupridge_page && ! $is_notice_screen ) {
			return;
		}

		$use_minified = ! ( \defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG );
		$use_minified = (bool) \apply_filters( 'backupridge_use_minified_assets', $use_minified );

		// Always use readable CSS on notice-only screens so activation/update notice styles stay current.
		$css_suffix = ( $use_minified && $is_backupridge_page ) ? '.min.css' : '.css';

		// Enqueue CSS.
		\wp_enqueue_style(
			'backupridge-admin',
			BACKUPRIDGE_PLUGIN_URL . 'assets/css/admin' . $css_suffix,
			[],
			\backupridge_asset_version()
		);

		// Pre-update snapshot interception (#781, part of epic #778): only on the three
		// update-flow screens, only when the toggle is on -- zero JS on this surface otherwise.
		if ( $is_notice_screen && ! $is_backupridge_page ) {
			$this->maybe_enqueue_pre_update_snapshot_script( $use_minified );
		}

		// Uninstall confirmation interception (#826): only on plugins.php, only when
		// delete_data_on_uninstall is on -- zero JS on this surface otherwise.
		if ( 'plugins.php' === $hook_suffix && ! $is_backupridge_page ) {
			$this->maybe_enqueue_uninstall_confirm_script( $use_minified );
		}

		// Avoid loading dashboard/settings scripts on non-plugin pages.
		if ( ! $is_backupridge_page ) {
			return;
		}

		// Determine which page we're on.
		$is_dashboard = ( false !== \strpos( $hook_suffix, 'backupridge-dashboard' ) );
		$is_settings  = ( false !== \strpos( $hook_suffix, 'backupridge-settings' ) );
		$is_storage   = ( false !== \strpos( $hook_suffix, 'backupridge-storage' ) );
		$is_logs      = ( false !== \strpos( $hook_suffix, 'backupridge-logs' ) );
		$is_migrate   = ( false !== \strpos( $hook_suffix, 'backupridge-migrate' ) );
		$is_premium   = false;

		// When backup is overdue, trigger WP-Cron once so the next run can execute.
		if ( $is_dashboard || $is_settings ) {
			self::maybe_trigger_cron_if_overdue();
		}

		// Enqueue core JavaScript modules (always loaded).
		// Loading order per assets/js/src/README.md:
		// 1. Core foundation.
		\wp_enqueue_script(
			'backupridge-core',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-core.min.js' : 'assets/js/src/backupridge-core.js' ),
			[ 'jquery' ],
			\backupridge_asset_version(),
			true
		);

		// 2. Mock data (development only).
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			\wp_enqueue_script(
				'backupridge-mock-data',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-mock-data.min.js' : 'assets/js/src/backupridge-mock-data.js' ),
				[ 'backupridge-core' ],
				\backupridge_asset_version(),
				true
			);
		}

		// 3. Toast notifications.
		\wp_enqueue_script(
			'backupridge-toast',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-toast.min.js' : 'assets/js/src/backupridge-toast.js' ),
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);

		// 4. Inline notices.
		\wp_enqueue_script(
			'backupridge-notices',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-notices.min.js' : 'assets/js/src/backupridge-notices.js' ),
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);

		// 5. Modal component.
		\wp_enqueue_script(
			'backupridge-modal',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-modal.min.js' : 'assets/js/src/backupridge-modal.js' ),
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);

		// 6. Form utilities (needed for settings page).
		if ( $is_settings ) {
			\wp_enqueue_script(
				'backupridge-forms',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-forms.min.js' : 'assets/js/src/backupridge-forms.js' ),
				[ 'backupridge-core' ],
				\backupridge_asset_version(),
				true
			);
		}

		// 7. Progress component (needed for dashboard).
		if ( $is_dashboard ) {
			\wp_enqueue_script(
				'backupridge-progress',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-progress.min.js' : 'assets/js/src/backupridge-progress.js' ),
				[ 'backupridge-core' ],
				\backupridge_asset_version(),
				true
			);
		}

		// 8. Page-specific modules.
		if ( $is_dashboard ) {
			\wp_enqueue_script( 'plupload-all' );
			\wp_enqueue_script(
				'backupridge-dashboard',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-dashboard.min.js' : 'assets/js/src/backupridge-dashboard.js' ),
				[ 'backupridge-core', 'backupridge-progress', 'backupridge-toast', 'backupridge-modal' ],
				\backupridge_asset_version(),
				true
			);
			\wp_enqueue_script(
				'backupridge-upload',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-upload.min.js' : 'assets/js/src/backupridge-upload.js' ),
				[ 'plupload-all', 'backupridge-dashboard', 'backupridge-core' ],
				\backupridge_asset_version(),
				true
			);
			\wp_enqueue_script(
				'backupridge-restore-points',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-restore-points.min.js' : 'assets/js/src/backupridge-restore-points.js' ),
				[ 'backupridge-core' ],
				\backupridge_asset_version(),
				true
			);
		}

		if ( $is_settings ) {
			\wp_enqueue_script(
				'backupridge-settings',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-settings.min.js' : 'assets/js/src/backupridge-settings.js' ),
				[ 'backupridge-core', 'backupridge-forms', 'backupridge-modal', 'backupridge-toast' ],
				\backupridge_asset_version(),
				true
			);
		}

		if ( $is_storage ) {
			\wp_enqueue_script(
				'backupridge-storage',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-storage.min.js' : 'assets/js/src/backupridge-storage.js' ),
				[ 'backupridge-core', 'backupridge-modal', 'backupridge-toast' ],
				\backupridge_asset_version(),
				true
			);

			$provider_icons = [
				's3'       => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 's3' ) : '',
				'r2'       => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'r2' ) : '',
				'gdrive'   => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'gdrive' ) : '',
				'dropbox'  => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'dropbox' ) : '',
				'onedrive' => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'onedrive' ) : '',
				'b2'       => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'b2' ) : '',
				'ftp'      => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'ftp' ) : '',
				'sftp'     => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'sftp' ) : '',
				'local'    => \function_exists( 'backupridge_get_provider_icon' ) ? \backupridge_get_provider_icon( 'local' ) : '',
			];
			$inline_storage = 'window.backupridgeAdmin=window.backupridgeAdmin||{};window.backupridgeAdmin.storage=window.backupridgeAdmin.storage||{};window.backupridgeAdmin.storage.providerIcons=' . \wp_json_encode( $provider_icons ) . ';';
			\wp_add_inline_script( 'backupridge-storage', $inline_storage, 'before' );
		}

		if ( $is_logs ) {
			\wp_enqueue_script(
				'backupridge-logs',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-logs.min.js' : 'assets/js/src/backupridge-logs.js' ),
				[ 'backupridge-core', 'backupridge-toast' ],
				\backupridge_asset_version(),
				true
			);
		}

		if ( $is_migrate ) {
			\wp_enqueue_script(
				'backupridge-migration',
				BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-migration.min.js' : 'assets/js/src/backupridge-migration.js' ),
				[ 'backupridge-core', 'backupridge-toast' ],
				\backupridge_asset_version(),
				true
			);
		}


		// Enqueue main admin.js entry point (minimal initialization).
		\wp_enqueue_script(
			'backupridge-admin',
			BACKUPRIDGE_PLUGIN_URL . 'assets/js/admin.js',
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);
		$backupridge_pro_page = 'backupridge-gopro';
		$localize = [
			'ajaxUrl'         => \admin_url( 'admin-ajax.php' ),
			'settingsUrl'     => \admin_url( 'admin.php?page=backupridge-settings' ),
			'nonce'           => \wp_create_nonce( 'backupridge_nonce' ),
			'migrationNonce'  => \wp_create_nonce( 'backupridge_migration_nonce' ),
			'i18n'            => $this->get_js_translations(),
			'restoreHeartbeatWarningSeconds' => RestoreEngine::HEARTBEAT_WARNING_SECONDS,
			'restoreOpaqueHeartbeatWarningSeconds' => RestoreEngine::OPAQUE_HEARTBEAT_WARNING_SECONDS,
			'settings'        => $this->get_js_settings(),
			'adminNav'    => [
				'dashboard' => \admin_url( 'admin.php?page=backupridge-dashboard' ),
				'settings'  => \admin_url( 'admin.php?page=backupridge-settings' ),
				'storage'   => \admin_url( 'admin.php?page=backupridge-storage' ),
				'logs'      => \admin_url( 'admin.php?page=backupridge-logs' ),
				'pro'       => \admin_url( 'admin.php?page=' . $backupridge_pro_page ),
			],
		];
		if ( $is_dashboard ) {
			$localize['dashboard']                = $this->get_dashboard_data();
			$localize['dashboardFormPreferences'] = $this->get_dashboard_form_preferences();
			$localize['dashboardListPreferences'] = $this->get_dashboard_list_preferences();
			$localize['onboardingDismissed']      = (bool) \get_user_meta( \get_current_user_id(), 'backupridge_onboarding_dismissed', true );
			$localize['onboardingSnoozed']        = (bool) \get_user_meta( \get_current_user_id(), 'backupridge_onboarding_snoozed', true );
			$localize['setupStripDismissed']      = (bool) \get_user_meta( \get_current_user_id(), 'backupridge_setup_strip_dismissed', true );
			$onboarding_resume_raw                = \get_user_meta( \get_current_user_id(), 'backupridge_onboarding_last_step', true );
			$onboarding_resume                    = \is_numeric( $onboarding_resume_raw ) ? (int) $onboarding_resume_raw : 0;
			if ( $onboarding_resume < 0 || $onboarding_resume > 3 ) {
				$onboarding_resume = 0;
			}
			$localize['onboardingResumeStep'] = $onboarding_resume;
			$settings                         = $this->get_js_settings();
			$localize['uploadChunkSize']      = (int) ( $settings['upload_chunk_size_mb'] ?? 5 );
			$localize['uploadMaxSize']        = 10240;
			$localize['homeUrl']              = \home_url( '/' );
		}
		if ( $is_settings ) {
			$scheduler                   = \BackupRidge\Core\Plugin::get_scheduler();
			$localize['scheduleNextRun'] = $scheduler ? $scheduler->get_next_run() : [ 'utc' => null, 'local' => null, 'local_display' => null ];
			$localize['presets']         = \BackupRidge\Admin\SettingsManager::get_presets();
			$saved                       = \get_option( 'backupridge_settings', [] );
			$localize['globalSettings']  = is_array( $saved ) ? $saved : [];
			$localize['filenameUiMode']  = 'prefix';
		}
		if ( $is_logs ) {
			$backupridge_base = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $backupridge_base && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir          = \backupridge_get_uploads_basedir();
				$backupridge_base = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$log_manager          = new \BackupRidge\Progress\LogManager( $backupridge_base . '/logs' );
			$localize['logFiles'] = $log_manager->list_log_files();
		}

		$localize['maxRemoteDestinations'] = 0;

		$localize['uploadImportChunkLimits'] = \BackupRidge\Utils\PhpUploadLimits::get_import_chunk_limits();

		$localize['paletteCommands'] = $this->get_palette_commands(
			[
				'dashboard' => $is_dashboard,
				'settings'  => $is_settings,
				'storage'   => $is_storage,
				'logs'      => $is_logs,
			]
		);

		if ( $is_storage ) {
			$localize['storageDocs'] = [
				's3' => \backupridge_get_s3_docs_url(),
				'r2' => \backupridge_get_r2_docs_url(),
			];
			$localize['storageHostRequirements'] = \BackupRidge\Storage\StorageHostRequirements::get_admin_localize_data();
		}

		\wp_localize_script( 'backupridge-core', 'backupridgeAdmin', $localize );
	}

	/**
	 * Enqueue the pre-update snapshot interception script on plugins.php/themes.php/
	 * update-core.php (#781, part of epic #778) -- and only there: these are not
	 * BackupRidge admin pages, so none of the dashboard/settings JS above this point runs
	 * for them, and this method must not be reached from that path either.
	 *
	 * Toggle off -> the script is never enqueued at all, not just inert once loaded (an
	 * explicit acceptance requirement: zero JS overhead on update screens when disabled).
	 *
	 * @since 1.34.0
	 *
	 * @param bool $use_minified Whether to load the minified build.
	 * @return void
	 */
	private function maybe_enqueue_pre_update_snapshot_script( bool $use_minified ): void {
		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['pre_update_snapshot_enabled'] ) ) {
			return;
		}

		\wp_enqueue_script(
			'backupridge-core',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-core.min.js' : 'assets/js/src/backupridge-core.js' ),
			[ 'jquery' ],
			\backupridge_asset_version(),
			true
		);
		\wp_enqueue_script(
			'backupridge-pre-update',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-pre-update.min.js' : 'assets/js/src/backupridge-pre-update.js' ),
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);

		// mainNonce (the ordinary manage_options-gated nonce) is included only when this
		// user actually holds that capability, so status polling degrades gracefully
		// (fixed grace period, see backupridge-pre-update.js) for a custom role with
		// update_plugins/themes/core but not manage_options -- an edge case, not the
		// common administrator path.
		$pre_update = [
			'nonce' => \wp_create_nonce( 'backupridge_pre_update_nonce' ),
			'i18n'  => [
				'snapshotInProgress' => \__( 'Creating restore point… Keep this browser tab open until this finishes.', 'backupridge' ),
				// translators: %d: percent complete (0-100).
				'snapshotInProgressPct' => \__( 'Creating restore point… (%d%) Keep this browser tab open until this finishes.', 'backupridge' ),
				// translators: %s: the reason the restore point failed.
				'snapshotFailedConfirm' => \__( 'The pre-update restore point could not be created (%s). Continue with the update anyway?', 'backupridge' ),
				'snapshotFailedUnknown' => \__( 'unknown error', 'backupridge' ),
				'snapshotStillRunningReason' => \__( 'the restore point is taking longer than expected', 'backupridge' ),
				'snapshotStatusUnavailableReason' => \__( 'the restore point status could not be checked', 'backupridge' ),
				// The tab-title prefix applied while polling (#1405): switching to another tab is
				// what leaves the real update stuck forever, since the replay only happens from
				// inside this page's own JS -- a visible cue in the tab strip is a cheap safeguard.
				'snapshotTabTitlePrefix' => \__( '⏳ Restore point in progress — ', 'backupridge' ),
			],
		];
		if ( \current_user_can( \backupridge_admin_capability() ) ) {
			$pre_update['mainNonce'] = \wp_create_nonce( 'backupridge_nonce' );
		}

		\wp_localize_script(
			'backupridge-core',
			'backupridgeAdmin',
			[
				'ajaxUrl'    => \admin_url( 'admin-ajax.php' ),
				'preUpdate'  => $pre_update,
			]
		);
	}

	/**
	 * Enqueue the uninstall confirmation interception script on plugins.php (#826) --
	 * and only there: fires only when 'delete_data_on_uninstall' is true, so a plain
	 * "Delete" click on our row warns about the settings + local backups (and, if also
	 * configured, remote destinations) that will be permanently removed. Uses its own
	 * global object name (not `backupridgeAdmin`) so it never collides with a same-page
	 * `wp_localize_script( 'backupridge-core', 'backupridgeAdmin', ... )` call from
	 * {@see maybe_enqueue_pre_update_snapshot_script()} -- WordPress does not merge
	 * repeated localize() calls for the same handle/object, the later one wins outright.
	 *
	 * @since 1.34.4
	 *
	 * @param bool $use_minified Whether to load the minified build.
	 * @return void
	 */
	private function maybe_enqueue_uninstall_confirm_script( bool $use_minified ): void {
		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['delete_data_on_uninstall'] ) ) {
			return;
		}

		$remote_enabled = ! empty( $settings['delete_remote_backups_on_uninstall'] );
		$remote_names   = [];
		if ( $remote_enabled ) {
			$providers = $settings['storage_providers'] ?? [];
			if ( is_array( $providers ) ) {
				foreach ( $providers as $provider_id => $config ) {
					if ( ! is_array( $config ) || 'local' === ( $config['type'] ?? '' ) || ! ( $config['enabled'] ?? true ) ) {
						continue;
					}
					$label = trim( (string) ( $config['name'] ?? '' ) );
					if ( '' === $label ) {
						$label = trim( (string) ( $config['type'] ?? '' ) );
					}
					if ( '' === $label ) {
						$label = (string) $provider_id;
					}
					$remote_names[] = $label;
				}
			}
		}

		\wp_enqueue_script(
			'backupridge-core',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-core.min.js' : 'assets/js/src/backupridge-core.js' ),
			[ 'jquery' ],
			\backupridge_asset_version(),
			true
		);
		\wp_enqueue_script(
			'backupridge-modal',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-modal.min.js' : 'assets/js/src/backupridge-modal.js' ),
			[ 'backupridge-core' ],
			\backupridge_asset_version(),
			true
		);
		\wp_enqueue_script(
			'backupridge-uninstall-confirm',
			BACKUPRIDGE_PLUGIN_URL . ( $use_minified ? 'assets/js/dist/backupridge-uninstall-confirm.min.js' : 'assets/js/src/backupridge-uninstall-confirm.js' ),
			[ 'backupridge-core', 'backupridge-modal' ],
			\backupridge_asset_version(),
			true
		);

		\wp_localize_script(
			'backupridge-uninstall-confirm',
			'backupridgeUninstallConfirm',
			[
				'pluginBasename' => \plugin_basename( BACKUPRIDGE_PLUGIN_FILE ),
				'remoteEnabled'  => $remote_enabled,
				'remoteNames'    => $remote_names,
				'i18n'           => [
					'title'            => \__( 'Confirm destructive delete', 'backupridge' ),
					'bodyLocal'        => \__( 'This will permanently delete all BackupRidge settings and all local backups.', 'backupridge' ),
					// translators: %s: comma-separated list of configured remote destination names.
					'bodyRemote'       => \__( 'This will also delete all backups on your configured remote destinations: %s.', 'backupridge' ),
					'cancel'           => \__( 'Cancel', 'backupridge' ),
					'confirm'          => \__( 'Delete BackupRidge', 'backupridge' ),
				],
			]
		);
	}

	/**
	 * Command palette entries for quick navigation (Ctrl+K / ⌘K).
	 *
	 * @since 1.23.0
	 *
	 * @param array<string, bool> $screens Which BackupRidge admin screens are active.
	 * @return array<int, array<string, string>>
	 */
	public function get_palette_commands( array $screens ): array {
		$is_dashboard = ! empty( $screens['dashboard'] );
		$is_settings  = ! empty( $screens['settings'] );
		$is_storage   = ! empty( $screens['storage'] );
		$is_logs      = ! empty( $screens['logs'] );
		$settings_url = \admin_url( 'admin.php?page=backupridge-settings' );
		$pro_slug     = 'backupridge-gopro';

		$commands = [
			[
				'id'    => 'nav-dashboard',
				'label' => \__( 'Dashboard', 'backupridge' ),
				'url'   => \admin_url( 'admin.php?page=backupridge-dashboard' ),
			],
			[
				'id'    => 'nav-settings',
				'label' => \__( 'Settings', 'backupridge' ),
				'url'   => $settings_url,
			],
			[
				'id'    => 'nav-storage',
				'label' => \__( 'Remote Storage', 'backupridge' ),
				'url'   => \admin_url( 'admin.php?page=backupridge-storage' ),
			],
			[
				'id'    => 'nav-logs',
				'label' => \__( 'Logs', 'backupridge' ),
				'url'   => \admin_url( 'admin.php?page=backupridge-logs' ),
			],
			[
				'id'    => 'nav-schedule',
				'label' => \__( 'Schedule', 'backupridge' ),
				'url'   => $settings_url . '#backupridge-section-schedule',
			],
			[
				'id'    => 'nav-pro',
				'label' => \__( 'Pro', 'backupridge' ),
				'url'   => \admin_url( 'admin.php?page=' . $pro_slug ),
			],
		];

		if ( $is_dashboard ) {
			$commands[] = [
				'id'     => 'ctx-focus-backup',
				'label'  => \__( 'Focus backup form', 'backupridge' ),
				'action' => 'focus-backup-form',
			];
			$commands[] = [
				'id'     => 'ctx-open-setup',
				'label'  => \__( 'Open setup guide', 'backupridge' ),
				'action' => 'open-onboarding',
			];
			$commands[] = [
				'id'     => 'ctx-focus-quick-restore',
				'label'  => \__( 'Focus Quick Restore', 'backupridge' ),
				'action' => 'focus-quick-restore',
			];
			$commands[] = [
				'id'     => 'ctx-open-backup-filters',
				'label'  => \__( 'Open backup history filters', 'backupridge' ),
				'action' => 'open-backup-filters',
			];
		}

		if ( $is_settings ) {
			$commands[] = [
				'id'     => 'ctx-focus-settings-search',
				'label'  => \__( 'Focus settings search', 'backupridge' ),
				'action' => 'focus-settings-search',
			];
			$commands[] = [
				'id'     => 'ctx-save-settings',
				'label'  => \__( 'Save settings', 'backupridge' ),
				'action' => 'save-settings',
			];
		}

		if ( $is_storage ) {
			$commands[] = [
				'id'     => 'ctx-add-storage-provider',
				'label'  => \__( 'Add storage provider', 'backupridge' ),
				'action' => 'open-add-storage-modal',
			];
		}

		if ( $is_logs ) {
			$commands[] = [
				'id'     => 'ctx-focus-log-files',
				'label'  => \__( 'Focus log file list', 'backupridge' ),
				'action' => 'focus-log-files-list',
			];
			$commands[] = [
				'id'     => 'ctx-copy-current-log',
				'label'  => \__( 'Copy current log to clipboard', 'backupridge' ),
				'action' => 'copy-current-log',
			];
		}

		/**
		 * Filters command palette entries for the BackupRidge admin UI.
		 *
		 * @since 1.23.0
		 *
		 * @param array<int, array<string, string>> $commands Palette commands.
		 * @param array<string, bool>               $screens  Active screen flags.
		 */
		return \apply_filters( 'backupridge_palette_commands', $commands, $screens );
	}

	/**
	 * Get dashboard summary data (last backup, schedule) for initial render.
	 *
	 * @return array<string, mixed> Dashboard data.
	 */
	private function get_dashboard_data(): array {
		$task_manager   = new \BackupRidge\Core\TaskManager();
		$result         = $task_manager->list_jobs( 1, 9999 );
		$jobs           = $result['jobs'];
		$running_job_id = null;
		// The running-job scan stays on the newest 10 jobs: an old orphaned 'running' record must
		// not open the active-backup panel. Only the last-backup selector looks at all jobs.
		foreach ( \array_slice( $jobs, 0, 10 ) as $job ) {
			if ( 'running' === ( $job['status'] ?? '' ) ) {
				$running_job_id = $job['id'] ?? null;
				break;
			}
		}
		$settings  = \get_option( 'backupridge_settings', [] );
		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		$next_run  = $scheduler ? $scheduler->get_next_run() : [ 'utc' => null, 'local' => null, 'local_display' => null ];
		$schedule  = [
			'enabled'   => ! empty( $settings['schedule_enabled'] ),
			'frequency' => $settings['schedule_frequency'] ?? 'backupridge_daily',
			'next_run'  => $next_run,
		];

		$cron_trigger_url = \function_exists( 'backupridge_get_cron_trigger_url' ) ? \backupridge_get_cron_trigger_url() : '';

		return [
			'last_backup'         => LastBackupSelector::select( $jobs ),
			'schedule'            => $schedule,
			'running_job_id'      => $running_job_id,
			'cron_trigger_url'    => $cron_trigger_url,
			'cron_trigger_key'    => \function_exists( 'backupridge_get_cron_trigger_key' ) ? \backupridge_get_cron_trigger_key() : '',
			'cron_trigger_header' => \function_exists( 'backupridge_cron_trigger_header' ) ? \backupridge_cron_trigger_header() : 'X-BackupRidge-Cron-Key',
		];
	}

	/**
	 * Get saved dashboard backup form preferences (components, destinations, note).
	 *
	 * Used to restore "What to back up", "Where to store", and "Note" on load.
	 *
	 * @return array{components: array<string, bool>, destinations: array<int, string>, note: string}
	 */
	private function get_dashboard_form_preferences(): array {
		$default_components   = [
			'database'        => true,
			'themes'          => true,
			'plugins'         => true,
			'mu_plugins'      => true,
			'uploads'         => true,
			'wp_content_other' => true,
			'wp_core'         => true,
		];
		$default_destinations = [ 'local' ];
		$option               = \get_option( 'backupridge_dashboard_form_preferences', [] );
		if ( ! \is_array( $option ) ) {
			return [
				'components'   => $default_components,
				'destinations' => $default_destinations,
				'note'         => '',
			];
		}
		$components = isset( $option['components'] ) && \is_array( $option['components'] )
			? $option['components']
			: $default_components;
		$components = \array_merge( $default_components, \array_intersect_key( $components, $default_components ) );
		foreach ( $components as $k => $v ) {
			$components[ $k ] = (bool) $v;
		}
		$destinations = isset( $option['destinations'] ) && \is_array( $option['destinations'] )
			? \array_values( \array_map( 'strval', $option['destinations'] ) )
			: $default_destinations;
		// Drop destinations that are not usable in this build (e.g. a Pro-typed provider after a
		$settings_saved = \get_option( 'backupridge_settings', [] );
		$providers      = \is_array( $settings_saved ) && isset( $settings_saved['storage_providers'] ) && \is_array( $settings_saved['storage_providers'] )
			? $settings_saved['storage_providers']
			: [];
		$usable_ids     = \array_keys( StorageManager::partition_providers_by_type( $providers )['usable'] );
		$destinations   = \array_values(
			\array_filter(
				$destinations,
				static function ( string $dest_id ) use ( $usable_ids ): bool {
					return 'local' === $dest_id || \in_array( $dest_id, $usable_ids, true );
				}
			)
		);
		if ( empty( $destinations ) ) {
			$destinations = $default_destinations;
		}
		$note = isset( $option['note'] ) && \is_string( $option['note'] )
			? \sanitize_text_field( $option['note'] )
			: '';
		return [
			'components'   => $components,
			'destinations' => $destinations,
			'note'         => $note,
		];
	}

	/**
	 * Get saved dashboard list preferences (filters, sort, per_page).
	 *
	 * Used to restore backup history filters, sort column/direction, and per-page on load.
	 *
	 * @return array{filters: array{status: array<int, string>, date_from: string, date_to: string, components: array<int, string>, storage: string}, sort: array{column: string, direction: string}, per_page: int}
	 */
	private function get_dashboard_list_preferences(): array {
		$default_filters      = [
			'status'        => [],
			'date_from'     => '',
			'date_to'       => '',
			'components'    => [],
			'storage'       => '',
			'show_fileless' => false,
		];
		$default_sort         = [
			'column'    => 'date',
			'direction' => 'desc',
		];
		$allowed_sort_columns = [ 'date', 'duration', 'size', 'status' ];
		$allowed_directions   = [ 'asc', 'desc' ];
		$allowed_per_page     = [ 10, 25, 50 ];

		$option = \get_option( 'backupridge_dashboard_list_preferences', [] );
		if ( ! \is_array( $option ) ) {
			return [
				'filters'  => $default_filters,
				'sort'     => $default_sort,
				'per_page' => 10,
			];
		}

		$filters = $default_filters;
		if ( isset( $option['filters'] ) && \is_array( $option['filters'] ) ) {
			$f = $option['filters'];
			if ( isset( $f['status'] ) && \is_array( $f['status'] ) ) {
				$filters['status'] = \array_values( \array_map( 'strval', \array_intersect( $f['status'], [ 'complete', 'running', 'failed', 'aborted' ] ) ) );
			}
			$filters['date_from'] = isset( $f['date_from'] ) && \is_string( $f['date_from'] ) ? \sanitize_text_field( $f['date_from'] ) : '';
			$filters['date_to']   = isset( $f['date_to'] ) && \is_string( $f['date_to'] ) ? \sanitize_text_field( $f['date_to'] ) : '';
			if ( isset( $f['components'] ) && \is_array( $f['components'] ) ) {
				$allowed_comp          = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
				$filters['components'] = \array_values( \array_map( 'strval', \array_intersect( $f['components'], $allowed_comp ) ) );
			}
			$filters['storage']       = isset( $f['storage'] ) && \is_string( $f['storage'] ) ? \sanitize_text_field( $f['storage'] ) : '';
			$filters['show_fileless'] = ! empty( $f['show_fileless'] );
		}

		$sort = $default_sort;
		if ( isset( $option['sort'] ) && \is_array( $option['sort'] ) ) {
			$col = $option['sort']['column'] ?? '';
			$dir = $option['sort']['direction'] ?? '';
			if ( \in_array( $col, $allowed_sort_columns, true ) ) {
				$sort['column'] = $col;
			}
			if ( \in_array( $dir, $allowed_directions, true ) ) {
				$sort['direction'] = $dir;
			}
		}

		$per_page = 10;
		if ( isset( $option['per_page'] ) && \in_array( (int) $option['per_page'], $allowed_per_page, true ) ) {
			$per_page = (int) $option['per_page'];
		}

		return [
			'filters'  => $filters,
			'sort'     => $sort,
			'per_page' => $per_page,
		];
	}

	/**
	 * Render dashboard page
	 *
	 * @return void
	 */
	public function render_dashboard(): void {
		$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir         = \backupridge_get_uploads_basedir();
			$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
		}

		$list_prefs              = $this->get_dashboard_list_preferences();
		$backupridge_ssr_history = [
			'jobs'        => [],
			'total'       => 0,
			'page'        => 1,
			'per_page'    => $list_prefs['per_page'],
			'total_pages' => 0,
		];
		if ( '' !== $backupridge_dir ) {
			\wp_mkdir_p( $backupridge_dir . '/logs' );
			\wp_mkdir_p( $backupridge_dir . '/locks' );
			$task_manager            = new \BackupRidge\Core\TaskManager();
			$log_manager             = new \BackupRidge\Progress\LogManager( $backupridge_dir . '/logs' );
			$lock_manager            = new \BackupRidge\Utils\LockManager( $backupridge_dir . '/locks' );
			$settings_manager        = new SettingsManager();
			$ajax_for_list           = new BackupListAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				\BackupRidge\Core\Plugin::get_job_queue_manager()
			);
			$backupridge_ssr_history = $ajax_for_list->get_backup_list_ssr(
				1,
				$list_prefs['per_page'],
				$list_prefs['filters'],
				$list_prefs['sort']['column'],
				$list_prefs['sort']['direction']
			);
		}

		require_once BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/dashboard.php';
	}

	/**
	 * Render settings page
	 *
	 * @return void
	 */
	public function render_settings(): void {
		require_once BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/settings.php';
	}

	/**
	 * Render the "Maximum archive size" field's runtime-cap disclosure (#1027):
	 * a user who sets this field to (say) 100 MB and finds much smaller parts in
	 * recent job logs has no in-UI path to learn that a runtime safety cap can
	 * and will override the value. When a fresh HostPerformanceProfile
	 * measurement shows recent backups ran narrower than the saved setting,
	 * this names the effective size, which evidence bound it (#989's basis
	 * phrases, shared via ArchiveOperationEstimator::close_fit_basis_phrase()
	 * so this and the job-log line can never describe the same fact
	 * differently), and the evidence's weight (measured close throughput,
	 * observation count, last-observed date, #1008 item 3). Nothing renders
	 * once the saved setting has already caught up, or before any measurement
	 * exists.
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public static function render_archive_max_size_disclosure(): void {
		$effective = \BackupRidge\Utils\HostPerformanceProfile::get_fresh_effective_archive_max_size_mb();
		if ( null === $effective ) {
			return;
		}
		$settings   = ( new SettingsManager() )->get_all();
		$configured = (int) ( $settings['archive_max_size_mb'] ?? 0 );
		if ( $configured <= 0 || $effective >= $configured ) {
			return;
		}

		$close_rate   = \BackupRidge\Utils\HostPerformanceProfile::get_close_seconds_per_mb();
		$sample_count = \BackupRidge\Utils\HostPerformanceProfile::get_close_seconds_per_mb_sample_count();
		$last_date    = \BackupRidge\Utils\HostPerformanceProfile::get_summary()['close_seconds_per_mb_updated'] ?? null;
		if ( null === $close_rate || $sample_count <= 0 || null === $last_date ) {
			// No evidence to cite yet -- the effective value alone (with no "why") would
			// raise more questions than it answers.
			return;
		}

		$basis        = \BackupRidge\Utils\HostPerformanceProfile::get_fresh_effective_archive_max_size_mb_basis()
			?? \BackupRidge\Utils\ArchiveOperationEstimator::CLOSE_FIT_BASIS_PACING_SLICE;
		$basis_phrase = \BackupRidge\Utils\ArchiveOperationEstimator::close_fit_basis_phrase( $basis );

		$message = \sprintf(
			/* translators: 1: effective part size in MB, 2: reason phrase naming the evidence basis, 3: measured close throughput in seconds per MB, 4: number of observations, 5: date of the most recent one. */
			\_n(
				'Recent backups ran at ~%1$d MB parts, capped because %2$s (measured close throughput %3$.2f s/MB, %4$d observation, last on %5$s).',
				'Recent backups ran at ~%1$d MB parts, capped because %2$s (measured close throughput %3$.2f s/MB, %4$d observations, last on %5$s).',
				$sample_count,
				'backupridge'
			),
			$effective,
			$basis_phrase,
			$close_rate,
			$sample_count,
			$last_date
		);
		?>
		<p class="backupridge-form-group__help backupridge-archive-max-size-disclosure">
			<?php echo \esc_html( $message ); ?>
			<a href="<?php echo \esc_url( \admin_url( 'admin.php?page=backupridge-logs' ) ); ?>"><?php \esc_html_e( 'Details', 'backupridge' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Render the host-profile panel (#1027): every HostPerformanceProfile
	 * learned scalar with its value, observation count, last-updated date, and
	 * staleness, plus a "Reset measured host profile" button -- the recovery
	 * affordance an operator who suspects the profile was polluted by an
	 * anomalous episode (e.g. #1008's field case) did not have short of
	 * waiting out the 45-day staleness horizon.
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public static function render_host_profile_panel(): void {
		$profile = \BackupRidge\Utils\HostPerformanceProfile::get_summary();

		$seconds_value = static function ( $seconds ) {
			return null === $seconds ? null : \sprintf(
				/* translators: %d: seconds. */
				\__( '%d seconds', 'backupridge' ),
				(int) \round( (float) $seconds )
			);
		};

		$rows = [
			[
				'label'   => \__( 'Kill window', 'backupridge' ),
				'value'   => $seconds_value( $profile['kill_window_seconds'] ),
				'count'   => (int) $profile['kill_window_sample_count'],
				'updated' => $profile['kill_window_updated'],
				'fresh'   => (bool) $profile['kill_window_fresh'],
			],
			[
				'label'   => \__( 'Tolerated window', 'backupridge' ),
				'value'   => $seconds_value( $profile['tolerated_window_seconds'] ),
				'count'   => (int) $profile['tolerated_window_sample_count'],
				'updated' => $profile['tolerated_window_updated'],
				'fresh'   => (bool) $profile['tolerated_window_fresh'],
			],
			[
				'label'   => \__( 'Archive close throughput', 'backupridge' ),
				'value'   => null === $profile['close_seconds_per_mb'] ? null : \sprintf(
					/* translators: %.2f: seconds per MB. */
					\__( '%.2f s/MB', 'backupridge' ),
					(float) $profile['close_seconds_per_mb']
				),
				'count'   => (int) $profile['close_seconds_per_mb_sample_count'],
				'updated' => $profile['close_seconds_per_mb_updated'],
				'fresh'   => null !== $profile['close_seconds_per_mb'],
			],
			[
				'label'   => \__( 'File archiving rate', 'backupridge' ),
				'value'   => null === $profile['files_per_minute'] ? null : \sprintf(
					/* translators: %s: files per minute. */
					\__( '%s files/min', 'backupridge' ),
					\number_format_i18n( $profile['files_per_minute'], 1 )
				),
				'count'   => (int) $profile['files_per_minute_sample_count'],
				'updated' => $profile['files_per_minute_updated'],
				'fresh'   => null !== $profile['files_per_minute'],
			],
			[
				'label'   => \__( 'Slice survival rate', 'backupridge' ),
				'value'   => null === $profile['slice_survival_rate'] ? null : \sprintf( '%s%%', \number_format_i18n( $profile['slice_survival_rate'] * 100, 0 ) ),
				'count'   => (int) $profile['slice_survival_rate_sample_count'],
				'updated' => $profile['slice_survival_rate_updated'],
				'fresh'   => null !== $profile['slice_survival_rate'],
			],
			[
				'label'   => \__( 'Loopback (self-request)', 'backupridge' ),
				'value'   => $profile['loopback_status'],
				'count'   => null,
				'updated' => $profile['loopback_status_updated'],
				'fresh'   => (bool) $profile['loopback_known_good'],
			],
			[
				'label'   => \__( 'Effective archive part size', 'backupridge' ),
				'value'   => null === $profile['effective_archive_max_size_mb'] ? null : \sprintf(
					/* translators: %d: megabytes. */
					\__( '%d MB', 'backupridge' ),
					(int) $profile['effective_archive_max_size_mb']
				),
				'count'   => (int) $profile['effective_archive_max_size_mb_sample_count'],
				'updated' => $profile['effective_archive_max_size_mb_updated'],
				'fresh'   => null !== $profile['effective_archive_max_size_mb'],
			],
		];
		?>
		<table class="widefat backupridge-host-profile-table">
			<thead>
				<tr>
					<th scope="col"><?php \esc_html_e( 'Measurement', 'backupridge' ); ?></th>
					<th scope="col"><?php \esc_html_e( 'Value', 'backupridge' ); ?></th>
					<th scope="col"><?php \esc_html_e( 'Observations', 'backupridge' ); ?></th>
					<th scope="col"><?php \esc_html_e( 'Last updated', 'backupridge' ); ?></th>
					<th scope="col"><?php \esc_html_e( 'Status', 'backupridge' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo \esc_html( $row['label'] ); ?></td>
					<td><?php echo \esc_html( $row['value'] ?? \__( 'Not yet measured', 'backupridge' ) ); ?></td>
					<td><?php echo \esc_html( null !== $row['count'] && $row['count'] > 0 ? \number_format_i18n( $row['count'] ) : '—' ); ?></td>
					<td><?php echo \esc_html( $row['updated'] ?? \__( 'Never', 'backupridge' ) ); ?></td>
					<td>
						<?php if ( null === $row['value'] ) : ?>
							<?php \esc_html_e( 'None', 'backupridge' ); ?>
						<?php elseif ( $row['fresh'] ) : ?>
							<?php \esc_html_e( 'Fresh', 'backupridge' ); ?>
						<?php else : ?>
							<?php \esc_html_e( 'Stale', 'backupridge' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<button type="button" id="backupridge-reset-host-profile-btn" class="backupridge-btn backupridge-btn--secondary">
			<?php \esc_html_e( 'Reset measured host profile', 'backupridge' ); ?>
		</button>
		<p class="backupridge-form-group__help">
			<?php \esc_html_e( 'Clears every measurement above so the next backups re-learn this host from scratch. Use this if a temporary problem (a one-off overload, a hosting change) has pinned these values to something no longer accurate.', 'backupridge' ); ?>
		</p>
		<?php
	}

	/**
	 * Render storage page
	 *
	 * @return void
	 */
	public function render_storage(): void {
		require_once BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/storage.php';
	}

	/**
	 * Render logs page
	 *
	 * @return void
	 */
	public function render_logs(): void {
		require_once BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/logs.php';
	}

	/**
	 * Get JavaScript translations
	 *
	 *
	 * @return array<string, string>
	 */
	private function get_js_translations(): array {
		return [
			'saving'           => \__( 'Saving...', 'backupridge' ),
			'saved'            => \__( 'Settings saved successfully.', 'backupridge' ),
			'error'            => \__( 'An error occurred.', 'backupridge' ),
			'confirmDelete'    => \__( 'Are you sure you want to delete this backup?', 'backupridge' ),
			'confirmStop'      => \__( 'Are you sure you want to stop this backup?', 'backupridge' ),
			'unsavedChanges'   => \__( 'You have unsaved changes. Are you sure you want to leave?', 'backupridge' ),
			'backupStarted'    => \__( 'Backup started successfully.', 'backupridge' ),
			'backupStopped'    => \__( 'Backup stopped.', 'backupridge' ),
			/* translators: Guidance shown after the user cancels a running backup. */
			'backupStoppedGuidance' => \__( 'Backup stopped. When you are ready, start a new backup or review Backup History below.', 'backupridge' ),
			'logCopiedToClipboard'  => \__( 'Log copied to clipboard.', 'backupridge' ),
			'logCopyNothingToCopy'  => \__( 'No log lines to copy. Load a log or adjust your filters.', 'backupridge' ),
			'logCopyFailed'         => \__( 'Could not copy to clipboard.', 'backupridge' ),
			'copied'                => \__( 'Copied!', 'backupridge' ),
			/* translators: Label before the name of the selected performance preset (Settings). */
			'performancePresetActivePrefix' => \__( 'Currently using:', 'backupridge' ),
			'connectionTested' => \__( 'Connection test successful.', 'backupridge' ),
			'connectionFailed' => \__( 'Connection test failed.', 'backupridge' ),
			'logPrefix'        => \__( 'Log:', 'backupridge' ),
			'logLinesLabel'    => \__( 'lines', 'backupridge' ),
			'loadingLog'       => \__( 'Loading log...', 'backupridge' ),
			'loadingBackups'   => \__( 'Loading backups...', 'backupridge' ),
			'failedToLoadBackups'       => \__( 'Failed to load backups.', 'backupridge' ),
			'failedToLoadBackupHistory' => \__( 'Failed to load backup history.', 'backupridge' ),
			'noLogEntriesMatch' => \__( 'No log entries match the filter.', 'backupridge' ),
			'selectLogFile'    => \__( 'Select a log file to view', 'backupridge' ),
			'failedToLoadLog'  => \__( 'Failed to load log.', 'backupridge' ),
			/* translators: Confirmation before deleting a backup log file from disk. */
			'logDeleteConfirm' => \__( 'Delete this log file from the server? This cannot be undone.', 'backupridge' ),
			'logDeleted'       => \__( 'Log file deleted.', 'backupridge' ),
			'bundleCopied'     => \__( 'Support bundle copied to clipboard.', 'backupridge' ),
			'backupLogEmpty'   => \__( 'No log lines found for this backup.', 'backupridge' ),
			'logLoadReloadHint' => \__( 'Reload this page and try again if you were logged out during restore.', 'backupridge' ),
			'ajaxNotAvailable' => \__( 'AJAX functionality not available.', 'backupridge' ),
			/* translators: Shown as an info toast when an AJAX request is still pending after 15 seconds. */
			'ajaxTakingLong'   => \__( 'This is taking longer than usual. Please wait…', 'backupridge' ),
			/* translators: Error when a fetch() request aborts due to timeout (Settings and other fetch helpers). */
			'requestFetchTimeout' => \__( 'Request timed out. Please try again.', 'backupridge' ),
			'dbTablesLoadFailed' => \__( 'Could not load table list.', 'backupridge' ),
			/* translators: Used for aria-label on table name chips (Settings → Database exclusions). */
			'dbTableAddToExclusions' => \__( 'Add to exclusions', 'backupridge' ),
			/* translators: 1: number of names returned, 2: total tables in the database. */
			'dbTablesListingPartial' => \__( 'Listing shows %1$d of %2$d table names.', 'backupridge' ),
			/* translators: 1: initial line cap, 2: total filtered log lines. */
			'logLinesTruncatedNote' => \__( 'Showing first %1$d of %2$d lines for performance. Use the button below to load the rest.', 'backupridge' ),
			/* translators: %d: number of log lines. */
			'logShowAllLines'  => \__( 'Show all %d lines', 'backupridge' ),
			'refreshFailed'    => \__( 'Failed to refresh log list.', 'backupridge' ),
			'resumptions_continuing' => \__( 'continuing', 'backupridge' ),

			// Dashboard: duration column (backup history) — translators control unit suffixes.
			/* translators: Backup duration when under one second. */
			'duration_less_than_one_second' => \__( '<1s', 'backupridge' ),
			/* translators: %d: number of seconds */
			'duration_format_seconds'       => \__( '%ds', 'backupridge' ),
			/* translators: 1: minutes, 2: seconds */
			'duration_format_min_sec'       => \__( '%1$dm %2$ds', 'backupridge' ),

			// Common action labels (used in aria-label, titles, and buttons).
			'edit'             => \__( 'Edit', 'backupridge' ),
			'delete'           => \__( 'Delete', 'backupridge' ),
			'pin'              => \__( 'Pin (keep forever)', 'backupridge' ),
			'unpin'            => \__( 'Unpin', 'backupridge' ),
			'pinned_badge'     => \__( 'Pinned', 'backupridge' ),
			'encrypted_badge'  => \__( 'Encrypted', 'backupridge' ),
			'encrypted_badge_title'         => \__( 'Backup archives are encrypted.', 'backupridge' ),
			'encrypted_badge_blocked_title' => \__( 'Encrypted backup. Restoring it requires BackupRidge Pro.', 'backupridge' ),
			'encrypted_restore_requires_pro' => \__( 'This backup is encrypted. Restoring it requires BackupRidge Pro.', 'backupridge' ),
			'encrypted_download_key'        => \__( 'Download encryption key', 'backupridge' ),
			'pin_failed_toast' => \__( 'Could not update pin state.', 'backupridge' ),
			'delete_pinned_confirm' => \__( 'This backup is pinned (kept forever). Delete it anyway?', 'backupridge' ),
			'download'         => \__( 'Download', 'backupridge' ),
			'restore'          => \__( 'Restore', 'backupridge' ),
			'stop'             => \__( 'Stop', 'backupridge' ),
			'cancel'           => \__( 'Cancel', 'backupridge' ),
			'close'            => \__( 'Close', 'backupridge' ),
			'continue'         => \__( 'Continue', 'backupridge' ),
			'retry'            => \__( 'Retry', 'backupridge' ),
			'retryNewBackup'   => \__( 'Retry (new backup)', 'backupridge' ),
			'retryOffsiteUpload'        => \__( 'Retry offsite upload', 'backupridge' ),
			'retryOffsiteUploadStarted' => \__( 'Offsite upload restarted', 'backupridge' ),
			'retryOffsiteUploadFailed'  => \__( 'Could not restart the offsite upload.', 'backupridge' ),
			'verify'                    => \__( 'Verify', 'backupridge' ),
			'verifyBackup'              => \__( 'Verify backup', 'backupridge' ),
			'verifying'                 => \__( 'Verifying…', 'backupridge' ),
			'verifySuccess'             => \__( 'Backup verified: archive parts intact.', 'backupridge' ),
			'verifyRequestFailed'       => \__( 'Could not verify this backup.', 'backupridge' ),
			'viewLog'          => \__( 'View Log', 'backupridge' ),
			'actions'          => \__( 'Actions', 'backupridge' ),
			'testConnection'   => \__( 'Test Connection', 'backupridge' ),
			'typeLabel'         => \__( 'Type:', 'backupridge' ),
			'pathLabel'         => \__( 'Path:', 'backupridge' ),
			'connected'        => \__( 'Connected', 'backupridge' ),
			'unavailable'      => \__( 'Unavailable', 'backupridge' ),
			/* translators: %s: storage service name, e.g. OneDrive */
			'needsReconnect'   => \__( '%s needs to be reconnected', 'backupridge' ),
			'notTested'        => \__( 'Not tested', 'backupridge' ),
			'noFiles'          => \__( 'No files', 'backupridge' ),
			'noFilesFoundInComponents' => \__( 'No files found in selected components', 'backupridge' ),
			'continueCheckpoint' => \__( 'Continue from checkpoint', 'backupridge' ),
			'view'             => \__( 'View', 'backupridge' ),
			/* translators: %d: number of archive parts */
			'downloadAllParts' => \__( 'Download All (%d parts)', 'backupridge' ),
			/* translators: %d: part number */
			'downloadPartN'    => \__( 'Download Part %d', 'backupridge' ),
			'part'             => \__( 'Part', 'backupridge' ),

			// Restore/upload strings currently used in JS with fallbacks.
			'upload_zip_file'            => \__( 'Upload ZIP file', 'backupridge' ),
			'restore_from_uploaded_file' => \__( 'Restore from uploaded file', 'backupridge' ),
			/* translators: shown after a restore archive is uploaded */
			'file_uploaded_start_restore' => \__( 'File uploaded. You can start restore.', 'backupridge' ),
			'loading'                    => \__( 'Loading...', 'backupridge' ),
			'downloadPreparing'          => \__( 'Preparing download…', 'backupridge' ),

			// Restore modal UX (progress, stuck detection, completion).
			'restoreHeartbeatStale'      => \__( 'We haven’t received a restore update recently. The restore may still be running. Check the restore log before trying again.', 'backupridge' ),
			'restoreStuckSlow'           => \__( 'Restore is taking longer than expected. It may still be running.', 'backupridge' ),
			'restoreStuckLog'            => \__( 'Check your server error log or the JSON status file under wp-content/uploads/backupridge/ (restore-status-*.json).', 'backupridge' ),
			'restoreCompletedWithWarnings' => \__( 'Completed with warnings', 'backupridge' ),
			'restoreCompletedSuccess'    => \__( 'Restore completed successfully', 'backupridge' ),
			/* translators: Shown after restore when the user opted in to a pre-restore database export. */
			'restoreCompletionPreSnapshotNote' => \__( 'A safety copy of your database was saved on the server as a SQL file in the BackupRidge folder. It does not appear in Backup History.', 'backupridge' ),

			// URL Search & Replace (#718).
			/* translators: 1: best-effort old URL, 2: current site URL. */
			'restoreUrlMismatchPrompt' => \__( "We couldn't confirm this backup's original URL. If it came from %1\$s, replace it with %2\$s below.", 'backupridge' ),
			'search_replace_success'    => \__( 'URLs replaced.', 'backupridge' ),
			'search_replace_failed'     => \__( 'Search & replace failed.', 'backupridge' ),
			/* translators: %d: number of replacements made. */
			'search_replace_done_count' => \__( '%d replacements made.', 'backupridge' ),

			// Storage modal (dynamic title on step 2).
			'storageModalAdd'       => \__( 'Add Storage Provider', 'backupridge' ),
			/* translators: %s: provider display name (e.g. Amazon S3). */
			'storageModalConfigure' => \__( 'Configure %s', 'backupridge' ),
			/* translators: %s: user-defined storage destination name. */
			'storageModalEdit'      => \__( 'Edit %s', 'backupridge' ),
			'scheduleStorageRequired' => \__( 'Select at least one storage destination for scheduled backups.', 'backupridge' ),
			'providerUnavailableBadge'         => \__( 'Unavailable', 'backupridge' ),
			'providerKeyMismatchBadge'         => \__( 'Key mismatch', 'backupridge' ),
			'providerUnavailableHint'          => \__( 'Unavailable — test connection to re-enable', 'backupridge' ),
			'providerKeyMismatchHint'          => \__( 'Encryption key mismatch — re-enter credentials to re-enable', 'backupridge' ),
			'providerUnavailableSelectedHint'  => \__( 'Unavailable — uncheck to remove it from the schedule, or test connection to re-enable', 'backupridge' ),
			'providerKeyMismatchSelectedHint'  => \__( 'Encryption key mismatch — uncheck to remove it from the schedule, or re-enter credentials to re-enable', 'backupridge' ),

			// Remote storage scan (#458): per-provider, read-only listing of remote archive groups
			// this site's history does not track. Named for what a user rebuilding a site is
			// looking for ("find my backups"), not for the maintenance concept it started as —
			// this is the entry point of the disaster-recovery flow (#716).
			'scanForOrphans'          => \__( 'Find backups in this storage', 'backupridge' ),
			'requiresProBadge'        => \__( 'Requires Pro', 'backupridge' ),
			'requiresProCardHint'     => \__( 'This destination was set up with BackupRidge Pro. It is inactive here and backups are not sent to it. You can remove it, or reinstall BackupRidge Pro to use it again.', 'backupridge' ),
			'backupWarningsPrefix'    => \__( 'Backup started, with a warning:', 'backupridge' ),
			'scanningOrphans'         => \__( 'Searching…', 'backupridge' ),
			'orphanScanFailed'        => \__( 'Scan failed.', 'backupridge' ),
			'noOrphansFound'          => \__( 'No backups found here that are missing from your history.', 'backupridge' ),
			/* translators: %d: number of backup archive groups found in the storage that this site's history does not track. */
			'orphanGroupsFound'       => \__( 'Found %d backup(s) not in your history.', 'backupridge' ),
			'orphanColGroup'          => \__( 'Backup', 'backupridge' ),
			'orphanColClass'          => \__( 'Status', 'backupridge' ),
			'orphanColParts'          => \__( 'Parts', 'backupridge' ),
			'orphanColSize'           => \__( 'Size', 'backupridge' ),
			'orphanColModified'       => \__( 'Modified', 'backupridge' ),
			'orphanClassInFlight'     => \__( 'In progress', 'backupridge' ),
			'orphanClassForeign'      => \__( 'Another site', 'backupridge' ),
			'orphanClassFailedRun'    => \__( 'Failed run', 'backupridge' ),
			'orphanClassPartialUpload' => \__( 'Incomplete upload', 'backupridge' ),
			'orphanClassPurgedJob'    => \__( 'Not in this site\'s history', 'backupridge' ),

			// Per-row hint explaining why a scanned backup can or cannot be added (#462/#716).
			'orphanHintInFlight'      => \__( 'Still uploading — wait for it to finish.', 'backupridge' ),
			'orphanHintForeign'       => \__( 'The name does not match this site\'s backups.', 'backupridge' ),
			'orphanHintFailedRun'     => \__( 'Left over from a backup that failed.', 'backupridge' ),
			'orphanHintPartialUpload' => \__( 'Part of this backup is missing, so it cannot be restored.', 'backupridge' ),
			'orphanHintPurgedJob'     => \__( 'A complete backup of this site. Add it to restore from it.', 'backupridge' ),

			// Adopt / re-attach a remote backup into Backup History (#462) — the disaster-recovery
			// path of #716: this is how a rebuilt site makes its remote backups restorable.
			'orphanAdopt'             => \__( 'Add to Backup History', 'backupridge' ),
			'orphanAdopting'          => \__( 'Adding…', 'backupridge' ),
			'orphanAdopted'           => \__( 'Backup added to Backup History.', 'backupridge' ),
			'orphanAdoptFailed'       => \__( 'Could not add this backup.', 'backupridge' ),
			'orphanAdoptRetentionConfirm' => \__( 'Adding this backup exceeds your retention limit. Add it anyway?', 'backupridge' ),

			// Remote orphan per-group delete (#459).
			'orphanDelete'            => \__( 'Delete', 'backupridge' ),
			'orphanDeleteConfirm'     => \__( 'Delete this orphaned file group? This cannot be undone.', 'backupridge' ),
			'orphanDeleted'           => \__( 'Orphaned files deleted.', 'backupridge' ),
			'orphanDeleteFailed'      => \__( 'Delete failed.', 'backupridge' ),

			// Bulk reclaim of leftover remote backups (#1424).
			'orphanPruneAll'          => \__( 'Delete all leftover backups…', 'backupridge' ),
			/* translators: 1: number of leftover backups, 2: space they occupy */
			'orphanPruneConfirm'      => \__( 'Delete %1$d leftover backup(s), freeing about %2$s? Backups you pinned or chose to ignore are kept. This cannot be undone.', 'backupridge' ),
			'orphanPruneNothing'      => \__( 'Nothing here can be safely deleted.', 'backupridge' ),
			'orphanPruneFailed'       => \__( 'Could not delete leftover backups.', 'backupridge' ),

			// Ignore/dismiss action for detected orphans (#460).
			'ignoreOrphanGroup'       => \__( 'Ignore', 'backupridge' ),
			'orphanGroupIgnored'      => \__( 'Orphan group ignored. It will no longer appear in scan results.', 'backupridge' ),
			'orphanIgnoreFailed'      => \__( 'Failed to ignore orphan group.', 'backupridge' ),

			// Local temp directory listing + manual reclaim (#621).
			'tempDirsScan'            => \__( 'Scan temporary files', 'backupridge' ),
			'tempDirsScanning'        => \__( 'Scanning…', 'backupridge' ),
			'tempDirsScanFailed'      => \__( 'Could not read the temporary files directory.', 'backupridge' ),
			'tempDirsNone'            => \__( 'No temporary files left over. Nothing to reclaim.', 'backupridge' ),
			/* translators: 1: number of leftover directories, 2: human-readable reclaimable size, e.g. "412 MB". */
			'tempDirsFound'           => \__( 'Found %1$d leftover director(ies); %2$s can be reclaimed now.', 'backupridge' ),
			'tempDirsColName'         => \__( 'Directory', 'backupridge' ),
			'tempDirsColState'        => \__( 'Status', 'backupridge' ),
			'tempDirsColSize'         => \__( 'Size', 'backupridge' ),
			'tempDirsColModified'     => \__( 'Last written', 'backupridge' ),
			'tempDirsStateInUse'      => \__( 'In use', 'backupridge' ),
			'tempDirsStateRecent'     => \__( 'Recently written', 'backupridge' ),
			'tempDirsStateOrphaned'   => \__( 'Leftover', 'backupridge' ),
			'tempDirsDelete'          => \__( 'Delete', 'backupridge' ),
			'tempDirsDeleteConfirm'   => \__( 'Delete this leftover directory and everything in it? This cannot be undone.', 'backupridge' ),
			'tempDirsDeleted'         => \__( 'Temporary files deleted.', 'backupridge' ),
			'tempDirsDeleteFailed'    => \__( 'Delete failed.', 'backupridge' ),

			// Toast close (aria-label); same English word as dismissToast for screen readers.
			'dismissToast'     => \__( 'Dismiss', 'backupridge' ),
			'upload_archive_file' => \__( 'Upload backup archive...', 'backupridge' ),

			// Backup phase labels (progress + dashboard running bar).
			'phase_init'     => \__( 'Initializing', 'backupridge' ),
			'phase_db'       => \__( 'Backing up database', 'backupridge' ),
			'phase_files'    => \__( 'Backing up files', 'backupridge' ),
			'phase_archive'  => \__( 'Creating archive', 'backupridge' ),
			'phase_upload'   => \__( 'Uploading', 'backupridge' ),
			'phase_finalize' => \__( 'Finalizing', 'backupridge' ),
			'phase_complete' => \__( 'Complete', 'backupridge' ),

			// Progress panel (ETA, tooltips, live region).
			'progress_eta_completed'        => \__( 'Completed', 'backupridge' ),
			'progress_eta_almost_done'      => \__( 'Almost done', 'backupridge' ),
			'progress_eta_calculating'        => \__( 'Calculating...', 'backupridge' ),
			/* translators: 1: duration such as "~14m", 2: current phase label such as "Uploading" */
			'progress_eta_phase_format'      => \__( '%1$s left in %2$s', 'backupridge' ),
			'progress_eta_based_on_speed'     => \__( 'Based on file-processing throughput this phase; may vary.', 'backupridge' ),
			'progress_eta_based_on_upload_speed' => \__( 'Based on recent upload throughput to remote destinations; may vary.', 'backupridge' ),
			'progress_eta_last_estimate'      => \__( 'Last estimate; awaiting fresh data.', 'backupridge' ),
			'progress_eta_will_appear'        => \__( 'ETA will appear once enough data is available.', 'backupridge' ),
			// #1081: distinguish a genuinely stalled/degraded backup from ordinary "still
			// gathering evidence" -- both used to render as an identical "Calculating..." shrug.
			'progress_eta_degraded'           => \__( 'Running slower than usual', 'backupridge' ),
			'progress_eta_degraded_title'     => \__( 'Throughput has dropped; the backup is continuing but taking longer than typical.', 'backupridge' ),
			'progress_speed_avg_title'      => \__( 'Average speed since backup started.', 'backupridge' ),
			'progress_speed_upload_title'   => \__( 'Current upload speed.', 'backupridge' ),
			/* translators: 1: parts uploaded, 2: total parts, 3: data uploaded, 4: total data */
			'progress_uploaded_format'      => \__( '%1$d / %2$d parts · %3$s / %4$s', 'backupridge' ),
			/* translators: 1: current destination number, 2: total destinations, 3: destination label, 4: parts uploaded to this destination, 5: total parts for this destination, 6: parts uploaded across every destination, 7: total parts across every destination */
			'progress_uploaded_destination_format' => \__( 'Destination %1$d of %2$d (%3$s) · %4$d / %5$d parts · %6$d / %7$d total', 'backupridge' ),
			'progress_destinations_show'     => \__( 'Show destination breakdown', 'backupridge' ),
			'progress_destinations_hide'     => \__( 'Hide destination breakdown', 'backupridge' ),
			'progress_destination_pending'   => \__( 'Waiting…', 'backupridge' ),
			/* translators: %s: duration such as "3m" or "1h 5m" */
			'progress_destination_done_in'   => \__( 'done in %s', 'backupridge' ),
			'progress_destination_failed'    => \__( 'Failed', 'backupridge' ),
			/* translators: %s: destination label */
			'announcer_destination_complete' => \__( '%s destination complete.', 'backupridge' ),
			/* translators: %s: destination label */
			'announcer_destination_failed'   => \__( '%s destination failed.', 'backupridge' ),
			'progress_resumptions_frequent' => \__( 'Frequent resumptions are normal for large backups.', 'backupridge' ),
			'announcer_backup_complete'     => \__( 'Backup complete.', 'backupridge' ),
			/* translators: 1: phase label, 2: percentage */
			'announcer_phase_percent'       => \__( '%1$s, %2$d percent complete.', 'backupridge' ),

			// Dashboard: network / polling toasts.
			'session_expired_login'     => \__( 'Session expired. Please log in again.', 'backupridge' ),
			'connection_lost_retrying'  => \__( 'Connection lost. Retrying…', 'backupridge' ),
			'connection_problem_retrying' => \__( 'Connection problem. Retrying…', 'backupridge' ),

			// Bulk history actions.
			'bulk_delete_partial' => \__( 'Some selected backups could not be deleted.', 'backupridge' ),
			'bulk_delete_success' => \__( 'Selected backups deleted.', 'backupridge' ),

			// Last-backup status bar (schedule + archives).
			'schedule_invalid_time'   => \__( '(invalid time)', 'backupridge' ),
			'schedule_pending'        => \__( '(pending schedule)', 'backupridge' ),
			'schedule_not_scheduled'  => \__( 'Not scheduled', 'backupridge' ),
			'schedule_next_run_disabled' => \__( 'Disabled', 'backupridge' ),
			'last_backup_status_successful' => \__( 'Successful', 'backupridge' ),
			'archive_count_one'       => \__( '1 archive', 'backupridge' ),
			/* translators: %d: number of archives */
			'archive_count_many'      => \__( '%d archives', 'backupridge' ),

			// Discover / queue / backup flow toasts.
			'scanning_backups' => \__( 'Searching…', 'backupridge' ),
			/* translators: %d: number of local backups found that are not yet in Backup History */
			'local_scan_found'          => \__( 'Found %d backup(s) not in your history.', 'backupridge' ),
			'local_scan_none_found'     => \__( 'No backups found here that are not already in your history.', 'backupridge' ),
			'local_scan_col_backup'     => \__( 'Backup', 'backupridge' ),
			'local_scan_col_modified'   => \__( 'Modified', 'backupridge' ),
			'local_scan_col_parts'      => \__( 'Parts', 'backupridge' ),
			'local_scan_col_size'       => \__( 'Size', 'backupridge' ),
			'local_scan_badge_foreign'  => \__( 'Different site', 'backupridge' ),
			'local_scan_register'         => \__( 'Add to Backup History', 'backupridge' ),
			'local_scan_register_foreign' => \__( 'Adopt from another site…', 'backupridge' ),
			'local_scan_registering'      => \__( 'Adding…', 'backupridge' ),
			'local_scan_registered'       => \__( 'Backup added to Backup History.', 'backupridge' ),
			'local_scan_register_failed'  => \__( 'Could not add this backup.', 'backupridge' ),
			'local_scan_register_confirm' => \__( 'This backup does not match this site\'s name. Adopt it anyway?', 'backupridge' ),
			'backup_queued'         => \__( 'Backup queued.', 'backupridge' ),
			/* translators: %d: queue position */
			'backup_queued_position' => \__( 'Backup queued (position %d).', 'backupridge' ),
			'backup_queued_next_step' => \__( 'It starts automatically when the backup ahead of it finishes. If that backup looks stuck, stop it in Backup History below.', 'backupridge' ),
			'continue_started'       => \__( 'Continue started', 'backupridge' ),
			'continue_failed'        => \__( 'Continue failed', 'backupridge' ),
			'retry_started'          => \__( 'Retry started', 'backupridge' ),
			'retry_failed'           => \__( 'Retry failed', 'backupridge' ),
			'stop_requested'         => \__( 'Stop requested', 'backupridge' ),
			'stop_failed'            => \__( 'Stop failed', 'backupridge' ),
			'backup_started_toast'   => \__( 'Backup started', 'backupridge' ),
			'invalid_form_data'      => \__( 'Invalid form data.', 'backupridge' ),
			'select_one_component'   => \__( 'Please select at least one component to back up.', 'backupridge' ),
			'starting_ellipsis'      => \__( 'Starting...', 'backupridge' ),
			'compression_level_none' => \__( 'None (store only)', 'backupridge' ),
			'compression_level_fast' => \__( 'Fast', 'backupridge' ),
			'compression_level_balanced' => \__( 'Balanced', 'backupridge' ),
			'compression_level_high' => \__( 'High', 'backupridge' ),
			'compression_level_maximum' => \__( 'Maximum', 'backupridge' ),
			'start_backup'           => \__( 'Start Backup', 'backupridge' ),
			'starting_backup_ellipsis' => \__( 'Starting backup...', 'backupridge' ),
			'backup_in_progress_title' => \__( 'Backup in Progress', 'backupridge' ),
			'backup_complete_title'    => \__( 'Backup Complete', 'backupridge' ),
			'backup_complete_warnings_title' => \__( 'Backup Complete with Warnings', 'backupridge' ),
			'backup_complete_warnings_notice' => \__( 'Backup completed, but not every destination received it. Check the job log before relying on this backup.', 'backupridge' ),
			'backup_complete_warnings_failed_prefix' => \__( 'Failed destinations:', 'backupridge' ),
			'backup_failed_title'      => \__( 'Backup Failed', 'backupridge' ),
			'stop_backup'            => \__( 'Stop Backup', 'backupridge' ),
			'progress_could_not_save' => \__( 'Progress could not be saved; backup is still running. Status will update shortly.', 'backupridge' ),
			'backup_stopped_by_user' => \__( 'Backup stopped by user', 'backupridge' ),
			'stopping_ellipsis'      => \__( 'Stopping...', 'backupridge' ),
			'panel_dismiss'          => \__( 'Dismiss', 'backupridge' ),

			// Download modal / pagination.
			'download_title_prefix' => \__( 'Download:', 'backupridge' ),
			'total_label'           => \__( 'Total:', 'backupridge' ),
			/* translators: 1: first row number, 2: last row number, 3: total count */
			'pagination_showing'    => \__( 'Showing %1$d–%2$d of %3$d backups', 'backupridge' ),

			// Download toasts (used with t() fallbacks in dashboard JS).
			'downloadPreparingSlow' => \__( 'Download is taking longer than usual. If nothing starts, try "Download All Individually".', 'backupridge' ),
			'downloadNoFiles'         => \__( 'No files available to download.', 'backupridge' ),
			'downloadAllStarted'      => \__( 'All downloads started.', 'backupridge' ),

			// Storage provider type labels (filter dropdown).
			'storage_type_local'    => \__( 'Local', 'backupridge' ),
			'storage_type_ftp'      => \__( 'FTP', 'backupridge' ),
			'storage_type_sftp'     => \__( 'SFTP', 'backupridge' ),
			'storage_type_s3'       => \__( 'Amazon S3', 'backupridge' ),
			'storage_type_r2'       => \__( 'Cloudflare R2', 'backupridge' ),
			'storage_type_gdrive'   => \__( 'Google Drive', 'backupridge' ),
			'storage_type_dropbox'  => \__( 'Dropbox', 'backupridge' ),
			'storage_type_onedrive' => \__( 'OneDrive', 'backupridge' ),
			'storage_type_b2'       => \__( 'Backblaze B2', 'backupridge' ),

			// Schedule overdue notice (dashboard).
			/* translators: %d: full days overdue */
			'overdue_by_days'  => \__( 'Scheduled backup is overdue by %d days. WP-Cron requires site traffic to run. Consider setting up system cron for reliable backups.', 'backupridge' ),
			/* translators: %d: hours overdue */
			'overdue_by_hours' => \__( 'Scheduled backup is overdue by %d hours. WP-Cron requires site traffic to run. Consider setting up system cron for reliable backups.', 'backupridge' ),
			'backup_overdue_heading'       => \__( 'Backup Overdue', 'backupridge' ),
			'view_wp_cron_instructions'  => \__( 'View WP-Cron setup instructions', 'backupridge' ),

			// Relative "last backup" time (status bar).
			'time_ago_just_now' => \__( '(just now)', 'backupridge' ),
			/* translators: %d: minutes */
			'time_ago_minutes'  => \__( '(%dm ago)', 'backupridge' ),
			/* translators: %d: hours */
			'time_ago_hours'    => \__( '(%dh ago)', 'backupridge' ),
			/* translators: %d: days */
			'time_ago_days'     => \__( '(%dd ago)', 'backupridge' ),

			// Next scheduled backup relative hints (status bar).
			/* translators: %d: hours overdue */
			'schedule_next_overdue_by_hours' => \__( '(overdue by %dh)', 'backupridge' ),
			'schedule_next_overdue'          => \__( '(overdue)', 'backupridge' ),
			'schedule_next_in_under_one_min' => \__( '(in <1m)', 'backupridge' ),
			/* translators: %d: minutes */
			'schedule_next_in_minutes'       => \__( '(in %dm)', 'backupridge' ),
			/* translators: %d: hours */
			'schedule_next_in_hours'         => \__( '(in %dh)', 'backupridge' ),
			/* translators: %d: days */
			'schedule_next_in_days'          => \__( '(in %dd)', 'backupridge' ),

			// Dashboard: form overlay + completion summary.
			'scroll_to_backup_progress'       => \__( 'Scroll to backup progress', 'backupridge' ),
			/* translators: %d: percentage — archive size as percent of original (uncompressed) size */
			'completion_summary_archive_pct_original' => \__( 'Archive is %d%% of original size', 'backupridge' ),

			// Settings toasts and network fallbacks (backupridge-settings.js, backupridge-core.js).
			'testEmailSent'            => \__( 'Test email sent.', 'backupridge' ),
			'testEmailFailed'          => \__( 'Failed to send test email.', 'backupridge' ),
			'testWebhookSent'         => \__( 'Test webhook sent.', 'backupridge' ),
			'testWebhookFailed'        => \__( 'Test webhook failed.', 'backupridge' ),
			'settingsRetryingSave'     => \__( 'Retrying save…', 'backupridge' ),
			'settingsSaveFailed'       => \__( 'Failed to save settings.', 'backupridge' ),
			'settingsResetSuccess'     => \__( 'Settings reset to defaults.', 'backupridge' ),
			'settingsResetFailed'      => \__( 'Failed to reset settings.', 'backupridge' ),
			'cronApiKeyRegenerated'    => \__( 'Cron API key regenerated. Update your crontab with the new URL.', 'backupridge' ),
			'cronApiKeyRegenerateFailed' => \__( 'Failed to regenerate API key.', 'backupridge' ),
			'clipboardCopyFailed'      => \__( 'Failed to copy. Please copy manually.', 'backupridge' ),
			'hostDetectionFailed'      => \__( 'Detection failed.', 'backupridge' ),
			'ajaxRequestFailed'        => \__( 'AJAX request failed', 'backupridge' ),
			'ajaxRequestTimeout'       => \__( 'Request timed out. The server may be slow or busy. Please try again.', 'backupridge' ),
			'networkRequestFailed'     => \__( 'Request failed. Connection problem. Please try again.', 'backupridge' ),
			'connectionProblemShort'   => \__( 'Connection problem. Please try again.', 'backupridge' ),

			// Settings page JS (backupridge-settings.js): WP-Cron, host table, search, schedules (UX 12.2).
			'inlineErrorPrefix'                   => \__( 'Error:', 'backupridge' ),
			'cronTriggerWaitMessage'              => \__( 'Triggering WP-Cron… This may take up to 30 seconds.', 'backupridge' ),
			'cronTriggerFailedGeneric'            => \__( 'Could not trigger cron.', 'backupridge' ),
			'cronTestButtonTesting'               => \__( 'Testing…', 'backupridge' ),
			'cronTestButtonLabel'                 => \__( 'Test WP-Cron', 'backupridge' ),
			'cronTestRunningMessage'              => \__( 'Testing WP-Cron functionality…', 'backupridge' ),
			'cronTestWpCronDisabledTitle'         => \__( '❌ WP-Cron is disabled', 'backupridge' ),
			'cronTestWpCronDisabledHelp'          => \__( 'You must use system cron for scheduled backups.', 'backupridge' ),
			'cronTestWpCronAccessibleTitle'       => \__( '✅ WP-Cron is accessible', 'backupridge' ),
			'cronTestEventStatusHeading'          => \__( 'Event status:', 'backupridge' ),
			'cronTestStatusScheduledFull'         => \__( '✅ Scheduled', 'backupridge' ),
			'cronTestStatusNotScheduledFull'      => \__( '❌ Not scheduled', 'backupridge' ),
			/* translators: %s: localized date/time string */
			'cronTestNextRunInParens'             => \__( '(Next: %s)', 'backupridge' ),
			'cronTestNextBackupLabel'             => \__( 'Next backup:', 'backupridge' ),
			'cronTestWarningsHeading'             => \__( '⚠️ Warnings:', 'backupridge' ),
			'cronTestUnknownError'                => \__( 'Unknown error', 'backupridge' ),
			'cronRegeneratingLabel'               => \__( 'Regenerating…', 'backupridge' ),
			'cronUrlCopied'                       => \__( 'Cron URL copied.', 'backupridge' ),
			'crontabExampleCopied'                => \__( 'Crontab example copied.', 'backupridge' ),

			'hostDetectButtonWorking'             => \__( 'Detecting…', 'backupridge' ),
			'hostDetectButtonLabel'               => \__( 'Auto-detect host capabilities', 'backupridge' ),
			'hostCapPhpVersion'                   => \__( 'PHP version', 'backupridge' ),
			'hostCapMaxExecutionTime'             => \__( 'max_execution_time', 'backupridge' ),
			'hostCapSetTimeLimitWorks'            => \__( 'set_time_limit works', 'backupridge' ),
			'hostCapEffectiveWindow'              => \__( 'Effective execution window', 'backupridge' ),
			'hostCapMemoryLimit'                  => \__( 'Memory limit', 'backupridge' ),
			'hostCapSapi'                         => \__( 'SAPI', 'backupridge' ),
			'hostCapLoopback'                     => \__( 'Loopback (self-call)', 'backupridge' ),
			'hostCapWpCronDisabledRow'            => \__( 'WP-Cron disabled', 'backupridge' ),
			'hostCapMysqldump'                    => \__( 'mysqldump', 'backupridge' ),
			'hostCapFreeDisk'                     => \__( 'Free disk space', 'backupridge' ),
			'hostCapPhpExtensions'                => \__( 'PHP extensions', 'backupridge' ),
			'hostCapAffirmative'                  => \__( '✅ Yes', 'backupridge' ),
			'hostCapNegative'                     => \__( '❌ No', 'backupridge' ),
			'hostCapOkShort'                      => \__( '✅ OK', 'backupridge' ),
			'hostCapLoopbackReachableDetail'      => \__( '⚠️ Reachable (non-blocking dispatch may fail)', 'backupridge' ),
			'hostCapLoopbackFailedShort'          => \__( '❌ Failed', 'backupridge' ),
			'hostCapWpCronDisabledCell'           => \__( '⚠️ Yes (DISABLE_WP_CRON)', 'backupridge' ),
			'hostCapWpCronEnabledCell'            => \__( 'No', 'backupridge' ),
			'hostCapMysqldumpYes'                 => \__( '✅ Available', 'backupridge' ),
			'hostCapMysqldumpNo'                  => \__( '❌ Not available', 'backupridge' ),
			'hostCapSuggestedApplied'             => \__( 'Suggested settings applied to form below.', 'backupridge' ),
			'hostCapValueEmDash'                  => \__( '—', 'backupridge' ),
			'hostDetectionExplanationTitle'       => \__( 'Why these settings:', 'backupridge' ),

			'applyRecommendedButtonLabel'         => \__( 'Apply recommended settings', 'backupridge' ),
			'applyRecommendedButtonWorking'       => \__( 'Applying…', 'backupridge' ),
			'applyRecommendedApplied'             => \__( 'Recommended settings applied and saved.', 'backupridge' ),
			'applyRecommendedSuccess'             => \__( 'Recommended settings applied.', 'backupridge' ),
			'applyRecommendedFailed'              => \__( 'Could not apply recommended settings.', 'backupridge' ),

			'resetHostProfileConfirm'             => \__( 'Reset the measured host profile? The next backups will re-learn this host from scratch.', 'backupridge' ),
			'resetHostProfileWorking'             => \__( 'Resetting…', 'backupridge' ),
			'resetHostProfileSuccess'             => \__( 'Measured host profile reset.', 'backupridge' ),
			'resetHostProfileFailed'              => \__( 'Could not reset the measured host profile.', 'backupridge' ),

			'byteUnitB'                           => \__( 'B', 'backupridge' ),
			'byteUnitKb'                          => \__( 'KB', 'backupridge' ),
			'byteUnitMb'                          => \__( 'MB', 'backupridge' ),
			'byteUnitGb'                          => \__( 'GB', 'backupridge' ),
			'byteUnitTb'                          => \__( 'TB', 'backupridge' ),

			'settingsSearchNoMatch'               => \__( 'No matching sections.', 'backupridge' ),
			'settingsSearchOneMatch'              => \__( '1 section matches.', 'backupridge' ),
			/* translators: %d: number of matching sections */
			'settingsSearchManyMatches'           => \__( '%d sections match.', 'backupridge' ),
			'settingsSectionModified'             => \__( 'Modified', 'backupridge' ),

			'performancePresetIntro'              => \__( 'Apply a preset to fill the performance-related fields below. You can then adjust and save.', 'backupridge' ),
			/* translators: %s: preset label */
			'performancePresetAutoDetectWithBaseline' => \__( 'Auto-detect applied (baseline: %s). Review and save.', 'backupridge' ),
			'performancePresetAutoDetectSimple'   => \__( 'Auto-detect applied. Review and save.', 'backupridge' ),

			'backupComponentDatabase'             => \__( 'Database', 'backupridge' ),
			'backupComponentThemes'               => \__( 'Themes', 'backupridge' ),
			'backupComponentPlugins'              => \__( 'Plugins', 'backupridge' ),
			'backupComponentMuPlugins'            => \__( 'Must-Use Plugins', 'backupridge' ),
			'backupComponentUploads'              => \__( 'Uploads', 'backupridge' ),
			'backupComponentWpContentOther'       => \__( 'Other wp-content', 'backupridge' ),
			'backupComponentWpCore'               => \__( 'WordPress core', 'backupridge' ),

			'scheduleOverrideIncremental'         => \__( 'Incremental backups', 'backupridge' ),
			'scheduleOverrideEncrypt'             => \__( 'Encrypt archive', 'backupridge' ),
			'scheduleOverrideArchiveMaxMb'        => \__( 'Max archive size (MB)', 'backupridge' ),
			'scheduleOverrideExcludeLargeMb'      => \__( 'Exclude files larger than (MB)', 'backupridge' ),
			'scheduleOverrideFilenameTemplate'    => \__( 'Filename template', 'backupridge' ),
			'scheduleOverrideDbTableExclusions'   => \__( 'DB table exclusions (comma-separated)', 'backupridge' ),
			'scheduleOverrideCustomExclusions'    => \__( 'Custom exclusion patterns (one per line)', 'backupridge' ),
			/* translators: %s: global setting display value */
			'scheduleOverrideGlobal'              => \__( '(Global: %s)', 'backupridge' ),
			/* translators: %s: field label */
			'scheduleOverrideAria'                => \__( 'Override %s', 'backupridge' ),

			'scheduleDeleteConfirm'               => \__( 'Delete this schedule?', 'backupridge' ),
			'scheduleNameRequired'                => \__( 'Name is required.', 'backupridge' ),
			'scheduleSaveFailedGeneric'           => \__( 'Could not save schedule.', 'backupridge' ),
			'scheduleBackupStartedToast'          => \__( 'Backup started.', 'backupridge' ),
			'scheduleBackupStartFailed'           => \__( 'Failed to start backup.', 'backupridge' ),

			'saveSettingsButton'                  => \__( 'Save Settings', 'backupridge' ),
			'savingSettingsEllipsis'              => \__( 'Saving…', 'backupridge' ),

			/* translators: 1: active count, 2: total count */
			'schedulesSummary'                    => \__( '%1$d active, %2$d total', 'backupridge' ),
			'schedulesLoadFailed'                 => \__( 'Failed to load schedules.', 'backupridge' ),
			'schedulesEmpty'                      => \__( 'No schedules. Click "Add Schedule" to create one.', 'backupridge' ),
			'schedulePillCustomized'              => \__( 'Customized', 'backupridge' ),
			'scheduleStatusEnabled'               => \__( 'Enabled', 'backupridge' ),
			'scheduleStatusDisabled'              => \__( 'Disabled', 'backupridge' ),
			'scheduleActionEdit'                  => \__( 'Edit', 'backupridge' ),
			'scheduleActionDisable'               => \__( 'Disable', 'backupridge' ),
			'scheduleActionEnable'                => \__( 'Enable', 'backupridge' ),
			'scheduleActionRunNow'                => \__( 'Run now', 'backupridge' ),
			'scheduleActionDelete'                => \__( 'Delete', 'backupridge' ),

			// Pro license page (AJAX + toast).
			'licenseActivating'          => \__( 'Activating license…', 'backupridge' ),
			'licenseTransferSelectSite'  => \__( 'Select a site to transfer the license from.', 'backupridge' ),
			'licenseTransferAndActivate' => \__( 'Transfer and activate', 'backupridge' ),
			'licenseDeactivating'        => \__( 'Deactivating…', 'backupridge' ),
			'licenseTransferring'        => \__( 'Transferring license…', 'backupridge' ),
			'licenseKeyRequired'         => \__( 'Please enter a license key.', 'backupridge' ),

			// Dashboard JS i18n sweep (hardcoded string removal).
			'scan_failed'                => \__( 'Scan failed.', 'backupridge' ),
			'bulk_delete_confirm'        => \__( 'Delete selected backups?', 'backupridge' ),
			'onboarding_next'            => \__( 'Next', 'backupridge' ),
			'onboarding_finish'          => \__( 'Finish', 'backupridge' ),
			'schedule_frequency_hourly'    => \__( 'Hourly', 'backupridge' ),
			'schedule_frequency_2hours'    => \__( 'Every 2 hours', 'backupridge' ),
			'schedule_frequency_4hours'    => \__( 'Every 4 hours', 'backupridge' ),
			'schedule_frequency_6hours'    => \__( 'Every 6 hours', 'backupridge' ),
			'schedule_frequency_8hours'    => \__( 'Every 8 hours', 'backupridge' ),
			'schedule_frequency_12hours'   => \__( 'Every 12 hours', 'backupridge' ),
			'schedule_frequency_daily'     => \__( 'Daily', 'backupridge' ),
			'schedule_frequency_weekly'    => \__( 'Weekly', 'backupridge' ),
			'schedule_frequency_fortnightly' => \__( 'Fortnightly', 'backupridge' ),
			'schedule_frequency_monthly'   => \__( 'Monthly', 'backupridge' ),
			/* translators: %d: byte count */
			'dashboard_size_bytes'       => \__( '%d B', 'backupridge' ),
			/* translators: %s: size with decimal */
			'dashboard_size_kb'          => \__( '%s KB', 'backupridge' ),
			/* translators: %s: size with decimal */
			'dashboard_size_mb'          => \__( '%s MB', 'backupridge' ),
			/* translators: %d: number of archive parts */
			'archive_parts_parens'       => \__( '(%d pts)', 'backupridge' ),
			'history_status_failed'      => \__( 'Failed', 'backupridge' ),
			'history_status_stopped'     => \__( 'Stopped', 'backupridge' ),
			'history_status_queued'      => \__( 'Queued', 'backupridge' ),
			'history_status_pending'     => \__( 'Pending', 'backupridge' ),
			'history_status_running'     => \__( 'Running', 'backupridge' ),
			/* translators: %d: queue position */
			'history_queued_position'    => \__( '(#%d)', 'backupridge' ),
			'backup_type_scheduled'      => \__( 'Scheduled', 'backupridge' ),
			'backup_type_manual'         => \__( 'Manual', 'backupridge' ),
			'backup_role_full'           => \__( 'Full', 'backupridge' ),
			'backup_role_differential'   => \__( 'Differential', 'backupridge' ),
			'backup_role_based_on'       => \__( 'Based on baseline', 'backupridge' ),
			'backup_components_full_site' => \__( 'Full site', 'backupridge' ),
			/* translators: %d: number of additional storage destinations hidden in the summary. */
			'history_storage_more'       => \__( '+%d more', 'backupridge' ),
			/* translators: %d: number of additional backup components hidden in the summary. */
			'history_components_n_more'  => \__( '%d more', 'backupridge' ),
			'backup_default_display_name' => \__( 'backup', 'backupridge' ),
			'select_backup_row'          => \__( 'Select', 'backupridge' ),
			/* translators: %s: backup display name */
			'delete_confirm_message'     => \__( 'Are you sure you want to delete: %s?', 'backupridge' ),
			/* translators: %s: formatted size */
			'delete_local_storage_label' => \__( 'Local (%s)', 'backupridge' ),
			'backup_deleted_toast'       => \__( 'Backup deleted.', 'backupridge' ),
			'delete_failed_toast'        => \__( 'Delete failed.', 'backupridge' ),
			'loading_download_file_list' => \__( 'Loading file list…', 'backupridge' ),
			'download_file_list_invalid_json' => \__( 'Could not load file list. The server returned an invalid response.', 'backupridge' ),
			'download_file_list_session_expired' => \__( 'Your session may have expired. Refresh the page and try again.', 'backupridge' ),
			'download_file_list_timeout' => \__( 'The request took too long or the server is busy. Try again, or download parts individually.', 'backupridge' ),
			'download_file_list_failed'  => \__( 'Failed to load file list.', 'backupridge' ),
			'download_file_list_failed_network' => \__( 'Failed to load file list. Check your connection and try again.', 'backupridge' ),
			'download_file_list_failed_refresh' => \__( 'Failed to load file list. Refresh the page and try again.', 'backupridge' ),
			'download_file_status_remote_only' => \__( 'Remote only', 'backupridge' ),
			'download_file_status_missing' => \__( 'Missing', 'backupridge' ),
			'download_file_status_local' => \__( 'Local', 'backupridge' ),
			/* translators: %d: part number */
			'download_file_part_label'   => \__( 'Part %d', 'backupridge' ),
			'download_no_files_in_list'  => \__( 'No files.', 'backupridge' ),
			/* translators: %s: job id */
			'backup_log_modal_title'     => \__( 'Backup Log: %s', 'backupridge' ),
			'quick_restore_select_placeholder' => \__( '— Select a backup —', 'backupridge' ),
			'restore_load_list_failed'   => \__( 'Could not load backup list for restore.', 'backupridge' ),
			'restore_upload_not_in_list' => \__( 'Uploaded backup was not found in restore list.', 'backupridge' ),
			/* translators: %s: backup label */
			'restore_about_to_restore'   => \__( 'You are about to restore from: %s', 'backupridge' ),
			'restore_local_available'    => \__( 'Local Storage (available)', 'backupridge' ),
			'restore_local_partial'      => \__( 'Local Storage (partial)', 'backupridge' ),
			'restore_remote_fallback'    => \__( 'Remote', 'backupridge' ),
			/* translators: %s: storage provider name */
			'restore_source_available'   => \__( '%s (available)', 'backupridge' ),
			/* translators: %s: storage provider name */
			'restore_source_unavailable' => \__( '%s (unavailable)', 'backupridge' ),
			'restore_upload_archive_radio' => \__( 'Upload backup archive', 'backupridge' ),
			'restore_upload_zip_first'   => \__( 'Please upload a backup archive first.', 'backupridge' ),
			'restore_select_component'   => \__( 'Select at least one component to restore.', 'backupridge' ),
			'restore_starting'           => \__( 'Starting restore...', 'backupridge' ),
			'restore_failed_start'       => \__( 'Failed to start restore.', 'backupridge' ),
			'restore_started_checking'   => \__( 'Restore started. Checking progress...', 'backupridge' ),
			'restore_checking_progress'  => \__( 'Checking progress...', 'backupridge' ),
			'restore_failed_generic'     => \__( 'Restore failed.', 'backupridge' ),
			'restore_complete_toast'     => \__( 'Restore complete.', 'backupridge' ),
			'uploading_ellipsis'         => \__( 'Uploading...', 'backupridge' ),
			'upload_failed_generic'      => \__( 'Upload failed.', 'backupridge' ),
			'file_uploaded_start_restore_short' => \__( 'File uploaded. You can start restore.', 'backupridge' ),
			'failed_to_start_backup'     => \__( 'Failed to start backup.', 'backupridge' ),
			'duplicate_backup_running'   => \__( 'An identical backup is already running or queued.', 'backupridge' ),
			'restore_from_archive_hint'  => \__( 'Upload a backup archive (.zip, or an All-in-One WP Migration .wpress file) to restore from.', 'backupridge' ),

			// Import upload (Plupload) UI.
			'upload_not_available'       => \__( 'Upload not available.', 'backupridge' ),
			/* translators: %s: file name */
			'upload_invalid_type'        => \__( 'Invalid type: %s. Use .zip or .wpress.', 'backupridge' ),
			/* translators: %s: file name */
			'upload_already_in_list'     => \__( 'Already in list: %s', 'backupridge' ),
			'chunk_upload_failed'        => \__( 'Chunk upload failed.', 'backupridge' ),
			'upload_error_generic'       => \__( 'Upload error.', 'backupridge' ),
			'upload_cancelled_info'      => \__( 'Upload cancelled.', 'backupridge' ),
			'upload_complete_success'    => \__( 'Upload complete.', 'backupridge' ),
			'upload_no_job_for_restore'  => \__( 'No uploaded backup was found in history yet.', 'backupridge' ),
			'plupload_filter_title_archives' => \__( 'Backup archives', 'backupridge' ),
			/* translators: %s: size in megabytes */
			'upload_file_size_mb'        => \__( '%s MB', 'backupridge' ),

			// Logs page list rendering.
			'logs_no_log_files'          => \__( 'No log files', 'backupridge' ),
			'logs_error_loading_list'    => \__( 'Error loading log files', 'backupridge' ),
			'logs_error_rendering_list'  => \__( 'Error rendering log files', 'backupridge' ),
			'logs_backup_prefix'         => \__( 'Backup', 'backupridge' ),

			// Storage toasts and validation.
			'storage_path_must_start_slash' => \__( 'Path must start with "/".', 'backupridge' ),
			'storage_path_no_dot_dot'    => \__( 'Path cannot include "..".', 'backupridge' ),
			'storage_oauth_client_required' => \__( 'Enter Client ID / App key first.', 'backupridge' ),
			'storage_oauth_start_failed' => \__( 'Could not start authorization.', 'backupridge' ),
			'storage_gdrive_setup_docs_link' => \__( 'Google Drive setup guide', 'backupridge' ),
			'storage_gdrive_setup_docs_intro' => \__( 'Enable the Google Drive API on your OAuth project, set the redirect URI, then Connect before Save.', 'backupridge' ),
			'storage_dropbox_setup_docs_link' => \__( 'Dropbox setup guide', 'backupridge' ),
			'storage_dropbox_setup_docs_intro' => \__( 'Enable file permissions in the Dropbox app console, click Submit, set the redirect URI, then Connect before Save.', 'backupridge' ),
			'storage_onedrive_setup_docs_link' => \__( 'OneDrive setup guide', 'backupridge' ),
			'storage_onedrive_setup_docs_intro' => \__( 'Azure: personal accounts app, redirect URI without query string (wp-admin/admin.php), Graph permissions, then Connect before Save.', 'backupridge' ),
			'storage_s3_setup_docs_link' => \__( 'Amazon S3 setup guide', 'backupridge' ),
			'storage_s3_setup_docs_intro' => \__( 'Dedicated backup bucket: IAM ListBucket on the bucket and PutObject on bucket/* so Remote path can change. BackupRidge creates the folder automatically. Leave custom endpoint empty for AWS.', 'backupridge' ),
			'storage_b2_setup_docs_link' => \__( 'Backblaze B2 setup guide', 'backupridge' ),
			'storage_b2_setup_docs_intro' => \__( 'Use the Bucket ID (not the bucket name) and an application key with read/write access to that bucket.', 'backupridge' ),
			'storage_provider_removed'   => \__( 'Provider removed.', 'backupridge' ),
			'storage_delete_failed'      => \__( 'Delete failed.', 'backupridge' ),
			'storage_name_exists'        => \__( 'A storage destination with this name already exists.', 'backupridge' ),
			'storage_saved_toast'        => \__( 'Saved.', 'backupridge' ),
			'storage_save_failed_toast'  => \__( 'Save failed.', 'backupridge' ),
			'storageHostUnavailableGeneric' => \__(
				'This storage type is not available on this server. See the host requirements documentation for setup steps.',
				'backupridge'
			),
			'storageHostRequirementsLink' => \__( 'View host requirements', 'backupridge' ),

			// Core AJAX fallbacks (backupridge-core.js).
			'ajax_config_not_available'  => \__( 'AJAX configuration not available.', 'backupridge' ),

			// Progress panel (backupridge-progress.js).
			'progress_initializing_short' => \__( 'Initializing', 'backupridge' ),
			/* translators: 1: hours, 2: minutes (duration). */
			'progress_duration_hours_minutes' => \__( '%1$dh %2$dm', 'backupridge' ),
			/* translators: %s: formatted byte size (e.g. 1.5 MB). */
			'progress_speed_format'      => \__( '%s/s', 'backupridge' ),

			// Dashboard setup checklist strip (after welcome / wizard nudge).
			'setup_checklist_title'      => \__( 'Finish setup', 'backupridge' ),
			/* translators: 1: completed task count, 2: total tasks (3). */
			'setup_checklist_progress'   => \__( '%1$d of %2$d tasks complete', 'backupridge' ),
			'setup_checklist_schedule'   => \__( 'Enable scheduled backups', 'backupridge' ),
			'setup_checklist_storage'    => \__( 'Add remote storage', 'backupridge' ),
			'setup_checklist_first_backup' => \__( 'Run your first backup', 'backupridge' ),
			/* translators: Hidden label for the checklist dismiss control. */
			'setup_checklist_dismiss_aria' => \__( 'Dismiss setup checklist', 'backupridge' ),

			// Settings resumption UI (backupridge-settings.js).
			'resumption_hide_manual'     => \__( 'Hide manual controls', 'backupridge' ),
			'resumption_show_manual'     => \__( 'Show manual controls', 'backupridge' ),
		];
	}

	/**
	 * Trigger WP-Cron when scheduled backup is overdue (e.g. after page refresh).
	 *
	 * Throttled to once per 60 seconds to avoid repeated requests.
	 *
	 * @return void
	 */
	public static function maybe_trigger_cron_if_overdue(): void {
		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( ! $scheduler ) {
			return;
		}
		$settings = \get_option( 'backupridge_settings', [] );
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		$next = $scheduler->get_next_run();
		$utc  = $next['utc'] ?? null;
		if ( null === $utc || $utc >= \time() ) {
			return; // Not overdue.
		}
		// Throttle: do not trigger more than once per 60 seconds.
		$last = \get_transient( 'backupridge_cron_triggered_at' );
		if ( false !== $last && \time() - $last < 60 ) {
			return;
		}
		// Fire cron (non-blocking so page load is not delayed). When cron runs,
		// the cron_request filter ensures spawn completes so the backup chain can progress.
		\BackupRidge\Core\Scheduler::trigger_cron_now( false );
		\set_transient( 'backupridge_cron_triggered_at', \time(), 60 );
	}

	/**
	 * Get JavaScript settings
	 *
	 * @return array<string, mixed>
	 */
	private function get_js_settings(): array {
		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();

		// UI boundary guard (#1389, epic #1380): a Pro-typed destination left behind by a Pro to
		// exposed separately (name/type/message only, no credentials) for "Requires Pro" cards.
		$providers = isset( $settings['storage_providers'] ) && \is_array( $settings['storage_providers'] )
			? $settings['storage_providers']
			: [];
		$parts     = StorageManager::partition_providers_by_type( $providers );

		$settings['storage_providers']        = $parts['usable'];
		$settings['storage_providers_locked'] = $parts['locked'];
		if ( ! empty( $parts['locked'] ) && isset( $settings['schedule_storage'] ) && \is_array( $settings['schedule_storage'] ) ) {
			$settings['schedule_storage'] = \array_values(
				\array_filter(
					$settings['schedule_storage'],
					static function ( $store_id ) use ( $parts ): bool {
						return ! \is_string( $store_id ) || ! isset( $parts['locked'][ $store_id ] );
					}
				)
			);
		}

		return $settings;
	}
}
