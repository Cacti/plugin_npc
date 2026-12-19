<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the service listing query in controllers/services.php.
 * The row counts are checked against MariaDB in
 * tests/integration/npc_database_test.php.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/services.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_fetch_log'] = array();
});

it('refuses a service graph mapping to a user without the devices realm or the graph', function (array $realms, array $graphs, string $refusal, string $graph = '8') {
	$GLOBALS['__test_denied_realms'] = $realms;
	$GLOBALS['__test_denied_graphs'] = $graphs;
	$GLOBALS['__test_db_calls']      = array();

	try {
		$out = json_decode((new NpcServicesController())->setMappedGraph(array('object_id' => '30', 'local_graph_id' => $graph)), true);
	} finally {
		$GLOBALS['__test_denied_realms'] = array();
		$GLOBALS['__test_denied_graphs'] = array();
	}

	expect($out)->toBe(array('success' => false, 'msg' => $refusal));
	expect($GLOBALS['__test_db_calls'])->toBe(array());
})->with(array(
	'no devices realm'   => array(array('host.php'), array(), 'You do not have permission to change graph mappings.'),
	'graph not viewable' => array(array(), array(8), 'The graph does not exist or you may not view it.'),
	'negative graph id'  => array(array(), array(), 'The graph does not exist or you may not view it.', '-8'),
));

it('does not join the hostgroup tables when no hostgroup filter is set', function () {
	(new NpcServicesController())->services();

	foreach ($GLOBALS['__test_db_fetch_log'] as $query) {
		expect($query['sql'])->not->toContain('npc_hostgroup');
	}

	expect(count($GLOBALS['__test_db_fetch_log']))->toBe(2);
});

it('joins the hostgroup tables and binds the alias when filtering by hostgroup', function () {
	$services            = new NpcServicesController();
	$services->hostgroup = 'web servers';

	$services->services();

	foreach ($GLOBALS['__test_db_fetch_log'] as $query) {
		expect($query['sql'])->toContain('LEFT JOIN npc_hostgroups hg ON hgm.hostgroup_id = hg.hostgroup_id');
		expect($query['sql'])->toContain('hg.alias = ?');
		expect($query['params'][1])->toBe('web servers');
	}
});

it('uses three database reads for a 25-service page', function () {
	$GLOBALS['__test_db_results'] = [];
	$rows = [];
	for ($i = 1; $i <= 25; $i++) {
		$rows[] = ['service_object_id' => $i, 'problem_has_been_acknowledged' => 0, 'scheduled_downtime_depth' => 0];
	}
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_servicestatus'] = $rows;
	$result = json_decode((new NpcServicesController())->getServices(), true);
	expect($result['response']['value']['items'])->toHaveCount(25);
	expect($GLOBALS['__test_db_fetch_log'])->toHaveCount(3);
});

it('gives each service the seconds it has been in its state', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_servicestatus'] = array(
		array('service_object_id' => 1, 'problem_has_been_acknowledged' => 0, 'scheduled_downtime_depth' => 0, 'last_state_change' => date('Y-m-d H:i:s', time() - 90)),
		array('service_object_id' => 2, 'problem_has_been_acknowledged' => 0, 'scheduled_downtime_depth' => 0, 'last_state_change' => '0000-00-00 00:00:00'),
	);

	$items = json_decode((new NpcServicesController())->getServices(), true)['response']['value']['items'];

	expect($items[0]['state_duration'])->toBeGreaterThanOrEqual(90)->toBeLessThan(150);
	expect($items[1]['state_duration'])->toBeNull();
});
