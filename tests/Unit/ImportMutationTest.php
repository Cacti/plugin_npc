<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Exact output and boundary coverage for controllers/import.php: the whole
 * HTML of each step, the limits of the ids and the template taken from the
 * request, and what the host query is asked for.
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


function npci_hosts_two() {
	return array(
		array('host_object_id' => 12, 'host_name' => 'web1', 'address' => '192.0.2.11', 'alias' => 'Web <one>'),
		array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => null),
	);
}

it('draws the whole list of unmapped hosts', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus']        = npci_hosts_two();
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['WHERE npc_host_object_id > ?'] = array();

	expect((new NpcImportController())->listHosts())->toBe(
		"<div class='cactiTable'><div class='cactiTableTitle'><span>Import Nagios Hosts</span></div><table class='cactiTable'></table>" .
		"<form method='post' action='npc.php' id='npc-import-form'><input type='hidden' name='module' value='import'><input type='hidden' name='action' value='confirm'>" .
		"<table class='cactiTable'><thead><tr class='tableHeader'><th class='tableSubHeaderCheckAll'><input type='checkbox' id='npc-import-all' aria-label='Select all'></th>" .
		'<th>Host</th><th>Address</th><th>Alias</th></tr></thead><tbody>' .
		"<tr class='tableRow odd'><td><input type='checkbox' class='npc-import-host' name='chk_11' id='chk_11' value='on'></td><td><label for='chk_11'>db1</label></td><td>192.0.2.21</td><td></td></tr>" .
		"<tr class='tableRow even'><td><input type='checkbox' class='npc-import-host' name='chk_12' id='chk_12' value='on'></td><td><label for='chk_12'>web1</label></td><td>192.0.2.11</td><td>Web &lt;one&gt;</td></tr>" .
		"</tbody></table><table class='cactiTable'><tr><td><label for='npc-import-template'>Device Template for new devices:</label> " .
		"<select id='npc-import-template' name='template_id'><option value='0'>None</option><option value='2' selected>Generic &lt;SNMP&gt;</option><option value='3'>Linux</option></select> " .
		"<input type='submit' class='ui-button ui-corner-all ui-widget' value='Continue'></td></tr></table></form></div>" .
		"<script type='text/javascript' >$('#npc-import-all').on('change', function() { $('.npc-import-host').prop('checked', this.checked); });</script>"
	);
});

it('draws the box of an import with nothing left to import', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array();

	expect((new NpcImportController())->listHosts())->toBe(
		"<div class='cactiTable'><div class='cactiTableTitle'><span>Import Nagios Hosts</span></div><table class='cactiTable'>" .
		'<tr><td>Every Nagios host is mapped to a Cacti device.</td></tr></table></div>'
	);
});

it('draws the whole confirmation page', function () {
	$_REQUEST = array('chk_11' => 'on', 'chk_13' => 'on', 'chk_14' => 'on', 'template_id' => '3');

	$html = (new NpcImportController())->confirm();
	$html = preg_replace("/name='cache_id' value='[0-9a-f]{16}'/", "name='cache_id' value='KEY'", $html, -1, $count);

	expect($count)->toBe(1);
	expect($html)->toBe(
		"[general_header]<div class='cactiTable'><div class='cactiTableTitle'><span>Import Nagios Hosts</span></div><table class='cactiTable'></table>" .
		"<form method='post' action='npc.php'><input type='hidden' name='module' value='import'><input type='hidden' name='action' value='save'>" .
		"<input type='hidden' name='template_id' value='3'><input type='hidden' name='cache_id' value='KEY'>" .
		"<input type='hidden' name='selected_items' value='11,14,13'>" .
		"<table class='cactiTable'><tr><td class='textArea'><p>Click Continue to import these Nagios hosts. New devices use the Device Template Linux.</p></td></tr></table>" .
		"<table class='cactiTable'><thead><tr class='tableHeader'><th>Host</th><th>Address</th><th>Import</th></tr></thead><tbody>" .
		"<tr class='tableRow odd'><td>db1</td><td>192.0.2.21</td><td>A new device is added</td></tr>" .
		"<tr class='tableRow even'><td>twin</td><td>192.0.2.99</td><td>Left out: the address matches more than one Cacti device</td></tr>" .
		"<tr class='tableRow odd'><td>v6host</td><td>2001:db8::10</td><td>Mapped to the existing device core &lt;v6&gt;</td></tr>" .
		"</tbody></table><table class='cactiTable'><tr><td class='saveRow'>" .
		"<a class='ui-button ui-corner-all ui-widget' href='npc.php?module=layout&action=drawFrame&tab=import'>Cancel</a> " .
		"<input type='submit' class='ui-button ui-corner-all ui-widget' value='Continue'></td></tr></table></form></div>[bottom_footer]"
	);
});

it('names the existing device by its id when it has no description', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['SELECT id, hostname'] = array(array('id' => 8, 'hostname' => '192.0.2.21'));
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['SELECT id, description'] = array();
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');

	expect((new NpcImportController())->confirm())->toContain('<td>Mapped to the existing device 8</td>');
});

it('uses a new key for every confirmation', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');

	preg_match("/name='cache_id' value='([0-9a-f]{16})'/", (new NpcImportController())->confirm(), $one);
	preg_match("/name='cache_id' value='([0-9a-f]{16})'/", (new NpcImportController())->confirm(), $two);

	expect($one[1])->not->toBe($two[1]);
});

it('reads the ids of the checkboxes only when they are 1 to 10 digits', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 1, 'host_name' => 'one', 'address' => '192.0.2.1', 'alias' => ''),
		array('host_object_id' => 2147483647, 'host_name' => 'max', 'address' => '192.0.2.2', 'alias' => ''),
		array('host_object_id' => 5, 'host_name' => 'five', 'address' => '192.0.2.5', 'alias' => ''),
	);
	$_REQUEST = array('chk_1' => 'on', 'chk_2147483647' => 'on', 'chk_12345678901' => 'on', 'chk_' => 'on', 'chk_5x' => 'on', "chk_5\n" => 'on', 'xchk_5' => 'on', 'template_id' => '3');

	$html = (new NpcImportController())->confirm();

	expect($html)->toContain("name='selected_items' value='2147483647,1'");
});

it('reads a list of ids only when each is 1 to 10 digits', function (string $list, bool $accepted) {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => ''),
		array('host_object_id' => 2147483647, 'host_name' => 'max', 'address' => '192.0.2.2', 'alias' => ''),
	);
	$_REQUEST = array('selected_items' => $list, 'template_id' => '3', 'cache_id' => '0123456789abcdef');

	(new NpcImportController())->save();

	expect(count($GLOBALS['__test_device_saves']))->toBe($accepted ? 1 : 0);
})->with(array(
	'one id'             => array('11', true),
	'ten digits'         => array('2147483647', true),
	'eleven digits'      => array('12345678901', false),
	'second too long'    => array('11,12345678901', false),
	'a leading comma'    => array(',11', false),
	'a trailing newline' => array("11\n", false),
	'a space'            => array('11, 12', false),
));

it('takes a template of 1 to 10 digits that exists, or none', function (string $value, $expected) {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => $value);

	$html = (new NpcImportController())->confirm();

	if ($expected === null) {
		expect($html)->toBe('');
	} else {
		expect($html)->toContain("name='template_id' value='" . $expected . "'");
	}
})->with(array(
	'none'         => array('0', 0),
	'ten digits'   => array('1234567890', 1234567890),
	'eleven digits' => array('12345678901', null),
	'empty'        => array('', null),
	'newline'      => array("3\n", null),
	'negative'     => array('-3', null),
));

it('asks for the template by id and for the hosts of any state, 1000 at most', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '3');

	(new NpcImportController())->confirm();

	$calls = $GLOBALS['__test_db_fetch_log'];
	$found = array_values(array_filter($calls, fn ($call) => strpos($call['sql'], 'SELECT id FROM host_template') !== false));

	expect($found[0]['params'])->toBe(array(3));

	$name = array_values(array_filter($calls, fn ($call) => strpos($call['sql'], 'SELECT name FROM host_template') !== false));

	expect($name[0]['params'])->toBe(array(3));

	$mapped = array_values(array_filter($calls, fn ($call) => strpos($call['sql'], 'npc_host_object_id > ?') !== false));

	expect($mapped[0]['params'])->toBe(array(0));
});

it('does not look a template up for none', function () {
	$_REQUEST = array('chk_11' => 'on', 'template_id' => '0');

	(new NpcImportController())->confirm();

	expect(array_filter($GLOBALS['__test_db_fetch_log'], fn ($call) => strpos($call['sql'], 'SELECT id FROM host_template') !== false))->toBe(array());
});

it('lists the unmapped hosts with their values typed and in name order', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => '12', 'host_name' => 'b', 'address' => '192.0.2.2', 'alias' => 'B'),
		array('host_object_id' => '0', 'host_name' => 'zero', 'address' => '192.0.2.3', 'alias' => ''),
		array('host_object_id' => '11', 'host_name' => 'a', 'address' => '192.0.2.1'),
		array('host_object_id' => '15', 'host_name' => 'mapped', 'address' => '192.0.2.5', 'alias' => ''),
	);

	$rows = (new NpcImportController())->unmappedHosts();

	expect($rows)->toBe(array(
		array('host_object_id' => 11, 'host_name' => 'a', 'address' => '192.0.2.1', 'alias' => ''),
		array('host_object_id' => 12, 'host_name' => 'b', 'address' => '192.0.2.2', 'alias' => 'B'),
	));
	expect((new NpcImportController())->unmappedHosts(array(12)))->toBe(array(
		array('host_object_id' => 12, 'host_name' => 'b', 'address' => '192.0.2.2', 'alias' => 'B'),
	));
	expect((new NpcImportController())->unmappedHosts(array()))->toBe(array());
});

it('refuses the steps with the whole denial box', function () {
	$GLOBALS['__test_denied_realms'] = array('host.php');

	expect((new NpcImportController())->listHosts())->toBe(
		"<div class='cactiTable'><table class='cactiTable'><tr><td>You do not have permission to add devices</td></tr></table></div>"
	);
	expect((new NpcImportController())->confirm())->toBe(
		"[general_header]<div class='cactiTable'><table class='cactiTable'><tr><td>You do not have permission to add devices</td></tr></table></div>[bottom_footer]"
	);
});

it('says in the message which hosts were added, mapped or left out, in order', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 13, 'host_name' => 'v6host', 'address' => '2001:db8::10', 'alias' => ''),
		array('host_object_id' => 14, 'host_name' => 'twin', 'address' => '192.0.2.99', 'alias' => ''),
	);
	$_REQUEST = array('selected_items' => '13,14', 'template_id' => '0', 'cache_id' => '0123456789abcdef');

	(new NpcImportController())->save();

	expect($GLOBALS['__test_messages'][0]['message'])->toBe('twin: The address matches more than one Cacti device; v6host: mapped to Cacti device 5');
	expect($GLOBALS['__test_messages'][0]['id'])->toBe('npc_import');
	expect($GLOBALS['__test_device_saves'])->toBe(array());
});

it('alternates the shade of every row of both tables', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array();

	foreach (array(21, 22, 23, 24) as $id) {
		$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'][] = array('host_object_id' => $id, 'host_name' => 'h' . $id, 'address' => '192.0.2.' . $id, 'alias' => '');
	}

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['WHERE npc_host_object_id > ?'] = array();

	preg_match_all("/class='tableRow (odd|even)'/", (new NpcImportController())->listHosts(), $list);

	expect($list[1])->toBe(array('odd', 'even', 'odd', 'even'));

	$_REQUEST = array('chk_21' => 'on', 'chk_22' => 'on', 'chk_23' => 'on', 'chk_24' => 'on', 'template_id' => '3');

	preg_match_all("/class='tableRow (odd|even)'/", (new NpcImportController())->confirm(), $confirm);

	expect($confirm[1])->toBe(array('odd', 'even', 'odd', 'even'));
});

it('selects the template of the setting even when the database gives its id as text', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM host_template'] = array(array('id' => '2', 'name' => 'Generic'), array('id' => '3', 'name' => 'Linux'));

	$html = (new NpcImportController())->listHosts();

	expect($html)->toContain("<option value='2' selected>Generic</option><option value='3'>Linux</option>");
});

it('gives the alias of a host as text', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['FROM npc_hoststatus'] = array(
		array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => 5),
	);

	expect((new NpcImportController())->unmappedHosts())->toBe(array(
		array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => '5'),
	));
});

it('asks the backend for at most 1000 hosts of any state', function () {
	(new NpcImportController())->unmappedHosts();

	$asks = array_values(array_filter($GLOBALS['__test_db_fetch_log'], fn ($call) => strpos($call['sql'], 'FROM npc_hoststatus') !== false));

	$limits = array_values(array_filter(array_map(fn ($call) => preg_match('/LIMIT (\d+, \d+)/', $call['sql'], $m) ? $m[1] : null, $asks)));

	expect($limits)->toBe(array('0, 1000'));
});

it('keeps a valid import key for the whole import and replaces a bad one by a new 16 digit key', function (string $key, bool $kept) {
	$base = sys_get_temp_dir() . '/npc-import-' . uniqid();
	mkdir($base . '/cache', 0777, true);

	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array();
	$restore                                                      = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path']                               = $base;
	$_REQUEST                                                     = array('selected_items' => '11', 'template_id' => '3', 'cache_id' => $key);

	try {
		(new NpcImportController())->save();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	$used = json_decode(file_get_contents($base . '/cache/npc_address_cache.json'), true)['key'];

	if ($kept) {
		expect($used)->toBe($key);
	} else {
		expect($used)->not->toBe($key);
		expect($used)->toMatch('/^[0-9a-f]{16}$/D');
	}
})->with(array(
	'valid'         => array('0123456789abcdef', true),
	'upper case'    => array('0123456789ABCDEF', false),
	'too short'     => array('0123456789abcde', false),
	'too long'      => array('0123456789abcdef0', false),
	'trailing line' => array("0123456789abcdef\n", false),
	'missing'       => array('', false),
));

it('draws the nonce of the page in the script of the host list', function () {
	$bootstrap = realpath(__DIR__ . '/../bootstrap-unit.php');
	$root      = dirname(__DIR__, 2);

	$script = <<<'CHILD'
<?php
error_reporting(0);

class CactiSecureHeaders {
	public static function getNonceAttribute(): string {
		return 'nonce="N0NCE"';
	}
}

require $argv[1];
npc_test_stub_cacti_includes();
require $argv[2] . '/setup.php';
require $argv[2] . '/controllers/controller.php';
npc_test_load($argv[2] . '/controllers/import.php');

$GLOBALS['__test_db_results'] = array('db_fetch_assoc_prepared' => array(
	'FROM npc_hoststatus' => array(array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => '')),
));

echo '<<<' . (new NpcImportController())->listHosts() . '>>>';
CHILD;

	$tmp = tempnam(sys_get_temp_dir(), 'imp_');

	try {
		file_put_contents($tmp, $script);

		$output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($bootstrap) . ' ' . escapeshellarg($root) . ' 2>&1');
	} finally {
		@unlink($tmp);
	}

	expect($output)->toContain("</form></div><script type='text/javascript' nonce=\"N0NCE\">$('#npc-import-all')");
});
