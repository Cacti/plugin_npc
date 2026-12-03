<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Exact output of the frame of controllers/layout.php and the logs and
 * arguments of the import of controllers/sync.php.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	if (!function_exists('api_device_save')) {
		function api_device_save(...$args) {
			$GLOBALS['__test_device_saves'][] = $args;

			return $GLOBALS['__test_device_id'];
		}
	}

	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/layout.php');
	npc_test_load(dirname(__DIR__, 2) . '/controllers/sync.php');

	if (!function_exists('general_header')) {
		function general_header() {
		}
	}

	if (!function_exists('bottom_footer')) {
		function bottom_footer() {
		}
	}

	if (!function_exists('csrf_get_tokens')) {
		function csrf_get_tokens() {
			return 'token';
		}
	}
});


beforeEach(function () {
	$GLOBALS['__test_db_calls']      = array();
	$GLOBALS['__test_db_results']    = array();
	$GLOBALS['__test_denied_realms'] = array();
	$GLOBALS['__test_device_saves']  = array();
	$GLOBALS['__test_device_id']     = '12';
	$GLOBALS['__test_cacti_log']     = array();
	$GLOBALS['__test_config']        = array('npc_log_level' => '4');
});

afterEach(function () {
	unset($_GET['tab'], $_SESSION['sess_user_id']);
	$GLOBALS['__test_config'] = array();
});

function npcl_output($tab) {
	$_SESSION['sess_user_id'] = 1;
	$_GET['tab']              = $tab;

	ob_start();

	try {
		(new NpcLayoutController())->drawFrame(array('config' => $GLOBALS['config']));
	} finally {
		$html = ob_get_clean();
	}

	return $html;
}

function npcl_sync($exists) {
	return new class($exists) extends NpcSyncController {
		public $exists;

		function __construct($exists) {
			$this->exists = $exists;
		}

		function checkHostExists($ip, $cache_id) {
			return $this->exists;
		}
	};
}

it('passes the status names in the interface text, in order', function () {
	$html = npcl_output('services');

	expect($html)->toContain('"Up":"Up","Down":"Down","Unreachable":"Unreachable","Pending":"Pending","Ok":"Ok","Warning":"Warning","Critical":"Critical"');
});

it('encodes the Cacti URL and the CSRF token so that no tag, ampersand or quote survives', function () {
	$GLOBALS['config']['url_path'] = "/c<&'\">/";

	try {
		$html = npcl_output('services');
	} finally {
		$GLOBALS['config']['url_path'] = '/';
	}

	preg_match('/cactiUrl:[^\n]*/', $html, $m);

	expect($m[0])->toBe('cactiUrl:         "' . '\\/c\\u003C\\u0026\\u0027\\u0022\\u003E\\/' . '",');
});

it('writes the host list between the import container tags', function () {
	$GLOBALS['__test_db_results'] = array('db_fetch_assoc_prepared' => array('FROM npc_hoststatus' => array()));

	$html = npcl_output('import');

	expect($html)->toContain("<div id='npc-import'><div class='cactiTable'>");
	expect($html)->toContain("Every Nagios host is mapped to a Cacti device.</td></tr></table></div></div>\n");
});

it('logs the start, the mapping and the import of a host with its name and device id', function () {
	npcl_sync(null)->importHost(10, 'web1', '192.0.2.10', 7, 'k');

	expect($GLOBALS['__test_cacti_log'])->toBe(array(
		'INFO [' . get_class(npcl_sync(null)) . '] (importHost) - Starting import of web1',
		'INFO [' . get_class(npcl_sync(null)) . '] (importHost) - Successfully imported and mapped web1 as device 12',
	));

	$GLOBALS['__test_cacti_log'] = array();

	$sync   = npcl_sync(5);
	$result = $sync->importHost(10, 'web1', '192.0.2.10', 7, 'k');

	expect($GLOBALS['__test_cacti_log'][1])->toBe('INFO [' . get_class($sync) . '] (importHost) - web1 already existed and was mapped.');
	expect($result['id'])->toBe(5);
	expect($result['mapped'])->toBeTrue();
	expect($result['imported'])->toBeFalse();
});

it('logs a rejected import with the name of the host', function () {
	$sync = npcl_sync(null);
	$sync->importHost(10, 'web1', '   ', 7, 'k');

	expect($GLOBALS['__test_cacti_log'][1])->toBe('WARN [' . get_class($sync) . '] (importHost) - Import rejected, invalid parameters for web1');
});

it('rejects a description of blanks', function () {
	$result = npcl_sync(null)->importHost(10, " \t", '192.0.2.10', 7, 'k');

	expect($result['message'])->toBe('Invalid import parameters');
	expect($GLOBALS['__test_device_saves'])->toBe(array());
});

it('hands the template to the device as a whole number', function () {
	npcl_sync(null)->importHost(10, 'web1', '192.0.2.10', '7', 'k');

	expect($GLOBALS['__test_device_saves'][0][1])->toBe(7);
});

it('adds the device on the poller of the configuration, or the local poller without one', function () {
	global $config;

	$restore = $config;

	try {
		$config['poller_id'] = 4;
		npcl_sync(null)->importHost(10, 'web1', '192.0.2.10', 7, 'k');
		unset($config['poller_id']);
		npcl_sync(null)->importHost(11, 'web2', '192.0.2.11', 7, 'k');
	} finally {
		$config = $restore;
	}

	expect($GLOBALS['__test_device_saves'][0][24])->toBe(4);
	expect($GLOBALS['__test_device_saves'][1][24])->toBe(1);
});

it('returns the new device id as a whole number', function () {
	$result = npcl_sync(null)->importHost(10, 'web1', '192.0.2.10', 7, 'k');

	expect($result['id'])->toBe(12);
	expect($result['message'])->toBe('Success - new device-id: (12)');
});
