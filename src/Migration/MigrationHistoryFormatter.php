<?php
/**
 * Migration history row normalizer
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a stored `backupridge_migration_log` entry into a display row.
 *
 * The only writer is `MigrationEngine::record_history()`, which stores
 * `finished_at` / `destination` / `mode` / `direction`. The history template
 * once read `created_at` / `source_url` / `destination_url` / `method` instead,
 * so every row showed "January 1, 1970" and dashes (issue #1496). Both the
 * template and the list AJAX action go through this class so reader and writer
 * cannot drift apart again. Older or partial entries degrade to the placeholder.
 *
 * Returned values are unescaped; callers escape at output.
 *
 * @since 1.48.0
 */
class MigrationHistoryFormatter {

	/** Shown for any value the entry does not carry. */
	public const PLACEHOLDER = '—';

	/**
	 * Build a display row from a stored history entry.
	 *
	 * @param array<string, mixed> $entry Stored log entry (writer or legacy shape).
	 * @return array{migration_id: string, timestamp: int|null, date: string, source_url: string, destination_url: string, method: string, status: string, error: string}
	 */
	public static function to_row( array $entry ): array {
		$timestamp = self::timestamp( $entry );

		return [
			'migration_id'    => self::string_value( $entry, 'migration_id' ),
			'timestamp'       => $timestamp,
			'date'            => null === $timestamp ? self::PLACEHOLDER : self::format_date( $timestamp ),
			'source_url'      => self::source_url( $entry ),
			'destination_url' => self::first_non_empty( $entry, [ 'destination', 'destination_url' ] ),
			'method'          => self::method( $entry ),
			'status'          => self::string_value( $entry, 'status' ),
			'error'           => self::string_value( $entry, 'error' ),
		];
	}

	/**
	 * Resolve the entry's finish time; null when absent or not a positive number.
	 *
	 * @param array<string, mixed> $entry Stored log entry.
	 * @return int|null
	 */
	private static function timestamp( array $entry ): ?int {
		foreach ( [ 'finished_at', 'created_at' ] as $key ) {
			$value = $entry[ $key ] ?? null;
			if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ) {
				return (int) $value;
			}
		}
		return null;
	}

	/**
	 * Format a timestamp with the site's date + time format and timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private static function format_date( int $timestamp ): string {
		$date_format = (string) \get_option( 'date_format' );
		$time_format = (string) \get_option( 'time_format' );
		if ( '' === $date_format ) {
			$date_format = 'F j, Y';
		}
		if ( '' === $time_format ) {
			$time_format = 'g:i a';
		}

		$formatted = \wp_date( $date_format . ' ' . $time_format, $timestamp );
		return is_string( $formatted ) && '' !== $formatted ? $formatted : self::PLACEHOLDER;
	}

	/**
	 * Source URL: stored value, else this site for push rows.
	 *
	 * Push is the only direction this site records, and it is always the
	 * source of its own pushes.
	 *
	 * @param array<string, mixed> $entry Stored log entry.
	 * @return string
	 */
	private static function source_url( array $entry ): string {
		$stored = self::first_non_empty( $entry, [ 'source_url' ] );
		if ( self::PLACEHOLDER !== $stored ) {
			return $stored;
		}
		if ( 'push' === self::string_value( $entry, 'direction' ) ) {
			return (string) \home_url();
		}
		return self::PLACEHOLDER;
	}

	/**
	 * Human label for the push mode, matching the push wizard's wording.
	 *
	 * @param array<string, mixed> $entry Stored log entry.
	 * @return string
	 */
	private static function method( array $entry ): string {
		$mode = self::string_value( $entry, 'mode' );
		if ( '' === $mode ) {
			return self::first_non_empty( $entry, [ 'method' ] );
		}

		$labels = [
			'push'       => \__( 'Push to Another Site', 'backupridge' ),
			'staging'    => \__( 'Clone to Staging', 'backupridge' ),
			'production' => \__( 'Push Staging to Production', 'backupridge' ),
		];
		return $labels[ $mode ] ?? $mode;
	}

	/**
	 * First non-empty string among the given keys, else the placeholder.
	 *
	 * @param array<string, mixed> $entry Stored log entry.
	 * @param string[]             $keys  Keys in priority order.
	 * @return string
	 */
	private static function first_non_empty( array $entry, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = self::string_value( $entry, $key );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return self::PLACEHOLDER;
	}

	/**
	 * Scalar entry value as a string ('' when absent or not scalar).
	 *
	 * @param array<string, mixed> $entry Stored log entry.
	 * @param string               $key   Key.
	 * @return string
	 */
	private static function string_value( array $entry, string $key ): string {
		$value = $entry[ $key ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
