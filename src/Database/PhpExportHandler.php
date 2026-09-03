<?php
/**
 * PHP-native database export handler
 *
 * Streams SQL to file using chunked row export and resumption.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Database;

use BackupRidge\Progress\LogManager;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\ErrorHandler;
use BackupRidge\Utils\KillForensics;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streaming SQL export requires direct file I/O; WP_Filesystem not suitable.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * PHP export handler class
 */
class PhpExportHandler {

	/**
	 * Default maximum tuples per multi-row INSERT statement (#693).
	 *
	 * Mirrors RestoreEngine::INSERT_VALUES_BATCH_SIZE so restore executes
	 * exported statements as-is without re-splitting them.
	 *
	 * @var int
	 */
	private const INSERT_MAX_TUPLES = 25;

	/**
	 * Default maximum bytes per multi-row INSERT statement (#693).
	 *
	 * Mirrors RestoreEngine::INSERT_BATCH_MAX_BYTES (128 KiB) and stays far
	 * below common max_allowed_packet minimums so dumps remain importable by
	 * the plain mysql CLI on constrained hosts.
	 *
	 * @var int
	 */
	private const INSERT_STATEMENT_MAX_BYTES = 131072;

	/**
	 * Resumption manager
	 *
	 * @var ResumptionManager
	 */
	private $resumption;

	/**
	 * Rows per SELECT chunk
	 *
	 * @var int
	 */
	private $chunk_size;

	/**
	 * INSERT buffer size in KB
	 *
	 * @var int
	 */
	private $insert_buffer_kb;

	/**
	 * Database connection handle (when open).
	 *
	 * @var object|null
	 */
	private $connection;

	/**
	 * Output file handle
	 *
	 * @var resource|null
	 */
	private $file_handle;

	/**
	 * Directory holding the output file, for the disk-space reserve check (#1102).
	 *
	 * @var string
	 */
	private $output_dir = '';

	/**
	 * Optional connection factory for testing (returns a database connection object).
	 *
	 * @var callable|null
	 */
	private $connection_factory;

	/**
	 * Table prefix (e.g. wp_)
	 *
	 * @var string
	 */
	private $table_prefix;

	/**
	 * Optional string escaper for SQL values (for testing). When null, use connection->real_escape_string.
	 *
	 * @var callable|null
	 */
	private $string_escaper;

	/**
	 * Optional error handler for logging optional table failures (DB-F-005).
	 *
	 * @var ErrorHandler|null
	 */
	private $error_handler;

	/**
	 * Optional table names; export failure for these is logged as warning and job continues.
	 *
	 * @var array<int, string>
	 */
	private $optional_tables;

	/**
	 * Table names to exclude from export (case-insensitive match).
	 *
	 * @var array<int, string>
	 */
	private $table_exclusions;

	/**
	 * Optional log manager for routing optional-table failures to the
	 * user-visible job log (in addition to the debug-log via error_handler).
	 *
	 * @var LogManager|null
	 */
	private $log_manager;

	/**
	 * Constructor
	 *
	 * @param ResumptionManager  $resumption         Resumption manager.
	 * @param int                $chunk_size         Rows per chunk (default 10000).
	 * @param int                $insert_buffer_kb   INSERT buffer KB (default 50).
	 * @param callable|null      $connection_factory Optional. Callable returning a database connection object. When null, uses $wpdb->dbh.
	 * @param string             $table_prefix       Table prefix (default 'wp_').
	 * @param callable|null      $string_escaper     Optional. Callable( string ): string for escaping. When null, uses the connection.
	 * @param ErrorHandler|null  $error_handler      Optional. For logging optional table failures.
	 * @param array<int, string> $optional_tables    Optional. Table names that may fail without failing the job.
	 * @param array<int, string> $table_exclusions   Optional. Table names to exclude from export (case-insensitive).
	 * @param LogManager|null    $log_manager        Optional. When provided, optional-table failures are also written to the user-visible job log as WARNING.
	 */
	public function __construct(
		ResumptionManager $resumption,
		int $chunk_size = 10000,
		int $insert_buffer_kb = 50,
		?callable $connection_factory = null,
		string $table_prefix = 'wp_',
		?callable $string_escaper = null,
		?ErrorHandler $error_handler = null,
		array $optional_tables = [],
		array $table_exclusions = [],
		?LogManager $log_manager = null
	) {
		$this->resumption         = $resumption;
		$this->chunk_size         = $chunk_size;
		$this->insert_buffer_kb   = $insert_buffer_kb;
		$this->connection_factory = $connection_factory;
		$this->table_prefix       = $table_prefix;
		$this->string_escaper     = $string_escaper;
		$this->error_handler      = $error_handler;
		$this->optional_tables    = $optional_tables;
		$this->table_exclusions   = $table_exclusions;
		$this->log_manager        = $log_manager;
	}

	/**
	 * Get SQL header string (generator info, charset, timestamp, server version)
	 *
	 * @param string $host           DB host (for comment).
	 * @param string $server_version MySQL server version (e.g. from mysqli_get_server_info).
	 * @return string
	 */
	public function get_header_string( string $host = '', string $server_version = '' ): string {
		$lines   = [];
		$lines[] = '-- BackupRidge PHP Export';
		$lines[] = '-- Generator: BackupRidge';
		$lines[] = '-- Host: ' . $host;
		$lines[] = '-- Timestamp: ' . gmdate( 'Y-m-d H:i:s' );
		$lines[] = '-- Server version: ' . $server_version;
		$lines[] = '-- PHP version: ' . PHP_VERSION;
		$lines[] = '--';
		$lines[] = 'SET NAMES utf8mb4;';
		$lines[] = 'SET CHARACTER SET utf8mb4;';
		$lines[] = 'SET SQL_QUOTE_SHOW_CREATE = 1;';
		$lines[] = 'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";';
		$lines[] = 'SET time_zone = "+00:00";';
		$lines[] = '';
		return implode( "\n", $lines );
	}

	/**
	 * Get SQL footer string (restore session variables)
	 *
	 * @return string
	 */
	public function get_footer_string(): string {
		$lines   = [];
		$lines[] = '';
		$lines[] = '-- Restore session';
		$lines[] = 'SET SQL_MODE = @OLD_SQL_MODE;';
		$lines[] = 'SET time_zone = @OLD_TIME_ZONE;';
		return implode( "\n", $lines );
	}

	/**
	 * Build DROP TABLE statement
	 *
	 * @param string $table Table name (backtick-quoted).
	 * @return string
	 */
	public function build_drop_table_statement( string $table ): string {
		$escaped = \backupridge_esc_sql_identifier( $table );
		return "DROP TABLE IF EXISTS {$escaped};\n";
	}

	/**
	 * Format row values for INSERT statement.
	 *
	 * @param array<string, mixed> $row        Row data (column name => value).
	 * @param array<int, object>   $fields     Result fields (->name, ->type).
	 * @param object|null          $connection Database connection for real_escape_string (optional when string_escaper set).
	 * @return string Formatted values string.
	 */
	public function format_row_values( array $row, array $fields, mixed $connection ): string {
		$values = [];
		foreach ( $fields as $f ) {
			$name     = $f->name;
			$value    = array_key_exists( $name, $row ) ? $row[ $name ] : null;
			$type     = $f->type ?? \MYSQLI_TYPE_STRING;
			$values[] = $this->format_value( $value, $type, $connection );
		}
		return '(' . implode( ',', $values ) . ')';
	}

	/**
	 * Format a single value for SQL INSERT.
	 *
	 * @param mixed       $value      Value to format.
	 * @param int         $type       MySQL type constant.
	 * @param object|null $connection Database connection for real_escape_string (optional when string_escaper set).
	 * @return string Formatted value string.
	 */
	private function format_value( $value, int $type, mixed $connection ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( \MYSQLI_TYPE_NULL === $type ) {
			return 'NULL';
		}

		if ( \MYSQLI_TYPE_BLOB === $type || \MYSQLI_TYPE_LONG_BLOB === $type || \MYSQLI_TYPE_MEDIUM_BLOB === $type || \MYSQLI_TYPE_TINY_BLOB === $type ) {
			$hex = bin2hex( (string) $value );
			return '' === $hex ? "X''" : '0x' . $hex;
		}

		if ( \MYSQLI_TYPE_BIT === $type ) {
			return 'b\'' . preg_replace( '/[^01]/', '0', decbin( (int) $value ) ) . '\'';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return "'" . $this->escape_string( (string) $value, $connection ) . "'";
	}

	/**
	 * Escape string for SQL (uses injected escaper or connection).
	 *
	 * @param string      $str        Value to escape.
	 * @param object|null $connection Database connection (when no escaper).
	 * @return string Escaped string.
	 */
	private function escape_string( string $str, mixed $connection ): string {
		if ( null !== $this->string_escaper ) {
			return ( $this->string_escaper )( $str );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Test mocks may not be mysqli type.
		// phpstan:ignore-next-line -- Test mocks may not be mysqli type but have same interface.
		return $connection ? $connection->real_escape_string( $str ) : $str;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Method rethrows Throwable after optional-table handling; three tags are intentional.
	/**
	 * Export database to SQL file (with resumption support)
	 *
	 * @param string        $job_id      Job ID for checkpoints.
	 * @param string        $output_file Absolute path to output file.
	 * @param callable|null $abort_check Optional. Callable(): bool; when true, persist checkpoints and throw BackupAbortedException.
	 * @return string Path to output file on completion.
	 * @throws \RuntimeException When the output file cannot be opened.
	 * @throws BackupAbortedException When abort is requested via $abort_check.
	 * @throws \Throwable Rethrown when a non-optional table export fails.
	 */
	public function export( string $job_id, string $output_file, ?callable $abort_check = null ): string {
		$checkpoints = get_option( 'backupridge_checkpoints_' . $job_id, [] );

		// Idempotency guard: if a previous run already completed the export,
		// do not re-open the file and append a duplicate footer.
		if ( ! empty( $checkpoints['db_complete'] ) && \file_exists( $output_file ) ) {
			return $output_file;
		}

		$is_resume = ! empty( $checkpoints['db_started'] );

		$dir = dirname( $output_file );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		$this->output_dir = $dir;

		$this->file_handle = fopen( $output_file, $is_resume ? 'ab' : 'wb' );
		if ( false === $this->file_handle ) {
			throw new \RuntimeException( 'Could not open output file: ' . $output_file );
		}

		if ( ! $is_resume ) {
			$checkpoints['db_started'] = true;
			$this->open_connection();
			$server_version = $this->connection ? $this->connection->get_server_info() : '';
			$host           = $this->connection ? $this->connection->host_info : '';
			$this->write( $this->get_header_string( $host, $server_version ) );
		} else {
			$this->open_connection();
		}

		$tables        = $this->get_tables();
		$optional_list = apply_filters( 'backupridge_optional_tables', $this->optional_tables );
		$optional_list = is_array( $optional_list ) ? $optional_list : [];

		// Log table count (using backupridge_debug_log since we don't have LogManager access here).
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( \sprintf( 'BackupRidge [%s]: Exporting %d tables', $job_id, count( $tables ) ) );
		}

		foreach ( $tables as $table ) {
			$cp_key = 'db_table_' . $table;
			if ( ! empty( $checkpoints[ $cp_key ]['completed'] ) ) {
				continue;
			}
			if ( null !== $abort_check && $abort_check() ) {
				$this->save_and_abort( $job_id, $checkpoints );
			}
			if ( $this->resumption->should_resume() ) {
				$this->save_and_resume( $job_id, $checkpoints );
			}
			if ( $this->disk_reserve_exceeded() ) {
				$this->log_disk_reserve_stop( $job_id );
				$this->save_and_resume( $job_id, $checkpoints );
			}
			$offset      = (int) ( $checkpoints[ $cp_key ]['offset'] ?? 0 );
			$is_optional = in_array( $table, $optional_list, true );

			// Log table export start.
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( \sprintf( 'BackupRidge [%s]: Exporting table: %s%s', $job_id, $table, $offset > 0 ? \sprintf( ' (resuming from row %d)', $offset ) : '' ) );
			}

			try {
				$this->emit_table( $job_id, $table, $offset, $checkpoints, $abort_check );

				// Log table export complete.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge [%s]: Completed table: %s', $job_id, $table ) );
				}
			} catch ( \Throwable $e ) {
				if ( $is_optional && ( null !== $this->error_handler || null !== $this->log_manager ) ) {
					if ( null !== $this->error_handler ) {
						$this->error_handler->log( 'warning', 'Optional table export failed: ' . $table, $e );
					}
					if ( null !== $this->log_manager ) {
						// Surface to the user-visible job log so admins see why an
						// optional (e.g. third-party) table is missing from the dump.
						$this->log_manager->log(
							$job_id,
							LogManager::LEVEL_WARNING,
							sprintf( 'Optional table export skipped after error: %s (%s)', $table, $e->getMessage() )
						);
					}
					$checkpoints[ $cp_key ] = [ 'offset' => 0, 'completed' => true ];
					continue;
				}
				throw $e;
			}
		}

		$checkpoints['db_extras_complete'] = true;
		if ( null !== $abort_check && $abort_check() ) {
			$this->save_and_abort( $job_id, $checkpoints );
		}
		if ( $this->resumption->should_resume() ) {
			$this->save_and_resume( $job_id, $checkpoints );
		}
		if ( $this->disk_reserve_exceeded() ) {
			$this->log_disk_reserve_stop( $job_id );
			$this->save_and_resume( $job_id, $checkpoints );
		}
		$this->emit_views_triggers_events_routines();
		$this->write( $this->get_footer_string() );

		if ( ! fclose( $this->file_handle ) ) {
			$this->file_handle = null;
			throw new \RuntimeException( 'Failed to close SQL export file (buffered data may not have reached disk): ' . $output_file );
		}
		$this->file_handle = null;

		$this->assert_dump_complete( $output_file );

		$checkpoints['db_complete'] = true;
		OptionPersistence::persist_with_retry( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );

		$this->close_connection();
		return $output_file;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Sanity-check a finished dump before it is trusted.
	 *
	 * A short write anywhere upstream (disk full, quota hit) truncates the
	 * file mid-statement; a truncated dump never reaches {@see get_footer_string()},
	 * so checking for that string catches the failure with one seek+read,
	 * independent of whether every write site was correctly instrumented (#1097).
	 *
	 * @param string $output_file Absolute path to the completed SQL file.
	 * @return void
	 * @throws \RuntimeException When the file is missing, empty, or missing its footer.
	 */
	private function assert_dump_complete( string $output_file ): void {
		if ( ! file_exists( $output_file ) ) {
			throw new \RuntimeException( 'SQL export file is missing or empty after export: ' . $output_file );
		}
		$size = filesize( $output_file );
		if ( false === $size || 0 === $size ) {
			throw new \RuntimeException( 'SQL export file is missing or empty after export: ' . $output_file );
		}

		$footer   = $this->get_footer_string();
		$tail_len = strlen( $footer );
		$handle   = fopen( $output_file, 'rb' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'Could not reopen SQL export file to verify completion: ' . $output_file );
		}
		fseek( $handle, -1 * min( $tail_len, $size ), SEEK_END );
		$tail = fread( $handle, $tail_len );
		fclose( $handle );

		if ( false === $tail || $footer !== $tail ) {
			throw new \RuntimeException( 'SQL export file is missing its closing footer and is likely truncated (disk full?): ' . $output_file );
		}
	}

	/**
	 * Write to the export file handle, failing loudly on a short or failed write.
	 *
	 * Fwrite() can return fewer bytes than requested (or false) when the
	 * underlying volume is full or over quota; letting that pass silently is
	 * how a truncated dump gets reported as a successful backup (#1097).
	 *
	 * @param string $data Bytes to write.
	 * @return void
	 * @throws \RuntimeException When fwrite() fails or writes fewer bytes than given.
	 */
	private function write( string $data ): void {
		if ( '' === $data ) {
			return;
		}
		$written = fwrite( $this->file_handle, $data );
		if ( false === $written || $written < strlen( $data ) ) {
			throw new \RuntimeException(
				sprintf(
					'Short write to SQL export file (%s of %d bytes) -- disk may be full.',
					false === $written ? 'failed' : (string) $written,
					strlen( $data )
				)
			);
		}
	}

	/**
	 * Get list of table names (natural sort)
	 *
	 * @return array<int, string>
	 */
	private function get_tables(): array {
		if ( ! $this->connection ) {
			return [];
		}
		$result = $this->connection->query( 'SHOW TABLES' );
		if ( false === $result ) {
			return [];
		}
		$tables = [];
		while ( null !== ( $row = $result->fetch_array( \MYSQLI_NUM ) ) ) {
			$tables[] = $row[0];
		}
		$result->free();
		$exclusions_lower = array_map( 'strtolower', $this->table_exclusions );
		$exclusions_lower = array_flip( $exclusions_lower );
		$tables           = array_filter(
			$tables,
			function ( $table ) use ( $exclusions_lower ) {
				return ! isset( $exclusions_lower[ strtolower( (string) $table ) ] );
			}
		);
		natcasesort( $tables );
		return array_values( $tables );
	}

	/**
	 * Emit DROP + CREATE + data for one table
	 *
	 * Rows are batched into multi-row INSERT statements bounded by tuple count
	 * and bytes (#693), matching the restore-side execution limits. Statements
	 * never span SELECT chunks, so chunk-granular resume offsets stay valid.
	 *
	 * @param string        $job_id       Job ID.
	 * @param string        $table        Table name.
	 * @param int           $start_offset Row offset to start from.
	 * @param array         $checkpoints  Checkpoints (by reference).
	 * @param callable|null $abort_check  Optional. Callable(): bool for abort request.
	 * @return void
	 */
	private function emit_table( string $job_id, string $table, int $start_offset, array &$checkpoints, ?callable $abort_check = null ): void {
		$cp_key = 'db_table_' . $table;

		if ( 0 === $start_offset ) {
			$this->write( $this->build_drop_table_statement( $table ) );
			$create = $this->get_create_table( $table );
			if ( '' !== $create ) {
				$this->write( $create . ";\n" );
			}
		}

		$buffer       = '';
		$buffer_limit = $this->insert_buffer_kb * 1024;
		$offset       = $start_offset;
		$max_tuples   = $this->get_insert_max_tuples();
		$max_bytes    = $this->get_insert_statement_max_bytes();
		$connection   = $this->connection;
		if ( ! $connection ) {
			$checkpoints[ $cp_key ] = [ 'offset' => 0, 'completed' => true ];
			return;
		}

		while ( true ) {
			$query  = $this->build_select_query( $table, $offset );
			$query  = apply_filters( 'backupridge_db_export_query', $query, $table );
			$result = $connection->query( $query );
			if ( false === $result ) {
				break;
			}

			$fields      = $result->fetch_fields();
			$row_count   = 0;
			$prefix      = '';
			$stmt_tuples = [];
			$stmt_bytes  = 0;
			while ( null !== ( $row = $result->fetch_assoc() ) ) {
				if ( '' === $prefix ) {
					$table_esc = \backupridge_esc_sql_identifier( $table );
					$cols      = array_map(
						function ( $c ) {
							return \backupridge_esc_sql_identifier( $c );
						},
						array_keys( $row )
					);
					$cols_str  = implode( ',', $cols );
					$prefix    = "INSERT INTO {$table_esc} ({$cols_str}) VALUES ";
				}
				$tuple     = $this->format_row_values( $row, $fields, $connection );
				$tuple_len = strlen( $tuple );
				if ( [] !== $stmt_tuples && ( count( $stmt_tuples ) >= $max_tuples || ( $stmt_bytes + 1 + $tuple_len ) > $max_bytes ) ) {
					$buffer     .= $prefix . implode( ',', $stmt_tuples ) . ";\n";
					$stmt_tuples = [];
					if ( strlen( $buffer ) >= $buffer_limit ) {
						$this->write( $buffer );
						$buffer = '';
					}
				}
				if ( [] === $stmt_tuples ) {
					$stmt_bytes = strlen( $prefix ) + $tuple_len;
				} else {
					$stmt_bytes += 1 + $tuple_len;
				}
				$stmt_tuples[] = $tuple;
				++$row_count;
			}
			// Statements never span SELECT chunks so per-chunk resume offsets stay valid.
			if ( [] !== $stmt_tuples ) {
				$buffer .= $prefix . implode( ',', $stmt_tuples ) . ";\n";
			}
			$result->free();

			$this->resumption->record_activity();
			if ( null !== $abort_check && $abort_check() ) {
				$checkpoints[ $cp_key ] = [ 'offset' => $offset + $this->chunk_size, 'completed' => false ];
				$this->flush_buffer( $buffer );
				$this->save_and_abort( $job_id, $checkpoints );
			}
			if ( $this->resumption->should_resume() ) {
				$checkpoints[ $cp_key ] = [ 'offset' => $offset + $this->chunk_size, 'completed' => false ];
				$this->flush_buffer( $buffer );
				$this->save_and_resume( $job_id, $checkpoints );
			}
			if ( $this->disk_reserve_exceeded() ) {
				$checkpoints[ $cp_key ] = [ 'offset' => $offset + $this->chunk_size, 'completed' => false ];
				$this->flush_buffer( $buffer );
				$this->log_disk_reserve_stop( $job_id );
				$this->save_and_resume( $job_id, $checkpoints );
			}

			if ( $row_count < $this->chunk_size ) {
				break;
			}
			$offset += $this->chunk_size;
		}
		if ( '' !== $buffer ) {
			$this->write( $buffer );
		}
		$checkpoints[ $cp_key ] = [ 'offset' => 0, 'completed' => true ];
	}

	/**
	 * Write any buffered SQL to the output file and empty the buffer.
	 *
	 * Must run before a checkpoint that advances the row offset is persisted:
	 * the checkpoint marks the buffered rows as exported, so leaving them only
	 * in memory across a resume or abort would silently drop them from the dump.
	 *
	 * @param string $buffer Buffered SQL (by reference; emptied after write).
	 * @return void
	 */
	private function flush_buffer( string &$buffer ): void {
		if ( '' !== $buffer && $this->file_handle ) {
			$this->write( $buffer );
			$buffer = '';
		}
	}

	/**
	 * Maximum tuples per multi-row INSERT statement (#693).
	 *
	 * Clamped to the same range as the restore-side batch size so exported
	 * statements are executed as-is on restore without re-splitting.
	 *
	 * @return int
	 */
	private function get_insert_max_tuples(): int {
		$tuples = self::INSERT_MAX_TUPLES;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the maximum number of row tuples per exported INSERT statement.
			 *
			 * @param int $tuples Maximum tuples per statement. Default 25.
			 */
			$tuples = (int) apply_filters( 'backupridge_db_export_insert_max_tuples', $tuples );
		}
		return max( 1, min( 200, $tuples ) );
	}

	/**
	 * Maximum bytes per multi-row INSERT statement (#693).
	 *
	 * Clamped to the same range as the restore-side byte cap. A single row
	 * larger than the cap is still emitted as its own one-tuple statement.
	 *
	 * @return int
	 */
	private function get_insert_statement_max_bytes(): int {
		$bytes = self::INSERT_STATEMENT_MAX_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the maximum byte length of an exported INSERT statement.
			 *
			 * @param int $bytes Maximum statement bytes. Default 131072 (128 KiB).
			 */
			$bytes = (int) apply_filters( 'backupridge_db_export_insert_max_bytes', $bytes );
		}
		return max( 8192, min( 1048576, $bytes ) );
	}

	/**
	 * Build SELECT query for table (with wp_options exclusions when applicable)
	 *
	 * @param string $table  Table name.
	 * @param int    $offset Row offset.
	 * @return string
	 */
	private function build_select_query( string $table, int $offset ): string {
		$escaped = \backupridge_esc_sql_identifier( $table );
		$limit   = (int) $this->chunk_size;
		if ( $this->table_prefix . 'options' === $table ) {
			return "SELECT * FROM {$escaped} WHERE " . OptionsRowExclusion::build_sql_condition() . " LIMIT {$offset}, {$limit}";
		}
		return "SELECT * FROM {$escaped} LIMIT {$offset}, {$limit}";
	}

	/**
	 * Get SHOW CREATE TABLE result
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	private function get_create_table( string $table ): string {
		if ( ! $this->connection ) {
			return '';
		}
		$result = $this->connection->query( 'SHOW CREATE TABLE `' . $this->connection->real_escape_string( $table ) . '`' );
		if ( false === $result ) {
			return '';
		}
		$row = $result->fetch_array( \MYSQLI_NUM );
		$result->free();
		return $row[1] ?? '';
	}

	/**
	 * Emit views, triggers, events, routines
	 *
	 * @return void
	 */
	private function emit_views_triggers_events_routines(): void {
		if ( ! $this->connection ) {
			return;
		}
		$this->emit_views();
		$this->emit_triggers();
		$this->emit_events();
		$this->emit_routines();
	}

	/**
	 * Emit VIEW definitions (DEFINER rewritten to CURRENT_USER)
	 *
	 * @return void
	 */
	private function emit_views(): void {
		$result = $this->connection->query( "SHOW FULL TABLES WHERE Table_type = 'VIEW'" );
		if ( false === $result ) {
			return;
		}
		$views = [];
		while ( null !== ( $row = $result->fetch_array( \MYSQLI_NUM ) ) ) {
			$views[] = $row[0];
		}
		$result->free();

		foreach ( $views as $view ) {
			$create = $this->connection->query( 'SHOW CREATE VIEW `' . $this->connection->real_escape_string( $view ) . '`' );
			if ( false !== $create ) {
				$r = $create->fetch_array( \MYSQLI_NUM );
				$create->free();
				if ( $r && isset( $r[1] ) ) {
					$stmt = preg_replace( '/DEFINER\s*=\s*[^\s]+/i', 'DEFINER=CURRENT_USER', $r[1] );
					$this->write( $stmt . ";\n" );
				}
			}
		}
	}

	/**
	 * Emit TRIGGER definitions with DELIMITER blocks
	 *
	 * @return void
	 */
	private function emit_triggers(): void {
		$result = $this->connection->query( 'SHOW TRIGGERS' );
		if ( false === $result ) {
			return;
		}
		$triggers = [];
		while ( null !== ( $row = $result->fetch_assoc() ) ) {
			$trigger = $row['Trigger'] ?? '';
			if ( '' !== $trigger ) {
				$triggers[] = $trigger;
			}
		}
		$result->free();

		foreach ( $triggers as $trigger ) {
			$create = $this->connection->query( 'SHOW CREATE TRIGGER `' . $this->connection->real_escape_string( $trigger ) . '`' );
			if ( false !== $create ) {
				$r = $create->fetch_array( \MYSQLI_NUM );
				$create->free();
				if ( $r && isset( $r[2] ) ) {
					$this->write( "DELIMITER ;;\n" . $r[2] . ";;\nDELIMITER ;\n" );
				}
			}
		}
	}

	/**
	 * Emit EVENT definitions
	 *
	 * @return void
	 */
	private function emit_events(): void {
		$result = $this->connection->query( 'SHOW EVENTS' );
		if ( false === $result ) {
			return;
		}
		$events = [];
		while ( null !== ( $row = $result->fetch_assoc() ) ) {
			$name = $row['Name'] ?? '';
			if ( '' !== $name ) {
				$events[] = $name;
			}
		}
		$result->free();
		foreach ( $events as $name ) {
			$create = $this->connection->query( 'SHOW CREATE EVENT `' . $this->connection->real_escape_string( $name ) . '`' );
			if ( false !== $create ) {
				$r = $create->fetch_array( \MYSQLI_NUM );
				$create->free();
				if ( $r && isset( $r[3] ) ) {
					$this->write( $r[3] . ";\n" );
				}
			}
		}
	}

	/**
	 * Emit FUNCTION and PROCEDURE definitions
	 *
	 * @return void
	 */
	private function emit_routines(): void {
		$function_rows = [];
		$funcs         = $this->connection->query( 'SHOW FUNCTION STATUS' );
		if ( false !== $funcs ) {
			while ( null !== ( $row = $funcs->fetch_assoc() ) ) {
				$name = $row['Name'] ?? '';
				$db   = $row['Db'] ?? '';
				if ( '' !== $name ) {
					$function_rows[] = [
						'db'   => $db,
						'name' => $name,
					];
				}
			}
			$funcs->free();
		}
		foreach ( $function_rows as $routine ) {
			$this->emit_create_routine( 'FUNCTION', $routine['db'], $routine['name'] );
		}

		$procedure_rows = [];
		$procs          = $this->connection->query( 'SHOW PROCEDURE STATUS' );
		if ( false !== $procs ) {
			while ( null !== ( $row = $procs->fetch_assoc() ) ) {
				$name = $row['Name'] ?? '';
				$db   = $row['Db'] ?? '';
				if ( '' !== $name ) {
					$procedure_rows[] = [
						'db'   => $db,
						'name' => $name,
					];
				}
			}
			$procs->free();
		}
		foreach ( $procedure_rows as $routine ) {
			$this->emit_create_routine( 'PROCEDURE', $routine['db'], $routine['name'] );
		}
	}

	/**
	 * Emit one routine (FUNCTION or PROCEDURE)
	 *
	 * @param string $type FUNCTION or PROCEDURE.
	 * @param string $db   Database name.
	 * @param string $name Routine name.
	 * @return void
	 */
	private function emit_create_routine( string $type, string $db, string $name ): void {
		$create = $this->connection->query(
			"SHOW CREATE {$type} `" .
			$this->connection->real_escape_string( $db ) .
			'`.`' .
			$this->connection->real_escape_string( $name ) .
			'`'
		);
		if ( false === $create ) {
			return;
		}
		$r = $create->fetch_array( \MYSQLI_NUM );
		$create->free();
		if ( $r && isset( $r[2] ) ) {
			$this->write( "DELIMITER ;;\n" . $r[2] . ";;\nDELIMITER ;\n" );
		}
	}

	/**
	 * Save checkpoints and schedule resumption (then throw)
	 *
	 * @param string $job_id      Job ID.
	 * @param array  $checkpoints Checkpoint data.
	 * @return void
	 * @throws ResumptionRequiredException Always thrown to trigger resumption.
	 */
	private function save_and_resume( string $job_id, array $checkpoints ): void {
		if ( $this->file_handle ) {
			fflush( $this->file_handle );
		}
		// Kill-forensics breadcrumb (#1219): this is the db phase's hand-off checkpoint,
		// so it is also the last state the watchdog can classify a silent kill from if
		// the host never lets this slice reach schedule_resumption()'s own bookkeeping.
		$checkpoints = KillForensics::stamp(
			$checkpoints,
			$this->resumption->get_elapsed_seconds(),
			KillForensics::describe_db_activity( $checkpoints )
		);
		OptionPersistence::persist_with_retry( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );
		$this->resumption->schedule_resumption( $job_id );
	}

	/**
	 * Check the disk-space reserve (#1102) against the volume holding the output file.
	 *
	 */
	private function disk_reserve_exceeded(): bool {
		if ( '' === $this->output_dir ) {
			return false;
		}
		return $this->resumption->disk_reserve_exceeded( $this->output_dir );
	}

	/**
	 * Log a distinct outcome for a disk-space-reserve hand-off (#1102), so an
	 * operator reading the job log can tell it apart from a generic time-budget
	 * resumption or the disk-full condition in #1096.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function log_disk_reserve_stop( string $job_id ): void {
		$reserve_status = $this->resumption->get_last_disk_reserve_status();
		$free_bytes     = $reserve_status['free_bytes'] ?? null;
		$message        = sprintf(
			'Stopped SQL export to protect %s of reserved disk space (%s free); will resume once space is available.',
			size_format( (int) ( $reserve_status['reserve_bytes'] ?? 0 ), 1 ),
			null === $free_bytes ? 'unknown' : size_format( $free_bytes, 1 )
		);
		if ( null !== $this->log_manager ) {
			$this->log_manager->log( $job_id, LogManager::LEVEL_WARNING, $message );
		} elseif ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( 'BackupRidge [' . $job_id . ']: ' . $message );
		}
	}

	/**
	 * Persist checkpoints and throw BackupAbortedException (user requested stop).
	 *
	 * @param string $job_id     Job ID.
	 * @param array  $checkpoints Checkpoints to persist.
	 * @return void
	 * @throws BackupAbortedException Always.
	 */
	private function save_and_abort( string $job_id, array $checkpoints ): void {
		if ( $this->file_handle ) {
			fflush( $this->file_handle );
			fclose( $this->file_handle );
			$this->file_handle = null;
		}
		OptionPersistence::persist_with_retry( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );
		$this->close_connection();
		throw new BackupAbortedException( 'Backup aborted by user.' );
	}

	/**
	 * Open database connection via $wpdb->dbh or injected factory.
	 *
	 * @return void
	 */
	private function open_connection(): void {
		if ( null !== $this->connection ) {
			return;
		}
		if ( null !== $this->connection_factory ) {
			$this->connection = ( $this->connection_factory )();
			return;
		}
		global $wpdb;
		if ( ! isset( $wpdb->dbh ) || ! $wpdb->dbh ) {
			return;
		}
		$this->connection = $wpdb->dbh;
		$this->connection->query( 'SET @BACKUPRIDGE_SAVED_SQL_MODE = @@SESSION.sql_mode' );
		$this->connection->query( 'SET @BACKUPRIDGE_SAVED_TIME_ZONE = @@SESSION.time_zone' );
		$this->connection->query( 'SET SQL_QUOTE_SHOW_CREATE = 1' );
		$this->connection->query( 'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO"' );
		$this->connection->query( 'SET time_zone = "+00:00"' );
	}

	/**
	 * Release database connection and restore session state.
	 *
	 * @return void
	 */
	private function close_connection(): void {
		if ( ! $this->connection ) {
			return;
		}
		if ( null === $this->connection_factory ) {
			$this->connection->query( 'SET SQL_MODE = @BACKUPRIDGE_SAVED_SQL_MODE' );
			$this->connection->query( 'SET time_zone = @BACKUPRIDGE_SAVED_TIME_ZONE' );
		} else {
			$this->connection->close();
		}
		$this->connection = null;
	}

	/**
	 * Get current buffer size in KB (for tests)
	 *
	 * @return int
	 */
	public function get_insert_buffer_kb(): int {
		return $this->insert_buffer_kb;
	}

	/**
	 * Get chunk size (for tests)
	 *
	 * @return int
	 */
	public function get_chunk_size(): int {
		return $this->chunk_size;
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
