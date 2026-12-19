<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for controllers/hosts.php. The query semantics are checked
 * against MariaDB in tests/integration/npc_database_test.php.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/hosts.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_results']   = array();
	$GLOBALS['__test_db_fetch_log'] = array();
});

it('asks for only the newest stored check of a host', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hostchecks'] = array(array('perfdata' => 'rta=0.5ms'));

	$rows = (new NpcHostsController())->getPerfData(12);

	expect($rows)->toBe(array(array('perfdata' => 'rta=0.5ms')));

	$query = $GLOBALS['__test_db_fetch_log'][0];
	expect(preg_replace('/\s+/', ' ', $query['sql']))->toContain('WHERE host_object_id = ? ORDER BY hostcheck_id DESC LIMIT 1');
	expect($query['params'])->toBe(array(12));
});

it('returns no rows when a host has no stored check', function () {
	expect((new NpcHostsController())->getPerfData(12))->toBe(array());
});

it('changes a host graph mapping only with the devices realm and a graph the user may view', function (array $realms, array $graphs, int $graph, $refusal) {
	$GLOBALS['__test_denied_realms'] = $realms;
	$GLOBALS['__test_denied_graphs'] = $graphs;
	$GLOBALS['__test_db_calls']      = array();

	try {
		$out = json_decode((new NpcHostsController())->setMappedGraph(array('object_id' => '12', 'local_graph_id' => (string) $graph)), true);
	} finally {
		$GLOBALS['__test_denied_realms'] = array();
		$GLOBALS['__test_denied_graphs'] = array();
	}

	if ($refusal === null) {
		expect($out)->toBe(array('success' => true));
		expect(end($GLOBALS['__test_db_calls'])['params'])->toBe(array(12, $graph));
	} else {
		expect($out)->toBe(array('success' => false, 'msg' => $refusal));
		expect($GLOBALS['__test_db_calls'])->toBe(array());
	}
})->with(array(
	'no devices realm'     => array(array('host.php'), array(), 5, 'You do not have permission to change graph mappings.'),
	'graph not viewable'   => array(array(), array(5), 5, 'The graph does not exist or you may not view it.'),
	'negative graph id'    => array(array(), array(), -3, 'The graph does not exist or you may not view it.'),
	'mapping removed'      => array(array(), array(0), 0, null),
	'viewable graph'       => array(array(), array(), 5, null),
));

it('attaches the latest comments to hosts in one batch', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = [
		['host_object_id' => 1, 'problem_has_been_acknowledged' => 1],
		['host_object_id' => 2, 'problem_has_been_acknowledged' => 0]
	];
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_comments'] = [
		['object_id' => 1, 'entry_type' => 4, 'author_name' => 'operator', 'comment_data' => 'ack'],
		['object_id' => 1, 'entry_type' => 1, 'author_name' => 'operator', 'comment_data' => 'latest'],
		['object_id' => 1, 'entry_type' => 1, 'author_name' => 'operator', 'comment_data' => 'old']
	];
	$rows = json_decode((new NpcHostsController())->getHosts(), true)['response']['value']['items'];
	expect($rows[0]['acknowledgement'])->toBe('operator*|*ack');
	expect($rows[0]['comment'])->toBe('operator*|*latest');
	expect($rows[1]['comment'])->toBe(0);
	expect($GLOBALS['__test_db_fetch_log'])->toHaveCount(3);
});

it('gives each host the seconds it has been in its state', function () {
	$changed = date('Y-m-d H:i:s', time() - 3600);

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 1, 'problem_has_been_acknowledged' => 0, 'last_state_change' => $changed),
		array('host_object_id' => 2, 'problem_has_been_acknowledged' => 0, 'last_state_change' => '0000-00-00 00:00:00'),
		array('host_object_id' => 3, 'problem_has_been_acknowledged' => 0),
	);

	$rows = json_decode((new NpcHostsController())->getHosts(), true)['response']['value']['items'];

	expect($rows[0]['state_duration'])->toBeGreaterThanOrEqual(3600)->toBeLessThan(3660);
	expect($rows[1]['state_duration'])->toBeNull();
	expect($rows[2]['state_duration'])->toBeNull();
});

it('never reports a negative state duration for a change in the future', function () {
	$controller = new NpcHostsController();

	expect($controller->stateDuration('2026-01-01 00:00:10', strtotime('2026-01-01 00:00:00')))->toBe(0);
	expect($controller->stateDuration('2026-01-01 00:01:40', strtotime('2026-01-01 00:03:00')))->toBe(80);
	expect($controller->stateDuration('not a date', time()))->toBeNull();
	expect($controller->stateDuration(null, time()))->toBeNull();
});
