<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Pins small behaviours of the controllers that the larger tests pass over:
 * the second command of a hostgroup downtime, the shape of the JSON answers,
 * the icon of a service comment and the age of a state.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';

	foreach (array('nagios', 'comments', 'logentries') as $name) {
		npc_test_load(dirname(__DIR__, 2) . '/controllers/' . $name . '.php');
	}
});

beforeEach(function () {
	$GLOBALS['__test_config']     = array();
	$GLOBALS['__test_db_results'] = array();
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
});

/* A named pipe, like the real command file, so that every write is kept. */
function npcc_command_file() {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	posix_mkfifo($file, 0600);
	$reader = fopen($file, 'r+');
	stream_set_blocking($reader, false);
	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);

	return $reader;
}

function npcc_lines($reader) {
	return array_values(array_map(fn ($line) => preg_replace('/^\[\d+\] /', '', $line), array_filter(explode("\n", (string) stream_get_contents($reader)))));
}

function npcc_group_downtime(array $extra) {
	return array_merge(array(
		'command' => 'SCHEDULE_HOSTGROUP_SVC_DOWNTIME', 'hostgroup_name' => 'web', 'start_time' => '100', 'end_time' => '200',
		'fixed' => 'true', 'trigger_id' => '0', 'duration' => '0', 'author' => 'ann', 'comment' => 'x',
	), $extra);
}

it('schedules the downtime of the hosts as well when the form asks for it', function () {
	$file = npcc_command_file();

	expect(json_decode((new NpcNagiosController())->command(npcc_group_downtime(array('hosts' => 'true'))), true))->toBe(array('success' => true));
	expect(npcc_lines($file))->toBe(array(
		'SCHEDULE_HOSTGROUP_SVC_DOWNTIME;web;100;200;1;0;0;ann;x',
		'SCHEDULE_HOSTGROUP_HOST_DOWNTIME;web;100;200;1;0;0;ann;x',
	));
});

it('schedules the downtime of the services only without the hosts option', function (array $extra) {
	$file = npcc_command_file();

	(new NpcNagiosController())->command(npcc_group_downtime($extra));

	expect(npcc_lines($file))->toBe(array('SCHEDULE_HOSTGROUP_SVC_DOWNTIME;web;100;200;1;0;0;ann;x'));
})->with(array(
	'no option'   => array(array()),
	'false'       => array(array('hosts' => 'false')),
	'other value' => array(array('hosts' => '1')),
));

it('does not add a second command to other commands that carry the hosts option', function () {
	$file = npcc_command_file();

	(new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS', 'hosts' => 'true'));

	expect(npcc_lines($file))->toBe(array('ENABLE_NOTIFICATIONS'));
});

it('treats a command that is not a string as no command', function (array $params) {
	$file = npcc_command_file();

	$out = json_decode((new NpcNagiosController())->command($params), true);

	expect($out['success'])->toBeFalse();
	expect(npcc_lines($file))->toBe(array());
})->with(array(
	'a list'  => array(array('command' => array('ENABLE_NOTIFICATIONS'))),
	'absent'  => array(array()),
));

it('gives a state that never changed no duration and clamps the future to zero', function () {
	$controller = new Controller();

	expect($controller->stateDuration('2026-01-01 00:00:00', strtotime('2026-01-01 00:01:00')))->toBe(60);
	expect($controller->stateDuration('0000-00-00 00:00:00', 1000))->toBeNull();
	expect($controller->stateDuration('', 1000))->toBeNull();
	expect($controller->stateDuration('not a time', 1000))->toBeNull();
	expect($controller->stateDuration('2026-01-01 00:01:00', strtotime('2026-01-01 00:00:00')))->toBe(0);
	expect($controller->stateDuration(null, 1000))->toBeNull();
});

it('treats the epoch itself as an unknown time of change', function () {
	$old = date_default_timezone_get();
	date_default_timezone_set('UTC');

	try {
		expect((new Controller())->stateDuration('1970-01-01 00:00:00', 1000))->toBeNull();
	} finally {
		date_default_timezone_set($old);
	}
});

it('draws no duration for a state change that is not text and reports no deprecation', function () {
	set_error_handler(function ($no, $text) {
		throw new ErrorException($text, 0, $no);
	});

	try {
		expect((new Controller())->stateDuration(null, 1000))->toBeNull();
	} finally {
		restore_error_handler();
	}
});

it('adds the icon of the host to the service comments that came without one', function () {
	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_services'] = array('icon_image' => 'srv.png', 'icon_image_alt' => 'Server');

	$comments = new class extends NpcCommentsController {
		function comments($id = null, $where = '') {
			return array(
				array('object_id' => 21, 'comment_data' => 'plain'),
				array('object_id' => 22, 'comment_data' => 'with', 'host_icon_image' => 'own.png', 'host_icon_image_alt' => 'Own'),
				array('object_id' => 23, 'comment_data' => 'third'),
			);
		}
	};

	$out = json_decode($comments->getServiceComments(), true)['response']['value'];

	expect($out['items'])->toBe(array(
		array('object_id' => 21, 'comment_data' => 'plain', 'host_icon_image' => 'srv.png', 'host_icon_image_alt' => 'Server'),
		array('object_id' => 22, 'comment_data' => 'with', 'host_icon_image' => 'own.png', 'host_icon_image_alt' => 'Own'),
		array('object_id' => 23, 'comment_data' => 'third', 'host_icon_image' => 'srv.png', 'host_icon_image_alt' => 'Server'),
	));
	expect($out['version'])->toBe(1);
});

it('gives an empty icon to a service comment whose host has none', function () {
	$GLOBALS['__test_db_results']['db_fetch_row_prepared']['FROM npc_services'] = array();

	$comments = new class extends NpcCommentsController {
		function comments($id = null, $where = '') {
			return array(array('object_id' => 21, 'comment_data' => 'plain'));
		}
	};

	expect(json_decode($comments->getServiceComments(), true)['response']['value']['items'][0])->toBe(
		array('object_id' => 21, 'comment_data' => 'plain', 'host_icon_image' => '', 'host_icon_image_alt' => '')
	);
});

it('answers the log as version 1 JSON', function () {
	$log = new class extends NpcLogentriesController {
		function logEntries() {
			$this->numRecords = 9;

			return array(array('logentry_data' => 'x'));
		}
	};

	expect(json_decode($log->getLogs(), true))->toBe(array('response' => array('value' => array(
		'items' => array(array('logentry_data' => 'x')), 'total_count' => 9, 'version' => 1,
	))));
});

it('adds the device with the poller flag -1 at the end', function () {
	if (!function_exists('api_device_save')) {
		function api_device_save(...$args) {
			$GLOBALS['__test_device_saves'][] = $args;

			return $GLOBALS['__test_device_id'] ?? 12;
		}
	}

	npc_test_load(dirname(__DIR__, 2) . '/controllers/sync.php');
	$GLOBALS['__test_device_saves'] = array();

	(new NpcSyncController())->createDevice('web1', '192.0.2.10', 7);

	expect(end($GLOBALS['__test_device_saves'][0]))->toBe(-1);
});
