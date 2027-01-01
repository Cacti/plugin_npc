<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Test helper: the setup the tests of controllers/import.php share, so the
 * two files that cover it start from the same Cacti stubs and Nagios hosts.
 * Only function definitions.
 */

if (!function_exists('npc_import_test_boot')) {
	/**
	 * Load the Import controller with the Cacti stubs it needs.
	 */
	function npc_import_test_boot() {
		npc_test_stub_cacti_includes();
		require_once dirname(__DIR__, 3) . '/setup.php';
		require_once dirname(__DIR__, 3) . '/controllers/controller.php';
		npc_test_load(dirname(__DIR__, 3) . '/controllers/import.php');

		require_once __DIR__ . '/cacti-stubs.php';
	}

	/**
	 * Reset the recorded calls and answer the queries of the Import tab.
	 */
	function npc_import_test_reset() {
		$GLOBALS['__test_page_markers'] = true;
		$GLOBALS['__test_db_calls']      = array();
		$GLOBALS['__test_db_fetch_log']  = array();
		$GLOBALS['__test_denied_realms'] = array();
		$GLOBALS['__test_messages']      = array();
		$GLOBALS['__test_device_saves']  = array();
		$GLOBALS['__test_device_id']     = 40;
		$GLOBALS['__test_config']        = array('default_template' => '2');

		$GLOBALS['__test_db_results'] = array(
			'db_fetch_assoc_prepared' => array(
				'FROM npc_hoststatus' => array(
					array('host_object_id' => 12, 'host_name' => 'web1', 'address' => '192.0.2.11', 'alias' => 'Web <one>'),
					array('host_object_id' => 11, 'host_name' => 'db1', 'address' => '192.0.2.21', 'alias' => 'Database'),
					array('host_object_id' => 13, 'host_name' => 'v6host', 'address' => '2001:db8::10', 'alias' => ''),
					array('host_object_id' => 14, 'host_name' => 'twin', 'address' => '192.0.2.99', 'alias' => ''),
					array('host_object_id' => 15, 'host_name' => 'mapped', 'address' => '192.0.2.50', 'alias' => ''),
				),
				'WHERE npc_host_object_id > ?' => array(array('npc_host_object_id' => 15)),
				'FROM host_template'           => array(array('id' => 2, 'name' => 'Generic <SNMP>'), array('id' => 3, 'name' => 'Linux')),
				'SELECT id, description'       => array(array('id' => 5, 'description' => 'core <v6>')),
			),
			'db_fetch_assoc' => array(
				'SELECT id, hostname'          => array(
					array('id' => 5, 'hostname' => '2001:DB8:0::10'),
					array('id' => 6, 'hostname' => '192.0.2.99'),
					array('id' => 7, 'hostname' => '192.0.2.99'),
				),
			),
			'db_fetch_cell_prepared' => array(
				'SELECT id FROM host_template'   => 3,
				'SELECT name FROM host_template' => 'Linux',
			),
		);
	}

	/**
	 * Undo what npc_import_test_reset() set for the page markers and request.
	 */
	function npc_import_test_clean() {
		unset($GLOBALS['__test_page_markers']);
		$_REQUEST = array();
		$GLOBALS['__test_config'] = array();
		unset($_SESSION['npc_import']);
	}

	/**
	 * Let a save start as after a confirmation page that planned a new device for these hosts.
	 */
	function npc_import_test_planned($ids, $page = '0123456789abcdef') {
		$_SESSION['npc_import'] = array($page => array_fill_keys($ids, null));
	}
}
