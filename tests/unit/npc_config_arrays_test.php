<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for npc_config_arrays(): the realms of npc.php and npc1.php
 * are the ones Cacti registers through api_plugin_register_realm().
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_results']    = [];
	$GLOBALS['__test_realms_loaded'] = 0;
});

afterEach(function () {
	unset($_SESSION['sess_user_id'], $GLOBALS['user_auth_realm_filenames']);
});

it('keeps the realm Cacti registers for the NPC pages', function () {
	$_SESSION['sess_user_id']                                                        = 1;
	$GLOBALS['user_auth_realm_filenames']                                            = ['npc.php' => 102, 'npc1.php' => 103];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']['SELECT status']         = '1';
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']['SELECT id FROM plugin'] = '1';

	npc_config_arrays();

	expect($GLOBALS['user_auth_realm_filenames'])->toBe(['npc.php' => 102, 'npc1.php' => 103]);
	expect($GLOBALS['__test_realms_loaded'])->toBe(1);
});

it('leaves the realms alone when the plugin is not enabled', function () {
	$_SESSION['sess_user_id']                                                = 1;
	$GLOBALS['user_auth_realm_filenames']                                    = ['npc.php' => 102];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']['SELECT status'] = '0';

	npc_config_arrays();

	expect($GLOBALS['user_auth_realm_filenames'])->toBe(['npc.php' => 102]);
	expect($GLOBALS['__test_realms_loaded'])->toBe(0);
});
