<?php
/**
 * Exclusion manager for file backup
 *
 * Manages file exclusion patterns for backup operations.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Files;

defined( 'ABSPATH' ) || exit;

use BackupRidge\Admin\SettingsManager;

/**
 * Manages file exclusion patterns for backup operations
 *
 *
 * @since 1.0.0
 */
class ExclusionManager {

	/**
	 * Compiled PCRE patterns for exclusion
	 *
	 * @var string[]
	 */
	private array $patterns = [];

	/**
	 * Subset of $patterns that are built-in (not user-supplied custom patterns), after the
	 * backupridge_exclusion_patterns filter runs — so it stays consistent with whatever a
	 * filter actually left enforced. Used to attribute excluded-file counts specifically to
	 * plugin-shipped defaults (#404), since those are the ones a user did not choose and can
	 * otherwise look like unexplained data loss.
	 *
	 * @var string[]
	 */
	private array $builtin_patterns = [];

	/**
	 * Subset of $builtin_patterns that match BackupRidge's own backup/temp storage
	 * directories specifically (the effective local backup base and the legacy
	 * uploads/backupridge/ location), as opposed to cache/node_modules/other-plugin
	 * junk. Leaked temp files from failed jobs accumulate here (#534), and a large
	 * count is not "unexplained data loss" the way generic cache bloat can look —
	 * it means old job debris needs cleaning up, not that files went missing.
	 *
	 * @var string[]
	 */
	private array $own_storage_patterns = [];

	/**
	 * Map of own-storage pattern to the directory prefix it was compiled from (normalized,
	 * trailing slash). Kept so an excluded file can be attributed to the subtree it came
	 * from — retained backups/, leftover tmp/, logs/ — instead of being reported as one
	 * undifferentiated own-storage total (#606).
	 *
	 * @var array<string, string>
	 */
	private array $own_storage_roots_by_pattern = [];

	/**
	 * Maximum file size in bytes for exclusion (0 = disabled)
	 *
	 * @var int
	 */
	private int $max_file_size_bytes = 0;

	/**
	 * Settings manager (stored for with_settings clone).
	 *
	 * @var SettingsManager
	 */
	private SettingsManager $settings_manager;

	/**
	 * Constructor
	 *
	 * @param SettingsManager      $settings_manager Settings manager instance.
	 * @param array<string, mixed> $override_settings Optional override for custom_exclusion_patterns and exclude_files_larger_than_mb (e.g. from job settings_snapshot).
	 */
	public function __construct( SettingsManager $settings_manager, array $override_settings = [] ) {
		$this->settings_manager = $settings_manager;
		$settings               = ! empty( $override_settings ) ? $override_settings : $settings_manager->get_all();

		$this->load_builtin_patterns();
		$builtin_patterns     = $this->patterns;
		$own_storage_patterns = $this->own_storage_patterns;
		$custom_patterns      = $settings['custom_exclusion_patterns'] ?? [];
		// Ensure custom_patterns is an array (default may be empty string).
		if ( ! is_array( $custom_patterns ) ) {
			$custom_patterns = [];
		}
		$this->load_custom_patterns( $custom_patterns );
		$this->patterns = apply_filters( 'backupridge_exclusion_patterns', $this->patterns );
		// Re-derive from the filtered list so a filter that removes/replaces a built-in
		// pattern is reflected here too (never claims a pattern is "built-in" if a filter
		// took it out of actual enforcement).
		$this->builtin_patterns     = array_values( array_intersect( $builtin_patterns, $this->patterns ) );
		$this->own_storage_patterns = array_values( array_intersect( $own_storage_patterns, $this->patterns ) );

		$max_mb                    = (int) ( $settings['exclude_files_larger_than_mb'] ?? 0 );
		$this->max_file_size_bytes = $max_mb > 0 ? $max_mb * 1024 * 1024 : 0;
	}

	/**
	 * Return a new instance using the given settings for exclusions (e.g. job settings_snapshot).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Must contain custom_exclusion_patterns and/or exclude_files_larger_than_mb when overriding.
	 * @return self New manager with merged/override settings.
	 */
	public function with_settings( array $settings ): self {
		return new self( $this->settings_manager, $settings );
	}

	/**
	 * Check whether a path should be excluded
	 *
	 * @param string $path Absolute file path.
	 * @param int    $size File size in bytes (0 if unknown).
	 * @return bool True if the file should be excluded.
	 */
	public function is_excluded( string $path, int $size = 0 ): bool {
		$path = wp_normalize_path( $path );

		foreach ( $this->patterns as $pattern ) {
			// Patterns are validated when loaded, so errors should be rare.
			// If a pattern is invalid, skip it (don't exclude the file).
			$result = preg_match( $pattern, $path );
			if ( false === $result ) {
				// Invalid pattern - skip it.
				continue;
			}
			if ( 1 === $result ) {
				return true;
			}
		}

		if ( $this->max_file_size_bytes > 0 && $size > $this->max_file_size_bytes ) {
			return true;
		}

		return false;
	}

	/**
	 * Check whether a path is excluded specifically by a built-in (plugin-shipped) pattern,
	 * as opposed to a user's custom exclusion pattern or the size limit.
	 *
	 * Used to attribute excluded-file counts in the backup log to defaults the user did not
	 * choose (#404) — e.g. a plugin version adding a new built-in exclusion should not look
	 * like unexplained data loss the way it did for the uploads-webpc exclusion in 1.28.7.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if a built-in pattern matches this path.
	 */
	public function is_excluded_by_builtin( string $path ): bool {
		$path = wp_normalize_path( $path );

		foreach ( $this->builtin_patterns as $pattern ) {
			$result = preg_match( $pattern, $path );
			if ( 1 === $result ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the directory prefixes the own-storage exclusions were compiled from — the
	 * effective local backup base and the legacy uploads/backupridge/ location — limited to
	 * those whose pattern survived the backupridge_exclusion_patterns filter, exactly as
	 * is_excluded_by_own_storage() is.
	 *
	 * Callers use these to attribute an excluded file to the subtree it came from
	 * (backups/, tmp/, logs/) so the log can break the own-storage tally down by category
	 * instead of reporting one figure that mixes retained backups with real debris (#606).
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Normalized directory prefixes, each with a trailing slash.
	 */
	public function get_own_storage_roots(): array {
		$roots = [];
		foreach ( $this->own_storage_patterns as $pattern ) {
			if ( isset( $this->own_storage_roots_by_pattern[ $pattern ] ) ) {
				$roots[] = $this->own_storage_roots_by_pattern[ $pattern ];
			}
		}

		return array_values( array_unique( $roots ) );
	}

	/**
	 * Check whether a path is excluded specifically because it lives inside BackupRidge's
	 * own backup/temp storage (the effective local backup base, or the legacy
	 * uploads/backupridge/ location) — as opposed to generic cache/node_modules/other-plugin
	 * built-in exclusions.
	 *
	 * A large count here means leaked temp files or retained local backups piling up in the
	 * plugin's own storage, not unexplained data loss the way other built-in exclusions can
	 * look (#534).
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if an own-storage pattern matches this path.
	 */
	public function is_excluded_by_own_storage( string $path ): bool {
		$path = wp_normalize_path( $path );

		foreach ( $this->own_storage_patterns as $pattern ) {
			$result = preg_match( $pattern, $path );
			if ( 1 === $result ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get all exclusion patterns
	 *
	 * @return string[] Array of PCRE patterns.
	 */
	public function get_all_patterns(): array {
		return $this->patterns;
	}

	/**
	 * Load built-in exclusion patterns
	 *
	 * Excludes the effective backup base directory (where backups are stored)
	 * so that earlier backups are not included in the current backup.
	 *
	 * @return void
	 */
	private function load_builtin_patterns(): void {
		$backup_base        = $this->get_backup_base_for_exclusion();
		$own_backup_root    = ( '' !== $backup_base ) ? wp_normalize_path( $backup_base ) . '/' : null;
		$own_backup_pattern = ( null !== $own_backup_root )
			? '#' . preg_quote( $own_backup_root, '#' ) . '#'
			: null;

		$upload              = wp_upload_dir();
		$uploads_root        = ( isset( $upload['basedir'] ) && '' !== $upload['basedir'] )
			? wp_normalize_path( $upload['basedir'] . '/backupridge/' )
			: null;
		$uploads_backupridge = ( null !== $uploads_root )
			? '#' . preg_quote( $uploads_root, '#' ) . '#'
			: null;

		// BackupRidge's own backup/temp storage, as opposed to generic cache/junk (#534)
		// — re-intersected against $this->patterns after filters run, same as $builtin_patterns.
		$this->own_storage_patterns = array_values( array_filter( [ $own_backup_pattern, $uploads_backupridge ] ) );

		// Keep the directory each pattern was compiled from, so excluded files can be
		// attributed to backups/ vs tmp/ vs logs/ within it (#606).
		$this->own_storage_roots_by_pattern = [];
		if ( null !== $own_backup_pattern ) {
			$this->own_storage_roots_by_pattern[ $own_backup_pattern ] = $own_backup_root;
		}
		if ( null !== $uploads_backupridge ) {
			$this->own_storage_roots_by_pattern[ $uploads_backupridge ] = $uploads_root;
		}

		$this->patterns = array_filter(
			[
				// Own backup directory (effective base: backups/, tmp/, etc.) — avoid including prior backups.
				$own_backup_pattern,
				// Uploads-based backup directory (legacy / alternate location).
				$uploads_backupridge,
				// Other backup plugin directories.
				'#/updraft/#i',
				'#/ai1wm-backups/#i',
				'#/backwpup/#i',
				'#/(backups|backup-migration|backups-dup-lite|Dropbox_Backup|ShortpixelBackups|backup-guard)/#i',
				// Cache and temp directories (exclude /tmp/ at start for test compatibility).
				'#/(?<!^/tmp)(cache|wphb-cache|temp)/#i',
				'#/wp-content/(cache|wphb-cache|tmp|temp)/#i',
				// WebP conversion plugin cache — regeneratable, often 70k+ files.
				'#/uploads-webpc/#i',
				// Match /tmp/ directories that are actual temp dirs (not system /tmp/).
				'#^/tmp/[^/]+/tmp/#i',
				// WordPress upgrade.
				'#/wp-content/upgrade/#i',
				// Version control.
				'#/\.(git|svn|hg)/#',
				// This plugin's build/output directory (avoids permission issues and excludes build artifacts).
				'#/backupridge/build/#',
				// Test and dev artifacts (Playwright, Jest, node).
				'#/test-results/#i',
				'#/\.playwright-artifacts[^/]*/#i',
				'#/node_modules/#i',
				'#/\.nyc_output/#i',
				'#/coverage/#i',
				// OS junk.
				'#/\.DS_Store$#',
				'#/Thumbs\.db$#i',
				'#/desktop\.ini$#i',
				// Editor temp files.
				'#\.swp$#',
				'#~$#',
				'#\.bak$#',
			]
		);
	}

	/**
	 * Get the effective backup base path for exclusion.
	 *
	 * Uses the same resolution as the plugin (backupridge_get_default_local_backup_path or fallbacks)
	 * so that the directory where backups are stored is always excluded from file backup.
	 *
	 * @since 1.0.0
	 *
	 * @return string Backup base path (no trailing slash), or empty if not determinable.
	 */
	private function get_backup_base_for_exclusion(): string {
		if ( function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$base = backupridge_get_default_local_backup_path();
			if ( '' !== $base ) {
				return $base;
			}
		}
		if ( function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir = backupridge_get_uploads_basedir();
			if ( '' !== $basedir ) {
				return $basedir . '/backupridge';
			}
		}
		return '';
	}

	/**
	 * Load custom exclusion patterns from settings
	 *
	 * @param array $custom Array of custom PCRE patterns.
	 * @return void
	 */
	private function load_custom_patterns( array $custom ): void {
		foreach ( $custom as $pattern ) {
			// Validate pattern by attempting to match empty string.
			// preg_match returns: 1 (match), 0 (no match), false (error/invalid pattern).
			// Suppress warnings for invalid patterns (they are expected and handled gracefully).
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid patterns are expected and handled gracefully.
			$result = @preg_match( $pattern, '' );
			if ( false !== $result ) {
				// Pattern is valid (returns 0 or 1, not false).
				$this->patterns[] = $pattern;
			}
		}
	}
}
