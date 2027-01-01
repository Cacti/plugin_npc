<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Real requests against the real Cacti the plugin is installed in: PHP's
 * built-in web server, Cacti's own login, sessions, realm checks and CSRF
 * token check, and the Cacti database.
 *
 * The tests create four users with different realms, a handful of rows in the
 * NPC tables and two settings, and remove them again afterwards. The Nagios
 * command file is a temporary file. cacti.log is cut back to its length from
 * before the run, so a warning provoked on purpose does not fail the
 * workflow's log check.
 *
 * Skipped, with the reason, when there is no database, the plugin is not
 * enabled, or the Cacti log cannot be written (the workflow's install step
 * leaves it owned by root). Under CI a missing database is an error.
 */

require_once __DIR__ . '/support/harness.php';
require_once __DIR__ . '/support/server.php';
require_once dirname(__DIR__) . '/integration/support/database.php';

beforeAll(function () {
	$GLOBALS['npc_rs'] = array('skip' => null);
	$state             = &$GLOBALS['npc_rs'];
	$state['db']       = npc_db_connect();

	if ($state['db'] === null) {
		$state['skip'] = 'No test database is reachable.';

		if (getenv('CI') === 'true') {
			throw new RuntimeException($state['skip']);
		}

		return;
	}

	$db = $state['db'];

	if ($db->query("SHOW TABLES LIKE 'user_auth'")->rowCount() === 0 || $db->query("SELECT 1 FROM plugin_config WHERE directory = 'npc' AND status = 1")->rowCount() === 0) {
		$state['skip'] = 'Cacti is not installed with the npc plugin enabled in the test database.';

		return;
	}

	$log = $GLOBALS['config']['base_path'] . '/log/cacti.log';

	if (!extension_loaded('curl') || (file_exists($log) && !is_writable($log)) || (!file_exists($log) && !is_writable(dirname($log)))) {
		$state['skip'] = 'curl is missing or the Cacti log is not writable.';

		return;
	}

	$state['log']      = $log;
	$state['log_size'] = file_exists($log) ? filesize($log) : null;
	$state['server']   = npc_server_start();

	if ($state['server'] === null) {
		$state['skip'] = 'The built-in web server did not start.';

		return;
	}

	$realm = function ($file) use ($db) {
		$statement = $db->prepare('SELECT id + 100 FROM plugin_realms WHERE plugin = ? AND file = ?');
		$statement->execute(array('npc', $file));

		return (int) $statement->fetchColumn();
	};

	$grants = array(
		'viewer'    => array($realm('npc.php')),
		'nobody'    => array(1),
		'commander' => array($realm('npc.php'), $realm('npc1.php')),
		'admin'     => array($realm('npc.php'), $realm('npc1.php'), $realm('npc2.php'), 3, 2, 15),
	);

	$password          = bin2hex(random_bytes(8));
	$state['password'] = $password;
	$state['jars']   = array();
	$state['tokens'] = array();
	$state['users']  = array();

	foreach ($grants as $name => $realms) {
		$username = 'npc_e2e_' . $name;

		$db->prepare('DELETE FROM user_auth WHERE username = ?')->execute(array($username));
		npc_db_insert($db, 'user', array($username, password_hash($password, PASSWORD_DEFAULT), 0, '', '', 'on', ''));

		$id = (int) $db->lastInsertId();
		$state['users'][] = $id;

		foreach ($realms as $realm_id) {
			npc_db_insert($db, 'user_realm', array($realm_id, $id));
		}

		$state['jars'][$name] = npc_http_login($state['server'], $username, $password, 'login');

		if ($state['jars'][$name] === null) {
			$state['skip'] = 'Cacti did not accept the login of ' . $username . '.';

			return;
		}

		if (in_array($realm('npc.php'), $realms, true)) {
			$state['tokens'][$name] = npc_http_token($state['server'], $state['jars'][$name]);
		}
	}

	/* The Nagios command file and the settings that point to it. */
	$state['command_file'] = sys_get_temp_dir() . '/npc-e2e-cmd-' . uniqid();
	file_put_contents($state['command_file'], '');

	$state['settings'] = array();

	foreach (array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $state['command_file']) as $name => $value) {
		$old = $db->prepare('SELECT value FROM settings WHERE name = ?');
		$old->execute(array($name));
		$state['settings'][$name] = $old->fetchColumn();

		$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array($name, $value));
	}

	/* Rows the listings and the bulk comment deletion read. */
	npc_db_insert($db, 'object', array(9300, 99, 1, 'e2ehost', ''));
	npc_db_insert($db, 'comment', array(99, 9300, 'e2e comment', 'e2e'));

	foreach (array('2026-01-01 00:00:01' => 'old=1;1;2', '2026-01-01 00:00:02' => 'rta=0.5ms;100;200;0 pl=0%;20;60;0;100 bad=U') as $time => $perfdata) {
		npc_db_insert($db, 'host_check', array(99, 9400, $time, $perfdata));
	}

	for ($i = 0; $i < 1005; $i++) {
		npc_db_insert($db, 'log_entry', array(99, '2026-01-01 00:00:00', '2026-01-01 00:00:00', $i, 'e2e entry ' . $i));
	}
});

afterAll(function () {
	$state = &$GLOBALS['npc_rs'];

	if (isset($state['server'])) {
		npc_server_stop($state['server']);
	}

	$db = $state['db'] ?? null;

	if ($db !== null) {
		foreach ($state['users'] ?? array() as $id) {
			$db->prepare('DELETE FROM user_auth_realm WHERE user_id = ?')->execute(array($id));
			$db->prepare('DELETE FROM user_auth WHERE id = ?')->execute(array($id));
		}

		foreach ($state['settings'] ?? array() as $name => $old) {
			if ($old === false) {
				$db->prepare('DELETE FROM settings WHERE name = ?')->execute(array($name));
			} else {
				$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array($name, $old));
			}
		}

		$db->prepare('DELETE FROM npc_comments WHERE instance_id = ?')->execute(array(99));
		$db->prepare('DELETE FROM npc_objects WHERE object_id IN (?, ?)')->execute(array(9300, 9310));
		$db->prepare('DELETE FROM npc_hosts WHERE host_object_id = ?')->execute(array(9310));
		$db->prepare('DELETE FROM npc_hoststatus WHERE host_object_id = ?')->execute(array(9310));
		$db->prepare('DELETE FROM host WHERE npc_host_object_id = ?')->execute(array(9310));
		$db->prepare('DELETE FROM npc_logentries WHERE instance_id = ?')->execute(array(99));
		$db->prepare('DELETE FROM npc_hostchecks WHERE instance_id = ?')->execute(array(99));
		$db->prepare('DELETE FROM data_input WHERE name LIKE ?')->execute(array('NPC - Perfdata - e2e%'));
		$db->prepare('DELETE FROM host WHERE description LIKE ?')->execute(array('e2e import%'));
	}

	if (isset($state['log']) && $state['log_size'] !== null && file_exists($state['log'])) {
		$handle = fopen($state['log'], 'r+');
		ftruncate($handle, $state['log_size']);
		fclose($handle);
	}
});

beforeEach(function () {
	if ($GLOBALS['npc_rs']['skip'] !== null) {
		$this->markTestSkipped($GLOBALS['npc_rs']['skip']);
	}

	file_put_contents($GLOBALS['npc_rs']['command_file'], '');
});

/** One request as the named user ('' for nobody logged in). */
function npc_rs_request($user, $method, array $fields, $token = true) {
	$state = $GLOBALS['npc_rs'];
	$jar   = $user === '' ? sys_get_temp_dir() . '/npc-jar-' . uniqid() : $state['jars'][$user];

	if ($method !== 'GET' && $token === true && isset($state['tokens'][$user])) {
		$fields['__csrf_magic'] = $state['tokens'][$user];
	}

	return npc_http($state['server'], $method, 'plugins/npc/npc.php', $fields, $jar, 'real-server');
}

/** A failed CSRF check ends the session, so those tests log in again afterwards. */
function npc_rs_relogin($user) {
	$state = &$GLOBALS['npc_rs'];

	$state['jars'][$user]   = npc_http_login($state['server'], 'npc_e2e_' . $user, $state['password'], 'login');
	$state['tokens'][$user] = npc_http_token($state['server'], $state['jars'][$user]);
}

function npc_rs_commands() {
	return array_values(array_filter(explode("\n", (string) file_get_contents($GLOBALS['npc_rs']['command_file']))));
}

function npc_rs_json($response) {
	return json_decode($response['body'], true);
}

it('asks a visitor who is not logged in to log in', function (string $method, array $fields) {
	$response = npc_rs_request('', $method, $fields, false);

	expect($response['body'])->not->toContain('currentTab');
	expect(json_decode($response['body'], true))->toBeNull();
	expect(npc_rs_commands())->toBe(array());
})->with(array(
	'frame'          => array('GET', array('module' => 'layout', 'action' => 'drawFrame')),
	'listing'        => array('GET', array('module' => 'hosts', 'action' => 'getHosts')),
	'command'        => array('POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS')),
	'host import'    => array('POST', array('module' => 'sync', 'action' => 'import', 'p_description' => 'e2e import', 'p_ip' => '192.0.2.5', 'p_template_id' => '1')),
));

it('keeps a user without the NPC realm out', function (string $method, array $fields) {
	$response = npc_rs_request('nobody', $method, $fields, false);

	expect($response['body'])->not->toContain('currentTab');
	expect(json_decode($response['body'], true))->toBeNull();
	expect(npc_rs_commands())->toBe(array());
})->with(array(
	'frame'   => array('GET', array('module' => 'layout', 'action' => 'drawFrame')),
	'listing' => array('GET', array('module' => 'hosts', 'action' => 'getHosts')),
	'command' => array('POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS')),
));

it('shows the frame to a user with the NPC realm', function (string $tab, string $expected) {
	$response = npc_rs_request('viewer', 'GET', array('module' => 'layout', 'action' => 'drawFrame', 'tab' => $tab));

	expect($response['status'])->toBe(200);
	expect($response['body'])->toContain("currentTab:       '" . $expected . "'");
	expect($response['body'])->not->toContain('breakout');
})->with(array(
	'known tab'               => array('hosts', 'hosts'),
	'unknown tab'             => array('nonsense', 'dashboard'),
	'markup closing a script' => array('x</script><b>breakout</b>', 'dashboard'),
	'quote and statement'     => array("x';breakout();'", 'dashboard'),
));

it('opens the frame for every user who holds the NPC realm', function (string $user) {
	$response = npc_rs_request($user, 'GET', ['module' => 'layout', 'action' => 'drawFrame']);

	expect($response['status'])->toBe(200);
	expect($response['body'])->toContain("currentTab:       'dashboard'");
})->with(['viewer', 'commander', 'admin']);

it('answers a user without the NPC realm with the Cacti permission page', function () {
	$response = npc_rs_request('nobody', 'GET', ['module' => 'layout', 'action' => 'drawFrame']);

	expect($response['body'])->toContain('Permission Denied');
	expect($response['body'])->toContain('You are not permitted to access this section of Cacti.');
	expect($response['body'])->not->toContain('currentTab');
});

it('answers every listing from the database', function (string $module, string $action) {
	$response = npc_rs_request('viewer', 'GET', array('module' => $module, 'action' => $action));
	$body     = npc_rs_json($response);

	expect($response['status'])->toBe(200);
	expect($body)->toBeArray();
	expect($response['body'])->not->toContain('SQLSTATE');
})->with(array(
	'hosts'              => array('hosts', 'getHosts'),
	'host summary'       => array('hosts', 'summary'),
	'services'           => array('services', 'getServices'),
	'service summary'    => array('services', 'summary'),
	'host comments'      => array('comments', 'getHostComments'),
	'service comments'   => array('comments', 'getServiceComments'),
	'host downtime'      => array('downtime', 'getHostDowntime'),
	'service downtime'   => array('downtime', 'getServiceDowntime'),
	'log entries'        => array('logentries', 'getLogs'),
	'notifications'      => array('notifications', 'getNotifications'),
	'state history'      => array('statehistory', 'getStateHistory'),
	'process info'       => array('nagios', 'getProcessInfoGrid'),
));

it('pages through a listing within the allowed bounds', function (array $query, int $items) {
	$response = npc_rs_request('viewer', 'GET', array('module' => 'logentries', 'action' => 'getLogs') + $query);
	$page     = npc_rs_json($response)['response']['value'];

	expect(count($page['items']))->toBe($items);
	expect((int) $page['total_count'])->toBeGreaterThanOrEqual(1005);
})->with(array(
	'default page'   => array(array(), 25),
	'above the cap'  => array(array('limit' => '100000'), 1000),
	'below one'      => array(array('limit' => '-5'), 1),
	'negative start' => array(array('start' => '-50', 'limit' => '10'), 10),
	'last page'      => array(array('start' => '1000', 'limit' => '50'), 5),
	'limit as p_'    => array(array('p_limit' => '100000'), 25),
));

it('refuses a state-changing action sent with the wrong method', function (string $method, string $module, string $action) {
	$response = npc_rs_request('admin', $method, array('module' => $module, 'action' => $action, 'p_command' => 'ENABLE_NOTIFICATIONS', 'p_object_id' => '1', 'p_host' => 'e2e'), false);

	expect($response['status'])->toBe(405);
	/* Cacti's own method check answers some actions, such as save, before the plugin does. */
	expect($response['body'] === '' || npc_rs_json($response) === array('success' => false, 'msg' => 'This action requires a POST request.'))->toBeTrue();
	expect(npc_rs_commands())->toBe(array());
})->with(function () {
	$actions = array('nagios' => 'command', 'comments' => 'deleteAllHostComments', 'cacti' => 'addDataInputMethod', 'sync' => 'import', 'hosts' => 'setMappedGraph', 'services' => 'setMappedGraph', 'settings' => 'save');

	foreach (array('GET', 'PUT', 'DELETE') as $method) {
		foreach ($actions as $module => $action) {
			yield $method . ' ' . $module . '/' . $action => array($method, $module, $action);
		}
	}
});

it('rejects a POST without the CSRF token', function () {
	$response = npc_rs_request('commander', 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS'), false);

	expect($response['body'])->not->toContain('"success":true');
	expect(npc_rs_commands())->toBe(array());

	npc_rs_relogin('commander');
});

it('rejects a POST with a token that is not valid', function () {
	$response = npc_rs_request('commander', 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS', '__csrf_magic' => 'not-a-token'), false);

	expect($response['body'])->not->toContain('"success":true');
	expect(npc_rs_commands())->toBe(array());

	npc_rs_relogin('commander');
});

it('writes a Nagios command for a user with the command realm', function () {
	$response = npc_rs_request('commander', 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_HOST_NOTIFICATIONS', 'p_host_name' => 'web1'));

	expect(npc_rs_json($response))->toBe(array('success' => true));
	expect(npc_rs_commands())->toHaveCount(1);
	expect(npc_rs_commands()[0])->toMatch('/^\[\d+\] ENABLE_HOST_NOTIFICATIONS;web1$/');
});

it('sends a command the screens do not offer only for a user with the program command realm', function (string $user, bool $allowed) {
	$response = npc_rs_request($user, 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS'));

	if ($allowed) {
		expect(npc_rs_json($response))->toBe(array('success' => true));
		expect(npc_rs_commands())->toHaveCount(1);
	} else {
		expect(npc_rs_json($response))->toBe(array('success' => false, 'msg' => 'You do not have permission to execute this command.'));
		expect(npc_rs_commands())->toBe(array());
	}
})->with(array(
	'global commands realm only' => array('commander', false),
	'program commands realm'     => array('admin', true),
));

it('refuses a program shutdown to a user with only the global commands realm', function () {
	$response = npc_rs_request('commander', 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'SHUTDOWN_PROGRAM'));

	expect(npc_rs_json($response)['success'])->toBeFalse();
	expect(npc_rs_commands())->toBe(array());
});

it('writes the logged-in user as the author of a comment', function () {
	$response = npc_rs_request('commander', 'POST', array(
		'module'       => 'nagios',
		'action'       => 'command',
		'p_command'    => 'ADD_HOST_COMMENT',
		'p_host_name'  => 'web1',
		'p_persistent' => '0',
		'p_author'     => 'someone else',
		'p_comment'    => 'checked',
	));

	expect(npc_rs_json($response))->toBe(array('success' => true));
	expect(npc_rs_commands()[0] ?? '')->toMatch('/^\[\d+\] ADD_HOST_COMMENT;web1;0;npc_e2e_commander;checked$/');
});

it('refuses the command to a user without the command realm', function () {
	$response = npc_rs_request('viewer', 'POST', array('module' => 'nagios', 'action' => 'command', 'p_command' => 'ENABLE_NOTIFICATIONS'));

	expect(npc_rs_json($response))->toBe(array('success' => false, 'msg' => 'You do not have permission to execute this command.'));
	expect(npc_rs_commands())->toBe(array());
});

it('refuses a value that would not stay inside one field of one command and sends nothing', function (string $host, string $comment, string $message) {
	$response = npc_rs_request('commander', 'POST', array(
		'module'       => 'nagios',
		'action'       => 'command',
		'p_command'    => 'ADD_HOST_COMMENT',
		'p_host_name'  => $host,
		'p_persistent' => '0',
		'p_author'     => 'e2e',
		'p_comment'    => $comment,
	));

	expect(npc_rs_json($response)['success'])->toBeFalse();
	expect(npc_rs_json($response)['msg'])->toContain($message);
	expect(npc_rs_commands())->toBe(array());
})->with(array(
	'separator and new line in the host' => array("web1;DISABLE_NOTIFICATIONS\nDISABLE_EVENT_HANDLERS", 'checked', 'host_name must not contain a line break'),
	'carriage return in the host'        => array("web1\rDISABLE_NOTIFICATIONS", 'checked', 'host_name must not contain a line break'),
	'semicolons only in the host'        => array(';;;', 'checked', 'host_name must not contain a semicolon'),
	'new line in the comment'            => array('web1', "first line\nsecond line", 'comment must not contain a line break'),
));

it('sends a name and comment with punctuation unchanged as one command', function () {
	$response = npc_rs_request('commander', 'POST', array(
		'module'       => 'nagios',
		'action'       => 'command',
		'p_command'    => 'ADD_HOST_COMMENT',
		'p_host_name'  => 'web1 (rack:2)',
		'p_persistent' => '0',
		'p_author'     => 'e2e',
		'p_comment'    => 'first; see https://example.com/a?b=1&c=2',
	));

	expect(npc_rs_json($response))->toBe(array('success' => true));

	$commands = npc_rs_commands();

	expect($commands)->toHaveCount(1);
	expect(preg_replace('/^\[\d+\] /', '', $commands[0]))->toBe('ADD_HOST_COMMENT;web1 (rack:2);0;npc_e2e_commander;first; see https://example.com/a?b=1&c=2');
});

it('rejects an unknown or incomplete command', function (array $fields, string $message) {
	$response = npc_rs_request('commander', 'POST', array('module' => 'nagios', 'action' => 'command') + $fields);

	expect(npc_rs_json($response)['success'])->toBeFalse();
	expect(npc_rs_json($response)['msg'])->toContain($message);
	expect(npc_rs_commands())->toBe(array());
})->with(array(
	'unknown command'    => array(array('p_command' => 'FORMAT_DISK'), 'not a valid command'),
	'missing parameters' => array(array('p_command' => 'ADD_HOST_COMMENT', 'p_host_name' => 'web1'), 'Missing required parameter'),
));

it('deletes the comments of a host for a user with the command realm', function () {
	$response = npc_rs_request('commander', 'POST', array('module' => 'comments', 'action' => 'deleteAllHostComments'));

	expect($response['status'])->toBe(200);
	expect($response['type'])->toBe('application/json');
	expect(npc_rs_json($response))->toBe(array('success' => true));
	expect(preg_replace('/^\[\d+\] /', '', npc_rs_commands()[0] ?? ''))->toBe('DEL_ALL_HOST_COMMENTS;e2ehost');
});

it('deletes no comments for a user without the command realm', function () {
	npc_rs_request('viewer', 'POST', array('module' => 'comments', 'action' => 'deleteAllHostComments'));
	npc_rs_request('viewer', 'POST', array('module' => 'comments', 'action' => 'deleteAllServiceComments'));

	expect(npc_rs_commands())->toBe(array());
});

it('rejects dispatcher actions that were removed', function (string $module, string $action) {
	$response = npc_rs_request('admin', 'GET', array('module' => $module, 'action' => $action));

	expect($response['status'])->toBe(302);
	expect($response['body'])->toBe('');
})->with(array(
	'setting lookup'        => array('cacti', 'getSetting'),
	'mapped check'          => array('cacti', 'isMapped'),
	'host mapping'          => array('cacti', 'mapHost'),
	'user settings'         => array('settings', 'getSettings'),
	'address check'         => array('sync', 'checkHostExists'),
	'host perfdata'         => array('hosts', 'getPerfData'),
	'service perfdata'      => array('services', 'getPerfData'),
	'perfdata history'      => array('services', 'getPerfHistory'),
	'acknowledgement text'  => array('comments', 'getAck'),
	'last comment text'     => array('comments', 'getLastComment'),
	'host icon'             => array('comments', 'getHostIcon'),
	'downtime check'        => array('downtime', 'inDowntime'),
	'scheduled downtime'    => array('downtime', 'scheduledDowntime'),
	'downtime history'      => array('downtime', 'downtimeHistory'),
	'hostgroup host rows'   => array('hostgroups', 'getHostList'),
	'hostgroup rows'        => array('hostgroups', 'getHostgroups'),
	'servicegroup rows'     => array('servicegroups', 'getServicegroups'),
	'process info rows'     => array('nagios', 'processInfo'),
	'device host names'     => array('cacti', 'getHostnames'),
	'graph list'            => array('cacti', 'getGraphList'),
	'device templates'      => array('cacti', 'getHostTemplates'),
));

it('maps a host to a graph only for a user with the devices realm and a graph they may view', function (string $user, int $graph, bool $allowed) {
	$db = $GLOBALS['npc_rs']['db'];
	$db->prepare('DELETE FROM npc_host_graphs WHERE host_object_id = ?')->execute(array(9399));

	try {
		$response = npc_rs_request($user, 'POST', array('module' => 'hosts', 'action' => 'setMappedGraph', 'p_object_id' => '9399', 'p_local_graph_id' => (string) $graph));
		$mapped   = $db->prepare('SELECT COUNT(*) FROM npc_host_graphs WHERE host_object_id = ?');
		$mapped->execute(array(9399));

		expect(npc_rs_json($response)['success'])->toBe($allowed);
		expect((int) $mapped->fetchColumn())->toBe($allowed ? 1 : 0);
	} finally {
		$db->prepare('DELETE FROM npc_host_graphs WHERE host_object_id = ?')->execute(array(9399));
	}
})->with(array(
	'viewer'                  => array('viewer', 0, false),
	'commander'               => array('commander', 0, false),
	'devices realm, no graph' => array('admin', 0, true),
	'graph that is not there' => array('admin', 987654, false),
));

it('refuses a request value sent as an array', function (array $fields) {
	$response = npc_rs_request('admin', 'GET', $fields + array('module' => 'hosts', 'action' => 'getHosts'));

	expect($response['status'])->toBe(400);
	expect($response['type'])->toBe('application/json');
	expect(npc_rs_json($response))->toBe(array('success' => false, 'msg' => 'Invalid request parameter.'));
})->with(array(
	'request property' => array(array('p_id' => array('1', '2'))),
	'first row'        => array(array('start' => array('0'))),
	'row count'        => array(array('limit' => array('10'))),
	'sort field'       => array(array('sort' => array('host_name'))),
	'sort direction'   => array(array('dir' => array('ASC'))),
	'module'           => array(array('module' => array('hosts'))),
));

it('sends each response with its own content type', function (array $fields, string $type) {
	$response = npc_rs_request('admin', 'GET', $fields);

	expect($response['status'])->toBe(200);
	expect($response['type'])->toBe($type);
})->with(array(
	'listing'         => array(array('module' => 'hosts', 'action' => 'getHosts'), 'application/json'),
	'trigger list'    => array(array('module' => 'downtime', 'action' => 'getTriggeredByCombo'), 'application/json'),
	'import groups'   => array(array('module' => 'sync', 'action' => 'listHostgroups'), 'application/json'),
	'frame'           => array(array('module' => 'layout', 'action' => 'drawFrame'), 'text/html'),
	'hash'            => array(array('module' => 'cacti', 'action' => 'generateHash'), 'text/plain'),
));

it('creates a data input method only for a user with the data input realm', function (string $user, bool $allowed) {
	$db = $GLOBALS['npc_rs']['db'];

	$response = npc_rs_request($user, 'POST', array('module' => 'cacti', 'action' => 'addDataInputMethod', 'p_host' => 'e2e' . $user, 'p_object_id' => '12'));
	$count    = $db->prepare('SELECT COUNT(*) FROM data_input WHERE name = ?');
	$count->execute(array('NPC - Perfdata - e2e' . $user));

	expect(npc_rs_json($response)['success'])->toBe($allowed);
	expect((int) $count->fetchColumn())->toBe($allowed ? 1 : 0);
})->with(array(
	'user with the realm'    => array('admin', true),
	'user without the realm' => array('commander', false),
	'viewer'                 => array('viewer', false),
));

it('runs the host import for a user with the devices realm without running request text as a command', function () {
	$marker = sys_get_temp_dir() . '/npc-marker-' . uniqid();

	$response = npc_rs_request('admin', 'POST', array(
		'module'           => 'sync',
		'action'           => 'import',
		'p_description'    => 'e2e import & touch ' . $marker . ' &',
		'p_host_object_id' => '9301',
		'p_ip'             => '192.0.2.77',
		'p_cache_id'       => 'e2e',
		'p_template_id'    => '99999',
	));

	expect($response['status'])->toBe(200);
	expect($response['body'])->toStartWith('e2e import');
	expect(file_exists($marker))->toBeFalse();
});

it('rejects a host import with unusable parameters', function (array $override, string $message) {
	/* Not 9301: the import above maps that object to the device it adds. */
	$response = npc_rs_request('admin', 'POST', array_merge(array(
		'module'           => 'sync',
		'action'           => 'import',
		'p_description'    => 'e2e import',
		'p_host_object_id' => '9302',
		'p_ip'             => '192.0.2.77',
		'p_cache_id'       => 'e2e',
		'p_template_id'    => '1',
	), $override));

	expect($response['body'])->toBe(($override['p_description'] ?? 'e2e import') . '|0|0|' . $message);
})->with(array(
	'template id with a suffix' => array(array('p_template_id' => '7 id'), 'Invalid import parameters'),
	'empty address'             => array(array('p_ip' => ''), 'Invalid import parameters'),
));

it('shows a Nagios host name with markup as text in the import message', function () {
	$db = $GLOBALS['npc_rs']['db'];

	npc_db_insert($db, 'object', array(9310, 99, 1, '<b>e2e markup<b>', ''));
	$db->prepare('INSERT INTO npc_hosts (instance_id, config_type, host_object_id, alias, address) VALUES (?, ?, ?, ?, ?)')->execute(array(99, 1, 9310, 'e2e markup', '192.0.2.78'));
	$db->prepare('INSERT INTO npc_hoststatus (instance_id, host_object_id, current_state, has_been_checked) VALUES (?, ?, ?, ?)')->execute(array(99, 9310, 0, 1));

	// only a host that the confirmation page showed is imported
	$confirm = npc_rs_request('admin', 'POST', array('module' => 'import', 'action' => 'confirm', 'chk_9310' => 'on', 'template_id' => '0'));

	expect($confirm['status'])->toBe(200);
	expect($confirm['body'])->toContain('<td>&lt;b&gt;e2e markup&lt;b&gt;</td>');
	expect(preg_match("/name='cache_id' value='([0-9a-f]{16})'/", $confirm['body'], $cache))->toBe(1);

	$save = npc_rs_request('admin', 'POST', array('module' => 'import', 'action' => 'save', 'selected_items' => '9310', 'template_id' => '0', 'cache_id' => $cache[1]));

	expect($save['status'])->toBe(302);

	$page = npc_rs_request('admin', 'GET', array('module' => 'layout', 'action' => 'drawFrame', 'tab' => 'import'));

	expect($page['body'])->toContain('&lt;b&gt;e2e markup&lt;b&gt;: added as Cacti device');
	expect($page['body'])->not->toContain('<b>e2e markup');
	expect($page['body'])->not->toContain('&amp;lt;b&amp;gt;e2e markup');
});

it('refuses the host import to a user without the devices realm', function (string $user) {
	$response = npc_rs_request($user, 'POST', array('module' => 'sync', 'action' => 'import', 'p_description' => 'e2e import', 'p_ip' => '192.0.2.77', 'p_template_id' => '1'));

	expect($response['body'])->toBe('e2e import|0|0|You do not have permission to add devices');
})->with(array('viewer', 'commander'));

it('lists the hostgroups selected for the import as JSON', function () {
	$response = npc_rs_request('viewer', 'GET', array('module' => 'sync', 'action' => 'getHosts', 'p_data' => '{"g1":{"alias":"e2e group","create_graphs":1,"template":2}}'));

	expect($response['status'])->toBe(200);
	expect(npc_rs_json($response))->toBe(array());
});

it('no longer serves the retired graph header', function () {
	$state    = $GLOBALS['npc_rs'];
	$response = npc_http($state['server'], 'GET', 'plugins/npc/top_graph_header.php', ['action' => 'zoom', 'local_graph_id' => '1'], $state['jars']['admin'], 'real-server');

	/* Depending on the PHP version, the built-in server answers a missing
	   file with 404 or with the directory's index.php, which is the
	   plugin's redirect stub. Either way the retired header is not run. */
	expect($response['status'])->toBeIn([302, 404]);

	if ($response['status'] == 302) {
		expect($response['location'])->toBe('../index.php');
		expect($response['body'])->toBe('');
	}
});

it('sends an empty response for the configuration bootstrap', function () {
	$response = npc_http($GLOBALS['npc_rs']['server'], 'GET', 'plugins/npc/config.php', [], sys_get_temp_dir() . '/npc-jar-' . uniqid(), 'real-server');

	expect($response['status'])->toBe(200);
	expect($response['body'])->toBe('');
});

it('creates the NPC settings of a user without them on the next page load', function () {
	$state = $GLOBALS['npc_rs'];
	$db    = $state['db'];
	$user  = $state['users'][0];

	$db->prepare('DELETE FROM npc_settings WHERE user_id = ?')->execute([$user]);

	npc_http($state['server'], 'GET', 'index.php', [], $state['jars']['viewer'], 'real-server');

	$stored = $db->prepare('SELECT settings FROM npc_settings WHERE user_id = ?');
	$stored->execute([$user]);
	$settings = unserialize((string) $stored->fetchColumn(), ['allowed_classes' => false]);

	expect($settings)->toBeArray();
	expect($settings['date_format'] ?? null)->toBe('s%3AY-m-d');
});

/** Run one of the plugin's command line scripts with Cacti's own command line bootstrap. */
function npc_rs_cli($script, array $args) {
	$options = array('-d', 'display_errors=stderr');
	$env     = array('PATH' => (string) getenv('PATH'));

	if (getenv('NPC_COVERAGE_DIR') !== false) {
		$options = array_merge($options, npc_e2e_coverage_options());
		$env    += npc_e2e_coverage_environment();
	}

	$process = proc_open(
		array_merge(array(PHP_BINARY), $options, array($script), $args),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes,
		$GLOBALS['config']['base_path'] . '/plugins/npc',
		$env
	);

	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	proc_close($process);

	return array($output, $errors);
}

it('prints the newest host perfdata through the Cacti command line bootstrap', function (string $script, array $args, string $expected) {
	list($output, $errors) = npc_rs_cli($script, $args);

	expect($errors)->toBe('');
	expect($output)->toBe($expected);
})->with(array(
	'perfdata.php, stored checks'     => array('perfdata.php', array('--type=host', '--id=9400'), "rta:0.5 pl:0 \n"),
	'perfdata.php, no stored checks'  => array('perfdata.php', array('--type=host', '--id=9401'), "\n"),
	'cli.php, stored checks'          => array('cli.php', array('--perfdata', '--type=host', '--id=9400'), "rta:0.5 pl:0 \n"),
	'cli.php, no stored checks'       => array('cli.php', array('--perfdata', '--type=host', '--id=9401'), "\n"),
));

it('treats a hostile id as a bound value in the command line scripts', function (string $id) {
	list($output, $errors) = npc_rs_cli('perfdata.php', array('--type=host', '--id=' . $id));

	/* The id is compared as a number, so the leading digits select the host and
	   the rest is never part of the statement. */
	expect($errors)->toBe('');
	expect($output)->toBe("rta:0.5 pl:0 \n");
	expect($GLOBALS['npc_rs']['db']->query("SHOW TABLES LIKE 'npc\\_hosts'")->rowCount())->toBe(1);
})->with(array(
	'quote'     => array("9400' OR '1'='1"),
	'separator' => array('9400; DROP TABLE npc_hosts'),
));

it('saves a Livestatus setting through Cacti only when it is valid', function (string $address, string $timeout, bool $saved) {
	$state = $GLOBALS['npc_rs'];
	$db    = $state['db'];

	/* Saving a settings tab writes every setting of it, so put them all back. */
	$before = $db->query("SELECT name, value FROM settings WHERE name LIKE 'npc\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);

	$db->prepare("DELETE FROM settings WHERE name IN ('npc_livestatus_address', 'npc_livestatus_timeout')")->execute();

	try {
		npc_http($state['server'], 'POST', 'settings.php', array(
			'action'                 => 'save',
			'tab'                    => 'npc',
			'npc_backend'            => 'livestatus',
			'npc_livestatus_address' => $address,
			'npc_livestatus_timeout' => $timeout,
			'npc_nagios_commands'    => 'on',
			'npc_nagios_cmd_path'    => $state['command_file'],
			'__csrf_magic'           => $state['tokens']['admin'],
		), $state['jars']['admin'], 'settings');

		$stored = $db->query("SELECT name, value FROM settings WHERE name IN ('npc_livestatus_address', 'npc_livestatus_timeout')")->fetchAll(PDO::FETCH_KEY_PAIR);
	} finally {
		$db->exec("DELETE FROM settings WHERE name LIKE 'npc\\_%'");

		foreach ($before as $name => $value) {
			$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array($name, $value));
		}
	}

	if ($saved) {
		expect($stored)->toBe(array('npc_livestatus_address' => $address, 'npc_livestatus_timeout' => $timeout));
	} else {
		expect($stored)->not->toHaveKey('npc_livestatus_address');
	}
})->with(array(
	'socket path'          => array('/var/cache/naemon/live', '10', true),
	'host and port'        => array('192.0.2.10:6557', '5', true),
	'IPv6 and port'        => array('[2001:db8::10]:6557', '60', true),
	'relative path'        => array('../../etc/passwd', '10', false),
	'port out of range'    => array('192.0.2.10:70000', '10', false),
	'line break'           => array("192.0.2.10:6557\nGET hosts", '10', false),
));

it('refuses a Livestatus timeout outside 1 to 60 seconds', function (string $timeout) {
	$state  = $GLOBALS['npc_rs'];
	$db     = $state['db'];
	$before = $db->query("SELECT name, value FROM settings WHERE name LIKE 'npc\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);

	$db->prepare("DELETE FROM settings WHERE name = 'npc_livestatus_timeout'")->execute();

	try {
		npc_http($state['server'], 'POST', 'settings.php', array(
			'action'                 => 'save',
			'tab'                    => 'npc',
			'npc_livestatus_timeout' => $timeout,
			'npc_nagios_commands'    => 'on',
			'npc_nagios_cmd_path'    => $state['command_file'],
			'__csrf_magic'           => $state['tokens']['admin'],
		), $state['jars']['admin'], 'settings');

		$stored = $db->query("SELECT value FROM settings WHERE name = 'npc_livestatus_timeout'")->fetchColumn();
	} finally {
		$db->exec("DELETE FROM settings WHERE name LIKE 'npc\\_%'");

		foreach ($before as $name => $value) {
			$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array($name, $value));
		}
	}

	expect($stored)->toBeFalse();
})->with(array('0', '61', 'ten'));
