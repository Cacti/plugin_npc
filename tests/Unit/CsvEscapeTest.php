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

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
});

/*
 * csvOutput() looped over an undefined variable, had no callers and was not
 * reachable through npc.php's action allowlist. Removing it also removed a
 * fputcsv() call without an escape argument, deprecated since PHP 8.4.
 */
test('NpcController no longer offers the dead csvOutput() method', function () {
	expect(class_exists(Controller::class))->toBeTrue();
	expect(method_exists(Controller::class, 'csvOutput'))->toBeFalse();
});

/*
 * PHP 8.5 deprecates curl_close(), which the end-to-end HTTP helper used to
 * call after every request. The helper is run in a child process whose error
 * handler is installed first, against a built-in server, and the deprecations
 * the request raised come back as JSON.
 */
test('the end-to-end HTTP helper makes a request without raising a deprecation', function () {
	if (!function_exists('curl_init')) {
		$this->markTestSkipped('The curl extension is required.');
	}

	$listener = stream_socket_server('tcp://127.0.0.1:0');
	$port     = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
	fclose($listener);

	$router = tempnam(sys_get_temp_dir(), 'npc-router-');
	file_put_contents($router, "<?php\nheader('Location: /elsewhere');\nprint 'hello';\n");
	$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes);

	try {
		// Wait for the server to listen; a refused probe is expected while it starts.
		set_error_handler(static fn (): bool => true);

		for ($attempt = 0; $attempt < 50; $attempt++) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1, STREAM_CLIENT_CONNECT);

			if (is_resource($probe)) {
				fclose($probe);

				break;
			}

			usleep(100000);
		}

		restore_error_handler();

		$script = <<<'PHP'
			[, $root, $port] = $argv;
			$raised = [];
			set_error_handler(static function (int $number, string $text) use (&$raised): bool {
				$raised[] = $text;

				return true;
			});
			require $root . '/tests/E2E/support/server.php';
			$jar    = tempnam(sys_get_temp_dir(), 'npc-jar-');
			$result = npc_http(['base' => 'http://127.0.0.1:' . $port], 'GET', '/', [], $jar, 'deprecation-check');
			unlink($jar);
			print json_encode(compact('raised', 'result'));
			PHP;
		$process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=0', '-r', $script, dirname(__DIR__, 2), (string) $port],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
	} finally {
		proc_terminate($server);
		proc_close($server);
		unlink($router);
	}

	$run = json_decode($out, true);

	expect($run)->toBeArray($err . $out);
	expect($run['raised'])->toBe([]);
	expect($run['result']['body'])->toBe('hello');
	expect($run['result']['location'])->toBe('/elsewhere');
});
