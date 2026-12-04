<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Pins the exact output and the limits of the LQL builder and of the
 * Livestatus client: the values at both sides of every bound, the bytes put on
 * the wire and the error text a user is shown.
 */

require_once __DIR__ . '/support/livestatus.php';

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/livestatus.php';
});

afterEach(function () {
	npc_fake_livestatus_stop();
});

/** A fixed16 response header: three digit status, then the length. */
function npc_ls_header($status, $length) {
	return sprintf('%s %11d' . "\n", $status, $length);
}

it('hands numbers to the query as strings', function () {
	expect(NpcLql::value(5))->toBe('5');
	expect(NpcLql::value(-2))->toBe('-2');
	expect(NpcLql::value(1.5))->toBe('1.5');
	expect(NpcLql::value(0))->toBe('0');
	expect(NpcLql::filter('state', '>=', 2))->toBe('Filter: state >= 2');
});

it('accepts a value of 4096 bytes and refuses one of 4097', function () {
	expect(NpcLql::value(str_repeat('a', 4096)))->toBe(str_repeat('a', 4096));
	expect(fn () => NpcLql::value(str_repeat('a', 4097)))->toThrow(NpcLivestatusException::class, 'Invalid Livestatus value');
});

it('refuses a value that is neither a string nor a number', function ($value) {
	expect(fn () => NpcLql::value($value))->toThrow(NpcLivestatusException::class);
})->with(array('null' => array(null), 'array' => array(array('a')), 'bool' => array(true)));

it('leaves the value out of a condition when it is empty', function () {
	expect(NpcLql::filter('comment', '=', ''))->toBe('Filter: comment =');
	expect(NpcLql::stats('state', '=', 0))->toBe('Stats: state = 0');
});

it('checks every column name in a query', function () {
	expect(fn () => NpcLql::get('hosts', array('name', 'Bad Column')))->toThrow(NpcLivestatusException::class, 'Invalid Livestatus name');
	expect(fn () => NpcLql::get('hosts', array('name', "x\nGET")))->toThrow(NpcLivestatusException::class, 'Invalid Livestatus name');
});

it('turns the limit into a whole number before it decides on a Limit line', function ($limit, $expected) {
	expect(NpcLql::get('hosts', array('name'), array(), $limit))->toBe("GET hosts\nColumns: name\n" . $expected . "OutputFormat: json\nColumnHeaders: off\nResponseHeader: fixed16\n\n");
})->with(array(
	'zero'          => array(0, ''),
	'one'           => array(1, "Limit: 1\n"),
	'numeric text'  => array('25', "Limit: 25\n"),
	'text'          => array('abc', ''),
	'fraction'      => array(2.7, "Limit: 2\n"),
	'negative'      => array(-3, ''),
));

it('clamps the timeout to 1 to 60 seconds and the answer size to at least 16 bytes', function ($timeout, $max, $expectedTimeout, $expectedMax) {
	$client = new NpcLivestatusClient('localhost:6557', $timeout, $max);
	$read   = function ($name) use ($client) {
		$property = new ReflectionProperty(NpcLivestatusClient::class, $name);

		return $property->getValue($client);
	};

	expect($read('timeout'))->toBe($expectedTimeout);
	expect($read('maxBytes'))->toBe($expectedMax);
})->with(array(
	'both at the floor'    => array(1, 16, 1, 16),
	'below the floor'      => array(0, 15, 1, 16),
	'above the floor'      => array(2, 17, 2, 17),
	'at the ceiling'       => array(60, 100, 60, 100),
	'one over the ceiling' => array(61, 100, 60, 100),
	'far over'             => array(5000, 100, 60, 100),
	'numeric text'         => array('7', '2048', 7, 2048),
));

it('accepts a header only when it is exactly sixteen bytes in the fixed16 form', function (string $answer, string $message) {
	$server = npc_fake_livestatus('raw', 'tcp', $answer);

	expect(fn () => (new NpcLivestatusClient($server['address'], 2, 1000))->query("GET hosts\n\n"))->toThrow(NpcLivestatusException::class, $message);
})->with(array(
	'something in front'    => array('X200   12345678' . "\n" . '[]', 'malformed response header'),
	'something behind'      => array('200 123456789' . "\nab", 'malformed response header'),
	'no space after status' => array('200' . str_repeat('1', 12) . "\n" . '[]', 'malformed response header'),
));

it('takes an answer of exactly the largest size and refuses one byte more', function () {
	$body   = '[' . str_repeat('1,', 48) . '12]';
	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(200, strlen($body)) . $body);

	expect(strlen($body))->toBe(100);
	expect(count((new NpcLivestatusClient($server['address'], 2, 100))->query("GET hosts\n\n")))->toBe(49);

	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(200, 101) . $body . ' ');

	expect(fn () => (new NpcLivestatusClient($server['address'], 2, 100))->query("GET hosts\n\n"))->toThrow(NpcLivestatusException::class, 'larger than 100 bytes');
});

it('reads an answer that arrives in several chunks and stops at the announced length', function () {
	$body   = '[' . implode(',', array_fill(0, 40000, 12345)) . ']';
	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(200, strlen($body)) . $body . str_repeat('x', 70000));

	expect(strlen($body))->toBeGreaterThan(200000);

	$rows = (new NpcLivestatusClient($server['address'], 5))->query("GET hosts\n\n");

	expect(count($rows))->toBe(40000);
	expect($rows[39999])->toBe(12345);
});

it('shows the status and a trimmed message of at most 200 characters', function () {
	$text   = "  no\ttable \n here \n";
	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(404, strlen($text)) . $text);

	expect(fn () => (new NpcLivestatusClient($server['address'], 2))->query("GET x\n\n"))->toThrow(NpcLivestatusException::class, 'Livestatus error 404: no table   here');

	$long   = str_repeat('a', 150) . ' ' . str_repeat('b', 150);
	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(500, strlen($long)) . $long);

	try {
		(new NpcLivestatusClient($server['address'], 2))->query("GET x\n\n");
		$message = '';
	} catch (NpcLivestatusException $e) {
		$message = $e->getMessage();
	}

	expect($message)->toBe('Livestatus error 500: ' . substr($long, 0, 200));
	expect(strlen($message))->toBe(strlen('Livestatus error 500: ') + 200);
});

it('trims the message of an error answer before it cuts it', function () {
	$body   = str_repeat(' ', 10) . str_repeat('c', 195);
	$server = npc_fake_livestatus('raw', 'tcp', npc_ls_header(400, strlen($body)) . $body);

	expect(fn () => (new NpcLivestatusClient($server['address'], 2))->query("GET x\n\n"))->toThrow(NpcLivestatusException::class, 'Livestatus error 400: ' . str_repeat('c', 195));
});

it('says why a connection failed without letting PHP print a warning', function () {
	$listener = stream_socket_server('tcp://127.0.0.1:0');
	$address  = stream_socket_get_name($listener, false);
	fclose($listener);

	$sentinel = function () {
		return false;
	};
	$display  = ini_set('display_errors', '1');
	set_error_handler($sentinel);
	ob_start();

	try {
		(new NpcLivestatusClient($address, 2))->query("GET hosts\n\n");
		$message = '';
	} catch (NpcLivestatusException $e) {
		$message = $e->getMessage();
	}

	$printed = ob_get_clean();
	$active  = set_error_handler(null);
	restore_error_handler();
	restore_error_handler();
	ini_set('display_errors', (string) $display);

	expect($printed)->toBe('');
	expect($active)->toBe($sentinel);
	expect($message)->toMatch('/^Unable to connect to Livestatus: \S.*$/');
});

it('sends a command with an accepted line and no more than the line', function () {
	$server = npc_fake_livestatus('ok', 'tcp');

	expect((new NpcLivestatusClient($server['address'], 2))->command('[12] DISABLE_NOTIFICATIONS'))->toBeTrue();
	for ($try = 0; $try < 50 && npc_fake_requests($server) === array(); $try++) {
		usleep(20000);
	}

	expect(npc_fake_requests($server))->toBe(array("COMMAND [12] DISABLE_NOTIFICATIONS\n\n"));
});

it('waits for a slow answer for as long as the timeout allows', function () {
	$server = npc_fake_livestatus('delayed', 'tcp', '[["web1"]]');
	$client = new NpcLivestatusClient($server['address'], 3);
	$start  = microtime(true);

	expect($client->fetch('hosts', array('name')))->toBe(array(array('name' => 'web1')));

	// The server holds its answer back for 0.6 s; an immediate answer means the mode is not delayed.
	expect(microtime(true) - $start)->toBeGreaterThan(0.5);
});

it('waits for a server that stays silent for the whole timeout and not for much longer', function () {
	$server = npc_fake_livestatus('silent');
	$client = new NpcLivestatusClient($server['address'], 1);
	$start  = microtime(true);

	set_error_handler(function ($no, $text) {
		throw new ErrorException($text, 0, $no);
	});

	try {
		expect(fn () => $client->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'did not answer in time');
	} finally {
		restore_error_handler();
	}

	$elapsed = microtime(true) - $start;

	expect($elapsed)->toBeGreaterThan(0.9);
	expect($elapsed)->toBeLessThan(3.0);
});

it('prints no warning when the connection is refused, even with errors displayed', function () {
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$name   = stream_socket_get_name($socket, false);
	fclose($socket);

	$client = new NpcLivestatusClient($name, 2);
	$level  = error_reporting(E_ALL);
	$show   = ini_set('display_errors', '1');

	ob_start();

	try {
		expect(fn () => $client->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'Unable to connect to Livestatus');
	} finally {
		$printed = ob_get_clean();
		ini_set('display_errors', (string) $show);
		error_reporting($level);
	}

	expect($printed)->toBe('');
});

it('accepts a plain Livestatus name and refuses any other', function () {
	expect(NpcLql::name('host_name'))->toBe('host_name');
	expect(fn () => NpcLql::name('host name'))->toThrow(NpcLivestatusException::class);
});
