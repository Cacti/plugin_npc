<?php
/*
 +-------------------------------------------------------------------------+
 | Nagios Plugin for Cacti                                                 |
 |                                                                         |
 | Copyright (C) 2007 Billy Gunn (billy@gunn.org)                          |
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti and Nagios are the copyright of their respective owners.          |
 +-------------------------------------------------------------------------+
*/

chdir('../../');

require_once('include/auth.php');

/* Allowlisted modules and their permitted actions. Prevents path traversal
   via the module parameter and arbitrary method invocation via action. Every
   action takes the request parameter array and returns its response text;
   the controller helpers that take single values or return PHP arrays are
   only called by other controllers and the command line scripts. */
$allowed_modules = array(
	'layout'        => array('drawFrame'),
	'hosts'         => array('getHosts', 'getStateInfo', 'summary', 'getMappedGraph', 'setMappedGraph'),
	'services'      => array('getServices', 'getStateInfo', 'summary', 'getMappedGraph', 'setMappedGraph'),
	'hostgroups'    => array('getHostgroupHostStatus', 'getHostgroupServiceStatus', 'getOverview', 'getHosts'),
	'servicegroups' => array('getHostStatusPortlet', 'getServicegroupServiceStatus', 'getOverview', 'getHostSummary', 'getServices'),
	'comments'      => array('getComments', 'getHostComments', 'getServiceComments', 'deleteAllHostComments', 'deleteAllServiceComments'),
	'downtime'      => array('getDowntime', 'getHostDowntime', 'getServiceDowntime', 'getTriggeredByCombo'),
	'notifications' => array('getNotifications'),
	'logentries'    => array('getLogs'),
	'statehistory'  => array('getStateHistory'),
	'nagios'        => array('getProgramStatus', 'getProcessInfoGrid', 'command', 'checkPerf'),
	'settings'      => array('save'),
	'cacti'         => array('addDataInputMethod', 'generateHash'),
	'sync'          => array('import', 'getHosts', 'listHostgroups'),
	'import'        => array('confirm', 'save'),
);

/* The type of each response; every other action answers with JSON. */
$response_types = array(
	'layout'   => array('drawFrame' => 'text/html'),
	'import'   => array('confirm' => 'text/html', 'save' => 'text/html'),
	'sync'     => array('import' => 'text/plain'),
	'settings' => array('save' => 'text/plain'),
	'cacti'    => array('generateHash' => 'text/plain'),
);

/* Every request value the dispatcher reads is a single value. A value sent
   as an array (name[]=...) is refused before any of them is read. */
foreach ($_REQUEST as $key => $value) {
	if (is_array($value) && (in_array($key, array('module', 'action', 'start', 'limit', 'sort', 'dir'), true) || preg_match('/^p_/', $key))) {
		cacti_log('SECURITY: NPC rejected an array value for the request parameter ' . preg_replace('/[^a-zA-Z0-9_]/', '', $key), false, 'NPC');
		http_response_code(400);
		header('Content-Type: application/json; charset=UTF-8');
		print json_encode(array('success' => false, 'msg' => __('Invalid request parameter.', 'npc')));
		exit;
	}
}

$module = 'layout';
$action = 'drawFrame';

if (isset_request_var('module')) {
	$module = get_filter_request_var('module', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
}

if (isset_request_var('action')) {
	$action = get_filter_request_var('action', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
}

/* CSRF token refresh endpoint */
if ($action == 'csrf') {
	print csrf_get_tokens();
	exit;
}

/* Validate module against allowlist (prevents path traversal) */
/* The rest of the request is handled with the allowlist's own strings, so the
   controller file, class and method never come from request text. */
$controller_module = null;
$controller_action = null;

foreach ($allowed_modules as $name => $actions) {
	if ($name === $module) {
		$controller_module = $name;

		foreach ($actions as $allowed) {
			if ($allowed === $action) {
				$controller_action = $allowed;
			}
		}
	}
}

if ($controller_module === null) {
	cacti_log('SECURITY: NPC rejected unknown module: ' . $module, false, 'NPC');
	raise_message('npc_error', __('Invalid module requested.', 'npc'), MESSAGE_LEVEL_ERROR);
	header('Location: npc.php');
	exit;
}

/* Validate action against allowlist (prevents arbitrary method invocation) */
if ($controller_action === null) {
	cacti_log('SECURITY: NPC rejected unknown action: ' . $module . '/' . $action, false, 'NPC');
	raise_message('npc_error', __('Invalid action requested.', 'npc'), MESSAGE_LEVEL_ERROR);
	header('Location: npc.php');
	exit;
}

$module = $controller_module;
$action = $controller_action;

/* Actions that change state are only accepted from POST, the one method
whose request csrf-magic validates. */
$post_only = array(
	'nagios'   => array('command'),
	'comments' => array('deleteAllHostComments', 'deleteAllServiceComments'),
	'cacti'    => array('addDataInputMethod'),
	'sync'     => array('import'),
	'import'   => array('confirm', 'save'),
	'hosts'    => array('setMappedGraph'),
	'services' => array('setMappedGraph'),
	'settings' => array('save'),
);

if (isset($post_only[$module]) && in_array($action, $post_only[$module], true)
	&& (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
	cacti_log('SECURITY: NPC rejected non-POST request for ' . $module . '/' . $action, false, 'NPC');
	http_response_code(405);
	header('Allow: POST');
	header('Content-Type: application/json; charset=UTF-8');
	print json_encode(array('success' => false, 'msg' => __('This action requires a POST request.', 'npc')));
	exit;
}

/* Include the validated controller */
require_once(dirname(__FILE__) . '/controllers/controller.php');

$controller_path = dirname(__FILE__) . '/controllers/' . $module . '.php';

if (!file_exists($controller_path)) {
	cacti_log('ERROR: NPC controller not found: ' . $module, false, 'NPC');
	raise_message('npc_error', __('Controller not found.', 'npc'), MESSAGE_LEVEL_ERROR);
	header('Location: npc.php');
	exit;
}

require_once($controller_path);

/* The host import adds devices through Cacti's device API. */
if ($module === 'sync' || $module === 'import') {
	include_once($config['base_path'] . '/lib/api_device.php');
}

$class = 'Npc' . ucfirst($module) . 'Controller';

if (!class_exists($class)) {
	cacti_log('ERROR: NPC controller class not found: ' . $class, false, 'NPC');
	header('Location: npc.php');
	exit;
}

$obj = new $class;

/* Collect sanitized parameters. Only allow known parameter prefixes. Only the
   names in $request_properties are copied onto the controller, so a request
   cannot overwrite its other properties. */
$request_properties = array('state', 'id', 'searchString', 'searchFields', 'hostgroup', 'unhandled');
$params = array('config' => $config);

if (is_array($_REQUEST)) {
	foreach ($_REQUEST as $key => $value) {
		/* Only accept p_ prefixed parameters, start, limit, and sort params */
		if (preg_match('/^p_[a-zA-Z0-9_]+$/', $key)) {
			$parm = preg_replace('/^p_/', '', $key);

			/* $params['config'] carries the Cacti configuration */
			if ($parm === 'config') {
				continue;
			}

			if ($parm === 'searchFields' || $parm === 'data' || ($module === 'nagios' && $action === 'command')) {
				/* JSON documents. The search sanitizer would strip their quotes; the
				   controllers only decode them and match field names against fixed
				   maps. Nagios command values must reach Nagios as they are, so
				   NagiosCmd::setCommand() refuses a bad value instead. */
				$parsed = get_nfilter_request_var($key);
				$parsed = is_string($parsed) ? $parsed : '';
			} else {
				$parsed = get_filter_request_var($key, FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
			}

			if (in_array($parm, $request_properties, true)) {
				$obj->$parm = $parsed;
			}

			$params[$parm] = $parsed;
		} elseif (in_array($key, array('start', 'limit', 'sort', 'dir'), true)) {
			if ($key == 'start') {
				$obj->start = max(0, (int) get_filter_request_var($key, FILTER_VALIDATE_INT));
			} elseif ($key == 'limit') {
				$obj->limit = min(1000, max(1, (int) get_filter_request_var($key, FILTER_VALIDATE_INT)));
			} elseif ($key == 'dir') {
				$val = strtoupper(get_filter_request_var($key, FILTER_CALLBACK, array('options' => 'sanitize_search_string')));
				$obj->dir = in_array($val, array('ASC', 'DESC'), true) ? $val : 'ASC';
			} elseif ($key == 'sort') {
				$obj->sort = get_filter_request_var($key, FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
			}
			$params[$key] = $obj->$key;
		}
	}
}

/* Set the current page for pagination */
if (isset($obj->start) && isset($obj->limit) && $obj->limit > 0) {
	$obj->currentPage = intval($obj->start / $obj->limit) + 1;
}

/* A Livestatus backend that cannot be reached answers every request with an
   error the screens can show, instead of an empty page. */
header('Content-Type: ' . ($response_types[$module][$action] ?? 'application/json') . '; charset=UTF-8');

try {
	$out = $obj->$action($params);
} catch (NpcLivestatusException $e) {
	cacti_log('ERROR: NPC Livestatus request for ' . $module . '/' . $action . ' failed: ' . $e->getMessage(), false, 'NPC');

	http_response_code(502);

	if (!headers_sent()) {
		header('Content-Type: application/json; charset=UTF-8');
	}

	$out = json_encode(array('success' => false, 'msg' => __('The Livestatus request failed. The Cacti log has the details.', 'npc')));
}

/* A controller that answers with a redirect names the page in $location. */
if (!empty($obj->location)) {
	header('Location: ' . $obj->location);
	exit;
}

if ($out) {
	print $out;
}
