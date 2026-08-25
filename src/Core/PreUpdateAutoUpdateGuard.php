<?php
/**
 * Pre-update snapshot coverage for background (unattended) auto-updates.
 *
 * @package BackupRidge
 * @since 1.34.0
 */

namespace BackupRidge\Core;

use BackupRidge\Admin\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Defers an unattended plugin/theme/core auto-update by one cron pass to take a
 * pre-update snapshot first, then lets it through once the snapshot (or any other
 * recent backup that already covers the same components) exists (#782, part of epic
 * #778). The interactive counterpart is #781 (wp-admin click interception); both build
 * their request through {@see PreUpdateSnapshotManager}.
 *
 * Mirrors {@see UpdateGuard}'s shape deliberately: `auto_update_{$type}` is the filter
 * `WP_Automatic_Updater::should_update()` consults *before* invoking the upgrader (see
 * wp-admin/includes/class-wp-automatic-updater.php), so returning false here means the
 * update is never started at all this pass -- there is no separate pre-install hook to
 * also guard, and no risk of the upgrade running partway before we can act.
 *
 * Deferral is per-item (a site can have several plugins queued for auto-update on the
 * same cron pass) and capped ({@see get_defer_max_hours()}) exactly like UpdateGuard's
 * own cap on BackupRidge's own update: a broken snapshot path must never pin a site on
 * a vulnerable plugin/theme/core version indefinitely. This guard applies uniformly to
 * every plugin including BackupRidge itself -- deliberately not special-cased out, so
 * BackupRidge's own auto-update gets the same pre-update protection as any other
 * plugin. That overlaps with UpdateGuard's *own*, unrelated reason to defer BackupRidge's
 * update (job-state compatibility across resumption slices, #523): once this guard's
 * snapshot job is itself active, UpdateGuard's `has_active_job()` sees it and defers
 * too. Both caps are independent and time-bounded, so this converges rather than
 * deadlocks -- see the integration test covering this exact interaction.
 *
 * Only fires for items actually installed on the site ({@see self::plugin_is_installed()},
 * {@see self::theme_is_installed()}): WP core's Site Health tool probes `auto_update_plugin`
 * / `auto_update_theme` with a mock offer for a plugin/theme slugged `a-fake-plugin` /
 * `a-fake-theme` that is never installed, purely to check whether the filter is wired up.
 * Without this check, that probe looked like a real imminent update -- deferring it,
 * enqueueing a real snapshot job (junk "Pre-update snapshot: a-fake-plugin" restore
 * points), and forcing a false CRITICAL Site Health status on every install (#1189).
 *
 * @since 1.34.0
 */
class PreUpdateAutoUpdateGuard {

	/**
	 * Option name storing per-item deferral state: `"{type}:{key}" => first_deferred_at`.
	 *
	 * @since 1.34.0
	 */
	public const DEFER_STATE_OPTION = 'backupridge_pre_update_auto_defer_state';

	/**
	 * Register the auto-update filters. Called once from Plugin::init(), unconditionally:
	 * these filters fire from WP-Cron, not just wp-admin.
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'auto_update_plugin', [ self::class, 'filter_auto_update_plugin' ], 10, 2 );
		\add_filter( 'auto_update_theme', [ self::class, 'filter_auto_update_theme' ], 10, 2 );
		\add_filter( 'auto_update_core', [ self::class, 'filter_auto_update_core' ], 10, 2 );
	}

	/**
	 * `auto_update_plugin` filter callback.
	 *
	 * @since 1.34.0
	 *
	 * @param bool|null $update Whether to auto-update (or null: use default policy).
	 * @param object    $item   Plugin update offer; ->plugin is the basename, ->new_version the target version.
	 * @return bool|null
	 */
	public static function filter_auto_update_plugin( $update, $item ) {
		if ( ! \is_object( $item ) || empty( $item->plugin ) ) {
			return $update;
		}
		$basename = (string) $item->plugin;
		if ( ! self::plugin_is_installed( $basename ) ) {
			// Not a real offer for anything on this site -- e.g. WP core's Site Health
			// probe (`a-fake-plugin/a-fake-plugin.php`, wp-admin/includes/class-wp-site-health.php).
			// A pre-update snapshot for an uninstalled plugin is meaningless; pass the
			// value through untouched so Site Health sees this filter as a no-op (#1189).
			return $update;
		}
		$slug   = \strpos( $basename, '/' ) !== false ? \dirname( $basename ) : $basename;
		$target = [
			'type'       => 'plugin',
			'slug'       => $slug,
			'name'       => self::plugin_display_name( $basename, $slug ),
			'to_version' => isset( $item->new_version ) ? (string) $item->new_version : '',
		];
		return self::maybe_defer( $update, 'plugin', $basename, $target, false );
	}

	/**
	 * `auto_update_theme` filter callback.
	 *
	 * @since 1.34.0
	 *
	 * @param bool|null $update Whether to auto-update.
	 * @param object    $item   Theme update offer; ->theme is the stylesheet slug, ->new_version the target version.
	 * @return bool|null
	 */
	public static function filter_auto_update_theme( $update, $item ) {
		if ( ! \is_object( $item ) || empty( $item->theme ) ) {
			return $update;
		}
		$slug = (string) $item->theme;
		if ( ! self::theme_is_installed( $slug ) ) {
			// Not a real offer for anything on this site -- e.g. WP core's Site Health
			// probe (`a-fake-theme`, wp-admin/includes/class-wp-site-health.php). A
			// pre-update snapshot for an uninstalled theme is meaningless; pass the
			// value through untouched so Site Health sees this filter as a no-op (#1189).
			return $update;
		}
		$target = [
			'type'       => 'theme',
			'slug'       => $slug,
			'name'       => self::theme_display_name( $slug ),
			'to_version' => isset( $item->new_version ) ? (string) $item->new_version : '',
		];
		return self::maybe_defer( $update, 'theme', $slug, $target, true );
	}

	/**
	 * `auto_update_core` filter callback. Core has one offer per pass, not one per slug.
	 *
	 * @since 1.34.0
	 *
	 * @param bool|null $update Whether to auto-update.
	 * @param object    $item   Core update offer; ->current is the target version.
	 * @return bool|null
	 */
	public static function filter_auto_update_core( $update, $item ) {
		$target = [
			'type'       => 'core',
			'slug'       => 'wordpress',
			'name'       => 'WordPress',
			'to_version' => ( \is_object( $item ) && isset( $item->current ) ) ? (string) $item->current : '',
		];
		return self::maybe_defer( $update, 'core', 'core', $target, true );
	}

	/**
	 * Shared decision: defer this pass and enqueue a snapshot, let a covering snapshot
	 * through, or let an uncovered update through once the deferral cap is exceeded.
	 *
	 * @since 1.34.0
	 *
	 * @param bool|null            $update             The incoming filter value.
	 * @param string               $type               'plugin' | 'theme' | 'core'.
	 * @param string               $state_key          Unique key for this item (plugin basename, theme slug, or 'core').
	 * @param array<string, mixed> $target              Update target for PreUpdateSnapshotManager.
	 * @param bool                 $themes_core_gated  Whether this target additionally requires pre_update_snapshot_protect_themes_core.
	 * @return bool|null
	 */
	private static function maybe_defer( $update, string $type, string $state_key, array $target, bool $themes_core_gated ) {
		// Already not updating (another filter, or WP's own policy) -- nothing to protect.
		if ( empty( $update ) ) {
			return $update;
		}

		$settings = ( new SettingsManager() )->get_all();
		if ( empty( $settings['pre_update_snapshot_enabled'] ) ) {
			return $update;
		}
		if ( $themes_core_gated && empty( $settings['pre_update_snapshot_protect_themes_core'] ) ) {
			return $update;
		}

		$key              = $type . ':' . $state_key;
		$include_database = ! empty( $settings['pre_update_snapshot_include_database'] );
		$components       = PreUpdateSnapshotManager::build_components_for_targets( [ $target ], $include_database );
		$task_manager     = new TaskManager();

		$recent = PreUpdateSnapshotManager::find_recent_covering_job( $task_manager, $components );
		if ( null !== $recent ) {
			self::clear_defer_state( $key );
			return $update;
		}

		$max_hours         = (int) \apply_filters( 'backupridge_pre_update_auto_defer_max_hours', 24 );
		$state             = self::get_defer_state();
		$first_deferred_at = (int) ( $state[ $key ]['first_deferred_at'] ?? 0 );

		if ( $first_deferred_at > 0 ) {
			$elapsed_hours = ( \time() - $first_deferred_at ) / \HOUR_IN_SECONDS;
			if ( $elapsed_hours >= $max_hours ) {
				// Cap exceeded: let the update through unprotected rather than pin a
				// vulnerable version in place indefinitely because a snapshot never landed.
				self::clear_defer_state( $key );
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'Pre-update snapshot: auto-update of %s proceeded without a restore point (deferral cap of %dh exceeded).',
							$target['name'],
							$max_hours
						)
					);
				}
				return $update;
			}
		} else {
			self::set_defer_state( $key, \time() );
		}

		$job_queue_manager = Plugin::get_job_queue_manager();
		if ( null === $job_queue_manager ) {
			// Scheduler bootstrap failed this request; nothing to enqueue with. Let the
			// update through rather than block it forever on a dependency that never arrives.
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'Pre-update snapshot: JobQueueManager unavailable; auto-update proceeded without a restore point.' );
			}
			return $update;
		}

		// Idempotent in practice: JobQueueManager::request_backup() rejects a duplicate
		// (same type/components/destinations) fingerprint while one is already queued,
		// pending, or running, so a snapshot already in flight for this target is not
		// re-enqueued on every cron pass while deferred.
		( new PreUpdateSnapshotManager( $job_queue_manager ) )->request_snapshot(
			[ $target ],
			'auto_update',
			[ 'include_database' => $include_database ]
		);

		return false;
	}

	/**
	 * Whether a plugin basename corresponds to an actually installed plugin. WP core's Site
	 * Health probe (`detect_plugin_theme_auto_update_issues()`) fires the `auto_update_plugin`
	 * filter with a mock offer for a plugin that is never installed, to check whether the
	 * filter is wired up at all -- treating that probe as a real update (deferring it and
	 * enqueueing a snapshot) creates junk restore points and a false-CRITICAL Site Health
	 * status (#1189). When `get_plugins()` itself is unavailable (this filter can fire from a
	 * context where wp-admin/includes/plugin.php was never loaded), assume installed rather
	 * than silently disable protection.
	 *
	 * @since 1.41.0
	 *
	 * @param string $basename Plugin basename (e.g. "woocommerce/woocommerce.php").
	 * @return bool
	 */
	private static function plugin_is_installed( string $basename ): bool {
		if ( ! \function_exists( 'get_plugins' ) ) {
			return true;
		}
		return isset( \get_plugins()[ $basename ] );
	}

	/**
	 * Whether a theme slug corresponds to an actually installed theme. See
	 * {@see self::plugin_is_installed()} -- same rationale, for the `auto_update_theme` filter's
	 * Site Health probe (#1189).
	 *
	 * @since 1.41.0
	 *
	 * @param string $slug Theme stylesheet slug.
	 * @return bool
	 */
	private static function theme_is_installed( string $slug ): bool {
		if ( ! \function_exists( 'wp_get_theme' ) ) {
			return true;
		}
		$theme = \wp_get_theme( $slug );
		return \is_object( $theme ) && \method_exists( $theme, 'exists' ) && $theme->exists();
	}

	/**
	 * Best-effort plugin display name from installed plugin data; falls back to the slug.
	 *
	 * @since 1.34.0
	 *
	 * @param string $basename Plugin basename (e.g. "woocommerce/woocommerce.php").
	 * @param string $slug     Plugin directory slug, used as a fallback name.
	 * @return string
	 */
	private static function plugin_display_name( string $basename, string $slug ): string {
		if ( ! \function_exists( 'get_plugins' ) ) {
			return $slug;
		}
		$all = \get_plugins();
		if ( isset( $all[ $basename ]['Name'] ) && '' !== $all[ $basename ]['Name'] ) {
			return (string) $all[ $basename ]['Name'];
		}
		return $slug;
	}

	/**
	 * Best-effort theme display name; falls back to the slug.
	 *
	 * @since 1.34.0
	 *
	 * @param string $slug Theme stylesheet slug.
	 * @return string
	 */
	private static function theme_display_name( string $slug ): string {
		if ( ! \function_exists( 'wp_get_theme' ) ) {
			return $slug;
		}
		$theme = \wp_get_theme( $slug );
		$name  = \is_object( $theme ) && \method_exists( $theme, 'get' ) ? (string) $theme->get( 'Name' ) : '';
		return '' !== $name ? $name : $slug;
	}

	/**
	 * Get the per-item deferral state map.
	 *
	 * @since 1.34.0
	 *
	 * @return array<string, array{first_deferred_at:int}>
	 */
	private static function get_defer_state(): array {
		$state = \get_option( self::DEFER_STATE_OPTION, [] );
		return \is_array( $state ) ? $state : [];
	}

	/**
	 * Record the first-deferred timestamp for an item, if not already set.
	 *
	 * @since 1.34.0
	 *
	 * @param string $key       "{type}:{state_key}".
	 * @param int    $timestamp Unix timestamp.
	 * @return void
	 */
	private static function set_defer_state( string $key, int $timestamp ): void {
		$state         = self::get_defer_state();
		$state[ $key ] = [ 'first_deferred_at' => $timestamp ];
		\update_option( self::DEFER_STATE_OPTION, $state, false );
	}

	/**
	 * Clear an item's deferral state (a covering snapshot now exists, or the cap expired).
	 *
	 * @since 1.34.0
	 *
	 * @param string $key "{type}:{state_key}".
	 * @return void
	 */
	private static function clear_defer_state( string $key ): void {
		$state = self::get_defer_state();
		if ( isset( $state[ $key ] ) ) {
			unset( $state[ $key ] );
			\update_option( self::DEFER_STATE_OPTION, $state, false );
		}
	}
}
