<?php
/**
 * Server-side recovery for an interactive pre-update snapshot whose update never ran (#1407).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class PreUpdateStalledUpdates
 *
 * The interactive interceptor (#781, `backupridge-pre-update.js`) only lets the real
 * update through from inside the browser tab that requested the snapshot. If that tab is
 * closed, navigated away or throttled before the snapshot finishes, the snapshot completes
 * but the update silently never runs (#1405). This class is the server-side half that JS
 * cannot provide: it recognises that state from data the job already carries, so no new
 * persistence is needed.
 *
 * A job is *stalled* when it is a completed, recent, interactive `pre_update` snapshot and
 * at least one of its targets is still offered at the exact version the snapshot was taken
 * for. That is deliberately the opposite outcome of {@see PreUpdateSnapshotStampingGuard}
 * (update outran a still-running snapshot): a stalled job is terminal, a stamped one is not,
 * so the two can never describe the same job.
 *
 * Two consumers: an admin notice telling the site owner the restore point is ready, and
 * the AJAX trigger, which treats a stalled job as covering an immediate retry so the
 * retry proceeds at once instead of taking a second snapshot after the 10-minute
 * freshness window has passed.
 *
 * @since 1.45.3
 */
class PreUpdateStalledUpdates {

	/**
	 * How long after the snapshot was requested an unapplied update still counts as stalled.
	 * Matches the auto-update path's default defer cap (24h).
	 *
	 * @since 1.45.3
	 */
	public const MAX_AGE_SECONDS = 86400;

	/**
	 * Option holding dismissed job ids: `job_id => dismissed_at`.
	 *
	 * @since 1.45.3
	 */
	public const DISMISSED_OPTION = 'backupridge_stalled_update_dismissed';

	/**
	 * Query arg / nonce action prefix for the notice's dismiss link.
	 *
	 * @since 1.45.3
	 */
	public const DISMISS_ARG = 'backupridge_dismiss_stalled_update';

	/**
	 * Register the notice and dismiss hooks. Called once from Plugin::init() in wp-admin.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'admin_init', [ self::class, 'maybe_handle_dismiss' ] );
		\add_action( 'admin_notices', [ self::class, 'render_notice' ] );
	}

	/**
	 * Targets of a job whose update is still pending at the version the snapshot covered.
	 *
	 * Pure: the version lookup is injected so this is unit-testable without WordPress.
	 * Returns an empty array when the job is not a recent, completed, interactive
	 * `pre_update` snapshot, so callers can treat "non-empty" as "stalled".
	 *
	 * @since 1.45.3
	 *
	 * @param array<string, mixed>             $job               Job record.
	 * @param callable(string, string): string $available_version Returns the version currently offered for (type, slug), or ''.
	 * @param int                              $now               Current timestamp.
	 * @return array<int, array{type:string, slug:string, name:string, from_version:string, to_version:string}>
	 */
	public static function stalled_targets( array $job, callable $available_version, int $now ): array {
		if ( 'pre_update' !== ( $job['type'] ?? '' ) ) {
			return [];
		}
		if ( ! \in_array( $job['status'] ?? '', [ 'complete', 'complete_with_warnings' ], true ) ) {
			return [];
		}
		$metadata = \is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		if ( 'interactive' !== ( $metadata['initiator'] ?? '' ) ) {
			return [];
		}
		$requested_at = (int) ( $metadata['requested_at'] ?? $job['created_at'] ?? 0 );
		if ( $requested_at <= 0 || ( $now - $requested_at ) > self::MAX_AGE_SECONDS ) {
			return [];
		}

		$stalled = [];
		foreach ( \is_array( $metadata['targets'] ?? null ) ? $metadata['targets'] : [] as $target ) {
			if ( ! \is_array( $target ) ) {
				continue;
			}
			$to_version = (string) ( $target['to_version'] ?? '' );
			if ( '' === $to_version ) {
				// No recorded version: cannot tell "still pending" from "applied and re-offered".
				continue;
			}
			$type = (string) ( $target['type'] ?? '' );
			$slug = (string) ( $target['slug'] ?? '' );
			if ( $available_version( $type, $slug ) === $to_version ) {
				$stalled[] = [
					'type'         => $type,
					'slug'         => $slug,
					'name'         => (string) ( $target['name'] ?? $slug ),
					'from_version' => (string) ( $target['from_version'] ?? '' ),
					'to_version'   => $to_version,
				];
			}
		}
		return $stalled;
	}

	/**
	 * Fill in `from_version`/`to_version` for targets the browser could not scrape, so the
	 * job records exactly which update the snapshot was taken for.
	 *
	 * @since 1.45.3
	 *
	 * @param array<int, array<string, string>> $targets Sanitized targets.
	 * @return array<int, array<string, string>>
	 */
	public static function enrich_targets( array $targets ): array {
		foreach ( $targets as $i => $target ) {
			if ( '' === ( $target['to_version'] ?? '' ) ) {
				$targets[ $i ]['to_version'] = self::offered_version( $target['type'], $target['slug'] );
			}
			if ( '' === ( $target['from_version'] ?? '' ) ) {
				$targets[ $i ]['from_version'] = self::installed_version( $target['type'], $target['slug'] );
			}
		}
		return $targets;
	}

	/**
	 * A stalled job that already covers every one of the requested targets, if any -- so a
	 * retry of the same update can proceed without a second snapshot.
	 *
	 * @since 1.45.3
	 *
	 * @param TaskManager                       $task_manager Task manager.
	 * @param array<int, array<string, string>> $targets      Requested targets (type + slug).
	 * @return array<string, mixed>|null
	 */
	public static function find_covering_job( TaskManager $task_manager, array $targets ): ?array {
		if ( empty( $targets ) ) {
			return null;
		}
		foreach ( self::find_stalled_jobs( $task_manager, false ) as $item ) {
			$have = [];
			foreach ( $item['targets'] as $t ) {
				$have[ $t['type'] . ':' . $t['slug'] ] = true;
			}
			$covered = true;
			foreach ( $targets as $t ) {
				if ( empty( $have[ $t['type'] . ':' . $t['slug'] ] ) ) {
					$covered = false;
					break;
				}
			}
			if ( $covered ) {
				return $item['job'];
			}
		}
		return null;
	}

	/**
	 * Recent stalled jobs, newest first.
	 *
	 * @since 1.45.3
	 *
	 * @param TaskManager $task_manager     Task manager.
	 * @param bool        $exclude_dismissed Whether to drop jobs whose notice was dismissed.
	 * @return array<int, array{job: array<string, mixed>, targets: array<int, array<string, string>>}>
	 */
	public static function find_stalled_jobs( TaskManager $task_manager, bool $exclude_dismissed = true ): array {
		$dismissed = $exclude_dismissed ? (array) \get_option( self::DISMISSED_OPTION, [] ) : [];
		$found     = [];
		$result    = $task_manager->list_jobs( 1, 50 );
		foreach ( $result['jobs'] ?? [] as $job ) {
			if ( isset( $dismissed[ (string) ( $job['id'] ?? '' ) ] ) ) {
				continue;
			}
			$targets = self::stalled_targets( $job, [ self::class, 'offered_version' ], \time() );
			if ( ! empty( $targets ) ) {
				$found[] = [ 'job' => $job, 'targets' => $targets ];
			}
		}
		return $found;
	}

	/**
	 * Version WordPress currently offers for a target, or '' when none.
	 *
	 * @since 1.45.3
	 *
	 * @param string $type Target type.
	 * @param string $slug Plugin directory slug, theme stylesheet, or the core slug ('wordpress').
	 * @return string
	 */
	public static function offered_version( string $type, string $slug ): string {
		if ( 'plugin' === $type ) {
			$transient = \get_site_transient( 'update_plugins' );
			foreach ( \is_object( $transient ) && \is_array( $transient->response ?? null ) ? $transient->response : [] as $basename => $offer ) {
				$dir = false !== \strpos( (string) $basename, '/' ) ? \dirname( (string) $basename ) : (string) $basename;
				if ( $dir === $slug && \is_object( $offer ) ) {
					return (string) ( $offer->new_version ?? '' );
				}
			}
		} elseif ( 'theme' === $type ) {
			$transient = \get_site_transient( 'update_themes' );
			$offer     = \is_object( $transient ) && \is_array( $transient->response ?? null ) ? ( $transient->response[ $slug ] ?? null ) : null;
			return \is_array( $offer ) ? (string) ( $offer['new_version'] ?? '' ) : '';
		} elseif ( 'core' === $type ) {
			$transient = \get_site_transient( 'update_core' );
			$first     = \is_object( $transient ) && \is_array( $transient->updates ?? null ) ? ( $transient->updates[0] ?? null ) : null;
			if ( \is_object( $first ) && 'upgrade' === ( $first->response ?? '' ) ) {
				return (string) ( $first->current ?? '' );
			}
		}
		return '';
	}

	/**
	 * Currently installed version of a target, or ''.
	 *
	 * @since 1.45.3
	 *
	 * @param string $type Target type.
	 * @param string $slug Plugin directory slug, theme stylesheet, or the core slug ('wordpress').
	 * @return string
	 */
	private static function installed_version( string $type, string $slug ): string {
		if ( 'plugin' === $type && \function_exists( 'get_plugins' ) ) {
			foreach ( \get_plugins() as $basename => $data ) {
				$dir = false !== \strpos( $basename, '/' ) ? \dirname( $basename ) : $basename;
				if ( $dir === $slug ) {
					return (string) ( $data['Version'] ?? '' );
				}
			}
		} elseif ( 'theme' === $type && '' !== $slug ) {
			return (string) \wp_get_theme( $slug )->get( 'Version' );
		} elseif ( 'core' === $type ) {
			return (string) \get_bloginfo( 'version' );
		}
		return '';
	}

	/**
	 * Remember that a job's notice was dismissed.
	 *
	 * @since 1.45.3
	 *
	 * @param string $job_id Job id.
	 * @return void
	 */
	public static function dismiss( string $job_id ): void {
		if ( '' === $job_id ) {
			return;
		}
		$dismissed = (array) \get_option( self::DISMISSED_OPTION, [] );
		$cutoff    = \time() - self::MAX_AGE_SECONDS;
		$dismissed = \array_filter(
			$dismissed,
			static function ( $ts ) use ( $cutoff ) {
				return (int) $ts >= $cutoff;
			}
		);

		$dismissed[ $job_id ] = \time();
		\update_option( self::DISMISSED_OPTION, $dismissed, false );
	}

	/**
	 * `admin_init` callback: handle the notice's dismiss link.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public static function maybe_handle_dismiss(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via check_admin_referer() below.
		$job_id = isset( $_GET[ self::DISMISS_ARG ] ) ? \sanitize_text_field( \wp_unslash( (string) $_GET[ self::DISMISS_ARG ] ) ) : '';
		if ( '' === $job_id || ! self::current_user_can_update() ) {
			return;
		}
		\check_admin_referer( self::DISMISS_ARG . '_' . $job_id );
		self::dismiss( $job_id );
		\wp_safe_redirect( \remove_query_arg( [ self::DISMISS_ARG, '_wpnonce' ] ) );
		exit;
	}

	/**
	 * `admin_notices` callback.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		if ( ! self::current_user_can_update() ) {
			return;
		}
		$screen = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || ! \in_array( $screen->id, [ 'dashboard', 'plugins', 'plugins-network', 'themes', 'themes-network', 'update-core', 'update-core-network' ], true ) ) {
			return;
		}

		foreach ( self::find_stalled_jobs( new TaskManager() ) as $item ) {
			$names       = [];
			$screen_file = 'plugins.php';
			foreach ( $item['targets'] as $target ) {
				$names[] = '' !== $target['to_version']
					? \sprintf( '%s %s → %s', $target['name'], $target['from_version'], $target['to_version'] )
					: $target['name'];
				if ( 'plugin' !== $target['type'] ) {
					$screen_file = 'core' === $target['type'] ? 'update-core.php' : 'themes.php';
				}
			}
			$job_id  = (string) ( $item['job']['id'] ?? '' );
			$dismiss = \wp_nonce_url( \add_query_arg( self::DISMISS_ARG, $job_id ), self::DISMISS_ARG . '_' . $job_id );

			\BackupRidge\Admin\NoticeRenderer::render(
				[
					'title'    => \__( 'BackupRidge: the update never started -- your restore point is ready', 'backupridge' ),
					'severity' => 'warning',
					'details'  => \sprintf(
						/* translators: %s: comma-separated list of updates, e.g. "Akismet 5.3 → 5.4". */
						\__( 'BackupRidge finished the restore point for %s, but the update itself never started — the browser tab that was waiting was probably closed or left before it finished. Your restore point is ready.', 'backupridge' ),
						\implode( ', ', $names )
					),
					'actions'  => [
						[
							'label'   => \__( 'Open the updates screen and click Update again — it will start immediately without a new restore point.', 'backupridge' ),
							'url'     => \self_admin_url( $screen_file ),
							'primary' => true,
						],
						[
							'label' => \__( 'Dismiss', 'backupridge' ),
							'url'   => $dismiss,
						],
					],
				]
			);
		}
	}

	/**
	 * Whether the current user may run any kind of update.
	 *
	 * @since 1.45.3
	 *
	 * @return bool
	 */
	private static function current_user_can_update(): bool {
		return \current_user_can( 'update_plugins' ) || \current_user_can( 'update_themes' ) || \current_user_can( 'update_core' );
	}
}
