<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * Serialization-safe search/replace for site migrations.
 *
 * This is intentionally scoped to the high-value WordPress tables/columns where URLs
 * commonly appear, and processes rows in batches to work on large sites.
 *
 * @since 1.3.4
 */
class Migration {
	use Singleton;

	/**
	 * Run a migration search/replace.
	 *
	 * @param string $old_url Old site URL (no trailing slash preferred).
	 * @param string $new_url New site URL (no trailing slash preferred).
	 * @return array Summary.
	 */
	public function migrate_urls( $old_url, $new_url, $options = array() ) {
		global $wpdb;

		$old_url = rtrim( (string) $old_url, '/' );
		$new_url = rtrim( (string) $new_url, '/' );
		$deep_serialized = ! empty( $options['deep_serialized'] );

		if ( $old_url === '' || $new_url === '' || $old_url === $new_url ) {
			return array(
				'updated_rows' => 0,
				'updated_cells' => 0,
				'tables' => array(),
			);
		}

		// Tables/columns most likely to contain URLs and serialized data.
		$targets = array(
			$wpdb->options   => array( 'option_value' ),
			$wpdb->posts     => array( 'post_content', 'post_excerpt', 'guid' ),
			$wpdb->postmeta  => array( 'meta_value' ),
			$wpdb->usermeta  => array( 'meta_value' ),
			$wpdb->comments  => array( 'comment_content' ),
		);

		// Optional meta tables.
		$termmeta = $wpdb->termmeta ?? $wpdb->prefix . 'termmeta';
		if ( $this->table_exists( $termmeta ) ) {
			$targets[ $termmeta ] = array( 'meta_value' );
		}

		$commentmeta = $wpdb->commentmeta ?? $wpdb->prefix . 'commentmeta';
		if ( $this->table_exists( $commentmeta ) ) {
			$targets[ $commentmeta ] = array( 'meta_value' );
		}

		$updated_rows = 0;
		$updated_cells = 0;
		$tables_touched = array();

		foreach ( $targets as $table => $columns ) {
			$pk = $this->detect_primary_key( $table );
			if ( ! $pk ) {
				continue;
			}

			$result = $this->migrate_table_columns( $table, $pk, $columns, $old_url, $new_url, $deep_serialized );
			$updated_rows += $result['updated_rows'];
			$updated_cells += $result['updated_cells'];
			if ( $result['updated_rows'] > 0 ) {
				$tables_touched[] = $table;
			}
		}

		return array(
			'updated_rows' => $updated_rows,
			'updated_cells' => $updated_cells,
			'tables' => $tables_touched,
		);
	}

	private function migrate_table_columns( $table, $pk, $columns, $old_url, $new_url, $deep_serialized ) {
		global $wpdb;

		$batch = 500;
		$last_id = 0;
		$updated_rows = 0;
		$updated_cells = 0;

		// Process in primary-key order for stable batching.
		while ( true ) {
			$cols_sql = '`' . implode( '`,`', array_map( 'esc_sql', $columns ) ) . '`';

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT `{$pk}` AS id, {$cols_sql} FROM `{$table}` WHERE `{$pk}` > %d ORDER BY `{$pk}` ASC LIMIT %d",
					$last_id,
					$batch
				),
				ARRAY_A
			);

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];

				$updates = array();
				$changed_any = false;
				foreach ( $columns as $col ) {
					$val = $row[ $col ];
					if ( ! is_string( $val ) || $val === '' ) {
						continue;
					}

					// Quick check to avoid work.
					if ( strpos( $val, $old_url ) === false ) {
						continue;
					}

					$new_val = $this->recursive_replace_maybe_serialized( $val, $old_url, $new_url, $deep_serialized );
					if ( $new_val !== $val ) {
						$updates[ $col ] = $new_val;
						$updated_cells++;
						$changed_any = true;
					}
				}

				if ( $changed_any ) {
					$wpdb->update(
						$table,
						$updates,
						array( $pk => $last_id )
					);
					$updated_rows++;
				}
			}

			set_time_limit( 30 );
		}

		return array(
			'updated_rows' => $updated_rows,
			'updated_cells' => $updated_cells,
		);
	}

	/**
	 * Replace URLs in a string that may contain serialized data.
	 */
	private function recursive_replace_maybe_serialized( $data, $old_url, $new_url, $deep_serialized = false ) {
		// If it's serialized, unserialize and recurse.
		if ( is_string( $data ) && is_serialized( $data ) ) {
			// If deep mode is enabled OR the serialized payload is an object, never unserialize.
			// Object payloads often require plugin classes to be loaded; unserializing them can
			// produce __PHP_Incomplete_Class and fatals in real-world environments.
			$looks_like_object = ( strpos( $data, 'O:' ) === 0 || strpos( $data, 'C:' ) === 0 );
			if ( $deep_serialized || $looks_like_object ) {
				return $this->deep_replace_in_serialized( $data, $old_url, $new_url );
			}

			// Use allowed_classes=false to avoid autoloading and fatal errors from missing classes.
			// Many plugins (e.g. Elementor) store serialized objects; if the class isn't loaded yet,
			// PHP creates an __PHP_Incomplete_Class instance. We must not attempt to mutate it.
			$un = @unserialize( $data, array( 'allowed_classes' => false ) );
			if ( $un !== false || $data === 'b:0;' ) {
				// If the serialized payload is an object (or incomplete object), skip modifying it.
				// Mutating incomplete objects can trigger fatal errors like:
				// "The script tried to modify a property on an incomplete object..."
				if ( is_object( $un ) ) {
					return $data;
				}

				$replaced = $this->recursive_replace_maybe_serialized( $un, $old_url, $new_url, $deep_serialized );
				return serialize( $replaced );
			}
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$new_k = $k;
				if ( is_string( $k ) ) {
					$new_k = str_replace( $old_url, $new_url, $k );
				}
				$data[ $new_k ] = $this->recursive_replace_maybe_serialized( $v, $old_url, $new_url, $deep_serialized );
				if ( $new_k !== $k ) {
					unset( $data[ $k ] );
				}
			}
			return $data;
		}

		if ( is_object( $data ) ) {
			// Best-effort only: do not mutate objects because:
			// - Many objects are incomplete when classes aren't loaded
			// - Mutating objects is error-prone and can change semantics
			return $data;
		}

		if ( is_string( $data ) ) {
			// Replace both with/without trailing slash variants.
			$data = str_replace( $old_url, $new_url, $data );
			$data = str_replace( $old_url . '/', $new_url . '/', $data );
			return $data;
		}

		return $data;
	}

	/**
	 * Deep replace inside a serialized string by rewriting `s:N:"...";` segments.
	 *
	 * This updates byte lengths (N) correctly, so it works for serialized objects too,
	 * without needing class definitions to be loaded.
	 *
	 * @param string $serialized
	 * @param string $old_url
	 * @param string $new_url
	 * @return string
	 */
	private function deep_replace_in_serialized( $serialized, $old_url, $new_url ) {
		$old_url = (string) $old_url;
		$new_url = (string) $new_url;

		$len = strlen( $serialized );
		$i = 0;
		$out = '';

		while ( $i < $len ) {
			// Look for start of a serialized string token.
			if ( $serialized[ $i ] === 's' && ( $i + 1 < $len ) && $serialized[ $i + 1 ] === ':' ) {
				$j = $i + 2;
				// Parse length digits.
				$num = '';
				while ( $j < $len && ctype_digit( $serialized[ $j ] ) ) {
					$num .= $serialized[ $j ];
					$j++;
				}

				if ( $num === '' || $j >= $len || $serialized[ $j ] !== ':' ) {
					$out .= $serialized[ $i ];
					$i++;
					continue;
				}

				$strlen = (int) $num;
				$j++; // skip ':'

				if ( $j >= $len || $serialized[ $j ] !== '"' ) {
					$out .= $serialized[ $i ];
					$i++;
					continue;
				}
				$j++; // skip opening quote

				// Ensure we have enough bytes for string payload and closing '";'
				if ( $j + $strlen + 2 >= $len ) {
					return $serialized; // malformed; bail out safely
				}

				$payload = substr( $serialized, $j, $strlen );
				$after = substr( $serialized, $j + $strlen, 2 );
				if ( $after !== '";' ) {
					// Not a normal serialized string segment; bail out safely.
					return $serialized;
				}

				$new_payload = str_replace( $old_url, $new_url, $payload );
				$new_payload = str_replace( rtrim( $old_url, '/' ) . '/', rtrim( $new_url, '/' ) . '/', $new_payload );

				$new_strlen = strlen( $new_payload );
				$out .= 's:' . $new_strlen . ':"' . $new_payload . '";';

				$i = $j + $strlen + 2;
				continue;
			}

			$out .= $serialized[ $i ];
			$i++;
		}

		return $out;
	}

	private function table_exists( $table ) {
		global $wpdb;
		$like = $wpdb->esc_like( $table );
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
	}

	private function detect_primary_key( $table ) {
		global $wpdb;

		// Use DESCRIBE for broad compatibility (some environments/proxies reject SHOW KEYS variants).
		$columns = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A );
		if ( ! empty( $columns ) ) {
			foreach ( $columns as $col ) {
				if ( isset( $col['Key'], $col['Field'] ) && $col['Key'] === 'PRI' ) {
					return $col['Field'];
				}
			}
		}

		// Common fallbacks.
		foreach ( array( 'ID', 'option_id', 'meta_id', 'comment_ID' ) as $candidate ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $candidate ) );
			if ( $exists ) {
				return $candidate;
			}
		}

		return null;
	}
}

