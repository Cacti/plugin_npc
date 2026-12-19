<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for controllers/layout.php: the frame that carries the NPC
 * tabs and the script block handing the current tab to js/npc.js.
 */

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/layout.php');
	require_once __DIR__ . '/support/cacti-stubs.php';
});

beforeEach(function () {
	$GLOBALS['__test_denied_realms'] = array();
});

afterEach(function () {
	unset($_GET['tab'], $_SESSION['sess_user_id']);
});

function npc_layout_output($tab) {
	$_SESSION['sess_user_id'] = 1;

	if ($tab !== null) {
		$_GET['tab'] = $tab;
	}

	ob_start();

	try {
		(new NpcLayoutController())->drawFrame(array('config' => $GLOBALS['config']));
	} finally {
		$html = ob_get_clean();
	}

	return $html;
}

it('hands a known tab name to the page script', function () {
	expect(npc_layout_output('hosts'))->toContain("currentTab:       'hosts'");
});

it('falls back to the dashboard when no tab is requested', function () {
	expect(npc_layout_output(null))->toContain("currentTab:       'dashboard'");
});

it('never writes an unknown or malformed tab value into the script block', function ($tab) {
	$html = npc_layout_output($tab);

	expect($html)->toContain("currentTab:       'dashboard'");
	expect($html)->not->toContain('breakout');
})->with(array(
	'markup that closes the script block' => array("x</script><b>breakout</b>"),
	'quote and statement'                  => array("x';breakout();'"),
	'array value'                          => array(array('breakout')),
));

it('writes empty strings for settings that were never saved', function () {
	$GLOBALS['__test_config'] = array('npc_date_format' => null, 'npc_time_format' => null, 'npc_nagios_url' => null);

	try {
		$html = npc_layout_output('hosts');
	} finally {
		$GLOBALS['__test_config'] = array();
	}

	expect($html)->toContain('dateFormat:       ""');
	expect($html)->toContain('timeFormat:       ""');
	expect($html)->toContain('nagiosUrl:        ""');
});

it('writes the saved settings as JavaScript strings that cannot end the script block', function () {
	$GLOBALS['__test_config'] = array(
		'npc_date_format'   => "Y'm",
		'npc_time_format'   => 'H:i',
		'npc_nagios_url'    => "https://nagios.example/'x</script><b>breakout</b>",
		'npc_host_icons'    => "on'</script>",
		'npc_service_icons' => 'on"',
	);

	try {
		$html = npc_layout_output('hosts');
	} finally {
		$GLOBALS['__test_config'] = array();
	}

	expect($html)->not->toContain('breakout</b>');

	/* The config script runs on to its last entry before the first end tag. */
	$start = strpos($html, 'var npcConfig');
	$block = substr($html, $start, strpos($html, '</script>', $start) - $start);

	expect($block)->toContain('csrfToken:');

	/* JSON_HEX_QUOT leaves no raw double quote inside an encoded string */
	$values = array();

	foreach (array('dateFormat', 'nagiosUrl', 'hostIcons', 'serviceIcons') as $name) {
		preg_match('/' . $name . ':\s+("[^"]*"),/', $block, $match);
		$values[$name] = json_decode($match[1]);
	}

	expect($values)->toBe(array(
		'dateFormat'   => "Y'm",
		'nagiosUrl'    => "https://nagios.example/'x</script><b>breakout</b>",
		'hostIcons'    => "on'</script>",
		'serviceIcons' => 'on"',
	));
});

it('loads the status colours and passes the Cacti URL and the interface text', function () {
	$html = npc_layout_output('services');

	expect($html)->toContain("<link href='plugins/npc/css/npc.css'");
	expect($html)->toContain('cactiUrl:         ' . json_encode($GLOBALS['config']['url_path'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',');
	expect($html)->toContain('"Service Status Totals":"Service Status Totals"');
	expect($html)->toContain('"Updated every {seconds} seconds":"Updated every {seconds} seconds"');
	expect($html)->toContain('"Showing {shown} of {total}":"Showing {shown} of {total}"');
});

it('offers the commands only with the command realm and remote commands enabled', function ($denied, $enabled, $expected) {
	$GLOBALS['__test_denied_realms'] = $denied;
	$GLOBALS['__test_config']        = array('npc_nagios_commands' => $enabled);

	try {
		$html = npc_layout_output('hosts');
	} finally {
		$GLOBALS['__test_denied_realms'] = array();
		$GLOBALS['__test_config']        = array();
	}

	expect($html)->toContain('canCommand:       ' . $expected . ',');
})->with(array(
	'realm and setting'      => array(array(), 'on', 'true'),
	'setting off'            => array(array(), '', 'false'),
	'no command realm'       => array(array('npc1.php'), 'on', 'false'),
));

it('offers the Import tab only to a user with the Devices realm', function () {
	expect(npc_layout_output('hosts'))->toContain('tab=import');

	$GLOBALS['__test_denied_realms'] = array('host.php');

	try {
		$html = npc_layout_output('import');
	} finally {
		$GLOBALS['__test_denied_realms'] = array();
	}

	expect($html)->not->toContain('tab=import');
	expect($html)->toContain("currentTab:       'dashboard'");
	expect($html)->not->toContain("id='npc-import'");
});

it('draws the host list on the Import tab instead of the script container', function () {
	npc_test_stub_cacti_includes();
	$GLOBALS['__test_db_results'] = array('db_fetch_assoc_prepared' => array('FROM npc_hoststatus' => array(
		array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => ''),
	)));

	try {
		$html = npc_layout_output('import');
	} finally {
		$GLOBALS['__test_db_results'] = array();
	}

	expect($html)->toContain("currentTab:       'import'");
	expect($html)->toContain("<div id='npc-import'>");
	expect($html)->toContain("name='chk_11'");
	expect($html)->not->toContain("<div id='npc-content'>");
});
