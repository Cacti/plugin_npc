<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('NpcController has no csvOutput() method', function () {
	// csvOutput() looped over an undefined variable, had no callers and was
	// not reachable through npc.php's action allowlist, so it was removed.
	$src = (string) file_get_contents(dirname(__DIR__, 2) . '/controllers/controller.php');

	expect($src)->not->toMatch('/function\s+csvOutput\s*\(/');
});

test('tests/E2E/support/server.php does not call deprecated curl_close()', function () {
	$src = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/E2E/support/server.php');

	expect($src)->not->toMatch('/\bcurl_close\s*\(/');
});
