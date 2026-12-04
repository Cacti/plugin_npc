<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Pins the shape of everything the Livestatus backend hands to the
 * controllers: every field of a mapped row with a value of its own, the type
 * of object id each lookup asks for, what an unknown object gets, and how a
 * listing is sorted and cut into pages.
 */

require_once __DIR__ . '/support/livestatus.php';

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';

	foreach (array('hosts', 'services', 'comments', 'downtime', 'logentries', 'nagios', 'hostgroups', 'servicegroups') as $controller) {
		npc_test_load(dirname(__DIR__, 2) . '/controllers/' . $controller . '.php');
	}

	if (!class_exists('NpcmCannedClient')) {
		/** A client that answers from canned rows and records the queries. */
		class NpcmCannedClient extends NpcLivestatusClient {
			public $tables  = array();
			public $queries = array();

			public function __construct() {
				parent::__construct('localhost:6557', 1);
			}

			public function query($lql) {
				$this->queries[] = $lql;
				preg_match('/^GET (\w+)/', $lql, $match);

				return $this->tables[$match[1]] ?? array();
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

/** A backend over canned rows; $objects are the npc_objects rows every id lookup finds. */
function npcm_backend(array $tables, array $objects = array(), array $graphs = array()) {
	$client         = new NpcmCannedClient();
	$client->tables = $tables;

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_objects'] = $objects;

	foreach ($graphs as $table => $rows) {
		$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM ' . $table] = $rows;
	}

	return array(new NpcLivestatusBackend('localhost:6557', 1, $client), $client);
}

/** The values of the host columns, each with a value of its own. */
function npcm_host($name, array $override = array()) {
	$row = array(
		'name' => $name, 'display_name' => 'Display ' . $name, 'alias' => 'Alias ' . $name, 'address' => '192.0.2.' . strlen($name),
		'state' => 1, 'has_been_checked' => 1, 'state_type' => 0, 'plugin_output' => 'out ' . $name, 'long_plugin_output' => 'long ' . $name,
		'perf_data' => 'perf ' . $name, 'current_attempt' => 2, 'max_check_attempts' => 5, 'last_check' => 1767225600, 'next_check' => 1767225660,
		'last_state_change' => 1767225000, 'acknowledged' => 1, 'acknowledgement_type' => 2, 'scheduled_downtime_depth' => 3, 'is_flapping' => 1,
		'percent_state_change' => 12.5, 'latency' => 0.25, 'execution_time' => 0.5, 'notifications_enabled' => 1, 'active_checks_enabled' => 0,
		'accept_passive_checks' => 1, 'event_handler_enabled' => 0, 'flap_detection_enabled' => 1, 'process_performance_data' => 0,
		'obsess_over_host' => 1, 'check_command' => 'check_ping!1', 'event_handler' => 'restart', 'notes' => 'note ' . $name,
		'notes_url' => 'http://notes/' . $name, 'action_url' => 'http://action/' . $name, 'icon_image' => 'icon.png', 'icon_image_alt' => 'Icon',
	);

	return array_values(array_merge($row, $override));
}

/** The values of the service columns, each with a value of its own. */
function npcm_service($host, $description, array $override = array()) {
	$row = array(
		'host_name' => $host, 'host_alias' => 'Alias ' . $host, 'host_address' => '192.0.2.9', 'host_icon_image' => 'host.png',
		'host_icon_image_alt' => 'Host icon', 'description' => $description, 'display_name' => 'Display ' . $description, 'state' => 2,
		'has_been_checked' => 1, 'state_type' => 1, 'plugin_output' => 'out ' . $description, 'long_plugin_output' => 'long ' . $description,
		'perf_data' => 'perf ' . $description, 'current_attempt' => 3, 'max_check_attempts' => 4, 'last_check' => 1767225600, 'next_check' => 1767225900,
		'last_state_change' => 1767225300, 'acknowledged' => 0, 'acknowledgement_type' => 1, 'scheduled_downtime_depth' => 2, 'is_flapping' => 0,
		'percent_state_change' => 7.5, 'latency' => 0.75, 'execution_time' => 1.5, 'notifications_enabled' => 0, 'active_checks_enabled' => 1,
		'accept_passive_checks' => 0, 'event_handler_enabled' => 1, 'flap_detection_enabled' => 0, 'process_performance_data' => 1,
		'obsess_over_service' => 0, 'check_command' => 'check_http', 'event_handler' => 'handler', 'notes' => 'snote', 'notes_url' => 'http://s/notes',
		'action_url' => 'http://s/action', 'icon_image' => 'svc.png', 'icon_image_alt' => 'Svc icon',
	);

	return array_values(array_merge($row, $override));
}

/** The NDO fields hosts and services share, for a row made by npcm_host() or npcm_service(). */
function npcm_status(array $values) {
	return $values;
}

function npcm_date($time) {
	return date('Y-m-d H:i:s', $time);
}

/** The status fields every host, service and servicegroup row carries, in the order of the rows. */
function npcm_status_keys() {
	return array(
		'output', 'long_output', 'perfdata', 'current_state', 'has_been_checked', 'state_type',
		'current_check_attempt', 'max_check_attempts', 'last_check', 'next_check', 'last_state_change',
		'problem_has_been_acknowledged', 'acknowledgement_type', 'scheduled_downtime_depth', 'is_flapping',
		'percent_state_change', 'latency', 'execution_time', 'notifications_enabled', 'active_checks_enabled',
		'passive_checks_enabled', 'event_handler_enabled', 'flap_detection_enabled', 'process_performance_data',
		'check_command', 'event_handler',
	);
}

/** Name the values of a status block by npcm_status_keys(); a missing or extra value is an error. */
function npcm_status_row(array $values) {
	return array_combine(npcm_status_keys(), $values);
}

/** The status fields expected of a service built by npcm_service() and mapped to a row. */
function npcm_service_status($description) {
	return npcm_status_row(array(
		'out ' . $description,    // output
		'long ' . $description,   // long_output
		'perf ' . $description,   // perfdata
		2,                        // current_state
		1,                        // has_been_checked
		1,                        // state_type
		3,                        // current_check_attempt
		4,                        // max_check_attempts
		npcm_date(1767225600),    // last_check
		npcm_date(1767225900),    // next_check
		npcm_date(1767225300),    // last_state_change
		0,                        // problem_has_been_acknowledged
		1,                        // acknowledgement_type
		2,                        // scheduled_downtime_depth
		0,                        // is_flapping
		7.5,                      // percent_state_change
		0.75,                     // latency
		1.5,                      // execution_time
		0,                        // notifications_enabled
		1,                        // active_checks_enabled
		0,                        // passive_checks_enabled
		1,                        // event_handler_enabled
		0,                        // flap_detection_enabled
		1,                        // process_performance_data
		'check_http',             // check_command
		'handler',                // event_handler
	));
}

/** A backend with two hostgroups and two servicegroups, each holding the one host or service. */
function npcm_two_group_backend() {
	return npcm_backend(
		array(
			'hostgroups'    => array(array('a', 'A'), array('b', 'B')),
			'hosts'         => array(array('h1', array('a', 'b'), 0, 1, '')),
			'servicegroups' => array(array('x', 'X'), array('y', 'Y')),
			'services'      => array(array_merge(npcm_service('h1', 'HTTP'), array(array('x', 'y')))),
		),
		array(
			array('name1' => 'a', 'name2' => '', 'object_id' => 31), array('name1' => 'b', 'name2' => '', 'object_id' => 32),
			array('name1' => 'x', 'name2' => '', 'object_id' => 41), array('name1' => 'y', 'name2' => '', 'object_id' => 42),
		)
	);
}

/** The recorded lookups of npc_objects: array(type, names...). */
function npcm_lookups() {
	$found = array();

	foreach ($GLOBALS['__test_db_fetch_log'] as $call) {
		if (strpos($call['sql'], 'FROM npc_objects') !== false && strpos($call['sql'], 'IN (') !== false) {
			$found[] = $call['params'];
		}
	}

	return $found;
}

it('maps every field of a host and gives an unknown host id 0 and no graph', function () {
	[$backend, $client] = npcm_backend(
		array('hosts' => array(npcm_host('web1'), npcm_host('new1', array('has_been_checked' => 0, 'state' => 2)))),
		array(array('name1' => 'web1', 'name2' => '', 'object_id' => '11')),
		array('npc_host_graphs' => array(array('id' => '11', 'local_graph_id' => '77')))
	);

	$query = new NpcHostsController();
	$rows  = $backend->hosts($query);

	expect($rows[1])->toBe(array_merge(array(
		'instance_name'                 => '',
		'host_name'                     => 'web1',
		'display_name'                  => 'Display web1',
		'alias'                         => 'Alias web1',
		'address'                       => '192.0.2.4',
		'notes'                         => 'note web1',
		'notes_url'                     => 'http://notes/web1',
		'action_url'                    => 'http://action/web1',
		'icon_image'                    => 'icon.png',
		'icon_image_alt'                => 'Icon',
		'local_graph_id'                => '77',
		'host_object_id'                => 11,
	), npcm_status_row(array(
		'out web1',                       // output
		'long web1',                      // long_output
		'perf web1',                      // perfdata
		1,                                // current_state
		1,                                // has_been_checked
		0,                                // state_type
		2,                                // current_check_attempt
		5,                                // max_check_attempts
		npcm_date(1767225600),            // last_check
		npcm_date(1767225660),            // next_check
		npcm_date(1767225000),            // last_state_change
		1,                                // problem_has_been_acknowledged
		2,                                // acknowledgement_type
		3,                                // scheduled_downtime_depth
		1,                                // is_flapping
		12.5,                             // percent_state_change
		0.25,                             // latency
		0.5,                              // execution_time
		1,                                // notifications_enabled
		0,                                // active_checks_enabled
		1,                                // passive_checks_enabled
		0,                                // event_handler_enabled
		1,                                // flap_detection_enabled
		0,                                // process_performance_data
		'check_ping!1',                   // check_command
		'restart',                        // event_handler
	)), array(
		'obsess_over_host'              => 1,
	)));

	expect($rows[0]['host_name'])->toBe('new1');
	expect($rows[0]['host_object_id'])->toBe(0);
	expect($rows[0]['local_graph_id'])->toBeNull();
	expect($rows[0]['current_state'])->toBe(-1);
	expect(array_column($rows, 'host_name'))->toBe(array('new1', 'web1'));
	expect($query->numRecords)->toBe(2);
});

it('asks for host ids of type 1 and for the graphs of the ids it found', function () {
	[$backend] = npcm_backend(
		array('hosts' => array(npcm_host('web1'), npcm_host('db1'))),
		array(array('name1' => 'web1', 'name2' => '', 'object_id' => 11), array('name1' => 'db1', 'name2' => '', 'object_id' => 12))
	);

	$backend->hosts(new NpcHostsController());

	expect(npcm_lookups())->toBe(array(array(1, 'web1', 'db1')));

	$graphs = array_values(array_filter($GLOBALS['__test_db_fetch_log'], fn ($call) => strpos($call['sql'], 'npc_host_graphs') !== false));

	expect($graphs)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', trim($graphs[0]['sql'])))->toBe('SELECT host_object_id AS id, local_graph_id FROM npc_host_graphs WHERE host_object_id IN (?,?)');
	expect($graphs[0]['params'])->toBe(array(11, 12));
});

it('sorts a listing by the column the request names, in either direction', function (array $props, array $expected) {
	$hosts = array();

	foreach (array('c', 'a', 'B') as $name) {
		$hosts[] = npcm_host($name, array('alias' => $name));
	}

	[$backend] = npcm_backend(array('hosts' => $hosts));

	$query = new NpcHostsController();

	foreach ($props as $name => $value) {
		$query->$name = $value;
	}

	expect(array_column($backend->hosts($query), 'host_name'))->toBe($expected);
})->with(array(
	'by alias, ignoring case' => array(array('sort' => 'alias', 'dir' => 'ASC'), array('a', 'B', 'c')),
	'by alias descending'     => array(array('sort' => 'alias', 'dir' => 'DESC'), array('c', 'B', 'a')),
	'instance name keeps the order' => array(array('sort' => 'instance_name', 'dir' => 'ASC'), array('c', 'a', 'B')),
	'lower case desc is ascending' => array(array('sort' => 'alias', 'dir' => 'desc'), array('a', 'B', 'c')),
	'unknown column, descending'   => array(array('sort' => 'nonsense', 'dir' => 'DESC'), array('a', 'B', 'c')),
));

it('compares numbers as numbers and cuts the listing at the page', function () {
	$hosts = array();

	foreach (array(10, 9, 100) as $n) {
		$hosts[] = npcm_host('h' . $n, array('state' => 0, 'plugin_output' => (string) $n));
	}

	[$backend] = npcm_backend(array('hosts' => $hosts));

	$query       = new NpcHostsController();
	$query->sort = 'output';
	$query->dir  = 'ASC';

	expect(array_column($backend->hosts($query), 'output'))->toBe(array('9', '10', '100'));

	$query              = new NpcHostsController();
	$query->limit       = '1';
	$query->currentPage = '2';

	expect(array_column($backend->hosts($query), 'host_name'))->toBe(array('h100'));

	$query              = new NpcHostsController();
	$query->limit       = 0;
	$query->currentPage = 0;

	expect(array_column($backend->hosts($query), 'host_name'))->toBe(array('h10'));
});

it('answers numRecords 0 for an object id that does not name the right kind of object', function () {
	[$backend] = npcm_backend(array('hosts' => array(npcm_host('web1'))));

	$query     = new NpcHostsController();
	$query->id = 99;

	expect($backend->hosts($query))->toBe(array());
	expect($query->numRecords)->toBe(0);

	$query     = new NpcServicesController();
	$query->id = 99;

	expect($backend->services($query))->toBe(array());
	expect($query->numRecords)->toBe(0);

	$query            = new NpcServicesController();
	$query->hostgroup = 'nowhere';

	expect($backend->services($query))->toBe(array());
	expect($query->numRecords)->toBe(0);
});

it('maps every field of a service and asks for host ids of type 1 and service ids of type 2', function () {
	[$backend, $client] = npcm_backend(
		array('services' => array(npcm_service('web1', 'Load'), npcm_service('web9', 'Unknown'))),
		array(array('name1' => 'web1', 'name2' => '', 'object_id' => 11), array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21)),
		array('npc_service_graphs' => array(array('id' => '21', 'local_graph_id' => '88')))
	);

	$rows = $backend->services(new NpcServicesController());

	expect($rows[0])->toBe(array_merge(array(
		'instance_name'                 => '',
		'host_object_id'                => 11,
		'notes'                         => 'snote',
		'notes_url'                     => 'http://s/notes',
		'action_url'                    => 'http://s/action',
		'icon_image'                    => 'svc.png',
		'icon_image_alt'                => 'Svc icon',
		'host_alias'                    => 'Alias web1',
		'host_address'                  => '192.0.2.9',
		'host_icon_image'               => 'host.png',
		'host_icon_image_alt'           => 'Host icon',
		'host_name'                     => 'web1',
		'service_description'           => 'Load',
		'display_name'                  => 'Display Load',
		'local_graph_id'                => '88',
		'service_object_id'             => 21,
	), npcm_service_status('Load'), array(
		'obsess_over_service'           => 0,
	)));

	expect($rows[1]['service_object_id'])->toBe(0);
	expect($rows[1]['host_object_id'])->toBe(0);
	expect($rows[1]['local_graph_id'])->toBeNull();
	expect(array_column(npcm_lookups(), 0))->toBe(array(1, 1, 2, 2));
});

it('orders services by host and description unless the request names a column', function () {
	[$backend] = npcm_backend(array('services' => array(npcm_service('b', 'x'), npcm_service('a', 'z'), npcm_service('a', 'y'))));

	expect(array_map(fn ($row) => $row['host_name'] . '/' . $row['service_description'], $backend->services(new NpcServicesController())))->toBe(array('a/y', 'a/z', 'b/x'));

	$query       = new NpcServicesController();
	$query->sort = 'instance_name';

	expect(array_map(fn ($row) => $row['host_name'] . '/' . $row['service_description'], $backend->services($query)))->toBe(array('b/x', 'a/z', 'a/y'));
});

it('filters services by an unhandled problem and by every hostgroup the alias names', function () {
	[$backend, $client] = npcm_backend(array(
		'hostgroups' => array(array('g1'), array('g2')),
		'services'   => array(),
	));

	$query            = new NpcServicesController();
	$query->unhandled = true;
	$query->hostgroup = 'Web';
	$query->state     = 'any';

	$backend->services($query);

	expect(npc_ls_lines($client->queries[0]))->toBe(array('Filter: alias = Web'));
	expect(npc_ls_lines($client->queries[1]))->toBe(array('Filter: acknowledged = 0', 'Filter: host_groups >= g1', 'Filter: host_groups >= g2', 'Or: 2'));

	[$backend, $client] = npcm_backend(array('hostgroups' => array(array('g1')), 'services' => array()));

	$query            = new NpcServicesController();
	$query->hostgroup = 'Web';

	$backend->services($query);

	expect(npc_ls_lines($client->queries[1]))->toBe(array('Filter: host_groups >= g1'));
});

function npc_ls_lines($lql) {
	return array_values(array_filter(explode("\n", $lql), function ($line) {
		return preg_match('/^(Filter|Stats|StatsAnd|And|Or|Limit):/', $line);
	}));
}

it('searches the fields the screen names, with one Or only when there are several', function () {
	[$backend, $client] = npcm_backend(array('services' => array()));

	$query               = new NpcServicesController();
	$query->searchString = 'a.b';
	$query->searchFields = json_encode(array('service_description'));

	$backend->services($query);

	expect(npc_ls_lines($client->queries[0]))->toBe(array('Filter: description ~~ a\.b'));

	$query->searchFields = json_encode(array('service_description', 'host_name', 'host_alias', 'notes', 'output'));

	$backend->services($query);

	expect(npc_ls_lines($client->queries[1]))->toBe(array(
		'Filter: description ~~ a\.b', 'Filter: host_name ~~ a\.b', 'Filter: host_alias ~~ a\.b', 'Filter: notes ~~ a\.b', 'Filter: plugin_output ~~ a\.b', 'Or: 5',
	));
});

it('escapes every character that is special in a regular expression', function () {
	[$backend] = npcm_backend(array());

	$query               = new NpcHostsController();
	$query->searchString = 'a\\b.c^d$e|f?g*h+i(j)k[l]m{n}o';
	$query->searchFields = json_encode(array('host_name'));

	expect($backend->searchFilter($query, array('host_name' => 'name')))->toBe(array('Filter: name ~~ a\\\\b\.c\^d\$e\|f\?g\*h\+i\(j\)k\[l\]m\{n\}o'));

	$query->searchString = '';

	expect($backend->searchFilter($query, array('host_name' => 'name')))->toBe(array());
});

it('counts hosts and services as whole numbers and refuses an empty answer', function () {
	[$backend, $client] = npcm_backend(array('hosts' => array(array('3', '2', '5', '7'))));

	expect($backend->hostStateCounts(new NpcHostsController()))->toBe(array('down' => 5, 'unreachable' => 7, 'up' => 2, 'pending' => 3));

	$client->tables = array('hosts' => array());
	$warnings       = array();
	set_error_handler(function ($no, $text) use (&$warnings) {
		$warnings[] = $text;

		return true;
	});

	try {
		expect(fn () => $backend->hostStateCounts(new NpcHostsController()))->toThrow(NpcLivestatusException::class, 'unexpected count');
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe(array());

	$client->tables = array('services' => array(array('1', '2', '3', '4', '5')));

	expect($backend->serviceStateCounts(new NpcServicesController()))->toBe(array('critical' => 4, 'warning' => 3, 'unknown' => 5, 'ok' => 2, 'pending' => 1));
});

it('lists the service states of one host and the state of a host by name', function () {
	[$backend, $client] = npcm_backend(
		array('services' => array(array(2, 1), array(1, 0)), 'hosts' => array(array(1, 1))),
		array()
	);

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => '');

	expect($backend->serviceStatesByHost(new NpcServicesController(), 11))->toBe(array(array('current_state' => 2), array('current_state' => -1)));
	expect($client->queries[0])->toStartWith("GET services\nColumns: state has_been_checked\nFilter: host_name = web1\n");

	expect($backend->hostStateByName(new NpcHostsController(), 'web1'))->toBe(1);
	expect($client->queries[1])->toStartWith("GET hosts\nColumns: state has_been_checked\nFilter: name = web1\n");

	$client->tables = array('hosts' => array(array(2, 0)));

	expect($backend->hostStateByName(new NpcHostsController(), 'web1'))->toBe(-1);

	$client->tables = array('hosts' => array());

	expect($backend->hostStateByName(new NpcHostsController(), 'web1'))->toBe('0');
});

it('maps every field of a comment, newest first, and pages and sorts them', function () {
	$rows = array(
		array(7, 2, 1, 'web1', 'Load', 'ann', 'Looking', 1767225600, 4, 1, 1, 1, 1767229200, 'server.png', 'Server'),
		array(8, 1, 0, 'web1', '', 'bob', 'Rebooted', 1767225700, 1, 0, 2, 0, 0, '', ''),
		array(9, 1, 0, 'db1', '', 'cyd', 'Alpha', 1767225700, 1, 0, 1, 0, 0, '', ''),
	);

	[$backend, $client] = npcm_backend(
		array('comments' => $rows),
		array(
			array('name1' => 'web1', 'name2' => '', 'object_id' => 11),
			array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21),
		)
	);

	$query = new NpcCommentsController();
	$out   = $backend->comments($query);

	expect(array_column($out, 'internal_comment_id'))->toBe(array(9, 8, 7));
	expect($out[2])->toBe(array(
		'instance_name'       => '',
		'host_name'           => 'web1',
		'service_description' => 'Load',
		'comment_type'        => 2,
		'entry_type'          => 4,
		'object_id'           => 21,
		'comment_time'        => npcm_date(1767225600),
		'entry_time'          => npcm_date(1767225600),
		'internal_comment_id' => 7,
		'author_name'         => 'ann',
		'comment_data'        => 'Looking',
		'is_persistent'       => 1,
		'comment_source'      => 1,
		'expires'             => 1,
		'expiration_time'     => npcm_date(1767229200),
		'host_icon_image'     => 'server.png',
		'host_icon_image_alt' => 'Server',
	));
	expect($out[1]['service_description'])->toBeNull();
	expect($out[1]['object_id'])->toBe(11);
	expect($out[0]['object_id'])->toBe(0);
	expect($out[1]['expiration_time'])->toBe('0000-00-00 00:00:00');
	expect(array_column(npcm_lookups(), 0))->toBe(array(1, 1, 2));
});

it('sorts comments by the column the request names and falls back to the entry time', function (array $props, array $expected) {
	$rows = array(
		array(1, 1, 0, 'b', '', 'zed', 'mid', 1767225700, 1, 0, 1, 0, 0, '', ''),
		array(2, 1, 0, 'c', '', 'amy', 'zzz', 1767225600, 1, 0, 1, 0, 0, '', ''),
		array(3, 1, 0, 'a', '', 'kim', 'aaa', 1767225800, 1, 0, 1, 0, 0, '', ''),
		array(4, 1, 0, 'a', '', 'kim', 'bbb', 1767225800, 1, 0, 1, 0, 0, '', ''),
	);

	[$backend] = npcm_backend(array('comments' => $rows));

	$query = new NpcCommentsController();

	foreach ($props as $name => $value) {
		$query->$name = $value;
	}

	expect(array_column($backend->comments($query), 'internal_comment_id'))->toBe($expected);
})->with(array(
	'default, newest first'   => array(array(), array(4, 3, 1, 2)),
	'author ascending'        => array(array('sort' => 'author_name', 'dir' => 'asc'), array(2, 3, 4, 1)),
	'author descending'       => array(array('sort' => 'author_name', 'dir' => 'DESC'), array(1, 4, 3, 2)),
	'comment ascending'       => array(array('sort' => 'comment_data', 'dir' => 'ASC'), array(3, 4, 1, 2)),
	'host ascending'          => array(array('sort' => 'host_name', 'dir' => 'ASC'), array(3, 4, 1, 2)),
	'unknown column'          => array(array('sort' => 'password', 'dir' => 'ASC'), array(2, 1, 3, 4)),
	'a page of one'           => array(array('limit' => 1, 'currentPage' => 2), array(3)),
));

it('selects comments of one object with the filters of its type', function () {
	[$backend, $client] = npcm_backend(array('comments' => array()));

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => 1, 'name1' => 'web1', 'name2' => '');

	$backend->comments(new NpcCommentsController(), 1, '11', false);

	expect(npc_ls_lines($client->queries[0]))->toBe(array('Filter: type = 1', 'Filter: entry_type != 4', 'Filter: host_name = web1', 'Filter: is_service = 0'));

	$query = new NpcCommentsController();

	$backend->comments($query, '2');

	expect(npc_ls_lines($client->queries[1]))->toBe(array('Filter: type = 2'));
});

it('keeps the newest comment and acknowledgement of each wanted object only', function () {
	$rows = array(
		array(1, 1, 0, 'x', '', 'amy', 'other', 1767225900, 1, 0, 1, 0, 0, '', ''),
		array(2, 1, 0, 'web1', '', 'bob', 'old', 1767225600, 1, 0, 1, 0, 0, '', ''),
		array(3, 1, 0, 'web1', '', 'bob', 'new', 1767225700, 1, 0, 1, 0, 0, '', ''),
		array(4, 1, 0, 'web1', '', 'kim', 'ack', 1767225650, 4, 0, 1, 0, 0, '', ''),
		array(5, 1, 0, 'web1', '', 'kim', 'tie a', 1767225700, 1, 0, 1, 0, 0, '', ''),
	);

	[$backend] = npcm_backend(
		array('comments' => $rows),
		array(array('name1' => 'web1', 'name2' => '', 'object_id' => 11), array('name1' => 'x', 'name2' => '', 'object_id' => 12))
	);

	expect($backend->latestComments(new NpcCommentsController(), array('11')))->toBe(array(11 => array('comment' => 'kim*|*tie a', 'acknowledgement' => 'kim*|*ack')));
	expect($backend->latestComments(new NpcCommentsController(), array()))->toBe(array());
});

it('maps every field of a downtime, newest start first', function () {
	$rows = array(
		array(3, 0, 0, 'db1', '', 'ann', 'Patching', 1767225000, 1767225100, 1767228700, 1, 3600, 0),
		array(4, 1, 1, 'web1', 'Load', 'bob', 'Later', 1767225500, 1767225100, 1767226000, 0, 900, 3),
		array(5, 1, 1, 'web1', 'Load', 'cyd', 'Later too', 1767225500, 1767225100, 1767226000, 0, 900, 3),
	);

	[$backend, $client] = npcm_backend(
		array('downtimes' => $rows),
		array(array('name1' => 'db1', 'name2' => '', 'object_id' => 13), array('name1' => 'web1', 'name2' => 'Load', 'object_id' => 21))
	);

	$query = new NpcDowntimeController();
	$out   = $backend->downtime($query);

	expect(array_column($out, 'internal_downtime_id'))->toBe(array(5, 4, 3));
	expect($out[2])->toBe(array(
		'instance_name'        => '',
		'host_name'             => 'db1',
		'service_description'  => null,
		'downtime_type'        => 2,
		'object_id'            => 13,
		'entry_time'           => npcm_date(1767225000),
		'author_name'          => 'ann',
		'comment_data'         => 'Patching',
		'internal_downtime_id' => 3,
		'triggered_by_id'      => 0,
		'is_fixed'             => 1,
		'duration'             => 3600,
		'scheduled_start_time' => npcm_date(1767225100),
		'scheduled_end_time'   => npcm_date(1767228700),
		'was_started'          => 1,
	));
	expect($out[1])->toMatchArray(array('service_description' => 'Load', 'downtime_type' => 1, 'object_id' => 21, 'was_started' => 0, 'triggered_by_id' => 3));
	expect($query->numRecords)->toBe(3);
	expect(npc_ls_lines($client->queries[0]))->toBe(array());

	$backend->downtime(new NpcDowntimeController(), '2');
	$backend->downtime(new NpcDowntimeController(), 1);

	expect(npc_ls_lines($client->queries[1]))->toBe(array('Filter: is_service = 1'));
	expect(npc_ls_lines($client->queries[2]))->toBe(array('Filter: is_service = 0'));
	expect(array_column(npcm_lookups(), 0))->toBe(array(1, 2, 1, 2, 1, 2));
});

it('maps the event log, newest first, from the last day', function () {
	$now = time();

	[$backend, $client] = npcm_backend(array('log' => array(
		array($now - 100, 1, 'a', 'first'),
		array($now - 50, 1, 'b', 'second'),
		array($now - 50, 2, 'c', 'third'),
	)));

	$query = new NpcLogentriesController();
	$out   = $backend->logEntries($query);

	expect($out[0])->toBe(array(
		'instance_name'   => '',
		'logentry_time'   => npcm_date($now - 50),
		'entry_time'      => npcm_date($now - 50),
		'entry_time_usec' => 0,
		'logentry_type'   => 'c',
		'logentry_data'   => 'third',
	));
	expect(array_column($out, 'logentry_data'))->toBe(array('third', 'second', 'first'));
	expect($query->numRecords)->toBe(3);

	$filter = npc_ls_lines($client->queries[0])[0];

	preg_match('/^Filter: time >= (\d+)$/', $filter, $match);

	expect((int) $match[1])->toBeGreaterThanOrEqual($now - 86400)->toBeLessThanOrEqual(time() - 86400);

	$query               = new NpcLogentriesController();
	$query->searchString = 'down';
	$query->searchFields = json_encode(array('logentry_data'));
	$query->limit        = 1;
	$query->currentPage  = 2;

	expect(array_column($backend->logEntries($query), 'logentry_data'))->toBe(array('second'));
	expect(npc_ls_lines($client->queries[1])[1])->toBe('Filter: message ~~ down');
});

it('maps every field of the process status', function () {
	[$backend] = npcm_backend(array('status' => array(array('1.6.0', 42, 1767225000, 1767225500, 1767224000, 1, 0, 1, 0, 1, 0, 1, 0, 1, 0))));

	$before = time();
	$out    = $backend->processInfo(new NpcNagiosController());
	$after  = time();
	$range  = array_map('npcm_date', range($before, $after));

	expect($out)->toHaveCount(1);
	expect($out[0]['status_update_time'])->toBeIn($range);
	expect($out[0]['server_time'])->toBeIn($range);

	unset($out[0]['status_update_time'], $out[0]['server_time']);

	expect($out[0])->toBe(array(
		'instance_id'                    => 0,
		'program_start_time'             => npcm_date(1767225000),
		'program_end_time'               => '0000-00-00 00:00:00',
		'is_currently_running'           => 1,
		'process_id'                     => 42,
		'last_command_check'             => npcm_date(1767225500),
		'last_log_rotation'              => npcm_date(1767224000),
		'notifications_enabled'          => 1,
		'active_service_checks_enabled'  => 0,
		'passive_service_checks_enabled' => 1,
		'active_host_checks_enabled'     => 0,
		'passive_host_checks_enabled'    => 1,
		'event_handlers_enabled'         => 0,
		'flap_detection_enabled'         => 1,
		'process_performance_data'       => 0,
		'obsess_over_hosts'              => 1,
		'obsess_over_services'           => 0,
		'program_version'                => '1.6.0',
	));
});

it('maps every field of the members of hostgroups', function () {
	[$backend] = npcm_backend(
		array(
			'hostgroups' => array(array('backend', 'Backend'), array('web', 'Web')),
			'hosts'      => array(array('db1', 'backend', 1, 1, 'down'), array('web1', array('backend', 'web'), 0, 1, 'up'), array('new1', array('web'), 2, 0, '')),
		),
		array(
			array('name1' => 'backend', 'name2' => '', 'object_id' => 31),
			array('name1' => 'web', 'name2' => '', 'object_id' => 32),
			array('name1' => 'db1', 'name2' => '', 'object_id' => 13),
		)
	);

	$query              = new NpcHostgroupsController();
	$query->config_type = 5;
	$out                = $backend->hostgroups($query);

	expect(array_map(fn ($row) => $row['hostgroup_name'] . '/' . $row['host_name'], $out))->toBe(array('backend/db1', 'backend/web1', 'web/new1', 'web/web1'));
	expect($out[0])->toBe(array(
		'instance_name'       => '',
		'hostgroup_name'      => 'backend',
		'host_object_id'      => 13,
		'current_state'       => 1,
		'output'              => 'down',
		'host_name'           => 'db1',
		'hostgroup_id'        => 31,
		'instance_id'         => 0,
		'config_type'         => 5,
		'hostgroup_object_id' => 31,
		'alias'               => 'Backend',
	));
	expect($out[1]['host_object_id'])->toBe(0);
	expect($out[2]['current_state'])->toBe(-1);

	$query     = new NpcHostgroupsController();
	$query->id = '32';

	expect(array_column($backend->hostgroups($query), 'hostgroup_name'))->toBe(array('web', 'web'));
	expect(array_column(npcm_lookups(), 0))->toBe(array(3, 1, 1, 3, 1, 1));
});

it('maps every field of the members of servicegroups', function () {
	[$backend, $client] = npcm_backend(
		array(
			'servicegroups' => array(array('db', 'Databases'), array('web', 'Web Checks')),
			'services'      => array(
				array_merge(npcm_service('web1', 'HTTP'), array(array('web'))),
				array_merge(npcm_service('db1', 'MySQL'), array('db')),
				array_merge(npcm_service('web1', 'Load'), array(array('web'))),
				array_merge(npcm_service('web1', 'Other'), array(array('db'))),
			),
		),
		array(
			array('name1' => 'db', 'name2' => '', 'object_id' => 42),
			array('name1' => 'web', 'name2' => '', 'object_id' => 41),
			array('name1' => 'web1', 'name2' => 'HTTP', 'object_id' => 21),
		)
	);

	$query              = new NpcServicegroupsController();
	$query->config_type = 6;
	$out                = $backend->servicegroups($query);

	expect(array_map(fn ($row) => $row['servicegroup_name'] . '/' . $row['host_name'] . '/' . $row['service_description'], $out))
		->toBe(array('db/db1/MySQL', 'db/web1/Other', 'web/web1/HTTP', 'web/web1/Load'));
	expect($out[2])->toBe(array_merge(array(
		'instance_name'                 => '',
		'servicegroup_name'             => 'web',
		'host_name'                     => 'web1',
		'service_description'           => 'HTTP',
		'service_object_id'             => 21,
	), npcm_service_status('HTTP'), array(
		'servicegroup_id'               => 41,
		'instance_id'                   => 0,
		'config_type'                   => 6,
		'servicegroup_object_id'        => 41,
		'alias'                         => 'Web Checks',
	)));
	expect($out[3]['service_object_id'])->toBe(0);

	$query     = new NpcServicegroupsController();
	$query->id = '42';

	expect(array_column($backend->servicegroups($query), 'service_description'))->toBe(array('MySQL', 'Other'));
	expect(array_column(npcm_lookups(), 0))->toBe(array(4, 2, 2, 4, 2, 2));
});

it('searches the services of a servicegroup listing', function () {
	[$backend, $client] = npcm_backend(array('servicegroups' => array(), 'services' => array()));

	$query               = new NpcServicegroupsController();
	$query->searchString = 'x';
	$query->searchFields = json_encode(array('host_name', 'service_description', 'output'));

	$backend->servicegroups($query);

	expect(npc_ls_lines($client->queries[1]))->toBe(array('Filter: host_name ~~ x', 'Filter: description ~~ x', 'Filter: plugin_output ~~ x', 'Or: 3'));
});

it('keeps the host of a hostgroup listing when the groups of a host are one name', function () {
	[$backend] = npcm_backend(array('hostgroups' => array(array('g', 'G')), 'hosts' => array(array('h', 'g', 0, 1, ''))));

	expect($backend->hostgroups(new NpcHostgroupsController()))->toHaveCount(1);
});

it('looks up object ids in chunks of 500 names, once per name, and as whole numbers', function () {
	[$backend] = npcm_backend(array());

	$names = array();

	for ($i = 0; $i < 501; $i++) {
		$names[] = array('h' . $i, '');
	}

	$names[] = array('h0', 'svc');

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_objects'] = array(array('name1' => 'h5', 'name2' => '', 'object_id' => '55'));

	$ids = $backend->objectIds(2, $names);

	$lookups = npcm_lookups();

	expect($lookups)->toHaveCount(4);
	expect(count($lookups[0]))->toBe(501);
	expect(count($lookups[1]))->toBe(2);
	expect($lookups[0][0])->toBe(2);
	expect($lookups[0][1])->toBe('h0');
	expect($lookups[0][500])->toBe('h499');
	expect($lookups[1])->toBe(array(2, 'h500'));
	expect($ids)->toBe(array("h5\0" => 55));

	$placeholders = array();

	foreach ($GLOBALS['__test_db_fetch_log'] as $call) {
		if (strpos($call['sql'], 'FROM npc_objects') !== false && strpos($call['sql'], 'IN (') !== false) {
			preg_match('/IN \(([?,]+)\)/', $call['sql'], $m);
			$placeholders[] = strlen($m[1]);
		}
	}

	expect($placeholders)->toBe(array(999, 1, 999, 1));
});

it('adds a row only for the names it did not find and writes the type and both names', function () {
	[$backend] = npcm_backend(array(), array(array('name1' => 'known', 'name2' => '', 'object_id' => 7)));

	$ids = $backend->objectIds(3, array(array('known', ''), array('fresh', '')));

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'INSERT INTO npc_objects') === 0));

	expect($inserts)->toHaveCount(1);
	expect($inserts[0]['params'])->toBe(array(3, 'fresh', ''));
	expect($ids)->toBe(array("known\0" => 7));
	expect(npcm_lookups())->toHaveCount(2);
});

it('keeps names of 128 characters and skips longer ones in either part', function () {
	[$backend] = npcm_backend(array());

	$long = str_repeat('x', 129);
	$ok   = str_repeat('y', 128);

	$backend->objectIds(2, array(array($ok, $ok), array($long, 'a'), array('b', $long), array($long, $long)));

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'INSERT INTO npc_objects') === 0));

	expect(array_column($inserts, 'params'))->toBe(array(array(2, $ok, $ok)));
	expect(count(npcm_lookups()))->toBe(2);
});

it('does not touch the database for a list of names that are all too long or empty', function () {
	[$backend] = npcm_backend(array());

	expect($backend->objectIds(1, array()))->toBe(array());
	expect($backend->objectIds(1, array(array(str_repeat('z', 129), ''))))->toBe(array());
	expect($GLOBALS['__test_db_fetch_log'])->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('names an object by its id, of the type asked for', function () {
	[$backend] = npcm_backend(array());

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array('objecttype_id' => '2', 'name1' => 'web1', 'name2' => null);

	expect($backend->objectName('21'))->toBe(array('web1', '', 2));
	expect($backend->objectName(21, 2))->toBe(array('web1', '', 2));
	expect($backend->objectName(21, '2'))->toBe(array('web1', '', 2));
	expect($backend->objectName(21, 1))->toBeNull();

	$ask = array_values(array_filter($GLOBALS['__test_db_fetch_log'], fn ($call) => $call['fn'] === 'db_fetch_row_prepared'));

	expect($ask[0]['params'])->toBe(array(21));
	expect(preg_replace('/\s+/', ' ', $ask[0]['sql']))->toBe('SELECT objecttype_id, name1, name2 FROM npc_objects WHERE object_id = ?');

	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_objects'] = array();

	expect($backend->objectName(5))->toBeNull();
});

it('builds the state filter lines for every state a type can have', function (string $type, string $states, array $lines) {
	[$backend] = npcm_backend(array());

	expect($backend->stateFilter('s', $type, array('s' => $states, 'any' => '-1,0,1,2,3')))->toBe($lines);
})->with(array(
	'host, every state'            => array('host', '-1,0,1,2', array()),
	'host, every state and a 3'    => array('host', '-1,0,1,2,3', array()),
	'host without pending'         => array('host', '0,1,2', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 1', 'Filter: state = 2', 'Or: 3', 'And: 2')),
	'host without up'              => array('host', '-1,1,2', array('Filter: has_been_checked = 1', 'Filter: state = 1', 'Filter: state = 2', 'Or: 2', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'host without down'            => array('host', '-1,0,2', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 2', 'Or: 2', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'host without unreachable'     => array('host', '-1,0,1', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 1', 'Or: 2', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'service, every state'         => array('service', '-1,0,1,2,3', array()),
	'service without 3'            => array('service', '-1,0,1,2', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 1', 'Filter: state = 2', 'Or: 3', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'service without pending'      => array('service', '0,1,2,3', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 1', 'Filter: state = 2', 'Filter: state = 3', 'Or: 4', 'And: 2')),
	'service without warning'      => array('service', '-1,0,2,3', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 2', 'Filter: state = 3', 'Or: 3', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'service without critical'     => array('service', '-1,0,1,3', array('Filter: has_been_checked = 1', 'Filter: state = 0', 'Filter: state = 1', 'Filter: state = 3', 'Or: 3', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
	'service without ok'           => array('service', '-1,1,2,3', array('Filter: has_been_checked = 1', 'Filter: state = 1', 'Filter: state = 2', 'Filter: state = 3', 'Or: 3', 'And: 2', 'Filter: has_been_checked = 0', 'Or: 2')),
));

it('builds a datetime from a time given as text and one from nothing', function () {
	[$backend, $client] = npcm_backend(array('hosts' => array(npcm_host('web1', array('last_check' => '1767225600', 'next_check' => 0, 'last_state_change' => -5)))));

	$row = $backend->hosts(new NpcHostsController())[0];

	expect($row['last_check'])->toBe(npcm_date(1767225600));
	expect($row['next_check'])->toBe('0000-00-00 00:00:00');
	expect($row['last_state_change'])->toBe('0000-00-00 00:00:00');
});

it('builds a query of the host columns', function () {
	[$backend, $client] = npcm_backend(array('hosts' => array()));

	$query        = new NpcHostsController();
	$query->state = 'down';

	$backend->hosts($query);

	expect($client->queries[0])->toStartWith("GET hosts\nColumns: " . implode(' ', NpcLivestatusBackend::HOST_COLUMNS) . "\nFilter: has_been_checked = 1\nFilter: state = 1\nAnd: 2\n");
});

it('uses 10 seconds when the timeout is not above zero', function (int $timeout, int $expected) {
	$backend  = new NpcLivestatusBackend('/var/cache/naemon/live', $timeout);
	$property = new ReflectionProperty(NpcLivestatusBackend::class, 'timeout');

	expect($property->getValue($backend))->toBe($expected);
})->with(array('zero' => array(0, 10), 'negative' => array(-4, 10), 'one' => array(1, 1), 'five' => array(5, 5)));

it('reports the address of the client it builds', function () {
	$backend = new NpcLivestatusBackend('nagios.example.com:6557', 7);
	$client  = $backend->client();
	$read    = fn ($name) => (new ReflectionProperty(NpcLivestatusClient::class, $name))->getValue($client);

	expect($read('timeout'))->toBe(7);
	expect($read('address'))->toBe(array('type' => 'tcp', 'host' => 'nagios.example.com', 'port' => 6557));
	expect($backend->client())->toBe($client);
});

it('hands the NDO queries only the whole number of an object type', function () {
	$seen  = array();
	$query = new class($seen) extends NpcCommentsController {
		public $seen;

		function __construct(&$seen) {
			$this->seen = &$seen;
		}

		function comments($id = null, $where = '') {
			$this->seen[] = $where;

			return array();
		}

		function downtimeHistory($id = null, $where = '') {
			$this->seen[] = $where;

			return array();
		}
	};

	$backend = new NpcNdoBackend();
	$backend->comments($query, '2 OR 1=1');
	$backend->downtime($query, '1 OR 1=1');

	expect($query->seen)->toBe(array('o.objecttype_id = 2', 'o.objecttype_id = 1'));
});

it('filters Livestatus comments by the whole number of an object type', function () {
	[$backend, $client] = npcm_backend(array('comments' => array()));

	$backend->comments(new NpcCommentsController(), '2 OR 1', null, null);

	expect(npc_ls_lines($client->queries[0]))->toBe(array('Filter: type = 2'));
});

it('searches every field a comment screen offers and sorts them by the time of entry', function () {
	[$backend, $client] = npcm_backend(array('comments' => array(
		array(1, 1, 0, 'b', '', 'x', 'm', 1767225700, 1, 0, 1, 0, 0, '', ''),
		array(2, 1, 0, 'a', '', 'x', 'm', 1767225600, 1, 0, 1, 0, 0, '', ''),
	)));

	$query               = new NpcCommentsController();
	$query->sort         = 'entry_time';
	$query->dir          = 'ASC';
	$query->searchString = 's';
	$query->searchFields = json_encode(array('service_description', 'host_name', 'author_name', 'comment_data'));

	expect(array_column($backend->comments($query), 'internal_comment_id'))->toBe(array(2, 1));
	expect(npc_ls_lines($client->queries[0]))->toBe(array(
		'Filter: service_description ~~ s', 'Filter: host_name ~~ s', 'Filter: author ~~ s', 'Filter: comment ~~ s', 'Or: 4',
	));
});

it('compares unlike types of a column as text and numbers as numbers in either direction', function () {
	$hosts = array(npcm_host('a', array('plugin_output' => '10')), npcm_host('b', array('plugin_output' => 'x')), npcm_host('c', array('plugin_output' => '9')));

	[$backend] = npcm_backend(array('hosts' => $hosts));

	$query       = new NpcHostsController();
	$query->sort = 'output';
	$query->dir  = 'DESC';

	expect(array_column($backend->hosts($query), 'host_name'))->toBe(array('b', 'a', 'c'));

	$query->dir = 'ASC';

	expect(array_column($backend->hosts($query), 'host_name'))->toBe(array('c', 'a', 'b'));
});

it('asks the database once for each id of a duplicated list', function () {
	[$backend] = npcm_backend(
		array('hosts' => array(npcm_host('a'), npcm_host('b'))),
		array(array('name1' => 'a', 'name2' => '', 'object_id' => 11), array('name1' => 'a', 'name2' => '', 'object_id' => 11), array('name1' => 'b', 'name2' => '', 'object_id' => 11)),
		array('npc_host_graphs' => array())
	);

	$backend->hosts(new NpcHostsController());

	$graphs = array_values(array_filter($GLOBALS['__test_db_fetch_log'], fn ($call) => strpos($call['sql'], 'npc_host_graphs') !== false));

	expect($graphs[0]['params'])->toBe(array(11));
	expect(substr_count($graphs[0]['sql'], '?'))->toBe(1);
});

it('gives a downtime, a hostgroup and a servicegroup that Cacti has no object for the id 0', function () {
	[$backend] = npcm_backend(array(
		'downtimes'     => array(array(3, 0, 0, 'ghost', '', 'ann', 'x', 1767225000, 1767225100, 1767228700, 1, 3600, 0)),
		'hostgroups'    => array(array('nogroup', 'No Group')),
		'hosts'         => array(array('h1', array('nogroup'), 0, 1, '')),
		'servicegroups' => array(array('nosg', 'No SG')),
		'services'      => array(array_merge(npcm_service('h1', 'HTTP'), array(array('nosg')))),
	));

	expect($backend->downtime(new NpcDowntimeController())[0]['object_id'])->toBe(0);

	$hostgroups = $backend->hostgroups(new NpcHostgroupsController());

	expect($hostgroups[0]['hostgroup_id'])->toBe(0);
	expect($hostgroups[0]['hostgroup_object_id'])->toBe(0);

	$servicegroups = $backend->servicegroups(new NpcServicegroupsController());

	expect($servicegroups[0]['servicegroup_id'])->toBe(0);
	expect($servicegroups[0]['servicegroup_object_id'])->toBe(0);
});

it('selects no group of the listing when the requested id is that of another group', function () {
	[$backend] = npcm_two_group_backend();

	$query     = new NpcHostgroupsController();
	$query->id = '32';

	expect(array_column($backend->hostgroups($query), 'hostgroup_name'))->toBe(array('b'));

	$query     = new NpcServicegroupsController();
	$query->id = '41';

	expect(array_column($backend->servicegroups($query), 'servicegroup_name'))->toBe(array('x'));
});

/** Run $body with every notice, warning and deprecation turned into an exception. */
function npcm_strict(callable $body) {
	set_error_handler(function ($no, $text) {
		throw new ErrorException($text, 0, $no);
	});

	try {
		return $body();
	} finally {
		restore_error_handler();
	}
}

it('keeps the newest comment of each object whatever the order Livestatus answers in', function (array $order) {
	$rows = array(
		1 => array(1, 1, 0, 'a', '', 'x', 'a old', 1767225000, 1, 0, 1, 0, 0, '', ''),
		2 => array(2, 1, 0, 'a', '', 'x', 'a new', 1767225300, 1, 0, 1, 0, 0, '', ''),
		3 => array(3, 1, 0, 'a', '', 'x', 'a newest id', 1767225300, 1, 0, 1, 0, 0, '', ''),
		4 => array(4, 1, 0, 'a', '', 'y', 'a ack', 1767225200, 4, 0, 1, 0, 0, '', ''),
		5 => array(5, 1, 0, 'b', '', 'x', 'b old', 1767225100, 1, 0, 1, 0, 0, '', ''),
		6 => array(6, 1, 0, 'b', '', 'x', 'b new', 1767225400, 1, 0, 1, 0, 0, '', ''),
		7 => array(7, 1, 0, 'b', '', 'z', 'b ack old', 1767225000, 4, 0, 1, 0, 0, '', ''),
		8 => array(8, 1, 0, 'b', '', 'z', 'b ack new', 1767225500, 4, 0, 1, 0, 0, '', ''),
	);

	[$backend] = npcm_backend(
		array('comments' => array_map(fn ($id) => $rows[$id], $order)),
		array(array('name1' => 'a', 'name2' => '', 'object_id' => 11), array('name1' => 'b', 'name2' => '', 'object_id' => 12))
	);

	$latest = $backend->latestComments(new NpcCommentsController(), array(11, 12));

	expect($latest)->toEqualCanonicalizing(array(
		11 => array('comment' => 'x*|*a newest id', 'acknowledgement' => 'y*|*a ack'),
		12 => array('comment' => 'x*|*b new', 'acknowledgement' => 'z*|*b ack new'),
	));
})->with(array(
	'ascending'  => array(array(1, 2, 3, 4, 5, 6, 7, 8)),
	'descending' => array(array(8, 7, 6, 5, 4, 3, 2, 1)),
	'mixed'      => array(array(3, 8, 1, 6, 4, 2, 7, 5)),
));

it('sorts comments with no direction like descending and survives a null author', function () {
	$rows = array(
		array(1, 1, 0, 'a', '', null, 'one', 1767225000, 1, 0, 1, 0, 0, '', ''),
		array(2, 1, 0, 'b', '', 'kim', 'two', 1767225100, 1, 0, 1, 0, 0, '', ''),
		array(3, 1, 0, 'c', '', null, 'three', 1767225200, 1, 0, 1, 0, 0, '', ''),
	);

	[$backend] = npcm_backend(array('comments' => $rows));

	$query       = new NpcCommentsController();
	$query->sort = 'author_name';
	$query->dir  = null;

	$ids = npcm_strict(fn () => array_column($backend->comments($query), 'internal_comment_id'));

	expect($ids)->toBe(array(2, 3, 1));
});

it('lists the members of servicegroups by group, host and description whatever the order of the answers', function () {
	[$backend] = npcm_backend(
		array(
			'servicegroups' => array(array('web', 'Web'), array('db', 'DB')),
			'services'      => array(
				array_merge(npcm_service('web2', 'HTTP'), array(array('web', 'db'))),
				array_merge(npcm_service('web1', 'Load'), array(array('web'))),
				array_merge(npcm_service('web1', 'HTTP'), array(array('web', 'db'))),
				array_merge(npcm_service('db1', 'MySQL'), array(array('db'))),
			),
		)
	);

	$rows = $backend->servicegroups(new NpcServicegroupsController());

	expect(array_map(fn ($row) => $row['servicegroup_name'] . '/' . $row['host_name'] . '/' . $row['service_description'], $rows))->toBe(array(
		'db/db1/MySQL', 'db/web1/HTTP', 'db/web2/HTTP', 'web/web1/HTTP', 'web/web1/Load', 'web/web2/HTTP',
	));
});

it('keeps the order of rows that compare equal and compares mixed values without notices', function () {
	$hosts = array(
		npcm_host('c', array('alias' => null, 'state' => 0)),
		npcm_host('a', array('alias' => 'same', 'state' => 0)),
		npcm_host('b', array('alias' => null, 'state' => 0)),
	);

	[$backend] = npcm_backend(array('hosts' => $hosts));

	$query       = new NpcHostsController();
	$query->sort = 'current_state';

	expect(array_column($backend->hosts($query), 'host_name'))->toBe(array('c', 'a', 'b'));

	$query       = new NpcHostsController();
	$query->sort = 'alias';
	$query->dir  = 'ASC';

	expect(npcm_strict(fn () => array_column($backend->hosts($query), 'host_name')))->toBe(array('c', 'b', 'a'));
});

it('selects the second group of a listing when its id is requested', function () {
	[$backend] = npcm_two_group_backend();

	$query     = new NpcServicegroupsController();
	$query->id = '42';

	expect(array_column($backend->servicegroups($query), 'servicegroup_name'))->toBe(array('y'));
});

it('waits 10 seconds for Livestatus unless told otherwise', function () {
	$read = fn ($object, $class) => (new ReflectionProperty($class, 'timeout'))->getValue($object);

	expect($read(new NpcLivestatusBackend('/var/cache/naemon/live'), NpcLivestatusBackend::class))->toBe(10);
	expect($read(new NpcLivestatusClient('/var/cache/naemon/live'), NpcLivestatusClient::class))->toBe(10);
});
