<?php
/**
 * Backup filename template engine
 *
 * Resolves user-configurable filename templates with placeholder tokens.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * FilenameTemplate class
 *
 *
 * Filter hooks (for extensions and tests):
 * - backupridge_filename_template: (string $template, string $type) — modify template before resolution.
 * - backupridge_filename_context: (array $context, array $params) — modify placeholder context.
 * - backupridge_filename_resolved: (string $result, string $template, array $context) — modify final resolved string.
 *
 * @since 1.0.0
 */
class FilenameTemplate {

	/**
	 * Default template when none is configured or template is empty.
	 *
	 * @var string
	 */
	public const DEFAULT_TEMPLATE = '{site}_{datetime}_{id}';

	/**
	 * Maximum resolved filename length.
	 *
	 * @var int
	 */
	private const MAX_LENGTH = 200;

	/**
	 *
	 * @var array<string>
	 */
	private const FREE_PLACEHOLDERS = [
		'site',
		'date',
		'time',
		'datetime',
		'id',
	];

	/**
	 * Characters unsafe for filenames.
	 *
	 * @var string
	 */
	private const UNSAFE_CHARS = '/\\:*?"<>|';

	/**
	 * Resolve a template string by substituting placeholders with context values.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $template The template string (e.g. '{site}_{datetime}_{id}').
	 * @param array<string, mixed> $context  Keyed placeholder values.
	 *
	 * @return string The resolved, sanitized filename stem.
	 */
	public function resolve( string $template, array $context ): string {
		if ( '' === $template ) {
			$template = self::DEFAULT_TEMPLATE;
		}

		$template = (string) \apply_filters( 'backupridge_filename_template', $template, $context['type'] ?? 'full' );
		$context  = (array) \apply_filters( 'backupridge_filename_context', $context, [] );

		foreach ( $context as $key => $value ) {
			$template = str_replace( '{' . $key . '}', $this->sanitize_segment( (string) $value ), $template );
		}

		// Strip any remaining unresolved placeholders.
		$template = (string) preg_replace( '/\{[a-z][a-z0-9_-]*\}/i', '', $template );

		$result = $this->sanitize_final( $template );

		$result = (string) \apply_filters( 'backupridge_filename_resolved', $result, $template, $context );

		return $result;
	}

	/**
	 * Validate a template string before saving.
	 *
	 * @since 1.0.0
	 *
	 * @param string $template The template string to validate.
	 *
	 * @return true|\WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate( string $template ) {
		if ( '' === $template ) {
			return true;
		}

		if ( false === strpos( $template, '{id}' ) && false === strpos( $template, '{datetime}' ) ) {
			return new \WP_Error(
				'missing_uniqueness',
				\__( 'Template must include {id} or {datetime} to ensure unique filenames.', 'backupridge' )
			);
		}

		return true;
	}

	/**
	 * Build the context array for placeholder resolution.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $params Optional parameters (type, schedule_name).
	 *
	 * @return array<string, string> Keyed placeholder values.
	 */
	public function build_context( array $params = [] ): array {
		$host = \wp_parse_url( \home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? $host : 'localhost';

		$context = [
			'site'     => $host,
			'date'     => \gmdate( 'Y-m-d' ),
			'time'     => \gmdate( 'H-i-s' ),
			'datetime' => \gmdate( 'Y-m-d_H-i-s' ),
			'id'       => \substr( \md5( (string) random_int( 0, PHP_INT_MAX ) . \uniqid( '', true ) ), 0, 6 ),
		];

		$context = (array) \apply_filters( 'backupridge_filename_context', $context, $params );

		return $context;
	}

	/**
	 * Build placeholder context for resolving filename_template at job creation time.
	 *
	 * Uses backup_start_time for date/time/datetime/weekday; derives stable {id} from job_id.
	 *
	 * @since 1.0.0
	 *
	 *
	 * @return array<string, string> Keyed placeholder values.
	 */
	public function build_job_context( array $params ): array {
		$backup_start_time = isset( $params['backup_start_time'] ) ? (int) $params['backup_start_time'] : \time();
		$job_id            = isset( $params['job_id'] ) ? (string) $params['job_id'] : '';
		$job_type          = isset( $params['type'] ) ? (string) $params['type'] : 'manual';

		$host = \wp_parse_url( \home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? $host : 'localhost';

		$short_id = '' !== $job_id
			? \substr( \md5( $job_id ), 0, 6 )
			: \substr( \md5( (string) \random_int( 0, \PHP_INT_MAX ) . \uniqid( '', true ) ), 0, 6 );

		$context = [
			'site'     => $this->sanitize_segment( $host ),
			'date'     => \gmdate( 'Y-m-d', $backup_start_time ),
			'time'     => \gmdate( 'H-i-s', $backup_start_time ),
			'datetime' => \gmdate( 'Y-m-d_H-i-s', $backup_start_time ),
			'id'       => $short_id,
		];

		$context = (array) \apply_filters( 'backupridge_filename_context', $context, $params );

		return $context;
	}

	/**
	 * Return a preview string using the current site context.
	 *
	 * @since 1.0.0
	 *
	 * @param string $template The template to preview.
	 *
	 * @return string The resolved preview filename.
	 */
	public function get_preview( string $template ): string {
		return $this->resolve( $template, $this->build_context() );
	}

	/**
	 * Return the list of available placeholders, grouped by tier.
	 *
	 * @since 1.0.0
	 *
	 */
	public function get_available_placeholders(): array {
		$placeholders = [
			'free'    => self::FREE_PLACEHOLDERS,
			'premium' => [],
		];

		return (array) \apply_filters( 'backupridge_filename_placeholders', $placeholders );
	}

	/**
	 * Build backup filename stem in fixed format: prefix_YYYYMMDD_HHMMSS.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param string $prefix    Resolved prefix (e.g. 'backupridge', 'my-site').
	 * @param int    $timestamp Unix timestamp (e.g. backup start time, GMT).
	 *
	 * @return string Stem e.g. 'backupridge_20260305_133000'.
	 */
	public function build_backup_stem( string $prefix, int $timestamp ): string {
		$prefix = $this->sanitize_segment( $prefix );
		if ( '' === $prefix ) {
			$prefix = 'backupridge';
		}
		$date = \gmdate( 'Ymd', $timestamp );
		$time = \gmdate( 'His', $timestamp );

		return $prefix . '_' . $date . '_' . $time;
	}

	/**
	 * Format sequence suffix for multi-part archives: empty when single part, _001/_002 when multi.
	 *
	 * @since 1.0.0
	 *
	 * @param int $part_index 1-based part number (1, 2, 3, ...).
	 * @param int $part_count Total number of parts (1 = no suffix).
	 *
	 * @return string '' when part_count is 1, otherwise '_001', '_002', etc.
	 */
	public function format_sequence_suffix( int $part_index, int $part_count ): string {
		if ( $part_count <= 1 ) {
			return '';
		}

		return '_' . str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT );
	}

	/**
	 *
	 * When host_override or site_name_override are null, uses home_url() / get_bloginfo('name').
	 * Pass overrides in unit tests to avoid WordPress dependency.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $prefix_key        'backupridge', 'site_url', or 'site_name'.
	 * @param string|null $host_override    Optional host for site_url (e.g. in tests).
	 * @param string|null $site_name_override Optional site name for site_name (e.g. in tests).
	 *
	 * @return string Resolved prefix, sanitized for filenames.
	 */
	public function resolve_prefix( string $prefix_key, ?string $host_override = null, ?string $site_name_override = null ): string {
		if ( 'backupridge' === $prefix_key ) {
			return 'backupridge';
		}

		if ( 'site_url' === $prefix_key ) {
			$host = $host_override;
			if ( null === $host && \function_exists( 'home_url' ) ) {
				$parsed = \wp_parse_url( \home_url(), PHP_URL_HOST );
				$host   = \is_string( $parsed ) ? $parsed : 'localhost';
			}
			$host = $host ?? 'localhost';

			return $this->sanitize_segment( $host );
		}

		if ( 'site_name' === $prefix_key ) {
			$name = $site_name_override;
			if ( null === $name && \function_exists( 'get_bloginfo' ) ) {
				$name = \get_bloginfo( 'name' );
				$name = \is_string( $name ) ? $name : 'site';
			}
			$name = $name ?? 'site';

			return $this->sanitize_segment( $name );
		}

		return 'backupridge';
	}

	/**
	 * Sanitize a single segment of the resolved filename.
	 *
	 * Lowercase, replace dots and spaces with hyphens, strip unsafe chars.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Raw segment value.
	 *
	 * @return string Sanitized segment.
	 */
	public function sanitize_segment( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = str_replace( [ '.', ' ' ], '-', $value );

		// Strip unsafe filesystem characters and null bytes.
		$unsafe_count = strlen( self::UNSAFE_CHARS );
		for ( $i = 0; $i < $unsafe_count; $i++ ) {
			$value = str_replace( self::UNSAFE_CHARS[ $i ], '', $value );
		}
		$value = str_replace( "\0", '', $value );

		// Strip anything not in [a-z0-9_-].
		$value = (string) preg_replace( '/[^a-z0-9_-]/', '', $value );

		// Collapse consecutive hyphens and underscores.
		$value = (string) preg_replace( '/[-_]{2,}/', '-', $value );

		return trim( $value, '-_' );
	}

	/**
	 * Final sanitization of the full resolved string.
	 *
	 * @param string $value The resolved template string.
	 *
	 * @return string Sanitized and truncated result.
	 */
	private function sanitize_final( string $value ): string {
		// Strip unsafe characters.
		$unsafe_count = strlen( self::UNSAFE_CHARS );
		for ( $i = 0; $i < $unsafe_count; $i++ ) {
			$value = str_replace( self::UNSAFE_CHARS[ $i ], '', $value );
		}
		$value = str_replace( "\0", '', $value );

		// Collapse consecutive separators.
		$value = (string) preg_replace( '/[-_]{2,}/', '_', $value );

		$value = trim( $value, '-_ ' );

		if ( strlen( $value ) > self::MAX_LENGTH ) {
			$value = substr( $value, 0, self::MAX_LENGTH );
			$value = rtrim( $value, '-_' );
		}

		return $value;
	}
}
