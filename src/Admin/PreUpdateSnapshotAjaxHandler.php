<?php
/**
 * AJAX handler for pre-update snapshot requests.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\PreUpdateSnapshotManager;
use BackupRidge\Core\PreUpdateStalledUpdates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in backupridge_verify_pre_update_ajax_nonce() before dispatching.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized/decoded in handle_request_snapshot() after verification.

/**
 * Handles the wp-admin update-flow interception AJAX request (#781, part of epic #778).
 *
 * Dispatched from the plugins/themes/update-core screens right before an update runs (see
 * assets/js/src/backupridge-pre-update.js). Deliberately gated on update_plugins/themes/core
 * rather than manage_options -- see {@see backupridge_verify_pre_update_ajax_nonce()}.
 *
 * @since 1.34.0
 */
class PreUpdateSnapshotAjaxHandler extends AjaxHandler {

	/**
	 * Required WP capability per update target type.
	 *
	 * @since 1.34.0
	 */
	private const REQUIRED_CAPABILITY = [
		'plugin' => 'update_plugins',
		'theme'  => 'update_themes',
		'core'   => 'update_core',
	];

	/**
	 * Register wp_ajax hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_request_pre_update_snapshot', [ $this, 'handle_request_snapshot' ] );
	}

	/**
	 * Handle the pre-update snapshot request.
	 *
	 * @return void
	 */
	public function handle_request_snapshot(): void {
		\backupridge_verify_pre_update_ajax_nonce();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- JSON-decoded and validated below; targets carry no HTML.
		$raw_targets = isset( $_POST['targets'] ) ? \wp_unslash( (string) $_POST['targets'] ) : '';
		$decoded     = \json_decode( $raw_targets, true );
		$targets     = \is_array( $decoded ) ? $this->sanitize_targets( $decoded ) : [];

		if ( empty( $targets ) ) {
			$this->send_error( \__( 'No valid update targets were provided.', 'backupridge' ), 400 );
			return;
		}

		// sanitize_targets() only admits types present in REQUIRED_CAPABILITY, so every
		// lookup below resolves to a real capability string.
		$required_caps = [];
		foreach ( $targets as $target ) {
			$required_caps[ self::REQUIRED_CAPABILITY[ $target['type'] ] ] = true;
		}
		foreach ( \array_keys( $required_caps ) as $cap ) {
			if ( ! \current_user_can( $cap ) ) {
				$this->send_error( \__( 'Unauthorized access.', 'backupridge' ), 403 );
				return;
			}
		}

		$settings = $this->settings_manager->get_all();

		if ( empty( $settings['pre_update_snapshot_enabled'] ) ) {
			$this->send_success( [ 'action' => 'skipped', 'reason' => 'disabled' ] );
			return;
		}

		if ( empty( $settings['pre_update_snapshot_protect_themes_core'] ) ) {
			$targets = \array_values(
				\array_filter(
					$targets,
					static function ( $target ) {
						return 'plugin' === $target['type'];
					}
				)
			);
		}

		if ( empty( $targets ) ) {
			$this->send_success( [ 'action' => 'skipped', 'reason' => 'protection_disabled_for_type' ] );
			return;
		}

		// Record which exact update each target is being snapshotted for, so a snapshot that
		// finishes after the requesting tab is gone can be recognised as "update never ran"
		// (#1407) rather than looking like any other finished backup.
		$targets = PreUpdateStalledUpdates::enrich_targets( $targets );

		$include_database = ! empty( $settings['pre_update_snapshot_include_database'] );
		$components       = PreUpdateSnapshotManager::build_components_for_targets( $targets, $include_database );

		// A finished snapshot whose update never ran also covers an immediate retry, however
		// long ago it finished (up to the stalled-update cap), so the retry proceeds at once
		// instead of snapshotting a second time once the freshness window has passed.
		$recent = PreUpdateSnapshotManager::find_recent_covering_job( $this->task_manager, $components )
			?? PreUpdateStalledUpdates::find_covering_job( $this->task_manager, $targets );
		if ( null !== $recent ) {
			$this->send_success(
				[
					'action' => 'skipped',
					'reason' => 'recent_backup_covers',
					'job_id' => $recent['id'] ?? null,
				]
			);
			return;
		}

		$job_queue_manager = $this->require_job_queue_manager( 'backupridge_request_pre_update_snapshot' );
		if ( null === $job_queue_manager ) {
			return;
		}

		// Async dispatch (the JobQueueManager default): the job is created and handed off
		// to the scheduler's loopback/cron start, so this request returns immediately with
		// a job_id to poll rather than blocking on the snapshot itself.
		$manager = new PreUpdateSnapshotManager( $job_queue_manager );
		$result  = $manager->request_snapshot(
			$targets,
			'interactive',
			[ 'include_database' => $include_database ]
		);

		if ( 'rejected' === $result['action'] ) {
			$this->send_success(
				[
					'action' => 'in_progress',
					'job_id' => $result['existing_job_id'] ?? null,
				]
			);
			return;
		}

		$job = $result['job'];
		$this->send_success(
			[
				'action' => $result['action'],
				'job_id' => null !== $job ? ( $job['id'] ?? null ) : null,
			]
		);
	}

	/**
	 * Sanitize the raw decoded targets payload: keep only well-formed entries with a
	 * recognized type.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, mixed> $raw Raw decoded JSON targets.
	 * @return array<int, array{type:string, slug:string, name:string, from_version:string, to_version:string}>
	 */
	private function sanitize_targets( array $raw ): array {
		$sanitized = [];
		foreach ( $raw as $item ) {
			if ( ! \is_array( $item ) ) {
				continue;
			}
			$type = isset( $item['type'] ) ? \sanitize_key( (string) $item['type'] ) : '';
			if ( ! \array_key_exists( $type, self::REQUIRED_CAPABILITY ) ) {
				continue;
			}
			$sanitized[] = [
				'type'         => $type,
				'slug'         => isset( $item['slug'] ) ? \sanitize_text_field( (string) $item['slug'] ) : '',
				'name'         => isset( $item['name'] ) ? \sanitize_text_field( (string) $item['name'] ) : '',
				'from_version' => isset( $item['from_version'] ) ? \sanitize_text_field( (string) $item['from_version'] ) : '',
				'to_version'   => isset( $item['to_version'] ) ? \sanitize_text_field( (string) $item['to_version'] ) : '',
			];
		}
		return $sanitized;
	}
}
