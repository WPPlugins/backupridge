<?php
/**
 * Transactional restore import into tables isolated from the live site.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * The journal records the last committed SQL byte alongside the staged writes.
 */
final class StagedDatabaseImport {
	private const MAX_LOGGED_URL_SKIP_IDENTITIES = 200;
	private const MAX_LOGGED_URL_SKIP_IDENTITIES_PER_TABLE = 50;

	/**
	 * Whether this batch encountered a definition outside the staged tables.
	 *
	 * @var bool
	 */
	public bool $skipped_definitions = false;

	/**
	 * Connect this import to the request's database session.
	 *
	 * @param \mysqli $db Database connection.
	 * @param string  $id Unique hexadecimal restore ID.
	 * @throws \InvalidArgumentException For an invalid ID.
	 */
	public function __construct( private \mysqli $db, private string $id ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{24}$/D', $id ) ) {
			throw new \InvalidArgumentException( 'Invalid restore ID.' );
		}
	}

	/**
	 * Stage one request's work and return its committed byte position.
	 *
	 * @param string                                    $path   SQL dump.
	 * @param string                                    $source Source table prefix.
	 * @param string                                    $target Destination table prefix.
	 * @param float                                     $budget Maximum time before yielding at a statement boundary.
	 * @param callable(string): array<int, string>|null $split Split an oversized INSERT into smaller statements.
	 * @return int Absolute offset of the next statement.
	 */
	public function batch( string $path, string $source, string $target, float $budget, ?callable $split = null ): int {
		$journal = $this->journal();
		$this->query( "CREATE TABLE IF NOT EXISTS $journal (id INT PRIMARY KEY, position BIGINT NOT NULL, tables LONGTEXT NOT NULL, source_urls TEXT NULL) ENGINE=InnoDB" );
		$this->query( "INSERT IGNORE INTO $journal (id, position, tables) VALUES (1, 0, '{}')" );
		$packet       = $this->query( 'SELECT @@SESSION.max_allowed_packet' );
		$packet_limit = $packet instanceof \mysqli_result ? (int) $packet->fetch_row()[0] : 0;
		$state        = $this->state();
		$offset       = (int) $state['position'];
		$tables       = $state['tables'];
		$reader       = new SqlStatementReader();
		$remapper     = new SqlStatementValueRemapper();
		$start        = ( hrtime( true ) / 1000000000 );
		$deadline     = $start + $budget;
		$pacing       = $start;
		$pending      = 0;
		$compound     = false;

		$this->query( 'SET @br_restore_tz = @@SESSION.time_zone, @br_restore_mode = @@SESSION.sql_mode, @br_restore_fk = @@SESSION.foreign_key_checks' );
		try {
			$this->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			$this->query( "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );
			// Both native exporters emit TIMESTAMP literals in UTC. Reapply
			// their session directive even after the reader has skipped the header.
			if ( 'SERVMASK_PREFIX_' !== $source ) {
				$this->query( "SET time_zone = '+00:00'" );
			}
			$this->query( 'START TRANSACTION' );
			foreach ( $reader->read_statement_chunks( $path, $offset ) as $chunk ) {
				$sql  = trim( (string) preg_replace( '/^(?:\s*--[^\n]*(?:\r\n|\n|\r))+/', '', $chunk ) );
				$next = $reader->get_statement_end_offset();
				if ( 'DELIMITER ;' === strtoupper( $sql ) ) {
					// The reader has consumed the final semicolon of DELIMITER ;;.
					$compound                  = true;
					$this->skipped_definitions = true;
					continue;
				}
				if ( $compound ) {
					// The reader splits inner statements, too. A remaining
					// semicolon marks the end of the exporter's double delimiter.
					if ( ! str_ends_with( $sql, ';' ) ) {
						continue;
					}
					$compound = false;
					$offset   = $next;
					continue;
				}
				if ( 'DELIMITER' === strtoupper( $sql ) ||
					preg_match( '/^(?:\/\*!\d+\s+)?(?:CREATE|DROP)\b(?:(?!\b(?:TABLE|INSERT|SELECT)\b).)*\b(?:VIEW|FUNCTION|PROCEDURE|TRIGGER|EVENT)\b/is', $sql ) ) {
					$this->skipped_definitions = true;
					$offset                    = $next;
					continue;
				}
				if ( preg_match( '/^(CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|INSERT\s+INTO)\s+`([^`]+)`(.*)$/isD', $sql, $match ) ) {
					$name  = $this->destination_name( $match[2], $source, $target );
					$stage = $this->stage_name( $name );
					$verb  = strtoupper( substr( $match[1], 0, 4 ) );
					if ( 'INSE' === $verb ) {
						if ( ! isset( $tables[ $name ] ) || ! preg_match( '/^\s*(?:\([^)]*\)\s*)?VALUES\s*\(/i', $match[3] ) ) {
							$this->unsupported();
						}
						// Old mysqldump versions spell an empty binary value as bare 0x.
						$values = preg_replace( '/\b0x(?=[,\);\s]|$)/', "X''", $match[3] );
						$values = preg_replace( "/\b0x''/", "X''", (string) $values );
						$sql    = "INSERT INTO $stage" . $values;
						if ( 'SERVMASK_PREFIX_' === $source ) {
							$sql = $remapper->remap( $sql, $source, $target );
						}
						$upsert = $name === $target . 'options' && false === stripos( $sql, ' ON DUPLICATE KEY UPDATE ' )
							? ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)'
							: '';
						$this->insert( $sql, $upsert, $packet_limit, $split );
					} else {
						// MySQL commits around DDL. Checkpoint before it and make it
						// replayable until the following journal write succeeds.
						$this->checkpoint( $offset, $tables );
						$this->query( 'COMMIT' );
						if ( 'DROP' === $verb ) {
							if ( ! preg_match( '/^\s*;?\s*$/D', $match[3] ) ) {
								$this->unsupported();
							}
							$this->query( "DROP TABLE IF EXISTS $stage" );
							unset( $tables[ $name ] );
						} else {
							if ( isset( $tables[ $name ] ) ) {
								$this->unsupported();
							}
							[ $definition, $engine ] = $this->stage_definition( $match[3], $source, $target );
							$this->query( "CREATE TABLE IF NOT EXISTS $stage" . $definition );
							if ( 'InnoDB' !== $this->engine( $stage ) ) {
								$this->unsupported();
							}
							$tables[ $name ] = $engine;
						}
						$this->checkpoint( $next, $tables );
						$this->query( 'START TRANSACTION' );
						$pending = 0;
					}
				} elseif ( ! $this->is_dump_directive( $sql ) ) {
					$this->unsupported();
				}

				$offset = $next;
				if ( ( hrtime( true ) / 1000000000 ) >= $deadline ) {
					break;
				}
				$now = ( hrtime( true ) / 1000000000 );
				if ( $now - $pacing >= 0.25 ) {
					$pause = min( ( $now - $pacing ) * 0.05, max( 0.0, $deadline - $now ) );
					usleep( (int) ( 1000000 * $pause ) );
					$pacing = ( hrtime( true ) / 1000000000 );
				}
				if ( ++$pending >= 250 ) {
					$this->checkpoint( $offset, $tables );
					$this->query( 'COMMIT' );
					$this->query( 'START TRANSACTION' );
					$pending = 0;
				}
			}
			if ( $compound ) {
				$this->unsupported();
			}
			$this->checkpoint( $offset, $tables );
			$this->query( 'COMMIT' );
		} finally {
			$this->db->rollback();
			$this->query( 'SET time_zone = @br_restore_tz, sql_mode = @br_restore_mode, foreign_key_checks = @br_restore_fk' );
		}
		return $offset;
	}

	/**
	 * Execute an INSERT within the server packet limit without committing fragments.
	 *
	 * @param string                                    $sql Input INSERT.
	 * @param string                                    $upsert Optional options-table suffix.
	 * @param int                                       $limit Server packet limit.
	 * @param callable(string): array<int, string>|null $split Split an oversized INSERT.
	 */
	private function insert( string $sql, string $upsert, int $limit, ?callable $split ): void {
		$statement = rtrim( $sql, " \t\r\n;" ) . $upsert;
		if ( $limit <= 0 || strlen( $statement ) < $limit ) {
			$this->query( $statement );
			return;
		}

		$parts = null === $split ? [] : $split( $sql );
		if ( count( $parts ) < 2 ) {
			$this->unsupported();
		}
		foreach ( $parts as $part ) {
			$this->insert( $part, $upsert, $limit, $split );
		}
	}

	/**
	 * Remap a dump table name to the destination's prefix.
	 *
	 * @param string $name   Dump table name.
	 * @param string $source Source prefix.
	 * @param string $target Destination prefix.
	 * @return string Destination table name.
	 */
	private function destination_name( string $name, string $source, string $target ): string {
		if ( '' !== $source && str_starts_with( $name, $source ) ) {
			return $target . substr( $name, strlen( $source ) );
		}
		return $name;
	}

	/**
	 * Keep foreign keys pointing at staging tables during the load.
	 *
	 * @param string $definition CREATE TABLE body and options.
	 * @param string $source     Source prefix.
	 * @param string $target     Destination prefix.
	 * @return array{string, string} Staging definition and original storage engine.
	 */
	private function stage_definition( string $definition, string $source, string $target ): array {
		if ( ! preg_match( '/^\s*\(.*\)\s*[^;]*;?\s*$/isD', $definition ) ||
			preg_match( '/\b(?:DATA|INDEX)\s+DIRECTORY\b/i', $definition ) ) {
			$this->unsupported();
		}
		// Skip quoted data, identifiers and comments. Names left in the resulting
		// DDL must refer to this restore, even when the live schema uses the same names.
		$pattern = <<<'REGEX'
~'(?:[^'\\]++|\\.|'')*'|"(?:""|[^"\\]++|\\.)*"|/\*.*?\*/|(?:CONSTRAINT|REFERENCES)\s+`[^`]+`|`(?:``|[^`])++`|\bREFERENCES\b~is
REGEX;
		$output  = preg_replace_callback(
			$pattern,
			function ( array $token ) use ( $source, $target ): string {
				if ( preg_match( '/^CONSTRAINT\s+`([^`]+)`$/iD', $token[0], $name ) ) {
					return 'CONSTRAINT ' . $this->table( 'fk_' . substr( hash( 'sha256', $name[1] ), 0, 24 ) );
				}
				if ( preg_match( '/^REFERENCES\s+`([^`]+)`$/iD', $token[0], $name ) ) {
					return 'REFERENCES ' . $this->stage_name( $this->destination_name( $name[1], $source, $target ) );
				}
				if ( 'REFERENCES' === strtoupper( $token[0] ) ) {
					$this->unsupported();
				}
				return $token[0];
			},
			$definition
		);
		if ( ! is_string( $output ) || preg_match( '/REFERENCES\s+`[^`]+`\s*\./i', $output ) ) {
			$this->unsupported();
		}
		$engine_pattern = '/\bENGINE\s*=\s*(\w+)\b(?=[^()]*$)/i';
		$engine         = 'InnoDB';
		if ( preg_match( $engine_pattern, $output, $match, PREG_OFFSET_CAPTURE ) ) {
			$engine = match ( strtolower( $match[1][0] ) ) {
				'innodb' => 'InnoDB',
				'myisam' => 'MyISAM',
				'aria'   => 'Aria',
				default => '',
			};
			if ( '' === $engine ) {
				$this->unsupported();
			}
			$output = substr_replace( $output, 'ENGINE=InnoDB', $match[0][1], strlen( $match[0][0] ) );
		} else {
			$output = rtrim( $output, " \t\n\r;" ) . ' ENGINE=InnoDB';
		}
		return [ $output, $engine ];
	}

	/**
	 * Look up the engine actually selected by MySQL for a staging table.
	 *
	 * @param string $table Quoted table name.
	 * @return string|null Storage engine, if the table exists.
	 */
	private function engine( string $table ): ?string {
		$name   = $this->db->real_escape_string( trim( $table, '`' ) );
		$result = $this->query( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$name'" );
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;
		return isset( $row[0] ) ? (string) $row[0] : null;
	}

	/**
	 * Ignore dump directives whose effects must stay local to the exporter or batch.
	 *
	 * @param string $sql SQL statement.
	 * @return bool Whether it is safe to skip.
	 */
	private function is_dump_directive( string $sql ): bool {
		return '' === $sql || 1 === preg_match(
			'/^(?:(?:\/\*!\d+\s+)?(?:SET\s|LOCK\s+TABLES\b|UNLOCK\s+TABLES\b|ALTER\s+TABLE\s+`[^`]+`\s+(?:DISABLE|ENABLE)\s+KEYS\b)|START\s+TRANSACTION\b|COMMIT\b|\/\*(?!\!))/i',
			$sql
		);
	}

	/**
	 * Expose the table name for option preservation before publication.
	 *
	 * @param string $name Live table name.
	 * @return string Quoted staging table name.
	 */
	public function stage_name( string $name ): string {
		// Leave room for InnoDB's suffix on auto-named foreign keys during RENAME.
		return $this->table( 's_' . substr( hash( 'sha256', $name ), 0, 16 ) );
	}

	/**
	 * Drop unpublished tables, including DDL interrupted before its checkpoint.
	 */
	public function discard(): void {
		if ( $this->is_published() ) {
			return;
		}
		$prefix = trim( $this->table( 's_' ), '`' );
		$result = $this->query( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ' . strlen( $prefix ) . ") = '$prefix'" );
		$tables = [ $this->journal() ];
		if ( $result instanceof \mysqli_result ) {
			foreach ( $result->fetch_all() as $row ) {
				$tables[] = \backupridge_esc_sql_identifier( (string) $row[0] );
			}
		}
		$this->query( 'SET @br_discard_fk = @@SESSION.foreign_key_checks, FOREIGN_KEY_CHECKS = 0' );
		try {
			$this->query( 'DROP TABLE IF EXISTS ' . implode( ', ', $tables ) );
		} finally {
			$this->query( 'SET FOREIGN_KEY_CHECKS = @br_discard_fk' );
		}
	}

	/**
	 * Read the current journal, in either phase.
	 *
	 * @param bool $published Read the renamed journal.
	 * @return array{position: int, tables: array<string, string|bool>, source_urls: array<string, string>|null}
	 * @throws \RuntimeException If the journal is missing.
	 */
	public function state( bool $published = false ): array {
		$table  = $this->journal( $published );
		$result = $this->query( "SELECT position, tables, source_urls FROM $table WHERE id = 1" );
		$row    = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
		if ( ! is_array( $row ) ) {
			throw new \RuntimeException( 'Database restore checkpoint is missing.' );
		}
		return [
			'position' => (int) $row['position'],
			'tables'   => (array) json_decode( (string) $row['tables'], true, 512, JSON_THROW_ON_ERROR ),
			'source_urls' => null === $row['source_urls'] ? null : (array) json_decode( (string) $row['source_urls'], true, 512, JSON_THROW_ON_ERROR ),
		];
	}

	/**
	 * Persist the original URLs before overlaying the destination options.
	 *
	 * @param array<string, string> $urls Source URLs by option name.
	 */
	public function remember_source_urls( array $urls ): void {
		$journal = $this->journal();
		$json    = $this->journal_json( $urls );
		$this->query( "UPDATE $journal SET source_urls = '$json' WHERE id = 1 AND source_urls IS NULL" );
	}

	/**
	 * Rewrite staged tables and commit each keyset cursor with its row writes.
	 *
	 * @param array<int, array{string, string}> $pairs Source and destination URLs.
	 * @param float                             $budget Seconds before yielding.
	 * @param int                               $changed Total committed changed rows.
	 * @param int                               $skipped Rows skipped due to unique-key collisions.
	 * @param array<string, mixed>              $skipped_details Capped skipped row identities, grouped by table.
	 * @throws \RuntimeException When MySQL rejects a replacement statement.
	 */
	public function replace_urls( array $pairs, float $budget, int &$changed = 0, int &$skipped = 0, array &$skipped_details = [] ): bool {
		$original_lock_wait = (int) $this->query( 'SELECT @@SESSION.lock_wait_timeout' )->fetch_row()[0];
		$this->query( 'SET SESSION lock_wait_timeout = 5' );
		try {
			return $this->replace_urls_with_lock_timeout( $pairs, $budget, $changed, $skipped, $skipped_details );
		} catch ( \RuntimeException $error ) {
			if ( 1205 === $error->getCode() ) {
				// A DDL from a killed request may still hold a metadata lock. Yield
				// instead of exhausting RestoreEngine's bounded database retries.
				return false;
			}
			throw $error;
		} finally {
			$this->query( "SET SESSION lock_wait_timeout = $original_lock_wait" );
		}
	}

	/**
	 * Execute URL replacement while the caller's metadata-lock timeout is bounded.
	 *
	 * @param array<int, array{string, string}> $pairs Source and destination URLs.
	 * @param float                             $budget Seconds before yielding.
	 * @param int                               $changed Total committed changed rows.
	 * @param int                               $skipped Rows skipped due to unique-key collisions.
	 * @param array<string, mixed>              $skipped_details Capped skipped row identities, grouped by table.
	 */
	private function replace_urls_with_lock_timeout( array $pairs, float $budget, int &$changed, int &$skipped, array &$skipped_details ): bool {
		global $wpdb;
		$names    = array_keys( $this->state()['tables'] );
		$journal  = $this->journal();
		$deadline = microtime( true ) + $budget;
		$map      = array_column( $pairs, 1, 0 );
		$identity = 'br_row_' . $this->id;
		$this->query( "INSERT IGNORE INTO $journal (id, position, tables) VALUES (2, 0, '{}')" );
		$row     = $this->query( "SELECT position, tables FROM $journal WHERE id = 2" )->fetch_row();
		$index   = (int) $row[0];
		$cursor  = json_decode( $row[1], true, 512, JSON_THROW_ON_ERROR );
		$changed = (int) ( $cursor['changed'] ?? 0 );
		$skipped = (int) ( $cursor['skipped'] ?? 0 );
		$skipped_details = (array) ( $cursor['skipped_details'] ?? [ 'by_table' => [], 'recorded' => 0 ] );
		while ( isset( $names[ $index ] ) ) {
			$name  = $names[ $index ];
			$table = $this->stage_name( $name );
			$core  = str_starts_with( $name, $wpdb->prefix ) ? substr( $name, strlen( $wpdb->prefix ) ) : $name;
			[ $columns, $key_name, $auto, $timestamps, $fields ] = $this->replacement_schema( $table, $core );
			$temporary = in_array( $identity, $fields, true );
			if ( $columns && empty( $cursor['done'] ) ) {
				if ( '' === $key_name && ! $temporary ) {
					// MySQL allows only one AUTO_INCREMENT per table. A pre-existing
					// nonunique auto column needs a separately numbered identity.
					$type = $auto ? 'BIGINT UNSIGNED NULL UNIQUE' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE';
					$this->alter_identity_column( $table, $identity, true, $type );
					$temporary = true;
				}
				if ( $temporary ) {
					$key_name = $identity;
				}
				$key = backupridge_esc_sql_identifier( $key_name );
				do {
					$this->query( 'START TRANSACTION' );
					try {
						if ( $temporary && $auto && $auto !== $identity && empty( $cursor['numbered'] ) ) {
							$cursor['numbered'] = $this->number_identity_page( $table, $key, $timestamps, $cursor, $deadline );
						} elseif ( empty( $cursor['scan_complete'] ) ) {
								$where = isset( $cursor['key'] ) ? "1=1 AND $key > " . $cursor['key'] : '1=1';
								$cursor['scan_complete'] = $this->replace_page( $table, $key_name, $columns, $timestamps, $core, $where, $map, $deadline, $cursor, $changed );
								$cursor['done'] = $cursor['scan_complete'] && empty( $cursor['blocked'] );
						} else {
							// Retry only rows that have never been written. Commit each retry
							// with its queue position so an overlapping URL cannot be applied twice.
							$offset = (int) ( $cursor['retry_offset'] ?? 0 );
							$blocked_id = $cursor['blocked'][ $offset ];
							$before = $changed;
							$retry_cursor = [];
							$this->replace_page( $table, $key_name, $columns, $timestamps, $core, "$key = $blocked_id", $map, $deadline, $retry_cursor, $changed );
							if ( ! empty( $retry_cursor['blocked'] ) ) {
								$cursor['retry_blocked'][] = $blocked_id;
							}
							$cursor['retry_progress'] = ! empty( $cursor['retry_progress'] ) || $changed > $before;
							$cursor['retry_offset'] = ++$offset;
							if ( count( $cursor['blocked'] ) === $offset ) {
								$remaining = $cursor['retry_blocked'] ?? [];
								if ( empty( $cursor['retry_progress'] ) || ! $remaining ) {
									foreach ( $remaining as $skipped_id ) {
										$this->record_skipped_url_identity( $skipped_details, $name, $temporary ? '' : $key_name, $skipped_id );
										++$skipped;
									}
									$cursor['done'] = true;
								}
								$cursor['blocked'] = ! empty( $cursor['done'] ) ? [] : $remaining;
								unset( $cursor['retry_offset'], $cursor['retry_blocked'], $cursor['retry_progress'] );
							}
						}
						$cursor['changed'] = $changed;
						$cursor['skipped'] = $skipped;
						$cursor['skipped_details'] = $skipped_details;
						$json              = $this->journal_json( $cursor );
						$this->query( "UPDATE $journal SET tables = '$json' WHERE id = 2" );
						$this->query( 'COMMIT' );
					} finally {
						$this->db->rollback();
					}
				} while ( empty( $cursor['done'] ) && microtime( true ) < $deadline );
				if ( empty( $cursor['done'] ) ) {
					return false;
				}
			}
			// The done checkpoint precedes DDL, which implicitly commits.
			if ( $temporary ) {
				$this->alter_identity_column( $table, $identity, false );
			}
			++$index;
			$cursor = [ 'changed' => $changed, 'skipped' => $skipped, 'skipped_details' => $skipped_details ];
			$json   = $this->journal_json( $cursor );
			$this->query( "UPDATE $journal SET position = $index, tables = '$json' WHERE id = 2" );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		return $index >= count( $names );
	}

	/**
	 * Add or remove the temporary row identity, tolerating an ALTER completed
	 * by MySQL after its PHP client was killed.
	 *
	 * @param string $table Quoted staging table.
	 * @param string $column Temporary identity column.
	 * @param bool   $add Whether to add or drop the column.
	 * @param string $definition Column definition when adding.
	 * @throws \RuntimeException When the ALTER failed for a reason other than already-completed DDL.
	 */
	private function alter_identity_column( string $table, string $column, bool $add, string $definition = '' ): void {
		$original_lock_wait = (int) $this->query( 'SELECT @@SESSION.lock_wait_timeout' )->fetch_row()[0];
		$this->query( 'SET SESSION lock_wait_timeout = 5' );
		try {
			$sql = $add
				? "ALTER TABLE $table ADD COLUMN `$column` $definition"
				: "ALTER TABLE $table DROP COLUMN `$column`";
			try {
				$this->query( $sql );
			} catch ( \RuntimeException $error ) {
				$expected_error = $add ? 1060 : 1091;
				if ( $expected_error !== $error->getCode() || $this->has_column( $table, $column ) !== $add ) {
					throw $error;
				}
			}
		} finally {
			$this->query( "SET SESSION lock_wait_timeout = $original_lock_wait" );
		}
	}

	/**
	 * Check whether a temporary identity column exists after an ALTER race.
	 *
	 * @param string $table Quoted staging table.
	 * @param string $column Column name.
	 */
	private function has_column( string $table, string $column ): bool {
		$table = str_replace( '`', '', $table );
		return 1 === $this->query( "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'" )->num_rows;
	}

	/**
	 * Number rows only when an existing nonunique AUTO_INCREMENT prevents
	 * MySQL from allocating the temporary identity. Its UNIQUE index covers
	 * the IS NULL lookup, including rows with identical original values.
	 *
	 * @param string               $table Quoted staging table.
	 * @param string               $key Quoted temporary identity.
	 * @param string[]             $timestamps Assignments preserving timestamps.
	 * @param array<string, mixed> $cursor Journal cursor.
	 * @param float                $deadline Time to yield.
	 * @throws \RuntimeException When a pending row cannot be numbered.
	 */
	private function number_identity_page( string $table, string $key, array $timestamps, array &$cursor, float $deadline ): bool {
		for ( $i = 0; $i < 200; ++$i ) {
			$next = (int) ( $cursor['allocated'] ?? 0 ) + 1;
			$set  = implode( ',', array_merge( [ "$key = $next" ], $timestamps ) );
			$this->query( "UPDATE $table SET $set WHERE $key IS NULL LIMIT 1" );
			if ( 0 === $this->db->affected_rows ) {
				if ( $this->query( "SELECT 1 FROM $table WHERE $key IS NULL LIMIT 1" )->num_rows ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
					throw new \RuntimeException( __( 'Could not assign a row identity for the staged URL replacement.', 'backupridge' ) );
				}
				return true;
			}
			$cursor['allocated'] = $next;
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		return false;
	}

	/**
	 * Select a bounded range by byte length before fetching its text. Admit one
	 * oversized row alone so it can still make progress. Only changed values
	 * are sent back to MySQL, using a single prepared UPDATE per page.
	 *
	 * @param string                $table Quoted staging table.
	 * @param string                $key_name Unique integer row identity.
	 * @param string[]              $columns Eligible text columns.
	 * @param string[]              $timestamps Assignments preserving timestamps.
	 * @param string                $core Unprefixed table name.
	 * @param string                $where Keyset predicate.
	 * @param array<string, string> $map URL pairs.
	 * @param float                 $deadline Time to yield.
	 * @param array<string, mixed>  $cursor Journal cursor.
	 * @param int                   $changed Changed row count.
	 * @return bool Whether the table has no more rows.
	 */
	private function replace_page( string $table, string $key_name, array $columns, array $timestamps, string $core, string $where, array $map, float $deadline, array &$cursor, int &$changed ): bool {
		$key    = backupridge_esc_sql_identifier( $key_name );
		$fields = array_map( 'backupridge_esc_sql_identifier', $columns );
		if ( 'options' === $core ) {
			$fields[] = 'option_name';
		}
		$lengths = array_map( static fn( $field ) => "COALESCE(OCTET_LENGTH($field),0)", $fields );
		// A prepared statement supports at most 65,535 bound values.
		$limit = min( 200, intdiv( 65535, count( $columns ) ) );
		$sizes = $this->query( "SELECT $key, " . implode( '+', $lengths ) . " FROM $table WHERE $where ORDER BY $key LIMIT $limit" )->fetch_all();
		if ( ! $sizes ) {
			return true;
		}
		$bytes = 0;
		$last  = null;
		foreach ( $sizes as [ $id, $size ] ) {
			$bytes += (int) $size;
			if ( null !== $last && $bytes > 1048576 ) {
				break;
			}
			$last = $id;
		}
		$select   = implode( ',', $fields );
		$rows     = $this->query( "SELECT $key,$select FROM $table WHERE $where AND $key <= $last ORDER BY $key", MYSQLI_USE_RESULT );
		$changes  = [];
		$ids      = [];
		$replacer = new SearchReplace();
		while ( $row = $rows->fetch_assoc() ) {
			$id = $row[ $key_name ];
			if ( 'options' !== $core || ! in_array( $row['option_name'], SearchReplace::EXCLUDED_OPTIONS, true ) ) {
				foreach ( $columns as $column ) {
					if ( null === $row[ $column ] ) {
						continue;
					}
					$value = $replacer->replace_mapped_value( $row[ $column ], $map );
					if ( $value !== $row[ $column ] ) {
						$changes[ $column ][ $id ] = $value;
						$ids[ $id ]                = true;
					}
				}
			}
			$cursor['key'] = $id;
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		$rows->free();
		unset( $row, $value );
		if ( $ids ) {
			$result   = $this->write_url_changes( $table, $key, $changes, array_keys( $ids ), $timestamps );
			$changed += $result['changed'];
			foreach ( $result['skipped_ids'] as $blocked_id ) {
				$cursor['blocked'][] = $blocked_id;
			}
		}
		return false;
	}

	/**
	 * Bind replacement bytes separately from the SQL and verify every identity
	 * changed before committing the cursor. IDs originate from integer columns.
	 *
	 * @param string                                   $table Quoted staging table.
	 * @param string                                   $key Quoted integer key.
	 * @param array<string, array<int|string, string>> $changes New values by column and ID.
	 * @param array<int, int|string>                   $ids Changed row IDs.
	 * @param string[]                                 $timestamps Assignments preserving timestamps.
	 * @throws \RuntimeException When the page cannot be written in full.
	 */
	private function write_url_changes( string $table, string $key, array $changes, array $ids, array $timestamps ): array {
		$set    = $timestamps;
		$params = [];
		foreach ( $changes as $column => $values ) {
			$field = backupridge_esc_sql_identifier( $column );
			$cases = [];
			foreach ( $values as $id => $value ) {
				$cases[]  = "WHEN $id THEN ?";
				$params[] = $value;
			}
			$set[] = "$field = CASE $key " . implode( ' ', $cases ) . " ELSE $field END";
		}
		$sql  = "UPDATE $table SET " . implode( ',', $set ) . " WHERE $key IN (" . implode( ',', $ids ) . ')';
		$stmt = $this->db->prepare( $sql );
		if ( ! $stmt || ! $stmt->bind_param( str_repeat( 's', count( $params ) ), ...$params ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
			throw new \RuntimeException( __( 'Could not write the staged URL replacements.', 'backupridge' ), $stmt ? $stmt->errno : $this->db->errno );
		}
		try {
			$executed = $stmt->execute();
		} catch ( \mysqli_sql_exception $error ) {
			if ( 1062 === $error->getCode() ) {
				$stmt->close();
				return $this->write_url_changes_individually( $table, $key, $changes, $ids, $timestamps );
			}
			$stmt->close();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
			throw new \RuntimeException( __( 'Could not write the staged URL replacements.', 'backupridge' ), $error->getCode() );
		}
		if ( ! $executed ) {
			$error_code = $stmt->errno;
			$stmt->close();
			if ( 1062 === $error_code ) {
				return $this->write_url_changes_individually( $table, $key, $changes, $ids, $timestamps );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
			throw new \RuntimeException( __( 'Could not write the staged URL replacements.', 'backupridge' ), $error_code );
		}
		if ( count( $ids ) !== $stmt->affected_rows ) {
			$stmt->close();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
			throw new \RuntimeException( __( 'The staged URL update did not change every selected row. The replacement checkpoint was rolled back.', 'backupridge' ) );
		}
		$stmt->close();
		return [ 'changed' => count( $ids ), 'skipped' => 0, 'skipped_ids' => [] ];
	}

	/**
	 * Fall back to per-row writes when one value in the page collides with a unique index.
	 *
	 * @param string                                   $table Quoted staging table.
	 * @param string                                   $key Quoted integer key.
	 * @param array<string, array<int|string, string>> $changes New values by column and ID.
	 * @param array<int, int|string>                   $ids Changed row IDs.
	 * @param string[]                                 $timestamps Assignments preserving timestamps.
	 * @return array{changed: int, skipped: int, skipped_ids: array<int, int|string>} Write totals and row identities still blocked.
	 * @throws \RuntimeException When a row update fails for a reason other than a unique-key collision.
	 */
	private function write_url_changes_individually( string $table, string $key, array $changes, array $ids, array $timestamps ): array {
		$changed = 0;
		$pending = $ids;
		do {
			$retry = [];
			$pass  = 0;
			foreach ( $pending as $id ) {
				$set    = $timestamps;
				$params = [];
				foreach ( $changes as $column => $values ) {
					if ( ! array_key_exists( $id, $values ) ) {
						continue;
					}
					$field    = backupridge_esc_sql_identifier( $column );
					$set[]    = "$field = ?";
					$params[] = $values[ $id ];
				}
				$params[] = (string) $id;
				$stmt     = $this->db->prepare( "UPDATE $table SET " . implode( ',', $set ) . " WHERE $key = ?" );
				if ( ! $stmt || ! $stmt->bind_param( str_repeat( 's', count( $params ) ), ...$params ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
					throw new \RuntimeException( __( 'Could not write the staged URL replacements.', 'backupridge' ), $stmt ? $stmt->errno : $this->db->errno );
				}
				try {
					$executed = $stmt->execute();
				} catch ( \mysqli_sql_exception $error ) {
					$stmt->close();
					if ( 1062 === $error->getCode() ) {
						$retry[] = $id;
						continue;
					}
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
					throw new \RuntimeException( __( 'Could not write the staged URL replacements.', 'backupridge' ), $error->getCode() );
				}
				if ( ! $executed && 1062 === $stmt->errno ) {
					$stmt->close();
					$retry[] = $id;
					continue;
				}
				if ( ! $executed || 1 !== $stmt->affected_rows ) {
					$error_code = $stmt->errno;
					$stmt->close();
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception message is logged, not rendered as output.
					throw new \RuntimeException( 'The staged URL update did not change exactly one selected row.', $error_code );
				}
				$stmt->close();
				++$changed;
				++$pass;
			}
			if ( 0 === $pass ) {
				break;
			}
			$pending = $retry;
		} while ( $pending );
		return [ 'changed' => $changed, 'skipped' => count( $pending ), 'skipped_ids' => $pending ];
	}

	/**
	 * Record a capped table/key identity for a row blocked by a unique index.
	 *
	 * @param array<string, mixed> $details Skipped identity details.
	 * @param string               $table Live table name.
	 * @param string               $key Row identity column.
	 * @param int|string           $id Row identity value.
	 */
	private function record_skipped_url_identity( array &$details, string $table, string $key, int|string $id ): void {
		$details['by_table'] ??= [];
		$details['recorded'] ??= 0;
		$details['by_table'][ $table ] ??= [ 'count' => 0, 'key' => $key, 'ids' => [], 'omitted' => 0 ];
		++$details['by_table'][ $table ]['count'];
		if ( '' === $key ) {
			return;
		}
		if ( (int) $details['recorded'] < self::MAX_LOGGED_URL_SKIP_IDENTITIES && count( $details['by_table'][ $table ]['ids'] ) < self::MAX_LOGGED_URL_SKIP_IDENTITIES_PER_TABLE ) {
			$details['by_table'][ $table ]['ids'][] = (string) $id;
			++$details['recorded'];
		} else {
			++$details['by_table'][ $table ]['omitted'];
		}
	}

	/**
	 * Discover the writable URL columns and a stable numeric key if available.
	 *
	 * @param string $table Quoted staging table.
	 * @param string $core Unprefixed table name.
	 * @return array{string[], string, string, string[], string[]} Columns, unique integer key, auto column, timestamp assignments and original fields.
	 */
	private function replacement_schema( string $table, string $core ): array {
		$schema     = $this->query( "SHOW FULL COLUMNS FROM $table" )->fetch_all( MYSQLI_ASSOC );
		$allowed    = [
			'options'  => [ 'option_value' ],
			'posts'    => [ 'post_content', 'post_excerpt', 'guid' ],
			'postmeta' => [ 'meta_value' ],
			'comments' => [ 'comment_content', 'comment_author_url' ],
			'termmeta' => [ 'meta_value' ],
			'links'    => [ 'link_url', 'link_image' ],
		];
		$integers   = [];
		$auto       = '';
		$columns    = [];
		$timestamps = [];
		foreach ( $schema as $field ) {
			$column = $field['Field'];
			$type   = strtolower( strtok( $field['Type'], '( ' ) );
			if ( false !== stripos( $field['Extra'], 'on update' ) ) {
				$quoted       = backupridge_esc_sql_identifier( $column );
				$timestamps[] = "$quoted = $quoted";
			}
			if ( false !== stripos( $field['Extra'], 'auto_increment' ) ) {
				$auto = $column;
			}
			if ( preg_match( '/(?:VIRTUAL|STORED) GENERATED/i', $field['Extra'] ) ) {
				continue;
			}
			if ( 'NO' === $field['Null'] && in_array( $type, [ 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' ], true ) ) {
				$integers[ $column ] = true;
			}
			if ( in_array( $type, SearchReplace::TEXT_COLUMN_TYPES, true )
				&& ( ! in_array( $core, SearchReplace::CORE_TABLES, true ) || in_array( $column, $allowed[ $core ] ?? [], true ) ) ) {
				$columns[] = $column;
			}
		}
		// SHOW COLUMNS alone cannot prove that a key has just one component.
		$indexes = [];
		foreach ( $this->query( "SHOW INDEX FROM $table WHERE Non_unique = 0" )->fetch_all( MYSQLI_ASSOC ) as $index ) {
			$indexes[ $index['Key_name'] ][] = $index['Column_name'];
		}
		$key = '';
		foreach ( $indexes as $name => $parts ) {
			if ( 1 === count( $parts ) && isset( $integers[ $parts[0] ] ) ) {
				$key = $parts[0];
				if ( 'PRIMARY' === $name || $auto === $key ) {
					break;
				}
			}
		}
		return [ $columns, $key, $auto, $timestamps, array_column( $schema, 'Field' ) ];
	}

	/**
	 * Keep the outcome with the tables through the atomic rename.
	 *
	 * @param array<string, mixed> $result URL provenance and whether the pass ran.
	 */
	public function record_url_result( array $result ): void {
		$table = $this->journal();
		$json  = $this->journal_json( $result );
		$this->query( "REPLACE INTO $table (id, position, tables, source_urls) VALUES (3, 0, '{}', '$json')" );
	}

	/**
	 * Read the result saved before publication.
	 *
	 * @return array<string, mixed>|null Null for journals published by older versions.
	 */
	public function published_url_result(): ?array {
		$table = $this->journal( true );
		$row   = $this->query( "SELECT source_urls FROM $table WHERE id = 3" )->fetch_row();
		return $row ? json_decode( $row[0], true, 512, JSON_THROW_ON_ERROR ) : null;
	}

	/**
	 * Publish the whole staged database and its journal in one MySQL operation.
	 *
	 * @param array<string, string|bool> $tables Destination tables.
	 */
	public function publish( array $tables ): void {
		$renames = [];
		$staged  = [];
		foreach ( $tables as $name => $engine ) {
			$live   = \backupridge_esc_sql_identifier( $name );
			$backup = $this->backup_name( $name );
			if ( $this->exists( $live ) ) {
				$renames[] = "$live TO $backup";
			}
			$stage = $this->stage_name( $name );
			// All row writes have committed. Nontransactional dump tables can
			// regain their original engine before they are made visible.
			if ( in_array( $engine, [ 'MyISAM', 'Aria' ], true ) && $engine !== $this->engine( $stage ) ) {
				$this->query( "ALTER TABLE $stage ENGINE=$engine" );
			}
			$staged[ trim( $stage, '`' ) ] = true;
			$renames[]                     = "$stage TO $live";
		}
		$this->check_foreign_key_cutover( $tables, $staged );
		$renames[] = $this->journal() . ' TO ' . $this->journal( true );
		$this->query( 'RENAME TABLE ' . implode( ', ', $renames ) );
	}

	/**
	 * Require the swap to include both sides of any affected foreign key.
	 *
	 * @param array<string, string|bool> $live   Live names.
	 * @param array<string, string|bool> $staged Staged names.
	 */
	private function check_foreign_key_cutover( array $live, array $staged ): void {
		$result = $this->query(
			'SELECT DISTINCT TABLE_NAME, TABLE_SCHEMA = DATABASE() AS local_table, REFERENCED_TABLE_NAME
			FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE()'
		);
		if ( ! $result instanceof \mysqli_result ) {
			$this->unsupported();
			return;
		}
		while ( $row = $result->fetch_assoc() ) {
			$table  = (string) $row['TABLE_NAME'];
			$parent = (string) $row['REFERENCED_TABLE_NAME'];
			$local  = (bool) $row['local_table'];
			if ( ( isset( $live[ $parent ] ) && ( ! $local || ! isset( $live[ $table ] ) ) ) ||
				( $local && isset( $staged[ $table ] ) && ! isset( $staged[ $parent ] ) ) ) {
				$this->unsupported();
			}
		}
	}

	/**
	 * Whether a prior request already published the staged tables.
	 *
	 * @return bool Published phase indicator.
	 */
	public function is_published(): bool {
		return $this->exists( $this->journal( true ) );
	}

	/**
	 * Remove pre-swap copies after completing the restore.
	 *
	 * @param array<string, string|bool> $tables Destination tables.
	 */
	public function clean_up( array $tables ): void {
		$backups = array_map( [ $this, 'backup_name' ], array_keys( $tables ) );
		if ( [] !== $backups ) {
			$this->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			try {
				$this->query( 'DROP TABLE IF EXISTS ' . implode( ', ', $backups ) );
			} finally {
				$this->query( 'SET FOREIGN_KEY_CHECKS = 1' );
			}
		}
		$this->query( 'DROP TABLE IF EXISTS ' . $this->journal( true ) );
	}

	/**
	 * Encode a journal field on the write connection. Invalid data must abort
	 * the transaction instead of silently storing an unreadable checkpoint.
	 *
	 * @param array<string, mixed> $value Journal data.
	 */
	private function journal_json( array $value ): string {
		return $this->db->real_escape_string( json_encode( $value, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Persist committed progress alongside the staged rows.
	 *
	 * @param int                        $offset Byte position.
	 * @param array<string, string|bool> $tables Destination tables.
	 */
	private function checkpoint( int $offset, array $tables ): void {
		$journal = $this->journal();
		$json    = $this->journal_json( $tables );
		$this->query( "UPDATE $journal SET position = $offset, tables = '$json' WHERE id = 1" );
	}

	/**
	 * Check a quoted table name against the current schema.
	 *
	 * @param string $table Quoted table.
	 * @return bool Table exists.
	 */
	private function exists( string $table ): bool {
		$name   = $this->db->real_escape_string( trim( $table, '`' ) );
		$result = $this->query( "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$name'" );
		return $result instanceof \mysqli_result && $result->num_rows > 0;
	}

	/**
	 * Execute on the same connection; reconnecting would lose the transaction.
	 *
	 * @param string $sql SQL statement.
	 * @param int    $mode MySQLi result buffering mode.
	 * @return \mysqli_result|bool Database result.
	 * @throws \RuntimeException If MySQL rejects the statement.
	 */
	private function query( string $sql, int $mode = MYSQLI_STORE_RESULT ): \mysqli_result|bool {
		try {
			$result = $this->db->query( $sql, $mode );
			if ( false !== $result ) {
				return $result;
			}
		} catch ( \mysqli_sql_exception $error ) {
			// The database error may quote a private value from the dump.
			unset( $error );
		}
		throw new \RuntimeException(
			sprintf(
				/* translators: %d: MySQL error number. */
				esc_html__( 'The database rejected a restore statement (MySQL error %d).', 'backupridge' ),
				(int) $this->db->errno
			),
			(int) $this->db->errno
		);
	}

	/**
	 * Fail before publishing any live changes for an unsupported dump.
	 *
	 * @throws \RuntimeException Always.
	 */
	private function unsupported(): void {
		throw new \RuntimeException( esc_html__( 'The database backup contains a statement that cannot be imported in resumable mode.', 'backupridge' ) );
	}

	/**
	 *
	 * @param string $suffix Table role.
	 * @return string Quoted table name.
	 */
	private function table( string $suffix ): string {
		return '`br_restore_' . $this->id . '_' . $suffix . '`';
	}

	/**
	 * Name the database journal.
	 *
	 * @param bool $published Whether to use the post-swap name.
	 * @return string Quoted journal table name.
	 */
	private function journal( bool $published = false ): string {
		return $this->table( $published ? 'published' : 'journal' );
	}

	/**
	 * Name a pre-swap table.
	 *
	 * @param string $name Live table name.
	 * @return string Quoted pre-swap table name.
	 */
	private function backup_name( string $name ): string {
		return $this->table( 'o_' . substr( hash( 'sha256', $name ), 0, 16 ) );
	}
}
