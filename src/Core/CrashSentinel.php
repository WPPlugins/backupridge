<?php
/**
 * Crash sentinel: attribute a fatal error to a recent background auto-update and
 * auto-quarantine the broken plugin.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Progress\LogManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class CrashSentinel
 *
 * Second half of the self-healing epic (#1009). {@see PostUpdateHealthChecker} (#1010)
 * covers interactive updates, where a synchronous request exists to loopback-check.
 * Background auto-updates (WP-Cron) have no such request: a plugin auto-updated at
 * 3am might not fatal until the next visitor loads the site hours later. This class
 * arms a shutdown handler for a bounded window after any auto-update-initiated
 * `pre_update` snapshot, and on a fatal whose file lives inside a recently-updated
 * plugin, deactivates it.
 *
 * Unlike the loopback checker, the rescuing action here cannot render its own "site
 * rescued" notice on the crashed request (the site was fatal) -- the notice, email, and
 * webhook layer (#1013) reads {@see RescueRecordStore} on the *next* request instead.
 *
 * @since 1.41.0
 */
class CrashSentinel {

	/**
	 * Option storing the Unix timestamp until which the correlation window is open.
	 * Autoload ON (unlike RescueRecordStore's records): read on every request while
	 * armed, so it should come from WordPress's single autoloaded-options query rather
	 * than a dedicated one.
	 *
	 * @since 1.41.0
	 */
	public const CORRELATION_OPTION = 'backupridge_recent_auto_update_until';

	/**
	 * Default correlation window, seconds: how long after an auto-update a fatal is
	 * still considered attributable to it.
	 *
	 * @since 1.41.0
	 */
	private const DEFAULT_CORRELATION_WINDOW_SECONDS = 86400;

	/**
	 * Fatal PHP error types treated as fatal, mirroring ShutdownHandler's classification.
	 *
	 * @since 1.41.0
	 */
	private const FATAL_ERROR_TYPES = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ];

	/**
	 * Fatal message patterns that unconditionally indicate host resource exhaustion
	 * (OOM/ENOMEM) rather than a broken upgrade -- see #1311. A `Failed opening
	 * required` fatal is handled separately below because it also fires for a
	 * genuinely missing file shipped by a broken upgrade; these patterns don't.
	 *
	 * @since 1.42.5
	 */
	private const RESOURCE_EXHAUSTION_MESSAGE_PATTERNS = [
		'/Cannot allocate memory/i',
		'/Allowed memory size of \d+ bytes exhausted/i',
		'/errno=12/i',
	];

	/**
	 * Register hooks. Called once from Plugin::init().
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'upgrader_process_complete', [ self::class, 'handle_upgrade_complete' ], 10, 2 );
		\add_action( 'init', [ self::class, 'maybe_arm_shutdown_handler' ], 0 );
	}

	/**
	 * `upgrader_process_complete` callback: on a background auto-update, open the
	 * correlation window so a later fatal can be attributed to it.
	 *
	 * @since 1.41.0
	 *
	 * @param \WP_Upgrader         $upgrader   The upgrader instance (unused; WordPress always passes it).
	 * @param array<string, mixed> $hook_extra Upgrade context: action/type/plugin(s)/theme(s).
	 * @return void
	 */
	public static function handle_upgrade_complete( $upgrader, array $hook_extra ): void {
		unset( $upgrader );

		if ( ! \wp_doing_cron() ) {
			return;
		}
		if ( ! isset( $hook_extra['action'] ) || 'update' !== $hook_extra['action'] ) {
			return;
		}

		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['self_healing_enabled'] ) || empty( $settings['self_healing_sentinel_enabled'] ) ) {
			return;
		}

		$targets = PostUpdateHealthChecker::extract_targets( $hook_extra );
		if ( empty( $targets ) ) {
			return;
		}

		$job = PostUpdateHealthChecker::find_matching_job( new TaskManager(), $targets, 'auto_update' );
		if ( null === $job ) {
			return;
		}

		$window = (int) \apply_filters( 'backupridge_crash_sentinel_correlation_window_seconds', self::DEFAULT_CORRELATION_WINDOW_SECONDS );
		\update_option( self::CORRELATION_OPTION, \time() + $window, true );
	}

	/**
	 * `init` callback (priority 0): arm the fatal-detection shutdown handler for this
	 * request only if the sentinel is enabled and the correlation window is open. Keeps
	 * window has closed.
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public static function maybe_arm_shutdown_handler(): void {
		$until = (int) \get_option( self::CORRELATION_OPTION, 0 );
		if ( $until <= \time() ) {
			return;
		}

		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['self_healing_enabled'] ) || empty( $settings['self_healing_sentinel_enabled'] ) ) {
			return;
		}

		\register_shutdown_function( [ self::class, 'handle_shutdown' ] );
	}

	/**
	 * Shutdown callback: classify the last PHP error and attribute/quarantine if it
	 * matches a recently auto-updated plugin.
	 *
	 * @since 1.41.0
	 *
	 * @return void
	 */
	public static function handle_shutdown(): void {
		self::handle_fatal_error( \error_get_last() );
	}

	/**
	 * Handle a (possibly null) `error_get_last()`-shaped array: attribute to a recent
	 * auto-update and deactivate the plugin if it matches.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed>|null $error Result of error_get_last().
	 * @return void
	 */
	public static function handle_fatal_error( ?array $error ): void {
		if ( ! self::is_fatal_error( $error ) ) {
			return;
		}

		if ( self::is_environmentally_caused( $error ) ) {
			backupridge_debug_log(
				\sprintf(
					'CrashSentinel: suppressed attribution -- fatal "%s" in %s looks resource-exhaustion-shaped, not a broken upgrade.',
					(string) ( $error['message'] ?? '' ),
					(string) ( $error['file'] ?? '' )
				)
			);
			return;
		}

		$plugin_dir = \defined( 'WP_PLUGIN_DIR' ) ? \WP_PLUGIN_DIR : '';
		$slug       = self::plugin_slug_from_error_file( (string) ( $error['file'] ?? '' ), $plugin_dir );
		if ( '' === $slug ) {
			return;
		}

		$task_manager = new TaskManager();
		$job          = PostUpdateHealthChecker::find_matching_job( $task_manager, [ [ 'type' => 'plugin', 'slug' => $slug ] ], 'auto_update' );
		if ( null === $job ) {
			return;
		}

		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id || null !== RescueRecordStore::get( $job_id ) ) {
			// Already processed (or malformed job) -- avoid re-deactivating/re-recording on every
			// subsequent request until the correlation window naturally closes.
			return;
		}

		$basename = self::find_active_plugin_basename( $slug );
		if ( '' === $basename ) {
			return;
		}

		if ( \function_exists( 'deactivate_plugins' ) ) {
			\deactivate_plugins( $basename );
		} else {
			$active = \array_values( \array_diff( (array) \get_option( 'active_plugins', [] ), [ $basename ] ) );
			\update_option( 'active_plugins', $active );
		}

		$metadata = is_array( $job['update_metadata'] ?? null ) ? $job['update_metadata'] : [];
		$targets  = is_array( $metadata['targets'] ?? null ) ? $metadata['targets'] : [];
		$target   = $targets[0] ?? [ 'type' => 'plugin', 'slug' => $slug ];

		$rescue_record = RescueRecordStore::record(
			[
				'job_id'       => $job_id,
				'mechanism'    => 'sentinel',
				'target'       => $target,
				'action_taken' => 'plugin_deactivated',
			]
		);

		$log_dir = \wp_upload_dir()['basedir'] . '/backupridge/logs';
		\wp_mkdir_p( $log_dir );
		$log_manager = new LogManager( $log_dir );
		$log_manager->log( $job_id, 'warning', \__( 'Auto-deactivation: a fatal error was traced back to a recent background update of this plugin, so BackupRidge deactivated it automatically.', 'backupridge' ) );

		\do_action(
			'backupridge_send_webhook',
			array_merge(
				$job,
				[
					'status'       => 'site_rescued',
					'mechanism'    => $rescue_record['mechanism'],
					'action_taken' => $rescue_record['action_taken'],
					'target'       => $rescue_record['target'],
				]
			),
			'site_rescued'
		);

		RescueEmailNotifier::send( $rescue_record, ( new SettingsManager() )->get_all() );
	}

	/**
	 * Whether an `error_get_last()`-shaped array represents a fatal error.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed>|null $error Result of error_get_last().
	 * @return bool
	 */
	public static function is_fatal_error( ?array $error ): bool {
		if ( null === $error ) {
			return false;
		}
		return \in_array( (int) ( $error['type'] ?? 0 ), self::FATAL_ERROR_TYPES, true );
	}

	/**
	 * Whether a fatal is shaped like host resource exhaustion (OOM/ENOMEM) rather than
	 * a broken upgrade -- see #1311. Two classifications:
	 *
	 * 1. Message matches one of {@see RESOURCE_EXHAUSTION_MESSAGE_PATTERNS}: always
	 *    environmental (a memory-limit or ENOMEM message never describes a broken
	 *    upgrade's own files).
	 * 2. Message is `Failed opening required '<path>'`: ambiguous on its own -- a
	 *    broken upgrade that ships a genuinely missing file produces the exact same
	 *    message. Corroborate by checking whether `<path>` exists and is readable
	 *    right now; if it does, the earlier open failed for environmental reasons.
	 *
	 * @since 1.42.5
	 *
	 * @param array<string, mixed>|null $error Result of error_get_last().
	 * @return bool
	 */
	public static function is_environmentally_caused( ?array $error ): bool {
		$message = (string) ( $error['message'] ?? '' );
		if ( '' === $message ) {
			return false;
		}

		foreach ( self::RESOURCE_EXHAUSTION_MESSAGE_PATTERNS as $pattern ) {
			if ( 1 === \preg_match( $pattern, $message ) ) {
				return true;
			}
		}

		$missing_path = self::extract_failed_opening_required_path( $message );
		if ( '' === $missing_path ) {
			return false;
		}

		return \file_exists( $missing_path ) && \is_readable( $missing_path );
	}

	/**
	 * Extract the quoted path from a `Failed opening required '<path>' (include_path=...)`
	 * fatal message, or '' if the message isn't that shape.
	 *
	 * @since 1.42.5
	 *
	 * @param string $message Fatal error message.
	 * @return string
	 */
	public static function extract_failed_opening_required_path( string $message ): string {
		if ( 1 === \preg_match( "/Failed opening required '([^']+)'/", $message, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/**
	 * Map a fatal error's file path to a plugin directory slug, or '' if the file is
	 * not inside the plugins directory. Same directory-vs-single-file rule as
	 * {@see PostUpdateHealthChecker::plugin_slug_from_basename()}, starting from an
	 * absolute path instead of a basename.
	 *
	 * @since 1.41.0
	 *
	 * @param string $file       Absolute file path from error_get_last().
	 * @param string $plugin_dir Absolute plugins directory (WP_PLUGIN_DIR).
	 * @return string
	 */
	public static function plugin_slug_from_error_file( string $file, string $plugin_dir ): string {
		if ( '' === $file || '' === $plugin_dir ) {
			return '';
		}
		$prefix = \rtrim( $plugin_dir, '/' ) . '/';
		if ( 0 !== \strpos( $file, $prefix ) ) {
			return '';
		}
		$relative  = \substr( $file, \strlen( $prefix ) );
		$slash_pos = \strpos( $relative, '/' );
		if ( false !== $slash_pos ) {
			return \substr( $relative, 0, $slash_pos );
		}
		return \preg_replace( '/\.php$/', '', $relative );
	}

	/**
	 * Find the basename (in `active_plugins`) of the active plugin whose directory
	 * slug (or single-file slug) matches.
	 *
	 * @since 1.41.0
	 *
	 * @param string $slug Plugin directory (or single-file) slug.
	 * @return string Basename, or '' if not found/not active.
	 */
	private static function find_active_plugin_basename( string $slug ): string {
		$active = (array) \get_option( 'active_plugins', [] );
		foreach ( $active as $basename ) {
			if ( PostUpdateHealthChecker::plugin_slug_from_basename( (string) $basename ) === $slug ) {
				return (string) $basename;
			}
		}
		return '';
	}
}
