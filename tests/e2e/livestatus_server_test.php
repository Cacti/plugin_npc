<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Real requests against the real Cacti with the Livestatus data source,
 * talking to a real Naemon: the container of tests/naemon, whose hosts and
 * services carry a known mix of states (see tests/naemon/seed.sh).
 *
 * NPC_TEST_LIVESTATUS holds the Livestatus address of that Naemon, for
 * example npc-naemon:6557 or /var/cache/naemon/live. Without it the tests are
 * skipped; under CI they are required whenever it is set.
 *
 * The commands change Naemon's state, so every comment, acknowledgement and
 * downtime carries a marker of this run, and the checks look for it.
 */

require_once __DIR__ . '/support/harness.php';
require_once __DIR__ . '/support/server.php';
require_once dirname(__DIR__) . '/integration/support/database.php';
require_once dirname(__DIR__, 2) . '/includes/livestatus.php';

beforeAll(function () {
	$GLOBALS['npc_ls'] = array('skip' => null);
	$state             = &$GLOBALS['npc_ls'];
	$address           = (string) getenv('NPC_TEST_LIVESTATUS');

	if ($address === '') {
		$state['skip'] = 'NPC_TEST_LIVESTATUS does not name a Livestatus address.';

		return;
	}

	$fail = function ($reason) use (&$state) {
		$state['skip'] = $reason;

		if (getenv('CI') === 'true') {
			throw new RuntimeException($reason);
		}
	};

	$state['db'] = npc_db_connect();
	$db          = $state['db'];

	if ($db === null || $db->query("SELECT 1 FROM plugin_config WHERE directory = 'npc' AND status = 1")->rowCount() === 0) {
		$fail('Cacti is not installed with the npc plugin enabled in the test database.');

		return;
	}

	$state['livestatus'] = new NpcLivestatusClient($address, 10);
	$state['marker']     = 'e2e-' . bin2hex(random_bytes(4));

	try {
		$state['livestatus']->fetch('status', array('program_version'));
	} catch (NpcLivestatusException $e) {
		$fail('Livestatus at ' . $address . ' does not answer: ' . $e->getMessage());

		return;
	}

	$log = $GLOBALS['config']['base_path'] . '/log/cacti.log';

	if (!extension_loaded('curl') || (file_exists($log) && !is_writable($log)) || (!file_exists($log) && !is_writable(dirname($log)))) {
		$fail('curl is missing or the Cacti log is not writable.');

		return;
	}

	$state['log']      = $log;
	$state['log_size'] = file_exists($log) ? filesize($log) : null;
	$state['server']   = npc_server_start();

	if ($state['server'] === null) {
		$fail('The built-in web server did not start.');

		return;
	}

	$realm = function ($file) use ($db) {
		$statement = $db->prepare('SELECT id + 100 FROM plugin_realms WHERE plugin = ? AND file = ?');
		$statement->execute(array('npc', $file));

		return (int) $statement->fetchColumn();
	};

	$grants = array(
		'viewer'    => array($realm('npc.php')),
		'commander' => array($realm('npc.php'), $realm('npc1.php')),
		/* 3 is the Devices realm (host.php) of Cacti */
		'importer'  => array($realm('npc.php'), 3),
	);

	$state['max_device'] = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM host')->fetchColumn();

	$password          = bin2hex(random_bytes(8));
	$state['password'] = $password;
	$state['users']    = array();

	foreach ($grants as $name => $realms) {
		$username = 'npc_ls_' . $name;

		$db->prepare('DELETE FROM user_auth WHERE username = ?')->execute(array($username));
		npc_db_insert($db, 'user', array($username, password_hash($password, PASSWORD_DEFAULT), 0, '', '', 'on', ''));

		$id = (int) $db->lastInsertId();
		$state['users'][] = $id;

		foreach ($realms as $realm_id) {
			npc_db_insert($db, 'user_realm', array($realm_id, $id));
		}

		$state['jars'][$name] = npc_http_login($state['server'], $username, $password, 'login');

		if ($state['jars'][$name] === null) {
			$fail('Cacti did not accept the login of ' . $username . '.');

			return;
		}

		$state['tokens'][$name] = npc_http_token($state['server'], $state['jars'][$name]);
	}

	$state['settings'] = array();

	foreach (array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $address, 'npc_livestatus_timeout' => '10', 'npc_nagios_commands' => 'on', 'npc_nagios_cmd_path' => '') as $name => $value) {
		$old = $db->prepare('SELECT value FROM settings WHERE name = ?');
		$old->execute(array($name));
		$state['settings'][$name] = $old->fetchColumn();

		$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array($name, $value));
	}
});

afterAll(function () {
	$state = &$GLOBALS['npc_ls'];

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

		/* The devices the import added, removed the way Cacti removes them */
		if (isset($state['max_device'])) {
			$statement = $db->prepare('SELECT id FROM host WHERE id > ?');
			$statement->execute(array($state['max_device']));
			$added = $statement->fetchAll(PDO::FETCH_COLUMN);

			if (count($added)) {
				exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($GLOBALS['config']['base_path'] . '/cli/remove_device.php') .
					' --id=' . implode(',', array_map('intval', $added)) . ' --confirm --quiet');
			}
		}

		/* The ids the Livestatus backend gave the Naemon objects */
		$db->prepare('DELETE FROM npc_objects WHERE instance_id = 0')->execute();
	}

	if (isset($state['log']) && $state['log_size'] !== null && file_exists($state['log'])) {
		$handle = fopen($state['log'], 'r+');
		ftruncate($handle, $state['log_size']);
		fclose($handle);
	}
});

beforeEach(function () {
	if ($GLOBALS['npc_ls']['skip'] !== null) {
		$this->markTestSkipped($GLOBALS['npc_ls']['skip']);
	}
});

/** A JSON request to npc.php as the named user. */
function npc_ls_request($user, $method, array $fields) {
	$state = $GLOBALS['npc_ls'];

	if ($method === 'POST') {
		$fields['__csrf_magic'] = $state['tokens'][$user];
	}

	$response = npc_http($state['server'], $method, 'plugins/npc/npc.php', $fields, $state['jars'][$user], 'livestatus');

	return json_decode($response['body'], true);
}

/** The rows of a listing in the response.value.items shape. */
function npc_ls_items($out) {
	return $out['response']['value']['items'] ?? null;
}

/** Rows straight from Naemon, to see what a command changed. */
function npc_ls_naemon($table, array $columns, array $lines = array()) {
	return $GLOBALS['npc_ls']['livestatus']->fetch($table, $columns, $lines);
}

/** Wait until Naemon has run a command; it reads them asynchronously. */
function npc_ls_eventually(callable $check) {
	for ($try = 0; $try < 50; $try++) {
		if ($check()) {
			return true;
		}

		usleep(100000);
	}

	return false;
}

it('lists the Naemon hosts with their states', function () {
	$out = npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'getHosts', 'limit' => '50'));

	$states = array_column(npc_ls_items($out), 'current_state', 'host_name');
	ksort($states);

	expect($states)->toBe(array('db1' => 1, 'edge1' => 2, 'new1' => -1, 'v6host' => 0, 'web1' => 0));
	expect($out['response']['value']['total_count'])->toBe(5);

	$v6 = array_values(array_filter(npc_ls_items($out), fn ($row) => $row['host_name'] === 'v6host'))[0];

	expect($v6['address'])->toBe('2001:db8::10');
	expect($v6['host_object_id'])->toBeGreaterThan(0);
});

it('counts hosts and services per state', function () {
	expect(npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'summary'))['data'][0])
		->toBe(array('down' => 1, 'unreachable' => 1, 'up' => 2, 'pending' => 1));

	$services = npc_ls_request('viewer', 'GET', array('module' => 'services', 'action' => 'summary'))['data'][0];

	expect($services['critical'])->toBe(2);
	expect($services['warning'])->toBe(1);
	expect($services['unknown'])->toBe(1);
	/* The forced check below turns a pending service OK, so a second run
	   against the same Naemon sees one more OK. */
	expect($services['ok'] + $services['pending'])->toBe(4);
	expect($services['ok'])->toBeGreaterThanOrEqual(2);
});

it('lists services filtered by state and search, Nagios text unchanged', function () {
	$critical = npc_ls_request('viewer', 'GET', array('module' => 'services', 'action' => 'getServices', 'p_state' => 'critical', 'limit' => '50'));

	expect(array_column(npc_ls_items($critical), 'service_description'))->toBe(array('MySQL', 'Load'));
	expect(npc_ls_items($critical)[1]['output'])->toContain('<script>');

	$search = npc_ls_request('viewer', 'GET', array(
		'module'         => 'services',
		'action'         => 'getServices',
		'p_searchString' => 'HTTP',
		'p_searchFields' => json_encode(array('service_description')),
		'limit'          => '50',
	));

	expect(array_column(npc_ls_items($search), 'host_name'))->toBe(array('v6host', 'web1'));
});

it('keeps an object id across requests', function () {
	$first  = npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'getHosts', 'limit' => '50'));
	$second = npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'getHosts', 'limit' => '50'));

	expect(array_column(npc_ls_items($second), 'host_object_id', 'host_name'))->toBe(array_column(npc_ls_items($first), 'host_object_id', 'host_name'));
});

it('shows the Naemon process status', function () {
	$out = npc_ls_request('viewer', 'GET', array('module' => 'nagios', 'action' => 'getProgramStatus'));

	expect($out['data'][0]['program_version'])->toStartWith('1.');
	expect($out['data'][0]['process_id'])->toBeGreaterThan(0);
});

it('refuses commands to a user without the global commands realm', function () {
	$marker = $GLOBALS['npc_ls']['marker'] . '-refused';

	$out = npc_ls_request('viewer', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'ADD_HOST_COMMENT',
		'p_host_name' => 'web1', 'p_persistent' => 'true', 'p_author' => 'viewer', 'p_comment' => $marker,
	));

	expect($out['success'])->toBeFalse();

	usleep(500000);

	expect(npc_ls_naemon('comments', array('id'), array(NpcLql::filter('comment', '=', $marker))))->toBe(array());
});

it('adds a host comment through Livestatus', function () {
	$marker = $GLOBALS['npc_ls']['marker'] . '-comment';

	$out = npc_ls_request('commander', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'ADD_HOST_COMMENT',
		'p_host_name' => 'web1', 'p_persistent' => 'true', 'p_author' => 'commander', 'p_comment' => $marker,
	));

	expect($out)->toBe(array('success' => true));
	expect(npc_ls_eventually(fn () => count(npc_ls_naemon('comments', array('id'), array(NpcLql::filter('comment', '=', $marker)))) === 1))->toBeTrue();

	/* The author is the logged-in user, not the p_author the request sent */
	expect(npc_ls_naemon('comments', array('author'), array(NpcLql::filter('comment', '=', $marker)))[0]['author'])->toBe('npc_ls_commander');

	$listed = npc_ls_request('viewer', 'GET', array('module' => 'comments', 'action' => 'getHostComments', 'limit' => '200'));

	expect(array_column($listed['response']['value']['items'], 'comment_data'))->toContain($marker);
});

it('acknowledges a service problem through Livestatus', function () {
	$marker = $GLOBALS['npc_ls']['marker'] . '-ack';

	$out = npc_ls_request('commander', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'ACKNOWLEDGE_SVC_PROBLEM',
		'p_host_name' => 'web1', 'p_service_description' => 'Disk', 'p_sticky' => 'true', 'p_notify' => 'false',
		'p_persistent' => 'false', 'p_author' => 'commander', 'p_comment' => $marker,
	));

	expect($out)->toBe(array('success' => true));
	expect(npc_ls_eventually(fn () => npc_ls_naemon('services', array('acknowledged'), array(NpcLql::filter('host_name', '=', 'web1'), NpcLql::filter('description', '=', 'Disk')))[0]['acknowledged'] === 1))->toBeTrue();

	/* the dialog's Sticky box is sent as type 2, which Naemon takes as a
	   sticky acknowledgement; Naemon also reads 1 as sticky, Nagios Core
	   does not, so tests/unit/nagios_cmd_validation_test.php checks the 2 */
	expect(npc_ls_naemon('services', array('acknowledgement_type'), array(NpcLql::filter('host_name', '=', 'web1'), NpcLql::filter('description', '=', 'Disk')))[0]['acknowledgement_type'])->toBe(2);

	$listed = npc_ls_request('viewer', 'GET', array('module' => 'services', 'action' => 'getServices', 'p_state' => 'warning', 'limit' => '50'));

	expect(npc_ls_items($listed)[0]['problem_has_been_acknowledged'])->toBe(1);
});

it('schedules host downtime through Livestatus', function () {
	$marker = $GLOBALS['npc_ls']['marker'] . '-downtime';
	$start  = time();

	$out = npc_ls_request('commander', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'SCHEDULE_HOST_DOWNTIME',
		'p_host_name' => 'db1', 'p_start_time' => (string) $start, 'p_end_time' => (string) ($start + 3600),
		'p_fixed' => 'true', 'p_trigger_id' => '0', 'p_duration' => '3600', 'p_author' => 'commander', 'p_comment' => $marker,
	));

	expect($out)->toBe(array('success' => true));
	expect(npc_ls_eventually(fn () => count(npc_ls_naemon('downtimes', array('id'), array(NpcLql::filter('comment', '=', $marker)))) === 1))->toBeTrue();

	$listed = npc_ls_request('viewer', 'GET', array('module' => 'downtime', 'action' => 'getHostDowntime', 'limit' => '200'));

	expect(array_column($listed['data'], 'comment_data'))->toContain($marker);
});

it('forces a service check through Livestatus', function () {
	$before = npc_ls_naemon('services', array('last_check'), array(NpcLql::filter('host_name', '=', 'new1'), NpcLql::filter('description', '=', 'Uptime')))[0]['last_check'];

	$out = npc_ls_request('commander', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'SCHEDULE_FORCED_SVC_CHECK',
		'p_host_name' => 'new1', 'p_service_description' => 'Uptime', 'p_check_time' => (string) time(),
	));

	expect($out)->toBe(array('success' => true));
	expect(npc_ls_eventually(fn () => npc_ls_naemon('services', array('last_check'), array(NpcLql::filter('host_name', '=', 'new1'), NpcLql::filter('description', '=', 'Uptime')))[0]['last_check'] > $before))->toBeTrue();
});

it('reports an unreachable Livestatus instead of an empty page', function () {
	$state = $GLOBALS['npc_ls'];
	$db    = $state['db'];
	$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array('npc_livestatus_address', '127.0.0.1:1'));

	/* Cacti keeps the settings in the session, so this needs a new one. */
	try {
		$jar      = npc_http_login($state['server'], 'npc_ls_viewer', $state['password'], 'login');
		$response = npc_http($state['server'], 'GET', 'plugins/npc/npc.php', array('module' => 'hosts', 'action' => 'getHosts'), $jar, 'livestatus');
		$out      = json_decode($response['body'], true);
	} finally {
		$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(array('npc_livestatus_address', (string) getenv('NPC_TEST_LIVESTATUS')));
	}

	expect($response['status'])->toBe(502);
	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toBe('The Livestatus request failed. The Cacti log has the details.');
});

/** The page of a tab as the named user. */
function npc_ls_page($user, $tab) {
	$state = $GLOBALS['npc_ls'];

	return npc_http($state['server'], 'GET', 'plugins/npc/npc.php', array('module' => 'layout', 'action' => 'drawFrame', 'tab' => $tab), $state['jars'][$user], 'livestatus');
}

it('offers the command links only to a user with the commands realm', function () {
	$viewer    = npc_ls_page('viewer', 'services');
	$commander = npc_ls_page('commander', 'services');

	expect($viewer['status'])->toBe(200);
	expect($viewer['body'])->toContain('plugins/npc/css/npc.css?');
	expect($viewer['body'])->toContain('canCommand:       false,');
	expect($viewer['body'])->toContain('"Service Status Totals":"Service Status Totals"');
	expect($commander['body'])->toContain('canCommand:       true,');
});

it('gives the status screens the attempt and state duration of each service', function () {
	$out  = npc_ls_request('viewer', 'GET', array('module' => 'services', 'action' => 'getServices', 'p_state' => 'not_ok', 'limit' => '1000'));
	$rows = npc_ls_items($out);

	expect($rows)->not->toBe(array());

	foreach ($rows as $row) {
		expect($row['state_duration'])->toBeInt()->toBeGreaterThanOrEqual(0);
		expect((int) $row['current_check_attempt'])->toBeGreaterThanOrEqual(1);
		expect((int) $row['max_check_attempts'])->toBeGreaterThanOrEqual((int) $row['current_check_attempt']);
		expect(array_key_exists('local_graph_id', $row))->toBeTrue();
	}
});

it('schedules a flexible service downtime with its own duration', function () {
	$marker = $GLOBALS['npc_ls']['marker'] . '-flexible';
	$start  = time() + 600;

	$out = npc_ls_request('commander', 'POST', array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'SCHEDULE_SVC_DOWNTIME',
		'p_host_name' => 'web1', 'p_service_description' => 'HTTP', 'p_start_time' => (string) $start, 'p_end_time' => (string) ($start + 7200),
		'p_fixed' => '0', 'p_trigger_id' => '0', 'p_duration' => '1800', 'p_author' => 'commander', 'p_comment' => $marker,
	));

	expect($out)->toBe(array('success' => true));
	expect(npc_ls_eventually(fn () => count(npc_ls_naemon('downtimes', array('id'), array(NpcLql::filter('comment', '=', $marker)))) === 1))->toBeTrue();

	$row = npc_ls_naemon('downtimes', array('fixed', 'duration', 'start_time', 'end_time'), array(NpcLql::filter('comment', '=', $marker)))[0];

	expect($row)->toBe(array('fixed' => 0, 'duration' => 1800, 'start_time' => $start, 'end_time' => $start + 7200));
});

it('refuses a command with values Nagios would misread and sends nothing', function ($fields, $message) {
	$marker = $GLOBALS['npc_ls']['marker'] . '-refused-' . substr(md5($message), 0, 6);
	$start  = time();

	$out = npc_ls_request('commander', 'POST', array_merge(array(
		'module' => 'nagios', 'action' => 'command', 'p_command' => 'SCHEDULE_HOST_DOWNTIME',
		'p_host_name' => 'db1', 'p_start_time' => (string) $start, 'p_end_time' => (string) ($start + 600),
		'p_fixed' => '1', 'p_trigger_id' => '0', 'p_duration' => '600', 'p_author' => 'commander', 'p_comment' => $marker,
	), $fields));

	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toContain($message);

	usleep(500000);

	expect(npc_ls_naemon('downtimes', array('id'), array(NpcLql::filter('comment', '=', $marker))))->toBe(array());
})->with(array(
	'end before start'          => array(array('p_end_time' => '1'), 'The end time must be after the start time.'),
	'flexible without duration' => array(array('p_fixed' => '0', 'p_duration' => '0'), 'needs a duration'),
	'not a number'              => array(array('p_duration' => '10m'), 'duration must be a whole number'),
));

/** A request to npc.php as the named user that answers with a page. */
function npc_ls_page_request($user, $method, array $fields) {
	$state = $GLOBALS['npc_ls'];

	if ($method === 'POST') {
		$fields['__csrf_magic'] = $state['tokens'][$user];
	}

	return npc_http($state['server'], $method, 'plugins/npc/npc.php', $fields, $state['jars'][$user], 'livestatus');
}

it('keeps the Import tab from a user without the Devices realm', function () {
	$page = npc_ls_page('viewer', 'import');

	expect($page['body'])->not->toContain('tab=import');
	expect($page['body'])->not->toContain("id='npc-import'");

	$ids     = array_column(npc_ls_items(npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'getHosts', 'limit' => '50'))), 'host_object_id', 'host_name');
	$refused = npc_ls_page_request('viewer', 'POST', array('module' => 'import', 'action' => 'save', 'selected_items' => (string) $ids['new1'], 'template_id' => '0'));

	expect($refused['body'])->toContain('You do not have permission to add devices');
	expect((int) $GLOBALS['npc_ls']['db']->query('SELECT COUNT(*) FROM host WHERE id > ' . (int) $GLOBALS['npc_ls']['max_device'])->fetchColumn())->toBe(0);
});

it('imports Nagios hosts as Cacti devices after a confirmation', function () {
	$db   = $GLOBALS['npc_ls']['db'];
	$ids  = array_column(npc_ls_items(npc_ls_request('viewer', 'GET', array('module' => 'hosts', 'action' => 'getHosts', 'limit' => '50'))), 'host_object_id', 'host_name');
	$list = npc_ls_page('importer', 'import');

	expect($list['status'])->toBe(200);

	foreach ($ids as $id) {
		expect($list['body'])->toContain("name='chk_" . $id . "'");
	}

	$confirm = npc_ls_page_request('importer', 'POST', array(
		'module' => 'import', 'action' => 'confirm', 'chk_' . $ids['new1'] => 'on', 'chk_' . $ids['v6host'] => 'on', 'template_id' => '0',
	));

	expect($confirm['status'])->toBe(200);
	expect($confirm['body'])->toContain('<td>new1</td><td>192.0.2.41</td><td>A new device is added</td>');
	expect($confirm['body'])->toContain('<td>v6host</td><td>2001:db8::10</td><td>A new device is added</td>');
	expect((int) $db->query('SELECT COUNT(*) FROM host WHERE id > ' . (int) $GLOBALS['npc_ls']['max_device'])->fetchColumn())->toBe(0);

	preg_match("/name='cache_id' value='([0-9a-f]{16})'/", $confirm['body'], $cache);
	preg_match("/name='selected_items' value='([0-9,]+)'/", $confirm['body'], $selected);

	$save = npc_ls_page_request('importer', 'POST', array(
		'module' => 'import', 'action' => 'save', 'selected_items' => $selected[1], 'template_id' => '0', 'cache_id' => $cache[1],
	));

	expect($save['status'])->toBe(302);

	$devices = $db->query('SELECT description, hostname, CAST(npc_host_object_id AS SIGNED) AS npc_host_object_id FROM host WHERE id > ' . (int) $GLOBALS['npc_ls']['max_device'] . ' ORDER BY description')->fetchAll(PDO::FETCH_ASSOC);

	expect($devices)->toBe(array(
		array('description' => 'new1', 'hostname' => '192.0.2.41', 'npc_host_object_id' => (int) $ids['new1']),
		array('description' => 'v6host', 'hostname' => '2001:db8::10', 'npc_host_object_id' => (int) $ids['v6host']),
	));

	$after = npc_ls_page('importer', 'import');

	expect($after['body'])->not->toContain("name='chk_" . $ids['new1'] . "'");
	expect($after['body'])->toContain('new1: added as Cacti device');

	/* A second save of the same selection adds nothing */
	npc_ls_page_request('importer', 'POST', array(
		'module' => 'import', 'action' => 'save', 'selected_items' => $selected[1], 'template_id' => '0', 'cache_id' => $cache[1],
	));

	expect((int) $db->query('SELECT COUNT(*) FROM host WHERE id > ' . (int) $GLOBALS['npc_ls']['max_device'])->fetchColumn())->toBe(2);
});
