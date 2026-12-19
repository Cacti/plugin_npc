<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/livestatus.php: address validation, the LQL
 * builder and the client against a stand-in server (support/fake-livestatus.php)
 * on a real Unix or TCP socket.
 */

require_once __DIR__ . '/support/livestatus.php';

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/livestatus.php';
});

afterEach(function () {
	npc_fake_livestatus_stop();
});

it('accepts socket paths and host:port addresses', function (string $address, array $expected) {
	expect(npc_livestatus_parse_address($address))->toBe($expected);
	expect(npc_livestatus_validate_address($address))->toBe($address);
})->with(array(
	'socket path'     => array('/var/cache/naemon/live', array('type' => 'unix', 'path' => '/var/cache/naemon/live')),
	'host name'       => array('nagios.example.com:6557', array('type' => 'tcp', 'host' => 'nagios.example.com', 'port' => 6557)),
	'IPv4'            => array('192.0.2.10:6557', array('type' => 'tcp', 'host' => '192.0.2.10', 'port' => 6557)),
	'IPv6'            => array('[2001:db8::10]:6557', array('type' => 'tcp', 'host' => '[2001:db8::10]', 'port' => 6557)),
	'highest port'    => array('localhost:65535', array('type' => 'tcp', 'host' => 'localhost', 'port' => 65535)),
));

it('refuses addresses that are not a socket path or host:port', function ($address) {
	expect(npc_livestatus_parse_address($address))->toBeNull();
	expect(npc_livestatus_validate_address($address))->toBeFalse();
	expect(fn () => new NpcLivestatusClient($address))->toThrow(NpcLivestatusException::class);
})->with(array(
	'relative path'     => array('var/cache/naemon/live'),
	'parent segment'    => array('/var/cache/../../etc/passwd'),
	'dot segment'       => array('/var/./live'),
	'trailing slash'    => array('/var/cache/'),
	'space in path'     => array('/var/cache/my live'),
	'new line'          => array("/var/live\nGET hosts"),
	'trailing new line' => array("localhost:6557\n"),
	'path and new line' => array("/var/live\n"),
	'path too long'     => array('/' . str_repeat('a', 107)),
	'port zero'         => array('localhost:0'),
	'port too high'     => array('localhost:65536'),
	'no port'           => array('localhost'),
	'port with letters' => array('localhost:65a'),
	'scheme'            => array('tcp://localhost:6557'),
	'IPv6 unbracketed'  => array('2001:db8::10:6557'),
	'bad IPv6'          => array('[2001:db8:::10]:6557'),
	'underscore host'   => array('bad_host:6557'),
	'hyphen first'      => array('-nagios:6557'),
	'not a string'      => array(array('localhost:6557')),
));

it('treats an empty address as not configured', function () {
	expect(npc_livestatus_validate_address(''))->toBe('');
	expect(npc_livestatus_validate_address('  '))->toBe('');
	expect(npc_livestatus_parse_address(''))->toBeNull();
});

it('accepts timeouts from 1 to 60 seconds only', function (string $value, $expected) {
	expect(npc_livestatus_validate_timeout($value))->toBe($expected);
})->with(array(
	'one'      => array('1', '1'),
	'sixty'    => array('60', '60'),
	'zero'     => array('0', false),
	'too long' => array('61', false),
	'negative' => array('-5', false),
	'decimal'  => array('2.5', false),
	'empty'    => array('', false),
	'text'     => array('ten', false),
	'new line' => array("10\n", false),
));

it('builds a GET query with the fixed output headers', function () {
	$query = NpcLql::get('services', array('host_name', 'description'), array(
		NpcLql::filter('state', '=', 2),
		NpcLql::filter('host_name', '~~', 'web'),
		NpcLql::header('Or', 2),
	), 50);

	expect($query)->toBe("GET services\nColumns: host_name description\nFilter: state = 2\nFilter: host_name ~~ web\nOr: 2\nLimit: 50\nOutputFormat: json\nColumnHeaders: off\nResponseHeader: fixed16\n\n");
});

it('leaves out the Columns and Limit lines when there are none', function () {
	expect(NpcLql::get('status', array()))->toBe("GET status\nOutputFormat: json\nColumnHeaders: off\nResponseHeader: fixed16\n\n");
	expect(NpcLql::stats('state', '=', 0))->toBe('Stats: state = 0');
	expect(NpcLql::filter('notes', '=', ''))->toBe('Filter: notes =');
});

it('refuses values that would end the line', function ($value) {
	expect(fn () => NpcLql::filter('host_name', '=', $value))->toThrow(NpcLivestatusException::class, 'Invalid Livestatus value');
})->with(array(
	'new line'        => array("web1\nCOMMAND [1] DISABLE_NOTIFICATIONS"),
	'carriage return' => array("web1\rAuthUser: admin"),
	'NUL'             => array("web1\0"),
	'too long'        => array(str_repeat('a', 4097)),
	'array'           => array(array('web1')),
));

it('refuses names, operators and headers it does not know', function (callable $build, string $message) {
	expect($build)->toThrow(NpcLivestatusException::class, $message);
})->with(array(
	'column with space'    => array(fn () => NpcLql::filter('host name', '=', 'x'), 'Invalid Livestatus name'),
	'column with new line' => array(fn () => NpcLql::filter("state\nGET", '=', 'x'), 'Invalid Livestatus name'),
	'column ending a line' => array(fn () => NpcLql::filter("state\n", '=', 'x'), 'Invalid Livestatus name'),
	'upper case table'     => array(fn () => NpcLql::get('Hosts', array()), 'Invalid Livestatus name'),
	'operator'             => array(fn () => NpcLql::filter('state', '= 1\nFilter: x', '1'), 'Invalid Livestatus operator'),
	'header'               => array(fn () => NpcLql::header('AuthUser', 'admin'), 'Invalid Livestatus header'),
	'header value'         => array(fn () => NpcLql::header('Or', "2\nGET hosts"), 'Invalid Livestatus value'),
	'raw line'             => array(fn () => NpcLql::get('hosts', array(), array("Filter: a = b\nGET x")), 'Invalid Livestatus line'),
));

it('reads a JSON answer over TCP and over a Unix socket', function (string $type) {
	$server = npc_fake_livestatus('ok', $type, '[["web1",0,1],["db1",1,1]]');
	$client = new NpcLivestatusClient($server['address'], 5);

	$rows = $client->fetch('hosts', array('name', 'state', 'has_been_checked'), array(NpcLql::filter('state', '!=', 3)), 10);

	expect($rows)->toBe(array(
		array('name' => 'web1', 'state' => 0, 'has_been_checked' => 1),
		array('name' => 'db1', 'state' => 1, 'has_been_checked' => 1),
	));
	expect(npc_fake_requests($server))->toBe(array("GET hosts\nColumns: name state has_been_checked\nFilter: state != 3\nLimit: 10\nOutputFormat: json\nColumnHeaders: off\nResponseHeader: fixed16\n\n"));
})->with(array('tcp', 'unix'));

it('turns a bad answer into an exception', function (string $mode, string $message) {
	$server = npc_fake_livestatus($mode);
	$client = new NpcLivestatusClient($server['address'], 2, 1024);

	expect(fn () => $client->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, $message);
})->with(array(
	'error status'      => array('error', "Livestatus error 404: Invalid GET request, no such table 'nosuch'"),
	'malformed header'  => array('malformed', 'malformed response header'),
	'oversized answer'  => array('oversize', 'larger than 1024 bytes'),
	'truncated answer'  => array('truncated', 'closed the connection early'),
	'not JSON'          => array('notjson', 'not JSON'),
));

it('gives up on a server that does not answer within the timeout', function () {
	$server = npc_fake_livestatus('silent');
	$client = new NpcLivestatusClient($server['address'], 1);
	$start  = microtime(true);

	expect(fn () => $client->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'did not answer in time');
	expect(microtime(true) - $start)->toBeLessThan(3.0);
});

it('gives up on a server that answers too slowly to finish within the timeout', function () {
	$server = npc_fake_livestatus('trickle');
	$client = new NpcLivestatusClient($server['address'], 1);
	$start  = microtime(true);

	expect(fn () => $client->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'did not answer in time');
	expect(microtime(true) - $start)->toBeLessThan(3.0);
});

it('reports a server that closes the connection before taking the request', function () {
	$server = npc_fake_livestatus('close');
	$client = new NpcLivestatusClient($server['address'], 5);

	/* Larger than the socket buffers, so the write meets the closed connection */
	$lines = array_fill(0, 2000, NpcLql::filter('notes', '=', str_repeat('x', 4000)));

	expect(fn () => $client->fetch('hosts', array('name'), $lines))->toThrow(NpcLivestatusException::class, 'Unable to send the request to Livestatus');
});

it('refuses rows that do not match the requested columns', function () {
	$server = npc_fake_livestatus('ok', 'tcp', '[["web1"]]');

	expect(fn () => (new NpcLivestatusClient($server['address'], 2))->fetch('hosts', array('name', 'state')))->toThrow(NpcLivestatusException::class, 'does not match its columns');
});

it('reports a server that is not listening', function () {
	$listener = stream_socket_server('tcp://127.0.0.1:0');
	$address  = stream_socket_get_name($listener, false);
	fclose($listener);

	expect(fn () => (new NpcLivestatusClient($address, 2))->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'Unable to connect to Livestatus');
});

it('connects only to a socket, never to a file at the configured path', function () {
	$file = sys_get_temp_dir() . '/npc-ls-file-' . uniqid();
	file_put_contents($file, 'secret');

	expect(fn () => (new NpcLivestatusClient($file, 2))->fetch('hosts', array('name')))->toThrow(NpcLivestatusException::class, 'not a socket');
	expect(fn () => (new NpcLivestatusClient($file . '-missing', 2))->command('[1] ENABLE_NOTIFICATIONS'))->toThrow(NpcLivestatusException::class, 'not a socket');
	expect(file_get_contents($file))->toBe('secret');
});

it('sends an external command as one COMMAND line', function (string $type) {
	$server = npc_fake_livestatus('ok', $type);

	expect((new NpcLivestatusClient($server['address'], 2))->command('[1700000000] ADD_HOST_COMMENT;web1;1;ann;Disk; replaced'))->toBeTrue();

	for ($try = 0; $try < 50 && npc_fake_requests($server) === array(); $try++) {
		usleep(20000);
	}

	expect(npc_fake_requests($server))->toBe(array("COMMAND [1700000000] ADD_HOST_COMMENT;web1;1;ann;Disk; replaced\n\n"));
})->with(array('tcp', 'unix'));

it('refuses a command that is not one external command line', function ($command) {
	$server = npc_fake_livestatus('ok');

	expect(fn () => (new NpcLivestatusClient($server['address'], 2))->command($command))->toThrow(NpcLivestatusException::class, 'Invalid external command');
	expect(npc_fake_requests($server))->toBe(array());
})->with(array(
	'second line'       => array("[1] ENABLE_NOTIFICATIONS\nCOMMAND [1] DISABLE_NOTIFICATIONS"),
	'carriage return'   => array("[1] ADD_HOST_COMMENT;web1;1;a;b\rGET hosts"),
	'no timestamp'      => array('ENABLE_NOTIFICATIONS'),
	'trailing new line' => array("[1] ENABLE_NOTIFICATIONS\n"),
	'lower case name'   => array('[1] enable_notifications'),
	'not a string'      => array(null),
));
