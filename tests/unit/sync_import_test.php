<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the Nagios host import in controllers/sync.php.
 *
 * The import adds devices through Cacti's api_device_save(). The stand-in
 * below records its arguments and answers with the id the test sets.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	npc_test_load(dirname(__DIR__, 2) . '/controllers/sync.php');

	require_once __DIR__ . '/support/cacti-stubs.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__test_db_results'] = array();
	$GLOBALS['__test_db_fetch_log'] = array();
	$GLOBALS['__test_denied_realms'] = array();
	$GLOBALS['__test_device_saves']  = array();
	$GLOBALS['__test_device_id']     = 12;
});

/**
 * Parameters of one import request.
 */
function npc_sync_params(array $override = array()) {
	return array_merge(array(
		'config'         => $GLOBALS['config'],
		'description'    => 'web1',
		'host_object_id' => 10,
		'ip'             => '192.0.2.10',
		'cache_id'       => 'k',
		'template_id'    => 7,
	), $override);
}

function npc_sync_unmapped_controller() {
	return new class extends NpcSyncController {
		function checkHostExists($ip, $cache_id, $host_name = '') {
			return null;
		}
	};
}

it('reports an already mapped host without running the import', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['WHERE npc_host_object_id'] = array(array('id' => 3));

	$out = (new NpcSyncController())->import(npc_sync_params(array('template_id' => 1)));

	expect($out)->toBe('web1|0|0|The host already exists and is mapped');
});

it('maps a host whose address already exists in Cacti', function () {
	$sync = new class extends NpcSyncController {
		function checkHostExists($ip, $cache_id, $host_name = '') {
			return 5;
		}
	};

	$out = $sync->import(npc_sync_params(array('template_id' => 1)));

	expect($out)->toBe('web1|0|1|The host already existed in Cacti with device ID: 5');

	$update = end($GLOBALS['__test_db_calls']);
	expect($update['sql'])->toContain('UPDATE host');
	expect($update['params'])->toBe(array(10, 5));
});

it('imports a new host and maps the returned device id', function () {
	$out = npc_sync_unmapped_controller()->import(npc_sync_params());

	expect($out)->toBe('web1|1|1|Success - new device-id: (12)');
	expect($GLOBALS['__test_device_saves'])->toHaveCount(1);

	$update = end($GLOBALS['__test_db_calls']);
	expect($update['params'])->toBe(array(10, 12));
});

/**
 * Run checkHostExists() against a temporary base_path and return the result
 * together with that path, so each test can inspect the cache directory.
 */
function npc_sync_cache_run($ip, $cache_id, $prepare = null) {
	$base = sys_get_temp_dir() . '/npc-cache-' . uniqid();
	mkdir($base . '/cache', 0777, true);

	if ($prepare !== null) {
		$prepare(npc_test_cache_file($base));
	}

	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$found = (new NpcSyncController())->checkHostExists($ip, $cache_id);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	return array($found, $base);
}

it('builds the address cache from Cacti devices behind a line that ends a PHP request', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => 4, 'hostname' => '127.0.0.1'));

	list($found, $base) = npc_sync_cache_run('127.0.0.1', 'k1');
	$file               = npc_test_cache_file($base);

	expect($found)->toBe(4);
	expect(npc_test_cache_read($file))->toBe(array('version' => 2, 'key' => 'k1', 'hosts' => array('127.0.0.1' => 4), 'names' => array(), 'lookup_failed' => false, 'unanswered' => array(), 'late' => array(), 'left' => array(), 'answers' => array()));
	expect(substr(sprintf('%o', fileperms($file)), -4))->toBe('0600');
	expect(glob($base . '/cache/*'))->toBe(array($file));
	expect(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file)))->toBeNull();
});

it('removes the JSON address cache of earlier versions', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => 4, 'hostname' => '127.0.0.1'));

	$base = sys_get_temp_dir() . '/npc-cache-' . uniqid();
	mkdir($base . '/cache', 0777, true);
	file_put_contents($base . '/cache/npc_address_cache.json', json_encode(array('version' => 2, 'key' => 'k1', 'hosts' => array('127.0.0.1' => 9))));

	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$found = (new NpcSyncController())->checkHostExists('127.0.0.1', 'k1');
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	expect($found)->toBe(4);
	expect(glob($base . '/cache/*'))->toBe(array(npc_test_cache_file($base)));
});

it('answers from a current cache without reading the device list', function () {
	list($found) = npc_sync_cache_run('10.0.0.1', 'k1', function ($file) {
		npc_test_cache_write($file, json_encode(array('version' => 2, 'key' => 'k1', 'hosts' => array('10.0.0.1' => 7))));
	});

	expect($found)->toBe(7);
	expect($GLOBALS['__test_db_fetch_log'])->toBe(array());
});

it('rebuilds the cache when the key differs or the file is damaged', function (string $content) {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => 4, 'hostname' => '127.0.0.1'));
	$GLOBALS['__test_db_fetch_log']                              = array();

	list($found) = npc_sync_cache_run('127.0.0.1', 'k2', function ($file) use ($content) {
		file_put_contents($file, $content);
	});

	expect($found)->toBe(4);
	expect($GLOBALS['__test_db_fetch_log'])->not->toBe(array());
})->with(array(
	'stale key'       => array("<?php exit; ?>\n" . '{"version":2,"key":"k1","hosts":{"127.0.0.1":9}}'),
	'invalid JSON'    => array("<?php exit; ?>\nnot json"),
	'wrong shape'     => array("<?php exit; ?>\n" . '{"key":"k2"}'),
	'no guard line'   => array('{"version":2,"key":"k2","hosts":{"127.0.0.1":9}}'),
));

it('does not execute a PHP cache file left in the system temp directory', function () {
	$legacy = '/tmp/npc_address_cache.php';

	if (file_exists($legacy)) {
		$this->markTestSkipped($legacy . ' already exists');
	}

	file_put_contents($legacy, "<?php\n\$GLOBALS['npc_legacy_cache_ran'] = true;\n\$cacheKey = 'k1';\n\$hosts = array('10.0.0.1' => '9');\n");
	unset($GLOBALS['npc_legacy_cache_ran']);

	try {
		list($found) = npc_sync_cache_run('10.0.0.1', 'k1');
	} finally {
		unlink($legacy);
	}

	expect($found)->toBeNull();
	expect(isset($GLOBALS['npc_legacy_cache_ran']))->toBeFalse();
});

it('still answers when the cache directory is missing', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => 4, 'hostname' => '127.0.0.1'));

	$base                           = sys_get_temp_dir() . '/npc-nocache-' . uniqid();
	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$found = (new NpcSyncController())->checkHostExists('127.0.0.1', 'k1');
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	expect($found)->toBe(4);
	expect(file_exists($base))->toBeFalse();
});

it('removes its temporary file when the cache cannot be moved into place', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => 4, 'hostname' => '127.0.0.1'));

	list($found, $base) = npc_sync_cache_run('127.0.0.1', 'k1', function ($file) {
		mkdir($file);
	});

	expect($found)->toBe(4);
	expect(glob($base . '/cache/*'))->toBe(array(npc_test_cache_file($base)));
});

it('creates the device with the host values unchanged and the Cacti defaults', function () {
	$GLOBALS['__test_config'] = array('snmp_community' => 'public', 'snmp_version' => '2', 'default_site' => '3');

	try {
		$out = npc_sync_unmapped_controller()->import(npc_sync_params(array('description' => 'web 1 & echo extra', 'ip' => '2001:db8::10%eth0')));
	} finally {
		$GLOBALS['__test_config'] = array();
	}

	expect($out)->toBe('web 1 & echo extra|1|1|Success - new device-id: (12)');

	$args = $GLOBALS['__test_device_saves'][0];

	expect(array_map(fn ($name) => $args[$name], array('id', 'device_template_id', 'description', 'hostname', 'snmp_community', 'snmp_version')))
		->toBe(array('0', 7, 'web 1 & echo extra', '2001:db8::10%eth0', 'public', '2'));
	expect($args['disabled'])->toBe('');
	expect($args['availability_method'])->toBe(1);
	expect($args['site_id'])->toBe('3');
});

it('rejects an import with a non-numeric template id or an empty address', function (array $override) {
	$out = npc_sync_unmapped_controller()->import(npc_sync_params($override));

	expect($out)->toBe(($override['description'] ?? 'web1') . '|0|0|Invalid import parameters');
	expect($GLOBALS['__test_device_saves'])->toBe(array());
})->with(array(
	'template id with a suffix' => array(array('template_id' => '7; id')),
	'empty address'             => array(array('ip' => '')),
	'empty description'         => array(array('description' => '')),
	'blank address'             => array(array('ip' => '  ')),
));

it('refuses the import to a user without device management rights', function () {
	$GLOBALS['__test_denied_realms'] = array('host.php');

	$out = npc_sync_unmapped_controller()->import(npc_sync_params());

	expect($out)->toBe('web1|0|0|You do not have permission to add devices');
	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_device_saves'])->toBe(array());
});

it('lists the unmapped hosts of the selected hostgroups', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['INNER JOIN npc_hostgroup_members'] = array(
		array('host_object_id' => 10, 'display_name' => 'web1', 'address' => '192.0.2.10'),
	);

	$out = json_decode((new NpcSyncController())->getHosts(array('data' => '{"g1":{"alias":"web","create_graphs":1,"template":2}}')), true);

	expect($out)->toBe(array(
		array('host_object_id' => 10, 'display_name' => 'web1', 'address' => '192.0.2.10', 'create_graphs' => 1, 'template' => 2),
	));
});

it('leaves hosts that are already mapped out of the selection', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['INNER JOIN npc_hostgroup_members'] = array(
		array('host_object_id' => 10, 'display_name' => 'web1', 'address' => '192.0.2.10'),
	);
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared']['WHERE npc_host_object_id'] = array(array('id' => 3));

	$out = (new NpcSyncController())->getHosts(array('data' => '{"g1":{"alias":"web","create_graphs":1,"template":2}}'));

	expect(json_decode($out, true))->toBe(array());
});

it('stores any description as the device description and nothing else', function (string $description) {
	$out = npc_sync_unmapped_controller()->import(npc_sync_params(array('description' => $description)));

	expect($out)->toBe($description . '|1|1|Success - new device-id: (12)');
	expect($GLOBALS['__test_device_saves'][0]['description'])->toBe($description);
	expect($GLOBALS['__test_device_saves'][0]['hostname'])->toBe('192.0.2.10');
})->with(array(
	'single quote'          => array("web1' ; echo extra ; '"),
	'double quote'          => array('web1" ; echo extra ; "'),
	'command substitution'  => array('web1 $(echo extra)'),
	'backticks'             => array('web1 `echo extra`'),
	'redirect and pipe'     => array('web1 > out.txt | cat'),
	'option like text'      => array('--ip=203.0.113.9 --template=1'),
	'ampersands only'       => array('&& &'),
));

it('reports a failed import and maps nothing when Cacti does not add the device', function () {
	$GLOBALS['__test_device_id'] = 0;

	$out = npc_sync_unmapped_controller()->import(npc_sync_params());

	expect($out)->toBe('web1|0|0|A failure occurred during import.');
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('answers an unknown address with null from a current cache', function () {
	list($found) = npc_sync_cache_run('203.0.113.9', 'k1', function ($file) {
		npc_test_cache_write($file, json_encode(array('version' => 2, 'key' => 'k1', 'hosts' => array('10.0.0.1' => 7))));
	});

	expect($found)->toBeNull();
	expect($GLOBALS['__test_db_fetch_log'])->toBe(array());
});

it('reports a selection that is not a JSON object', function (string $data) {
	$out = json_decode((new NpcSyncController())->getHosts(array('data' => $data)), true);

	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toBe('An error occurred in NpcSyncController::getHosts. See error logs for detail.');
})->with(array(
	'plain text'    => array('web servers'),
	'broken JSON'   => array('{"g1":'),
	'a JSON list'   => array('["web servers"]'),
	'empty string'  => array(''),
));

it('does not create or map a device when the address match is ambiguous', function () {
	$controller = new class extends NpcSyncController {
		function checkHostExists($ip, $cache_id, $host_name = '') { return false; }
	};
	$result = $controller->import(npc_sync_params());
	expect($result)->toContain('|0|0|The address matches more than one Cacti device');
	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

it('does not create or map a device when a name lookup failed', function () {
	$controller = new class extends NpcSyncController {
		function checkHostExists($ip, $cache_id, $host_name = '') { return self::LOOKUP_FAILED; }
	};
	$result = $controller->import(npc_sync_params());
	expect($result)->toContain('|0|0|A name lookup failed, so the address cannot be compared with the Cacti devices');
	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

it('passes the Nagios host name to the search for the device', function () {
	$controller = new class extends NpcSyncController {
		var $seen;
		function checkHostExists($ip, $cache_id, $host_name = '') { $this->seen = array($ip, $host_name); return self::LOOKUP_FAILED; }
	};
	$controller->importHost(10, 'web1', '192.0.2.10', 7, 'k');
	expect($controller->seen)->toBe(array('192.0.2.10', 'web1'));
});

it('tells which hosts hold back the others', function (int $match, string $message) {
	$controller = new class extends NpcSyncController {
		var $match;
		function checkHostExists($ip, $cache_id, $host_name = '') { return $this->match; }
	};
	$controller->match = $match;

	expect($controller->import(npc_sync_params()))->toEndWith('|0|0|' . $message);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with(array(
	'no answer'     => array(-1, 'The name of this host got no answer. Leave the host out of the next import if it holds back others'),
	'not looked up' => array(-2, 'The time for lookups was over before the name of this host. Import it again without the hosts whose own names got no answer'),
));
