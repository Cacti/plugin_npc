<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for NagiosCmd::setCommand(): every command NPC knows is built
 * from valid arguments, and refused with a missing or invalid one.
 */

/* Loaded here, not in beforeAll, because the datasets list its commands. */
npc_test_stub_cacti_includes();
npc_test_load(dirname(__DIR__, 2) . '/nagioscmd.php');

/** A valid value of a parameter type. */
function npc_cmd_valid_value($param, $type) {
	if ($type === 'boolean') {
		return '1';
	}

	if ($type === 'integer') {
		return $param === 'end_time' ? '1767229200' : ($param === 'start_time' ? '1767225600' : '3600');
	}

	return $param === 'comment' ? 'Disk; replaced' : 'web-' . $param;
}

/** Valid arguments of a command. */
function npc_cmd_valid_args($definition) {
	$args = array();

	foreach ($definition as $param => $attrib) {
		$args[$param] = npc_cmd_valid_value($param, $attrib['type']);
	}

	return $args;
}

/** Every command, or every command that takes arguments, as a Pest dataset. */
function npc_cmd_dataset($with_arguments = false) {
	$data = array();

	foreach ((new NagiosCmd())->getCommands() as $cmd => $definition) {
		if (is_array($definition) && (!$with_arguments || count($definition))) {
			$data[$cmd] = array($cmd);
		}
	}

	return $data;
}

it('builds every command from valid arguments, in definition order', function (string $cmd) {
	$nagios     = new NagiosCmd();
	$definition = $nagios->getCommands($cmd);
	$args       = npc_cmd_valid_args($definition);

	expect($nagios->setCommand($cmd, array_reverse($args, true)))->toBeTrue();

	// a ticked Sticky box goes out as Nagios Core's sticky acknowledgement type
	if (isset($args['sticky']) && $args['sticky'] === '1') {
		$args['sticky'] = '2';
	}

	// Nagios Core reads the comment to the end of the line only for these
	if (isset($args['comment']) && !preg_match('/^(ADD_(HOST|SVC)_COMMENT|ACKNOWLEDGE_(HOST|SVC)_PROBLEM)$/', $cmd)) {
		$args['comment'] = 'Disk  replaced';
	}

	$expected = $cmd . (count($args) ? ';' . implode(';', array_values($args)) : '');

	expect($nagios->getCommand())->toMatch('/^\[\d+\] ' . preg_quote($expected, '/') . '\n$/');
})->with(npc_cmd_dataset());

it('refuses every command without each required argument', function (string $cmd) {
	$definition = (new NagiosCmd())->getCommands($cmd);

	foreach ($definition as $param => $attrib) {
		$nagios = new NagiosCmd();
		$args   = npc_cmd_valid_args($definition);

		unset($args[$param]);

		expect($nagios->setCommand($cmd, $args))->toBeFalse();
		expect($nagios->message)->toBe('Missing required parameter: ' . $param);

		$args[$param] = '';

		expect($nagios->setCommand($cmd, $args))->toBeFalse();
	}
})->with(npc_cmd_dataset(true));

it('refuses every command with an invalid value of each argument', function (string $cmd) {
	$definition = (new NagiosCmd())->getCommands($cmd);
	$invalid    = array(
		'boolean' => array('2', 'true', ' 1', array('1')),
		'integer' => array('-1', '1.5', '12abc', '99999999999', "5\n"),
		'string'  => array("web1\n[1] DISABLE_NOTIFICATIONS", "a\rb", "a\0b", "a\tb", array('web1'), str_repeat('a', 1025)),
	);

	foreach ($definition as $param => $attrib) {
		foreach ($invalid[$attrib['type']] as $value) {
			$nagios       = new NagiosCmd();
			$args         = npc_cmd_valid_args($definition);
			$args[$param] = $value;

			expect($nagios->setCommand($cmd, $args))->toBeFalse("$cmd accepted $param = " . json_encode($value));
			expect($nagios->getCommand())->toBeEmpty();
		}
	}
})->with(npc_cmd_dataset(true));

it('allows a semicolon only in free text at the end of the command', function () {
	$nagios = new NagiosCmd();
	$args   = array('host_name' => 'web1;DISABLE_NOTIFICATIONS', 'persistent' => '1', 'author' => 'ann', 'comment' => 'ok');

	expect($nagios->setCommand('ADD_HOST_COMMENT', $args))->toBeFalse();
	expect($nagios->message)->toBe('host_name must not contain a semicolon, which separates the fields of a Nagios command.');

	/* performance data of a passive check separates its thresholds with semicolons */
	expect($nagios->setCommand('PROCESS_SERVICE_CHECK_RESULT', array('host_name' => 'web1', 'service_description' => 'Load', 'return_code' => '0', 'plugin_output' => 'OK | load1=0.5;1;2')))->toBeTrue();
	expect($nagios->getCommand())->toEndWith(" PROCESS_SERVICE_CHECK_RESULT;web1;Load;0;OK | load1=0.5;1;2\n");
});

it('keeps a semicolon in a comment only where Nagios Core reads the whole line', function (string $cmd, string $comment) {
	$nagios          = new NagiosCmd();
	$args            = npc_cmd_valid_args($nagios->getCommands($cmd));
	$args['comment'] = 'Patch; ticket 123';

	expect($nagios->setCommand($cmd, $args))->toBeTrue();
	expect($nagios->getCommand())->toEndWith(';web-author;' . $comment . "\n");
})->with(array(
	'host comment'             => array('ADD_HOST_COMMENT', 'Patch; ticket 123'),
	'service comment'          => array('ADD_SVC_COMMENT', 'Patch; ticket 123'),
	'host acknowledgement'     => array('ACKNOWLEDGE_HOST_PROBLEM', 'Patch; ticket 123'),
	'service acknowledgement'  => array('ACKNOWLEDGE_SVC_PROBLEM', 'Patch; ticket 123'),
	'host downtime'            => array('SCHEDULE_HOST_DOWNTIME', 'Patch  ticket 123'),
	'service downtime'         => array('SCHEDULE_SVC_DOWNTIME', 'Patch  ticket 123'),
	'hostgroup downtime'       => array('SCHEDULE_HOSTGROUP_SVC_DOWNTIME', 'Patch  ticket 123'),
	'custom host notification' => array('SEND_CUSTOM_HOST_NOTIFICATION', 'Patch  ticket 123'),
));

it('accepts the integers and booleans the controller passes', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('ACKNOWLEDGE_HOST_PROBLEM', array('host_name' => 'web1', 'sticky' => 1, 'notify' => 0, 'persistent' => 1, 'author' => 'ann', 'comment' => 'Looking')))->toBeTrue();
	expect($nagios->getCommand())->toMatch('/ ACKNOWLEDGE_HOST_PROBLEM;web1;2;0;1;ann;Looking\n$/');
});

it('sends a sticky acknowledgement as type 2, which Nagios Core treats as sticky', function (string $cmd, array $target, string $fields) {
	$nagios = new NagiosCmd();
	$args   = $target + array('notify' => '1', 'persistent' => '0', 'author' => 'ann', 'comment' => 'Looking');

	expect($nagios->setCommand($cmd, $args + array('sticky' => '1')))->toBeTrue();
	expect($nagios->getCommand())->toMatch('/ ' . $cmd . ';' . $fields . ';2;1;0;ann;Looking\n$/');

	/* not sticky stays 0, a normal acknowledgement */
	expect($nagios->setCommand($cmd, $args + array('sticky' => '0')))->toBeTrue();
	expect($nagios->getCommand())->toMatch('/ ' . $cmd . ';' . $fields . ';0;1;0;ann;Looking\n$/');

	/* the box is still a 0 or 1: a raw 2 is refused */
	expect($nagios->setCommand($cmd, $args + array('sticky' => '2')))->toBeFalse();
	expect($nagios->message)->toBe('sticky must be equal to 1 or 0');
})->with(array(
	'host'    => array('ACKNOWLEDGE_HOST_PROBLEM', array('host_name' => 'web1'), 'web1'),
	'service' => array('ACKNOWLEDGE_SVC_PROBLEM', array('host_name' => 'web1', 'service_description' => 'Disk'), 'web1;Disk'),
));

it('refuses a downtime that ends before it starts or is flexible without a duration', function (array $override, string $message) {
	$nagios = new NagiosCmd();
	$args   = array_merge(array(
		'host_name' => 'web1', 'start_time' => '1767225600', 'end_time' => '1767229200', 'fixed' => '1',
		'trigger_id' => '0', 'duration' => '3600', 'author' => 'ann', 'comment' => 'Patching',
	), $override);

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', $args))->toBeFalse();
	expect($nagios->message)->toBe($message);
})->with(array(
	'end before start'          => array(array('end_time' => '1767225000'), 'The end time must be after the start time.'),
	'end at start'              => array(array('end_time' => '1767225600'), 'The end time must be after the start time.'),
	'flexible without duration' => array(array('fixed' => '0', 'duration' => '0'), 'A flexible downtime needs a duration.'),
));

it('accepts a flexible downtime with a duration', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_SVC_DOWNTIME', array(
		'host_name' => 'web1', 'service_description' => 'Load', 'start_time' => '1767225600', 'end_time' => '1767232800',
		'fixed' => '0', 'trigger_id' => '0', 'duration' => '1800', 'author' => 'ann', 'comment' => 'Patching',
	)))->toBeTrue();
});

it('refuses a command name that is not a string or not known', function ($cmd) {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand($cmd, array()))->toBeFalse();
	expect($nagios->message)->toEndWith('is not a valid command.');
})->with(array('unknown' => array('NO_SUCH_COMMAND'), 'file of commands' => array('PROCESS_FILE'), 'array' => array(array('ENABLE_NOTIFICATIONS')), 'empty' => array('')));
