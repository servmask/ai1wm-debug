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

class Ai1wm_Debug_Database_Check_Rows {

	const MAX_SET = 50;

	private static function quoted( $client, $value ) {
		return "'" . $client->escape( $value ) . "'";
	}

	private static function schema( $client, $table ) {
		$name    = Ai1wm_Debug_Database_Check_Client::identifier( $table );
		$columns = array();
		foreach ( $client->read( "SHOW FULL COLUMNS FROM $name" ) as $column ) {
			$columns[ $column['Field'] ] = $column;
		}
		$keys = array( 'PRIMARY' => array() );
		foreach ( $client->read( "SHOW INDEX FROM $name" ) as $index ) {
			if ( ! (int) $index['Non_unique'] ) {
				$keys[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
			}
		}
		foreach ( $keys as &$parts ) {
			ksort( $parts );
		}
		unset( $parts );
		$engine = $client->read( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=' . self::quoted( $client, $table ) );
		$engine = isset( $engine[0]['ENGINE'] ) ? $engine[0]['ENGINE'] : '';
		$stamp  = hash( 'sha256', serialize( array( $columns, $keys, $engine ) ) );
		return compact( 'columns', 'keys', 'engine', 'stamp' );
	}

	private static function key_for( $schema, $row ) {
		foreach ( $schema['keys'] as $parts ) {
			$key = array();
			foreach ( $parts as $field ) {
				if ( ! Ai1wm_Debug_Database_Check_Client::valid_identifier( $field ) || ! isset( $row[ $field ] ) || strlen( $row[ $field ] ) > 4096 ) {
					continue 2;
				}
				$key[ $field ] = base64_encode( (string) $row[ $field ] );
			}
			if ( $key ) {
				return $key;
			}
		}
		return array();
	}

	private static function key_label( $key ) {
		$labels = array();
		foreach ( $key as $field => $encoded ) {
			$value = base64_decode( $encoded, true );
			if ( strlen( $value ) > 96 || ! preg_match( '/^[^\x00-\x1F\x7F]+$/uD', $value ) ) {
				$value = '[binary or long key]';
			}
			$labels[] = $field . ' = ' . $value;
		}
		return $labels ? implode( ', ', $labels ) : 'No unique key';
	}

	private static function row_hash( $row ) {
		return hash( 'sha256', serialize( $row ) );
	}

	private static function where_key( $client, $key, $meta ) {
		if ( ! $key ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'This row has no stable key.' );
		}
		$parts = array();
		foreach ( $key as $field => $encoded ) {
			$value = base64_decode( $encoded, true );
			if ( ! isset( $meta['columns'][ $field ] ) || false === $value ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The selected key changed. Run the check again.' );
			}
			$type = $meta['columns'][ $field ]['Type'];
			if ( preg_match( '/^(tinyint|smallint|mediumint|int|bigint|bit)\b/i', $type ) && preg_match( '/^-?[0-9]+$/D', $value ) ) {
				$literal = $value;
			} elseif ( preg_match( '/^(?:binary|varbinary|(?:tiny|medium|long)?blob)\b/i', $type ) ) {
				$literal = "X'" . bin2hex( $value ) . "'";
			} else {
				$literal = self::quoted( $client, $value );
			}
			$parts[] = Ai1wm_Debug_Database_Check_Client::identifier( $field ) . '=' . $literal;
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * Read the original export projection and the full restore data together.
	 *
	 * The exporter uses SELECT * for most tables. Name every field here to
	 * include INVISIBLE columns. Extra values are read by position so their
	 * aliases cannot shadow a real column.
	 *
	 * @return array
	 */
	private static function snapshot( $client, $ref, $meta, $lock = false ) {
		$table  = Ai1wm_Debug_Database_Check_Client::identifier( $ref['table'] );
		$fields = $exact = $hidden = array();
		$first  = null;
		$select = $client->get_table_select_columns( $ref['table'] );
		foreach ( $meta['columns'] as $field => $column ) {
			$name     = Ai1wm_Debug_Database_Check_Client::identifier( $field );
			$fields[] = $name;
			if ( ! $select && preg_match( '/\bINVISIBLE\b/i', $column['Extra'] ) ) {
				$hidden[ $field ] = true;
			} elseif ( null === $first ) {
				// ORDER BY 1 in the export refers to the first visible field.
				$first = $name;
			}

			// The text protocol rounds FLOAT. Promote it before MySQL formats it.
			if ( preg_match( '/^float\b/i', $column['Type'] ) ) {
				$exact[ $field ] = "$name + 0e0";
			} elseif ( preg_match( '/^timestamp\b/i', $column['Type'] ) ) {
				$exact[ $field ] = "UNIX_TIMESTAMP($name)";
			}
		}

		$projection = implode( ', ', array_merge( $fields, array_values( $exact ) ) );
		if ( $ref['key'] ) {
			$sql = "SELECT $projection FROM $table WHERE " . self::where_key( $client, $ref['key'], $meta ) . ' LIMIT 2';
		} else {
			if ( $lock ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'This row has no usable unique key.' );
			}
			$where = $client->get_table_where_query( $ref['table'] ) ?: '1';
			$order = $meta['keys']['PRIMARY'] ? implode( ', ', array_map( array( 'Ai1wm_Debug_Database_Check_Client', 'identifier' ), $meta['keys']['PRIMARY'] ) ) : $first;
			$sql   = "SELECT $projection FROM $table WHERE $where ORDER BY $order LIMIT " . (int) $ref['offset'] . ', 1';
		}

		$result = $client->query( $sql . ( $lock ? ' FOR UPDATE' : '' ) );
		$values = mysqli_num_rows( $result ) === 1 ? mysqli_fetch_row( $result ) : null;
		mysqli_free_result( $result );
		if ( ! $values || count( $values ) !== count( $fields ) + count( $exact ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A selected row changed or disappeared. Run a new check before continuing.' );
		}

		$backup = array_combine( array_keys( $meta['columns'] ), array_slice( $values, 0, count( $fields ) ) );
		$row    = array_diff_key( $backup, $hidden );
		if ( $ref['hash'] !== self::row_hash( $row ) || self::key_for( $meta, $row ) !== $ref['key'] ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A selected row changed or disappeared. Run a new check before continuing.' );
		}

		$index = count( $fields );
		foreach ( $exact as $field => $expression ) {
			$value = $values[ $index++ ];
			if ( null === $backup[ $field ] ) {
				continue;
			}
			if ( preg_match( '/^timestamp\b/i', $meta['columns'][ $field ]['Type'] ) ) {
				// Keep zero dates intact. Convert real instants to UTC with their original fractional precision.
				if ( 0 === strpos( $backup[ $field ], '0000-00-00 ' ) ) {
					continue;
				}
				if ( ! preg_match( '/^([0-9]+)(\.[0-9]{1,6})?$/D', (string) $value, $parts ) || (string) (int) $parts[1] !== $parts[1] ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'Cannot preserve this timestamp.' );
				}
				$value = gmdate( 'Y-m-d H:i:s', (int) $parts[1] ) . ( isset( $parts[2] ) ? $parts[2] : '' );
			}
			$backup[ $field ] = $value;
		}

		if ( isset( $ref['backup'] ) && $ref['backup'] !== self::row_hash( $backup ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The restore data changed. Run a new check before continuing.' );
		}
		return array( $row, $backup );
	}

	/**
	 * An empty TRIGGERS result is meaningful only if the current grant is visible.
	 * Fail closed for roles or grants that cannot be verified on this connection.
	 *
	 * @return boolean
	 */
	private static function can_see_triggers( $client, $table ) {
		$account = "CONCAT(QUOTE(LEFT(CURRENT_USER(), CHAR_LENGTH(CURRENT_USER()) - CHAR_LENGTH(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)) - 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))";
		$grant   = "PRIVILEGE_TYPE='TRIGGER' AND BINARY GRANTEE=$account";
		$name    = self::quoted( $client, $table );

		try {
			if ( $client->read( "SELECT 1 FROM information_schema.TABLE_PRIVILEGES WHERE $grant AND BINARY TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=$name LIMIT 1" ) ) {
				return true;
			}

			// With partial revokes a global grant alone does not prove access to this schema.
			$partial = $client->read( "SHOW VARIABLES LIKE 'partial_revokes'" );
			if ( isset( $partial[0]['Value'] ) && 'ON' === $partial[0]['Value'] ) {
				return (bool) $client->read( "SELECT 1 FROM information_schema.SCHEMA_PRIVILEGES WHERE $grant AND BINARY TABLE_SCHEMA=DATABASE() LIMIT 1" );
			}

			if ( $client->read( "SELECT 1 FROM information_schema.USER_PRIVILEGES WHERE $grant LIMIT 1" ) ) {
				return true;
			}

			// A more specific schema grant can shadow a wildcard grant. Count all
			// matching patterns, including grants without TRIGGER, before trusting one.
			$schemas = $client->read(
				"SELECT MAX(PRIVILEGE_TYPE='TRIGGER') AS allowed FROM information_schema.SCHEMA_PRIVILEGES
				WHERE BINARY GRANTEE=$account AND BINARY DATABASE() LIKE TABLE_SCHEMA
				GROUP BY BINARY TABLE_SCHEMA"
			);
			return 1 === count( $schemas ) && ! empty( $schemas[0]['allowed'] );
		} catch ( Ai1wm_Debug_Database_Check_Exception $error ) {
			return false;
		}
	}

	private static function deletion_limit( $client, $ref, $meta, $row ) {
		global $wpdb;

		$table = $ref['table'];
		if ( ! $client->is_site_table( $table ) ) {
			return 'SQL only. This table may belong to another site.';
		}
		if ( ! current_user_can( 'ai1wm_import_site' ) ) {
			return 'Import privileges are required to remove rows.';
		}
		if ( ! $ref['key'] ) {
			return 'SQL only. This table has no usable unique key.';
		}
		if ( 'innodb' !== strtolower( $meta['engine'] ) ) {
			return 'SQL only. This table does not support the required InnoDB transaction.';
		}
		$canonical = $client->table_name( $table );
		if ( $canonical === $client->table_name( $wpdb->users ) || $canonical === $client->table_name( $wpdb->usermeta ) ) {
			return 'SQL only. Manage accounts and access through WordPress Users.';
		}
		if ( $canonical === $client->table_name( $wpdb->options ) && isset( $row['option_name'] ) && in_array( strtolower( $row['option_name'] ), array( 'siteurl', 'home', 'active_plugins', 'template', 'stylesheet', strtolower( $wpdb->prefix ) . 'user_roles' ), true ) ) {
			return 'SQL only. This setting controls site access or active software.';
		}
		if ( ! self::can_see_triggers( $client, $table ) ) {
			return 'SQL only. Cannot confirm permission to inspect triggers on this table.';
		}

		$name = self::quoted( $client, $table );
		if ( $client->read( "SELECT 1 FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=$name AND EVENT_MANIPULATION='DELETE' LIMIT 1" ) ||
			$client->read( "SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=$name AND DELETE_RULE IN ('CASCADE','SET NULL','SET DEFAULT') LIMIT 1" ) ) {
			return 'SQL only. A delete trigger or foreign key could change other rows.';
		}
		return '';
	}

	/**
	 * Build a finding and sign a reference only after verifying the source row
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $state
	 * @param  array $catalog
	 * @param  string $table
	 * @param  array $row
	 * @param  string $insert
	 * @param  boolean $repeated
	 * @param  array $meta
	 * @return array
	 */
	public static function describe_row( $client, $state, $catalog, $table, $row, $insert, $repeated, &$meta = null ) {
		$issue = array(
			'table'    => $table,
			'position' => $state['row'] + 1,
			'key'      => 'Key unavailable',
			'repeated' => $repeated,
			'time'     => gmdate( 'Y-m-d H:i:s' ),
			'token'    => '',
			'remove'   => false,
			'note'     => $repeated ? 'Review manually.' : 'The retry succeeded. This may be a temporary write failure.',
		);
		try {
			if ( null === $meta ) {
				$meta = self::schema( $client, $table );
			}
			$key          = self::key_for( $meta, $row );
			$issue['key'] = self::key_label( $key );
			if ( ! $repeated ) {
				return $issue;
			}
			if ( ! in_array( $table, $catalog['site'], true ) ) {
				$issue['note'] = 'Outside the default site export. Review this table with its owner.';
				return $issue;
			}
			$ref                      = array(
				'run'    => $state['run'],
				'table'  => $table,
				'key'    => $key,
				'offset' => $state['row'],
				'schema' => $meta['stamp'],
				'hash'   => self::row_hash( $row ),
				'insert' => hash( 'sha256', $insert ),
			);
			list( $current, $backup ) = self::snapshot( $client, $ref, $meta );
			$ref['backup']            = self::row_hash( $backup );
			try {
				$reason = self::deletion_limit( $client, $ref, $meta, $current );
			} catch ( Ai1wm_Debug_Database_Check_Exception $error ) {
				$reason = 'SQL only. The database could not verify whether deletion is safe.';
			}
			$ref['remove']   = '' === $reason;
			$issue['token']  = Ai1wm_Debug_Database_Check::seal( 'row', $ref );
			$issue['remove'] = $ref['remove'];
			$issue['note']   = $reason ?: 'INSERT failed twice. Review before deleting.';
		} catch ( Ai1wm_Debug_Database_Check_Exception $error ) {
			$issue['note'] = 'The original row could not be verified. Review manually.';
		}
		return $issue;
	}

	/**
	 * Accept only signed row references from a single check
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $input
	 * @param  boolean $delete
	 * @return array
	 */
	private static function selected_rows( $client, $input, $delete = false ) {
		$tokens = isset( $input['rows'] ) ? $input['rows'] : null;
		if ( ! is_array( $tokens ) || ! $tokens || count( $tokens ) > self::MAX_SET ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Select between 1 and 50 reported rows.' );
		}
		$receipt = Ai1wm_Debug_Database_Check::unseal( 'report', isset( $input['receipt'] ) ? $input['receipt'] : '' );
		if ( $delete && empty( $receipt['complete'] ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Finish the database check before deleting rows.' );
		}
		$catalog = $client->catalog( false );
		$site    = $catalog['site'];
		$client->configure();
		$selected = array();
		$run      = $receipt['run'];
		foreach ( $tokens as $token ) {
			$ref = Ai1wm_Debug_Database_Check::unseal( 'row', $token );
			if ( $ref['run'] !== $run || ! in_array( $ref['table'], $site, true ) || ( $delete && ( ! $ref['remove'] || ! $ref['key'] ) ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'Choose eligible rows from a single database check.' );
			}
			$id = $ref['table'] . ':' . hash( 'sha256', serialize( $ref['key'] ?: $ref['offset'] ) );
			if ( isset( $selected[ $id ] ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The selection contains a duplicate. Run a fresh check.' );
			}
			$selected[ $id ] = $ref;
		}
		ksort( $selected );
		return $selected;
	}

	private static function verified( $client, $ref, $lock = false ) {
		$meta = self::schema( $client, $ref['table'] );
		if ( $ref['schema'] !== $meta['stamp'] ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A selected table changed. Run the check again.' );
		}
		list( $row, $backup ) = self::snapshot( $client, $ref, $meta, $lock );
		if ( $lock ) {
			$locked = self::schema( $client, $ref['table'] );
			if ( $ref['schema'] !== $locked['stamp'] ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'A selected table changed while being locked.' );
			}
		}
		return array( $meta, $row, $backup );
	}

	private static function sql_insert( $client, $table, $meta, $row ) {
		$names = $values = array();
		foreach ( $row as $name => $value ) {
			$column = $meta['columns'][ $name ];
			if ( preg_match( '/(?:STORED|VIRTUAL|PERSISTENT) GENERATED/i', $column['Extra'] ) ) {
				continue;
			}
			$names[] = Ai1wm_Debug_Database_Check_Client::identifier( $name );
			if ( null === $value ) {
				$values[] = 'NULL';
			} elseif ( preg_match( '/^(?:binary|varbinary|(?:tiny|medium|long)?blob)\b/i', $column['Type'] ) ) {
				$values[] = "X'" . bin2hex( $value ) . "'";
			} elseif ( preg_match( '/^bit\b/i', $column['Type'] ) && preg_match( '/^\d+$/D', $value ) ) {
				$values[] = $value;
			} else {
				$values[] = self::quoted( $client, $value );
			}
		}
		return 'INSERT INTO ' . Ai1wm_Debug_Database_Check_Client::identifier( $table ) . ' (' . implode( ', ', $names ) . ') VALUES (' . implode( ', ', $values ) . ");\n";
	}

	/**
	 * Build a SQL download with the original table names and row values
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $input
	 * @return string
	 */
	public static function download( $client, $input ) {
		$rows    = self::selected_rows( $client, $input );
		$charset = mysqli_character_set_name( $client->connection() );
		if ( ! preg_match( '/^[a-z0-9_]+$/iD', $charset ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Unknown database character set.' );
		}
		$sql  = '-- Database Check | ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC | ' . count( $rows ) . " selected rows\n";
		$sql .= "SET @dbcheck_previous_mode=@@SESSION.sql_mode, @dbcheck_previous_tz=@@SESSION.time_zone, @dbcheck_previous_fk=@@SESSION.foreign_key_checks;\n";
		$sql .= "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO', SESSION time_zone='+00:00', SESSION foreign_key_checks=0;\n";
		$sql .= "SET NAMES $charset;\nSTART TRANSACTION;\n";
		foreach ( $rows as $ref ) {
			list( $meta, , $backup ) = self::verified( $client, $ref );
			$sql                    .= self::sql_insert( $client, $ref['table'], $meta, $backup );
			if ( strlen( $sql ) > 32 * 1024 * 1024 ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'This download exceeds 32 MiB. Choose fewer rows.' );
			}
		}
		return $sql . "COMMIT;\nSET SESSION foreign_key_checks=@dbcheck_previous_fk, SESSION time_zone=@dbcheck_previous_tz, SESSION sql_mode=@dbcheck_previous_mode;\n";
	}

	/**
	 * Select only the locked keys used by a foreign key. Let the database
	 * compare the values with the columns' own types and collations.
	 *
	 * @param  array $locked
	 * @param  array $ids
	 * @param  array $columns
	 * @return string
	 */
	private static function key_rows( $locked, $ids, $columns ) {
		$fields = $queries = array();
		foreach ( $columns as $index => $column ) {
			$fields[] = Ai1wm_Debug_Database_Check_Client::identifier( $column ) . ' AS k' . $index;
		}
		$fields = implode( ', ', $fields );
		foreach ( $ids as $index => $id ) {
			$table     = Ai1wm_Debug_Database_Check_Client::identifier( $locked[ $id ]['table'] );
			$queries[] = "SELECT $index AS row_id, $fields FROM $table WHERE " . $locked[ $id ]['where'];
		}
		return '(' . implode( ' UNION ALL ', $queries ) . ')';
	}

	/**
	 * Lock in deterministic key order, then delete children before their parents.
	 * Keep server-side constraints enabled for every live DELETE.
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $locked
	 * @return array
	 */
	private static function deletion_order( $client, $locked ) {
		if ( count( $locked ) < 2 ) {
			return array_keys( $locked );
		}
		$tables = array();
		foreach ( $locked as $id => $record ) {
			$tables[ $client->table_name( $record['table'] ) ][] = $id;
		}

		$names = array();
		foreach ( array_keys( $tables ) as $table ) {
			$names[] = self::quoted( $client, $table );
		}
		$names = implode( ', ', $names );
		$links = $client->read(
			"SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, CONSTRAINT_NAME
			FROM information_schema.KEY_COLUMN_USAGE
			WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ($names) AND REFERENCED_TABLE_NAME IN ($names)"
		);

		$constraints = array();
		foreach ( $links as $link ) {
			$child  = $client->table_name( $link['TABLE_NAME'] );
			$parent = $client->table_name( $link['REFERENCED_TABLE_NAME'] );
			if ( isset( $tables[ $child ], $tables[ $parent ] ) ) {
				$constraints[ $child ][ $link['CONSTRAINT_NAME'] ][] = $link;
			}
		}

		$pending = array_fill_keys( array_keys( $locked ), array() );
		foreach ( $constraints as $child => $keys ) {
			foreach ( $keys as $columns ) {
				$parent   = $client->table_name( $columns[0]['REFERENCED_TABLE_NAME'] );
				$children = self::key_rows( $locked, $tables[ $child ], wp_list_pluck( $columns, 'COLUMN_NAME' ) );
				$parents  = self::key_rows( $locked, $tables[ $parent ], wp_list_pluck( $columns, 'REFERENCED_COLUMN_NAME' ) );
				$using    = 'k' . implode( ', k', array_keys( $columns ) );
				$matches  = $client->read( "SELECT c.row_id AS child_id, p.row_id AS parent_id FROM $children AS c JOIN $parents AS p USING ($using)" );
				foreach ( $matches as $match ) {
					$from = $tables[ $child ][ $match['child_id'] ];
					$to   = $tables[ $parent ][ $match['parent_id'] ];
					if ( $from !== $to ) {
						$pending[ $to ][ $from ] = true;
					}
				}
			}
		}

		$order = array();
		while ( $pending ) {
			$before = count( $pending );
			foreach ( $pending as $id => $dependencies ) {
				if ( ! array_intersect_key( $dependencies, $pending ) ) {
					$order[] = $id;
					unset( $pending[ $id ] );
				}
			}
			if ( count( $pending ) === $before ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The selected rows have circular dependencies. No rows were deleted.' );
			}
		}
		return $order;
	}

	/**
	 * Recheck selected writes and lock every verified row before deletion
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $input
	 * @return array
	 */
	public static function remove_rows( $client, $input ) {
		$refs = self::selected_rows( $client, $input, true );
		if ( ! isset( $input['confirm'] ) || ( 'DELETE ' . count( $refs ) ) !== $input['confirm'] ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Confirm the exact number of selected rows before deleting.' );
		}

		// Reproduce the failure once more before acquiring locks. Never delete a now-writable row.
		foreach ( $refs as $ref ) {
			list( $meta, $row ) = self::verified( $client, $ref );
			$insert             = $client->export_insert( $ref['table'], $row, $meta['columns'] );
			if ( $ref['insert'] !== hash( 'sha256', $insert ) || ! Ai1wm_Debug_Database_Check::rejected_again( $insert ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The original failure was not reproduced. No rows were deleted. Run the check again.' );
			}
		}

		$db       = $client->connection();
		$locked   = array();
		$settings = $client->read( 'SELECT @@SESSION.foreign_key_checks AS enabled' );
		if ( empty( $settings[0]['enabled'] ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Enable foreign key checks on this connection before deleting rows.' );
		}
		if ( ! @mysqli_query( $db, 'START TRANSACTION' ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Could not start a database transaction.' );
		}
		try {
			foreach ( $refs as $id => $ref ) {
				list( $meta, $row ) = self::verified( $client, $ref, true );
				$limit              = self::deletion_limit( $client, $ref, $meta, $row );
				if ( $limit ) {
					throw new Ai1wm_Debug_Database_Check_Exception( $limit );
				}
				$locked[ $id ] = array(
					'table' => $ref['table'],
					'where' => self::where_key( $client, $ref['key'], $meta ),
				);
			}
			foreach ( self::deletion_order( $client, $locked ) as $id ) {
				$table     = Ai1wm_Debug_Database_Check_Client::identifier( $locked[ $id ]['table'] );
				$statement = 'DELETE FROM ' . $table . ' WHERE ' . $locked[ $id ]['where'] . ' LIMIT 1';
				if ( ! @mysqli_query( $db, $statement ) || 1 !== mysqli_affected_rows( $db ) ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'Deletion failed. The transaction was rolled back.' );
				}
			}
			if ( ! @mysqli_commit( $db ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'The commit could not be confirmed. Check the source database before trying again.' );
			}
		} catch ( Throwable $error ) {
			@mysqli_rollback( $db );
			throw $error;
		}

		// Direct SQL bypasses the normal invalidation hooks for posts, metadata and plugin tables.
		$flushed = false;
		try {
			$flushed = wp_cache_flush();
		} catch ( Throwable $error ) {
			// The commit already succeeded. Do not invite a second deletion attempt.
		}
		return array( 'deleted' => count( $locked ), 'cache_flushed' => (bool) $flushed );
	}
}
