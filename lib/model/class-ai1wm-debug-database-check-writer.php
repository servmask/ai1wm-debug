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
 * Write complete SQL statements and split only groups that fail.
 */
class Ai1wm_Debug_Database_Check_Writer {

	private $file;
	private $handle;
	private $size  = 0;
	public $bytes  = 0;
	public $writes = 0;
	public $splits = 0;

	/**
	 * Append SQL and account for successfully written bytes
	 *
	 * @param  string $text
	 */
	public function write( $text ) {
		if ( ! $this->handle ) {
			$this->file   = new Ai1wm_Debug_Database_Check_File();
			$this->handle = ai1wm_open( $this->file->path(), 'cb' );
			$this->size   = 0;
		}
		ai1wm_write( $this->handle, $text );
		$this->size  += strlen( $text );
		$this->bytes += strlen( $text );
	}

	/**
	 * Check that the file size matches the successful writes and remove it
	 */
	public function close() {
		if ( ! $this->file ) {
			return;
		}
		$complete = true;
		if ( $this->handle ) {
			$flushed  = @fflush( $this->handle );
			$closed   = ai1wm_close( $this->handle );
			$complete = $flushed && $closed && $this->file->size() === $this->size;
		}
		$this->handle = null;
		$this->file->close();
		$this->file = null;
		if ( ! $complete ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Temporary output was incomplete. Check available storage and filesystem limits.' );
		}
	}

	/**
	 * Split failed groups and return the number of rows checked before the report limit
	 *
	 * @param  array $lines
	 * @param  array $failures
	 * @param  int $limit
	 * @param  int $base
	 * @return int
	 */
	public function test( $lines, &$failures, $limit, $base = 0 ) {
		$count = count( $lines );
		++$this->writes;
		try {
			$this->write( 1 === $count ? $lines[0] : implode( '', $lines ) );
			return $count;
		} catch ( Ai1wm_Not_Writable_Exception $error ) {
			// Retry on a fresh file. A short write, missing file or quota error must stop the check.
			$this->close();
		}
		if ( 1 === $count ) {
			$failures[ $base ] = 1;
			return 1;
		}

		++$this->splits;
		$before = count( $failures );
		$half   = (int) floor( $count / 2 );
		$done   = $this->test( array_slice( $lines, 0, $half ), $failures, $limit, $base );
		if ( count( $failures ) >= $limit ) {
			return $done;
		}
		$done += $this->test( array_slice( $lines, $half ), $failures, $limit, $base + $half );
		if ( count( $failures ) === $before ) {
			// Only the combination failed. This is not evidence against any one record.
			$failures[ $base ] = $count;
		}
		return $done;
	}
}
