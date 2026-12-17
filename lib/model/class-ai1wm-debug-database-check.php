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
	 * Sign a short-lived cursor or row reference
	 *
	 * @param  string $purpose
	 * @param  array $data
	 * @return string
	 */
	public static function seal( $purpose, $data ) {
		$json = json_encode( array( 'until' => time() + 2 * HOUR_IN_SECONDS, 'data' => $data ) );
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
		if ( empty( $decoded['until'] ) || $decoded['until'] < time() || ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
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
				'mode'   => isset( $input['mode'] ) && 'exact' === $input['mode'] ? 'exact' : 'batch',
				'writes' => 0,
				'splits' => 0,
				'run'    => Ai1wm_Debug_Security::generate_random_hex( 32 ),
				'all'    => isset( $input['scope'] ) && 'all' === $input['scope'],
				'index'  => 0,
				'row'    => 0,
				'count'  => 0,
				'hits'   => 0,
				'other'  => 0,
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
		try {
			try {
				if ( 'batch' === $state['mode'] ) {
					$scanner = new Ai1wm_Debug_Database_Check_Batch( $client, $catalog, $state );
					$issues  = $scanner->run();
				} else {
					$issues = self::exact_step( $client, $catalog, $state );
				}
			} catch ( Ai1wm_Quota_Exceeded_Exception $error ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'A partial write stopped the check. Check available disk space, quotas and filesystem limits.' );
			} catch ( Ai1wm_Not_Accessible_Exception $error ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'Cannot open the temporary database file. Check AI1WM storage permissions.' );
			} catch ( Ai1wm_Not_Writable_Exception $error ) {
				throw new Ai1wm_Debug_Database_Check_Exception( 'A header, schema or transaction write failed. No individual row was identified.' );
			}
		} catch ( Ai1wm_Debug_Database_Check_Exception $error ) {
			$context = isset( $tables[ $state['index'] ] ) ? $tables[ $state['index'] ] : 'database.sql';
			throw new Ai1wm_Debug_Database_Check_Exception( $context . ' · ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC. ' . $error->getMessage() );
		}
		$done = $state['index'] >= $total;
		return array(
			'cursor'    => $done ? '' : self::seal( 'cursor', $state ),
			'complete'  => $done,
			'total'     => $total,
			'completed' => $state['index'],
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
	 * Use the original export loop to identify one failed INSERT at a time
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $catalog
	 * @param  array $state
	 * @return array
	 */
	private static function exact_step( $client, $catalog, &$state ) {
		$tables  = $catalog['tables'];
		$total   = count( $tables );
		$count   = $state['count'];
		$file    = new Ai1wm_Debug_Database_Check_File();
		$bytes   = 0;
		$issue   = null;
		$timeout = function () use ( $file ) {
			return $file->size() >= 16 * 1024 * 1024 ? -1 : 0.7;
		};
		add_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
		try {
			$before = array( $state['index'], $state['row'] );
			try {
				$finished = $client->run_export( $file->path(), $bytes, $state['index'], $state['row'], $state['count'] );
				if ( $bytes <= 0 || $file->size() !== $bytes || ( $finished && $state['index'] !== $total ) ||
					$before === array( $state['index'], $state['row'] ) ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'Temporary database output was incomplete. Check storage and server limits.' );
				}
			} catch ( Ai1wm_Not_Writable_Exception $error ) {
				$table  = isset( $tables[ $state['index'] ] ) ? $tables[ $state['index'] ] : null;
				$failed = $table ? $client->failed_insert( $table, $state['row'] ) : null;
				if ( ! $failed ) {
					throw new Ai1wm_Debug_Database_Check_Exception( 'A header, schema or transaction write failed. No individual row was identified.' );
				}
				list( $row, $insert ) = $failed;
				$repeated             = self::rejected_again( $insert );
				$issue                = Ai1wm_Debug_Database_Check_Rows::describe_row( $client, $state, $catalog, $table, $row, $insert, $repeated );
				if ( $repeated ) {
					++$state['hits'];
				} else {
					++$state['other'];
				}
				// Only the disposable test advances. No changes to any backup or the source database.
				++$state['row'];
				++$state['count'];
			}
		} catch ( Throwable $error ) {
			remove_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
			$file->close();
			throw $error;
		}
		remove_filter( 'ai1wm_completed_timeout', $timeout, PHP_INT_MAX );
		$file->close();
		$state['writes'] += $state['count'] - $count + ( $issue ? 1 : 0 );
		return $issue ? array( $issue ) : array();
	}
}
