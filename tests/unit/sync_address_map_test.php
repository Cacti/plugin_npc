<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the address handling of controllers/sync.php: how a host
 * name or an address is turned into canonical addresses, and how the map from
 * Cacti devices to addresses is built, stored and read.
 *
 * DNS is replaced by closures, so every case is deterministic and no test
 * sends a query.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	npc_test_load(dirname(__DIR__, 2) . '/controllers/sync.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_results'] = array();
});

/**
 * A sync controller whose lookups answer from the given tables.
 *
 * @param array $dns    name => list of A / AAAA records
 * @param array $legacy name => address answered by the system lookup
 */
function npc_address_controller(array $dns = array(), array $legacy = array()) {
	$controller = new NpcSyncController();

	$GLOBALS['npc_address_lookups'] = array('dns' => 0, 'name' => 0);

	$controller->dnsLookup = function ($name) use ($dns) {
		$GLOBALS['npc_address_lookups']['dns']++;

		/* dns_get_record() gives an empty list for a name that does not exist. */
		return $dns[$name] ?? array();
	};
	$controller->nameLookup = function ($name) use ($legacy) {
		$GLOBALS['npc_address_lookups']['name']++;

		return $legacy[$name] ?? $name;
	};

	return $controller;
}

/**
 * Run checkHostExists() against a temporary base_path and return the result
 * together with that path, so each test can inspect the JSON cache directory.
 */
function npc_address_cache_run($controller, $ip, $cache_id, $prepare = null, $host_name = '') {
	$base = sys_get_temp_dir() . '/npc-address-' . uniqid();
	mkdir($base . '/cache', 0777, true);

	if ($prepare !== null) {
		$prepare(npc_test_cache_file($base));
	}

	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$found = $controller->checkHostExists($ip, $cache_id, $host_name);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	return array($found, $base);
}

/** Records of one name, as dns_get_record() returns them. */
function npc_address_records(array $addresses) {
	return array_map(function ($address) {
		return strpos($address, ':') === false ? array('type' => 'A', 'ip' => $address) : array('type' => 'AAAA', 'ipv6' => $address);
	}, $addresses);
}

it('writes an address in one canonical form', function (?string $input, ?string $expected) {
	expect(npc_address_controller()->normalizeAddress($input))->toBe($expected);
})->with(array(
	'IPv4'                         => array('192.0.2.10', '192.0.2.10'),
	'IPv4 with spaces around it'   => array('  192.0.2.10 ', '192.0.2.10'),
	'IPv6 compressed'              => array('2001:db8::1', '2001:db8::1'),
	'IPv6 upper case'              => array('2001:DB8::1', '2001:db8::1'),
	'IPv6 expanded'                => array('2001:0db8:0000:0000:0000:0000:0000:0001', '2001:db8::1'),
	'IPv6 partly expanded'         => array('2001:db8:0:0:0:0:0:1', '2001:db8::1'),
	'IPv6 in brackets'             => array('[2001:DB8::1]', '2001:db8::1'),
	'IPv6 with a scope id'         => array('fe80::1%eth0', 'fe80::1%eth0'),
	'IPv6 loopback'                => array('0:0:0:0:0:0:0:1', '::1'),
	'IPv6 unspecified'             => array('0000:0000:0000:0000:0000:0000:0000:0000', '::'),
	'IPv4 mapped IPv6'             => array('::FFFF:192.0.2.10', '192.0.2.10'),
	'IPv4 mapped IPv6 in hex'      => array('::ffff:c000:20a', '192.0.2.10'),
	'host name'                    => array('web1.example', null),
	'empty string'                 => array('', null),
	'null'                         => array(null, null),
	'octet out of range'           => array('256.1.1.1', null),
	'IPv4 with a leading zero'     => array('192.000.002.010', null),
	'IPv6 with a bad digit'        => array('2001:db8::g', null),
	'IPv6 with too many groups'    => array('1:2:3:4:5:6:7:8:9', null),
	'brackets around a name'       => array('[web1.example]', null),
	'only brackets'                => array('[]', null),
));

it('returns an address as it is without a lookup', function (string $input, string $expected) {
	$controller = npc_address_controller();

	expect($controller->resolveAddresses($input))->toBe(array($expected));
	expect($GLOBALS['npc_address_lookups'])->toBe(array('dns' => 0, 'name' => 0));
})->with(array(
	'IPv4'            => array('192.0.2.10', '192.0.2.10'),
	'IPv6'            => array('2001:DB8::1', '2001:db8::1'),
	'bracketed IPv6'  => array('[2001:db8:0:0:0:0:0:1]', '2001:db8::1'),
));

it('returns every address of a name, IPv4 and IPv6, once', function () {
	$controller = npc_address_controller(array('web1.example' => npc_address_records(array('192.0.2.10', '2001:DB8::10', '192.0.2.11', '2001:db8:0:0:0:0:0:10', '2001:db8::11'))));

	expect($controller->resolveAddresses('web1.example'))->toBe(array('192.0.2.10', '2001:db8::10', '192.0.2.11', '2001:db8::11'));
	expect($GLOBALS['npc_address_lookups'])->toBe(array('dns' => 1, 'name' => 0));
});

it('resolves a name that only has one kind of record', function (array $records, array $expected) {
	$controller = npc_address_controller(array('web1.example' => npc_address_records($records)));

	expect($controller->resolveAddresses('web1.example'))->toBe($expected);
})->with(array(
	'IPv4 only' => array(array('192.0.2.10'), array('192.0.2.10')),
	'IPv6 only' => array(array('2001:db8::10'), array('2001:db8::10')),
));

it('ignores records that carry no usable address', function () {
	$controller = npc_address_controller(array('web1.example' => array(array('type' => 'A'), array('type' => 'AAAA', 'ipv6' => 'not an address'), array('type' => 'A', 'ip' => '192.0.2.10'))));

	expect($controller->resolveAddresses('web1.example'))->toBe(array('192.0.2.10'));
});

it('falls back to the system lookup when DNS gives no records', function (array $dns) {
	$controller = npc_address_controller($dns, array('old.example' => '192.0.2.50'));

	expect($controller->resolveAddresses('old.example'))->toBe(array('192.0.2.50'));
	expect($GLOBALS['npc_address_lookups']['name'])->toBe(1);
})->with(array(
	'the query failed'    => array(array()),
	'no records returned' => array(array('old.example' => array())),
));

it('returns nothing for a name that does not resolve', function (string $name) {
	$controller = npc_address_controller();

	expect($controller->resolveAddresses($name))->toBe(array());
})->with(array('gone.example', '', '   '));

it('does not send a query for an empty name', function () {
	$controller = npc_address_controller();

	$controller->resolveAddresses('');

	expect($GLOBALS['npc_address_lookups'])->toBe(array('dns' => 0, 'name' => 0));
});

it('passes the record types to the DNS lookup', function () {
	$seen       = array();
	$controller = new NpcSyncController();

	$controller->dnsLookup = function ($name, $type) use (&$seen) {
		$seen = array($name, $type);

		return array();
	};

	expect($controller->dnsRecords('web1.example'))->toBe(array());
	expect($seen)->toBe(array('web1.example', DNS_A | DNS_AAAA));
});

it('uses the system lookup that earlier versions used', function () {
	$controller             = new NpcSyncController();
	$controller->nameLookup = function ($name) {
		return 'looked-up:' . $name;
	};

	expect($controller->legacyLookup('web1.example'))->toBe('looked-up:web1.example');
});

/** Cacti devices as getHostnames() returns them. */
function npc_address_devices() {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(
		array('id' => '1', 'hostname' => 'web1.example'),
		array('id' => '2', 'hostname' => 'v6only.example'),
		array('id' => '3', 'hostname' => '198.51.100.7'),
		array('id' => '4', 'hostname' => '[2001:DB8:0:0:0:0:0:99]'),
		array('id' => '5', 'hostname' => 'gone.example'),
		array('id' => '6', 'hostname' => 'old.example'),
	);

	return array(
		'web1.example'   => npc_address_records(array('192.0.2.10', '2001:db8::10')),
		'v6only.example' => npc_address_records(array('2001:db8::20')),
	);
}

it('finds the Cacti device that owns an address', function (string $ip, ?string $expected) {
	$controller = npc_address_controller(npc_address_devices(), array('old.example' => '192.0.2.60'));

	list($found) = npc_address_cache_run($controller, $ip, 'k1');

	expect($found)->toBe($expected);
})->with(array(
	'IPv4 of a device with both kinds'      => array('192.0.2.10', '1'),
	'IPv6 compressed'                       => array('2001:db8::10', '1'),
	'IPv6 mixed case'                       => array('2001:DB8::10', '1'),
	'IPv6 expanded'                         => array('2001:0db8:0000:0000:0000:0000:0000:0010', '1'),
	'IPv6 in brackets'                      => array('[2001:db8::10]', '1'),
	'IPv6 of a device with only IPv6'       => array('2001:db8:0:0:0:0:0:20', '2'),
	'IPv4 literal stored as host name'      => array('198.51.100.7', '3'),
	'IPv6 literal in brackets stored'       => array('2001:db8::99', '4'),
	'device found by the system lookup'     => array('192.0.2.60', '6'),
	'a host name that resolves to a device' => array('web1.example', '1'),
	'an address no device has'              => array('192.0.2.99', null),
	'an IPv6 address no device has'         => array('2001:db8::dead', null),
	'a name that does not resolve'          => array('nobody.example', null),
	'an empty address'                      => array('', null),
));

it('rejects a shared address instead of selecting the last device', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => '1', 'hostname' => 'a.example'), array('id' => '2', 'hostname' => 'b.example'));

	$controller = npc_address_controller(array('a.example' => npc_address_records(array('192.0.2.10')), 'b.example' => npc_address_records(array('192.0.2.10'))));

	list($found) = npc_address_cache_run($controller, '192.0.2.10', 'k1');

	expect($found)->toBeFalse();
});

it('stores every address of each device in the address cache', function () {
	$controller = npc_address_controller(npc_address_devices());

	list($found, $base) = npc_address_cache_run($controller, '192.0.2.10', 'k1');

	$cache = npc_test_cache_read(npc_test_cache_file($base));

	expect($found)->toBe('1');
	expect($cache['key'])->toBe('k1');
	expect($cache['hosts']['192.0.2.10'])->toBe('1');
	expect($cache['hosts']['2001:db8::10'])->toBe('1');
	expect($cache['hosts']['2001:db8::20'])->toBe('2');
	expect($cache['hosts']['2001:db8::99'])->toBe('4');
	expect(array_keys($cache['hosts']))->not->toContain('gone.example');
});

it('reads a current map without asking Cacti or DNS again', function () {
	$controller = npc_address_controller(npc_address_devices());

	$base = sys_get_temp_dir() . '/npc-address-' . uniqid();
	mkdir($base . '/cache', 0777, true);

	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$controller->checkHostExists('192.0.2.10', 'k1');
		$GLOBALS['__test_db_results'] = array();
		$before                       = $GLOBALS['npc_address_lookups'];

		expect($controller->checkHostExists('2001:DB8::20', 'k1'))->toBe('2');
		expect($GLOBALS['npc_address_lookups'])->toBe($before);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}
});

it('rebuilds the map when the cached key differs', function () {
	$controller = npc_address_controller(npc_address_devices());

	list($found, $base) = npc_address_cache_run($controller, '2001:db8::20', 'k1', function ($file) {
		npc_test_cache_write($file, json_encode(array('version' => 2, 'key' => 'old', 'hosts' => array('192.0.2.10' => '1'))));
	});

	$cache = npc_test_cache_read(npc_test_cache_file($base));

	expect($found)->toBe('2');
	expect($cache['key'])->toBe('k1');
});

it('keeps identical link-local addresses on separate interfaces distinct', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = [
		['id' => '101', 'hostname' => 'fe80::1%eth0'],
		['id' => '202', 'hostname' => 'fe80::1%eth1']
	];
	[$found] = npc_address_cache_run(npc_address_controller(), 'fe80::1%eth0', 'scope');
	expect($found)->toBe('101');
});

it('refuses ambiguous shared addresses and conflicting multihomed matches', function ($devices, $records) {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = $devices;
	[$found] = npc_address_cache_run(npc_address_controller(['target.example' => npc_address_records($records)]), 'target.example', 'ambiguous');
	expect($found)->toBeFalse();
})->with([
	'shared address' => [[['id' => '1', 'hostname' => '192.0.2.1'], ['id' => '2', 'hostname' => '192.0.2.1']], ['192.0.2.1']],
	'different matches' => [[['id' => '1', 'hostname' => '192.0.2.1'], ['id' => '2', 'hostname' => '192.0.2.2']], ['192.0.2.1', '192.0.2.2']]
]);

it('rebuilds a pre-scope cache even when its import key matches', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = [['id' => '1', 'hostname' => 'fe80::1%eth0']];
	[$found] = npc_address_cache_run(npc_address_controller(), 'fe80::1%eth0', 'same', function ($file) {
		npc_test_cache_write($file, json_encode(['key' => 'same', 'hosts' => ['fe80::1' => '2']]));
	});
	expect($found)->toBe('1');
});

/** A controller whose name server does not answer, as dns_get_record() reports it. */
function npc_address_outage_controller(array $legacy = array()) {
	$controller = npc_address_controller(array(), $legacy);

	$controller->dnsLookup = fn () => false;

	return $controller;
}

it('finds a device by its host name while names can not be looked up', function (string $name) {
	npc_address_devices();

	[$found, $base] = npc_address_cache_run(npc_address_outage_controller(), $name, 'k1');

	expect($found)->toBe('1');
	expect(npc_test_cache_read(npc_test_cache_file($base))['names']['web1.example'])->toBe('1');
})->with(array('the same name' => array('web1.example'), 'another case' => array('WEB1.Example'), 'a final dot' => array(' web1.example. ')));

it('refuses a host name that two devices have while names can not be looked up', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => '1', 'hostname' => 'a.example'), array('id' => '2', 'hostname' => 'A.example'));

	[$found] = npc_address_cache_run(npc_address_outage_controller(), 'a.example', 'k1');

	expect($found)->toBeFalse();
});

it('still finds a device by its address while names can not be looked up', function () {
	npc_address_devices();

	[$found] = npc_address_cache_run(npc_address_outage_controller(), '198.51.100.7', 'k1');

	expect($found)->toBe('3');
});

it('does not take a host for absent while names can not be looked up', function (string $address, int $expected) {
	npc_address_devices();

	[$found] = npc_address_cache_run(npc_address_outage_controller(), $address, 'k1');

	expect($found)->toBe($expected);
})->with(array('an address' => array('192.0.2.10', 0), 'another name' => array('new.example', -1)));

it('leaves out a Nagios host whose own name can not be looked up', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => '3', 'hostname' => '198.51.100.7'));

	[$found] = npc_address_cache_run(npc_address_outage_controller(), 'new.example', 'k1');

	expect($found)->toBe(NpcSyncController::NAME_FAILED);
});

/** Devices of which web1.example gets no answer from the name server. */
function npc_address_partial_controller() {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(
		array('id' => '1', 'hostname' => 'web1.example', 'description' => 'Shop-Server'),
		array('id' => '2', 'hostname' => 'db1.example', 'description' => 'Database'),
	);

	$controller = npc_address_controller();

	$controller->dnsLookup = fn ($name) => $name === 'web1.example' ? false : ($name === 'db1.example' ? npc_address_records(array('192.0.2.30')) : array());

	return $controller;
}

/** Search with that controller after an import in which web1.example got no answer. */
function npc_address_partial_run($controller, $address, $host_name) {
	$last = NpcSyncController::ADDRESS_CACHE_GUARD . json_encode(array('version' => 2, 'key' => 'k0', 'hosts' => array(), 'late' => array('web1.example')));

	return npc_address_cache_run($controller, $address, 'k1', fn ($file) => file_put_contents($file, $last), $host_name);
}

it('takes an outage for an outage when only the hosts file answers', function (string $local) {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(
		array('id' => '1', 'hostname' => $local, 'description' => 'This server'),
		array('id' => '2', 'hostname' => 'web1.example', 'description' => 'Web'),
	);

	[$found] = npc_address_cache_run(npc_address_outage_controller(array($local => '127.0.0.1')), '192.0.2.10', 'k1');

	expect($found)->toBe(NpcSyncController::LOOKUP_FAILED);
})->with(array('localhost', 'cacti.example'));

it('does not take an answer for localhost for a working name server', function (string $local) {
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(
		array('id' => '1', 'hostname' => $local, 'description' => 'This server'),
		array('id' => '2', 'hostname' => 'web1.example', 'description' => 'Web'),
	);

	/* A resolver on the server itself answers this name without a name server. */
	$controller            = npc_address_controller();
	$controller->dnsLookup = fn ($name) => stripos($name, 'localhost') !== false ? npc_address_records(array('127.0.0.1')) : false;

	[$found] = npc_address_cache_run($controller, '192.0.2.10', 'k1');

	expect($found)->toBe(NpcSyncController::LOOKUP_FAILED);
})->with(array('localhost', 'LocalHost.', 'localhost.localdomain', 'cacti.localhost'));

it('reports an absent host when the devices without an answer have other names', function (string $address, string $host_name) {
	$controller = npc_address_partial_controller();

	[$found] = npc_address_partial_run($controller, $address, $host_name);

	expect($found)->toBeNull();
	expect($controller->unanswered)->toBe(array(array('web1.example', 'shop-server')));
})->with(array(
	'an address'              => array('192.0.2.99', 'mail1'),
	'a longer name'           => array('192.0.2.99', 'web10'),
	'a name that is answered' => array('mail1.example', 'mail1'),
	'no host name'            => array('192.0.2.99', ''),
));

it('leaves out a host named like a device that got no answer', function (string $address, string $host_name) {
	[$found] = npc_address_partial_run(npc_address_partial_controller(), $address, $host_name);

	expect($found)->toBe(NpcSyncController::LOOKUP_FAILED);
})->with(array(
	'short host name'         => array('192.0.2.10', 'web1'),
	'full host name'          => array('192.0.2.10', 'WEB1.example.'),
	'short address'           => array('web1', 'other'),
	'the device description'  => array('192.0.2.10', 'shop-server.example'),
));

it('still finds a device that was answered during a partial outage', function () {
	[$found] = npc_address_cache_run(npc_address_partial_controller(), '192.0.2.30', 'k1', null, 'web1');

	expect($found)->toBe('2');
});

it('stops asking after a fixed time and leaves out the hosts without a match', function (float $seconds, int $asked, $expected) {
	$devices = array(array('id' => '99', 'hostname' => '192.0.2.77', 'description' => 'By address'));
	foreach (range(1, 6) as $id) {
		$devices[] = array('id' => (string) $id, 'hostname' => "h$id.example", 'description' => "h$id");
	}
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = $devices;

	$now                   = 1000.0;
	$controller            = npc_address_controller();
	$controller->clock     = function () use (&$now) { return $now; };
	$controller->dnsLookup = function ($name) use (&$now, $seconds) {
		if (strpos($name, 'npc-') === 0) {
			return array();
		}

		$GLOBALS['npc_address_lookups']['dns']++;
		$now += $seconds;

		return $name === 'h1.example' ? npc_address_records(array('192.0.2.1')) : ($seconds >= 1 ? false : array());
	};

	[$found] = npc_address_cache_run($controller, '192.0.2.99', 'k1');

	expect($found)->toBe($expected);
	expect($GLOBALS['npc_address_lookups']['dns'])->toBe($asked);

	[$known] = npc_address_cache_run($controller, '192.0.2.77', 'k2');

	expect($known)->toBe('99');
})->with(array(
	'slow answers' => array(20.0, 2, 0),
	'no answers'   => array(5.0, 6, 0),
	'at the limit' => array(7.5, 4, 0),
	'fast answers' => array(0.9, 6, null),
));

/**
 * One import after another with the same cache file. Each name costs its
 * seconds; a name with null instead of addresses gets no answer. A question
 * for a made-up name below another one is not in the list of names asked.
 *
 * @param array         $names   name => array(seconds, addresses or null)
 * @param array         $import  list of array(address, host name) to search in one import
 * @param float         $now     the time the import starts at
 * @param callable|null $outage  tells for a time whether the name server is off
 *
 * @return array  the results, the names asked, the controller, the seconds it took
 */
function npc_address_import(string $base, array $names, array $import, float $now = 1000.0, $outage = null) {
	$asked                 = array();
	$start                 = $now;
	$controller            = npc_address_controller();
	$controller->clock     = function () use (&$now) { return $now; };
	$controller->dnsLookup = function ($name) use (&$now, &$asked, $names, $outage) {
		$known = strpos($name, 'npc-') !== 0;

		if ($known) {
			$asked[] = $name;
		}

		if ($outage !== null && $outage($now)) {
			$now += 20.0;

			return false;
		}

		$now += $names[$name][0] ?? 0;

		if (!isset($names[$name])) {
			return array();
		}

		return $names[$name][1] === null ? false : npc_address_records($names[$name][1]);
	};

	$restore                        = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;
	$key                            = uniqid('k', true);

	try {
		$found = array_map(fn ($host) => $controller->checkHostExists($host[0], $key, $host[1]), $import);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	return array($found, $asked, $controller, $now - $start);
}

/** An empty cache directory and one device for each name. */
function npc_address_site(array $names) {
	$base = sys_get_temp_dir() . '/npc-address-' . uniqid();
	mkdir($base . '/cache', 0777, true);

	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array_map(fn ($name, $id) => array('id' => (string) ($id + 1), 'hostname' => $name, 'description' => ''), $names, array_keys($names));

	return $base;
}

it('imports new hosts with a later import when device names never get an answer', function (array $names, int $imports) {
	$base   = npc_address_site(array_keys($names));
	$web    = (string) (array_search('web1.example', array_keys($names)) + 1);
	$import = array(array('192.0.2.99', 'new'), array('192.0.2.1', 'web'), array('192.0.2.98', 'dead1'));

	foreach (range(1, $imports) as $i) {
		[$found, , $controller, $seconds] = npc_address_import($base, $names, $import);

		expect($found[0])->toBe($i < $imports ? 0 : null);
		expect($found[2])->toBe(0);
		expect($seconds)->toBeLessThan(60.0);
	}

	expect($found[1])->toBe($web);
	expect($controller->namesLeft)->toBe(array());
	expect($controller->unanswered)->toHaveCount(count($names) - 1);
})->with(function () {
	$web = array('web1.example' => array(0.01, array('192.0.2.1')));

	foreach (array(1 => array(2, 2), 2 => array(2, 2), 3 => array(3, 3), 4 => array(4, 4)) as $count => $imports) {
		$dead = array();
		foreach (range(1, $count) as $i) {
			$dead["dead$i.example"] = array(20.0, null);
		}

		yield "$count, after the others" => array($web + $dead, $imports[0]);
		yield "$count, before the others" => array($dead + $web, $imports[1]);
	}
});

it('asks for the names of the Nagios hosts when the device names left no time for them', function () {
	$names  = array('web1.example' => array(0.01, array('192.0.2.1')), 'dead1.example' => array(20.0, null), 'dead2.example' => array(20.0, null));
	$base   = npc_address_site(array_keys($names));
	$import = array(array('new.example', 'new'));

	npc_address_import($base, $names, $import);
	expect(npc_address_import($base, $names, $import)[0])->toBe(array(NpcSyncController::NAME_SKIPPED));

	[$found, $asked] = npc_address_import($base, $names, $import);
	expect($found)->toBe(array(null));
	expect($asked)->toBe(array('new.example'));
});

it('tells a name without an answer from a name that was not looked up', function () {
	$names = array('a.example' => array(20.0, null), 'b.example' => array(20.0, null), 'web1.example' => array(0.01, array('192.0.2.1')));
	$base  = npc_address_site(array('web1.example'));

	[$found, $asked] = npc_address_import($base, $names, array(array('a.example', 'a'), array('b.example', 'b'), array('c.example', 'c'), array('192.0.2.1', 'd'), array('192.0.2.99', 'e')));

	expect($found)->toBe(array(NpcSyncController::NAME_FAILED, NpcSyncController::NAME_FAILED, NpcSyncController::NAME_SKIPPED, '1', null));
	expect($asked)->toBe(array('web1.example', 'a.example', 'b.example'));
});

/** Dead and healthy devices; a host with a healthy address and another name. */
function npc_address_outage_site(array $order) {
	$names = array('old1.example' => array(20.0, null), 'old2.example' => array(20.0, null), 'web1.example' => array(0.01, array('192.0.2.10')),
		'web2.example' => array(0.01, array('192.0.2.11')), 'web3.example' => array(0.01, array('192.0.2.12')));

	$names = array_merge(array_flip($order), $names);

	return array(npc_address_site($order), $names, array_map(fn ($i) => array("192.0.2.1$i", "shop$i"), range(0, 2)));
}

$npc_orders = array(
	'dead names first'   => array(array('old1.example', 'old2.example', 'web1.example', 'web2.example', 'web3.example')),
	'dead names last'    => array(array('web1.example', 'web2.example', 'web3.example', 'old1.example', 'old2.example')),
	'dead names between' => array(array('web1.example', 'old1.example', 'web2.example', 'old2.example', 'web3.example')),
);

/** Imports until every device is found; no import may take one for absent. */
function npc_address_expect_no_duplicate(array $site, array $outages) {
	[$base, $names, $import] = $site;

	foreach (array_pad($outages, count($outages) + 5, null) as $i => $outage) {
		[$found] = npc_address_import($base, $names, $import, 1000.0 + 100 * $i, $outage);

		expect($found)->not->toContain(null);
	}

	expect($found)->each->toBeString();
	expect(npc_address_import($base, $names, array(array('192.0.2.99', 'new')), 1000.0 + 100 * ($i + 1))[0])->toBe(array(null));
}

it('adds no second device after an outage', function (array $order) {
	npc_address_expect_no_duplicate(npc_address_outage_site($order), array(fn () => true));
	npc_address_expect_no_duplicate(npc_address_outage_site($order), array(fn () => true, fn () => true, fn () => true));
})->with($npc_orders);

it('adds no second device when an outage follows on dead names', function (array $order) {
	npc_address_expect_no_duplicate(npc_address_outage_site($order), array(null, fn () => true));
	npc_address_expect_no_duplicate(npc_address_outage_site($order), array(null, null, null, fn () => true));
})->with($npc_orders);

it('adds no second device when the name server fails during an import', function (array $order) {
	foreach (array(0.005, 0.015, 0.025, 19.0, 20.0, 20.015) as $from) {
		foreach (array(0.0, 10.0, 25.0, 1000.0) as $length) {
			npc_address_expect_no_duplicate(npc_address_outage_site($order), array(fn ($now) => $now >= 1000.0 + $from && $now <= 1000.0 + $from + $length));
		}
	}
})->with($npc_orders);

it('adds no second device when the name server fails in two imports', function (array $order) {
	foreach (array(0.005, 0.015, 0.025, 20.015) as $from) {
		npc_address_expect_no_duplicate(npc_address_outage_site($order), array(fn () => true, fn ($now) => $now >= 1100.0 + $from));
		npc_address_expect_no_duplicate(npc_address_outage_site($order), array(fn ($now) => $now >= 1000.0 + $from, fn ($now) => $now >= 1100.0 + $from));
	}
})->with($npc_orders);

it('counts the time of the question whether the name server still answers', function () {
	[$base, $names, $import] = npc_address_outage_site(array('web1.example', 'old1.example', 'old2.example'));

	npc_address_import($base, $names, $import);
	[$found, $asked, $controller, $seconds] = npc_address_import($base, $names, $import, 5000.0, fn ($now) => $now > 5020.0);

	expect($found[1])->toBe(NpcSyncController::LOOKUP_FAILED);
	expect($asked)->toBe(array('web1.example', 'old1.example'));
	expect($controller->namesLeft)->toBe(array('old1.example', 'old2.example'));
	expect($seconds)->toBeLessThan(41.0);
});

it('limits the whole time and goes on with the names that are left', function () {
	$names = array();
	foreach (range(1, 80) as $i) {
		$names["h$i.example"] = array(0.9, array("192.0.2.$i"));
	}

	$base   = npc_address_site(array_keys($names));
	$import = array(array('203.0.113.1', 'new'), array('192.0.2.80', 'last'));

	[$found, $asked, $controller] = npc_address_import($base, $names, $import);
	expect($found)->toBe(array(0, 0));
	expect(count($asked))->toBe(34);
	expect($controller->namesLeft)->toHaveCount(46);

	[$found, $asked, $controller] = npc_address_import($base, $names, $import, 1200.0);
	expect($found)->toBe(array(0, 0));
	expect($asked[0])->toBe('h35.example');
	expect($controller->namesLeft)->toHaveCount(12);

	[$found, , $controller] = npc_address_import($base, $names, $import, 1400.0);
	expect($found)->toBe(array(null, '80'));
	expect($controller->namesLeft)->toBe(array());

	/* An import that finished in time keeps no answers. */
	[, $asked] = npc_address_import($base, $names, $import, 1600.0);
	expect(count($asked))->toBe(34);
});

it('asks again for results of more than an hour ago', function () {
	$names = array('web1.example' => array(0.01, array('192.0.2.1')), 'web2.example' => array(0.01, array('192.0.2.2')),
		'dead1.example' => array(20.0, null), 'dead2.example' => array(20.0, null), 'web3.example' => array(0.01, array('192.0.2.3')));
	$base  = npc_address_site(array_keys($names));
	$new   = array(array('192.0.2.99', 'new'));

	npc_address_import($base, $names, $new);
	$cache = file_get_contents(npc_test_cache_file($base));

	[, $asked] = npc_address_import($base, $names, $new, 2000.0);
	expect($asked)->toBe(array('web3.example', 'dead1.example', 'dead2.example'));

	/* The names without an answer come last then. */
	file_put_contents(npc_test_cache_file($base), $cache);
	[, $asked] = npc_address_import($base, $names, $new, 4700.0);
	expect($asked)->toBe(array('web1.example', 'web2.example', 'web3.example', 'dead1.example', 'dead2.example'));
});

it('asks for a name that two devices have only once', function () {
	$base = npc_address_site(array('web1.example', 'WEB1.example.'));

	[$found, $asked] = npc_address_import($base, array('web1.example' => array(0.01, array('192.0.2.1'))), array(array('192.0.2.1', 'x')));

	expect($found)->toBe(array(false));
	expect($asked)->toBe(array('web1.example'));
});

it('compares the domains when a device got no answer', function (string $description, string $address, string $host_name, $expected) {
	$controller = npc_address_partial_controller();
	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'][0]['description'] = $description;

	[$found] = npc_address_partial_run($controller, $address, $host_name);

	expect($found)->toBe($expected);
})->with(array(
	'another domain'                      => array('Shop', '192.0.2.99', 'web1.other', null),
	'another domain, short description'   => array('web1', '192.0.2.99', 'web1.other', null),
	'another domain in the address'       => array('web1', 'web1.other', 'web1', null),
	'a longer domain'                     => array('Shop', '192.0.2.99', 'web1.example.org', 0),
	'the description has another domain'  => array('web1.other', '192.0.2.99', 'web1.other', 0),
	'no description and no host name'     => array('', '192.0.2.99', '', null),
));

it('keeps the names without an answer in the address cache', function () {
	[, $base] = npc_address_partial_run(npc_address_partial_controller(), '192.0.2.99', '');
	$cache    = file_get_contents(npc_test_cache_file($base));

	$GLOBALS['__test_db_results'] = array();
	$controller                   = npc_address_controller();
	[$found]                      = npc_address_cache_run($controller, '192.0.2.10', 'k1', fn ($file) => file_put_contents($file, $cache), 'web1');

	expect($found)->toBe(NpcSyncController::LOOKUP_FAILED);
	expect($controller->unanswered)->toBe(array(array('web1.example', 'shop-server')));
});

it('keeps the failed lookup in the address cache', function () {
	npc_address_devices();
	$controller = npc_address_outage_controller();

	[, $base] = npc_address_cache_run($controller, '192.0.2.10', 'k1');
	$cache    = file_get_contents(npc_test_cache_file($base));

	$GLOBALS['__test_db_results'] = array();
	[$found]                      = npc_address_cache_run($controller, '192.0.2.10', 'k1', fn ($file) => file_put_contents($file, $cache));

	expect($found)->toBe(NpcSyncController::LOOKUP_FAILED);
});

it('leaves out new hosts in two imports when only localhost gets an answer', function (string $local) {
	$names = array($local => array(0.0, array('127.0.0.1')), 'web1.example' => array(5.0, null));
	$base  = npc_address_site(array_keys($names));

	foreach (range(1, 2) as $i) {
		[$found, , $controller] = npc_address_import($base, $names, array(array('192.0.2.10', 'shop')));

		expect($found)->toBe(array(NpcSyncController::LOOKUP_FAILED));
		expect($controller->namesLeft)->toBe(array('web1.example'));
	}
})->with(array('localhost', 'localhost.localdomain', 'cacti.localhost'));

it('leaves out new hosts in two imports when no device name got an answer yet', function () {
	$names = array('web1.example' => array(5.0, null), 'web2.example' => array(5.0, null));
	$base  = npc_address_site(array_keys($names));

	foreach (range(1, 2) as $i) {
		[$found, , $controller] = npc_address_import($base, $names, array(array('192.0.2.10', 'shop')));

		expect($found)->toBe(array(NpcSyncController::LOOKUP_FAILED));
		expect($controller->unanswered)->toBe(array());
	}
});

it('says once that the address cache can not be written', function (string $kind) {
	$base = npc_address_site(array('web1.example'));

	if ($kind === 'no directory') {
		rmdir($base . '/cache');
	} else {
		mkdir(npc_test_cache_file($base));
	}

	$GLOBALS['__test_cacti_log'] = array();

	[$found, $asked, $controller] = npc_address_import($base, array('web1.example' => array(5.0, null)), array(array('192.0.2.10', 'shop'), array('192.0.2.11', 'mail')));

	expect($found)->toBe(array(0, 0));
	expect($asked)->toBe(array('web1.example'));
	expect($controller->cacheUnwritable)->toBeTrue();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain($base . '/cache')->toContain('No new host is imported while a device name gets no answer');
})->with(array('no directory', 'a directory in place of the file'));

it('builds a new address map when the same object gets another import key', function () {
	$controller = npc_address_controller();

	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => '3', 'hostname' => '192.0.2.7'));
	expect(npc_address_cache_run($controller, '192.0.2.7', 'k1')[0])->toBe('3');

	$GLOBALS['__test_db_results']['db_fetch_assoc']['FROM host'] = array(array('id' => '4', 'hostname' => '192.0.2.7'));
	expect(npc_address_cache_run($controller, '192.0.2.7', 'k2')[0])->toBe('4');
});
