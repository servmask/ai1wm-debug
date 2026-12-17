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
 * Private temporary output in the exporter's storage directory.
 */
class Ai1wm_Debug_Database_Check_File {

	private $dir;
	private $path;

	/**
	 * Create a private file on the same storage volume as database exports
	 */
	public function __construct() {
		$base = realpath( AI1WM_STORAGE_PATH );
		if ( false === $base || 'database.sql' !== AI1WM_DATABASE_NAME ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The All-in-One WP Migration storage directory is unavailable.' );
		}
		$this->dir = $base . DIRECTORY_SEPARATOR . 'dbcheck-' . Ai1wm_Debug_Security::generate_random_hex( 48 );
		if ( ! @mkdir( $this->dir, 0700 ) ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'Cannot create the temporary export directory. Check storage permissions and free space.' );
		}
		$this->path = $this->dir . DIRECTORY_SEPARATOR . AI1WM_DATABASE_NAME;
		register_shutdown_function( array( $this, 'discard' ) );
		$handle = @fopen( $this->path, 'xb' );
		if ( false === $handle ) {
			$this->discard();
			throw new Ai1wm_Debug_Database_Check_Exception( 'Cannot open database.sql. Check storage permissions and free space.' );
		}
		@fclose( $handle );
		if ( ! @chmod( $this->path, 0600 ) ) {
			$this->discard();
			throw new Ai1wm_Debug_Database_Check_Exception( 'Could not make the temporary database file private.' );
		}
	}

	/**
	 * Get the private database.sql path
	 *
	 * @return string
	 */
	public function path() {
		return $this->path;
	}

	/**
	 * Get the current file size without using cached metadata
	 *
	 * @return int|false
	 */
	public function size() {
		clearstatcache( true, $this->path );
		return @filesize( $this->path );
	}

	/**
	 * Remove the temporary file and directory, including on shutdown
	 *
	 * @return boolean
	 */
	public function discard() {
		if ( ! $this->dir ) {
			return true;
		}
		@unlink( $this->path );
		if ( @rmdir( $this->dir ) || ! is_dir( $this->dir ) ) {
			$this->dir = null;
			return true;
		}
		return false;
	}

	/**
	 * Report any failure to remove the temporary output
	 */
	public function close() {
		if ( ! $this->discard() ) {
			throw new Ai1wm_Debug_Database_Check_Exception( 'The temporary write check could not be cleaned up. Check the dbcheck directory in AI1WM storage.' );
		}
	}
}
