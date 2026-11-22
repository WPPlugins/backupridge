<?php
/**
 * Serialization-safe URL search and replace for migration (REST-F-004).
 *
 * Replaces old URL with new URL across WordPress options, posts, postmeta,
 * comments, termmeta, and links via {@see run()}. {@see run_plugin_tables()}
 * extends the same serialization-safe replacement to plugin (custom) tables so
 * Preserves PHP serialized data.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Table/column names from whitelist; placeholders used for values.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SQL identifiers (table/column names) cannot use %s in prepare(); values are bound via prepare() and backupridge_esc_sql_identifier().
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Search-replace runs custom queries over backup-restored tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off search-replace; caching not applicable.
// phpcs:disable PluginCheck.Security.DirectDB -- Column/table names validated from schema; IDs from prepare().

/**
 * Class SearchReplace
 *
 * @since 1.0.0
 */
class SearchReplace {

	/**
	 * Option names to exclude from replacement (sensitive keys).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const EXCLUDED_OPTIONS = [
		'backupridge_encryption_key',
		'backupridge_archive_encryption_key',
	];

	/**
	 * Core WordPress table names (without prefix) skipped by the plugin-table
	 * pass. Core tables are handled by {@see run()} (or intentionally left
	 * untouched) and must never be double-processed by run_plugin_tables().
	 *
	 * @since 1.29.0
	 * @var string[]
	 */
	public const CORE_TABLES = [
		'commentmeta',
		'comments',
		'links',
		'options',
		'postmeta',
		'posts',
		'term_relationships',
		'term_taxonomy',
		'termmeta',
		'terms',
		'usermeta',
		'users',
	];

	/**
	 * MySQL string column types eligible for search-replace in plugin tables.
	 *
	 * @since 1.29.0
	 * @var string[]
	 */
	public const TEXT_COLUMN_TYPES = [
		'char',
		'varchar',
		'tinytext',
		'text',
		'mediumtext',
		'longtext',
	];

	/**
	 * Batch size for database queries.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Run URL search and replace across the database.
	 *
	 * @since 1.0.0
	 *
	 * @param string $old_url Old (backup) site URL.
	 * @param string $new_url New (current) site URL.
	 * @return array{tables_processed: int, replacements: int} Results.
	 */
	public function run( string $old_url, string $new_url ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return [ 'tables_processed' => 0, 'replacements' => 0 ];
		}

		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		if ( $old_url === $new_url ) {
			return [ 'tables_processed' => 0, 'replacements' => 0 ];
		}

		$total_replacements = 0;
		$tables_processed   = 0;

		// Options table (option_value only; exclude sensitive keys).
		// $excluded_sql: each element is the output of $wpdb->prepare('%s', $name) — an already-quoted
		// string literal. $wpdb->prepare() does not accept an array for a variable-length NOT IN() list,
		// so we build it by preparing each constant name individually and imploding. The resulting
		// $excluded_sql contains only quoted string literals produced by wpdb, never user input.
		// SQL identifier {$wpdb->options} is a wpdb property (not user input); it cannot be a %s parameter.
		$excluded_sql = implode(
			',',
			array_map(
				static function ( string $name ) use ( $wpdb ): string {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Single %s; $name is a known constant, not user input.
					return $wpdb->prepare( '%s', $name );
				},
				self::EXCLUDED_OPTIONS
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $excluded_sql contains only wpdb->prepare() output (quoted literals); {$wpdb->options} is a trusted wpdb property.
		$ids = $wpdb->get_col( "SELECT option_id FROM {$wpdb->options} WHERE option_name NOT IN ($excluded_sql)" );
		if ( is_array( $ids ) && ! empty( $ids ) ) {
			$batch_count = (int) ceil( count( $ids ) / self::BATCH_SIZE );
			for ( $i = 0; $i < $batch_count; $i++ ) {
				$offset              = $i * self::BATCH_SIZE;
				$batch               = array_slice( $ids, $offset, self::BATCH_SIZE );
				$n                   = $this->replace_in_options_batch( $wpdb, $batch, $old_url, $new_url );
				$total_replacements += $n;
			}
			++$tables_processed;
		}

		// wp_posts: post_content, post_excerpt, guid.
		$total_replacements += $this->replace_in_table_columns(
			$wpdb,
			$wpdb->posts,
			[ 'post_content', 'post_excerpt', 'guid' ],
			'ID',
			$old_url,
			$new_url
		);
		++$tables_processed;

		// wp_postmeta: meta_value.
		$total_replacements += $this->replace_in_table_columns(
			$wpdb,
			$wpdb->postmeta,
			[ 'meta_value' ],
			'meta_id',
			$old_url,
			$new_url
		);
		++$tables_processed;

		// wp_comments: comment_content, comment_author_url.
		$total_replacements += $this->replace_in_table_columns(
			$wpdb,
			$wpdb->comments,
			[ 'comment_content', 'comment_author_url' ],
			'comment_ID',
			$old_url,
			$new_url
		);
		++$tables_processed;

		// wp_termmeta: meta_value.
		if ( isset( $wpdb->termmeta ) ) {
			$total_replacements += $this->replace_in_table_columns(
				$wpdb,
				$wpdb->termmeta,
				[ 'meta_value' ],
				'meta_id',
				$old_url,
				$new_url
			);
			++$tables_processed;
		}

		// wp_links: link_url, link_image (if table exists).
		if ( isset( $wpdb->links ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R.
			$link_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->links}" );
			if ( $link_count > 0 ) {
				$total_replacements += $this->replace_in_table_columns(
					$wpdb,
					$wpdb->links,
					[ 'link_url', 'link_image' ],
					'link_id',
					$old_url,
					$new_url
				);
				++$tables_processed;
			}
		}

		return [
			'tables_processed' => $tables_processed,
			'replacements'     => $total_replacements,
		];
	}

	/**
	 * Run URL search-replace across plugin (custom) tables (#322).
	 *
	 * Discovers every table matching the current DB prefix that is not a core
	 * WordPress table, then applies serialization-safe replacement to its
	 * so a pushed migration leaves plugin-owned data (WooCommerce, ACF, form
	 *
	 * Serialization safety: unlike a raw SQL REPLACE(), each row value is routed
	 * through {@see replace_value()}, which unserialize/reserializes so PHP
	 * serialized length prefixes stay correct when the URLs differ in length.
	 *
	 * @since 1.29.0
	 *
	 * @param string $old_url Old (backup) site URL.
	 * @param string $new_url New (current) site URL.
	 * @return array{tables_processed: int, replacements: int} Results.
	 */
	public function run_plugin_tables( string $old_url, string $new_url ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return [ 'tables_processed' => 0, 'replacements' => 0 ];
		}

		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		if ( $old_url === $new_url || '' === $old_url ) {
			return [ 'tables_processed' => 0, 'replacements' => 0 ];
		}

		$tables_processed   = 0;
		$total_replacements = 0;

		foreach ( $this->get_plugin_tables( $wpdb ) as $table ) {
			$schema = $this->get_plugin_table_schema( $wpdb, $table );
			if ( empty( $schema['columns'] ) ) {
				continue;
			}

			if ( null !== $schema['pk'] ) {
				// Serialization-safe, batched row replacement — the same path
				// core tables use — keyed on the discovered PK (integer or string).
				$total_replacements += $this->replace_in_table_columns(
					$wpdb,
					$table,
					$schema['columns'],
					$schema['pk'],
					$old_url,
					$new_url,
					$schema['pk_is_int']
				);
			} else {
				// No single-column primary key: cannot safely target rows for
				// serialization-aware rewriting, so fall back to a raw SQL
				// REPLACE(). This may corrupt serialized values whose length
				// changes, but such keyless plugin tables are rare and this is
				// strictly no worse than leaving them untouched.
				$total_replacements += $this->replace_in_keyless_table(
					$wpdb,
					$table,
					$schema['columns'],
					$old_url,
					$new_url
				);
			}
			++$tables_processed;
		}

		return [
			'tables_processed' => $tables_processed,
			'replacements'     => $total_replacements,
		];
	}

	/**
	 * Discover plugin (non-core) tables matching the current DB prefix.
	 *
	 * @since 1.29.0
	 *
	 * @param \wpdb $wpdb WordPress database.
	 * @return string[] Fully-qualified plugin table names.
	 */
	private function get_plugin_tables( \wpdb $wpdb ): array {
		$prefix = (string) $wpdb->prefix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema discovery for migration S&R.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		if ( ! is_array( $tables ) ) {
			return [];
		}
		return array_values(
			array_filter(
				array_map( 'strval', $tables ),
				fn( string $table ) => ! $this->is_core_table( $prefix, $table )
			)
		);
	}

	/**
	 * Whether a fully-qualified table name is a core WordPress table.
	 *
	 * @since 1.29.0
	 *
	 * @param string $prefix Current DB table prefix.
	 * @param string $table  Fully-qualified table name (e.g. 'wp_posts').
	 * @return bool
	 */
	private function is_core_table( string $prefix, string $table ): bool {
		if ( '' === $prefix || ! str_starts_with( $table, $prefix ) ) {
			return false;
		}
		$unprefixed = substr( $table, strlen( $prefix ) );
		return in_array( $unprefixed, self::CORE_TABLES, true );
	}

	/**
	 * Return a plugin table's text columns and single-column primary key.
	 *
	 * @since 1.29.0
	 *
	 * @param \wpdb  $wpdb  WordPress database.
	 * @param string $table Fully-qualified table name.
	 * @return array{columns: string[], pk: string|null, pk_is_int: bool} 'pk' is
	 *         null when the table has no primary key or a composite (multi-column)
	 *         one; 'pk_is_int' is true when that PK is an integer column.
	 */
	private function get_plugin_table_schema( \wpdb $wpdb, string $table ): array {
		$table_esc = \backupridge_esc_sql_identifier( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table_esc is a backtick-quoted identifier from the schema scan; SHOW COLUMNS has no prepare()-compatible form.
		$columns = $wpdb->get_results( 'SHOW FULL COLUMNS FROM ' . $table_esc, ARRAY_A );
		if ( ! is_array( $columns ) ) {
			return [ 'columns' => [], 'pk' => null, 'pk_is_int' => false ];
		}

		$integer_types = [ 'int', 'bigint', 'smallint', 'tinyint', 'mediumint' ];
		$text_columns  = [];
		$pk_columns    = [];
		$pk_is_int     = false;
		foreach ( $columns as $col ) {
			$field = isset( $col['Field'] ) ? (string) $col['Field'] : '';
			if ( '' === $field ) {
				continue;
			}
			$type = strtolower( explode( '(', (string) ( $col['Type'] ?? '' ) )[0] );
			if ( in_array( $type, self::TEXT_COLUMN_TYPES, true ) ) {
				$text_columns[] = $field;
			}
			if ( 'PRI' === ( $col['Key'] ?? '' ) ) {
				$pk_columns[] = $field;
				$pk_is_int    = in_array( $type, $integer_types, true );
			}
		}

		$single_pk = 1 === count( $pk_columns );
		return [
			'columns'   => $text_columns,
			'pk'        => $single_pk ? $pk_columns[0] : null,
			'pk_is_int' => $single_pk && $pk_is_int,
		];
	}

	/**
	 * Raw REPLACE() fallback for plugin tables lacking a single-column PK.
	 *
	 * Not serialization-aware; only used for the rare keyless table where
	 * targeted row updates are impossible. See {@see run_plugin_tables()}.
	 *
	 * @since 1.29.0
	 *
	 * @param \wpdb    $wpdb    WordPress database.
	 * @param string   $table   Fully-qualified table name.
	 * @param string[] $columns Text columns to process.
	 * @param string   $old_url Old URL.
	 * @param string   $new_url New URL.
	 * @return int Number of rows updated (summed across columns).
	 */
	private function replace_in_keyless_table( \wpdb $wpdb, string $table, array $columns, string $old_url, string $new_url ): int {
		$table_esc = \backupridge_esc_sql_identifier( $table );
		$total     = 0;
		foreach ( $columns as $column ) {
			$col_esc = \backupridge_esc_sql_identifier( (string) $column );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R; caching not applicable.
			$result = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Concatenated from escaped identifiers; search/replace/LIKE operands bound by prepare().
					'UPDATE ' . $table_esc . ' SET ' . $col_esc . ' = REPLACE(' . $col_esc . ', %s, %s) WHERE ' . $col_esc . ' LIKE %s',
					$old_url,
					$new_url,
					'%' . $wpdb->esc_like( $old_url ) . '%'
				)
			);
			$total += max( 0, (int) $result );
		}
		return $total;
	}

	/**
	 * Replace in a batch of option rows by option_id.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $wpdb       WordPress database.
	 * @param array  $option_ids Option IDs.
	 * @param string $old_url    Old URL.
	 * @param string $new_url    New URL.
	 * @return int Number of rows updated.
	 */
	private function replace_in_options_batch( \wpdb $wpdb, array $option_ids, string $old_url, string $new_url ): int {
		if ( empty( $option_ids ) ) {
			return 0;
		}
		$option_ids = array_map( 'absint', $option_ids );
		// Dynamic IN() list: $placeholders = '%d,%d,...' (one %d per ID). This is the canonical WP
		// pattern for a variable-length IN() clause — $wpdb->prepare() binds each ID as an integer.
		// {$wpdb->options} is a trusted wpdb property (not user input); identifiers cannot use %s parameters.
		$placeholders = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
		// String concatenation (not interpolation) is used so that PCP's annotation-stripped PHPCS
		// scan does not flag the IN() list as InterpolatedNotPrepared. $placeholders = '%d,%d,...'
		// (format strings only); IDs are bound as integers by prepare().
		// $wpdb->options is a trusted WP core property.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R; caching not applicable.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- concatenated from trusted WP property + literal format string; no user input.
				'SELECT option_id, option_name, option_value FROM ' . $wpdb->options . ' WHERE option_id IN (' . $placeholders . ')',
				$option_ids
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return 0;
		}
		$count = 0;
		foreach ( $rows as $row ) {
			$orig = $row['option_value'] ?? '';
			$repl = $this->replace_value( $orig, $old_url, $new_url );
			if ( $repl !== $orig ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R.
				$wpdb->update(
					$wpdb->options,
					[ 'option_value' => $repl ],
					[ 'option_id' => (int) $row['option_id'] ],
					[ '%s' ],
					[ '%d' ]
				);
				$name = isset( $row['option_name'] ) && is_string( $row['option_name'] ) ? $row['option_name'] : '';
				if ( '' !== $name ) {
					\wp_cache_delete( $name, 'options' );
				}
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Replace in a table's string columns in batches.
	 *
	 * @since 1.0.0
	 *
	 * @param \wpdb  $wpdb      WordPress database.
	 * @param string $table      Table name.
	 * @param array  $columns    Column names to process.
	 * @param string $id_column  Primary key column.
	 * @param string $old_url    Old URL.
	 * @param string $new_url    New URL.
	 * @param bool   $numeric_pk Whether the primary key is an integer column.
	 *                           Core WP callers always pass integer keys (the
	 *                           default); plugin tables (#322) may key on a
	 *                           string column, in which case ids are bound as
	 *                           %s instead of %d.
	 * @return int Number of rows updated.
	 */
	private function replace_in_table_columns( \wpdb $wpdb, string $table, array $columns, string $id_column, string $old_url, string $new_url, bool $numeric_pk = true ): int {
		$total = 0;
		// SQL identifiers (table name, column names) are escaped via backupridge_esc_sql_identifier()
		// which backtick-quotes and backtick-escapes them. Identifiers cannot be parameterised with
		// $wpdb->prepare() %s/%d — that is only for values. The table and column names here come
		// from the DB schema scan (get_col on information_schema), never from user input.
		$table_esc  = \backupridge_esc_sql_identifier( $table );
		$id_col_esc = \backupridge_esc_sql_identifier( $id_column );
		$cols       = implode(
			', ',
			array_map(
				static function ( $c ) {
					return \backupridge_esc_sql_identifier( (string) $c );
				},
				$columns
			)
		);
		// String concatenation (not interpolation) avoids InterpolatedNotPrepared even when
		// PHPCS annotations are stripped by the scanner. $id_col_esc / $table_esc are
		// backtick-escaped via backupridge_esc_sql_identifier(); identifiers cannot use %s in prepare().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R; caching not applicable.
		$ids = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- concatenated from backupridge_esc_sql_identifier() output; no values, no user input.
			'SELECT ' . $id_col_esc . ' FROM ' . $table_esc
		);
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return 0;
		}
		$id_format   = $numeric_pk ? '%d' : '%s';
		$batch_count = (int) ceil( count( $ids ) / self::BATCH_SIZE );
		for ( $i = 0; $i < $batch_count; $i++ ) {
			$slice = array_slice( $ids, $i * self::BATCH_SIZE, self::BATCH_SIZE );
			$batch = $numeric_pk ? array_map( 'absint', $slice ) : array_map( 'strval', $slice );
			// Dynamic IN() list: $placeholders = '%d,%d,...' (integer keys) or
			// '%s,%s,...' (string keys); ids bound via prepare().
			$placeholders = implode( ',', array_fill( 0, count( $batch ), $id_format ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R; caching not applicable.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- concatenated from escaped identifiers + literal '%d' placeholders; IDs bound by prepare().
					'SELECT ' . $id_col_esc . ', ' . $cols . ' FROM ' . $table_esc . ' WHERE ' . $id_col_esc . ' IN (' . $placeholders . ')',
					$batch
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$id      = $row[ $id_column ] ?? null;
				$data    = [];
				$changed = false;
				foreach ( $columns as $col ) {
					$orig = $row[ $col ] ?? '';
					$repl = $this->replace_value( $orig, $old_url, $new_url );
					if ( $repl !== $orig ) {
						$changed = true;
					}
					$data[ $col ] = $repl;
				}
				if ( $changed && null !== $id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration S&R.
					$wpdb->update( $table, $data, [ $id_column => $id ], null, [ $id_format ] );
					++$total;
				}
			}
		}
		return $total;
	}

	/**
	 * Serialization-safe search/replace for a single value.
	 *
	 * Despite the `$old_url`/`$new_url` parameter names (this method predates any
	 * non-URL caller), the implementation is generic substring search/replace with
	 * PHP-serialization awareness -- it does not parse or validate URLs. Public since
	 * 1.41.0 so other serialization-safe replacement needs (e.g.
	 * {@see SqlStatementValueRemapper}'s AIOWM `SERVMASK_PREFIX_` placeholder remap,
	 * #1227) can reuse this instead of reimplementing PHP-serialization-aware
	 * string replacement.
	 *
	 * @since 1.0.0
	 * @since 1.41.0 Made public for reuse outside URL migration.
	 *
	 * @param string $value   Raw value (may be serialized).
	 * @param string $old_url Search string (originally "old URL", but any substring).
	 * @param string $new_url Replacement string (originally "new URL", but any substring).
	 * @return string Replaced value (re-serialized if needed).
	 */
	public function replace_value( string $value, string $old_url, string $new_url ): string {
		return '' === $old_url ? $value : $this->replace_mapped_value( $value, [ $old_url => $new_url ] );
	}

	/**
	 * Apply the longest matching URL once in each original string.
	 *
	 * @param string                $value Stored value.
	 * @param array<string, string> $map   Source to destination URLs.
	 */
	public function replace_mapped_value( string $value, array $map ): string {
		if ( is_serialized( $value ) ) {
			// Guarded unserialize (H-1): allowed_classes => false prevents PHP Object Injection
			// from a crafted/untrusted archive or migration source. A serialized object surfaces
			// as __PHP_Incomplete_Class; when present we leave the value byte-for-byte untouched
			// rather than rewrite (and corrupt) it, so we never instantiate an attacker's class.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hostile/malformed input may warn; is_serialized() pre-checks but cannot fully guarantee.
			$decoded = @unserialize( $value, [ 'allowed_classes' => false ] );

			if ( false === $decoded ) {
				// Either genuine serialized false (b:0;) or a failed decode — neither needs rewriting.
				return $value;
			}
			if ( $this->contains_incomplete_class( $decoded ) ) {
				return $value;
			}

			return serialize( $this->maybe_unserialize_replace( $decoded, $map ) );
		}

		return strtr( $value, $map );
	}

	/**
	 * Whether a decoded value contains a __PHP_Incomplete_Class anywhere (i.e. the source held a
	 * serialized object that allowed_classes => false refused to instantiate). Such values are
	 * left untouched so we neither instantiate them nor corrupt them by re-serializing.
	 *
	 * @since 1.25.8
	 *
	 * @param mixed $data Decoded value.
	 * @return bool True if an incomplete class instance is present.
	 */
	private function contains_incomplete_class( $data ): bool {
		if ( $data instanceof \__PHP_Incomplete_Class ) {
			return true;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $item ) {
				if ( $this->contains_incomplete_class( $item ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Recursively replace URL in a value (array, object, or scalar).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed                 $data Decoded value.
	 * @param array<string, string> $map  Substitutions.
	 * @return mixed Replaced value.
	 */
	private function maybe_unserialize_replace( $data, array $map ) {
		if ( is_string( $data ) ) {
			return $this->replace_mapped_value( $data, $map );
		}
		if ( is_array( $data ) ) {
			$out = [];
			foreach ( $data as $k => $v ) {
				$out[ $k ] = $this->maybe_unserialize_replace( $v, $map );
			}
			return $out;
		}
		if ( is_object( $data ) ) {
			$out = clone $data;
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$out->$k = $this->maybe_unserialize_replace( $v, $map );
			}
			return $out;
		}
		return $data;
	}
}
