<?php
/**
 * Serialization-safe placeholder remap for literal values inside a raw SQL
 * statement string (REST-F-001 wpress import, #1227).
 *
 * {@see RestoreEngine::remap_sql_table_prefix_in_statement()} rewrites the
 * backtick-quoted *table identifiers* of a cross-site restore (e.g. AIOWM's
 * `SERVMASK_PREFIX_` placeholder in `CREATE TABLE`/`INSERT INTO` targets) but
 * intentionally never touches quoted string *values* -- correctly so for a
 * generic BackupRidge-to-BackupRidge restore, where blindly rewriting any
 * substring match inside arbitrary post/option content would risk corrupting
 * real user data that happens to contain the detected prefix.
 *
 * All-in-One WP Migration's own exporter, however, also writes its
 * `SERVMASK_PREFIX_` placeholder into *values* it knows are prefix-dependent --
 * verified against real exports (tests/Fixtures/wpress/README.md): WordPress's
 * own `$wpdb->prefix`-prefixed meta/option key convention (`wp_capabilities`,
 * `wp_user_roles`, `wp_user_level`, etc.) lands in the dump as a literal
 * `'SERVMASK_PREFIX_capabilities'` string in the `option_name`/`meta_key`
 * column position of an INSERT statement. `SERVMASK_PREFIX_` is a distinctive
 * ServMask-owned constant, not a realistic collision with ordinary content, so
 * (unlike the identifier remap's detected prefix) it is safe to search for
 * unconditionally within quoted string literals.
 *
 * @package BackupRidge
 * @since 1.41.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites occurrences of a literal placeholder string inside the quoted
 * string values of a raw SQL statement, reusing {@see SearchReplace}'s
 * serialization-safe single-value replacement so a placeholder nested inside
 * PHP-serialized data (not observed in the real fixtures, but not
 * structurally impossible for other plugins/dumps) does not have its length
 * prefix corrupted.
 *
 * @since 1.41.0
 */
class SqlStatementValueRemapper {

	/**
	 * Serialization-safe single-value replacer (reused, not reimplemented).
	 *
	 * @since 1.41.0
	 * @var SearchReplace
	 */
	private SearchReplace $search_replace;

	/**
	 * Constructor.
	 *
	 * @since 1.41.0
	 *
	 * @param SearchReplace|null $search_replace Optional. Injected for testing; defaults to a new instance.
	 */
	public function __construct( ?SearchReplace $search_replace = null ) {
		$this->search_replace = $search_replace ?? new SearchReplace();
	}

	/**
	 * Replace every occurrence of $placeholder found inside single-quoted string
	 * literals of $sql with $replacement, leaving everything else (identifiers,
	 * keywords, numeric literals, double-quoted content) untouched.
	 *
	 * @since 1.41.0
	 *
	 * @param string $sql         Raw SQL statement text.
	 * @param string $placeholder Literal substring to search for (e.g. 'SERVMASK_PREFIX_').
	 * @param string $replacement Replacement substring (e.g. the current $wpdb->prefix).
	 * @return string Statement with matching literal values rewritten.
	 */
	public function remap( string $sql, string $placeholder, string $replacement ): string {
		if ( '' === $placeholder || $placeholder === $replacement ) {
			return $sql;
		}
		if ( false === strpos( $sql, $placeholder ) ) {
			// Fast path: nothing to do, skip the scan entirely.
			return $sql;
		}

		// Deliberately NOT a PCRE regex here. An earlier version used
		// "/'(?:\\.|[^'\\])*'/s" via preg_replace_callback(), which is correct for small
		// input but silently fails on a large statement containing several long
		// PHP-serialized values: PCRE's JIT can exhaust its stack on that pattern shape
		// (PREG_JIT_STACKLIMIT_ERROR), and preg_replace_callback() returns null on any
		// regex engine error -- which this class then can't distinguish from "no
		// matches", so it would silently skip the whole statement's remap. Confirmed
		// against the real 7.110 fixture's full database.sql (tests/Fixtures/wpress/
		// README.md): one single call over the ~1.2MB file reproduces the failure. This
		// SQL is attacker-controllable (an uploaded .wpress archive), so a construction
		// not just a large-file inconvenience -- replaced with a linear single-pass
		// scanner: O(n) in statement length, no backtracking, no recursion, no stack to
		// exhaust.
		$length = strlen( $sql );
		$out    = '';
		$i      = 0;
		while ( $i < $length ) {
			// Jump straight to the next quote (strpos, not a byte-by-byte loop) for the
			// span outside any literal -- identifiers, keywords, punctuation -- which is
			// most of a typical statement's bytes.
			$next_quote = strpos( $sql, "'", $i );
			if ( false === $next_quote ) {
				$out .= substr( $sql, $i );
				break;
			}
			$out .= substr( $sql, $i, $next_quote - $i );

			$start = $next_quote;
			$i     = $next_quote + 1;
			while ( $i < $length ) {
				$c = $sql[ $i ];
				if ( '\\' === $c && $i + 1 < $length ) {
					// Escaped char (including an escaped backslash or an escaped quote):
					// consume both bytes as a pair without inspecting the second byte,
					// same semantics the previous regex's "\\." alternative had.
					$i += 2;
					continue;
				}
				++$i;
				if ( "'" === $c ) {
					break;
				}
			}
			$token = substr( $sql, $start, $i - $start );
			$out  .= $this->maybe_replace_literal( $token, $placeholder, $replacement );
		}

		return $out;
	}

	/**
	 * Replace a placeholder inside one matched quoted literal, if present.
	 *
	 * @since 1.41.0
	 *
	 * @param string $token       Full matched literal, including its surrounding quotes.
	 * @param string $placeholder Literal substring to search for.
	 * @param string $replacement Replacement substring.
	 * @return string The literal (with surrounding quotes), rewritten if it matched.
	 */
	private function maybe_replace_literal( string $token, string $placeholder, string $replacement ): string {
		if ( false === strpos( $token, $placeholder ) ) {
			return $token;
		}

		$raw     = $this->unescape( $token );
		$rewrote = $this->search_replace->replace_value( $raw, $placeholder, $replacement );
		if ( $rewrote === $raw ) {
			return $token;
		}

		return $this->escape( $rewrote );
	}

	/**
	 * Decode a single-quoted SQL string literal (including its surrounding quotes)
	 * into its raw PHP string value, per MySQL/mysqldump backslash-escaping.
	 *
	 * @since 1.41.0
	 *
	 * @param string $token Matched literal, including surrounding quotes.
	 * @return string Decoded raw value.
	 */
	private function unescape( string $token ): string {
		$inner = substr( $token, 1, -1 );
		$map   = [
			"\\0"  => "\0",
			"\\'"  => "'",
			'\\"'  => '"',
			'\\b'  => "\x08",
			'\\n'  => "\n",
			'\\r'  => "\r",
			'\\t'  => "\t",
			'\\Z'  => "\x1a",
			'\\\\' => '\\',
		];
		return strtr( $inner, $map );
	}

	/**
	 * Encode a raw PHP string value back into a single-quoted SQL string literal.
	 *
	 * @since 1.41.0
	 *
	 * @param string $value Raw value.
	 * @return string Single-quoted, backslash-escaped SQL literal.
	 */
	private function escape( string $value ): string {
		$map = [
			'\\'   => '\\\\',
			"'"    => "\\'",
			"\0"   => '\\0',
			"\n"   => '\\n',
			"\r"   => '\\r',
			"\x1a" => '\\Z',
		];
		return "'" . strtr( $value, $map ) . "'";
	}
}
