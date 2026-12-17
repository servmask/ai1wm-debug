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

class Ai1wm_Debug_Database_Check_Batch {

	const MAX_BYTES  = 262144;
	const MAX_ISSUES = 16;

	private $client;
	private $catalog;
	private $writer;
	private $state;
	private $deadline;
	private $issues  = array();
	private $pending = array();

	/**
	 * Start a time-limited batch with the current scan position
	 *
	 * @param  Ai1wm_Debug_Database_Check_Client $client
	 * @param  array $catalog
	 * @param  array $state
	 */
	public function __construct( $client, $catalog, &$state ) {
		$this->client   = $client;
		$this->catalog  = $catalog;
		$this->state    =& $state;
		$this->writer   = new Ai1wm_Debug_Database_Check_Writer();
		$this->deadline = microtime( true ) + 0.7;
	}

	/**
	 * Check groups of INSERT statements until the current request reaches a limit
	 *
	 * @param array $issues Findings collected before any later error
	 */
	public function run( &$issues ) {
		$state        =& $this->state;
		$this->issues =& $issues;
		try {
			$this->writer->write( $this->client->export_header() );
			do {
				$table = $this->catalog['tables'][ $state['index'] ];
				if ( 0 === $state['row'] ) {
					foreach ( $this->client->table_header( $table ) as $part ) {
						$this->writer->write( $part );
					}
				}
				if ( ! $this->client->is_view( $table ) ) {
					$plan = $this->client->batch_plan( $table );
					while ( ! $this->page( $table, $plan ) ) {
						if ( $this->pause() ) {
							break 2;
						}
					}
					if ( $state['row'] % AI1WM_MAX_TRANSACTION_QUERIES ) {
						$this->writer->write( "COMMIT;\n" );
					}
				}
				++$state['index'];
				Ai1wm_Debug_Database_Check::reset_position( $state );
			} while ( isset( $this->catalog['tables'][ $state['index'] ] ) && ! $this->pause() );
		} catch ( Throwable $error ) {
			$this->finish();
			throw $error;
		}
		$this->finish();
	}

	private function finish() {
		$this->state['writes'] += $this->writer->writes;
		$this->state['splits'] += $this->writer->splits;
		$this->writer->close();
	}

	private function pause() {
		return count( $this->issues ) + count( $this->pending ) >= self::MAX_ISSUES ||
			$this->writer->bytes >= 16 * 1024 * 1024 || microtime( true ) >= $this->deadline;
	}

	/**
	 * Read a page and release the unbuffered result before querying row metadata
	 *
	 * @param  string $table
	 * @param  array $plan
	 * @return boolean
	 */
	private function page( $table, $plan ) {
		$state  =& $this->state;
		$limit  = max( 1, min( 1000, (int) AI1WM_MAX_SELECT_RECORDS ) );
		$query  = $plan['query'];
		$offset = $state['row'];
		$after  = $this->client->resume_condition( $plan, $state );
		if ( '' !== $after ) {
			$query .= ' AND ' . $after;
			$offset = 0;
		}
		$query .= ' ORDER BY ' . $plan['order'] . ' LIMIT ' . (int) $offset . ', ' . $limit;
		$result = $this->client->query( $query, MYSQLI_USE_RESULT );
		$rows   = $lines = array();
		$bytes  = $read = 0;
		$end    = false;
		try {
			while ( true ) {
				$row = $this->client->fetch_assoc( $result );
				if ( ! is_array( $row ) ) {
					if ( false === $row || $this->client->errno() ) {
						throw new Ai1wm_Debug_Database_Check_Exception( 'The database read was interrupted. Start a fresh check.' );
					}
					if ( ! $lines || $this->flush( $plan, $rows, $lines ) ) {
						$end = $read < $limit;
					}
					break;
				}
				++$read;
				$line = $this->client->format_insert( $plan['format'], $row );
				if ( $lines && ( $bytes + strlen( $line ) > self::MAX_BYTES ||
					0 === ( $state['row'] + count( $lines ) ) % AI1WM_MAX_TRANSACTION_QUERIES ) ) {
					if ( ! $this->flush( $plan, $rows, $lines ) || $this->pause() || $this->pending ) {
						break;
					}
					$lines = $rows = array();
					$bytes = 0;
				}
				$rows[]  = $row;
				$lines[] = $line;
				$bytes  += strlen( $line );
			}
		} catch ( Throwable $error ) {
			$this->client->free_result( $result );
			throw $error;
		}
		$this->client->free_result( $result );
		$this->report( $table );
		if ( ! $end && isset( $state['boundary'] ) && ! isset( $state['population'] ) ) {
			$this->client->verify_population( $plan, $state );
		}
		return $end;
	}

	private function flush( $plan, $rows, $lines ) {
		$state =& $this->state;
		if ( 0 === $state['row'] % AI1WM_MAX_TRANSACTION_QUERIES ) {
			$this->writer->write( "START TRANSACTION;\n" );
		}
		$failures = array();
		$done     = $this->writer->test( $lines, $failures, self::MAX_ISSUES - count( $this->issues ) );
		foreach ( $failures as $index => $length ) {
			$this->pending[] = array( $state['row'] + $index, $length, $rows[ $index ], $lines[ $index ] );
		}
		$state['row']   += $done;
		$state['count'] += $done;
		$this->client->remember_position( $state, $plan, $rows[ $done - 1 ] );
		if ( 0 === $state['row'] % AI1WM_MAX_TRANSACTION_QUERIES ) {
			$this->writer->write( "COMMIT;\n" );
		}
		return $done === count( $lines );
	}

	private function report( $table ) {
		$meta = null;
		foreach ( $this->pending as $pending ) {
			list( $offset, $length, $row, $insert ) = $pending;
			if ( $length > 1 ) {
				$this->issues[] = array(
					'table'    => $table,
					'position' => $offset + 1,
					'key'      => 'Rows ' . ( $offset + 1 ) . '–' . ( $offset + $length ),
					'repeated' => false,
					'time'     => gmdate( 'Y-m-d H:i:s' ),
					'token'    => '',
					'remove'   => false,
					'note'     => 'This group failed but both halves passed. Run a row-by-row check.',
				);
				++$this->state['other'];
				continue;
			}
			++$this->writer->writes;
			$repeated       = Ai1wm_Debug_Database_Check::rejected_again( $insert );
			$at             = $this->state;
			$at['row']      = $offset;
			$this->issues[] = Ai1wm_Debug_Database_Check_Rows::describe_row( $this->client, $at, $this->catalog, $table, $row, $insert, $repeated, $meta );
			++$this->state[ $repeated ? 'hits' : 'other' ];
		}
		$this->pending = array();
	}
}
