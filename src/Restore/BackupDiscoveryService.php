<?php
/**
 * Scans local backup folders for unregistered datasets and registers them as jobs.
 *
 * Shared by the "Discover local backups" AJAX handler ({@see \BackupRidge\Admin\BackupListAjaxHandler})
 * and the `wp backupridge discover` / `wp backupridge import` CLI commands (#776), so both surfaces
 * scan, group, and register archives the same way instead of duplicating the logic.
 *
 * @package BackupRidge
 * @since 1.34.0
 */

namespace BackupRidge\Restore;

use BackupRidge\Core\TaskManager;
use BackupRidge\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class BackupDiscoveryService
 *
 * @since 1.34.0
 */
class BackupDiscoveryService {

	/**
	 * Finalizer used for file validation and naming-convention grouping.
	 *
	 * @var UploadFinalizer
	 */
	private UploadFinalizer $finalizer;

	/**
	 * Constructor.
	 *
	 * @since 1.34.0
	 *
	 * @param UploadFinalizer|null $finalizer Optional. Defaults to a new instance.
	 */
	public function __construct( ?UploadFinalizer $finalizer = null ) {
		$this->finalizer = $finalizer ?? new UploadFinalizer();
	}

	/**
	 * Scan directories for datasets: groups split parts and resolves each dataset's manifest
	 * (backup components, and the archive's own site_url for foreign-dataset detection).
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string> $dirs Directories to scan.
	 * @return array<int, array{archives: array<int, string>, backup_components: array<string, bool>, manifest: array<string, mixed>, display_name: string}>
	 */
	public function scan_dirs( array $dirs ): array {
		$out = [];

		foreach ( $dirs as $dir ) {
			if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}

			$list = glob( rtrim( $dir, '/\\' ) . '/*' );
			if ( ! is_array( $list ) ) {
				continue;
			}

			$names = [];
			$paths = [];
			foreach ( $list as $path ) {
				if ( ! is_file( $path ) ) {
					continue;
				}
				$name = basename( $path );
				if ( str_starts_with( $name, '.' ) ) {
					continue;
				}
				$names[]        = $name;
				$paths[ $name ] = $path;
			}

			$groups = $this->finalizer->group_by_naming_convention( $names );
			foreach ( $groups as $group_names ) {
				if ( ! is_array( $group_names ) || empty( $group_names ) ) {
					continue;
				}

				$archive_paths = [];
				foreach ( $group_names as $name ) {
					$path = $paths[ $name ] ?? '';
					if ( '' !== $path && $this->finalizer->validate_file( $path ) ) {
						$archive_paths[] = $path;
					}
				}
				if ( empty( $archive_paths ) ) {
					continue;
				}

				$manifest   = $this->resolve_manifest_for_dataset( $archive_paths, $dir );
				$components = $this->is_wpress_dataset( $archive_paths )
					? $this->components_for_wpress()
					: $this->components_from_manifest( $manifest );
				$display    = $this->build_display_name_for_dataset( $archive_paths );

				$out[] = [
					'archives'          => $archive_paths,
					'backup_components' => $components,
					'manifest'          => $manifest ?? [],
					'display_name'      => $display,
				];
			}
		}

		return $out;
	}

	/**
	 * Build the single dataset (group of split parts) that a given file belongs to, by scanning
	 * its containing directory for siblings sharing its naming-convention group. Used by
	 * `wp backupridge import <path>` (#776) for a file living outside the backups directory.
	 *
	 * @since 1.34.0
	 *
	 * @param string $file_path Path to one archive part.
	 * @return array{archives: array<int, string>, backup_components: array<string, bool>, manifest: array<string, mixed>, display_name: string}|null Null if the file is not a valid archive.
	 */
	public function find_dataset_for_file( string $file_path ): ?array {
		if ( ! is_readable( $file_path ) || ! is_file( $file_path ) || ! $this->finalizer->validate_file( $file_path ) ) {
			return null;
		}

		$dir      = dirname( $file_path );
		$datasets = $this->scan_dirs( [ $dir ] );
		$target   = basename( $file_path );

		foreach ( $datasets as $dataset ) {
			foreach ( $dataset['archives'] as $path ) {
				if ( basename( $path ) === $target ) {
					return $dataset;
				}
			}
		}

		return null;
	}

	/**
	 * Determine whether a dataset is already registered by comparing archive basenames.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string>               $archive_paths Paths for the candidate dataset.
	 * @param array<int, array<string, mixed>> $existing_jobs Existing job arrays.
	 * @return bool True if already registered.
	 */
	public function is_dataset_registered( array $archive_paths, array $existing_jobs ): bool {
		$candidate = array_map( 'basename', array_filter( $archive_paths, 'is_string' ) );
		sort( $candidate );

		foreach ( $existing_jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$job_archives = $job['archives'] ?? [];
			if ( ! is_array( $job_archives ) || empty( $job_archives ) ) {
				continue;
			}
			$existing = array_map( 'basename', array_filter( $job_archives, 'is_string' ) );
			sort( $existing );
			if ( $existing === $candidate ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a dataset's embedded manifest points at a different site than this one (#776).
	 *
	 * Unlike the remote orphan detector's `foreign` classification (#717) -- which can only guess
	 * from filename prefix, since downloading the full archive first would defeat the point of not
	 * adopting it yet -- a locally discovered archive is already fully present, so its manifest can
	 * be read cheaply and compared directly, the same field RestoreEngine itself trusts
	 * ({@see \BackupRidge\Restore\RestoreEngine}, the manifest's nested host-environment snapshot). No
	 * manifest, or no site_url in it (older archives), is treated as not-foreign: the safe default
	 * is registering a same-site backup, not silently refusing an upgrade's own older archives.
	 *
	 * @since 1.34.0
	 *
	 * @param array{manifest?: array<string, mixed>} $dataset          Dataset as returned by scan_dirs()/find_dataset_for_file().
	 * @param string                                 $current_site_url This site's home_url()/site_url().
	 * @return bool
	 */
	public function is_foreign_dataset( array $dataset, string $current_site_url ): bool {
		$manifest         = $dataset['manifest'] ?? [];
		$dataset_site_url = $manifest['host_environment']['wordpress']['site_url'] ?? $manifest['site_url'] ?? '';
		if ( ! is_string( $dataset_site_url ) || '' === $dataset_site_url || '' === $current_site_url ) {
			return false;
		}

		return $this->normalize_site_host( $dataset_site_url ) !== $this->normalize_site_host( $current_site_url );
	}

	/**
	 * Register a scanned dataset as a completed import job.
	 *
	 * @since 1.34.0
	 *
	 * @param TaskManager                                                                                                                        $task_manager Task manager to create/update the job with.
	 * @param array{archives: array<int, string>, backup_components: array<string, bool>, manifest?: array<string, mixed>, display_name: string} $dataset      Dataset info.
	 * @return string Created job ID or empty string.
	 */
	public function register_dataset( TaskManager $task_manager, array $dataset ): string {
		$archives   = $dataset['archives'];
		$components = $dataset['backup_components'];
		$manifest   = $dataset['manifest'] ?? [];
		$display    = $dataset['display_name'];

		if ( ! is_array( $archives ) || empty( $archives ) ) {
			return '';
		}
		if ( ! is_array( $components ) || empty( $components ) ) {
			$components = $this->all_components_map( true );
		}

		$stem       = $this->derive_import_backup_stem( $archives );
		$archive_ts = $this->derive_import_created_at( $archives );

		$job = $task_manager->create_job(
			[
				'type'                => 'import',
				'status'              => 'complete',
				'backup_components'   => $components,
				'remote_destinations' => [ 'local' ],
				// The archive's own mtime, not import time -- retention sorts oldest-first on
				// created_at, so a stale value here would let a years-old adopted archive outrank
				// genuinely newer backups (#429). backup_start_time carries the same value: it is
				// what StorageManager::get_complete_job_run_map() reads first.
				'created_at'          => $archive_ts,
				'backup_start_time'   => $archive_ts,
				'note'                => sprintf(
					/* translators: %s: imported backup name */
					__( 'Imported: %s', 'backupridge' ),
					$display
				),
			]
		);

		$job_id = $job['id'] ?? '';
		if ( ! is_string( $job_id ) || '' === $job_id ) {
			return '';
		}

		$task_manager->update_job(
			$job_id,
			[
				'archives'          => $archives,
				'storage'           => [ 'local' ],
				'backup_name'       => $display,
				'backup_name_stem'  => $stem,
				'backup_components' => $components,
				// Persist the archive's own manifest (#722) so RestoreEngine can prefer
				// host_environment site_url/home_url/table_prefix over re-reading the
				// just-imported (possibly partially-failed) DB.
				'manifest'          => $manifest,
			]
		);

		return $job_id;
	}

	/**
	 * Resolve the full backupridge manifest for a dataset (#722).
	 *
	 * Priority:
	 * - ZIP archive manifest (`backupridge-manifest.json` at the archive root)
	 * - .wpress archive manifest, synthesized from AIOWM's `package.json` (#1226)
	 * - Sidecar `{stem}_manifest.json` in the same directory
	 *
	 * Resolving this before a dataset is registered (rather than deferring to
	 * RestoreEngine at restore time) matters for .wpress datasets specifically: without
	 * it, `is_foreign_dataset()` below has no site_url to compare and
	 * `register_dataset()` would persist an empty manifest, forcing RestoreEngine to fall
	 * back to reading the just-imported (foreign-prefixed) DB for site identity (#722's
	 * hazard) instead of the archive's own, reliable record of it.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @param string             $dir           Directory for sidecar manifest lookup.
	 * @return array<string, mixed>|null Parsed manifest, or null when unavailable.
	 */
	private function resolve_manifest_for_dataset( array $archive_paths, string $dir ): ?array {
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || '' === $path ) {
				continue;
			}

			if ( preg_match( '/\.wpress$/i', $path ) ) {
				$wpress_manifest = $this->resolve_wpress_manifest( $path );
				if ( is_array( $wpress_manifest ) ) {
					return $wpress_manifest;
				}
				continue;
			}

			if ( ! preg_match( '/\.zip$/i', $path ) ) {
				continue;
			}

			$zip_manifest = $this->read_zip_manifest( $path );
			if ( is_array( $zip_manifest ) ) {
				return $zip_manifest;
			}
		}

		$first = $archive_paths[0] ?? '';
		$stem  = $this->guess_dataset_stem_from_filename( basename( (string) $first ) );
		if ( '' !== $stem ) {
			$sidecar = rtrim( $dir, '/\\' ) . '/' . $stem . '_manifest.json';
			if ( is_readable( $sidecar ) ) {
				$decoded = json_decode( (string) file_get_contents( $sidecar ), true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}

		return null;
	}

	/**
	 * Detect backup components from a resolved manifest.
	 *
	 * Fallback: assume all components available (best-effort for manual uploads, or archives
	 * whose manifest doesn't declare `backup_components`/`components`).
	 *
	 * @since 1.34.0
	 *
	 * @param array<string, mixed>|null $manifest Manifest resolved via resolve_manifest_for_dataset().
	 * @return array<string, bool> Component map.
	 */
	private function components_from_manifest( ?array $manifest ): array {
		if ( is_array( $manifest ) ) {
			$from = $manifest['backup_components'] ?? $manifest['components'] ?? null;
			if ( is_array( $from ) ) {
				return $this->normalize_component_map( $from, $this->all_components_map( false ) );
			}
		}
		return $this->all_components_map( true );
	}

	/**
	 * Whether a dataset's archives are a .wpress import (single-file; AIOWM never splits).
	 *
	 * @since 1.41.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @return bool
	 */
	private function is_wpress_dataset( array $archive_paths ): bool {
		$first = $archive_paths[0] ?? '';
		return is_string( $first ) && (bool) preg_match( '/\.wpress$/i', $first );
	}

	/**
	 * Component map for a .wpress dataset: every component AIOWM can produce, minus
	 * `wp_core` and `wp_content_other` (#1226). No new component-selection mechanism is
	 * needed for this: the existing map-of-booleans the restore UI already reads from
	 * `backup_components` is sufficient to express "this component is not available."
	 *
	 * `wp_core` is excluded because a .wpress export never contains WordPress core files --
	 * offering it would let a user select something the archive cannot satisfy.
	 *
	 * `wp_content_other` is excluded because, unlike BackupRidge's own archives (where it
	 * names a real, filterable component directory), a .wpress archive has no single
	 * literal top-level path segment meaning "everything not otherwise recognized" for
	 * RestoreEngine::translate_components_for_wpress() to filter on -- "unknown top-level
	 * segments -> WP_CONTENT_DIR" is destination-mapping plumbing for entries the archive
	 * happens to contain alongside whichever *other* component was selected
	 * (get_wpress_component_roots()'s fallback), not an independently selectable
	 * component. Offering it anyway would let a user select only wp_content_other and
	 * silently get every component instead (WpressReader::extract_to() treats an empty
	 * translated segment list as "no filter," not "match nothing").
	 *
	 * @since 1.41.0
	 *
	 * @return array<string, bool>
	 */
	private function components_for_wpress(): array {
		$components                     = $this->all_components_map( true );
		$components['wp_core']          = false;
		$components['wp_content_other'] = false;
		return $components;
	}

	/**
	 * Read a .wpress archive's package.json and synthesize a BackupRidge manifest from it (#1226).
	 *
	 * @since 1.41.0
	 *
	 * @param string $path Path to the .wpress file.
	 * @return array<string, mixed>|null Synthesized manifest, or null when unreadable/absent.
	 */
	private function resolve_wpress_manifest( string $path ): ?array {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		try {
			return WpressManifestTranslator::synthesize_from_archive( new WpressReader(), $path );
		} catch ( \Throwable $e ) {
			// Corrupt/unsupported archive: resolve_manifest_for_dataset() falls back to the
			// sidecar/no-manifest path rather than letting a bad .wpress file abort a
			// directory scan that may include other, valid datasets.
			return null;
		}
	}

	/**
	 * Component map with every key set to the same value.
	 *
	 * @since 1.34.0
	 *
	 * @param bool $value Value for every component.
	 * @return array<string, bool>
	 */
	private function all_components_map( bool $value ): array {
		return [
			'database'         => $value,
			'themes'           => $value,
			'plugins'          => $value,
			'mu_plugins'       => $value,
			'uploads'          => $value,
			'wp_content_other' => $value,
			'wp_core'          => $value,
		];
	}

	/**
	 * Normalize a component map against known keys.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int|string, mixed> $raw      Raw component array (associative map, or a list of component-key strings).
	 * @param array<string, bool>      $defaults Default map (also defines allowed keys).
	 * @return array<string, bool> Normalized map.
	 */
	private function normalize_component_map( array $raw, array $defaults ): array {
		$out = $defaults;

		// Manifest sometimes encodes components as a list of component keys. Compare the actual
		// keys against a 0-based sequence directly rather than (int)-casting each key: casting a
		// non-numeric string key (e.g. 'database') truncates to 0, which spuriously matches
		// index 0 whenever $raw has exactly one entry, misreading an associative single-component
		// override as a list and silently discarding it (#776).
		$is_list = array_keys( $raw ) === range( 0, count( $raw ) - 1 );
		if ( $is_list ) {
			foreach ( $raw as $value ) {
				if ( is_string( $value ) && array_key_exists( $value, $defaults ) ) {
					$out[ $value ] = true;
				}
			}
			return $out;
		}

		foreach ( array_keys( $defaults ) as $k ) {
			if ( array_key_exists( $k, $raw ) ) {
				$out[ $k ] = (bool) $raw[ $k ];
			}
		}

		return $out;
	}

	/**
	 * Read an embedded backupridge-manifest.json from a ZIP archive.
	 *
	 * @since 1.34.0
	 *
	 * @param string $zip_path Path to ZIP file.
	 * @return array<string, mixed>|null Parsed manifest array.
	 */
	private function read_zip_manifest( string $zip_path ): ?array {
		if ( ! is_readable( $zip_path ) ) {
			return null;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}

		$zip = new \ZipArchive();
		$res = $zip->open( $zip_path, \ZipArchive::RDONLY );
		if ( true !== $res ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property from PHP core.
		$num_files = $zip->numFiles;
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}

			$name = (string) $stat['name'];
			if ( '' === $name ) {
				continue;
			}

			$normalized = trim( str_replace( '\\', '/', $name ), '/' );
			if ( 'backupridge-manifest.json' !== $normalized ) {
				continue;
			}

			$content = $zip->getFromIndex( $i );
			$zip->close();
			if ( false === $content ) {
				return null;
			}
			$decoded = json_decode( (string) $content, true );
			return is_array( $decoded ) ? $decoded : null;
		}

		$zip->close();
		return null;
	}

	/**
	 * Guess dataset stem from a part filename.
	 *
	 * Matches the filename template `${stem}_${NNN}.zip` and returns `stem`. Also strips
	 * a bare `.wpress` extension (#1225): AIOWM exports never split into `_NNN` parts, so
	 * only the single-file case applies there.
	 *
	 * @since 1.34.0
	 *
	 * @param string $filename Archive filename.
	 * @return string Stem or empty string.
	 */
	private function guess_dataset_stem_from_filename( string $filename ): string {
		if ( preg_match( '/^(?P<stem>.+)_\d{3}\.zip$/i', $filename, $m ) ) {
			return (string) $m['stem'];
		}
		$stem = preg_replace( '/\.(?:zip|wpress)$/i', '', $filename );
		return is_string( $stem ) ? $stem : '';
	}

	/**
	 * Build a human display name for an imported dataset.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string> $archive_paths Archive paths.
	 * @return string
	 */
	private function build_display_name_for_dataset( array $archive_paths ): string {
		$first = $archive_paths[0] ?? '';
		$name  = basename( $first );
		$stem  = $this->guess_dataset_stem_from_filename( $name );
		return '' !== $stem ? $stem : __( 'Imported backup', 'backupridge' );
	}

	/**
	 * Derive the canonical `backup_name_stem` for an adopted/imported dataset. See
	 * {@see StorageManager::derive_retention_run_key()}.
	 *
	 * Public since 1.36.0: the local Discover preview (#464) uses this as the stable per-dataset
	 * key it hands back to the client, then re-derives from a fresh scan on register to locate the
	 * matching dataset again -- the same "never trust the client's copy" discipline the remote
	 * orphan panel's group_key already applies (see StorageAjaxHandler::handle_adopt_remote_backup()).
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths (parts share one stem).
	 * @return string Canonical stem, or empty string if no usable path is present.
	 */
	public function derive_import_backup_stem( array $archive_paths ): string {
		$first = $archive_paths[0] ?? '';
		if ( ! is_string( $first ) || '' === $first ) {
			return '';
		}
		return StorageManager::derive_retention_run_key( basename( $first ) );
	}

	/**
	 * Derive the `created_at` timestamp for an adopted/imported job from its archive files'
	 * actual mtimes, rather than the moment it was adopted (#429 item 2).
	 *
	 * Public since 1.36.0: the local Discover preview (#464) shows this same archive-mtime value
	 * as the "Modified" column, rather than reading filemtime() a second time with its own copy.
	 *
	 * @since 1.34.0
	 *
	 * @param array<int, string> $archive_paths Dataset archive paths.
	 * @return int Unix timestamp; falls back to the current time if no mtime is readable.
	 */
	public function derive_import_created_at( array $archive_paths ): int {
		$oldest = null;
		foreach ( $archive_paths as $path ) {
			if ( ! is_string( $path ) || '' === $path ) {
				continue;
			}
			$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort; missing/unreadable files fall back below.
			if ( false === $mtime ) {
				continue;
			}
			if ( null === $oldest || $mtime < $oldest ) {
				$oldest = $mtime;
			}
		}
		return null !== $oldest ? $oldest : time();
	}

	/**
	 * Normalize a site URL to a bare lowercase host for comparison, tolerant of scheme/www/path
	 * differences that don't actually indicate a different site.
	 *
	 * @since 1.34.0
	 *
	 * @param string $url Site URL.
	 * @return string
	 */
	private function normalize_site_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			return strtolower( preg_replace( '/^www\./i', '', $host ) ?? $host );
		}
		return strtolower( trim( $url, '/' ) );
	}
}
