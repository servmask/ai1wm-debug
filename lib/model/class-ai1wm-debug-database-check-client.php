<?php
/**
 * Copyright (C) 2014-2026 ServMask Inc.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * ███████╗███████╗██████╗ ██╗   ██╗███╗   ███╗ █████╗ ███████╗██╗  ██╗
 * ██╔════╝██╔════╝██╔══██╗██║   ██║████╗ ████║██╔══██╗██╔════╝██║ ██╔╝
 * ███████╗█████╗  ██████╔╝██║   ██║██╔████╔██║███████║███████╗█████╔╝
 * ╚════██║██╔══╝  ██╔══██╗╚██╗ ██╔╝██║╚██╔╝██║██╔══██║╚════██║██╔═██╗
 * ███████║███████╗██║  ██║ ╚████╔╝ ██║ ╚═╝ ██║██║  ██║███████║██║  ██╗
 * ╚══════╝╚══════╝╚═╝  ╚═╝  ╚═══╝  ╚═╝     ╚═╝╚═╝  ╚═╝╚══════╝╚═╝  ╚═╝
 */

/**
 * Database export configuration adapted from Ai1wm_Export_Database.
 * Both checks use the installed exporter to format SQL values.
 */
class Ai1wm_Debug_Database_Check_Client extends Ai1wm_Database_Mysqli {

	private $driver;
	private $fold_names;
	private $site_prefix;
	private $foreign_prefixes   = array();
	private $options_configured = false;
	private $last_row;
	private $key_order;
	private $observing = false;
	private $position;
	private $prepared;
	private $current;
	private $values = array();

	/**
	 * Create an isolated client for the installed database driver
	 *
	 * @return Ai1wm_Debug_Database_Check_Client
	 */
	public static function create() {
		global $wpdb;

		if ( 'wpdb' !== get_class( $wpdb ) || ! ( $wpdb->dbh instanceof mysqli ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->base_prefix ) ||
			$wpdb->base_prefix !== $wpdb->prefix || false !== strpos( $wpdb->dbname, '`' ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Use a single site with a WordPress prefix and the standard MySQL or MariaDB connection.' );
		}
		$native = Ai1wm_Database_Utility::get_client();
		$driver = get_class( $native );
		if ( $native === Ai1wm_Database_Utility::get_client() || ! in_array( $driver, array( 'Ai1wm_Database_Mariadb', 'Ai1wm_Database_Mysqli' ), true ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A custom database exporter is active. This check requires the standard MySQL or MariaDB exporter.' );
		}

		// Both native drivers use the same MySQLi export methods. The MariaDB override is import-only.
		$client              = new self( $wpdb );
		$client->driver      = $driver;
		$client->fold_names  = (bool) $client->get_lower_case_table_names();
		$client->site_prefix = $client->table_name( ai1wm_table_prefix() );
		return $client;
	}

	/**
	 * Check that the exporter can quote a table or column name
	 *
	 * @param  string $name
	 * @return boolean
	 */
	public static function valid_identifier( $name ) {
		return ( is_string( $name ) || is_int( $name ) ) && '' !== $name && false === strpos( $name, '`' ) &&
			! preg_match( '/[\x00-\x1f\x7f]/', $name ) && 1 === preg_match( '//u', $name );
	}

	/**
	 * Quote a validated database identifier
	 *
	 * @param  string $name
	 * @return string
	 */
	public static function identifier( $name ) {
		// PHP turns a numeric column name into an integer when used as an array key.
		if ( ! self::valid_identifier( $name ) ) {
			throw new Ai1wm_Debug_Database_Check_Table_Exception( 'A table or key name is incompatible with the installed exporter.' );
		}
		return '`' . $name . '`';
	}

	/**
	 * Get the existing WordPress database connection
	 *
	 * @return mysqli
	 */
	public function connection() {
		return $this->wpdb->dbh;
	}

	/**
	 * Enable the SQL mode used during export and return the previous mode
	 *
	 * @return string
	 */
	public function use_export_mode() {
		$result = $this->read( 'SELECT @@SESSION.sql_mode AS current_mode' );
		$mode   = $result[0]['current_mode'];
		$this->query( "SET SESSION sql_mode = ''" );
		return $mode;
	}

	/**
	 * Restore the SQL mode on the original connection
	 *
	 * @param  string $mode
	 */
	public function restore_mode( $mode ) {
		try {
			@mysqli_query( $this->connection(), "SET SESSION sql_mode = '" . $this->escape( $mode ) . "'" );
		} catch ( Throwable $error ) {
			// This connection is no longer usable. Never reconnect to retry a transaction.
		}
	}

	/**
	 * Allow export reads but never attempt a table repair during a check
	 *
	 * @param  string $input
	 * @param  int $mode
	 * @return mysqli_result|bool
	 */
	public function query( $input, $mode = MYSQLI_STORE_RESULT ) {
		if ( "SET SESSION sql_mode = ''" !== $input && ! preg_match( '/^(?:SELECT|SHOW) /i', $input ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The check stopped before an unexpected database operation.' );
		}
		// The exporter's late lookup orders its inner page only. The continuation
		// key must also be the last row of the outer result.
		if ( $this->observing && $this->key_order ) {
			$suffix = ') AS t2 USING (' . $this->key_order . ')';
			if ( substr( $input, -strlen( $suffix ) ) === $suffix ) {
				$input .= ' ORDER BY ' . $this->key_order;
			}
		}
		try {
			$result = @mysqli_query( $this->connection(), $input, $mode );
		} catch ( Throwable $error ) {
			$result = false;
		}
		if ( false === $result ) {
			// A table-level read error need not stop checks on independent tables.
			$errno = mysqli_errno( $this->connection() );
			if ( in_array( $errno, array( 1016, 1030, 1034, 1035, 1054, 1109, 1142, 1143, 1146, 1194, 1195, 1286, 1347, 1356, 1449, 1812, 1932 ), true ) ) {
				throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Table could not be read. Check permissions and table integrity. Database error ' . $errno . '.' );
			}
			throw new Ai1wm_Debug_Database_Check_Exception( 'The database could not read the export data. Check database permissions, table integrity and read limits.' );
		}
		return $result;
	}

	/**
	 * Read a metadata or row query and release the result
	 *
	 * @param  string $query
	 * @return array
	 */
	public function read( $query ) {
		$result = $this->query( $query );
		$rows   = array();
		while ( $row = mysqli_fetch_assoc( $result ) ) {
			$rows[] = $row;
		}
		mysqli_free_result( $result );
		return $rows;
	}

	/**
	 * Match the server's table name rules without changing identifiers in SQL.
	 *
	 * @param  string $name
	 * @return string
	 */
	public function table_name( $name ) {
		return $this->fold_names ? strtolower( $name ) : $name;
	}

	/**
	 * The export prefix can include another WordPress install on a shared database.
	 * Only this site's own tables are candidates for removal.
	 *
	 * @param  string $table
	 * @return boolean
	 */
	public function is_site_table( $table ) {
		$table = $this->table_name( $table );
		if ( 0 !== strpos( $table, $this->site_prefix ) ) {
			return false;
		}
		foreach ( $this->foreign_prefixes as $prefix ) {
			if ( 0 === strpos( $table, $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * List base tables before views, as the exporter does. Keep unsupported names
	 * out of the exporter's SQL and report them separately.
	 *
	 * @param  boolean $include_extra
	 * @return array
	 */
	public function catalog( $include_extra ) {
		$site                   = $views = $extra = $extra_views = $skipped = array();
		$prefixes               = array_unique( array( $this->site_prefix, 'wbk_', 'civicrm_' ) );
		$this->foreign_prefixes = array();
		$core_tables            = $this->wpdb->tables( 'all', false );

		foreach ( $this->read( 'SHOW FULL TABLES' ) as $row ) {
			list( $table, $type ) = array_values( $row );
			if ( ! in_array( $type, array( 'BASE TABLE', 'VIEW' ), true ) ) {
				continue;
			}
			$name      = $this->table_name( $table );
			$in_export = false;
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$in_export = true;
					break;
				}
			}

			// A core table with a longer prefix can identify a second installation,
			// even if this account cannot see that installation's options table.
			if ( 0 === strpos( $name, $this->site_prefix ) ) {
				$suffix = substr( $name, strlen( $this->site_prefix ) );
				if ( ! in_array( $suffix, $core_tables, true ) ) {
					foreach ( $core_tables as $core ) {
						if ( substr( $suffix, -strlen( $core ) ) === $core ) {
							$prefix                            = substr( $name, 0, -strlen( $core ) );
							$this->foreign_prefixes[ $prefix ] = $prefix;
						}
					}
				}
			}

			if ( ! self::valid_identifier( $table ) ) {
				if ( $in_export || $include_extra ) {
					$skipped[] = wp_check_invalid_utf8( $table, true );
				}
				continue;
			}
			if ( ! $in_export ) {
				$extra[] = $table;
				if ( 'VIEW' === $type ) {
					$extra_views[] = $table;
				}
			} elseif ( 'VIEW' === $type ) {
				$views[] = $table;
			} else {
				$site[] = $table;
			}
		}
		$site        = array_merge( $site, $views );
		$tables      = $include_extra ? array_merge( $site, $extra ) : $site;
		$this->views = $include_extra ? array_merge( $views, $extra_views ) : $views;
		$this->set_tables( $tables );
		if ( ! $tables ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'No readable export tables were found.' );
		}
		return array(
			'tables'  => $tables,
			'site'    => $site,
			'extra'   => count( $extra ),
			'skipped' => $skipped,
			'stamp'   => hash( 'sha256', serialize( array( AI1WM_VERSION, $tables, $this->views, $skipped, count( $site ) ) ) ),
		);
	}

	/**
	 * Apply the prefix replacements and option exclusions used on export
	 */
	public function configure() {
		$prefix  = ai1wm_table_prefix();
		$target  = ai1wm_servmask_prefix();
		$options = $prefix . 'options';
		$this->set_old_table_prefixes( array( $prefix ) )->set_new_table_prefixes( array( $target ) );
		if ( strlen( $prefix ) > 1 ) {
			$this->set_old_column_prefixes( array( $prefix ) )->set_new_column_prefixes( array( $target ) );
		} else {
			$old = $new = array();
			foreach ( array( 'user_roles', 'capabilities', 'user_level', 'dashboard_quick_press_last_post_id', 'user-settings', 'user-settings-time' ) as $suffix ) {
				$old[] = $prefix . $suffix;
				$new[] = $target . $suffix;
			}
			$this->set_old_column_prefixes( $old )->set_new_column_prefixes( $new );
		}
		$reserved = array( 'wp_force_deactivated_plugins', 'wp_page_for_privacy_policy', 'wp_rocket_settings', 'wp_rocket_dismiss_imagify_notice', 'wp_rocket_no_licence', 'wp_rocket_rocketcdn_old_url', 'wp_rocket_hide_deactivation_form' );
		if ( 'develop' === AI1WM_VERSION ) {
			$reserved[] = 'wp_mail_smtp';
		}
		$this->set_reserved_column_prefixes( $reserved );
		$exclude = array( AI1WM_STATUS, AI1WM_SECRET_KEY, AI1WM_AUTH_USER, AI1WM_AUTH_PASSWORD, AI1WM_AUTH_HEADER, AI1WM_BACKUPS_LABELS, AI1WM_SITES_LINKS );
		$this->set_table_where_query( $options, self::identifier( 'option_name' ) . " NOT IN ('" . implode( "', '", array_map( array( $this, 'escape' ), $exclude ) ) . "')" );
		$this->set_table_prefix_columns( $options, array( 'option_name' ) );
		$this->set_table_prefix_columns( $prefix . 'usermeta', array( 'meta_key' ) );
	}

	/**
	 * Load the options projection only when the exporter reaches that table.
	 *
	 * @param  string $table_name
	 * @return array|null
	 */
	public function get_table_select_columns( $table_name ) {
		if ( $this->options_configured || $this->table_name( $table_name ) !== $this->site_prefix . 'options' ) {
			return parent::get_table_select_columns( $table_name );
		}
		$columns = $this->get_column_names( $table_name );
		if ( ! isset( $columns['option_name'], $columns['option_value'] ) ) {
			throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Unexpected columns in the options table.' );
		}
		foreach ( $columns as $name ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $name ) ) {
				throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Unsupported column name in the options table.' );
			}
		}
		$columns['option_value'] = sprintf( "(CASE WHEN option_name = '%s' THEN 'a:0:{}' WHEN (option_name = '%s' OR option_name = '%s') THEN '' ELSE option_value END) AS option_value", AI1WM_ACTIVE_PLUGINS, AI1WM_ACTIVE_TEMPLATE, AI1WM_ACTIVE_STYLESHEET );
		$this->set_table_select_columns( $table_name, $columns );
		$this->options_configured = true;
		return parent::get_table_select_columns( $table_name );
	}

	/**
	 * Validate the key names used to order the export
	 *
	 * @param  string $table_name
	 * @return array
	 */
	protected function get_primary_keys( $table_name ) {
		$keys            = parent::get_primary_keys( $table_name );
		$this->key_order = implode( ', ', array_map( array( __CLASS__, 'identifier' ), $keys ) );
		return $keys;
	}

	/**
	 * Keep the original database driver name in the SQL header
	 *
	 * @return string
	 */
	protected function get_header() {
		return str_replace( get_class( $this ), $this->driver, parent::get_header() );
	}

	/**
	 * Remember the source row while the native exporter prepares its values
	 *
	 * @param  mysqli_result $result
	 * @return array|null
	 */
	public function fetch_assoc( &$result ) {
		$row = parent::fetch_assoc( $result );
		if ( $this->observing ) {
			$this->current  = $row;
			$this->prepared = null;
			$this->values   = array();
		}
		return $row;
	}

	/**
	 * Keep the formatted values for a possible retry
	 *
	 * @param  mixed $input
	 * @param  string $column_type
	 * @return string
	 */
	protected function prepare_table_values( $input, $column_type ) {
		$value = parent::prepare_table_values( $input, $column_type );
		if ( $this->observing ) {
			$this->prepared = $this->position;
			$this->values[] = $value;
			if ( count( $this->values ) === count( $this->current ) ) {
				$this->last_row = $this->current;
			}
		}
		return $value;
	}

	/**
	 * Run the original exporter and track the current INSERT
	 *
	 * @param  string $path
	 * @param  int $bytes
	 * @param  int $index
	 * @param  int $offset
	 * @param  int $rows
	 * @return boolean
	 */
	public function run_export( $path, &$bytes, &$index, &$offset, &$rows ) {
		$this->last_row  = null;
		$this->observing = true;
		$this->position  =& $offset;
		try {
			$done = parent::export( $path, $bytes, $index, $offset, $rows );
		} catch ( Throwable $error ) {
			$this->stop_observing();
			throw $error;
		}
		$this->stop_observing();
		return $done;
	}

	private function stop_observing() {
		$this->observing = false;
		unset( $this->position );
	}

	/**
	 * Recover the statement only if the write failed before the row counter advanced
	 *
	 * @param  string $table
	 * @param  int $offset
	 * @return array|null
	 */
	public function failed_insert( $table, $offset ) {
		if ( ! $this->current || $this->prepared !== $offset || count( $this->values ) !== count( $this->current ) ) {
			return null;
		}
		$name = self::identifier( $this->replace_table_prefixes( $table, 0 ) );
		return array( $this->current, "INSERT INTO $name VALUES (" . implode( ',', $this->values ) . ");\n" );
	}

	/**
	 * Get the SQL dump header for a grouped check
	 *
	 * @return string
	 */
	public function export_header() {
		return $this->get_header();
	}

	/**
	 * Build the original DROP and CREATE statements for a table or view
	 *
	 * @param  string $table
	 * @return array
	 */
	public function table_header( $table ) {
		$target = $this->replace_table_prefixes( $table, 0 );
		$name   = self::identifier( $target );
		if ( $this->is_view( $table ) ) {
			$ddl = $this->replace_view_name( $this->get_create_view( $table ), $table, $target );
			$ddl = $this->replace_view_attributes( $this->replace_view_identifiers( $ddl ) );
			return array( "\nDROP VIEW IF EXISTS $name;\n", $ddl, ";\n\n" );
		}
		$ddl = $this->replace_table_name( $this->get_create_table( $table ), $table, $target );
		return array( "\nDROP TABLE IF EXISTS $name;\n", $ddl, ";\n\n" );
	}

	/**
	 * Check whether a table name refers to a database view
	 *
	 * @param  string $table
	 * @return boolean
	 */
	public function is_view( $table ) {
		return in_array( $table, $this->get_views(), true );
	}

	private function insert_format( $table, $types ) {
		return array(
			'start'    => 'INSERT INTO ' . self::identifier( $this->replace_table_prefixes( $table, 0 ) ) . ' VALUES (',
			'prefixes' => $this->get_table_prefix_columns( $table ),
			'types'    => $types,
		);
	}

	/**
	 * Format one row with the native exporter’s SQL value handling
	 *
	 * @param  array $format
	 * @param  array $row
	 * @return string
	 */
	public function format_insert( $format, $row ) {
		$values = array();
		foreach ( $row as $key => $value ) {
			$field = strtolower( (string) $key );
			if ( ! isset( $format['types'][ $field ] ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The table columns changed during this check. Run a fresh check.' );
			}
			if ( isset( $format['prefixes'][ $field ] ) ) {
				$value = $this->replace_column_prefixes( $value, 0 );
			}
			$values[] = parent::prepare_table_values( $value, $format['types'][ $field ] );
		}
		return $format['start'] . implode( ',', $values ) . ");\n";
	}

	/**
	 * Rebuild an INSERT from the verified row and column definitions
	 *
	 * @param  string $table
	 * @param  array $row
	 * @param  array $columns
	 * @return string
	 */
	public function export_insert( $table, $row, $columns ) {
		$types = array_change_key_case( wp_list_pluck( $columns, 'Type', 'Field' ) );
		return $this->format_insert( $this->insert_format( $table, $types ), $row );
	}

	/**
	 * Use the same filters, projection and ordering for both continuation modes.
	 *
	 * @param  string $table
	 * @return array
	 */
	public function batch_plan( $table ) {
		$keys   = $this->get_primary_keys( $table );
		$types  = $this->get_column_types( $table );
		$select = $this->get_table_select_columns( $table );
		$where  = $this->get_table_where_query( $table ) ?: '1';
		$order  = $keys ? $this->key_order : '1';
		$fields = $select ? implode( ', ', $select ) : '*';
		$from   = ' FROM ' . self::identifier( $table ) . " WHERE ($where)";
		return array(
			'format' => $this->insert_format( $table, $types ),
			'query'  => "SELECT $fields" . $from,
			'from'   => $from,
			'where'  => $where,
			'order'  => $order,
			'keys'   => $keys,
			'stamp'  => hash( 'sha256', serialize( array( $keys, $types, $select, $where ) ) ),
		);
	}

	/**
	 * Save the last primary key instead of counting past potentially deleted rows.
	 * When no safe key is available, retain only the boundary hash and row count.
	 */
	public function remember_position( &$state, $plan, $row = null ) {
		if ( null === $row ) {
			$row = $this->last_row;
		}
		$state['plan'] = $plan['stamp'];
		unset( $state['after'], $state['boundary'] );
		$values = array();
		$length = 0;
		if ( $this->is_site_table( $this->tables[ $state['index'] ] ) ) {
			foreach ( $plan['keys'] as $key ) {
				$type = $plan['format']['types'][ strtolower( $key ) ];
				if ( ! isset( $row[ $key ] ) || ! preg_match( '/^(?:tinyint|smallint|mediumint|int|bigint|decimal|char|varchar|binary|varbinary)\b/i', $type ) ) {
					break;
				}
				$values[] = base64_encode( (string) $row[ $key ] );
				$length  += strlen( $row[ $key ] );
			}
		}
		if ( $values && count( $values ) === count( $plan['keys'] ) && $length <= 8192 ) {
			$state['after'] = $values;
		} else {
			$state['boundary'] = hash( 'sha256', serialize( $row ) );
		}
	}

	/**
	 * Return a lexicographic primary-key predicate or verify an offset boundary.
	 * Never silently continue past a missing or changed boundary.
	 *
	 * @return string
	 */
	public function resume_condition( $plan, $state ) {
		if ( ! $state['row'] ) {
			return '';
		}
		if ( ! isset( $state['plan'] ) || $state['plan'] !== $plan['stamp'] ) {
			throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Table structure changed. Run a new check.' );
		}
		if ( isset( $state['after'] ) && count( $state['after'] ) === count( $plan['keys'] ) ) {
			$values = array();
			foreach ( $plan['keys'] as $index => $key ) {
				$value = base64_decode( $state['after'][ $index ], true );
				$type  = $plan['format']['types'][ strtolower( $key ) ];
				if ( false === $value ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'Invalid row position. Start a fresh check.' );
				}
				if ( preg_match( '/^(?:tinyint|smallint|mediumint|int|bigint|decimal)\b/i', $type ) && preg_match( '/^-?[0-9]+(?:\.[0-9]+)?$/D', $value ) ) {
					$values[] = $value;
				} elseif ( preg_match( '/^(?:binary|varbinary)\b/i', $type ) ) {
					$values[] = "X'" . bin2hex( $value ) . "'";
				} else {
					$values[] = "'" . $this->escape( $value ) . "'";
				}
			}
			return '(' . $plan['order'] . ') > (' . implode( ', ', $values ) . ')';
		}
		$previous = $this->read( $plan['query'] . ' ORDER BY ' . $plan['order'] . ' LIMIT ' . ( $state['row'] - 1 ) . ', 1' );
		if ( ! isset( $previous[0], $state['boundary'] ) || hash( 'sha256', serialize( $previous[0] ) ) !== $state['boundary'] ) {
			throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Rows changed while checking this table. Run a new check when the table is stable.' );
		}
		if ( ! empty( $state['population'] ) ) {
			$this->verify_population( $plan, $state );
		}
		return '';
	}

	/**
	 * Duplicate rows without keys can have identical boundary hashes.
	 */
	public function verify_population( $plan, &$state ) {
		$result = $this->read( 'SELECT COUNT(*) AS total' . $plan['from'] );
		$total  = $result[0]['total'];
		if ( isset( $state['population'] ) && $state['population'] !== $total ) {
			throw new Ai1wm_Debug_Database_Check_Table_Exception( 'Row count changed during this check. Run a new check when the table is stable.' );
		}
		$state['population'] = $total;
	}
}
