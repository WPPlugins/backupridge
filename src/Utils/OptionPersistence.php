<?php
/**
 * Option persistence with retry for slow or flaky storage
 *
 * Verifies update_option return and retries on failure so checkpoints, job,
 * and status are reliably saved. See docs/PERSISTENCE_VERIFY_AND_RETRY_DESIGN.md.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Option persistence with retry
 *
 * @since 1.0.0
 */
class OptionPersistence {

	/**
	 * Maximum delay between retries in milliseconds (cap for exponential backoff).
	 *
	 * @since 1.0.0
	 */
	const MAX_DELAY_MS = 2000;

	/**
	 * Read an option, bypassing the request-local object cache.
	 *
	 * For options another PHP process writes while this one is still running (job records,
	 * parallel upload worker records): without a persistent object cache, get_option() pins the
	 * first value it saw — including a cached "does not exist" in `notoptions` — for the life of
	 * the process, so a long-running reader never sees the other process's write (#297, #686).
	 *
	 * @since 1.33.0
	 *
	 * @param string $option        Option name.
	 * @param mixed  $default_value Optional. Value returned when the option is not set. Default false.
	 * @return mixed Option value, or `$default_value` when unset.
	 */
	public static function read_fresh( string $option, $default_value = false ) {
		if ( \function_exists( 'wp_cache_delete' ) ) {
			\wp_cache_delete( $option, 'options' );
			\wp_cache_delete( 'notoptions', 'options' );
		}

		return \get_option( $option, $default_value );
	}

	/**
	 * Persist an option with retry on failure
	 *
	 * Calls update_option (or the provided writer); on true, returns. On false, verifies
	 * by read-back (WordPress update_option returns false when value is unchanged); if
	 * stored value equals requested value, treats as success. Otherwise waits with
	 * exponential backoff and retries. On final failure throws RuntimeException so callers
	 * do not assume success. Tuned for slow or saturated hosts; use filter to adjust.
	 *
	 * @since 1.0.0
	 *
	 * @param string        $option       Option name.
	 * @param mixed         $value        Option value.
	 * @param bool          $autoload     Optional. Autoload. Default false.
	 * @param int           $max_attempts Maximum attempts. Default 6.
	 * @param int           $delay_ms     Initial delay between retries in milliseconds; backoff is exponential (capped). Default 150.
	 * @param callable|null $writer       Optional. Callable ( option, value, autoload ) => bool. Default null (use update_option).
	 * @return void
	 * @throws \RuntimeException When all attempts fail.
	 */
	public static function persist_with_retry(
		string $option,
		$value,
		bool $autoload = false,
		int $max_attempts = 6,
		int $delay_ms = 150,
		?callable $writer = null
	): void {
		if ( null === $writer ) {
			$writer = function ( $opt, $val, $autoload_flag ) {
				return \update_option( $opt, $val, $autoload_flag );
			};
		}

		// Allow hosts to increase retries or initial delay for slow/saturated environments.
		if ( \function_exists( 'apply_filters' ) ) {
			$filtered = \apply_filters( 'backupridge_option_persistence_retry_args', [ $max_attempts, $delay_ms ], $option );
			if ( \is_array( $filtered ) && isset( $filtered[0], $filtered[1] ) ) {
				$max_attempts = (int) $filtered[0];
				$delay_ms     = (int) $filtered[1];
			}
		}
		$max_attempts = \max( 1, $max_attempts );
		$delay_ms     = \max( 0, $delay_ms );

		$attempt = 0;
		while ( $attempt < $max_attempts ) {
			$ok = $writer( $option, $value, $autoload );
			if ( $ok ) {
				return;
			}
			// WordPress update_option returns false when the value is unchanged (no write). Treat as success.
			if ( ! \function_exists( 'get_option' ) ) {
				$existing = null;
			} else {
				$existing = \get_option( $option, null );
			}
			// Read-back success: stored value represents the requested value (see below for
			// why this cannot be a plain strict comparison).
			if ( null !== $existing && self::stored_value_matches( $existing, $value ) ) {
				return;
			}
			++$attempt;
			if ( $attempt >= $max_attempts ) {
				break;
			}
			// Exponential backoff: wait longer after each failure, capped at MAX_DELAY_MS.
			$wait_ms = $delay_ms > 0
				? (int) \min( $delay_ms * ( 2 ** ( $attempt - 1 ) ), self::MAX_DELAY_MS )
				: 0;
			if ( $wait_ms > 0 ) {
				if ( $wait_ms >= 1000 ) {
					\sleep( (int) ( $wait_ms / 1000 ) );
				} else {
					\usleep( $wait_ms * 1000 );
				}
			}
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML output.
		throw new \RuntimeException(
			\sprintf(
				/* translators: 1: option name, 2: number of attempts */
				\__( 'Failed to persist option %1$s after %2$d attempts.', 'backupridge' ),
				$option,
				$max_attempts
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Whether a stored option value represents the requested value after the wp_options round trip.
	 *
	 * WordPress stores scalar option values as strings (true → '1', 1723612800 → '1723612800'),
	 * so once the row exists a fresh process reads back a string and a strict `===` against a
	 * non-string scalar can never succeed — update_option() keeps reporting "unchanged" (false)
	 * and the retry loop throws even though the option is correct (#978). Mirror core's
	 * `_is_equal_database_value()`: scalars compare by their DB-bound string form; arrays and
	 * objects round-trip through serialization intact and still compare strictly.
	 *
	 * @since 1.37.0
	 *
	 * @param mixed $stored    Value read back from get_option().
	 * @param mixed $requested Value passed to persist_with_retry().
	 * @return bool
	 */
	private static function stored_value_matches( $stored, $requested ): bool {
		if ( $stored === $requested ) {
			return true;
		}
		if ( \is_scalar( $stored ) && \is_scalar( $requested ) ) {
			return (string) $stored === (string) $requested;
		}
		return false;
	}
}
