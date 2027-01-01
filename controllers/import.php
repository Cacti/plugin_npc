<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once(dirname(__FILE__) . '/hosts.php');
require_once(dirname(__FILE__) . '/sync.php');

/**
 * The Import tab: lists the Nagios hosts that no Cacti device is mapped to,
 * lets the user pick hosts and a device template, shows what the import
 * will do, and then maps each host to the device with its address or adds a
 * device for it through NpcSyncController::importHost().
 *
 * Every step needs the Devices realm (host.php) besides the NPC realm that
 * npc.php checks. The host names and addresses always come from Nagios, never
 * from the request; the request only names object ids.
 */
class NpcImportController extends Controller {

	/**
	 * The page the import starts from and returns to.
	 */
	const PAGE = 'npc.php?module=layout&action=drawFrame&tab=import';

	/**
	 * The page npc.php redirects to once the action has run, or null.
	 */
	public $location = null;

	/**
	 * listHosts
	 *
	 * The list of unmapped Nagios hosts with a checkbox each and the device
	 * template drop-down. Drawn inside the NPC frame.
	 *
	 * @return string  HTML
	 */
	function listHosts() {
		if (!api_user_realm_auth('host.php')) {
			return $this->denied();
		}

		$hosts = $this->unmappedHosts();
		$html  = $this->boxStart(__('Import Nagios Hosts', 'npc'));

		if (!cacti_sizeof($hosts)) {
			return $html . '<tr><td>' . __esc('Every Nagios host is mapped to a Cacti device.', 'npc') . '</td></tr></table></div>';
		}

		$html .= '</table>' .
			"<form method='post' action='npc.php' id='npc-import-form'>" .
			"<input type='hidden' name='module' value='import'>" .
			"<input type='hidden' name='action' value='confirm'>" .
			"<table class='cactiTable'><thead><tr class='tableHeader'>" .
			"<th class='tableSubHeaderCheckAll'><input type='checkbox' id='npc-import-all' aria-label='" . __esc('Select all', 'npc') . "'></th>" .
			'<th>' . __esc('Host', 'npc') . '</th><th>' . __esc('Address', 'npc') . '</th><th>' . __esc('Alias', 'npc') . '</th>' .
			'</tr></thead><tbody>';

		$i = 0;

		foreach ($hosts as $host) {
			$id    = (int) $host['host_object_id'];
			$html .= "<tr class='tableRow " . ($i++ % 2 ? 'even' : 'odd') . "'>" .
				"<td><input type='checkbox' class='npc-import-host' name='chk_" . $id . "' id='chk_" . $id . "' value='on'></td>" .
				"<td><label for='chk_" . $id . "'>" . html_escape($host['host_name']) . '</label></td>' .
				'<td>' . html_escape($host['address']) . '</td>' .
				'<td>' . html_escape($host['alias'] ?? '') . '</td></tr>';
		}

		$html .= '</tbody></table>' .
			"<table class='cactiTable'><tr><td>" .
			"<label for='npc-import-template'>" . __esc('Device Template for new devices:', 'npc') . '</label> ' .
			"<select id='npc-import-template' name='template_id'>" . $this->templateOptions() . '</select> ' .
			"<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue', 'npc') . "'>" .
			'</td></tr></table></form></div>' .
			"<script type='text/javascript' " . plugin_npc_csp_nonce() . ">" .
			"$('#npc-import-all').on('change', function() { $('.npc-import-host').prop('checked', this.checked); });" .
			'</script>';

		return $html;
	}

	/**
	 * confirm
	 *
	 * Shows, for each selected host, whether the import will add a device,
	 * map the host to an existing device or leave it, and asks to continue.
	 *
	 * @return string  HTML of a whole page
	 */
	function confirm() {
		if (!api_user_realm_auth('host.php')) {
			return $this->page($this->denied());
		}

		$ids      = $this->selectedIds();
		$template = $this->requestTemplate();
		$hosts    = $this->unmappedHosts($ids);

		if (!cacti_sizeof($hosts) || $template === null) {
			raise_message('npc_import', __('Select at least one Nagios host and a valid Device Template.', 'npc'), MESSAGE_LEVEL_ERROR);
			$this->location = self::PAGE;

			return '';
		}

		/* A new key builds the address map once for this import; save reuses it. */
		$cache_id = bin2hex(random_bytes(8));
		$sync     = $this->deviceSearch();
		$names    = $this->deviceNames();

		$html = $this->boxStart(__('Import Nagios Hosts', 'npc')) . '</table>' .
			"<form method='post' action='npc.php'>" .
			"<input type='hidden' name='module' value='import'>" .
			"<input type='hidden' name='action' value='save'>" .
			"<input type='hidden' name='template_id' value='" . $template . "'>" .
			"<input type='hidden' name='cache_id' value='" . $cache_id . "'>" .
			"<input type='hidden' name='selected_items' value='" . implode(',', array_column($hosts, 'host_object_id')) . "'>" .
			"<table class='cactiTable'><tr><td class='textArea'><p>" .
			html_escape(__('Click Continue to import these Nagios hosts. New devices use the Device Template %s.', $this->templateName($template), 'npc')) .
			"</p></td></tr></table><table class='cactiTable'><thead><tr class='tableHeader'>" .
			'<th>' . __esc('Host', 'npc') . '</th><th>' . __esc('Address', 'npc') . '</th><th>' . __esc('Import', 'npc') . '</th>' .
			'</tr></thead><tbody>';

		$i       = 0;
		$planned = array();

		foreach ($hosts as $host) {
			$match = $sync->checkHostExists($host['address'], $cache_id, $host['host_name']);
			$plan  = $this->plan($match, $names);

			if (!in_array($match, array(false, NpcSyncController::LOOKUP_FAILED, NpcSyncController::NAME_FAILED, NpcSyncController::NAME_SKIPPED), true)) {
				$planned[$host['host_object_id']] = $match;
			}

			$html .= "<tr class='tableRow " . ($i++ % 2 ? 'even' : 'odd') . "'>" .
				'<td>' . html_escape($host['host_name']) . '</td>' .
				'<td>' . html_escape($host['address']) . '</td>' .
				'<td>' . html_escape($plan) . '</td></tr>';
		}

		/* save() imports only these hosts, each with the device shown. Several pages can be open at a time. */
		$_SESSION['npc_import'] = array_slice($_SESSION['npc_import'] ?? array(), -4, null, true) + array($cache_id => $planned);

		$html .= '</tbody></table>' . $this->unansweredNotice($sync->unanswered) . $this->leftNotice($sync->namesLeft) . $this->cacheNotice($sync->cacheUnwritable) .
			"<table class='cactiTable'><tr><td class='saveRow'>" .
			"<a class='ui-button ui-corner-all ui-widget' href='" . self::PAGE . "'>" . __esc('Cancel', 'npc') . '</a> ' .
			"<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue', 'npc') . "'>" .
			'</td></tr></table></form></div>';

		return $this->page($html);
	}

	/**
	 * unansweredNotice
	 *
	 * Names the devices the import could not compare by address, ten at most.
	 *
	 * @param  array $devices  NpcSyncController::$unanswered
	 * @return string  a paragraph, empty without such devices
	 */
	function unansweredNotice($devices) {
		if (!cacti_sizeof($devices)) {
			return '';
		}

		return '<p>' . html_escape(__('The names of these Cacti devices could not be looked up. Check that they are not in the list above before you continue: %s', $this->firstNames(array_column($devices, 0)), 'npc')) . '</p>';
	}

	/**
	 * leftNotice
	 *
	 * Tells which device names the next import still has to look up.
	 *
	 * @param  array $names  NpcSyncController::$namesLeft
	 * @return string  a paragraph, empty without such names
	 */
	function leftNotice($names) {
		if (!cacti_sizeof($names)) {
			return '';
		}

		return '<p>' . html_escape(__('Cacti device names without a result: %d (%s). The time for lookups was over or the name server did not answer, so hosts without a match are left out. Start the import again to go on with these names.', cacti_sizeof($names), $this->firstNames($names), 'npc')) . '</p>';
	}

	/** Tells that the address cache cannot be written; empty when it can. */
	private function cacheNotice($unwritable) {
		return $unwritable ? '<p>' . __esc('The address cache cannot be written, so the next import cannot go on from this one. While a device name gets no answer, no new host is added. Check the permissions of the Cacti cache directory; the Cacti log names it.', 'npc') . '</p>' : '';
	}

	/** The first ten names of a list as text. */
	private function firstNames($names) {
		return implode(', ', array_slice($names, 0, 10)) . (cacti_sizeof($names) > 10 ? ', ...' : '');
	}

	/**
	 * The search for the device of a host, so a test can replace it.
	 *
	 * @return NpcSyncController
	 */
	protected function deviceSearch() {
		return new NpcSyncController();
	}

	/**
	 * plan
	 *
	 * What the import will do with a host.
	 *
	 * @param  int|string|false|null $match  the result of checkHostExists()
	 * @param  array                 $names  device descriptions by id
	 * @return string
	 */
	function plan($match, $names) {
		if ($match === NpcSyncController::LOOKUP_FAILED) {
			return __('Left out: a name lookup failed, so the address cannot be compared with the Cacti devices', 'npc');
		}

		if ($match === NpcSyncController::NAME_FAILED || $match === NpcSyncController::NAME_SKIPPED) {
			return __('Left out: %s', $this->deviceSearch()->nameMessage($match), 'npc');
		}

		if ($match === false) {
			return __('Left out: the address matches more than one Cacti device', 'npc');
		}

		if ($match !== null) {
			return __('Mapped to the existing device %s', ($names[$match] ?? $match), 'npc');
		}

		return __('A new device is added', 'npc');
	}

	/**
	 * save
	 *
	 * Imports the confirmed hosts and returns to the list with one message
	 * per host. A host that the confirmation page left out is not imported.
	 *
	 * @return string  empty, the response is the redirect in $location
	 */
	function save() {
		if (!api_user_realm_auth('host.php')) {
			return $this->page($this->denied());
		}

		$ids      = $this->idList(get_nfilter_request_var('selected_items'));
		$template = $this->requestTemplate();
		$cache_id = get_nfilter_request_var('cache_id');

		$planned  = is_string($cache_id) ? $_SESSION['npc_import'][$cache_id] ?? array() : array();

		$hosts = $template === null ? array() : $this->unmappedHosts($ids);

		if (!cacti_sizeof($hosts)) {
			raise_message('npc_import', __('Select at least one Nagios host and a valid Device Template.', 'npc'), MESSAGE_LEVEL_ERROR);
			$this->location = self::PAGE;

			return '';
		}

		$sync   = $this->deviceSearch();
		$failed = false;
		$lines  = array();

		/* The host names come from Nagios. Cacti releases before the plain-text
		   raise_message() render the message as HTML, so it is escaped here;
		   html_escape() does not encode an entity twice on later releases. */
		foreach ($hosts as $host) {
			$name = html_escape($host['host_name']);

			if (!array_key_exists($host['host_object_id'], $planned)) {
				$failed  = true;
				$lines[] = $name . ': ' . __esc('Left out, because the confirmation page did not plan to import this host. Start the import again', 'npc');

				continue;
			}

			$result = $sync->importHost($host['host_object_id'], $host['host_name'], $host['address'], $template, $cache_id, $planned[$host['host_object_id']] === null);
			$failed = $failed || !$result['mapped'];

			if ($result['imported']) {
				$lines[] = __('%s: added as Cacti device %s', $name, (int) $result['id'], 'npc');
			} elseif ($result['mapped']) {
				$lines[] = __('%s: mapped to Cacti device %s', $name, (int) $result['id'], 'npc');
			} else {
				$lines[] = $name . ': ' . html_escape($result['message']);
			}
		}

		raise_message('npc_import', implode('; ', $lines), $failed ? MESSAGE_LEVEL_ERROR : MESSAGE_LEVEL_INFO);
		$this->location = self::PAGE;

		return '';
	}

	/**
	 * unmappedHosts
	 *
	 * The Nagios hosts no Cacti device is mapped to, in host name order,
	 * optionally only those with the given object ids.
	 *
	 * @param  array|null $ids  object ids to keep, null for all
	 * @return array  rows with host_object_id, host_name, address and alias
	 */
	function unmappedHosts($ids = null) {
		$query        = new NpcHostsController();
		$query->state = 'any';
		$query->limit = 1000;

		$mapped = array_flip(array_map('intval', array_column(db_fetch_assoc_prepared('SELECT npc_host_object_id
			FROM host
			WHERE npc_host_object_id > ?', array(0)), 'npc_host_object_id')));

		$hosts = array();

		foreach (npc_backend()->hosts($query) as $row) {
			$id = (int) $row['host_object_id'];

			if ($id <= 0 || isset($mapped[$id]) || ($ids !== null && !in_array($id, $ids, true))) {
				continue;
			}

			$hosts[] = array(
				'host_object_id' => $id,
				'host_name'      => (string) $row['host_name'],
				'address'        => (string) $row['address'],
				'alias'          => (string) ($row['alias'] ?? ''),
			);
		}

		usort($hosts, function ($a, $b) {
			return strcmp($a['host_name'], $b['host_name']);
		});

		return $hosts;
	}

	/**
	 * The object ids of the checkboxes named chk_<id> in the request.
	 */
	private function selectedIds() {
		$ids = array();

		foreach (array_keys($_REQUEST) as $name) {
			if (preg_match('/^chk_([0-9]{1,10})$/D', (string) $name, $match)) {
				$ids[] = (int) $match[1];
			}
		}

		return $ids;
	}

	/**
	 * The object ids of a comma separated list; anything else gives none.
	 */
	private function idList($value) {
		if (!is_string($value) || !preg_match('/^[0-9]{1,10}(,[0-9]{1,10})*$/D', $value)) {
			return array();
		}

		return array_map('intval', explode(',', $value));
	}

	/**
	 * The device template of the request: 0 for none or the id of an
	 * existing template, null for anything else.
	 */
	private function requestTemplate() {
		$value = get_nfilter_request_var('template_id');

		if (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value)) {
			return null;
		}

		$id = (int) $value;

		if ($id === 0 || db_fetch_cell_prepared('SELECT id FROM host_template WHERE id = ?', array($id))) {
			return $id;
		}

		return null;
	}

	private function templateName($id) {
		if ($id === 0) {
			return __('None', 'npc');
		}

		return (string) db_fetch_cell_prepared('SELECT name FROM host_template WHERE id = ?', array($id));
	}

	private function templateOptions() {
		$default = (int) read_config_option('default_template');
		$html    = "<option value='0'>" . __esc('None', 'npc') . '</option>';

		foreach (db_fetch_assoc_prepared('SELECT id, name FROM host_template ORDER BY name') as $template) {
			$html .= "<option value='" . (int) $template['id'] . "'" . ((int) $template['id'] === $default ? ' selected' : '') . '>' .
				html_escape($template['name']) . '</option>';
		}

		return $html;
	}

	private function deviceNames() {
		$names = array();

		foreach (db_fetch_assoc_prepared('SELECT id, description FROM host') as $row) {
			$names[$row['id']] = $row['description'];
		}

		return $names;
	}

	private function boxStart($title) {
		return "<div class='cactiTable'><div class='cactiTableTitle'><span>" . html_escape($title) . '</span></div>' .
			"<table class='cactiTable'>";
	}

	private function denied() {
		return "<div class='cactiTable'><table class='cactiTable'><tr><td>" .
			__esc('You do not have permission to add devices', 'npc') . '</td></tr></table></div>';
	}

	/**
	 * A whole page in the Cacti frame, for the steps that npc.php answers
	 * directly.
	 */
	private function page($html) {
		ob_start();

		general_header();
		print $html;
		bottom_footer();

		return ob_get_clean();
	}
}
