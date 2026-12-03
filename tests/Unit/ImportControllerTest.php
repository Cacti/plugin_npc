<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the Import tab in controllers/import.php: the list of
 * unmapped Nagios hosts, the confirmation of what the import will do, and
 * the import itself. The Nagios hosts come from the NDOUtils backend, whose
 * queries the test answers; devices are added through a stand-in for
 * api_device_save() that records its arguments.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/import.php');

	if (!function_exists('api_device_save')) {
		function api_device_save(...$args) {
			$GLOBALS['__test_device_saves'][] = $args;

			return $GLOBALS['__test_device_id'];
		}
	}

	if (!function_exists('general_header')) {
		function general_header() {
			print '[general_header]';
		}
	}

	if (!function_exists('bottom_footer')) {
		function bottom_footer() {
			print '[bottom_footer]';
		}
	}
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']      = array();
	$GLOBALS['__test_db_fetch_log']  = array();
	$GLOBALS['__test_denied_realms'] = array();
	$GLOBALS['__test_messages']      = array();
	$GLOBALS['__test_device_saves']  = array();
	$GLOBALS['__test_device_id']     = 40;
	$GLOBALS['__test_config']        = array('default_template' => '2');

	$GLOBALS['__test_db_results'] = array(
		'db_fetch_assoc_prepared' => array(
			'FROM npc_hoststatus' => array(
				array('host_object_id' => 12, 'host_name' => 'web1', 'address' => '192.0.2.11', 'alias' => 'Web <one>'),
				array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => 'Database'),
				array('host_object_id' => 13, 'host_name' => 'v6host', 'address' => '2001:db8::10', 'alias' => ''),
				array('host_object_id' => 14, 'host_name' => 'twin', 'address' => '192.0.2.99', 'alias' => ''),
				array('host_object_id' => 15, 'host_name' => 'mapped', 'address' => '192.0.2.50', 'alias' => ''),
			),
			'WHERE npc_host_object_id > ?' => array(array('npc_host_object_id' => 15)),
			'FROM host_template'           => array(array('id' => 2, 'name' => 'Generic <SNMP>'), array('id' => 3, 'name' => 'Linux')),
			'SELECT id, description'       => array(array('id' => 5, 'description' => 'core <v6>')),
		),
		'db_fetch_assoc' => array(
			'SELECT id, hostname'          => array(
				array('id' => 5, 'hostname' => '2001:DB8:0::10'),
				array('id' => 6, 'hostname' => '192.0.2.99'),
				array('id' => 7, 'hostname' => '192.0.2.99'),
			),
		),
		'db_fetch_cell_prepared' => array(
			'SELECT id FROM host_template'   => 3,
			'SELECT name FROM host_template' => 'Linux',
		),
	);
});

afterEach(function () {
	$_REQUEST = array();
	$GLOBALS['__test_config'] = array();
});

it('lists the unmapped Nagios hosts by name, escaped, with the device templates', function () {
	$html = (new NpcImportController())->listHosts();

	preg_match_all("/name='chk_([0-9]+)'/", $html, $ids);

	expect($ids[1])->toBe(array('11', '14', '13', '12'));
	expect($html)->toContain('Web &lt;one&gt;');
	expect($html)->not->toContain('Web <one>');
	expect($html)->toContain("<option value='2' selected>Generic &lt;SNMP&gt;</option>");
	expect($html)->toContain("<option value='0'>None</option>");
	expect($html)->toContain("name='action' value='confirm'");
});

it('says so when every Nagios host is mapped', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['WHERE npc_host_object_id > ?'] = array(
		array('npc_host_object_id' => 11), array('npc_host_object_id' => 12), array('npc_host_object_id' => 13),
		array('npc_host_object_id' => 14), array('npc_host_object_id' => 15),
	);

	$html = (new NpcImportController())->listHosts();

	expect($html)->toContain('Every Nagios host is mapped to a Cacti device.');
	expect($html)->not->toContain('<form');
});

it('refuses every step to a user without the Devices realm', function ($step) {
	$GLOBALS['__test_denied_realms'] = array('host.php');
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3', 'selected_items' => '11');

	$html = (new NpcImportController())->$step();

	expect($html)->toContain('You do not have permission to add devices');
	expect($GLOBALS['__test_device_saves'])->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
})->with(array('listHosts', 'confirm', 'save'));

it('shows what the import will do for each selected host', function () {
	$_REQUEST = array('chk_11' => 'on', 'chk_13' => 'on', 'chk_14' => 'on', 'chk_15' => 'on', 'chk_99' => 'on', 'chk_x' => 'on', 'template_id' => '3');

	$html = (new NpcImportController())->confirm();

	expect($html)->toStartWith('[general_header]');
	expect($html)->toContain("name='selected_items' value='11,14,13'");
	expect($html)->toContain("name='template_id' value='3'");
	expect($html)->toMatch("/name='cache_id' value='[0-9a-f]{16}'/");
	expect($html)->toContain('<td>db1</td><td>192.0.2.21</td><td>A new device is added</td>');
	expect($html)->toContain('<td>v6host</td><td>2001:db8::10</td><td>Mapped to the existing device core &lt;v6&gt;</td>');
	expect($html)->toContain('<td>twin</td><td>192.0.2.99</td><td>Left out: the address matches more than one Cacti device</td>');
	expect($html)->toContain('New devices use the Device Template Linux.');
	expect($GLOBALS['__test_device_saves'])->toBe(array());
});

it('sends the user back when the selection or the template is not usable', function ($request) {
	$_REQUEST = $request;

	$import = new NpcImportController();

	expect($import->confirm())->toBe('');
	expect($import->location)->toBe(NpcImportController::PAGE);
	expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
	expect($GLOBALS['__test_messages'][0]['message'])->toBe('Select at least one Nagios host and a valid Device Template.');
})->with(array(
	'no host'              => array(array('template_id' => '3')),
	'only a mapped host'   => array(array('chk_15' => 'on', 'template_id' => '3')),
	'no template'          => array(array('chk_11' => 'on')),
	'template not a number' => array(array('chk_11' => 'on', 'template_id' => '3 OR 1')),
	'template as a list'   => array(array('chk_11' => 'on', 'template_id' => array('3'))),
));

it('refuses a template that does not exist', function () {
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']['SELECT id FROM host_template'] = '';
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '42');

	expect((new NpcImportController())->confirm())->toBe('');
	expect($GLOBALS['__test_messages'])->toHaveCount(1);
});

it('accepts no device template', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '0');

	expect((new NpcImportController())->confirm())->toContain('New devices use the Device Template None.');
});

it('imports the confirmed hosts with the names and addresses Nagios has', function () {
	$_REQUEST = array('selected_items' => '11,13,14,15', 'template_id' => '3', 'cache_id' => '0123456789abcdef', 'description' => 'other', 'ip' => '203.0.113.1');

	$import = new NpcImportController();

	expect($import->save())->toBe('');
	expect($import->location)->toBe(NpcImportController::PAGE);

	expect($GLOBALS['__test_device_saves'])->toHaveCount(1);
	expect(array_slice($GLOBALS['__test_device_saves'][0], 1, 3))->toBe(array(3, 'db1', '192.0.2.21'));

	$maps = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'UPDATE host') !== false));

	expect(array_column($maps, 'params'))->toBe(array(array(11, 40), array(13, 5)));

	expect($GLOBALS['__test_messages'])->toBe(array(array(
		'id'      => 'npc_import',
		'message' => 'db1: added as Cacti device 40; twin: The address matches more than one Cacti device; v6host: mapped to Cacti device 5',
		'level'   => MESSAGE_LEVEL_ERROR,
	)));
});

it('reports a clean import as information', function () {
	$_REQUEST = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => 'not a key');

	(new NpcImportController())->save();

	expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_INFO);
	expect($GLOBALS['__test_messages'][0]['message'])->toBe('db1: added as Cacti device 40');
});

it('escapes the Nagios host name in the import message', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 11, 'host_name' => '<b>db1</b>', 'address' => '192.0.2.21', 'alias' => ''),
		array('host_object_id' => 14, 'host_name' => 'twin<i>', 'address' => '192.0.2.99', 'alias' => ''),
	);
	$_REQUEST = array('selected_items' => '11,14', 'template_id' => '3', 'cache_id' => '0123456789abcdef');

	(new NpcImportController())->save();

	expect($GLOBALS['__test_messages'][0]['message'])->toBe('&lt;b&gt;db1&lt;/b&gt;: added as Cacti device 40; twin&lt;i&gt;: The address matches more than one Cacti device');
});

it('imports nothing for a malformed selection or template', function ($request) {
	$_REQUEST = $request;

	$import = new NpcImportController();

	expect($import->save())->toBe('');
	expect($import->location)->toBe(NpcImportController::PAGE);
	expect($GLOBALS['__test_device_saves'])->toBe(array());
	expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
})->with(array(
	'ids with text'      => array(array('selected_items' => '11,x', 'template_id' => '3')),
	'empty list'         => array(array('selected_items' => '', 'template_id' => '3')),
	'trailing comma'     => array(array('selected_items' => '11,', 'template_id' => '3')),
	'list as an array'   => array(array('selected_items' => array('11'), 'template_id' => '3')),
	'bad template'       => array(array('selected_items' => '11', 'template_id' => '-1')),
));
