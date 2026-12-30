<?php
/* $Id: setup.php 213 2009-06-19 12:28:18Z divagater $ */

require_once(__DIR__ . '/includes/database.php');
require_once(__DIR__ . '/includes/livestatus.php');
/*
 +-------------------------------------------------------------------------+
 | Nagios Plugin for Cacti                                                 |
 |                                                                         |
 | Copyright (C) 2007 Billy Gunn (billy@gunn.org)                          |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti and Nagios are the copyright of their respective owners.          |
 +-------------------------------------------------------------------------+
*/

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_npc_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Reports whether the running PHP meets this plugin's minimum, which INFO
 * declares as `php`. Cacti reads no PHP requirement from INFO, so
 * plugin_npc_install() and plugin_npc_check_config() enforce it: Cacti leaves
 * a plugin whose install returns false with its hooks disabled and refuses to
 * enable one whose check_config returns false.
 *
 * @param int|null $version_id A PHP_VERSION_ID to test; null tests the
 *                             running interpreter.
 *
 * @return bool True when the PHP version is supported.
 */
function npc_php_supported(?int $version_id = null): bool {
	return ($version_id ?? PHP_VERSION_ID) >= 80200;
}

/**
 * Builds the message logged when the PHP version is not supported.
 *
 * @param int|null $version_id A PHP_VERSION_ID to describe; null describes
 *                             the running interpreter.
 *
 * @return string The translated message naming the required and the running
 *                version.
 */
function npc_php_unsupported_message(?int $version_id = null): string {
	$version_id ??= PHP_VERSION_ID;

	return __('ERROR: NPC requires PHP %s or later; this server runs PHP %s. Upgrade PHP before installing or enabling the plugin.', '8.2', sprintf('%d.%d.%d', intdiv($version_id, 10000), intdiv($version_id % 10000, 100), $version_id % 100), 'npc');
}

/**
 * Called after install
 *
 * if return true, plugin will be installed but disabled
 * if return false, plugin will be waiting configuration
 *
 * Refuses (false) and logs why when the PHP version is not supported.
 *
 * @param int|null $php_version_id A PHP_VERSION_ID to test instead of the
 *                                 running interpreter's; for tests.
 *
 * @return  bool
 */
function plugin_npc_check_config(?int $php_version_id = null) {
	if (!npc_php_supported($php_version_id)) {
		cacti_log(npc_php_unsupported_message($php_version_id), false, 'NPC');

		return false;
	}

	return true;
}

/**
 * Version information
 */
function plugin_npc_version() {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/npc/INFO', true);

	return $info['info'];
}

/**
 * Installs the plugin: creates its tables and registers its realms and hooks.
 * Refuses before touching anything when the PHP version is not supported.
 *
 * @param int|null $php_version_id A PHP_VERSION_ID to test instead of the
 *                                 running interpreter's; for tests.
 *
 * @return false|null False when PHP is below the plugin minimum.
 */
function plugin_npc_install(?int $php_version_id = null) {
	if (!plugin_npc_check_config($php_version_id)) {
		return false;
	}

	npc_setup_tables();

	api_plugin_register_realm('npc', 'npc.php', 'NPC', 1);
	api_plugin_register_realm('npc', 'npc1.php', 'NPC Global Commands', 1);
	api_plugin_register_realm('npc', 'npc2.php', 'NPC Program Commands', 1);

	// setup all arrays needed for npc
	api_plugin_register_hook('npc', 'config_arrays', 'npc_config_arrays', 'setup.php');

	// Add the npc tab
	api_plugin_register_hook('npc', 'top_header_tabs', 'npc_show_tab', 'setup.php');
	api_plugin_register_hook('npc', 'top_graph_header_tabs', 'npc_show_tab', 'setup.php');

	// Provide navigation texts
	api_plugin_register_hook('npc', 'draw_navigation_text', 'npc_draw_navigation_text', 'setup.php');

	// Add Nagios host mapping select box
	api_plugin_register_hook('npc', 'config_form', 'npc_config_form', 'setup.php');

	// Saves the selection from the host mapping select box
	api_plugin_register_hook('npc', 'api_device_save', 'npc_api_device_save', 'setup.php');

	// Add a npc tab to the settings page
	api_plugin_register_hook('npc', 'config_settings', 'npc_config_settings', 'setup.php');

	// Add header items
	api_plugin_register_hook('npc', 'page_head', 'npc_page_head', 'setup.php');
}

function npc_page_head() {
	global $config;

	?>
	<?php
}

/**
 * Remove the host import address cache of versions before 4.0.
 *
 * It was cache/npc_address_cache.json in the Cacti directory, which a web
 * server can serve without a login. The import now writes
 * cache/npc_address_cache.php, so the old file is removed on upgrade whether
 * or not an import runs again.
 *
 * @return void
 */
function npc_upgrade_remove_legacy_cache() {
	global $config;

	$legacy = $config['base_path'] . '/cache/npc_address_cache.json';

	if ((file_exists($legacy) || is_link($legacy)) && !@unlink($legacy)) {
		cacti_log('WARNING: NPC could not remove the old host import address cache ' . $legacy . '; delete it, a web server may serve it', false, 'NPC');
	}
}

/**
 * Register the command realms on upgrade.
 *
 * Cacti accepts realm registrations only from a function whose name says
 * install, upgrade or setup, which npc_config_settings() does not. The upgrade
 * runs on the page load of whichever user is logged in, so the realms are
 * registered without Cacti's grant to the current user, and a realm that is
 * new is granted to the configured admin user only.
 *
 * @return void
 */
function npc_upgrade_realms() {
	$realms = array(
		'npc1.php' => 'NPC Global Commands',
		'npc2.php' => 'NPC Program Commands',
	);

	foreach ($realms as $file => $display) {
		$existed = db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND file = ?', array('npc', $file));

		api_plugin_register_realm('npc', $file, $display, false);

		if ($existed) {
			continue;
		}

		$realm_id = db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND file = ?', array('npc', $file));
		$admin_id = read_config_option('admin_user');

		if ($realm_id && $admin_id) {
			db_execute_prepared('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', array($admin_id, $realm_id + 100));
		}
	}
}

/**
 * Remove all NPC database changes
 */
function plugin_npc_uninstall() {
	// Drop all npc tables
	db_execute('DROP TABLE IF EXISTS `npc_acknowledgements`');
	db_execute('DROP TABLE IF EXISTS `npc_commands`');
	db_execute('DROP TABLE IF EXISTS `npc_commenthistory`');
	db_execute('DROP TABLE IF EXISTS `npc_comments`');
	db_execute('DROP TABLE IF EXISTS `npc_configfiles`');
	db_execute('DROP TABLE IF EXISTS `npc_configfilevariables`');
	db_execute('DROP TABLE IF EXISTS `npc_conninfo`');
	db_execute('DROP TABLE IF EXISTS `npc_contact_addresses`');
	db_execute('DROP TABLE IF EXISTS `npc_contact_notificationcommands`');
	db_execute('DROP TABLE IF EXISTS `npc_contactgroup_members`');
	db_execute('DROP TABLE IF EXISTS `npc_contactgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_contactnotificationmethods`');
	db_execute('DROP TABLE IF EXISTS `npc_contactnotifications`');
	db_execute('DROP TABLE IF EXISTS `npc_contacts`');
	db_execute('DROP TABLE IF EXISTS `npc_contactstatus`');
	db_execute('DROP TABLE IF EXISTS `npc_customvariables`');
	db_execute('DROP TABLE IF EXISTS `npc_customvariablestatus`');
	db_execute('DROP TABLE IF EXISTS `npc_dbversion`');
	db_execute('DROP TABLE IF EXISTS `npc_downtimehistory`');
	db_execute('DROP TABLE IF EXISTS `npc_eventhandlers`');
	db_execute('DROP TABLE IF EXISTS `npc_externalcommands`');
	db_execute('DROP TABLE IF EXISTS `npc_flappinghistory`');
	db_execute('DROP TABLE IF EXISTS `npc_host_contactgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_host_contacts`');
	db_execute('DROP TABLE IF EXISTS `npc_host_graphs`');
	db_execute('DROP TABLE IF EXISTS `npc_host_parenthosts`');
	db_execute('DROP TABLE IF EXISTS `npc_hostchecks`');
	db_execute('DROP TABLE IF EXISTS `npc_hostdependencies`');
	db_execute('DROP TABLE IF EXISTS `npc_hostescalation_contactgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_hostescalation_contacts`');
	db_execute('DROP TABLE IF EXISTS `npc_hostescalations`');
	db_execute('DROP TABLE IF EXISTS `npc_hostgroup_members`');
	db_execute('DROP TABLE IF EXISTS `npc_hostgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_hosts`');
	db_execute('DROP TABLE IF EXISTS `npc_hoststatus`');
	db_execute('DROP TABLE IF EXISTS `npc_instances`');
	db_execute('DROP TABLE IF EXISTS `npc_logentries`');
	db_execute('DROP TABLE IF EXISTS `npc_notifications`');
	db_execute('DROP TABLE IF EXISTS `npc_objects`');
	db_execute('DROP TABLE IF EXISTS `npc_processevents`');
	db_execute('DROP TABLE IF EXISTS `npc_programstatus`');
	db_execute('DROP TABLE IF EXISTS `npc_runtimevariables`');
	db_execute('DROP TABLE IF EXISTS `npc_scheduleddowntime`');
	db_execute('DROP TABLE IF EXISTS `npc_service_contactgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_service_contacts`');
	db_execute('DROP TABLE IF EXISTS `npc_service_graphs`');
	db_execute('DROP TABLE IF EXISTS `npc_servicechecks`');
	db_execute('DROP TABLE IF EXISTS `npc_servicedependencies`');
	db_execute('DROP TABLE IF EXISTS `npc_serviceescalation_contactgroups`');
	db_execute('DROP TABLE IF EXISTS `npc_serviceescalation_contacts`');
	db_execute('DROP TABLE IF EXISTS `npc_serviceescalations`');
	db_execute('DROP TABLE IF EXISTS `npc_servicegroup_members`');
	db_execute('DROP TABLE IF EXISTS `npc_servicegroups`');
	db_execute('DROP TABLE IF EXISTS `npc_services`');
	db_execute('DROP TABLE IF EXISTS `npc_servicestatus`');
	db_execute('DROP TABLE IF EXISTS `npc_settings`');
	db_execute('DROP TABLE IF EXISTS `npc_statehistory`');
	db_execute('DROP TABLE IF EXISTS `npc_systemcommands`');
	db_execute('DROP TABLE IF EXISTS `npc_timedeventqueue`');
	db_execute('DROP TABLE IF EXISTS `npc_timedevents`');
	db_execute('DROP TABLE IF EXISTS `npc_timeperiod_timeranges`');
	db_execute('DROP TABLE IF EXISTS `npc_timeperiods`');

	if (db_column_exists('host', 'npc_host_object_id')) {
		db_execute('ALTER TABLE `host` DROP `npc_host_object_id`');
	}

	db_execute('DELETE FROM `settings` WHERE `name` like "npc\_%"');

	api_plugin_remove_realms('npc');
}

function npc_config_arrays() {
	global $user_auth_realms, $npc_date_format, $npc_time_format;
	global $npc_default_settings, $npc_log_level, $npc_config_type;

	if (isset($_SESSION['sess_user_id'])) {
		$user_id=$_SESSION['sess_user_id'];

		$npc_enabled = db_fetch_cell_prepared("SELECT status FROM plugin_config WHERE directory = ?", array('npc'));

		if ($npc_enabled == '1') {
			$npc_log_level = array(
				'0' => __('None', 'npc'),
				'1' => __('ERROR - Log errors only', 'npc'),
				'2' => __('WARN  - Log errors and warnings', 'npc'),
				'3' => __('INFO  - Log errors, warnings, and info messages', 'npc'),
				'4' => __('DEBUG - Log everything', 'npc')
			);

			$npc_config_type = array(
				'0' => '0',
				'1' => '1'
			);

			$npc_date_format = array(
				'Y-m-d' => '2007-12-27',
				'm-d-Y' => '12-27-2007',
				'd-m-Y' => '27-12-2007',
				'Y/m/d' => '2007/12/27',
				'm/d/Y' => '12/27/2007',
				'd/m/Y' => '27/12/2007',
				'Y.m.d' => '2007.12.27',
				'd.m.Y' => '27.12.2007',
				'm.d.Y' => '12.27.2007'
			);

			$npc_time_format = array(
				'H:i:s'  => '23:07',
				'h:i:sa' => '11:07pm',
				'h:i:sA' => '11:07PM',
				'H.i.s'  => '23.07',
				'h.i.sa' => '11.07pm',
				'h.i.sA' => '11.07PM'
			);

			// Initial settings for server side state handling
			$npc_default_settings = array(
				'date_format' => 's%3AY-m-d',
				'time_format' => 's%3AH%3Ai%3As',
				'serviceProblems' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol1%5Ehidden%3Db%253A0%5Eindex%3Ds%253A0%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'serviceSummary' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol1%5Ehidden%3Db%253A0%5Eindex%3Ds%253A1%5Erefresh%3Dn%253A120%5E',
				'servicegroupServiceStatus' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol1%5Ehidden%3Db%253A0%5Eindex%3Ds%253A2%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'servicegroupHostStatus' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol1%5Ehidden%3Db%253A0%5Eindex%3Ds%253A3%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'monitoringPerf' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol1%5Ehidden%3Db%253A1%5Eindex%3Ds%253A4%5Erefresh%3Dn%253A120%5E',
				'hostProblems' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol2%5Ehidden%3Db%253A0%5Eindex%3Ds%253A0%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'hostSummary' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol2%5Ehidden%3Db%253A0%5Eindex%3Ds%253A1%5Erefresh%3Dn%253A120%5E',
				'hostgroupServiceStatus' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol2%5Ehidden%3Db%253A0%5Eindex%3Ds%253A2%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'hostgroupHostStatus' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol2%5Ehidden%3Db%253A0%5Eindex%3Ds%253A3%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150',
				'eventLog' => 'o%3Acollapsed%3Db%253A0%5Ecolumn%3Ds%253Adashcol2%5Ehidden%3Db%253A1%5Eindex%3Ds%253A4%5Erefresh%3Dn%253A120%5Eheight%3Dn%253A150'
			);

			api_plugin_load_realms();
		}
	}
}

function npc_config_form() {
	global $fields_host_edit;

	$fields_host_edit2 = $fields_host_edit;
	$fields_host_edit3 = array();

	foreach ($fields_host_edit2 as $f => $a) {
		$fields_host_edit3[$f] = $a;
		if ($f == 'disabled') {
			$fields_host_edit3['npc_host_object_id'] = array(
				'method' => 'drop_sql',
				'friendly_name' => __('Nagios Host Mapping', 'npc'),
				'description' => __('Select the Nagios host that maps to this host.', 'npc'),
				'value' => '|arg1:npc_host_object_id|',
				'none_value' => __('None', 'npc'),
				'default' => '0',
				'sql' => 'SELECT npc_hosts.host_object_id as id, concat(npc_instances.instance_name, ": ", obj1.name1) AS name
					FROM `npc_hosts`
					LEFT JOIN npc_objects as obj1
					ON npc_hosts.host_object_id=obj1.object_id
					LEFT JOIN npc_instances
					ON npc_hosts.instance_id=npc_instances.instance_id',
				'form_id' => false
			);
		}
	}

	$fields_host_edit = $fields_host_edit3;
}

/**
 * Add the Nagios host mapping of the device form to a device being saved.
 *
 * Cacti also calls this hook for devices saved without the form, for example
 * by cli/change_device.php. The stored mapping is kept then.
 *
 * @param array $save the host row about to be saved
 *
 * @return array the row
 */
function npc_api_device_save($save) {
	if (isset_request_var('npc_host_object_id')) {
		$save['npc_host_object_id'] = form_input_validate(get_filter_request_var('npc_host_object_id'), 'npc_host_object_id', '^[0-9]+$', true, 3);
	}

	return $save;
}

function npc_draw_navigation_text($nav) {
   $nav['npc.php:'] = array(
		'title' => __('NPC', 'npc'),
		'mapping' => 'index.php:',
		'url' => 'npc.php',
		'level' => '1'
	);

   $nav['statusDetail.php:'] = array(
		'title' => __('Status Detail', 'npc'),
		'mapping' => 'npc.php:',
		'url' => 'statusDetail.php',
		'level' => '3'
	);

   $nav['extinfo.php:'] = array(
		'title' => __('Service / Host Information', 'npc'),
		'mapping' => 'statusDetail.php:',
		'url' => 'extinfo.php',
		'level' => '4'
	);

   $nav['command.php:'] = array(
		'title' => __('Command Execution', 'npc'),
		'mapping' => 'extinfo.php:',
		'url' => 'command.php',
		'level' => '5'
	);

   return $nav;
}


function npc_show_tab() {
	global $config;

	if (isset($_SESSION["sess_user_id"])) {
		$user_id = $_SESSION["sess_user_id"];

		$npc_realm = db_fetch_cell_prepared("SELECT id FROM plugin_config WHERE directory = ?", array('npc'));
		$npc_enabled = db_fetch_cell_prepared("SELECT status FROM plugin_config WHERE directory = ?", array('npc'));

		if ($npc_enabled == "1") {
			if (api_user_realm_auth('npc.php')) {
				$cp = false;
				if (basename($_SERVER["PHP_SELF"]) == "npc.php") {
					$cp = true;
				}

				print '<a href="' . html_escape($config['url_path'] . 'plugins/npc/npc.php') . '"><img src="'
					. $config['url_path'] . 'plugins/npc/images/tab_npc'
					. ($cp ? "_down": "") . '.gif" alt="' . __('NPC', 'npc') . '" align="absmiddle" border="0"></a>';
			}
		}
	}
}

function npc_config_settings() {
	global $tabs, $settings, $npc_date_format, $npc_time_format, $npc_log_level, $npc_default_settings, $npc_portlet_refresh;
	global $npc_config_type;

	if (isset($_SESSION['sess_user_id'])) {
		$user_id = $_SESSION['sess_user_id'];

		$npc_realm = db_fetch_cell_prepared("SELECT id FROM plugin_config WHERE directory = ?", array('npc'));
		$npc_enabled = db_fetch_cell_prepared("SELECT status FROM plugin_config WHERE directory = ?", array('npc'));

		# Check for upgraded NPC
		$current = plugin_npc_version();
		$current_npc_version = $current['version'];

		$old_npc_version = db_fetch_cell("SELECT version FROM plugin_config WHERE directory='npc'");

		if (($current_npc_version != $old_npc_version) && ($old_npc_version != '')) {
			npc_upgrade_tables();

			// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
			npc_prune_files();

			// Register the realms later versions added
			npc_upgrade_realms();

			// 4.0 keeps the import address map where a web server cannot serve it
			npc_upgrade_remove_legacy_cache();

			// Reset stored cookie values.
			db_execute('DELETE FROM npc_settings');

			db_execute_prepared('UPDATE plugin_config SET version = ? WHERE directory = ?', [$current_npc_version, 'npc']);
		}

		if ($npc_enabled == '1') {
			$tabs['npc'] = ' NPC ';

			$cUser = db_fetch_assoc('SELECT id FROM user_auth');
			$nUser = db_fetch_assoc('SELECT user_id FROM npc_settings');

			// Add exitsting users to npc_settings
			for ($i = 0; $i < count($cUser); $i++) {
				if (!db_fetch_cell_prepared('SELECT user_id FROM npc_settings WHERE user_id = ?', [$cUser[$i]['id']])) {
					db_execute_prepared('INSERT INTO npc_settings VALUES(?, ?)', [$cUser[$i]['id'], serialize($npc_default_settings)]);
				}
			}

			// Delete non existent users from npc_settings
			for ($i = 0; $i < count($nUser); $i++) {
				if (!db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', array($nUser[$i]['user_id']))) {
					db_execute_prepared('DELETE FROM npc_settings WHERE user_id = ?', array($nUser[$i]['user_id']));
				}
			}

			$settings['npc'] = array(
				'npc_header' => array(
					'friendly_name' => __('General Settings', 'npc'),
					'method' => 'spacer',
				),
				'npc_backend' => array(
					'friendly_name' => __('Data Source', 'npc'),
					'description' => __('Where NPC reads the Nagios status from. Livestatus asks a running Nagios 4 or Naemon directly. The NDOUtils tables are the legacy source that NDOUtils fills in the Cacti database.', 'npc'),
					'method' => 'drop_array',
					'default' => 'ndo',
					'array' => array(
						'ndo'        => __('NDOUtils tables (legacy)', 'npc'),
						'livestatus' => __('Livestatus', 'npc'),
					),
				),
				'npc_livestatus_address' => array(
					'friendly_name' => __('Livestatus Address', 'npc'),
					'description' => __('The Livestatus Unix socket, for example /var/cache/naemon/live, or host:port of a Livestatus TCP listener, for example 192.0.2.10:6557 or [2001:db8::10]:6557. Livestatus over TCP has no authentication or encryption and carries the Nagios commands in clear text, so limit the listener to this Cacti server.', 'npc'),
					'method' => 'textbox',
					'max_length' => 255,
					'filter' => FILTER_CALLBACK,
					'options' => array('options' => 'npc_livestatus_validate_address'),
				),
				'npc_livestatus_timeout' => array(
					'friendly_name' => __('Livestatus Timeout', 'npc'),
					'description' => __('Seconds to wait for Livestatus to connect and answer, from 1 to 60.', 'npc'),
					'method' => 'textbox',
					'default' => '10',
					'max_length' => 2,
					'size' => 5,
					'filter' => FILTER_CALLBACK,
					'options' => array('options' => 'npc_livestatus_validate_timeout'),
				),
				'npc_nagios_commands' => array(
					'friendly_name' => __('Remote Commands', 'npc'),
					'description' => __('Allow commands to be sent to Nagios: through the Nagios command file for the NDOUtils data source, through Livestatus for the Livestatus data source.', 'npc'),
					'method' => 'checkbox',
				),
				'npc_nagios_cmd_path' => array(
					'friendly_name' => __('Nagios Command File Path', 'npc'),
					'description' => __('The path to the Nagios command file (nagios.cmd). Used with the NDOUtils data source only.', 'npc'),
					'method' => 'textbox',
					'max_length' => 255,
				),
				'npc_nagios_url' => array(
					'friendly_name' => __('Nagios URL', 'npc'),
					'description' => __('The full URL to your Nagios installation (http://nagios.company.com/nagios/)', 'npc'),
					'method' => 'textbox',
					'max_length' => 255,
				),
				'npc_date_format' => array(
					'friendly_name' => __('Date Format', 'npc'),
					'description' => __('Select the format you want for displaying dates.', 'npc'),
					'method' => 'drop_array',
					'default' => 'Y-m-d',
					'array' => $npc_date_format,
				),
				'npc_time_format' => array(
					'friendly_name' => __('Time Format', 'npc'),
					'description' => __('Select the format you want for displaying times.', 'npc'),
					'method' => 'drop_array',
					'default' => 'H:i',
					'array' => $npc_time_format,
				),
				'npc_portlet_refresh' => array(
					'friendly_name' => __('Portlet Refresh Rate', 'npc'),
					'description' => __('The amount of time in seconds to wait before the portlets refresh. The minimum is 30 seconds.', 'npc'),
					'method' => 'textbox',
					'default' => '60',
					'max_length' => 3
				),
				'npc_config_type' => array(
					'friendly_name' => __('Host/Service Config Type', 'npc'),
					'description' => __('The config type is based on whether or not you are restoring retained information when Nagios starts. If you are unsure just leave the default value. If you can see host and service groups but not hosts or services try changing this setting.', 'npc'),
					'method' => 'drop_array',
					'default' => '1',
					'array' => $npc_config_type,
				),
				'npc_host_icons' => array(
					'friendly_name' => __('Host Icons', 'npc'),
					'description' => __('Enable displaying host icons in the hosts grid. The icon_image and icon_image_alt parameters of the Nagios host definition are used to set the image. Icons should be 16x16 to get the best look. this setting does not affect the host status icons.', 'npc'),
					'method' => 'checkbox',
				),
				'npc_service_icons' => array(
					'friendly_name' => __('Service Icons', 'npc'),
					'description' => __('Enable displaying service icons in the services grid. The icon_image and icon_image_alt parameters of the Nagios service definition are used to set the image. Icons should be 16x16 to get the best look. This setting does not affect the service status icons.', 'npc'),
					'method' => 'checkbox',
				),
				'npc_logging_header' => array(
					'friendly_name' => __('Logging', 'npc'),
					'method' => 'spacer',
				),
				'npc_log_level' => array(
					'friendly_name' => __('Logging Level', 'npc'),
					'description' => __('The level of detail you want sent to the Cacti log file. WARNING: Leaving in DEBUG will quickly fill the cacti log.', 'npc'),
					'method' => 'drop_array',
					'default' => '0',
					'array' => $npc_log_level,
				)
			);
		}
	}
}

function npc_upgrade_tables() {
	if (!db_column_exists('npc_hostchecks', 'long_output')) {
		db_execute("ALTER TABLE `npc_hostchecks` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_hoststatus', 'long_output')) {
		db_execute("ALTER TABLE `npc_hoststatus` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_servicechecks', 'long_output')) {
		db_execute("ALTER TABLE `npc_servicechecks` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_servicestatus', 'long_output')) {
		db_execute("ALTER TABLE `npc_servicestatus` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_statehistory', 'long_output')) {
		db_execute("ALTER TABLE `npc_statehistory` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_eventhandlers', 'long_output')) {
		db_execute("ALTER TABLE `npc_eventhandlers` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_systemcommands', 'long_output')) {
		db_execute("ALTER TABLE `npc_systemcommands` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_notifications', 'long_output')) {
		db_execute("ALTER TABLE `npc_notifications` ADD COLUMN `long_output` varchar(8192) NOT NULL default '' AFTER `output`");
	}

	if (!db_column_exists('npc_services', 'importance')) {
		db_execute("ALTER TABLE `npc_services` ADD COLUMN `importance` smallint(6) NOT NULL default '0' AFTER `icon_image_alt`");
	}

	if (!db_column_exists('npc_hosts', 'importance')) {
		db_execute("ALTER TABLE `npc_hosts` ADD COLUMN `importance` smallint(6) NOT NULL default '0' AFTER `z_3d`");
	}

	if (!db_column_exists('npc_contacts', 'minimum_importance')) {
		db_execute("ALTER TABLE `npc_contacts` ADD COLUMN `minimum_importance` smallint(6) NOT NULL default '0' AFTER `notify_host_downtime`");
	}
}



/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function npc_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/npc';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: npc manifest.json could not be parsed; skipping file prune', false, 'NPC');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration. A git checkout keeps
	// them: they are tracked files there, and removing them would discard
	// a developer's work.
	$remove = $tombstones;

	if (!file_exists($plugin_dir . '/.git')) {
		$remove[] = 'tests/';
		$remove[] = 'phpunit.xml';
	}

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: npc prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'NPC');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: npc prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'NPC');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = npc_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: npc upgrade could not remove %s (check file/directory permissions)', $rel), false, 'NPC');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: npc upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'NPC');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for npc_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function npc_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!npc_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
