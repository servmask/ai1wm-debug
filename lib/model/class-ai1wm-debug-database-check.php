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

class Ai1wm_Debug_Database_Check {

	/**
	 * Bind a cursor or row reference to this site, user and session
	 *
	 * @param  string $purpose
	 * @param  string $body
	 * @return string
	 */
	private static function sign( $purpose, $body ) {
		global $wpdb;

		$context = array( AI1WM_DEBUG_VERSION, AI1WM_DEBUG_NONCE, $purpose, $wpdb->dbname, $wpdb->base_prefix, get_current_blog_id(), get_current_user_id(), wp_get_session_token() );
		return hash_hmac( 'sha256', serialize( $context ) . $body, wp_salt( 'auth' ) );
	}

	/**
	 * Sign a cursor, report or row reference
	 *
	 * @param  string $purpose
	 * @param  array $data
	 * @return string
	 */
	public static function seal( $purpose, $data ) {
		// A row is usable only with a fresh, signed receipt for the same scan.
		$until = 'row' === $purpose ? 0 : time() + 2 * HOUR_IN_SECONDS;
		$json  = json_encode( array( 'until' => $until, 'data' => $data ) );
		if ( false === $json || strlen( $json ) > 24000 ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Cannot safely identify this row. Run a fresh check.' );
		}
		$body = base64_encode( $json );
		return $body . '.' . self::sign( $purpose, $body );
	}

	/**
	 * Verify the signature, purpose and expiry before using a reference
	 *
	 * @param  string $purpose
	 * @param  string $token
	 * @return array
	 */
	public static function unseal( $purpose, $token ) {
		$invalid = 'This result expired or belongs to a different scan or login. Run the check again.';
		if ( ! is_string( $token ) || strlen( $token ) > 32100 || 1 !== substr_count( $token, '.' ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( $invalid );
		}
		list( $body, $signature ) = explode( '.', $token, 2 );
		$valid                    = false;
		if ( function_exists( 'hash_equals' ) ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.hash_equalsFound -- guarded by function_exists above.
			$valid = hash_equals( self::sign( $purpose, $body ), $signature );
		}
		if ( ! $valid ) {
			throw new Ai1wm_Debug_Database_Check_Exception( $invalid );
		}
		$decoded = json_decode( base64_decode( $body, true ), true );
		if ( ! isset( $decoded['until'] ) || ( 'row' !== $purpose && $decoded['until'] < time() ) || ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( $invalid );
		}
		return $decoded['data'];
	}

	/**
	 * Retry the same INSERT in a new file and verify a control write of equal size
	 *
	 * @param  string $insert
	 * @return boolean
	 */
	public static function rejected_again( $insert ) {
		$file     = new Ai1wm_Debug_Database_Check_File();
		$handle   = null;
		$repeated = false;
		$failure  = null;
		try {
			$handle = ai1wm_open( $file->path(), 'cb' );
			ai1wm_write( $handle, "START TRANSACTION;\n" );
			try {
				ai1wm_write( $handle, $insert );
			} catch ( Ai1wm_Not_Writable_Exception $error ) {
				// Only attribute a failure to this INSERT if an ordinary write of the same size works.
				ai1wm_write( $handle, '-- ' . str_repeat( ' ', max( 0, strlen( $insert ) - 4 ) ) . "\n" );
				ai1wm_write( $handle, "COMMIT;\n" );
				$repeated = true;
			}
			if ( ! @fflush( $handle ) || $file->size() !== ftell( $handle ) ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'Storage control write failed. Check disk space and permissions.' );
			}
		} catch ( Throwable $error ) {
			$failure = $error;
		}
		$closed = is_resource( $handle ) && ai1wm_close( $handle );
		$file->close();
		if ( $failure || ! $closed ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The storage control also failed. No individual row can be blamed. Check disk space, permissions and hosting logs.' );
		}
		return $repeated;
	}

	/**
	 * Run one request and return the signed position for the next request
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $input
	 * @return array
	 */
	public static function scan( $client, $input ) {
		$cursor = isset( $input['cursor'] ) ? $input['cursor'] : '';
		if ( '' === $cursor ) {
			$state = array(
				'mode'    => isset( $input['mode'] ) && 'exact' === $input['mode'] ? 'exact' : 'batch',
				'writes'  => 0,
				'splits'  => 0,
				'run'     => Ai1wm_Debug_Security::generate_random_hex( 32 ),
				'all'     => isset( $input['scope'] ) && 'all' === $input['scope'],
				'index'   => 0,
				'row'     => 0,
				'count'   => 0,
				'hits'    => 0,
				'other'   => 0,
				'skipped' => 0,
			);
		} else {
			$state = self::unseal( 'cursor', $cursor );
		}
		$catalog = $client->catalog( $state['all'] );
		$tables  = $catalog['tables'];
		$total   = count( $tables );
		if ( isset( $state['stamp'] ) && $state['stamp'] !== $catalog['stamp'] ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The list of tables changed during the check. Start a new check.' );
		}
		$state['stamp'] = $catalog['stamp'];
		$client->configure();
		$issues = array();
		$halted = '';
		try {
			if ( 'batch' === $state['mode'] ) {
				$scanner = new Ai1wm_Debug_Database_Check_Batch( $client, $catalog, $state );
				$scanner->run( $issues );
			} else {
				self::exact_step( $client, $catalog, $state, $issues );
			}
		} catch ( Ai1wm_Debug_Database_Check_Table_Exception $error ) {
			$issues[] = self::skipped_table( $tables[ $state['index'] ], $error->getMessage(), $state );
			++$state['index'];
			self::reset_position( $state );
		} catch ( Ai1wm_Quota_Exceeded_Exception $error ) {
			$halted = 'A partial write stopped the check. Check available disk space, quotas and filesystem limits.';
		} catch ( Ai1wm_Not_Accessible_Exception $error ) {
			$halted = 'Cannot open the temporary database file. Check AI1WM storage permissions.';
		} catch ( Ai1wm_Not_Writable_Exception $error ) {
			$halted = 'A header, schema or transaction write failed. No individual row was identified.';
		} catch ( Ai1wm_Debug_Database_Check_Exception $error ) {
			$halted = $error->getMessage();
		} catch ( Throwable $error ) {
			$halted = 'The check stopped unexpectedly. Check the PHP error log and run a fresh check.';
		}

		if ( '' === $cursor ) {
			foreach ( $catalog['skipped'] as $table ) {
				$issues[] = self::skipped_table( $table, 'The exporter cannot quote this table name.', $state );
			}
		}

		if ( $halted ) {
			$context = isset( $tables[ $state['index'] ] ) ? $tables[ $state['index'] ] : 'database.sql';
			$halted  = $context . ' · ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC. ' . $halted;
		}

		$done = ! $halted && $state['index'] >= $total;
		return array(
			'cursor'    => $done || $halted ? '' : self::seal( 'cursor', $state ),
			'receipt'   => self::seal( 'report', array( 'run' => $state['run'], 'complete' => $done ) ),
			'nonce'     => wp_create_nonce( AI1WM_DEBUG_NONCE ),
			'complete'  => $done,
			'halted'    => $halted,
			'skipped'   => $state['skipped'],
			'total'     => $total + count( $catalog['skipped'] ),
			'completed' => $state['index'] + count( $catalog['skipped'] ),
			'current'   => isset( $tables[ $state['index'] ] ) ? $tables[ $state['index'] ] : '',
			'checked'   => $state['count'],
			'confirmed' => $state['hits'],
			'transient' => $state['other'],
			'extra'     => $catalog['extra'],
			'all'       => $state['all'],
			'mode'      => $state['mode'],
			'writes'    => $state['writes'],
			'splits'    => $state['splits'],
			'issues'    => $issues,
		);
	}

	/**
	 * Clear all continuation information before moving to another table.
	 */
	public static function reset_position( &$state ) {
		$state['row'] = 0;
		unset( $state['after'], $state['boundary'], $state['population'], $state['plan'] );
	}

	private static function skipped_table( $table, $message, &$state ) {
		++$state['skipped'];
		++$state['other'];
		return array(
			'table'    => $table,
			'position' => '—',
			'key'      => 'Skipped table',
			'repeated' => false,
			'time'     => gmdate( 'Y-m-d H:i:s' ),
			'token'    => '',
			'remove'   => false,
			'note'     => $message,
		);
	}

	/**
	 * Resume the original exporter after the last key. Keep the absolute row
	 * number for display and the local exporter offset for retry detection.
	 *
	 * @param Ai1wm_Debug_Database_Check_Client $client
	 * @param array $catalog
	 * @param array $state
	 * @param array $issues
	 */
	private static function exact_step( $client, $catalog, &$state, &$issues ) {
		$tables = $catalog['tables'];
		$start  = $state['index'];
		$table  = $tables[ $start ];
		$count  = $state['count'];
		$base   = 0;
		$plan   = null;
		if ( $state['row'] ) {
			$plan  = $client->batch_plan( $table );
			$after = $client->resume_condition( $plan, $state );
			if ( '' !== $after ) {
				$client->set_table_where_query( $table, '(' . $plan['where'] . ') AND ' . $after );
				$base         = $state['row'];
				$state['row'] = 0;
			}
		}

		$file    = new Ai1wm_Debug_Database_Check_File();
		$bytes   = 0;
		$initial = $state['row'];
		$timeout = function () use ( $file, &$state, $start, $initial ) {
			// A full page must resume from a verified boundary.
			$full_page = $state['row'] >= AI1WM_MAX_SELECT_RECORDS + ( $state['index'] === $start ? $initial : 0 );
			return $full_page || $file->size() >= 16 * 1024 * 1024 ? -1 : 0.7;
		};
		add_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
		$retry = 0;
		try {
			$before = array( $state['index'], $state['row'] );
			try {
				$finished = $client->run_export( $file->path(), $bytes, $state['index'], $state['row'], $state['count'] );
				if ( $bytes <= 0 || $file->size() !== $bytes || ( $finished && $state['index'] !== count( $tables ) )
					|| $before === array( $state['index'], $state['row'] ) ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'Temporary database output was incomplete. Check storage and server limits.' );
				}
			} catch ( Ai1wm_Not_Writable_Exception $error ) {
				// Drop the original exception trace before removing the export file.
				unset( $error );
				$failed_table = isset( $tables[ $state['index'] ] ) ? $tables[ $state['index'] ] : null;
				$failed       = $failed_table ? $client->failed_insert( $failed_table, $state['row'] ) : null;
				if ( ! $failed ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'A header, schema or transaction write failed. No individual row was identified.' );
				}
				list( $row, $insert ) = $failed;
				$repeated             = self::rejected_again( $insert );
				$retry                = 1;
				$at                   = $state;
				if ( $start === $state['index'] ) {
					$at['row'] += $base;
				}
				$issues[] = Ai1wm_Debug_Database_Check_Rows::describe_row( $client, $at, $catalog, $failed_table, $row, $insert, $repeated );
				++$state[ $repeated ? 'hits' : 'other' ];
				++$state['row'];
				++$state['count'];
			}
		} catch ( Throwable $error ) {
			remove_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
			$file->close();
			throw $error;
		}
		remove_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
		$state['writes'] += $state['count'] - $count + $retry;
		$file->close();

		if ( $start !== $state['index'] ) {
			$plan = null;
			unset( $state['population'] );
		} else {
			$state['row'] += $base;
		}
		if ( $state['row'] && isset( $tables[ $state['index'] ] ) ) {
			if ( null === $plan ) {
				$plan = $client->batch_plan( $tables[ $state['index'] ] );
			}
			$client->remember_position( $state, $plan );
			if ( isset( $state['boundary'] ) ) {
				$client->verify_population( $plan, $state );
			}
		} else {
			self::reset_position( $state );
		}
	}
}
