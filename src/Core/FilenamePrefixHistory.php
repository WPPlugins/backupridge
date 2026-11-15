<?php
/**
 * Remembers every archive filename prefix this site has written under, so the orphan
 * scan keeps recognizing its own archives after the prefix changes (#1441).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class FilenamePrefixHistory
 *
 * {@see \BackupRidge\Storage\StorageManager} classifies a remote archive as this site's own
 * only when its name starts `{prefix}_YYYYMMDD_HHMMSS`. Matching the current
 * `filename_prefix` alone made every archive written under an earlier prefix 'foreign', and
 * a foreign group is never offered for adopt or bulk delete, so changing the prefix put all
 * older orphans out of reach of "Delete all leftover backups" (#1424) for good.
 *
 * Entries are *resolved* prefixes (the literal text in the archive name, e.g. `example-com`),
 * not setting keys: a `site_url` key resolves to a different prefix after a domain change,
 * and the archive name is what the scan matches. Recording happens when a job is created
 * ({@see TaskManager::create_job()}), so the history holds exactly the prefixes this site
 * provably wrote archives under, whichever path changed the setting. migrate_to_21 seeds it
 * from the stems of existing job records for prefixes used before this class existed.
 *
 * Kept in its own option rather than in `backupridge_settings`: SettingsManager::save()
 * rebuilds settings from defaults plus validated input, which would drop an unlisted key on
 * every save.
 *
 * @since 1.48.0
 */
class FilenamePrefixHistory {

	/**
	 * Option key holding the list of resolved prefixes.
	 *
	 * @since 1.48.0
	 * @var string
	 */
	public const OPTION_KEY = 'backupridge_filename_prefix_history';

	/**
	 * Upper bound on stored entries; the oldest are dropped first. A prefix only changes when
	 * the owner edits the setting or the site's address/name changes, so this is never reached
	 * in practice and only bounds the regex built from the list.
	 *
	 * @since 1.48.0
	 * @var int
	 */
	public const MAX_ENTRIES = 20;

	/**
	 * Return the recorded prefixes, oldest first.
	 *
	 * @since 1.48.0
	 *
	 * @return array<int, string>
	 */
	public static function get(): array {
		$stored = \get_option( self::OPTION_KEY, [] );
		if ( ! \is_array( $stored ) ) {
			return [];
		}

		return \array_values( \array_filter( $stored, [ self::class, 'is_valid_prefix' ] ) );
	}

	/**
	 * Add a resolved prefix to the history; a no-op when it is already recorded or invalid.
	 *
	 * Never throws: it runs inside job creation, and a failed bookkeeping write must not stop
	 * a backup. The cost of a lost write is the pre-#1441 behavior for that one prefix.
	 *
	 * @since 1.48.0
	 *
	 * @param string $prefix Resolved prefix as it appears in archive names.
	 * @return void
	 */
	public static function record( string $prefix ): void {
		self::record_many( [ $prefix ] );
	}

	/**
	 * Add several resolved prefixes in one write.
	 *
	 * @since 1.48.0
	 *
	 * @param array<int, string> $prefixes Resolved prefixes.
	 * @return void
	 */
	public static function record_many( array $prefixes ): void {
		$history = self::get();
		$changed = false;
		foreach ( $prefixes as $prefix ) {
			if ( ! self::is_valid_prefix( $prefix ) || \in_array( $prefix, $history, true ) ) {
				continue;
			}
			$history[] = $prefix;
			$changed   = true;
		}
		if ( ! $changed ) {
			return;
		}

		$history = \array_slice( $history, -self::MAX_ENTRIES );
		try {
			\update_option( self::OPTION_KEY, $history, false );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Record the prefix of a backup stem, when the stem has the `{prefix}_YYYYMMDD_HHMMSS` shape.
	 *
	 * @since 1.48.0
	 *
	 * @param string $stem Backup name stem (with or without the `-{archive_secret}` suffix).
	 * @return void
	 */
	public static function record_from_stem( string $stem ): void {
		$prefix = self::prefix_from_stem( $stem );
		if ( null !== $prefix ) {
			self::record( $prefix );
		}
	}

	/**
	 * Seed the history from the stems of a list of job records (migrate_to_21).
	 *
	 * @since 1.48.0
	 *
	 * @param array<int, mixed> $jobs Job records, as returned by TaskManager::list_jobs().
	 * @return void
	 */
	public static function seed_from_jobs( array $jobs ): void {
		$prefixes = [];
		foreach ( $jobs as $job ) {
			$stem = \is_array( $job ) && \is_string( $job['backup_name_stem'] ?? null ) ? $job['backup_name_stem'] : '';
			$prefix = self::prefix_from_stem( $stem );
			if ( null !== $prefix ) {
				$prefixes[] = $prefix;
			}
		}
		self::record_many( $prefixes );
	}

	/**
	 * Extract the prefix from a stem shaped `{prefix}_YYYYMMDD_HHMMSS[...]`.
	 *
	 * never-a-guess outcome the orphan scan already applies to them.
	 *
	 * @since 1.48.0
	 *
	 * @param string $stem Backup name stem.
	 * @return string|null The prefix, or null when the stem does not have the shape.
	 */
	public static function prefix_from_stem( string $stem ): ?string {
		if ( 1 !== \preg_match( '/^([a-z0-9_-]+?)_\d{8}_\d{6}(?:[-_.]|$)/', $stem, $m ) ) {
			return null;
		}

		return self::is_valid_prefix( $m[1] ) ? $m[1] : null;
	}

	/**
	 * Build the orphan scan's own-archive pattern from a list of resolved prefixes.
	 *
	 * Anchored at the start only; see StorageManager::get_site_stem_pattern() for why trailing
	 * text after the timestamp does not make a stem foreign.
	 *
	 * @since 1.48.0
	 *
	 * @param array<int, string> $prefixes Resolved prefixes (current first, then history).
	 * @return string|null Regex pattern, or null when no prefix is usable.
	 */
	public static function build_stem_pattern( array $prefixes ): ?string {
		$quoted = [];
		foreach ( $prefixes as $prefix ) {
			if ( \is_string( $prefix ) && '' !== $prefix ) {
				$quoted[ $prefix ] = \preg_quote( $prefix, '/' );
			}
		}
		if ( [] === $quoted ) {
			return null;
		}

		return '/^(?:' . \implode( '|', $quoted ) . ')_\d{8}_\d{6}/';
	}

	/**
	 * Whether a value is a plausible resolved prefix (what FilenameTemplate::sanitize_segment()
	 * can produce).
	 *
	 * @param mixed $prefix Candidate.
	 * @return bool
	 */
	private static function is_valid_prefix( $prefix ): bool {
		return \is_string( $prefix ) && 1 === \preg_match( '/^[a-z0-9][a-z0-9_-]{0,99}$/', $prefix );
	}
}
