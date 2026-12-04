<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Test helper: a stand-in Livestatus server for the client tests.
 *
 * Usage: php fake-livestatus.php <listen> <mode> <dir>
 *
 * <listen> is unix:///path or tcp://127.0.0.1:0. The server writes the
 * address it listens on to <dir>/address, appends every request it reads to
 * <dir>/requests and answers according to <mode>:
 *
 *   ok          200 with the body in <dir>/body-<table> if there is one,
 *               else <dir>/body
 *   error       400 with a message
 *   malformed   a header that is not fixed16
 *   oversize    a header announcing 50 MB
 *   truncated   a header announcing 100 bytes, then 10 bytes and close
 *   silent      no answer at all
 *   notjson     200 with a body that is not JSON
 *   close       close the connection without reading the request
 *   trickle     a header announcing 100 bytes, then one byte every 50 ms
 *   raw         the bytes of <dir>/body, exactly as they are, header included
 *   delayed     as ok, but only after 0.6 seconds
 *
 * It runs until it is terminated.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

list(, $listen, $mode, $dir) = $argv;

$server = stream_socket_server($listen, $errno, $error);

if ($server === false) {
	fwrite(STDERR, $error . "\n");
	exit(1);
}

file_put_contents($dir . '/address', stream_socket_get_name($server, false));

while (true) {
	$client = @stream_socket_accept($server, 60);

	if ($client === false) {
		continue;
	}

	if ($mode === 'close') {
		fclose($client);
		continue;
	}

	$request = '';

	while (!feof($client) && strpos($request, "\n\n") === false) {
		$chunk = fread($client, 8192);

		if ($chunk === false || $chunk === '') {
			break;
		}

		$request .= $chunk;
	}

	file_put_contents($dir . '/requests', $request . "\x1e", FILE_APPEND);

	if (strncmp($request, 'COMMAND ', 8) === 0) {
		fclose($client);
		continue;
	}

	switch ($mode) {
		case 'ok':
			$table = preg_match('/^GET (\w+)/', $request, $match) ? $match[1] : '';
			$body  = (string) file_get_contents(is_file($dir . '/body-' . $table) ? $dir . '/body-' . $table : $dir . '/body');
			fwrite($client, sprintf("200 %11d\n", strlen($body)) . $body);
			break;
		case 'delayed':
			usleep(600000);
			$body = (string) file_get_contents($dir . '/body');
			fwrite($client, sprintf("200 %11d\n", strlen($body)) . $body);
			break;
		case 'error':
			$body = "Invalid GET request, no such table 'nosuch'\n";
			fwrite($client, sprintf("404 %11d\n", strlen($body)) . $body);
			break;
		case 'malformed':
			fwrite($client, "HTTP/1.0 200 OK\r\n\r\n[]");
			break;
		case 'oversize':
			fwrite($client, sprintf("200 %11d\n", 50000000) . '[[');
			sleep(5);
			break;
		case 'truncated':
			fwrite($client, sprintf("200 %11d\n", 100) . '[["web1",0');
			break;
		case 'silent':
			sleep(10);
			break;
		case 'trickle':
			fwrite($client, sprintf("200 %11d\n", 100));

			for ($i = 0; $i < 100 && @fwrite($client, '[') !== false; $i++) {
				usleep(50000);
			}

			break;
		case 'raw':
			fwrite($client, (string) file_get_contents($dir . '/body'));
			break;
		case 'notjson':
			fwrite($client, sprintf("200 %11d\n", 8) . 'not json');
			break;
	}

	fclose($client);
}
