<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end coverage of the command line scripts Cacti data input methods
 * run to read Nagios perfdata. Each test runs the real script in a PHP
 * subprocess against the sandbox described in tests/e2e/support/harness.php.
 */

require_once __DIR__ . '/support/harness.php';

$npc_perfdata_rows = array(
	'db_fetch_cell_prepared'  => array('MAX(servicecheck_id)' => 5),
	'db_fetch_assoc_prepared' => array('FROM npc_servicechecks' => array(
		array('perfdata' => 'load1=0.52;1;2 load5=U;1;2 load15=0.4 iso.1.3=7'),
	)),
);

it('prints the numeric perfdata values of a service', function (string $script, array $args) use ($npc_perfdata_rows) {
	$run = npc_e2e_run(array('script' => $script, 'args' => $args, 'rows' => $npc_perfdata_rows));

	expect($run['stderr'])->toBe('');
	expect($run['stdout'])->toBe("load1:0.52 load15:0.4 output:7 \n");
})->with(array(
	'perfdata.php' => array('perfdata.php', array('--type=service', '--id=5')),
	'cli.php'      => array('cli.php', array('--perfdata', '--type=service', '--id=5')),
));

it('prints an empty line when no check has been stored', function (string $script, array $args) {
	$run = npc_e2e_run(array('script' => $script, 'args' => $args));

	expect($run['stderr'])->toBe('');
	expect($run['stdout'])->toBe("\n");
})->with(array(
	'perfdata.php' => array('perfdata.php', array('--type=service', '--id=5')),
	'cli.php'      => array('cli.php', array('--perfdata', '--type=host', '--id=5')),
));

it('reads the newest host check for a host', function () {
	$run = npc_e2e_run(array(
		'script' => 'perfdata.php',
		'args'   => array('--type=host', '--id=12'),
		'rows'   => array('db_fetch_assoc_prepared' => array('FROM npc_hostchecks' => array(array('perfdata' => 'rta=0.5ms;100;200;0 pl=0%')))),
	));

	expect($run['stderr'])->toBe('');
	expect($run['stdout'])->toBe("rta:0.5 pl:0 \n");
});

it('reads the newest check of a host given by name', function (string $script, array $args) {
	$run = npc_e2e_run(array(
		'script' => $script,
		'args'   => array_merge($args, array('--type=host', '--host=web1')),
		'rows'   => array('db_fetch_assoc_prepared' => array('o.name1 = ?' => array(array('perfdata' => 'rta=0.5ms;100;200;0')))),
	));

	expect($run['stderr'])->toBe('');
	expect($run['stdout'])->toBe("rta:0.5 \n");
	expect(npc_e2e_calls($run, 'db_fetch_assoc_prepared')[0]['params'])->toBe(array('web1'));
})->with(array(
	'perfdata.php' => array('perfdata.php', array()),
	'cli.php'      => array('cli.php', array('--perfdata')),
));

it('refuses the performance history of a host with a message', function (array $args) {
	$run = npc_e2e_run(array('script' => 'cli.php', 'args' => array_merge(array('--perf-history', '--host=web1'), $args)));

	expect($run['stderr'])->toBe("ERROR: --perf-history works for services only. Give --host=<host name> and --service=<service description>.\n");
	expect($run['stdout'])->toBe('');
	expect($run['calls'])->toBe(array());
})->with(array(
	'host type'         => array(array('--type=host')),
	'no service'        => array(array()),
	'host with service' => array(array('--type=host', '--service=Load')),
));

it('prints the performance history of a service', function () {
	$run = npc_e2e_run(array(
		'script' => 'cli.php',
		'args'   => array('--perf-history', '--host=web1', '--service=Load', '--begin=2026-01-01'),
		'rows'   => array('db_fetch_assoc_prepared' => array('FROM npc_servicechecks' => array(array('end_time' => '2026-01-01 00:05:00', 'perfdata' => 'load1=0.5')))),
	));

	expect($run['stderr'])->toBe('');
	expect($run['stdout'])->toBe("2026-01-01 00:05:00 load1=0.5\n");
});
