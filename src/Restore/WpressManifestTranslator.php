<?php
/**
 * Translates a raw All-in-One WP Migration `package.json` (as decoded by
 * {@see WpressReader::read_manifest()}) into BackupRidge's own manifest shape.
 *
 * @package BackupRidge
 * @since 1.41.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation of AIOWM's `package.json` shape into the `host_environment` sub-key
 * BackupRidge's own manifests carry (see `HostEnvironmentSnapshot::capture()`), so
 * downstream restore logic that reads `$manifest['host_environment']['wordpress'][...]`
 * (`RestoreEngine::maybe_run_search_replace()`, `RestoreEngine::import_sql_file()`'s
 * caller, `BackupDiscoveryService::is_foreign_dataset()`) works unchanged for a wpress
 * dataset instead of falling back to reading the just-imported DB for site identity
 * (#722's hazard).
 *
 * No WordPress dependency: pure array-in, array-out, so it is unit-testable without a WP
 * bootstrap and safely reusable from both {@see BackupDiscoveryService} (at discovery/
 * registration time, before a job exists) and {@see RestoreEngine} (as a fallback when a
 * job was never registered through discovery -- e.g. Quick Restore -> Upload).
 *
 * @since 1.41.0
 */
class WpressManifestTranslator {

	/**
	 * Synthesize a BackupRidge manifest fragment from a decoded `package.json`.
	 *
	 * Verified against the real shape produced by AIOWM 7.97/7.110 (see
	 * tests/Fixtures/wpress/README.md): top-level `SiteURL`, `HomeURL`, a `WordPress`
	 * object with `Version`, and a `Database` object with `Prefix`, plus a `PHP` object
	 * with `Version`.
	 *
	 * The synthesized `table_prefix` is the source site's real, final table prefix (what
	 * AIOWM's own importer would rewrite the dump's `SERVMASK_PREFIX_` placeholder to) --
	 * it does not necessarily match the literal prefix physically present in the archive's
	 * `database.sql` dump. Callers that need the dump's *literal* prefix for SQL rewriting
	 * (RestoreEngine's DB-import step) must not pass this value through as-is; see
	 * RestoreEngine::run()'s wpress dispatch for why it deliberately does not.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $package_json Raw decoded package.json (from WpressReader::read_manifest()).
	 * @return array<string, mixed> Manifest fragment: ['host_environment' => ['wordpress' => [...], 'php'? => [...]]].
	 */
	public static function synthesize_manifest( array $package_json ): array {
		$wordpress_source = is_array( $package_json['WordPress'] ?? null ) ? $package_json['WordPress'] : [];
		$database_source  = is_array( $package_json['Database'] ?? null ) ? $package_json['Database'] : [];
		$php_source       = is_array( $package_json['PHP'] ?? null ) ? $package_json['PHP'] : [];

		$wordpress = [
			'site_url'     => self::string_field( $package_json, 'SiteURL' ),
			'home_url'     => self::string_field( $package_json, 'HomeURL' ),
			'table_prefix' => self::string_field( $database_source, 'Prefix' ),
		];

		$wp_version = self::string_field( $wordpress_source, 'Version' );
		if ( '' !== $wp_version ) {
			$wordpress['version'] = $wp_version;
		}

		$host_environment = [ 'wordpress' => $wordpress ];

		$php_version = self::string_field( $php_source, 'Version' );
		if ( '' !== $php_version ) {
			$host_environment['php'] = [ 'version' => $php_version ];
		}

		return [ 'host_environment' => $host_environment ];
	}

	/**
	 * Read a .wpress archive's `package.json` and synthesize a manifest from it in one step.
	 *
	 * @since 1.41.0
	 *
	 * @param WpressReader $reader       Reader instance (stateless; caller-provided so tests can reuse one).
	 * @param string       $archive_path Path to the .wpress file.
	 * @return array<string, mixed>|null Synthesized manifest, or null when the archive has no readable manifest entry.
	 */
	public static function synthesize_from_archive( WpressReader $reader, string $archive_path ): ?array {
		$package_json = $reader->read_manifest( $archive_path );
		if ( null === $package_json ) {
			return null;
		}
		return self::synthesize_manifest( $package_json );
	}

	/**
	 * Read a string field from a decoded JSON array, tolerating absence or a non-string value.
	 *
	 * @param array<string, mixed> $source Decoded JSON object.
	 * @param string               $key    Field key.
	 * @return string Field value, or '' if absent/non-string.
	 */
	private static function string_field( array $source, string $key ): string {
		$value = $source[ $key ] ?? '';
		return is_string( $value ) ? $value : '';
	}
}
