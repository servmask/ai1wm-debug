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

// Controllers
require_once AI1WM_DEBUG_CONTROLLER_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-main-controller.php';

require_once AI1WM_DEBUG_CONTROLLER_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-ajax-controller.php';

// Models
require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-config.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-security.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-environment.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-filesystem.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-database.php';

// Database export checks run only in single-site admin AJAX requests.
if ( defined( 'DOING_AJAX' ) && DOING_AJAX && ! is_multisite() && PHP_VERSION_ID >= 70400 ) {
	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-exception.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-table-exception.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-file.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-writer.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-batch.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check-rows.php';

	require_once AI1WM_DEBUG_MODEL_PATH .
		DIRECTORY_SEPARATOR .
		'class-ai1wm-debug-database-check.php';
}

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-plugins.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-logs.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-logger.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-filters.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-operations.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-schedules.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-report.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-access.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-audit.php';

require_once AI1WM_DEBUG_MODEL_PATH .
	DIRECTORY_SEPARATOR .
	'class-ai1wm-debug-markdown.php';
