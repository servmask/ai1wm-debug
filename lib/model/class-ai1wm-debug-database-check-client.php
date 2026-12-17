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

		if ( ! ( $wpdb->dbh instanceof mysqli ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->base_prefix ) ||
			$wpdb->base_prefix !== $wpdb->prefix || false !== strpos( $wpdb->dbname, '`' ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Use a single site with a WordPress prefix and the standard MySQL or MariaDB connection.' );
		}
		$native = Ai1wm_Database_Utility::get_client();
		$driver = get_class( $native );
		if ( $native === Ai1wm_Database_Utility::get_client() || ! in_array( $driver, array( 'Ai1wm_Database_Mariadb', 'Ai1wm_Database_Mysqli' ), true ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A custom database exporter is active. This check requires the standard MySQL or MariaDB exporter.' );
		}

		// Both native drivers use the same MySQLi export methods. The MariaDB override is import-only.
		$client         = new self( $wpdb );
		$client->driver = $driver;
		return $client;
	}

	/**
	 * Check that the exporter can quote a table or column name
	 *
	 * @param  string $name
	 * @return boolean
	 */
	public static function valid_identifier( $name ) {
		return is_string( $name ) && '' !== $name && false === strpos( $name, '`' ) &&
			! preg_match( '/[\x00-\x1f\x7f]/', $name ) && 1 === preg_match( '//u', $name );
	}

	/**
	 * Quote a validated database identifier
	 *
	 * @param  string $name
	 * @return string
	 */
	public static function identifier( $name ) {
		if ( ! self::valid_identifier( $name ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A table or key name is incompatible with the installed exporter.' );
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
		try {
			$result = @mysqli_query( $this->connection(), $input, $mode );
		} catch ( Throwable $error ) {
			$result = false;
		}
		if ( false === $result ) {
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
	 * List export tables in order and record the inventory for resumed checks
	 *
	 * @param  boolean $include_extra
	 * @return array
	 */
	public function catalog( $include_extra ) {
		$prefix = ai1wm_table_prefix();
		foreach ( array_unique( array( $prefix, 'wbk_', 'civicrm_' ) ) as $filter ) {
			$this->add_table_prefix_filter( $filter );
		}
		$site = $this->get_tables();
		if ( ! in_array( $prefix . 'options', $site, true ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The site options table is missing from the export inventory.' );
		}

		// Keep the normal export order. Other tables may belong to a different site on shared databases.
		$extra = array();
		$views = $this->get_views();
		foreach ( $this->read( 'SHOW FULL TABLES' ) as $row ) {
			list( $table, $type ) = array_values( $row );
			if ( ! in_array( $table, $site, true ) && in_array( $type, array( 'BASE TABLE', 'VIEW' ), true ) ) {
				$extra[] = $table;
				if ( $include_extra && 'VIEW' === $type ) {
					$views[] = $table;
				}
			}
		}
		$tables = $include_extra ? array_merge( $site, $extra ) : $site;
		foreach ( $tables as $table ) {
			self::identifier( $table );
		}
		$this->views = $views;
		$this->set_tables( $tables );
		return array(
			'tables' => $tables,
			'site'   => $site,
			'extra'  => count( $extra ),
			'stamp'  => hash( 'sha256', serialize( array( AI1WM_VERSION, $tables, $views, count( $site ) ) ) ),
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
		$columns = $this->get_column_names( $options );
		if ( ! isset( $columns['option_name'], $columns['option_value'] ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Unexpected columns in the options table.' );
		}
		foreach ( $columns as $name ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $name ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'Unsupported column name in the options table.' );
			}
		}
		$columns['option_value'] = sprintf( "(CASE WHEN option_name = '%s' THEN 'a:0:{}' WHEN (option_name = '%s' OR option_name = '%s') THEN '' ELSE option_value END) AS option_value", AI1WM_ACTIVE_PLUGINS, AI1WM_ACTIVE_TEMPLATE, AI1WM_ACTIVE_STYLESHEET );
		$this->set_table_select_columns( $options, $columns );
		$this->set_table_prefix_columns( $options, array( 'option_name' ) );
		$this->set_table_prefix_columns( $prefix . 'usermeta', array( 'meta_key' ) );
	}

	/**
	 * Validate the key names used to order the export
	 *
	 * @param  string $table_name
	 * @return array
	 */
	protected function get_primary_keys( $table_name ) {
		$keys = parent::get_primary_keys( $table_name );
		foreach ( $keys as $key ) {
			self::identifier( $key );
		}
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
			$field = strtolower( $key );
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
	 * Use a single integer primary key for continuation when available
	 *
	 * @param  string $table
	 * @return array
	 */
	public function batch_plan( $table ) {
		$keys   = $this->get_primary_keys( $table );
		$types  = $this->get_column_types( $table );
		$first  = isset( $keys[0] ) ? $keys[0] : '';
		$type   = isset( $types[ strtolower( $first ) ] ) ? $types[ strtolower( $first ) ] : '';
		$select = $this->get_table_select_columns( $table );
		$seek   = 1 === count( $keys ) && preg_match( '/^(tinyint|smallint|mediumint|int|bigint)\b/i', $type ) &&
			( ! $select || in_array( $first, $select, true ) );
		$where  = $this->get_table_where_query( $table ) ?: '1';
		$order  = $keys ? implode( ', ', array_map( array( __CLASS__, 'identifier' ), $keys ) ) : '1';
		$fields = $select ? implode( ', ', $select ) : '*';
		return array(
			'format' => $this->insert_format( $table, $types ),
			'query'  => "SELECT $fields FROM " . self::identifier( $table ) . " WHERE ($where)",
			'order'  => $order,
			'seek'   => $seek ? $first : null,
			'stamp'  => hash( 'sha256', serialize( array( $keys, $types, $select, $where ) ) ),
		);
	}
}
