<?php
/**
 * Self-describing full-state file manifest embedded inside each archive.
 *
 * @package BackupRidge
 * @since 1.29.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Class FullStateManifest
 *
 * Every incremental archive embeds one of these (`backupridge-fullstate.json`) so that a
 * chain restore (#339) is both deletion-correct and portable (#345):
 *
 * - **Deletion-correct.** A differential archive ships only changed files. This manifest
 *   lists the *complete* set of paths that must exist after restore (per component). The
 *   restorer extracts baseline + differential, then deletes any path present after the
 *   baseline that is absent from this manifest — so files deleted since the baseline are
 *   not resurrected.
 * - **Portable.** Because the manifest travels *inside* the archive, restore and the chain
 *   resolver work from the archives alone — no `wp_options` dependency. This makes
 *
 *
 * @since 1.29.0
 */
class FullStateManifest {

	/**
	 * Filename embedded at the archive root.
	 *
	 * @since 1.29.0
	 */
	public const FILENAME = 'backupridge-fullstate.json';

	/**
	 * Schema version.
	 *
	 * @since 1.29.0
	 */
	public const VERSION = 1;

	/**
	 * Build the manifest JSON string.
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, array<int, array<string, mixed>>> $components Per-component full-state entries (each with path, size, shipped).
	 * @param array<string, mixed>                            $meta       Incremental metadata (role, stream id, baseline id, seq).
	 * @return string JSON document.
	 */
	public static function build( array $components, array $meta ): string {
		$doc = [
			'version'                 => self::VERSION,
			'generated_at'            => \gmdate( 'c' ),
			'incremental_role'        => (string) ( $meta['incremental_role'] ?? 'full' ),
			'incremental_stream_id'   => (string) ( $meta['incremental_stream_id'] ?? '' ),
			'incremental_baseline_id' => (string) ( $meta['incremental_baseline_id'] ?? '' ),
			'incremental_seq'         => (int) ( $meta['incremental_seq'] ?? 0 ),
			'components'              => [],
		];

		foreach ( $components as $component => $entries ) {
			if ( ! \is_array( $entries ) ) {
				continue;
			}
			$normalized = [];
			foreach ( $entries as $entry ) {
				if ( ! \is_array( $entry ) || ! isset( $entry['path'] ) ) {
					continue;
				}
				$normalized[] = [
					'path'    => (string) $entry['path'],
					'size'    => isset( $entry['size'] ) ? (int) $entry['size'] : 0,
					'shipped' => ! empty( $entry['shipped'] ),
				];
			}
			$doc['components'][ (string) $component ] = $normalized;
		}

		$json = \wp_json_encode( $doc, \JSON_UNESCAPED_SLASHES );
		return false === $json ? '' : $json;
	}

	/**
	 * Parse a manifest JSON string.
	 *
	 * @since 1.29.0
	 *
	 * @param string $json JSON document.
	 * @return array<string, mixed>|null Decoded manifest, or null when invalid.
	 */
	public static function parse( string $json ): ?array {
		if ( '' === $json ) {
			return null;
		}
		$data = \json_decode( $json, true );
		if ( ! \is_array( $data ) || ! isset( $data['components'] ) || ! \is_array( $data['components'] ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Extract the complete set of in-archive paths from a parsed manifest.
	 *
	 * Restore uses this as the authoritative "everything that must exist after restore"
	 * set for deletion reconciliation (#339).
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $manifest    Parsed manifest.
	 * @param array<int, string>   $only_components Optional component allow-list.
	 * @return array<int, string> Archive-relative paths.
	 */
	public static function all_paths( array $manifest, array $only_components = [] ): array {
		$paths      = [];
		$components = isset( $manifest['components'] ) && \is_array( $manifest['components'] ) ? $manifest['components'] : [];
		foreach ( $components as $component => $entries ) {
			if ( ! empty( $only_components ) && ! \in_array( (string) $component, $only_components, true ) ) {
				continue;
			}
			if ( ! \is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( \is_array( $entry ) && isset( $entry['path'] ) ) {
					$paths[] = (string) $entry['path'];
				}
			}
		}
		return $paths;
	}
}
