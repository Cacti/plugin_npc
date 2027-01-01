<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the command entry point of controllers/nagios.php.
 */

beforeAll(function () {
	npc_test_stub_cacti_includes();
	require_once dirname(__DIR__, 2) . '/controllers/controller.php';
	npc_test_load(dirname(__DIR__, 2) . '/controllers/nagios.php');
});

beforeEach(function () {
	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_denied_realms'] = array();
});

afterEach(function () {
	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_denied_realms'] = array();
});

it('checks the command realm before it looks at the command file', function () {
	$GLOBALS['__test_denied_realms'] = array('npc1.php');
	$GLOBALS['__test_config']        = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => '/nonexistent/nagios.cmd');

	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS')), true);

	expect($out)->toBe(array('success' => false, 'msg' => 'You do not have permission to execute this command.'));
});

it('reports a disabled feature to a user who holds the realm', function () {
	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS')), true);

	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toContain('Remote Commands must be enabled');
});

it('writes a permitted command to the command file', function () {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');

	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);

	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS')), true);

	expect($out)->toBe(array('success' => true));
	expect(file_get_contents($file))->toMatch('/^\\[\\d+\\] ENABLE_NOTIFICATIONS\\n$/');
});

it('reports each missing piece of the command setup', function (array $config, string $message) {
	$GLOBALS['__test_config'] = $config;

	$out = json_decode((new NpcNagiosController())->command(array('command' => 'ENABLE_NOTIFICATIONS')), true);

	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toContain($message);
})->with(array(
	'commands disabled'     => array(array(), 'Remote Commands must be enabled'),
	'no command file path'  => array(array('npc_nagios_commands' => '1'), 'Command File Path must be set'),
	'command file missing'  => array(array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => '/nonexistent/nagios.cmd'), 'does not exist'),
));

it('rejects an unknown command and one with a missing parameter without touching the file', function (array $params, string $message) {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);

	$out = json_decode((new NpcNagiosController())->command($params), true);

	expect($out['success'])->toBeFalse();
	expect($out['msg'])->toContain($message);
	expect(file_get_contents($file))->toBe('');
})->with(array(
	'unknown command'    => array(array('command' => 'FORMAT_DISK'), 'is not a valid command'),
	'missing parameter'  => array(array('command' => 'ADD_HOST_COMMENT', 'host_name' => 'web1'), 'Missing required parameter'),
	'boolean out of range' => array(array('command' => 'ADD_HOST_COMMENT', 'host_name' => 'web1', 'persistent' => '5', 'author' => 'a', 'comment' => 'c'), 'must be equal to 1 or 0'),
));

it('writes a comment unchanged and refuses one with a line break', function () {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);

	$params = array('command' => 'ADD_HOST_COMMENT', 'host_name' => 'web1', 'persistent' => 'true', 'author' => 'ann', 'comment' => 'one; two&nbsp;three');

	expect(json_decode((new NpcNagiosController())->command($params), true))->toBe(array('success' => true));
	expect(preg_replace('/^\[\d+\] /', '', file_get_contents($file)))->toBe("ADD_HOST_COMMENT;web1;1;ann;one; two&nbsp;three\n");

	file_put_contents($file, '');
	$params['comment'] = "one\ntwo";

	expect(json_decode((new NpcNagiosController())->command($params), true))->toBe(array('success' => false, 'msg' => 'comment must not contain a line break or another control character.'));
	expect(file_get_contents($file))->toBe('');
});

/**
 * A command file that disappears after a number of commands, as when Nagios
 * stops between two of them.
 */
class NpcVanishingCommandFile {
	public static array $written = array();
	public static int $accepts   = 0;
	public $context;

	public function url_stat(string $path, int $flags) {
		return array('mode' => 0100666, 'size' => 0);
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		return count(self::$written) < self::$accepts;
	}

	public function stream_write(string $data): int {
		self::$written[] = preg_replace('/^\[\d+\] ([A-Z_]+);.*\n$/', '$1', $data);

		return strlen($data);
	}
}

it('reports a hostgroup downtime whose second command could not be sent', function (int $accepts, array $expected, array $sent) {
	NpcVanishingCommandFile::$written = array();
	NpcVanishingCommandFile::$accepts = $accepts;
	stream_wrapper_register('npcvanish', NpcVanishingCommandFile::class);
	set_error_handler(static fn () => true);

	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => 'npcvanish://nagios.cmd');

	try {
		$out = json_decode((new NpcNagiosController())->command(array(
			'command' => 'SCHEDULE_HOSTGROUP_SVC_DOWNTIME', 'hostgroup_name' => 'web', 'start_time' => '1767225600', 'end_time' => '1767229200',
			'fixed' => '1', 'trigger_id' => '0', 'duration' => '3600', 'author' => 'ann', 'comment' => 'Patching', 'hosts' => 'true',
		)), true);
	} finally {
		restore_error_handler();
		stream_wrapper_unregister('npcvanish');
	}

	expect($out)->toBe($expected);
	expect(NpcVanishingCommandFile::$written)->toBe($sent);
})->with(array(
	'both sent'     => array(2, array('success' => true), array('SCHEDULE_HOSTGROUP_SVC_DOWNTIME', 'SCHEDULE_HOSTGROUP_HOST_DOWNTIME')),
	'second failed' => array(1, array('success' => false, 'msg' => 'The command could not be written to the Nagios command file. The Cacti log has the details.'), array('SCHEDULE_HOSTGROUP_SVC_DOWNTIME')),
));

it('needs the program command realm for a command the screens do not send', function (array $params, bool $sent) {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	$GLOBALS['__test_config']        = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);
	$GLOBALS['__test_denied_realms'] = array('npc2.php');

	$out = json_decode((new NpcNagiosController())->command($params), true);

	if ($sent) {
		expect($out)->toBe(array('success' => true));
		expect(file_get_contents($file))->not->toBe('');
	} else {
		expect($out)->toBe(array('success' => false, 'msg' => 'You do not have permission to execute this command.'));
		expect(file_get_contents($file))->toBe('');
	}
})->with(array(
	'program-wide notifications' => array(array('command' => 'ENABLE_NOTIFICATIONS'), false),
	'program shutdown'           => array(array('command' => 'SHUTDOWN_PROGRAM'), false),
	'passive check result'       => array(array('command' => 'PROCESS_SERVICE_CHECK_RESULT', 'host_name' => 'web1', 'service_description' => 'Load', 'return_code' => '0', 'plugin_output' => 'OK'), false),
	'host notifications'         => array(array('command' => 'ENABLE_HOST_NOTIFICATIONS', 'host_name' => 'web1'), true),
));

it('writes the logged-in user as the author instead of the author in the request', function (string $username) {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']['FROM user_auth'] = $username;
	$_SESSION['sess_user_id'] = 5;

	try {
		(new NpcNagiosController())->command(array('command' => 'ADD_HOST_COMMENT', 'host_name' => 'web1', 'persistent' => 'true', 'author' => 'someone else', 'comment' => 'checked'));
	} finally {
		unset($_SESSION['sess_user_id'], $GLOBALS['__test_db_results']['db_fetch_cell_prepared']['FROM user_auth']);
	}

	/* The persistent checkbox becomes 1; a user named like a checkbox value keeps the name */
	expect(preg_replace('/^\[\d+\] /', '', trim(file_get_contents($file))))->toBe('ADD_HOST_COMMENT;web1;1;' . $username . ';checked');
})->with(array('operator', 'true', 'false'));

it('sends a cleared checkbox as 0', function () {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	$GLOBALS['__test_config'] = array('npc_nagios_commands' => '1', 'npc_nagios_cmd_path' => $file);

	(new NpcNagiosController())->command(array('command' => 'ADD_HOST_COMMENT', 'host_name' => 'web1', 'persistent' => 'false', 'author' => 'ann', 'comment' => 'checked'));

	expect(preg_replace('/^\[\d+\] /', '', trim(file_get_contents($file))))->toBe('ADD_HOST_COMMENT;web1;0;ann;checked');
});

it('logs the path of a command file the web server cannot use and does not show it', function () {
	$file = sys_get_temp_dir() . '/npc-cmd-' . uniqid();
	file_put_contents($file, '');
	chmod($file, 0);
	$GLOBALS['__test_cacti_log'] = array();

	$nagios = new NagiosCmd();

	expect($nagios->setCommandFile($file))->toBeFalse();
	expect($nagios->message)->toBe('The Nagios command file must be readable and writable by the web server user. The Cacti log names the path.');
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain($file);

	chmod($file, 0600);
})->skip(function () {
	return function_exists('posix_getuid') && posix_getuid() === 0;
}, 'permission checks are bypassed for the root user');

it('logs why a command could not be written and shows a generic message', function () {
	$dir = sys_get_temp_dir() . '/npc-cmd-dir-' . uniqid();
	mkdir($dir);
	$GLOBALS['__test_cacti_log'] = array();

	$nagios = new NagiosCmd();
	$nagios->setCommandFile($dir);

	set_error_handler(static fn () => true);

	try {
		$written = $nagios->execute('[1] ENABLE_NOTIFICATIONS');
	} finally {
		restore_error_handler();
		rmdir($dir);
	}

	expect($written)->toBeFalse();
	expect($nagios->message)->toBe('The command could not be written to the Nagios command file. The Cacti log has the details.');
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Failed to open ' . $dir);
});
