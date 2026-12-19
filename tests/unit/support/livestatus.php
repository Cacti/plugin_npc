<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Test helper: starts and stops the stand-in Livestatus server of
 * fake-livestatus.php. Only function definitions, so it does nothing if a web
 * server is asked for it.
 */

if (!function_exists('npc_fake_livestatus')) {
	/**
	 * Start the stand-in server and return its address and directory.
	 *
	 * @param string $mode see fake-livestatus.php
	 * @param string $type unix or tcp
	 * @param string|array $body JSON answer for the ok mode, or answers
	 *                          keyed by table with '' for any other table
	 */
	function npc_fake_livestatus($mode, $type = 'tcp', $body = '[]') {
		$dir = sys_get_temp_dir() . '/npc-ls-' . uniqid();
		mkdir($dir, 0700, true);

		foreach (is_array($body) ? $body : array('' => $body) as $table => $answer) {
			file_put_contents($dir . '/body' . ($table === '' ? '' : '-' . $table), is_string($answer) ? $answer : json_encode($answer));
		}

		$listen = $type === 'unix' ? 'unix://' . $dir . '/live' : 'tcp://127.0.0.1:0';

		$process = proc_open(
			array(PHP_BINARY, __DIR__ . '/fake-livestatus.php', $listen, $mode, $dir),
			array(1 => array('file', '/dev/null', 'w'), 2 => array('file', $dir . '/stderr', 'w')),
			$pipes
		);

		$GLOBALS['npc_fake_ls'][] = array('process' => $process);

		for ($try = 0; $try < 100 && !is_file($dir . '/address'); $try++) {
			usleep(20000);
		}

		usleep(20000);

		$address = (string) file_get_contents($dir . '/address');

		return array('address' => $type === 'unix' ? $dir . '/live' : $address, 'dir' => $dir);
	}

	function npc_fake_requests($server) {
		$text = is_file($server['dir'] . '/requests') ? (string) file_get_contents($server['dir'] . '/requests') : '';

		return array_values(array_filter(explode("\x1e", $text), 'strlen'));
	}

	/** Stop every stand-in server the running test started. */
	function npc_fake_livestatus_stop() {
		foreach ($GLOBALS['npc_fake_ls'] ?? array() as $server) {
			proc_terminate($server['process']);
			proc_close($server['process']);
		}

		$GLOBALS['npc_fake_ls'] = array();
	}
}
