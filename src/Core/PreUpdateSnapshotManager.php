<?php
/**
 * Pre-update snapshot request builder.
 *
 * @package BackupRidge
 * @since 1.34.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class PreUpdateSnapshotManager
 *
 * Turns an "about to update these plugins/themes/core" intent into a component-scoped
 * immediately before a WordPress update, distinct from scheduled/manual backups so it
 * gets its own retention bucket (see {@see Scheduler::cleanup_pre_update_snapshots()}).
 *
 * This class only builds and submits the request; the wp-admin interactive trigger
 * (#781) and the background auto-update trigger (#782) call {@see request_snapshot()}
 * from their own hook points. Rollback (#783) reads the `update_metadata` this class
 * stamps on the job to render "Plugin X 1.2.3 → 1.3.0".
 *
 * @since 1.34.0
 */
class PreUpdateSnapshotManager {

	/**
	 * Valid update target types.
	 *
	 * @since 1.34.0
	 */
	private const VALID_TARGET_TYPES = [ 'plugin', 'theme', 'core' ];

	/**
	 * Valid initiator values for update_metadata.
	 *
	 * @since 1.34.0
	 */
	private const VALID_INITIATORS = [ 'interactive', 'auto_update' ];

	/**
	 * Default freshness window (seconds) for {@see find_recent_covering_job()}.
	 *
	 * @since 1.34.0
	 */
	private const DEFAULT_FRESHNESS_WINDOW_SECONDS = 600;

	/**
	 * Job queue manager used to submit the snapshot request.
	 *
	 * @var JobQueueManager
	 */
	private $job_queue_manager;

	/**
	 * Constructor.
	 *
	 * @since 1.34.0
	 *
	 * @param JobQueueManager $job_queue_manager Job queue manager.
	 */
	public function __construct( JobQueueManager $job_queue_manager ) {
		$this->job_queue_manager = $job_queue_manager;
	}

	/**
	 * Derive the backup_components scope for a set of update targets.
	 *
	 * Database is included by default (update routines commonly run migrations); callers
	 * that only want file-level protection pass $include_database = false.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, mixed> $targets          Update targets (each expected to be an array with at least a 'type' key; non-array/malformed entries are ignored).
	 * @param bool              $include_database Whether to include the database component.
	 * @return array<string, bool> backup_components map (7-key format).
	 */
	public static function build_components_for_targets( array $targets, bool $include_database = true ): array {
		$components = [
			'database'         => $include_database,
			'themes'           => false,
			'plugins'          => false,
			'mu_plugins'       => false,
			'uploads'          => false,
			'wp_content_other' => false,
			'wp_core'          => false,
		];

		foreach ( $targets as $target ) {
			$type = is_array( $target ) ? (string) ( $target['type'] ?? '' ) : '';
			switch ( $type ) {
				case 'plugin':
					$components['plugins'] = true;
					break;
				case 'theme':
					$components['themes'] = true;
					break;
				case 'core':
					$components['wp_core'] = true;
					break;
			}
		}

		return $components;
	}

	/**
	 * Request a pre-update snapshot for the given update targets.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, array{type:string, slug?:string, name?:string, from_version?:string, to_version?:string}> $targets  Update targets; at least one required.
	 * @param string                                                                                               $initiator One of 'interactive' (user-triggered) or 'auto_update' (background).
	 * @param array<string, mixed>                                                                                 $options  Optional: include_database (bool, default true),
	 *                                                                                                                         remote_destinations (string[], default [] = local-only),
	 *                                                                                                                         queue_options (array, forwarded to JobQueueManager::request_backup()).
	 * @return array{job: array<string, mixed>|null, action: string, existing_job_id?: string|null, reason?: string}
	 */
	public function request_snapshot( array $targets, string $initiator, array $options = [] ): array {
		$targets = self::normalize_targets( $targets );
		if ( empty( $targets ) ) {
			return [ 'job' => null, 'action' => 'invalid', 'reason' => 'no_update_targets' ];
		}
		if ( ! in_array( $initiator, self::VALID_INITIATORS, true ) ) {
			return [ 'job' => null, 'action' => 'invalid', 'reason' => 'invalid_initiator' ];
		}

		$include_database    = ! array_key_exists( 'include_database', $options ) || (bool) $options['include_database'];
		$remote_destinations = is_array( $options['remote_destinations'] ?? null ) ? $options['remote_destinations'] : [];

		$job_data = [
			'type'                => 'pre_update',
			'backup_components'   => self::build_components_for_targets( $targets, $include_database ),
			'remote_destinations' => $remote_destinations,
			'note'                => self::build_note( $targets ),
			'update_metadata'     => [
				'targets'      => $targets,
				'initiator'    => $initiator,
				'requested_at' => time(),
			],
		];

		$queue_options = is_array( $options['queue_options'] ?? null ) ? $options['queue_options'] : [];

		return $this->job_queue_manager->request_backup( $job_data, $queue_options );
	}

	/**
	 * Find a recently completed job (any type, any trigger) whose backup_components
	 * already cover the requested components, so a redundant snapshot is skipped -- e.g.
	 * a site's own nightly scheduled backup, an update-heavy session with several plugins
	 * updated one at a time, or an earlier auto-update's snapshot still fresh enough to
	 * cover a later one on the same host pass.
	 *
	 * Shared by the interactive AJAX trigger (#781) and the background auto-update guard
	 * (#782) so both honor the exact same freshness rule.
	 *
	 * @since 1.34.0
	 *
	 * @param TaskManager         $task_manager      Task manager to query.
	 * @param array<string, bool> $needed_components Components the snapshot would need.
	 * @param int|null            $window_seconds    Override the freshness window; null uses the
	 *                                                `backupridge_pre_update_freshness_window_seconds` filter (default 600s).
	 * @return array<string, mixed>|null The covering job, or null if none found.
	 */
	public static function find_recent_covering_job( TaskManager $task_manager, array $needed_components, ?int $window_seconds = null ): ?array {
		$window = $window_seconds ?? (int) apply_filters( 'backupridge_pre_update_freshness_window_seconds', self::DEFAULT_FRESHNESS_WINDOW_SECONDS );
		if ( $window <= 0 ) {
			return null;
		}

		$cutoff = time() - $window;
		$result = $task_manager->list_jobs( 1, 50 );
		foreach ( $result['jobs'] as $job ) {
			$status = $job['status'] ?? '';
			if ( 'complete' !== $status && 'complete_with_warnings' !== $status ) {
				continue;
			}
			$ts = (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 );
			if ( $ts < $cutoff ) {
				continue;
			}
			$job_components = is_array( $job['backup_components'] ?? null ) ? $job['backup_components'] : [];
			if ( self::covers( $job_components, $needed_components ) ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Whether $job_components has every component enabled in $needed_components enabled too.
	 *
	 * @since 1.34.0
	 *
	 * @param array<string, mixed> $job_components    A prior job's backup_components.
	 * @param array<string, bool>  $needed_components Components the new snapshot would need.
	 * @return bool
	 */
	private static function covers( array $job_components, array $needed_components ): bool {
		foreach ( $needed_components as $key => $needed ) {
			if ( ! $needed ) {
				continue;
			}
			if ( empty( $job_components[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Normalize/validate update targets: drop entries with an unrecognized or missing type.
	 *
	 * The interactive wp-admin trigger (#781) sends `name` scraped from DOM text that is
	 * sometimes empty (row markup varies, theme overlays sometimes lack `data-slug`) -- an
	 * empty *string* `name`, not a missing key, so it survives a plain `?? $slug` fallback
	 * unchanged and produces a dangling "Pre-update snapshot: " note (#1251). Resolve those
	 * server-side the same way the background auto-update guard already does for its own
	 * targets ({@see PreUpdateAutoUpdateGuard::plugin_display_name()} /
	 * {@see PreUpdateAutoUpdateGuard::theme_display_name()}), so every target this class
	 * ever hands back has a real, non-empty `name`.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, mixed> $targets Raw targets.
	 * @return array<int, array{type:string, slug:string, name:string, from_version:string, to_version:string}> Normalized targets.
	 */
	private static function normalize_targets( array $targets ): array {
		$normalized = [];
		foreach ( $targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}
			$type = (string) ( $target['type'] ?? '' );
			if ( ! in_array( $type, self::VALID_TARGET_TYPES, true ) ) {
				continue;
			}
			$slug = (string) ( $target['slug'] ?? '' );
			$name = (string) ( $target['name'] ?? '' );
			if ( '' === $name ) {
				$name = self::resolve_display_name( $type, $slug );
			}
			$normalized[] = [
				'type'         => $type,
				'slug'         => $slug,
				'name'         => $name,
				'from_version' => (string) ( $target['from_version'] ?? '' ),
				'to_version'   => (string) ( $target['to_version'] ?? '' ),
			];
		}
		return $normalized;
	}

	/**
	 * Resolve a display name for a target whose `name` arrived empty: look the installed
	 * plugin/theme up by slug, falling back to the slug itself, and finally to a generic,
	 * translated label so a target can never carry an empty `name` out of this class.
	 *
	 * @since 1.41.0
	 *
	 * @param string $type Target type ('plugin' | 'theme' | 'core').
	 * @param string $slug Target slug (plugin directory slug, or theme stylesheet).
	 * @return string
	 */
	private static function resolve_display_name( string $type, string $slug ): string {
		if ( 'core' === $type ) {
			return 'WordPress';
		}

		if ( 'plugin' === $type && '' !== $slug && \function_exists( 'get_plugins' ) ) {
			foreach ( \get_plugins() as $basename => $data ) {
				$dir = false !== strpos( $basename, '/' ) ? \dirname( $basename ) : $basename;
				if ( $dir === $slug && ! empty( $data['Name'] ) ) {
					return (string) $data['Name'];
				}
			}
		} elseif ( 'theme' === $type && '' !== $slug && \function_exists( 'wp_get_theme' ) ) {
			$theme = \wp_get_theme( $slug );
			$name  = \is_object( $theme ) && \method_exists( $theme, 'get' ) ? (string) $theme->get( 'Name' ) : '';
			if ( '' !== $name ) {
				return $name;
			}
		}

		if ( '' !== $slug ) {
			return $slug;
		}

		return 'theme' === $type ? \__( 'a theme', 'backupridge' ) : \__( 'a plugin', 'backupridge' );
	}

	/**
	 * Build a human-readable note for the job (shown alongside manual/scheduled notes
	 * in the backup history table).
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, array{name:string, from_version:string, to_version:string}> $targets Normalized targets.
	 * @return string
	 */
	private static function build_note( array $targets ): string {
		if ( 1 === count( $targets ) ) {
			$t = $targets[0];
			if ( '' !== $t['from_version'] && '' !== $t['to_version'] ) {
				return sprintf( 'Pre-update snapshot: %s %s → %s', $t['name'], $t['from_version'], $t['to_version'] );
			}
			return sprintf( 'Pre-update snapshot: %s', $t['name'] );
		}
		$names = array_map(
			static function ( $t ) {
				return $t['name'];
			},
			$targets
		);
		return sprintf( 'Pre-update snapshot: %s', implode( ', ', $names ) );
	}
}
