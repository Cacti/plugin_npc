<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/backend.php: which backend the settings select,
 * the NDO backend running the queries the controllers ran before, and the
 * Livestatus backend turning Livestatus rows into the shapes the controllers
 * return. The Livestatus rows come from a client that answers from a table of
 * canned rows and records each query; the database helpers are the bootstrap
 * stubs.
 */

require_once __DIR__ . '/support/livestatus.php';

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';

	foreach (array('hosts', 'services', 'comments', 'downtime', 'logentries', 'nagios', 'hostgroups', 'servicegroups') as $controller) {
		npc_test_load(dirname(__DIR__, 2) . '/controllers/' . $controller . '.php');
	}

	if (!class_exists('NpcCannedLivestatusClient')) {
		/** A client that answers from canned rows and records the queries. */
		class NpcCannedLivestatusClient extends NpcLivestatusClient {
			public $tables  = array();
			public $queries = array();
			public $sent    = array();

			public function __construct() {
				parent::__construct('localhost:6557', 1);
			}

			public function query($lql) {
				$this->queries[] = $lql;
				preg_match('/^GET (\w+)/', $lql, $match);

				return $this->tables[$match[1]] ?? array();
			}

			public function command($command) {
				$this->sent[] = $command;

				return true;
			}
		}
	}
});

beforeEach(function () {
	$GLOBALS['__test_config']       = array();
	$GLOBALS['__test_db_results']   = array();
	$GLOBALS['__test_db_fetch_log'] = array();
	$GLOBALS['__test_db_calls']     = array();
});

afterEach(function () {
	$GLOBALS['__test_config']     = array();
	$GLOBALS['__test_db_results'] = array();
	npc_fake_livestatus_stop();
});

/** A Livestatus backend over canned rows, with object ids from npc_objects rows. */
function npc_canned_backend(array $tables, array $objects = array()) {
	$client         = new NpcCannedLivestatusClient();
	$client->tables = $tables;

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_objects'] = $objects;

	return array(new NpcLivestatusBackend('localhost:6557', 1, $client), $client);
}

/** Only the Filter, Stats and combining lines of a recorded query. */
function npc_query_lines($lql) {
	return array_values(array_filter(explode("\n", $lql), function ($line) {
		return preg_match('/^(Filter|Stats|StatsAnd|And|Or|Limit):/', $line);
	}));
}

/** A hosts table row in the order of NpcLivestatusBackend::HOST_COLUMNS. */
function npc_ls_host($name, $state, $checked, array $override = array()) {
	$row = array_fill_keys(NpcLivestatusBackend::HOST_COLUMNS, '');
	$row = array_merge($row, array(
		'name' => $name, 'display_name' => $name, 'alias' => ucfirst($name), 'address' => '192.0.2.1',
		'state' => $state, 'has_been_checked' => $checked, 'state_type' => 1,
		'plugin_output' => 'output of ' . $name, 'current_attempt' => 1, 'max_check_attempts' => 3,
		'last_check' => $checked ? 1767225600 : 0, 'next_check' => 0, 'last_state_change' => 1767225600,
		'acknowledged' => 0, 'scheduled_downtime_depth' => 0,
	), $override);

	return array_values($row);
}

/** A services table row in the order of NpcLivestatusBackend::SERVICE_COLUMNS. */
function npc_ls_service($host, $description, $state, $checked, array $override = array()) {
	$row = array_fill_keys(NpcLivestatusBackend::SERVICE_COLUMNS, '');
	$row = array_merge($row, array(
		'host_name' => $host, 'host_alias' => ucfirst($host), 'host_address' => '192.0.2.1',
		'description' => $description, 'display_name' => $description, 'state' => $state,
		'has_been_checked' => $checked, 'plugin_output' => $description . ' output',
		'current_attempt' => 1, 'max_check_attempts' => 3, 'last_check' => 1767225600,
		'last_state_change' => 1767225600, 'acknowledged' => 0, 'scheduled_downtime_depth' => 0,
	), $override);

	return array_values($row);
}

it('selects the NDO backend unless Livestatus is chosen', function ($setting, string $class) {
	$GLOBALS['__test_config'] = array('npc_backend' => $setting, 'npc_livestatus_address' => 'localhost:6557');

	expect(npc_backend())->toBeInstanceOf($class);
})->with(array(
	'not set'    => array('', NpcNdoBackend::class),
	'ndo'        => array('ndo', NpcNdoBackend::class),
	'other text' => array('mk-livestatus', NpcNdoBackend::class),
	'livestatus' => array('livestatus', NpcLivestatusBackend::class),
));

it('runs the NDO comment queries with the conditions the controllers used before', function (callable $call, string $where, array $params) {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_comments c'] = array(array('author_name' => 'ann', 'comment_data' => 'Looking', 'object_id' => 17));

	$call(new NpcCommentsController());

	$queries = array_values(array_filter($GLOBALS['__test_db_fetch_log'], function ($query) {
		return strpos($query['sql'], 'FROM npc_comments c') !== false;
	}));

	expect($queries)->toHaveCount(2);

	foreach ($queries as $query) {
		expect(preg_replace('/\s+/', ' ', $query['sql']))->toContain($where);
		expect($query['params'])->toBe($params);
	}
})->with(array(
	'acknowledgement' => array(fn ($c) => $c->getAck(17), 'WHERE c.entry_type = 4 AND c.object_id = ?', array(17)),
	'last comment'    => array(fn ($c) => $c->getLastComment(17), 'WHERE c.entry_type != 4 AND c.object_id = ?', array(17)),
	'host comments'   => array(fn ($c) => $c->getHostComments(), 'WHERE o.objecttype_id = 1', array()),
	'service comments' => array(fn ($c) => $c->getServiceComments(), 'WHERE o.objecttype_id = 2', array()),
	'all comments'    => array(fn ($c) => $c->getComments(), 'LEFT JOIN npc_hosts h ON c.object_id = h.host_object_id', array()),
));

it('runs the NDO downtime queries with the conditions the controllers used before', function (string $method, string $where) {
	(new NpcDowntimeController())->$method();

	$query = $GLOBALS['__test_db_fetch_log'][1];

	expect(preg_replace('/\s+/', ' ', $query['sql']))->toContain($where);
})->with(array(
	'host downtime'    => array('getHostDowntime', 'WHERE o.objecttype_id = 1 ORDER BY'),
	'service downtime' => array('getServiceDowntime', 'WHERE o.objecttype_id = 2 ORDER BY'),
	'all downtime'     => array('getDowntime', 'ON d.instance_id = i.instance_id ORDER BY'),
));

it('builds the state filters, with unchecked objects as pending', function (string $state, string $type, array $lines) {
	[$backend] = npc_canned_backend(array());

	expect($backend->stateFilter($state, $type, (new NpcHostsController())->stringToState))->toBe($lines);
})->with(array(
	'any host'        => array('any', 'host', array()),
	'any service'     => array('any', 'service', array()),
	'up'              => array('up', 'host', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'And: 2')),
	'pending'         => array('pending', 'service', array('Filter: has_been_checked = 0')),
	'service problems' => array('not_ok', 'service', array('Filter: has_been_checked = 1', 'Filter: state = 1', 'Filter: state = 2', 'Filter: state = 3', 'Or: 3', 'And: 2')),
	'unknown name'    => array('nonsense', 'host', array()),
));

it('turns the search into case-insensitive substring filters', function () {
	[$backend] = npc_canned_backend(array());

	$query               = new NpcHostsController();
	$query->searchString = 'web.1 (a|b)*';
	$query->searchFields = json_encode(array('host_name', 'output', 'no_such_field'));

	expect($backend->searchFilter($query, array('host_name' => 'name', 'output' => 'plugin_output')))->toBe(array(
		'Filter: name ~~ web\.1 \(a\|b\)\*',
		'Filter: plugin_output ~~ web\.1 \(a\|b\)\*',
		'Or: 2',
	));
});

it('ignores a search whose fields are not a JSON list', function (string $fields) {
	[$backend] = npc_canned_backend(array());

	$query               = new NpcHostsController();
	$query->searchString = 'web';
	$query->searchFields = $fields;

	expect($backend->searchFilter($query, array('host_name' => 'name')))->toBe(array());
})->with(array('not JSON' => array('host_name'), 'a string' => array('"host_name"')));

it('refuses a search that would add a line to the query', function () {
	[$backend, $client] = npc_canned_backend(array());

	$query               = new NpcHostsController();
	$query->searchString = "web\nCOMMAND [1] DISABLE_NOTIFICATIONS";
	$query->searchFields = json_encode(array('host_name'));

	expect(fn () => $backend->hosts($query))->toThrow(NpcLivestatusException::class, 'Invalid Livestatus value');
	expect($client->queries)->toBe(array());
});

it('lists hosts in the NDO shape with pending, times, ids and graphs', function () {
	[$backend, $client] = npc_canned_backend(
		array('hosts' => array(
			npc_ls_host('web1', 0, 1, array('acknowledged' => 1, 'perf_data' => 'rta=1ms')),
			npc_ls_host('new1', 0, 0),
			npc_ls_host('db1', 1, 1),
		)),
		array(
			array('name1' => 'web1', 'name2' => '', 'object_id' => 11),
			array('name1' => 'new1', 'name2' => '', 'object_id' => 12),
			array('name1' => 'db1', 'name2' => '', 'object_id' => 13),
		)
	);

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_host_graphs'] = array(array('id' => 11, 'local_graph_id' => 42));

	$query = new NpcHostsController();
	$rows  = $backend->hosts($query);

	expect(array_column($rows, 'host_name'))->toBe(array('db1', 'new1', 'web1'));
	expect($query->numRecords)->toBe(3);
	expect($rows[1]['current_state'])->toBe(-1);
	expect($rows[1]['last_check'])->toBe('0000-00-00 00:00:00');
	expect($rows[2])->toMatchArray(array(
		'host_object_id'                => 11,
		'current_state'                 => 0,
		'output'                        => 'output of web1',
		'perfdata'                      => 'rta=1ms',
		'problem_has_been_acknowledged' => 1,
		'last_check'                    => date('Y-m-d H:i:s', 1767225600),
		'local_graph_id'                => 42,
		'alias'                         => 'Web1',
	));
	expect($rows[0]['local_graph_id'])->toBeNull();
	expect(npc_query_lines($client->queries[0]))->toBe(array());
});

it('pages and sorts a listing the way the NDO query does', function (array $props, array $expected, int $total) {
	$hosts = array();

	foreach (array('e', 'b', 'd', 'a', 'c') as $i => $name) {
		$hosts[] = npc_ls_host($name, $i % 2, 1);
	}

	[$backend] = npc_canned_backend(array('hosts' => $hosts));

	$query = new NpcHostsController();

	foreach ($props as $name => $value) {
		$query->$name = $value;
	}

	expect(array_column($backend->hosts($query), 'host_name'))->toBe($expected);
	expect($query->numRecords)->toBe($total);
})->with(array(
	'first page'          => array(array('limit' => 2), array('a', 'b'), 5),
	'last page'           => array(array('limit' => 2, 'currentPage' => 3), array('e'), 5),
	'past the end'        => array(array('limit' => 2, 'currentPage' => 9), array(), 5),
	'name descending'     => array(array('sort' => 'host_name', 'dir' => 'DESC', 'limit' => 3), array('e', 'd', 'c'), 5),
	'state then default'  => array(array('sort' => 'current_state', 'dir' => 'ASC', 'limit' => 5), array('e', 'd', 'c', 'b', 'a'), 5),
	'unknown sort column' => array(array('sort' => 'perfdata', 'dir' => 'DESC', 'limit' => 2), array('a', 'b'), 5),
));

it('filters hosts by state and by the requested id', function () {
	[$backend, $client] = npc_canned_backend(array('hosts' => array()));

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => null);

	$query        = new NpcHostsController();
	$query->state = 'down';
	$query->id    = 11;

	$backend->hosts($query);

	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: has_been_checked = 1', 'Filter: state = 1', 'And: 2', 'Filter: name = web1'));
});

it('lists nothing for an id that is not an object of the listing type', function () {
	[$backend, $client] = npc_canned_backend(array());

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 2, 'name1' => 'web1', 'name2' => 'Load');

	$query     = new NpcHostsController();
	$query->id = 21;

	expect($backend->hosts($query))->toBe(array());
	expect($query->numRecords)->toBe(0);
	expect($client->queries)->toBe(array());
});

it('lists services with their host, hostgroup and acknowledgement filters', function () {
	[$backend, $client] = npc_canned_backend(
		array(
			'hostgroups' => array(array('web-servers')),
			'services'   => array(npc_ls_service('web1', 'Load', 2, 1), npc_ls_service('web1', 'HTTP', 0, 1)),
		),
		array(
			array('name1' => 'web1', 'name2' => '', 'object_id' => 11),
			array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21),
			array('name1' => 'web1', 'name2' => 'HTTP', 'object_id' => 22),
		)
	);

	$query            = new NpcServicesController();
	$query->state     = 'critical';
	$query->hostgroup = 'Web Servers';
	$query->unhandled = '1';

	$rows = $backend->services($query);

	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: alias = Web Servers'));
	expect(npc_query_lines($client->queries[1]))->toBe(array(
		'Filter: has_been_checked = 1', 'Filter: state = 2', 'And: 2',
		'Filter: acknowledged = 0',
		'Filter: host_groups >= web-servers',
	));
	expect(array_column($rows, 'service_description'))->toBe(array('HTTP', 'Load'));
	expect($rows[1])->toMatchArray(array('host_object_id' => 11, 'service_object_id' => 21, 'host_name' => 'web1', 'current_state' => 2, 'host_alias' => 'Web1'));
});

it('lists no services for a hostgroup alias Livestatus does not know', function () {
	[$backend, $client] = npc_canned_backend(array('hostgroups' => array()));

	$query            = new NpcServicesController();
	$query->hostgroup = 'nobody';

	expect($backend->services($query))->toBe(array());
	expect($client->queries)->toHaveCount(1);
});

it('counts hosts and services per state with one Stats query each', function () {
	[$backend, $client] = npc_canned_backend(array('hosts' => array(array(1, 2, 3, 4)), 'services' => array(array(5, 6, 7, 8, 9))));

	expect($backend->hostStateCounts(new NpcHostsController()))->toBe(array('down' => 3, 'unreachable' => 4, 'up' => 2, 'pending' => 1));
	expect($backend->serviceStateCounts(new NpcServicesController()))->toBe(array('critical' => 8, 'warning' => 7, 'unknown' => 9, 'ok' => 6, 'pending' => 5));
	expect(npc_query_lines($client->queries[0]))->toBe(array(
		'Stats: has_been_checked = 0',
		'Stats: has_been_checked = 1', 'Stats: state = 0', 'StatsAnd: 2',
		'Stats: has_been_checked = 1', 'Stats: state = 1', 'StatsAnd: 2',
		'Stats: has_been_checked = 1', 'Stats: state = 2', 'StatsAnd: 2',
	));
});

it('refuses a count answer with the wrong number of values', function () {
	[$backend] = npc_canned_backend(array('hosts' => array(array(1, 2))));

	expect(fn () => $backend->hostStateCounts(new NpcHostsController()))->toThrow(NpcLivestatusException::class, 'unexpected count');
});

it('answers the summary actions through the selected backend', function () {
	$server = npc_fake_livestatus('ok', 'tcp', '[[1,2,3,4]]');

	$GLOBALS['__test_config'] = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $server['address']);

	expect(json_decode((new NpcHostsController())->summary(), true)['data'][0])->toBe(array('down' => 3, 'unreachable' => 4, 'up' => 2, 'pending' => 1));
});

it('maps comments and selects acknowledgements and objects', function () {
	[$backend, $client] = npc_canned_backend(
		array('comments' => array(
			array(7, 2, 1, 'web1', 'Load', 'ann', 'Looking', 1767225600, 4, 1, 1, 0, 0, 'server.png', 'Server'),
			array(8, 1, 0, 'web1', '', 'bob', 'Rebooted', 1767225700, 1, 0, 1, 0, 0, '', ''),
		)),
		array(
			array('name1' => 'web1', 'name2' => '', 'object_id' => 11),
			array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21),
		)
	);

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 2, 'name1' => 'web1', 'name2' => 'Load');

	$query = new NpcCommentsController();
	$rows  = $backend->comments($query, 2, 21, true);

	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: type = 2', 'Filter: entry_type = 4', 'Filter: host_name = web1', 'Filter: service_description = Load'));
	expect($rows[0])->toMatchArray(array('internal_comment_id' => 8, 'author_name' => 'bob', 'object_id' => 11, 'service_description' => null));
	expect($rows[1])->toMatchArray(array('internal_comment_id' => 7, 'author_name' => 'ann', 'comment_data' => 'Looking', 'object_id' => 21, 'entry_type' => 4, 'is_persistent' => 1, 'host_icon_image' => 'server.png'));
	expect($query->numRecords)->toBe(2);

	expect($backend->latestComments($query, array(21, 11)))->toBe(array(
		11 => array('comment' => 'bob*|*Rebooted'),
		21 => array('acknowledgement' => 'ann*|*Looking'),
	));
});

it('maps downtime, the event log and the process status', function () {
	$now = time();

	[$backend, $client] = npc_canned_backend(
		array(
			'downtimes' => array(array(3, 0, 0, 'db1', '', 'ann', 'Patching', $now - 60, $now - 30, $now + 3600, 1, 3600, 0)),
			'log'       => array(array($now - 10, 1, 1, 'first'), array($now - 5, 2, 1, 'second')),
			'status'    => array(array('1.6.0', 42, $now - 100, $now - 1, 0, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0)),
		),
		array(array('name1' => 'db1', 'name2' => '', 'object_id' => 13))
	);

	$downtime = $backend->downtime(new NpcDowntimeController(), 1);

	expect($downtime[0])->toMatchArray(array('host_name' => 'db1', 'author_name' => 'ann', 'is_fixed' => 1, 'duration' => 3600, 'object_id' => 13, 'internal_downtime_id' => 3, 'was_started' => 1, 'downtime_type' => 2));
	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: is_service = 0'));

	expect(array_column($backend->logEntries(new NpcLogentriesController()), 'logentry_data'))->toBe(array('second', 'first'));
	expect(npc_query_lines($client->queries[1])[0])->toMatch('/^Filter: time >= \d+$/');

	$status = $backend->processInfo(new NpcNagiosController());

	expect($status[0])->toMatchArray(array('program_version' => '1.6.0', 'process_id' => 42, 'notifications_enabled' => 1, 'last_log_rotation' => '0000-00-00 00:00:00', 'program_end_time' => '0000-00-00 00:00:00'));
});

it('lists hostgroup and servicegroup members with their states', function () {
	[$backend] = npc_canned_backend(
		array(
			'hostgroups'    => array(array('backend', 'Backend')),
			'servicegroups' => array(array('web', 'Web Checks')),
			'hosts'         => array(array('new1', array('backend'), 0, 0, ''), array('db1', array('backend'), 1, 1, 'down'), array('web1', array(), 0, 1, 'up')),
			'services'      => array(array_merge(npc_ls_service('web1', 'HTTP', 0, 1), array(array('web')))),
		),
		array(
			array('name1' => 'backend', 'name2' => '', 'object_id' => 31),
			array('name1' => 'web', 'name2' => '', 'object_id' => 41),
		)
	);

	$hostgroups = $backend->hostgroups(new NpcHostgroupsController());

	expect(array_column($hostgroups, 'host_name'))->toBe(array('db1', 'new1'));
	expect(array_column($hostgroups, 'current_state'))->toBe(array(1, -1));
	expect($hostgroups[0])->toMatchArray(array('hostgroup_name' => 'backend', 'alias' => 'Backend', 'hostgroup_object_id' => 31));

	$servicegroups = $backend->servicegroups(new NpcServicegroupsController());

	expect($servicegroups)->toHaveCount(1);
	expect($servicegroups[0])->toMatchArray(array('servicegroup_name' => 'web', 'alias' => 'Web Checks', 'host_name' => 'web1', 'service_description' => 'HTTP', 'current_state' => 0, 'servicegroup_object_id' => 41));
});

it('adds an npc_objects row for a name that has no id yet', function () {
	[$backend] = npc_canned_backend(array(), array());

	$backend->objectIds(1, array(array('web1', ''), array(str_repeat('x', 129), '')));

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT INTO npc_objects') === 0;
	}));

	expect($inserts)->toHaveCount(1);
	expect($inserts[0]['params'])->toBe(array(1, 'web1', ''));
});

it('reports what is missing before a command can be sent', function (string $backend, array $config, $expected) {
	$GLOBALS['__test_config'] = $config + array('npc_backend' => $backend);

	$error = npc_backend()->commandSetupError();

	if ($expected === null) {
		expect($error)->toBeNull();
	} else {
		expect($error)->toContain($expected);
	}
})->with(array(
	'NDO without a path'          => array('ndo', array(), 'Command File Path must be set'),
	'NDO with a missing file'     => array('ndo', array('npc_nagios_cmd_path' => '/nonexistent/nagios.cmd'), 'does not exist'),
	'Livestatus without address'  => array('livestatus', array(), 'Livestatus address must be set'),
	'Livestatus with a bad one'   => array('livestatus', array('npc_livestatus_address' => '../live'), 'Livestatus address must be set'),
	'Livestatus with an address'  => array('livestatus', array('npc_livestatus_address' => 'localhost:6557'), null),
));

it('sends a command through Livestatus and not to the command file', function () {
	$server = npc_fake_livestatus('ok', 'unix');
	$file   = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');

	$GLOBALS['__test_config'] = array(
		'npc_backend'            => 'livestatus',
		'npc_livestatus_address' => $server['address'],
		'npc_nagios_commands'    => 'on',
		'npc_nagios_cmd_path'    => $file,
	);

	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ADD_SVC_COMMENT', 'host_name' => 'web1', 'service_description' => 'Load', 'persistent' => 'true', 'author' => 'ann', 'comment' => 'Looking')), true);

	expect($out)->toBe(array('success' => true));

	for ($try = 0; $try < 50 && npc_fake_requests($server) === array(); $try++) {
		usleep(20000);
	}

	expect(npc_fake_requests($server))->toHaveCount(1);
	expect(npc_fake_requests($server)[0])->toMatch("/^COMMAND \\[\\d+\\] ADD_SVC_COMMENT;web1;Load;1;ann;Looking\n\n$/");
	expect(file_get_contents($file))->toBe('');
});

it('reports a Livestatus command that cannot be delivered and logs the reason', function () {
	$GLOBALS['__test_config']    = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => '/nonexistent/live', 'npc_nagios_commands' => 'on');
	$GLOBALS['__test_cacti_log'] = array();

	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS')), true);

	expect($out)->toBe(array('success' => false, 'msg' => 'The command could not be sent to Livestatus. The Cacti log has the details.'));
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('The Livestatus path is not a socket');
});

it('does not show the command file path to the user', function () {
	$GLOBALS['__test_config']    = array('npc_nagios_cmd_path' => '/nonexistent/secret/nagios.cmd');
	$GLOBALS['__test_cacti_log'] = array();

	$error = npc_backend()->commandSetupError();

	expect($error)->not->toContain('/nonexistent/secret');
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('/nonexistent/secret/nagios.cmd');
});

it('selects services by id and by a hostgroup alias several groups share', function () {
	[$backend, $client] = npc_canned_backend(array('hostgroups' => array(array('web-a'), array('web-b'))));

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 2, 'name1' => 'web1', 'name2' => 'Load');

	$query            = new NpcServicesController();
	$query->id        = 21;
	$query->hostgroup = 'Web';

	$backend->services($query);

	expect(npc_query_lines($client->queries[1]))->toBe(array(
		'Filter: host_name = web1', 'Filter: description = Load',
		'Filter: host_groups >= web-a', 'Filter: host_groups >= web-b', 'Or: 2',
	));
});

it('lists no services for an id that is not a service', function () {
	[$backend, $client] = npc_canned_backend(array());

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => null);

	$query     = new NpcServicesController();
	$query->id = 11;

	expect($backend->services($query))->toBe(array());
	expect($client->queries)->toBe(array());
});

it('lists the service states of one host, pending when unchecked', function () {
	[$backend, $client] = npc_canned_backend(array('services' => array(array(2, 1), array(0, 0))));

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => null);

	expect($backend->serviceStatesByHost(new NpcServicesController(), 11))->toBe(array(array('current_state' => 2), array('current_state' => -1)));
	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: host_name = web1'));

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array();

	expect($backend->serviceStatesByHost(new NpcServicesController(), 99))->toBe(array());
});

it('gives the state of a host by name', function (array $rows, $expected) {
	[$backend] = npc_canned_backend(array('hosts' => $rows));

	expect($backend->hostStateByName(new NpcServicegroupsController(), 'web1'))->toBe($expected);
})->with(array(
	'checked'   => array(array(array(1, 1)), 1),
	'unchecked' => array(array(array(0, 0)), -1),
	'unknown'   => array(array(), '0'),
));

it('selects host comments that are not acknowledgements and sorts them', function () {
	[$backend, $client] = npc_canned_backend(
		array('comments' => array(
			array(5, 1, 0, 'web1', '', 'ann', 'same', 1767225600, 1, 0, 1, 0, 0, '', ''),
			array(4, 1, 0, 'web1', '', 'ann', 'same', 1767225600, 1, 0, 1, 0, 0, '', ''),
		)),
		array(array('name1' => 'web1', 'name2' => '', 'object_id' => 11))
	);

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => null);

	$query       = new NpcCommentsController();
	$query->sort = 'author_name';
	$query->dir  = 'ASC';

	expect(array_column($backend->comments($query, 1, 11, false), 'internal_comment_id'))->toBe(array(4, 5));
	expect(npc_query_lines($client->queries[0]))->toBe(array('Filter: type = 1', 'Filter: entry_type != 4', 'Filter: host_name = web1', 'Filter: is_service = 0'));
});

it('lists no comments of an object that is not known', function () {
	[$backend, $client] = npc_canned_backend(array());

	$query     = new NpcCommentsController();
	$query->id = 404;

	expect($backend->comments($query))->toBe(array());
	expect($query->numRecords)->toBe(0);
	expect($client->queries)->toBe(array());
});

it('gives no latest comments without ids and skips other objects', function () {
	[$backend, $client] = npc_canned_backend(
		array('comments' => array(array(7, 1, 0, 'db1', '', 'ann', 'other', 1767225600, 1, 0, 1, 0, 0, '', ''))),
		array(array('name1' => 'db1', 'name2' => '', 'object_id' => 13))
	);

	expect($backend->latestComments(new NpcCommentsController(), array()))->toBe(array());
	expect($client->queries)->toBe(array());
	expect($backend->latestComments(new NpcCommentsController(), array(11)))->toBe(array());
});

it('lists downtime newest first and pages it', function () {
	$now = time();

	[$backend] = npc_canned_backend(
		array('downtimes' => array(
			array(1, 1, 1, 'web1', 'Load', 'ann', 'later', $now, $now + 600, $now + 1200, 0, 600, 0),
			array(2, 0, 1, 'web1', 'Load', 'ann', 'now', $now, $now - 60, $now + 600, 1, 660, 0),
		)),
		array(array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21))
	);

	$query        = new NpcDowntimeController();
	$query->limit = 1;
	$rows         = $backend->downtime($query, 2);

	expect($query->numRecords)->toBe(2);
	expect($rows)->toHaveCount(1);
	expect($rows[0])->toMatchArray(array('comment_data' => 'later', 'downtime_type' => 1, 'was_started' => 0, 'service_description' => 'Load', 'object_id' => 21));
});

it('gives no process status when Livestatus returns none', function () {
	[$backend] = npc_canned_backend(array('status' => array()));

	expect($backend->processInfo(new NpcNagiosController()))->toBe(array());
});

it('lists the members of the requested host and service group only', function () {
	[$backend] = npc_canned_backend(
		array(
			'hostgroups'    => array(array('backend', 'Backend'), array('web-servers', 'Web Servers')),
			'servicegroups' => array(array('web', 'Web Checks'), array('db', 'Databases')),
			'hosts'         => array(array('db1', array('backend'), 1, 1, 'down'), array('web1', array('web-servers'), 0, 1, 'up')),
			'services'      => array(
				array_merge(npc_ls_service('web1', 'HTTP', 0, 1), array(array('web'))),
				array_merge(npc_ls_service('db1', 'MySQL', 2, 1), array(array('db'))),
				array_merge(npc_ls_service('web1', 'Load', 2, 1), array(array('web'))),
			),
		),
		array(
			array('name1' => 'backend', 'name2' => '', 'object_id' => 31),
			array('name1' => 'web-servers', 'name2' => '', 'object_id' => 32),
			array('name1' => 'web', 'name2' => '', 'object_id' => 41),
			array('name1' => 'db', 'name2' => '', 'object_id' => 42),
		)
	);

	$hostgroups     = new NpcHostgroupsController();
	$hostgroups->id = 32;

	expect(array_column($backend->hostgroups($hostgroups), 'host_name'))->toBe(array('web1'));

	$servicegroups     = new NpcServicegroupsController();
	$servicegroups->id = 41;

	expect(array_column($backend->servicegroups($servicegroups), 'service_description'))->toBe(array('HTTP', 'Load'));
});

it('builds a state filter for problems and pending together', function () {
	[$backend] = npc_canned_backend(array());

	$controller                          = new NpcHostsController();
	$controller->stringToState['custom'] = '-1,1';

	expect($backend->stateFilter('custom', 'host', $controller->stringToState))->toBe(array(
		'Filter: has_been_checked = 1', 'Filter: state = 1', 'And: 2',
		'Filter: has_been_checked = 0', 'Or: 2',
	));
});

it('looks up no graphs for a listing without objects', function () {
	[$backend] = npc_canned_backend(array('hosts' => array(npc_ls_host(str_repeat('h', 129), 0, 1))), array());

	$rows = $backend->hosts(new NpcHostsController());

	expect($rows[0]['host_object_id'])->toBe(0);
	expect($rows[0]['local_graph_id'])->toBeNull();
	expect(array_filter($GLOBALS['__test_db_fetch_log'], fn ($query) => strpos($query['sql'], 'npc_host_graphs') !== false))->toBe(array());
});

it('reports why the NDO command file cannot take a command', function () {
	$GLOBALS['__test_config'] = array('npc_nagios_cmd_path' => '/nonexistent/nagios.cmd');

	expect((new NpcNdoBackend())->sendCommand('[1] ENABLE_NOTIFICATIONS'))->toContain('does not exist');
});

it('reads the NDO process status through the NDO backend', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_programstatus'] = array(array('instance_id' => 1));
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_processevents'] = array(array('program_version' => '3.2.3'));

	expect(json_decode((new NpcNagiosController())->getProgramStatus(), true)['data'][0]['program_version'])->toBe('3.2.3');
});

/** The status row of the Livestatus status table, in the backend's column order. */
function npc_ls_status_row() {
	return array('1.6.0', 42, 1767225600, 1767225660, 0, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0);
}

it('fills the process screens from Livestatus', function () {
	$server = npc_fake_livestatus('ok', 'tcp', array('status' => array(npc_ls_status_row())));

	$GLOBALS['__test_config'] = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $server['address'], 'npc_date_format' => 'Y-m-d', 'npc_time_format' => 'H:i');

	$controller = new NpcNagiosController();

	expect(json_decode($controller->getProgramStatus(), true)['data'][0]['program_version'])->toBe('1.6.0');

	$grid = json_decode($controller->getProcessInfoGrid(), true)['data'];

	expect($grid[0]['value'])->toBe('1.6.0');
	expect($grid[2]['value'])->toBe(42);
});

it('fills the host and service detail screens from Livestatus', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_objects'] = array(
		array('name1' => 'web1', 'name2' => '', 'object_id' => 11),
		array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21),
		array('name1' => 'web-servers', 'name2' => '', 'object_id' => 32),
	);

	$server = npc_fake_livestatus('ok', 'tcp', array('hosts' => array(npc_ls_host('web1', 0, 1))));

	$GLOBALS['__test_config'] = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $server['address'], 'npc_date_format' => 'Y-m-d', 'npc_time_format' => 'H:i');

	$host = json_decode((new NpcHostsController())->getStateInfo(), true)['data'];

	expect($host[1]['value'])->toBe('output of web1');

	/* The service screen also lists the hostgroups of the host */
	$server = npc_fake_livestatus('ok', 'tcp', array(
		'hosts'      => array(array('web1', array('web-servers'), 0, 1, 'up')),
		'hostgroups' => array(array('web-servers', 'Web Servers')),
		'services'   => array(npc_ls_service('web1', 'Load', 2, 1)),
	));

	$GLOBALS['__test_config']['npc_livestatus_address'] = $server['address'];

	$service = json_decode((new NpcServicesController())->getStateInfo(), true)['data'];

	expect($service[1]['value'])->toBe('Load output');
	expect($service[8]['value'])->toBe('web-servers');
});

it('takes the host icon of a service comment from Livestatus', function () {
	$server = npc_fake_livestatus('ok', 'tcp', array('comments' => array(
		array(7, 2, 1, 'web1', 'Load', 'ann', 'Looking', 1767225600, 1, 1, 1, 0, 0, 'server.png', 'Server'),
	)));

	$GLOBALS['__test_config'] = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $server['address']);

	$items = json_decode((new NpcCommentsController())->getServiceComments(), true)['response']['value']['items'];

	expect($items[0])->toMatchArray(array('host_icon_image' => 'server.png', 'host_icon_image_alt' => 'Server'));
	expect(array_filter($GLOBALS['__test_db_fetch_log'], fn ($query) => strpos($query['sql'], 'FROM npc_services s') !== false))->toBe(array());
});

it('sends the host downtime of a hostgroup as a second command', function () {
	$server = npc_fake_livestatus('ok', 'unix');

	$GLOBALS['__test_config'] = array('npc_backend' => 'livestatus', 'npc_livestatus_address' => $server['address'], 'npc_nagios_commands' => 'on');

	$out = json_decode((new NpcNagiosController())->command(array(
		'command' => 'SCHEDULE_HOSTGROUP_SVC_DOWNTIME', 'hostgroup_name' => 'web-servers', 'start_time' => '1767225600',
		'end_time' => '1767229200', 'fixed' => 'true', 'trigger_id' => '0', 'duration' => '3600', 'author' => 'ann',
		'comment' => 'Patching', 'hosts' => 'true',
	)), true);

	expect($out)->toBe(array('success' => true));

	for ($try = 0; $try < 50 && count(npc_fake_requests($server)) < 2; $try++) {
		usleep(20000);
	}

	$requests = npc_fake_requests($server);

	expect($requests)->toHaveCount(2);
	expect($requests[0])->toContain('SCHEDULE_HOSTGROUP_SVC_DOWNTIME;web-servers;');
	expect($requests[1])->toContain('SCHEDULE_HOSTGROUP_HOST_DOWNTIME;web-servers;');
});
