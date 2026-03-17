<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * Database backup and restore operations
 *
 * @since 1.2.0
 */
class Database {
	use Singleton;

	/**
	 * Detect a table's single-column primary key if present.
	 *
	 * @param string $table
	 * @return string|null
	 */
	private function detect_primary_key( $table ) {
		global $wpdb;

		$row = $wpdb->get_row( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY' ORDER BY Seq_in_index ASC LIMIT 1", ARRAY_A );
		if ( $row && isset( $row['Column_name'] ) ) {
			return $row['Column_name'];
		}
		return null;
	}

	/**
	 * Escape a scalar value for inclusion in a SQL dump.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function dump_sql_value( $value ) {
		global $wpdb;

		if ( is_null( $value ) ) {
			return 'NULL';
		}

		$str = (string) $value;

		// Do not use esc_sql() here; it can inject placeholder-escape tokens for '%'.
		if ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) {
			$escaped = mysqli_real_escape_string( $wpdb->dbh, $str );
		} else {
			$escaped = addslashes( $str );
		}

		return "'" . $escaped . "'";
	}

	/**
	 * Backup database using mysqldump
	 *
	 * @param string $temp_dir Temporary directory path
	 * @return string|\WP_Error Path to SQL file or error
	 */
	public function backup_database( $temp_dir ) {
		// Backwards-compatible wrapper: run resumable export in one go.
		$state = array();
		while ( true ) {
			$res = $this->backup_database_chunk( $temp_dir, $state );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$state = $res['state'];
			if ( ! empty( $res['complete'] ) ) {
				return $temp_dir . 'database.sql';
			}
		}
	}

	/**
	 * Resumable database backup.
	 *
	 * Processes a bounded amount of work per call and returns updated state.
	 *
	 * @param string $temp_dir
	 * @param array  $state
	 * @param int    $max_rows_per_call
	 * @return array|\WP_Error
	 */
	public function backup_database_chunk( $temp_dir, $state = array(), $max_rows_per_call = 5000 ) {
		global $wpdb;

		$temp_dir = rtrim( (string) $temp_dir, '/' ) . '/';
		$sql_file = $temp_dir . 'database.sql';

		if ( ! isset( $state['db'] ) || ! is_array( $state['db'] ) ) {
			$tables = $wpdb->get_col( 'SHOW TABLES' );
			if ( empty( $tables ) ) {
				return new \WP_Error( 'no_tables', 'No tables found in database.' );
			}

			$state['db'] = array(
				'initialized' => false,
				'tables' => array_values( $tables ),
				'table_index' => 0,
				'table_started' => false,
				'pk' => null,
				'last_pk' => null,
				'offset' => 0,
				'column_names' => array(),
				'rows_written' => 0,
				'processed_tables' => 0,
			);
		}

		$dbs = &$state['db'];

		$fp = fopen( $sql_file, $dbs['initialized'] ? 'a' : 'w' );
		if ( ! $fp ) {
			return new \WP_Error( 'file_create_failed', 'Could not create SQL file.' );
		}

		if ( ! $dbs['initialized'] ) {
			fwrite( $fp, "-- WordPress Database Backup\n" );
			fwrite( $fp, "-- Generated: " . date( 'Y-m-d H:i:s' ) . "\n" );
			fwrite( $fp, "-- Database: " . DB_NAME . "\n" );
			fwrite( $fp, "-- \n\n" );
			fwrite( $fp, "SET FOREIGN_KEY_CHECKS = 0;\n\n" );
			$dbs['initialized'] = true;
		}

		$rows_budget = max( 100, (int) $max_rows_per_call );
		$chunk_size = 500;

		while ( $rows_budget > 0 ) {
			if ( $dbs['table_index'] >= count( $dbs['tables'] ) ) {
				// Finish file.
				fwrite( $fp, "\nSET FOREIGN_KEY_CHECKS = 1;\n" );
				fclose( $fp );

				return array(
					'complete' => true,
					'state' => $state,
				);
			}

			$table = $dbs['tables'][ $dbs['table_index'] ];

			if ( ! $dbs['table_started'] ) {
				$create_table = $wpdb->get_var( 'SHOW CREATE TABLE ' . $table, 1 );
				if ( $create_table ) {
					fwrite( $fp, "DROP TABLE IF EXISTS `{$table}`;\n\n" );
					fwrite( $fp, $create_table . ";\n\n" );
				}

				$dbs['column_names'] = $wpdb->get_col( "DESCRIBE `$table`", 0 );
				$dbs['pk'] = $this->detect_primary_key( $table );
				$dbs['last_pk'] = null;
				$dbs['offset'] = 0;
				$dbs['table_started'] = true;
			}

			if ( empty( $dbs['column_names'] ) ) {
				fwrite( $fp, "\n" );
				$dbs['table_started'] = false;
				$dbs['table_index']++;
				$dbs['processed_tables']++;
				continue;
			}

			$cols_sql = '`' . implode( '`,`', array_map( 'esc_sql', $dbs['column_names'] ) ) . '`';
			$limit = min( $chunk_size, $rows_budget );

			if ( $dbs['pk'] ) {
				if ( null === $dbs['last_pk'] ) {
					$rows = $wpdb->get_results( "SELECT * FROM `$table` ORDER BY `{$dbs['pk']}` ASC LIMIT {$limit}", ARRAY_A );
				} else {
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT * FROM `$table` WHERE `{$dbs['pk']}` > %s ORDER BY `{$dbs['pk']}` ASC LIMIT %d",
							$dbs['last_pk'],
							$limit
						),
						ARRAY_A
					);
				}
			} else {
				$rows = $wpdb->get_results(
					$wpdb->prepare( "SELECT * FROM `$table` LIMIT %d OFFSET %d", $limit, $dbs['offset'] ),
					ARRAY_A
				);
				$dbs['offset'] += $limit;
			}

			if ( empty( $rows ) ) {
				fwrite( $fp, "\n" );
				$dbs['table_started'] = false;
				$dbs['table_index']++;
				$dbs['processed_tables']++;
				continue;
			}

			$values_sql = array();
			foreach ( $rows as $row ) {
				$vals = array();
				foreach ( $dbs['column_names'] as $col ) {
					$vals[] = $this->dump_sql_value( $row[ $col ] ?? null );
				}
				$values_sql[] = '(' . implode( ', ', $vals ) . ')';

				if ( $dbs['pk'] ) {
					$dbs['last_pk'] = $row[ $dbs['pk'] ];
				}
			}

			fwrite( $fp, "INSERT INTO `$table` ({$cols_sql}) VALUES\n" . implode( ",\n", $values_sql ) . ";\n" );

			$wrote = count( $rows );
			$dbs['rows_written'] += $wrote;
			$rows_budget -= $wrote;

			set_time_limit( 30 );
		}

		fclose( $fp );

		return array(
			'complete' => false,
			'state' => $state,
		);
	}

	/**
	 * Restore database from SQL file
	 *
	 * @param string $sql_file Path to SQL file
	 * @param array $package_data Package data from backup
	 * @return true|\WP_Error True on success or error
	 */
	public function restore_database( $sql_file, $package_data = array() ) {
		global $wpdb;

		if ( ! file_exists( $sql_file ) ) {
			return new \WP_Error( 'sql_not_found', 'SQL file not found: ' . $sql_file );
		}

		// Disable foreign key checks for restore
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0;' );

		$state = array();
		while ( true ) {
			$res = $this->restore_database_chunk( $sql_file, $state, 500 );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$state = $res['state'];
			if ( ! empty( $res['complete'] ) ) {
				break;
			}
		}

		// Re-enable foreign key checks
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1;' );

		error_log( "SWBR: Database restore completed. Executed: {$executed_count}, Errors: {$error_count}" );

		return true;
	}

	/**
	 * Resumable database restore.
	 *
	 * @param string $sql_file
	 * @param array  $state
	 * @param int    $max_statements_per_call
	 * @return array|\WP_Error
	 */
	public function restore_database_chunk( $sql_file, $state = array(), $max_statements_per_call = 200 ) {
		global $wpdb;

		if ( ! isset( $state['import'] ) || ! is_array( $state['import'] ) ) {
			$state['import'] = array(
				'offset' => 0,
				'buffer' => '',
				'in_single' => false,
				'in_double' => false,
				'in_backtick' => false,
				'executed' => 0,
				'errors' => 0,
				'started' => false,
			);
		}

		$im = &$state['import'];

		$fh = fopen( $sql_file, 'rb' );
		if ( ! $fh ) {
			return new \WP_Error( 'sql_read_failed', 'Failed to open SQL file for restore.' );
		}

		if ( $im['offset'] > 0 ) {
			fseek( $fh, (int) $im['offset'] );
		}

		if ( ! $im['started'] ) {
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0;' );
			$im['started'] = true;
		}

		$statements_budget = max( 50, (int) $max_statements_per_call );

		while ( $statements_budget > 0 && ( $line = fgets( $fh ) ) !== false ) {
			$im['offset'] = ftell( $fh );

			$trim = ltrim( $line );
			if ( $im['buffer'] === '' ) {
				if ( $trim === '' || $trim === "\n" || $trim === "\r\n" ) {
					continue;
				}
				if ( str_starts_with( $trim, '--' ) ) {
					continue;
				}
			}

			$len = strlen( $line );
			for ( $i = 0; $i < $len; $i++ ) {
				$ch = $line[ $i ];
				$prev = $i > 0 ? $line[ $i - 1 ] : '';

				if ( $ch === "'" && ! $im['in_double'] && ! $im['in_backtick'] && $prev !== '\\' ) {
					$im['in_single'] = ! $im['in_single'];
				} elseif ( $ch === '"' && ! $im['in_single'] && ! $im['in_backtick'] && $prev !== '\\' ) {
					$im['in_double'] = ! $im['in_double'];
				} elseif ( $ch === '`' && ! $im['in_single'] && ! $im['in_double'] && $prev !== '\\' ) {
					$im['in_backtick'] = ! $im['in_backtick'];
				}

				if ( $ch === ';' && ! $im['in_single'] && ! $im['in_double'] && ! $im['in_backtick'] ) {
					$im['buffer'] .= substr( $line, 0, $i + 1 );
					$query = trim( $im['buffer'] );
					$im['buffer'] = '';

					$query = rtrim( $query, ";\r\n\t " );
					if ( $query !== '' ) {
						if ( stripos( $query, 'DROP TABLE' ) !== false ) {
							@$wpdb->query( $query );
						} else {
							$r = $wpdb->query( $query );
							if ( $r === false ) {
								$im['errors']++;
								if ( stripos( $query, 'CREATE TABLE' ) !== false ) {
									error_log( 'SWBR Restore: CREATE TABLE failed - ' . substr( $query, 0, 200 ) );
								}
							}
						}
						$im['executed']++;
						$statements_budget--;
					}

					// continue after semicolon with remainder
					$line = substr( $line, $i + 1 );
					$len = strlen( $line );
					$i = -1;
					continue;
				}
			}

			$im['buffer'] .= $line;

			if ( $im['executed'] % 100 === 0 ) {
				set_time_limit( 30 );
			}
		}

		$eof = feof( $fh );
		fclose( $fh );

		if ( $eof ) {
			// Flush trailing buffer without semicolon (best-effort).
			$query = trim( rtrim( $im['buffer'], ";\r\n\t " ) );
			if ( $query !== '' ) {
				$r = $wpdb->query( $query );
				if ( $r === false ) {
					$im['errors']++;
				}
				$im['executed']++;
			}
			$im['buffer'] = '';

			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1;' );

			return array(
				'complete' => true,
				'state' => $state,
			);
		}

		return array(
			'complete' => false,
			'state' => $state,
		);
	}

	/**
	 * Stream SQL file into individual statements.
	 *
	 * This avoids loading the entire dump into memory, which is critical for large sites.
	 * It's not a full SQL parser, but is sufficient for typical WordPress dumps containing
	 * DROP/CREATE/INSERT statements.
	 *
	 * @param string $sql_file Path to SQL file.
	 * @return \Generator Yields SQL statements as strings.
	 */
	private function stream_sql_statements( $sql_file ) {
		$fh = fopen( $sql_file, 'rb' );
		if ( ! $fh ) {
			// Generator can't return WP_Error cleanly; throw and catch at call site if needed.
			throw new \RuntimeException( 'Failed to open SQL file for streaming: ' . $sql_file );
		}

		$buffer = '';
		$in_single = false;
		$in_double = false;
		$in_backtick = false;

		while ( ( $line = fgets( $fh ) ) !== false ) {
			$trim = ltrim( $line );

			// Skip full-line comments outside of statements.
			if ( $buffer === '' ) {
				if ( $trim === '' || $trim === "\n" || $trim === "\r\n" ) {
					continue;
				}
				if ( str_starts_with( $trim, '--' ) ) {
					continue;
				}
				if ( str_starts_with( $trim, '/*' ) ) {
					// Skip simple block comments that appear alone on a line.
					// (Keeps this importer fast without being a full SQL parser.)
					if ( str_contains( $trim, '*/' ) ) {
						continue;
					}
				}
			}

			$len = strlen( $line );
			for ( $i = 0; $i < $len; $i++ ) {
				$ch = $line[ $i ];
				$prev = $i > 0 ? $line[ $i - 1 ] : '';

				if ( $ch === "'" && ! $in_double && ! $in_backtick && $prev !== '\\' ) {
					$in_single = ! $in_single;
				} elseif ( $ch === '"' && ! $in_single && ! $in_backtick && $prev !== '\\' ) {
					$in_double = ! $in_double;
				} elseif ( $ch === '`' && ! $in_single && ! $in_double && $prev !== '\\' ) {
					$in_backtick = ! $in_backtick;
				}

				if ( $ch === ';' && ! $in_single && ! $in_double && ! $in_backtick ) {
					$buffer .= substr( $line, 0, $i + 1 );
					$statement = trim( $buffer );
					$buffer = '';

					// Yield statement without trailing semicolon.
					$statement = rtrim( $statement, ";\r\n\t " );
					if ( $statement !== '' ) {
						yield $statement;
					}

					// Continue after semicolon: keep the remainder of the line in buffer.
					$line = substr( $line, $i + 1 );
					$len = strlen( $line );
					$i = -1;
					continue;
				}
			}

			$buffer .= $line;
		}

		fclose( $fh );

		$statement = trim( $buffer );
		$statement = rtrim( $statement, ";\r\n\t " );
		if ( $statement !== '' ) {
			yield $statement;
		}
	}

	/**
	 * Replace URLs in content (for site migration)
	 *
	 * @param string $content Content to replace URLs in
	 * @param string $old_url Old URL
	 * @param string $new_url New URL
	 * @return string Content with replaced URLs
	 */
	private function replace_urls( $content, $old_url, $new_url ) {
		// Simple URL replacement (for serialized data, use proper search-replace)
		$content = str_replace( $old_url, $new_url, $content );
		return $content;
	}
}
