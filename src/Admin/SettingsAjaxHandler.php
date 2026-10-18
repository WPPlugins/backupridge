<?php
/**
 * AJAX handlers for settings, preferences, and diagnostic endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\FilenameTemplate;
use BackupRidge\Retention\RetentionPreviewBuilder;
use BackupRidge\Utils\WebhookPayloadBuilder;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.

/**
 * Handles AJAX requests for plugin settings, preferences, diagnostics, and onboarding.
 *
 * @since 1.27.0
 */
class SettingsAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for settings and diagnostic endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_save_settings', [ $this, 'handle_save_settings' ] );
		\add_action( 'wp_ajax_backupridge_reset_settings', [ $this, 'handle_reset_settings' ] );
		\add_action( 'wp_ajax_backupridge_send_test_email', [ $this, 'handle_send_test_email' ] );
		\add_action( 'wp_ajax_backupridge_test_webhook', [ $this, 'handle_test_webhook' ] );
		\add_action( 'wp_ajax_backupridge_validate_local_backup_subdirectory', [ $this, 'handle_validate_local_backup_subdirectory' ] );
		\add_action( 'wp_ajax_backupridge_preview_filename_prefix', [ $this, 'handle_preview_filename_prefix' ] );
		\add_action( 'wp_ajax_backupridge_retention_preview', [ $this, 'handle_retention_preview' ] );
		\add_action( 'wp_ajax_backupridge_save_dashboard_preferences', [ $this, 'handle_save_dashboard_preferences' ] );
		\add_action( 'wp_ajax_backupridge_save_dashboard_list_preferences', [ $this, 'handle_save_dashboard_list_preferences' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_onboarding', [ $this, 'handle_dismiss_onboarding' ] );
		\add_action( 'wp_ajax_backupridge_snooze_onboarding', [ $this, 'handle_snooze_onboarding' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_setup_strip', [ $this, 'handle_dismiss_setup_strip' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_offsite_card', [ $this, 'handle_dismiss_offsite_card' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_review_request', [ $this, 'handle_dismiss_review_request' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_pro_download_notice', [ $this, 'handle_dismiss_pro_download_notice' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_site_rescued', [ $this, 'handle_dismiss_site_rescued' ] );
		\add_action( 'wp_ajax_backupridge_save_onboarding_step', [ $this, 'handle_save_onboarding_step' ] );
		\add_action( 'wp_ajax_backupridge_detect_host', [ $this, 'handle_detect_host' ] );
		\add_action( 'wp_ajax_backupridge_apply_recommended_settings', [ $this, 'handle_apply_recommended_settings' ] );
		\add_action( 'wp_ajax_backupridge_reset_host_profile', [ $this, 'handle_reset_host_profile' ] );
		\add_action( 'wp_ajax_backupridge_loopback_test', [ $this, 'handle_loopback_test' ] );
		\add_action( 'wp_ajax_nopriv_backupridge_loopback_test', [ $this, 'handle_loopback_test' ] );
	}

	/**
	 * Handle save_settings AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_save_settings(): void {
		\backupridge_verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Nonce verified in verify_request(), sanitized by SettingsManager::validate().
		$settings = \wp_unslash( $_POST['settings'] ?? $_POST );
		if ( isset( $settings['local_backup_subdirectory'] ) ) {
			if ( ! \is_scalar( $settings['local_backup_subdirectory'] ) ) {
				$settings['local_backup_subdirectory'] = '';
			} else {
				$local_subdirectory = \sanitize_text_field( (string) $settings['local_backup_subdirectory'] );
				$local_subdirectory = '' !== $local_subdirectory ? \trim( \str_replace( '\\', '/', $local_subdirectory ) ) : '';
				$path_check         = \backupridge_validate_local_backup_subdirectory( $local_subdirectory );
				if ( empty( $path_check['ok'] ) ) {
					$settings['local_backup_subdirectory'] = '';
				}
			}
		}

		// Snapshot before save() overwrites the option -- lets save_schedule() tell whether
		// scheduling-relevant fields actually changed vs. an unrelated settings save (#1048).
		$previous_settings = $this->settings_manager->get_all();

		$result = $this->settings_manager->validate( $settings );

		if ( ! $result['valid'] ) {
			$this->send_error(
				\__( 'Validation failed.', 'backupridge' ),
				400,
				$result['errors']
			);
			return;
		}

		// A stricter retention policy (count reduced, or a GFS spec that keeps strictly fewer
		// runs) must be confirmed before anything is deleted or even persisted (#1090): the first
		// unconfirmed submission of such a change is turned back with a preview instead of being
		// saved, so cancelling in the UI leaves both the setting and the backups untouched. A
		// looser or retention-unrelated change never hits this branch.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above; a UI confirmation flag, not persisted settings data.
		$retention_confirmed = ! empty( $_POST['retention_confirmed'] );
		$retention_preview   = $this->retention_reduction_preview( $previous_settings, $result['sanitized'] );

		if ( null !== $retention_preview && ! $retention_confirmed ) {
			$this->send_success(
				[
					'requires_retention_confirmation' => true,
					'retention_preview'               => $retention_preview,
				]
			);
			return;
		}

		try {
			$this->settings_manager->save( $settings );
		} catch ( \InvalidArgumentException $e ) {
			$this->send_error( $e->getMessage(), 400 );
			return;
		}

		if ( null !== $retention_preview ) {
			// Enforce asynchronously, never inline: this request must not block on live provider
			// list_files/delete_file calls (#232). backupridge_cleanup already carries the 50%
			// deletion cap (#1055) and the remote-retention sweep, so queuing it here reuses the
			// exact same enforcement path the daily cron already runs -- just without the ~24h wait.
			\wp_schedule_single_event( \time(), 'backupridge_cleanup' );
			if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
				\spawn_cron();
			}
		}

		$dropin_warning = $this->maybe_sync_dropin( $previous_settings, $result['sanitized'] );

		$extras = $this->save_schedule_and_get_response_extras( $result['sanitized'], $previous_settings );
		if ( null !== $dropin_warning ) {
			$extras['dropin_warning'] = $dropin_warning;
		}

		$this->send_success(
			\array_merge(
				[
					'message'  => \__( 'Settings saved successfully.', 'backupridge' ),
					'settings' => $result['sanitized'],
				],
				$extras
			)
		);
	}

	/**
	 * Install or remove the fatal-error-handler.php drop-in (#1012) when
	 * self_healing_dropin_enabled changed in this save. A no-op when it didn't change,
	 * so every unrelated settings save doesn't touch the filesystem.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $previous_settings Settings before this save.
	 * @param array<string, mixed> $sanitized         Settings just persisted.
	 * @return string|null A user-facing warning if the requested state could not be reached, else null.
	 */
	private function maybe_sync_dropin( array $previous_settings, array $sanitized ): ?string {
		$was_enabled = ! empty( $previous_settings['self_healing_dropin_enabled'] );
		$now_enabled = ! empty( $sanitized['self_healing_dropin_enabled'] );
		if ( $was_enabled === $now_enabled ) {
			return null;
		}

		if ( $now_enabled ) {
			$plugin_basename = \basename( \rtrim( \BACKUPRIDGE_PLUGIN_DIR, '/' ) );
			if ( \BackupRidge\Core\DropInFatalHandler::install( $plugin_basename ) ) {
				return null;
			}
			return \BackupRidge\Core\DropInFatalHandler::is_foreign_dropin_present()
				? \__( 'A different fatal-error-handler.php already exists in wp-content -- BackupRidge left it in place and did not enable this option.', 'backupridge' )
				: \__( 'BackupRidge could not write wp-content/fatal-error-handler.php (directory not writable).', 'backupridge' );
		}

		if ( \BackupRidge\Core\DropInFatalHandler::remove() ) {
			return null;
		}
		return \__( 'BackupRidge could not remove wp-content/fatal-error-handler.php -- it may belong to another plugin.', 'backupridge' );
	}

	/**
	 * Save the schedule via WP-Cron and build the next-run / cron-trigger response
	 * fields shared by handle_save_settings() and handle_apply_recommended_settings()
	 * (#521), so both paths behave identically after a successful save.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $sanitized         Sanitized settings just persisted.
	 * @param array<string, mixed> $previous_settings Previously persisted settings, so Scheduler::save_schedule()
	 *                                                 can skip re-deriving the cron event when nothing scheduling-
	 *                                                 relevant changed (#1048). Defaults to [] (always reschedule).
	 * @return array<string, mixed> Response fields: next_run, cron_trigger_url, cron_trigger_key, cron_trigger_header.
	 */
	private function save_schedule_and_get_response_extras( array $sanitized, array $previous_settings = [] ): array {
		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( $scheduler ) {
			try {
				$scheduler->save_schedule( $sanitized, $previous_settings );
			} catch ( \Exception $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( 'WBP: Failed to save schedule: ' . $e->getMessage() );
				}
			}
		} elseif ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( 'WBP: Scheduler not available when saving settings' );
		}

		$next_run = [ 'utc' => null, 'local' => null, 'local_display' => null ];
		if ( $scheduler ) {
			$next_run = $scheduler->get_next_run();
		}

		return [
			'next_run'            => $next_run,
			'cron_trigger_url'    => \function_exists( 'backupridge_get_cron_trigger_url' ) ? \backupridge_get_cron_trigger_url() : '',
			'cron_trigger_key'    => \function_exists( 'backupridge_get_cron_trigger_key' ) ? \backupridge_get_cron_trigger_key() : '',
			'cron_trigger_header' => \function_exists( 'backupridge_cron_trigger_header' ) ? \backupridge_cron_trigger_header() : 'X-BackupRidge-Cron-Key',
		];
	}

	/**
	 * Handle reset_settings AJAX request.
	 *
	 * Resets all settings to defaults (preserves storage_providers) and returns new settings for UI repopulation.
	 *
	 * @return void
	 */
	public function handle_reset_settings(): void {
		\backupridge_verify_ajax_request();

		try {
			$settings = $this->settings_manager->reset_to_defaults();
		} catch ( \Exception $e ) {
			$this->send_error( \__( 'Failed to reset settings.', 'backupridge' ), 500 );
			return;
		}

		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( $scheduler ) {
			try {
				$scheduler->save_schedule( $settings );
			} catch ( \Exception $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( 'WBP: Failed to save schedule after reset: ' . $e->getMessage() );
				}
			}
		}

		$next_run = [ 'utc' => null, 'local' => null, 'local_display' => null ];
		if ( $scheduler ) {
			$next_run = $scheduler->get_next_run();
		}
		$cron_trigger_url = \function_exists( 'backupridge_get_cron_trigger_url' ) ? \backupridge_get_cron_trigger_url() : '';

		$this->send_success(
			[
				'message'             => \__( 'Settings reset to defaults.', 'backupridge' ),
				'settings'            => $settings,
				'next_run'            => $next_run,
				'cron_trigger_url'    => $cron_trigger_url,
				'cron_trigger_key'    => \function_exists( 'backupridge_get_cron_trigger_key' ) ? \backupridge_get_cron_trigger_key() : '',
				'cron_trigger_header' => \function_exists( 'backupridge_cron_trigger_header' ) ? \backupridge_cron_trigger_header() : 'X-BackupRidge-Cron-Key',
			]
		);
	}

	/**
	 * Handle send_test_email AJAX request.
	 *
	 * @return void
	 * @throws \Exception If request verification fails.
	 */
	public function handle_send_test_email(): void {
		\backupridge_verify_ajax_request();
		$settings = $this->settings_manager->get_all();
		$to       = isset( $settings['notification_email'] ) && '' !== (string) $settings['notification_email']
			? (string) $settings['notification_email']
			: (string) \get_option( 'admin_email', '' );
		if ( '' === $to || ! \is_email( $to ) ) {
			$this->send_error( \__( 'Invalid notification email.', 'backupridge' ), 400 );
			return;
		}
		$subject = \__( 'BackupRidge test email', 'backupridge' );
		$body    = \__( 'This is a test email from BackupRidge notifications.', 'backupridge' );
		$sent    = \wp_mail( $to, $subject, $body );
		if ( ! $sent ) {
			$this->send_error( \__( 'Failed to send test email.', 'backupridge' ), 500 );
			return;
		}
		$this->send_success(
			[
				/* translators: %s: recipient email address. */
				'message' => \sprintf( \__( 'Test email sent to %s.', 'backupridge' ), $to ),
			]
		);
	}

	/**
	 * POST a test JSON payload to the configured webhook URL (Settings → Notifications).
	 *
	 * @since 1.22.0
	 *
	 * @return void
	 */
	public function handle_test_webhook(): void {
		\backupridge_verify_ajax_request();

		$raw = isset( $_POST['webhook_url'] ) && \is_string( $_POST['webhook_url'] ) ? \sanitize_text_field( \wp_unslash( $_POST['webhook_url'] ) ) : '';
		$url = '' !== $raw ? (string) \esc_url_raw( $raw, [ 'http', 'https' ] ) : '';

		if ( '' === $url || ! \wp_http_validate_url( $url ) ) {
			$settings = $this->settings_manager->get_all();
			$fallback = isset( $settings['webhook_url'] ) ? (string) $settings['webhook_url'] : '';
			$fallback = '' !== $fallback ? (string) \esc_url_raw( $fallback, [ 'http', 'https' ] ) : '';
			if ( '' !== $fallback && \wp_http_validate_url( $fallback ) ) {
				$url = $fallback;
			}
		}

		if ( '' === $url || ! \wp_http_validate_url( $url ) ) {
			$this->send_error( \__( 'Enter a valid HTTP or HTTPS webhook URL.', 'backupridge' ), 400 );
			return;
		}

		$format_raw = isset( $_POST['webhook_format'] ) && \is_string( $_POST['webhook_format'] ) ? \sanitize_text_field( \wp_unslash( $_POST['webhook_format'] ) ) : '';
		$settings   = $this->settings_manager->get_all();
		$format     = '' !== $format_raw
			? WebhookPayloadBuilder::normalize_format( $format_raw )
			: WebhookPayloadBuilder::normalize_format( (string) ( $settings['webhook_format'] ?? WebhookPayloadBuilder::FORMAT_GENERIC ) );

		$payload = [
			'event'     => 'backupridge_test',
			'timestamp' => \time(),
			'site_url'  => \home_url( '/' ),
		];
		$body    = WebhookPayloadBuilder::encode_test( $format, $payload );

		$response = \wp_remote_post(
			$url,
			[
				'body'      => $body,
				'headers'   => [ 'Content-Type' => 'application/json' ],
				'timeout'   => 15,
				'blocking'  => true,
				'sslverify' => true,
			]
		);

		if ( \is_wp_error( $response ) ) {
			$this->send_error(
				\sprintf(
					/* translators: %s: Error message from HTTP client. */
					\__( 'Webhook request failed: %s', 'backupridge' ),
					$response->get_error_message()
				),
				502
			);
			return;
		}

		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$this->send_error(
				\sprintf(
					/* translators: %d: HTTP status code. */
					\__( 'Webhook endpoint returned HTTP %d.', 'backupridge' ),
					$code
				),
				502
			);
			return;
		}

		$this->send_success(
			[
				'message'     => \__( 'Test webhook delivered successfully.', 'backupridge' ),
				'status_code' => $code,
			]
		);
	}

	/**
	 * Handle validate_local_backup_subdirectory AJAX request (inline Settings check).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_validate_local_backup_subdirectory(): void {
		\backupridge_verify_ajax_request();

		$raw = isset( $_POST['subdirectory'] ) ? \sanitize_text_field( \wp_unslash( $_POST['subdirectory'] ) ) : '';

		if ( ! \function_exists( 'backupridge_validate_local_backup_subdirectory' ) ) {
			$this->send_error( \__( 'Subfolder validation is unavailable.', 'backupridge' ), 500 );
			return;
		}

		$result = \backupridge_validate_local_backup_subdirectory( $raw );

		if ( $result['ok'] ) {
			$resolved = (string) $result['resolved'];
			$this->send_success(
				[
					/* translators: %s: Resolved absolute filesystem path. */
					'message'      => \sprintf( \__( 'Subfolder is valid and writable: %s', 'backupridge' ), $resolved ),
					'resolved'     => $resolved,
					'subdirectory' => (string) $result['subdirectory'],
				]
			);
			return;
		}

		$code     = (string) $result['code'];
		$resolved = (string) $result['resolved'];

		$message = \__( 'Subfolder validation failed.', 'backupridge' );
		switch ( $code ) {
			case 'invalid_chars':
				$message = \__( 'Use only letters, numbers, dashes, underscores, and forward slashes.', 'backupridge' );
				break;
			case 'traversal':
				$message = \__( 'Absolute paths and traversal segments are not allowed.', 'backupridge' );
				break;
			case 'too_long':
				$message = \__( 'Subfolder is too long.', 'backupridge' );
				break;
			case 'outside_uploads':
				$message = \__( 'Could not resolve an uploads-based backup path.', 'backupridge' );
				break;
			case 'mkdir_failed':
				$message = \__( 'The directory could not be created. Check permissions and parent folders.', 'backupridge' );
				break;
			case 'not_writable':
				$message = \__( 'That directory is not writable by the web server.', 'backupridge' );
				break;
			default:
				break;
		}

		$this->send_error(
			$message,
			400,
			'' !== $resolved ? [ 'resolved' => $resolved ] : []
		);
	}


	/**
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_preview_filename_prefix(): void {
		\backupridge_verify_ajax_request();

		$key     = isset( $_POST['prefix_key'] ) ? \sanitize_text_field( \wp_unslash( $_POST['prefix_key'] ) ) : 'backupridge';
		$allowed = [ 'backupridge', 'site_url', 'site_name' ];
		if ( ! \in_array( $key, $allowed, true ) ) {
			$key = 'backupridge';
		}

		$engine = new FilenameTemplate();
		$prefix = $engine->resolve_prefix( $key, null, null );
		$stem   = $engine->build_backup_stem( $prefix, \time() );

		$this->send_success(
			[
				'preview' => $stem,
			]
		);
	}

	/**
	 * Handle retention_preview AJAX request: a read-only dry run of the retention policy the
	 * user is about to save, against their real backup history (#414, part of epic #418).
	 *
	 * Deletes nothing -- runs {@see RetentionPreviewBuilder} (which only reads job records) over
	 * the *unsaved* posted mode/values, never the currently-saved settings, so a user can see
	 * exactly what a policy would do before clicking Save. `retention_mode: 'gfs'` is silently
	 * folded back to count mode when the advanced_retention gate is not enabled (unlicensed Pro,
	 * {@see SettingsManager::get_effective_retention_policy()}'s "ignored, not an error" rule so
	 * a preview can never show GFS behavior a save would not actually apply.
	 *
	 * An optional `schedule_id` (#415) scopes the preview to that schedule's own job pool
	 * (jobs with a matching schedule_id) instead of the global (no schedule_id) partition --
	 * see {@see RetentionPreviewBuilder::preview()}'s `$schedule_id` parameter. Combined with
	 * `retention_mode: 'inherit'`, this previews exactly what a schedule set to "inherit" would
	 * actually do: the current global effective policy, evaluated against that schedule's own
	 * runs.
	 *
	 * @since 1.35.0
	 * @since 1.36.0 Accepts `schedule_id` and `retention_mode: 'inherit'` (#415).
	 *
	 * @return void
	 */
	public function handle_retention_preview(): void {
		\backupridge_verify_ajax_request();

		$defaults = SettingsManager::get_defaults();

		$mode = isset( $_POST['retention_mode'] ) ? \sanitize_key( (string) \wp_unslash( $_POST['retention_mode'] ) ) : 'count';
		if ( ! \in_array( $mode, [ 'count', 'gfs', 'inherit' ], true ) ) {
			$mode = 'count';
		}

		// Per-schedule preview (#415): filters the job pool by schedule_id instead of the global
		// (no schedule_id) partition. Absent/empty keeps the existing global preview (#414).
		$schedule_id = isset( $_POST['schedule_id'] ) ? \sanitize_text_field( (string) \wp_unslash( $_POST['schedule_id'] ) ) : '';
		$schedule_id = '' !== $schedule_id ? $schedule_id : null;

		$count_raw = isset( $_POST['retention_count'] ) ? (int) $_POST['retention_count'] : (int) $defaults['retention_count'];
		$count     = \max( 1, \min( 100, $count_raw ) );

		// posted 'gfs' without the gate must be reported (and evaluated) as the count fallback,
		// never echoed back as 'gfs' when it was not actually applied.
		$effective_mode = 'count';
		$spec           = [
			'last'    => $count,
			'daily'   => 0,
			'weekly'  => 0,
			'monthly' => 0,
			'yearly'  => 0,
		];

		if ( 'inherit' === $mode ) {
			// 'inherit' has no local spec of its own -- preview the same effective policy
			// matching how Scheduler::cleanup_old_backups() calls it unconditionally.
			$policy         = SettingsManager::get_effective_retention_policy();
			$effective_mode = $policy['mode'];
			$spec           = SettingsManager::get_effective_retention_spec();
		} elseif ( 'gfs' === $mode ) {
		}

		$builder = new RetentionPreviewBuilder( $this->task_manager );
		$runs    = $builder->preview( $spec, \wp_timezone(), $schedule_id );

		$this->send_success(
			\array_merge( [ 'mode' => $effective_mode ], $this->summarize_preview_runs( $runs ) )
		);
	}

	/**
	 * Aggregate {@see RetentionPreviewBuilder::preview()} rows into the counts/bytes summary
	 * shared by {@see handle_retention_preview()} and {@see retention_reduction_preview()}
	 * (#1090). Transitively-retained baselines (#416) are counted separately from the policy's
	 * own kept set, with their own byte total, so the summary never folds "the policy asked to
	 * keep this" and "this survives only because a kept differential still depends on it" into
	 * one misleading number.
	 *
	 * @since 1.40.0
	 *
	 * @param array<int, array{job_id:string, date:int, size:int, status:string, reason:string}> $runs Preview rows.
	 * @return array{runs: array<int, array<string, mixed>>, kept_count: int, deleted_count: int, reclaimed_bytes: int, protected_baseline_count: int, protected_baseline_bytes: int}
	 */
	private function summarize_preview_runs( array $runs ): array {
		$reclaimed_bytes          = 0;
		$kept_count               = 0;
		$deleted_count            = 0;
		$protected_baseline_count = 0;
		$protected_baseline_bytes = 0;
		foreach ( $runs as $run ) {
			$reason = $run['reason'];
			if ( RetentionPreviewBuilder::STATUS_DELETE === $run['status'] ) {
				$reclaimed_bytes += $run['size'];
				++$deleted_count;
			} elseif ( 0 === \strpos( $reason, RetentionPreviewBuilder::REASON_PROTECTED_BASELINE_PREFIX ) ) {
				$protected_baseline_bytes += $run['size'];
				++$protected_baseline_count;
			} else {
				++$kept_count;
			}
		}

		return [
			'runs'                     => $runs,
			'kept_count'               => $kept_count,
			'deleted_count'            => $deleted_count,
			'reclaimed_bytes'          => $reclaimed_bytes,
			'protected_baseline_count' => $protected_baseline_count,
			'protected_baseline_bytes' => $protected_baseline_bytes,
		];
	}

	/**
	 * If saving `$sanitized` over `$previous_settings` would make the effective retention policy
	 * strictly stricter -- deleting more of the site's real, existing backups than the previous
	 * policy would -- return a retention-preview payload (same shape as
	 * {@see handle_retention_preview()}'s response) describing what the new policy would delete.
	 * Returns null when nothing retention-relevant changed, or when the change is a loosening
	 * (e.g. raising the keep-count): both must fire no confirmation and no cleanup pass (#1090).
	 *
	 * Both spec's deletion counts are evaluated against the same, real completed-job history, so
	 * a stricter verdict reflects an actual increase in what gets deleted -- not just a smaller
	 * configured number, which alone doesn't tell you whether anything currently kept would
	 * newly be dropped (e.g. reducing count below the number of backups that already exist).
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $previous_settings Settings before this save.
	 * @param array<string, mixed> $sanitized         Settings about to be saved.
	 * @return array<string, mixed>|null Retention preview payload, or null if no confirmation is needed.
	 */
	private function retention_reduction_preview( array $previous_settings, array $sanitized ): ?array {
		$old_spec = SettingsManager::get_effective_retention_spec( $previous_settings );
		$new_spec = SettingsManager::get_effective_retention_spec( $sanitized );

		if ( $old_spec === $new_spec ) {
			return null;
		}

		$builder = new RetentionPreviewBuilder( $this->task_manager );
		$tz      = \wp_timezone();

		$old_runs = $builder->preview( $old_spec, $tz, null );
		$new_runs = $builder->preview( $new_spec, $tz, null );

		if ( $this->count_deletions( $new_runs ) <= $this->count_deletions( $old_runs ) ) {
			return null;
		}

		$policy = SettingsManager::get_effective_retention_policy( $sanitized );

		return \array_merge( [ 'mode' => $policy['mode'] ], $this->summarize_preview_runs( $new_runs ) );
	}

	/**
	 * Count rows a {@see RetentionPreviewBuilder::preview()} result marks for deletion.
	 *
	 * @since 1.40.0
	 *
	 * @param array<int, array{status: string}> $runs Preview rows.
	 * @return int
	 */
	private function count_deletions( array $runs ): int {
		$count = 0;
		foreach ( $runs as $run ) {
			if ( RetentionPreviewBuilder::STATUS_DELETE === $run['status'] ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Handle save_dashboard_preferences AJAX request.
	 *
	 * Persists "What to back up", "Where to store", and "Note" for the dashboard form.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_save_dashboard_preferences(): void {
		\backupridge_verify_ajax_request();

		$allowed_components = [
			'database', 'themes', 'plugins', 'mu_plugins', 'uploads',
			'wp_content_other', 'wp_core',
		];
		$components         = [];
		$raw_components     = isset( $_POST['components'] ) && \is_array( $_POST['components'] )
			? \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['components'] ) )
			: [];
		foreach ( $allowed_components as $key ) {
			$val                = isset( $raw_components[ $key ] ) ? (string) $raw_components[ $key ] : '';
			$components[ $key ] = ( 'true' === $val || '1' === $val );
		}

		$destinations     = [];
		$destinations_raw = isset( $_POST['destinations'] ) && \is_array( $_POST['destinations'] )
			? \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['destinations'] ) )
			: [];
		foreach ( $destinations_raw as $d ) {
			$destinations[] = $d;
		}
		if ( empty( $destinations ) ) {
			$destinations = [ 'local' ];
		}

		$note = isset( $_POST['note'] ) ? \sanitize_text_field( \wp_unslash( $_POST['note'] ) ) : '';
		$note = \strlen( $note ) > 255 ? \substr( $note, 0, 255 ) : $note;

		$prefs = [
			'components'  => $components,
			'destinations' => $destinations,
			'note'        => $note,
		];
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_dashboard_form_preferences', $prefs, true );

		$this->send_success( [ 'message' => \__( 'Preferences saved.', 'backupridge' ) ] );
	}

	/**
	 * Handle save_dashboard_list_preferences AJAX request.
	 *
	 * Persists backup history list view: filters, sort, and per-page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_save_dashboard_list_preferences(): void {
		\backupridge_verify_ajax_request();

		$allowed_status     = [ 'complete', 'running', 'failed', 'aborted', 'queued', 'pending' ];
		$allowed_components = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
		$allowed_sort_cols  = [ 'date', 'duration', 'size', 'status' ];
		$allowed_directions = [ 'asc', 'desc' ];
		$allowed_per_page   = [ 10, 25, 50 ];

		$status_raw = isset( $_POST['status'] ) && \is_array( $_POST['status'] ) ? \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['status'] ) ) : [];
		$status     = \array_values( \array_intersect( $status_raw, $allowed_status ) );

		$date_from = isset( $_POST['date_from'] ) ? \sanitize_text_field( \wp_unslash( $_POST['date_from'] ) ) : '';
		$date_to   = isset( $_POST['date_to'] ) ? \sanitize_text_field( \wp_unslash( $_POST['date_to'] ) ) : '';

		$components_raw = isset( $_POST['components'] ) && \is_array( $_POST['components'] ) ? \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['components'] ) ) : [];
		$components     = \array_values( \array_intersect( $components_raw, $allowed_components ) );

		$storage = isset( $_POST['storage'] ) ? \sanitize_text_field( \wp_unslash( $_POST['storage'] ) ) : '';

		$show_fileless = isset( $_POST['show_fileless'] ) ? filter_var( \sanitize_text_field( \wp_unslash( $_POST['show_fileless'] ) ), FILTER_VALIDATE_BOOLEAN ) : false;

		$sort_column = isset( $_POST['sort_column'] ) ? \sanitize_text_field( \wp_unslash( $_POST['sort_column'] ) ) : 'date';
		if ( ! \in_array( $sort_column, $allowed_sort_cols, true ) ) {
			$sort_column = 'date';
		}

		$sort_direction = isset( $_POST['sort_direction'] ) ? \sanitize_text_field( \wp_unslash( $_POST['sort_direction'] ) ) : 'desc';
		if ( ! \in_array( $sort_direction, $allowed_directions, true ) ) {
			$sort_direction = 'desc';
		}

		$per_page = isset( $_POST['per_page'] ) ? (int) $_POST['per_page'] : 10;
		if ( ! \in_array( $per_page, $allowed_per_page, true ) ) {
			$per_page = 10;
		}

		$prefs = [
			'filters'  => [
				'status'        => $status,
				'date_from'     => $date_from,
				'date_to'       => $date_to,
				'components'    => $components,
				'storage'       => $storage,
				'show_fileless' => $show_fileless,
			],
			'sort'     => [
				'column'    => $sort_column,
				'direction' => $sort_direction,
			],
			'per_page' => $per_page,
		];
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_dashboard_list_preferences', $prefs, true );

		$this->send_success( [ 'message' => \__( 'List preferences saved.', 'backupridge' ) ] );
	}

	/**
	 * Handle dismiss_onboarding AJAX request.
	 *
	 * The saved step is deliberately kept: re-entering the guide from the setup
	 * checklist strip after Skip should resume where the user left off (#710).
	 *
	 * @return void
	 * @throws \Exception If request verification fails.
	 */
	public function handle_dismiss_onboarding(): void {
		\backupridge_verify_ajax_request();
		\update_user_meta( \get_current_user_id(), 'backupridge_onboarding_dismissed', 1 );
		$this->send_success( [ 'message' => \__( 'Onboarding dismissed.', 'backupridge' ) ] );
	}

	/**
	 * Soft-dismiss the onboarding wizard ("not now": X / Esc / backdrop / welcome
	 * bar). Stops the auto-open on later Dashboard loads without declining
	 * onboarding and without clearing saved progress (#710).
	 *
	 * @return void
	 */
	public function handle_snooze_onboarding(): void {
		\backupridge_verify_ajax_request();
		\update_user_meta( \get_current_user_id(), 'backupridge_onboarding_snoozed', 1 );
		$this->send_success( [ 'message' => \__( 'Setup guide hidden.', 'backupridge' ) ] );
	}

	/**
	 * Persist dismissal of the dashboard setup checklist strip (per user).
	 *
	 * @return void
	 */
	public function handle_dismiss_setup_strip(): void {
		\backupridge_verify_ajax_request();
		\update_user_meta( \get_current_user_id(), 'backupridge_setup_strip_dismissed', 1 );
		$this->send_success( [ 'message' => \__( 'Setup checklist dismissed.', 'backupridge' ) ] );
	}

	/**
	 * Persist permanent dismissal of the one-time offsite-protection card (#311).
	 *
	 * @return void
	 */
	public function handle_dismiss_offsite_card(): void {
		\backupridge_verify_ajax_request();
		\update_user_meta( \get_current_user_id(), 'backupridge_offsite_card_dismissed', 1 );
		$this->send_success( [ 'message' => \__( 'Dismissed.', 'backupridge' ) ] );
	}

	/**
	 * Persist a dismissal of the WP.org review-request notice (#311).
	 *
	 * `reason` distinguishes the three dismiss actions the notice offers:
	 * - 'already_did': permanent, the user says they already left a review.
	 * - 'snooze': re-ask in 30 days.
	 * - 'dismiss': permanent, the user opted out ("No thanks").
	 *
	 * @return void
	 */
	public function handle_dismiss_review_request(): void {
		\backupridge_verify_ajax_request();
		$reason = isset( $_POST['reason'] ) ? \sanitize_text_field( \wp_unslash( $_POST['reason'] ) ) : '';
		if ( ! \in_array( $reason, [ 'already_did', 'snooze', 'dismiss' ], true ) ) {
			$reason = 'dismiss';
		}

		$user_id = \get_current_user_id();
		if ( 'snooze' === $reason ) {
			\update_user_meta( $user_id, 'backupridge_review_request_snoozed_until', \time() + 30 * \DAY_IN_SECONDS );
		} else {
			\update_user_meta( $user_id, 'backupridge_review_request_dismissed', 1 );
			\delete_user_meta( $user_id, 'backupridge_review_request_snoozed_until' );
		}

		$this->send_success( [ 'message' => \__( 'Preference saved.', 'backupridge' ) ] );
	}

	/**
	 * Persist a permanent dismissal of the "bought Pro?" Dashboard notice (plugin#1326).
	 *
	 * @return void
	 */
	public function handle_dismiss_pro_download_notice(): void {
		\backupridge_verify_ajax_request();
		\update_user_meta( \get_current_user_id(), 'backupridge_pro_download_notice_dismissed', 1 );
		$this->send_success( [ 'message' => \__( 'Dismissed.', 'backupridge' ) ] );
	}

	/**
	 * Dismiss the "site rescued" notice (#1013, part of self-healing epic #1009) for
	 * the current user only -- a rescue for a different job still shows to them, and
	 * this dismissal has no effect on other users.
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public function handle_dismiss_site_rescued(): void {
		\backupridge_verify_ajax_request();
		$job_id = isset( $_POST['job_id'] ) ? \sanitize_text_field( \wp_unslash( $_POST['job_id'] ) ) : '';
		if ( '' === $job_id ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}
		\BackupRidge\Core\RescueRecordStore::dismiss( $job_id, \get_current_user_id() );
		$this->send_success( [ 'message' => \__( 'Preference saved.', 'backupridge' ) ] );
	}

	/**
	 * Persist onboarding wizard step (0–3) for resume until Finish or Skip.
	 *
	 * @return void
	 */
	public function handle_save_onboarding_step(): void {
		\backupridge_verify_ajax_request();
		$step_raw = \sanitize_text_field( \wp_unslash( $_POST['step'] ?? '' ) );
		$step     = \is_numeric( $step_raw ) ? (int) $step_raw : 0;
		if ( $step < 0 || $step > 3 ) {
			$step = 0;
		}
		\update_user_meta( \get_current_user_id(), 'backupridge_onboarding_last_step', $step );
		$this->send_success( [ 'step' => $step ] );
	}

	/**
	 * Handle detect_host AJAX request.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_detect_host(): void {
		\backupridge_verify_ajax_request();

		$detector     = new \BackupRidge\Utils\HostCapabilityDetector();
		$capabilities = $detector->detect();
		$suggestions  = $detector->suggest_settings( $capabilities );
		$recommended  = $detector->recommend_preset_id( $capabilities );
		$explanation  = $detector->explain( $capabilities );

		$this->send_success(
			[
				'capabilities'       => $capabilities,
				'suggestions'        => $suggestions,
				'recommended_preset' => $recommended,
				'explanation'        => $explanation,
			]
		);
	}

	/**
	 * Handle apply_recommended_settings AJAX request (#521).
	 *
	 * One-click version of the existing detect -> review -> save flow
	 * (handle_detect_host() above, reviewed via the settings form, then saved via
	 * handle_save_settings()): runs the same detect()/suggest_settings() and
	 * immediately merges the suggestion into the current settings and saves,
	 * instead of requiring the user to find "Auto-detect host capabilities" in
	 * Settings, review the raw values, and save manually.
	 *
	 * The merge mirrors exactly what the JS review flow does
	 * (backupridgeAdmin.Settings.applySuggestions(): only the performance-tuning
	 * keys returned by suggest_settings() are overwritten on top of the existing
	 * settings, and performance_preset is set to 'auto_detect') so the two paths
	 * produce identical saved settings for the same detected profile. The
	 * review-first flow remains available for advanced users who want to inspect
	 * or tweak values before saving; this is an additional fast path, not a
	 * replacement.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_apply_recommended_settings(): void {
		\backupridge_verify_ajax_request();

		$detector     = new \BackupRidge\Utils\HostCapabilityDetector();
		$capabilities = $detector->detect();
		$suggestions  = $detector->suggest_settings( $capabilities );
		$recommended  = $detector->recommend_preset_id( $capabilities );
		$explanation  = $detector->explain( $capabilities );

		$current                        = $this->settings_manager->get_all();
		$settings                       = \array_merge( $current, $suggestions );
		$settings['performance_preset'] = 'auto_detect';

		$result = $this->settings_manager->validate( $settings );

		if ( ! $result['valid'] ) {
			$this->send_error(
				\__( 'Could not apply recommended settings.', 'backupridge' ),
				400,
				$result['errors']
			);
			return;
		}

		try {
			$this->settings_manager->save( $settings );
		} catch ( \InvalidArgumentException $e ) {
			$this->send_error( $e->getMessage(), 400 );
			return;
		}

		$extras = $this->save_schedule_and_get_response_extras( $result['sanitized'] );

		$this->send_success(
			\array_merge(
				[
					'message'            => \__( 'Recommended settings applied.', 'backupridge' ),
					'settings'           => $result['sanitized'],
					'suggestions'        => $suggestions,
					'capabilities'       => $capabilities,
					'recommended_preset' => $recommended,
					'explanation'        => $explanation,
				],
				$extras
			)
		);
	}

	/**
	 * Handle reset_host_profile AJAX request (#1027): the recovery affordance
	 * for an operator who suspects HostPerformanceProfile was pinned to a
	 * misleading value by an anomalous episode and does not want to wait out
	 * the 45-day staleness horizon. Clears every learned measurement so the
	 * next backups re-learn this host from scratch; never touches saved
	 * settings themselves.
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public function handle_reset_host_profile(): void {
		\backupridge_verify_ajax_request();

		\BackupRidge\Utils\HostPerformanceProfile::reset_profile();

		$this->send_success(
			[
				'message' => \__( 'Measured host profile reset. The next backups will re-learn it.', 'backupridge' ),
			]
		);
	}

	/**
	 * Handle loopback self-call test.
	 *
	 * Confirms that a non-blocking POST to admin-ajax.php can execute a handler in
	 * a separate request by validating the challenge token and writing a confirmation transient.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_loopback_test(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Internal loopback probe, token-validated below.
		$token = \sanitize_text_field( \wp_unslash( $_POST['token'] ?? $_GET['token'] ?? '' ) );
		if ( '' === $token ) {
			\status_header( 400 );
			\wp_die( 'missing_token' );
		}

		$challenge = \get_transient( 'backupridge_loopback_challenge' );
		if ( ! \is_array( $challenge ) || ! isset( $challenge['token'] ) || ! \is_string( $challenge['token'] ) ) {
			\status_header( 403 );
			\wp_die( 'invalid_challenge' );
		}

		$challenge_token = $challenge['token'];
		$token_matches   = \function_exists( 'hash_equals' ) ? \hash_equals( $challenge_token, $token ) : ( $challenge_token === $token );
		if ( ! $token_matches ) {
			\status_header( 403 );
			\wp_die( 'invalid_token' );
		}

		\set_transient( 'backupridge_loopback_confirm_' . \md5( $token ), '1', 30 );
		\status_header( 200 );
		\wp_die( 'ok' );
	}

	/**
	 * Handle export_encryption_key request: download the archive-encryption key as a
	 * small text file (#775). Without a saved copy of this key, encrypted backups are
	 * permanently unrecoverable once the site/server is lost.
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public function handle_export_encryption_key(): void {
		\backupridge_verify_download_request();

		// way to keep access to already-encrypted local backups. Nonce + capability are enforced by
		// backupridge_verify_download_request() above. Read-only: never mints a key, never logs it.
		$key = \BackupRidge\Restore\EncryptedArchiveGuard::read_key_hex();
		if ( '' === $key ) {
			\wp_die( \esc_html__( 'No archive encryption key is stored on this site.', 'backupridge' ), '', 404 );
		}
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_archive_encryption_key_exported', true, false );

		$site = \function_exists( 'home_url' ) ? \wp_parse_url( \home_url(), PHP_URL_HOST ) : '';
		$site = \is_string( $site ) && '' !== $site ? $site : 'site';

		$contents  = "BackupRidge archive encryption key\n";
		$contents .= 'Site: ' . $site . "\n";
		$contents .= 'Exported: ' . \gmdate( 'Y-m-d H:i:s' ) . " UTC\n\n";
		$contents .= $key . "\n\n";
		$contents .= "Keep this file safe and private. Anyone with this key can decrypt your backup archives.\n";
		$contents .= "If you lose this key, encrypted backups cannot be recovered -- not even by BackupRidge support.\n";
		$contents .= "To restore an encrypted backup on a new site, install BackupRidge Pro and paste this key into BackupRidge -> Settings -> Encryption before restoring.\n";

		$filename = 'backupridge-encryption-key-' . \sanitize_file_name( $site ) . '-' . \gmdate( 'Ymd-His' ) . '.txt';

		if ( ! \headers_sent() ) {
			\header( 'Content-Type: text/plain; charset=utf-8' );
			\header( 'Content-Disposition: attachment; filename="' . \esc_attr( $filename ) . '"' );
			\header( 'Content-Length: ' . (string) \strlen( $contents ) );
			\header( 'Cache-Control: no-cache, must-revalidate' );
			\header( 'Referrer-Policy: no-referrer' );
			\header( 'X-Robots-Tag: noindex, nofollow' );
		}

		// fwrite (not echo) a plain-text, non-HTML response: nothing here needs HTML escaping,
		// and echo of a dynamic string is what WPCS's output-escaping sniff watches for.
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Writing directly to php://output; WP_Filesystem has no output-stream equivalent.
		$handle = \fopen( 'php://output', 'wb' );
		if ( false !== $handle ) {
			\fwrite( $handle, $contents );
			\fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
		$this->exit_after_raw_response();
	}

}
