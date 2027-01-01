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

require_once __DIR__ . '/support/import-controller.php';

beforeAll(fn () => npc_import_test_boot());
beforeEach(fn () => npc_import_test_reset());
afterEach(fn () => npc_import_test_clean());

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
	npc_import_test_planned(array(11, 13, 14, 15));

	$import = new NpcImportController();

	expect($import->save())->toBe('');
	expect($import->location)->toBe(NpcImportController::PAGE);

	expect($GLOBALS['__test_device_saves'])->toHaveCount(1);
	$saved = $GLOBALS['__test_device_saves'][0];

	expect(array($saved['device_template_id'], $saved['description'], $saved['hostname']))->toBe(array(3, 'db1', '192.0.2.21'));

	$maps = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'UPDATE host') !== false));

	expect(array_column($maps, 'params'))->toBe(array(array(11, 40), array(13, 5)));

	expect($GLOBALS['__test_messages'])->toBe(array(array(
		'id'      => 'npc_import',
		'message' => 'db1: added as Cacti device 40; twin: The address matches more than one Cacti device; v6host: mapped to Cacti device 5',
		'level'   => MESSAGE_LEVEL_ERROR,
	)));
});

it('reports a clean import as information', function () {
	$_REQUEST = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => '0123456789abcdef');
	npc_import_test_planned(array(11));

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
	npc_import_test_planned(array(11, 14));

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

it('names the plan for each result of the device search', function ($match, string $plan) {
	expect((new NpcImportController())->plan($match, array('5' => 'core')))->toBe($plan);
})->with(array(
	'lookup failed' => array(0, 'Left out: a name lookup failed, so the address cannot be compared with the Cacti devices'),
	'own name'      => array(-1, 'Left out: The name of this host got no answer. Leave the host out of the next import if it holds back others'),
	'not looked up' => array(-2, 'Left out: The time for lookups was over before the name of this host. Import it again without the hosts whose own names got no answer'),
	'ambiguous'     => array(false, 'Left out: the address matches more than one Cacti device'),
	'known'         => array('5', 'Mapped to the existing device core'),
	'unnamed'       => array('6', 'Mapped to the existing device 6'),
	'absent'        => array(null, 'A new device is added'),
));

it('names the devices whose names got no answer', function () {
	$import = new NpcImportController();

	expect($import->unansweredNotice(array()))->toBe('');
	expect($import->unansweredNotice(array(array('a<b>.example', 'x'), array('b.example', 'y'))))
		->toBe('<p>The names of these Cacti devices could not be looked up. Check that they are not in the list above before you continue: a&lt;b&gt;.example, b.example</p>');

	$many = $import->unansweredNotice(array_map(fn ($i) => array("h$i.example", ''), range(1, 12)));
	expect($many)->toContain('h10.example, ...')->not->toContain('h11.example');
});

/** An import page with a device search that records what it is asked. */
function npc_import_page_with_search() {
	return new class extends NpcImportController {
		public $search;

		protected function deviceSearch() {
			return $this->search = new class extends NpcSyncController {
				var $seen = array();

				function checkHostExists($ip, $cache_id, $host_name = '') {
					$this->seen[]     = array($ip, $host_name);
					$this->unanswered = array(array('dead<1>.example', ''));
					$this->namesLeft  = array('new<1>.example', 'new2.example');

					return self::LOOKUP_FAILED;
				}
			};
		}
	};
}

it('shows on the page which names got no answer and how many are left', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');
	$import   = npc_import_page_with_search();
	$html     = $import->confirm();

	expect($import->search->seen)->toBe(array(array('192.0.2.21', 'db1')));
	expect($html)->toContain('before you continue: dead&lt;1&gt;.example</p>');
	expect($html)->toContain('<p>Cacti device names without a result: 2 (new&lt;1&gt;.example, new2.example). The time for lookups was over or the name server did not answer, so hosts without a match are left out. Start the import again to go on with these names.</p>');
});

it('shows no notice when every name was looked up', function () {
	expect((new NpcImportController())->leftNotice(array()))->toBe('');
});

/** The import page with a device search that has these results by address, null for any other. */
function npc_import_page_with_results(array $results, bool $unwritable = false) {
	return new class ($results, $unwritable) extends NpcImportController {
		public function __construct(public $results, public $unwritable) {
		}

		protected function deviceSearch() {
			$search = new class extends NpcSyncController {
				var $results;

				function checkHostExists($ip, $cache_id, $host_name = '') {
					return $this->results[$ip] ?? null;
				}
			};

			$search->results         = $this->results;
			$search->cacheUnwritable = $this->unwritable;

			return $search;
		}
	};
}

it('does not add a host that the confirmation page left out', function ($result) {
	$_REQUEST = array('chk_11' => 'on', 'chk_12' => 'on', 'template_id' => '3');
	$html     = npc_import_page_with_results(array('192.0.2.21' => $result))->confirm();

	preg_match("/name='cache_id' value='([0-9a-f]{16})'/", $html, $key);
	expect($html)->toContain('<td>db1</td><td>192.0.2.21</td><td>Left out: ');

	/* By now the search finds that no device exists. */
	$_REQUEST = array('selected_items' => '11,12', 'template_id' => '3', 'cache_id' => $key[1]);
	npc_import_page_with_results(array())->save();

	expect(array_column($GLOBALS['__test_device_saves'], 'description'))->toBe(array('web1'));
	expect($GLOBALS['__test_messages'][0]['message'])->toBe('db1: Left out, because the confirmation page did not plan to import this host. Start the import again; web1: added as Cacti device 40');
	expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
})->with(array('ambiguous' => array(false), 'lookup failed' => array(0), 'no answer' => array(-1), 'not looked up' => array(-2)));

it('adds nothing for a key without a confirmation page', function ($key) {
	npc_import_test_planned(array(11), 'fedcba9876543210');
	$_REQUEST = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => $key);

	npc_import_page_with_results(array())->save();

	expect($GLOBALS['__test_device_saves'])->toBe(array());
	expect($GLOBALS['__test_messages'][0]['message'])->toStartWith('db1: Left out, ');
})->with(array('another key' => array('0123456789abcdef'), 'a list' => array(array('fedcba9876543210')), 'no key' => array('')));

it('keeps the plans of the last five confirmation pages', function () {
	$_REQUEST = array('chk_11' => 'on', 'chk_12' => 'on', 'template_id' => '3');

	foreach (range(1, 6) as $i) {
		preg_match("/name='cache_id' value='([0-9a-f]{16})'/", npc_import_page_with_results(array('192.0.2.21' => 5))->confirm(), $key);
		$keys[] = $key[1];
	}

	expect(array_map('strval', array_keys($_SESSION['npc_import'])))->toBe(array_slice($keys, 1));
	expect($_SESSION['npc_import'][$keys[5]])->toBe(array(11 => 5, 12 => null));
});

it('tells on the page that the address cache can not be written', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');
	$notice   = '<p>The address cache cannot be written, so the next import cannot go on from this one. While a device name gets no answer, no new host is added. Check the permissions of the Cacti cache directory; the Cacti log names it.</p>';

	expect(substr_count(npc_import_page_with_results(array(), true)->confirm(), $notice))->toBe(1);
	expect(npc_import_page_with_results(array())->confirm())->not->toContain('address cache');
});

it('does not add a host that the confirmation page mapped to a device', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');
	$html     = npc_import_page_with_results(array('192.0.2.21' => '5'))->confirm();

	preg_match("/name='cache_id' value='([0-9a-f]{16})'/", $html, $key);
	expect($html)->toContain('<td>Mapped to the existing device core &lt;v6&gt;</td>');

	/* By now the search no longer finds that device. */
	$_REQUEST = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => $key[1]);
	npc_import_page_with_results(array())->save();

	expect($GLOBALS['__test_device_saves'])->toBe(array());
	expect($GLOBALS['__test_messages'][0]['message'])->toBe('db1: The device that the confirmation page showed for this host was not found. Start the import again');
	expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
});

it('keeps the plan of a page whose key has only digits', function () {
	npc_import_test_planned(array(11), '1234567890123456');
	$_REQUEST = array('chk_12' => 'on', 'template_id' => '3');
	npc_import_page_with_results(array())->confirm();

	$_REQUEST = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => '1234567890123456');
	npc_import_page_with_results(array())->save();

	expect($GLOBALS['__test_device_saves'])->toHaveCount(1);
});
