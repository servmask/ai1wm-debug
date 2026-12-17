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

	private static function snapshot( $client, $ref, $meta, $lock = false ) {
		$table = Ai1wm_Debug_Database_Check_Client::identifier( $ref['table'] );
		if ( $ref['key'] ) {
			$sql = "SELECT * FROM $table WHERE " . self::where_key( $client, $ref['key'], $meta ) . ' LIMIT 2';
		} else {
			if ( $lock || $meta['keys']['PRIMARY'] ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'This row has no usable unique key.' );
			}
			$where = $client->get_table_where_query( $ref['table'] ) ?: '1';
			$sql   = "SELECT * FROM $table WHERE $where ORDER BY 1 LIMIT " . (int) $ref['offset'] . ', 1';
		}
		$rows = $client->read( $sql . ( $lock ? ' FOR UPDATE' : '' ) );
		if ( count( $rows ) !== 1 || $ref['hash'] !== self::row_hash( $rows[0] ) || self::key_for( $meta, $rows[0] ) !== $ref['key'] ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'A selected row changed or disappeared. Run a new check before continuing.' );
		}
		return $rows[0];
	}

	private static function deletion_limit( $client, $ref, $meta, $row ) {
		global $wpdb;

		$table = $ref['table'];
		if ( ! current_user_can( 'ai1wm_import_site' ) ) {
			return 'Import privileges are required to remove rows.';
		}
		if ( ! $ref['key'] ) {
			return 'SQL only. This table has no usable unique key.';
		}
		if ( 'innodb' !== strtolower( $meta['engine'] ) ) {
			return 'SQL only. This table does not support the required InnoDB transaction.';
		}
		if ( $table === $wpdb->users || $table === $wpdb->usermeta ) {
			return 'SQL only. Manage accounts and access through WordPress Users.';
		}
		if ( $table === $wpdb->options && in_array( isset( $row['option_name'] ) ? $row['option_name'] : '', array( 'siteurl', 'home', 'active_plugins', 'template', 'stylesheet', $wpdb->prefix . 'user_roles' ), true ) ) {
			return 'SQL only. This setting controls site access or active software.';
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
			$ref             = array(
				'run'    => $state['run'],
				'table'  => $table,
				'key'    => $key,
				'offset' => $state['row'],
				'schema' => $meta['stamp'],
				'hash'   => self::row_hash( $row ),
				'insert' => hash( 'sha256', $insert ),
			);
			$current         = self::snapshot( $client, $ref, $meta );
			$reason          = self::deletion_limit( $client, $ref, $meta, $current );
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
		$catalog = $client->catalog( false );
		$site    = $catalog['site'];
		$client->configure();
		$selected = array();
		$run      = null;
		foreach ( $tokens as $token ) {
			$ref = Ai1wm_Debug_Database_Check::unseal( 'row', $token );
			if ( null === $run ) {
				$run = $ref['run'];
			}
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
		$row = self::snapshot( $client, $ref, $meta, $lock );
		if ( $lock ) {
			$locked = self::schema( $client, $ref['table'] );
			if ( $ref['schema'] !== $locked['stamp'] ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'A selected table changed while being locked.' );
			}
		}
		return array( $meta, $row );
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
		$sql .= "SET @dbcheck_previous_mode=@@SESSION.sql_mode;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\nSET NAMES $charset;\nSTART TRANSACTION;\n";
		foreach ( $rows as $ref ) {
			list( $meta, $row ) = self::verified( $client, $ref );
			$sql               .= self::sql_insert( $client, $ref['table'], $meta, $row );
			if ( strlen( $sql ) > 32 * 1024 * 1024 ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'This download exceeds 32 MiB. Choose fewer rows.' );
			}
		}
		return $sql . "COMMIT;\nSET SESSION sql_mode=@dbcheck_previous_mode;\n";
	}

	/**
	 * Recheck selected writes and lock every verified row before deletion
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $input
	 * @return array
	 */
	public static function remove_rows( $client, $input ) {
		global $wpdb;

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
		$affected = array();
		if ( ! @mysqli_query( $db, 'START TRANSACTION' ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Could not start a database transaction.' );
		}
		try {
			foreach ( $refs as $ref ) {
				list( $meta, $row ) = self::verified( $client, $ref, true );
				$limit              = self::deletion_limit( $client, $ref, $meta, $row );
				if ( $limit ) {
					throw new Ai1wm_Debug_Database_Check_Exception( $limit );
				}
				$locked[] = 'DELETE FROM ' . Ai1wm_Debug_Database_Check_Client::identifier( $ref['table'] ) . ' WHERE ' . self::where_key( $client, $ref['key'], $meta ) . ' LIMIT 1';
				if ( $wpdb->options === $ref['table'] ) {
					$affected[] = $row['option_name'];
				}
			}
			foreach ( $locked as $statement ) {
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

		if ( $affected ) {
			wp_cache_delete( 'alloptions', 'options' );
			foreach ( $affected as $option ) {
				wp_cache_delete( $option, 'options' );
			}
		}
		return array( 'deleted' => count( $locked ) );
	}
}
