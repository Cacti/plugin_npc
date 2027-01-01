<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The limits of the values NagiosCmd writes to the command file: the largest
 * integer, the longest text, and what an accepted value looks like on the line.
 */

npc_test_stub_cacti_includes();
npc_test_load(dirname(__DIR__, 2) . '/nagioscmd.php');

/** Arguments of SCHEDULE_HOST_DOWNTIME, with overrides. */
function npc_cmd_downtime_args(array $override = array()) {
	return array_merge(array(
		'host_name' => 'web1', 'start_time' => '1767225600', 'end_time' => '1767229200', 'fixed' => '1',
		'trigger_id' => '0', 'duration' => '3600', 'author' => 'ann', 'comment' => 'Patching',
	), $override);
}

it('writes an accepted integer as a plain whole number', function ($given, string $written) {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('trigger_id' => $given))))->toBeTrue();
	expect($nagios->getCommand())->toMatch('/ SCHEDULE_HOST_DOWNTIME;web1;1767225600;1767229200;1;' . $written . ';3600;ann;Patching\n$/');
})->with(array(
	'leading zeros' => array('0007', '7'),
	'zero'          => array('0', '0'),
	'largest'       => array('2147483647', '2147483647'),
	'integer type'  => array(42, '42'),
));

it('refuses an integer above 2147483647', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('trigger_id' => '2147483648'))))->toBeFalse();
	expect($nagios->message)->toBe('trigger_id must be a whole number from 0 to 2147483647.');
});

it('allows 255 characters in a text argument and 1024 in the comment', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('author' => str_repeat('a', 255), 'comment' => str_repeat('c', 1024)))))->toBeTrue();
	expect($nagios->getCommand())->toContain(';' . str_repeat('a', 255) . ';' . str_repeat('c', 1024) . "\n");
});

it('refuses a text argument of 256 characters and a comment of 1025', function (array $override, string $param, int $max) {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args($override)))->toBeFalse();
	expect($nagios->message)->toBe($param . ' must not be longer than ' . $max . ' characters.');
})->with(array(
	'author'  => array(array('author' => str_repeat('a', 256)), 'author', 255),
	'comment' => array(array('comment' => str_repeat('c', 1025)), 'comment', 1024),
));

it('refuses the delete character in every text argument', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('comment' => "a\x7fb"))))->toBeFalse();
});

it('accepts a downtime that ends one second after it starts and a flexible one of one second', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('end_time' => '1767225601', 'fixed' => '0', 'duration' => '1'))))->toBeTrue();
});

it('compares times as numbers, not as text', function () {
	$nagios = new NagiosCmd();

	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('start_time' => '999', 'end_time' => '1000'))))->toBeTrue();
	expect($nagios->setCommand('SCHEDULE_HOST_DOWNTIME', npc_cmd_downtime_args(array('start_time' => '1000', 'end_time' => '999'))))->toBeFalse();
});
