<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Test helper: the one stand-in for Cacti's api_device_save(), shared by every
 * test that adds devices, so the result does not depend on which test file
 * runs first.
 *
 * It has the parameters of lib/api_device.php (names, order and defaults), and
 * stores each call under $GLOBALS['__test_device_saves'] as an array keyed by
 * parameter name. It answers with $GLOBALS['__test_device_id'], or 12 when no
 * test has set one.
 */

if (!function_exists('api_device_save')) {
	function api_device_save($id, $device_template_id, $description, $hostname, $snmp_community, $snmp_version,
		$snmp_username, $snmp_password, $snmp_port, $snmp_timeout, $disabled,
		$availability_method, $ping_method, $ping_port, $ping_timeout, $ping_retries,
		$notes, $snmp_auth_protocol, $snmp_priv_passphrase, $snmp_priv_protocol, $snmp_context, $snmp_engine_id,
		$max_oids = 5, $device_threads = 1, $poller_id = 1, $site_id = 1, $external_id = '', $location = '', $bulk_walk_size = -1) {
		$GLOBALS['__test_device_saves'][] = get_defined_vars();

		return $GLOBALS['__test_device_id'] ?? 12;
	}
}

/*
 * Page frame and CSRF helpers. The frame functions print nothing, unless a test
 * sets $GLOBALS['__test_page_markers'] to see where the page was framed.
 */

if (!function_exists('general_header')) {
	function general_header() {
		if (!empty($GLOBALS['__test_page_markers'])) {
			print '[general_header]';
		}
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer() {
		if (!empty($GLOBALS['__test_page_markers'])) {
			print '[bottom_footer]';
		}
	}
}

if (!function_exists('csrf_get_tokens')) {
	function csrf_get_tokens() {
		return 'token';
	}
}
