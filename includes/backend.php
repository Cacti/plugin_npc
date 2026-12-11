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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Where the controllers get Nagios data from.
 *
 * The NDO backend runs the queries the controllers have always run against
 * the npc_* tables that NDOUtils fills. The Livestatus backend asks a running
 * Nagios 4 or Naemon over its Livestatus socket and returns rows of the same
 * shape, so the controllers and the screens do not need to know which one is
 * in use. The NPC setting "Data Source" selects the backend; NDO stays the
 * default so existing installs keep working unchanged.
 *
 * Every method takes the controller that holds the request's filters
 * (state, id, searchString, searchFields, hostgroup, unhandled, sort, dir,
 * limit, currentPage, config_type) and, for a listing, sets its numRecords.
 */

require_once(__DIR__ . '/livestatus.php');

interface NpcBackend {
	/** Host status rows in the npc_hoststatus shape. */
	public function hosts($query);

	/** Service status rows in the npc_servicestatus shape. */
	public function services($query);

	/** Host counts keyed down, unreachable, up and pending. */
	public function hostStateCounts($query);

	/** Service counts keyed critical, warning, unknown, ok and pending. */
	public function serviceStateCounts($query);

	/** The current_state of every service of one host. */
	public function serviceStatesByHost($query, $host_object_id);

	/** The current_state of the host with this name, -1 when unchecked. */
	public function hostStateByName($query, $host_name);

	/**
	 * Comments in the npc_comments shape.
	 *
	 * @param int|null  $objecttype       1 for host and 2 for service comments
	 * @param int|null  $object_id        Comments of this object only
	 * @param bool|null $acknowledgements true for acknowledgements only, false
	 *                                    for all other comments
	 */
	public function comments($query, $objecttype = null, $object_id = null, $acknowledgements = null);

	/** The newest acknowledgement and comment per object, as author*|*text. */
	public function latestComments($query, array $ids);

	/** Downtime in the npc_downtimehistory shape, of hosts (1) or services (2). */
	public function downtime($query, $objecttype = null);

	/** Event log rows in the npc_logentries shape, newest first. */
	public function logEntries($query);

	/** The Nagios process in the npc_programstatus shape, one row or none. */
	public function processInfo($query);

	/** One row per hostgroup and member host, as NpcHostgroupsController::getHostgroups(). */
	public function hostgroups($query);

	/** One row per servicegroup and member service, as NpcServicegroupsController::getServicegroups(). */
	public function servicegroups($query);

	/** Why commands cannot be sent, or null when they can. */
	public function commandSetupError();

	/**
	 * Send one external command, "[time] NAME;arg;...".
	 *
	 * @return true|string true, or the reason it was not sent
	 */
	public function sendCommand($command);
}

/**
 * The backend the NPC settings select.
 *
 * @return NpcBackend
 */
function npc_backend() {
	if (read_config_option('npc_backend') === 'livestatus') {
		return new NpcLivestatusBackend((string) read_config_option('npc_livestatus_address'), (int) read_config_option('npc_livestatus_timeout'));
	}

	return new NpcNdoBackend();
}

/**
 * The npc_* tables filled by NDOUtils. Every method runs the query the
 * controller has always run.
 */
class NpcNdoBackend implements NpcBackend {
	public function hosts($query) {
		return $query->hosts();
	}

	public function services($query) {
		return $query->services();
	}

	public function hostStateCounts($query) {
		return $query->stateCounts();
	}

	public function serviceStateCounts($query) {
		return $query->stateCounts();
	}

	public function serviceStatesByHost($query, $host_object_id) {
		return $query->getServiceStatesByHost($host_object_id);
	}

	public function hostStateByName($query, $host_name) {
		return $query->ndoHostStateByName($host_name);
	}

	public function comments($query, $objecttype = null, $object_id = null, $acknowledgements = null) {
		$where = array();

		if ($acknowledgements === true) {
			$where[] = 'c.entry_type = 4';
		} elseif ($acknowledgements === false) {
			$where[] = 'c.entry_type != 4';
		}

		if ($objecttype !== null) {
			$where[] = 'o.objecttype_id = ' . (int) $objecttype;
		}

		return $query->comments($object_id, implode(' AND ', $where));
	}

	public function latestComments($query, array $ids) {
		return $query->ndoLatestForObjects($ids);
	}

	public function downtime($query, $objecttype = null) {
		return $query->downtimeHistory(null, $objecttype === null ? '' : 'o.objecttype_id = ' . (int) $objecttype);
	}

	public function logEntries($query) {
		return $query->logEntries();
	}

	public function processInfo($query) {
		return $query->processInfo();
	}

	public function hostgroups($query) {
		return $query->getHostgroups();
	}

	public function servicegroups($query) {
		return $query->getServicegroups();
	}

	public function commandSetupError() {
		if (!read_config_option('npc_nagios_cmd_path')) {
			return __('The Nagios Command File Path must be set under console->Settings->NPC', 'npc');
		}

		$nagios = new NagiosCmd();

		return $nagios->setCommandFile(read_config_option('npc_nagios_cmd_path')) ? null : $nagios->message;
	}

	public function sendCommand($command) {
		$nagios = new NagiosCmd();

		if (!$nagios->setCommandFile(read_config_option('npc_nagios_cmd_path'))) {
			return $nagios->message;
		}

		return $nagios->execute($command . "\n") ? true : $nagios->message;
	}
}

/**
 * A running Nagios 4 or Naemon, through Livestatus.
 *
 * Livestatus has no object ids, but host mappings, graph mappings and the
 * screens refer to objects by id. The ids come from npc_objects: an object
 * keeps the id NDOUtils gave it, and an object NDOUtils never wrote gets a
 * new row the first time it is listed, so an id stays the same across
 * restarts and configuration reloads of Nagios.
 */
class NpcLivestatusBackend implements NpcBackend {
	/** Event log entries of this many seconds back are listed. */
	const LOG_WINDOW = 86400;

	const HOST_COLUMNS = array(
		'name', 'display_name', 'alias', 'address', 'state', 'has_been_checked',
		'state_type', 'plugin_output', 'long_plugin_output', 'perf_data',
		'current_attempt', 'max_check_attempts', 'last_check', 'next_check',
		'last_state_change', 'acknowledged', 'acknowledgement_type',
		'scheduled_downtime_depth', 'is_flapping', 'percent_state_change',
		'latency', 'execution_time', 'notifications_enabled',
		'active_checks_enabled', 'accept_passive_checks',
		'event_handler_enabled', 'flap_detection_enabled',
		'process_performance_data', 'obsess_over_host', 'check_command',
		'event_handler', 'notes', 'notes_url', 'action_url', 'icon_image',
		'icon_image_alt',
	);

	const SERVICE_COLUMNS = array(
		'host_name', 'host_alias', 'host_address', 'host_icon_image',
		'host_icon_image_alt', 'description', 'display_name', 'state',
		'has_been_checked', 'state_type', 'plugin_output', 'long_plugin_output',
		'perf_data', 'current_attempt', 'max_check_attempts', 'last_check',
		'next_check', 'last_state_change', 'acknowledged', 'acknowledgement_type',
		'scheduled_downtime_depth', 'is_flapping', 'percent_state_change',
		'latency', 'execution_time', 'notifications_enabled',
		'active_checks_enabled', 'accept_passive_checks',
		'event_handler_enabled', 'flap_detection_enabled',
		'process_performance_data', 'obsess_over_service', 'check_command',
		'event_handler', 'notes', 'notes_url', 'action_url', 'icon_image',
		'icon_image_alt',
	);

	private $address;
	private $timeout;
	private $client = null;

	/**
	 * @param string                   $address Socket path or host:port
	 * @param int                      $timeout Seconds, 10 when not set
	 * @param NpcLivestatusClient|null $client  Used instead of a new client
	 */
	public function __construct($address, $timeout = 10, $client = null) {
		$this->address = $address;
		$this->timeout = $timeout > 0 ? $timeout : 10;
		$this->client  = $client;
	}

	/**
	 * @throws NpcLivestatusException when the address is not valid
	 */
	public function client() {
		if ($this->client === null) {
			$this->client = new NpcLivestatusClient($this->address, $this->timeout);
		}

		return $this->client;
	}

	public function hosts($query) {
		$lines = $this->stateFilter($query->state, 'host', $query->stringToState);

		if ($query->id) {
			$name = $this->objectName($query->id, 1);

			if ($name === null) {
				$query->numRecords = 0;

				return array();
			}

			$lines[] = NpcLql::filter('name', '=', $name[0]);
		}

		$lines = array_merge($lines, $this->searchFilter($query, array(
			'host_name' => 'name',
			'alias'     => 'alias',
			'output'    => 'plugin_output',
		)));

		$rows = $this->client()->fetch('hosts', self::HOST_COLUMNS, $lines);
		$ids  = $this->objectIds(1, array_map(function ($row) {
			return array($row['name'], '');
		}, $rows));

		$graphs = $this->graphs('npc_host_graphs', 'host_object_id', $ids);
		$hosts  = array();

		foreach ($rows as $row) {
			$id = $ids[$row['name'] . "\0"] ?? 0;

			$hosts[] = array(
				'instance_name'  => '',
				'host_name'      => $row['name'],
				'display_name'   => $row['display_name'],
				'alias'          => $row['alias'],
				'address'        => $row['address'],
				'notes'          => $row['notes'],
				'notes_url'      => $row['notes_url'],
				'action_url'     => $row['action_url'],
				'icon_image'     => $row['icon_image'],
				'icon_image_alt' => $row['icon_image_alt'],
				'local_graph_id' => $graphs[$id] ?? null,
				'host_object_id' => $id,
			) + $this->statusFields($row) + array(
				'obsess_over_host' => $row['obsess_over_host'],
			);
		}

		return $this->page($query, $hosts, array(
			'instance_name', 'host_name', 'alias', 'address', 'current_state',
			'last_check', 'output', 'last_state_change',
		), array('host_name'));
	}

	public function services($query) {
		$lines = $this->stateFilter($query->state, 'service', $query->stringToState);

		if (isset($query->unhandled)) {
			$lines[] = NpcLql::filter('acknowledged', '=', 0);
		}

		if ($query->id) {
			$name = $this->objectName($query->id, 2);

			if ($name === null) {
				$query->numRecords = 0;

				return array();
			}

			$lines[] = NpcLql::filter('host_name', '=', $name[0]);
			$lines[] = NpcLql::filter('description', '=', $name[1]);
		}

		if (isset($query->hostgroup)) {
			$groups = $this->client()->fetch('hostgroups', array('name'), array(NpcLql::filter('alias', '=', (string) $query->hostgroup)));

			if (!cacti_sizeof($groups)) {
				$query->numRecords = 0;

				return array();
			}

			foreach ($groups as $group) {
				$lines[] = NpcLql::filter('host_groups', '>=', $group['name']);
			}

			if (count($groups) > 1) {
				$lines[] = NpcLql::header('Or', count($groups));
			}
		}

		$lines = array_merge($lines, $this->searchFilter($query, array(
			'service_description' => 'description',
			'host_name'           => 'host_name',
			'host_alias'          => 'host_alias',
			'notes'               => 'notes',
			'output'              => 'plugin_output',
		)));

		$rows = $this->client()->fetch('services', self::SERVICE_COLUMNS, $lines);

		$hostIds = $this->objectIds(1, array_map(function ($row) {
			return array($row['host_name'], '');
		}, $rows));

		$ids = $this->objectIds(2, array_map(function ($row) {
			return array($row['host_name'], $row['description']);
		}, $rows));

		$graphs   = $this->graphs('npc_service_graphs', 'service_object_id', $ids);
		$services = array();

		foreach ($rows as $row) {
			$id = $ids[$row['host_name'] . "\0" . $row['description']] ?? 0;

			$services[] = array(
				'instance_name'       => '',
				'host_object_id'      => $hostIds[$row['host_name'] . "\0"] ?? 0,
				'notes'               => $row['notes'],
				'notes_url'           => $row['notes_url'],
				'action_url'          => $row['action_url'],
				'icon_image'          => $row['icon_image'],
				'icon_image_alt'      => $row['icon_image_alt'],
				'host_alias'          => $row['host_alias'],
				'host_address'        => $row['host_address'],
				'host_icon_image'     => $row['host_icon_image'],
				'host_icon_image_alt' => $row['host_icon_image_alt'],
				'host_name'           => $row['host_name'],
				'service_description' => $row['description'],
				'display_name'        => $row['display_name'],
				'local_graph_id'      => $graphs[$id] ?? null,
				'service_object_id'   => $id,
			) + $this->statusFields($row) + array(
				'obsess_over_service' => $row['obsess_over_service'],
			);
		}

		return $this->page($query, $services, array(
			'instance_name', 'host_name', 'service_description', 'host_alias',
			'host_address', 'current_state', 'last_check', 'output',
			'last_state_change',
		), array('host_name', 'service_description'));
	}

	public function hostStateCounts($query) {
		$counts = $this->stateCounts('hosts', array(0, 1, 2));

		return array(
			'down'        => $counts[1],
			'unreachable' => $counts[2],
			'up'          => $counts[0],
			'pending'     => $counts[-1],
		);
	}

	public function serviceStateCounts($query) {
		$counts = $this->stateCounts('services', array(0, 1, 2, 3));

		return array(
			'critical' => $counts[2],
			'warning'  => $counts[1],
			'unknown'  => $counts[3],
			'ok'       => $counts[0],
			'pending'  => $counts[-1],
		);
	}

	public function serviceStatesByHost($query, $host_object_id) {
		$name = $this->objectName($host_object_id, 1);

		if ($name === null) {
			return array();
		}

		$rows = $this->client()->fetch('services', array('state', 'has_been_checked'), array(NpcLql::filter('host_name', '=', $name[0])));

		return array_map(function ($row) {
			return array('current_state' => $row['has_been_checked'] ? $row['state'] : -1);
		}, $rows);
	}

	public function hostStateByName($query, $host_name) {
		$rows = $this->client()->fetch('hosts', array('state', 'has_been_checked'), array(NpcLql::filter('name', '=', (string) $host_name)));

		if (!cacti_sizeof($rows)) {
			return '0';
		}

		return $rows[0]['has_been_checked'] ? $rows[0]['state'] : -1;
	}

	public function comments($query, $objecttype = null, $object_id = null, $acknowledgements = null) {
		$lines = array();

		if ($objecttype !== null) {
			$lines[] = NpcLql::filter('type', '=', (int) $objecttype);
		}

		if ($acknowledgements === true) {
			$lines[] = NpcLql::filter('entry_type', '=', 4);
		} elseif ($acknowledgements === false) {
			$lines[] = NpcLql::filter('entry_type', '!=', 4);
		}

		$object = $object_id ? $object_id : $query->id;

		if ($object) {
			$name = $this->objectName($object);

			if ($name === null) {
				$query->numRecords = 0;

				return array();
			}

			$lines[] = NpcLql::filter('host_name', '=', $name[0]);

			if ($name[2] == 2) {
				$lines[] = NpcLql::filter('service_description', '=', $name[1]);
			} else {
				$lines[] = NpcLql::filter('is_service', '=', 0);
			}
		}

		$lines = array_merge($lines, $this->searchFilter($query, array(
			'service_description' => 'service_description',
			'host_name'           => 'host_name',
			'author_name'         => 'author',
			'comment_data'        => 'comment',
		)));

		$rows = $this->commentRows($lines);

		$allowed = array('entry_time', 'author_name', 'comment_data', 'host_name', 'service_description');
		$sort    = in_array($query->sort, $allowed, true) ? $query->sort : 'entry_time';
		$dir     = strtoupper((string) $query->dir) === 'ASC' ? 1 : -1;

		usort($rows, function ($a, $b) use ($sort, $dir) {
			$order = strcmp((string) $a[$sort], (string) $b[$sort]);

			if ($order === 0) {
				$order = $a['internal_comment_id'] <=> $b['internal_comment_id'];
			}

			return $order * $dir;
		});

		$query->numRecords = count($rows);

		return array_slice($rows, $this->offset($query), $this->limit($query));
	}

	public function latestComments($query, array $ids) {
		if (!count($ids)) {
			return array();
		}

		$wanted = array_flip(array_map('intval', $ids));
		$rows   = $this->commentRows(array());
		$latest = array();

		usort($rows, function ($a, $b) {
			return array($b['entry_time'], $b['internal_comment_id']) <=> array($a['entry_time'], $a['internal_comment_id']);
		});

		foreach ($rows as $row) {
			if (!isset($wanted[$row['object_id']])) {
				continue;
			}

			$kind = $row['entry_type'] == 4 ? 'acknowledgement' : 'comment';

			if (!isset($latest[$row['object_id']][$kind])) {
				$latest[$row['object_id']][$kind] = $row['author_name'] . '*|*' . $row['comment_data'];
			}
		}

		return $latest;
	}

	public function downtime($query, $objecttype = null) {
		$lines = array();

		/* The type column of downtimes says whether it is active, not what it is on. */
		if ($objecttype !== null) {
			$lines[] = NpcLql::filter('is_service', '=', (int) $objecttype === 2 ? 1 : 0);
		}

		$rows = $this->client()->fetch('downtimes', array(
			'id', 'type', 'is_service', 'host_name', 'service_description', 'author',
			'comment', 'entry_time', 'start_time', 'end_time', 'fixed', 'duration',
			'triggered_by',
		), $lines);

		$ids      = $this->objectIdsFor($rows);
		$downtime = array();

		foreach ($rows as $row) {
			$downtime[] = array(
				'instance_name'         => '',
				'host_name'             => $row['host_name'],
				'service_description'   => $row['is_service'] ? $row['service_description'] : null,
				'downtime_type'         => $row['is_service'] ? 1 : 2,
				'object_id'             => $ids[$row['host_name'] . "\0" . ($row['is_service'] ? $row['service_description'] : '')] ?? 0,
				'entry_time'            => $this->datetime($row['entry_time']),
				'author_name'           => $row['author'],
				'comment_data'          => $row['comment'],
				'internal_downtime_id'  => $row['id'],
				'triggered_by_id'       => $row['triggered_by'],
				'is_fixed'              => $row['fixed'],
				'duration'              => $row['duration'],
				'scheduled_start_time'  => $this->datetime($row['start_time']),
				'scheduled_end_time'    => $this->datetime($row['end_time']),
				'was_started'           => $row['type'] == 0 ? 1 : 0,
			);
		}

		usort($downtime, function ($a, $b) {
			return array($b['scheduled_start_time'], $b['internal_downtime_id']) <=> array($a['scheduled_start_time'], $a['internal_downtime_id']);
		});

		$query->numRecords = count($downtime);

		return array_slice($downtime, $this->offset($query), $this->limit($query));
	}

	public function logEntries($query) {
		$lines = array_merge(
			array(NpcLql::filter('time', '>=', time() - self::LOG_WINDOW)),
			$this->searchFilter($query, array('logentry_data' => 'message'))
		);

		$rows    = $this->client()->fetch('log', array('time', 'lineno', 'class', 'message'), $lines);
		$entries = array();

		usort($rows, function ($a, $b) {
			return array($b['time'], $b['lineno']) <=> array($a['time'], $a['lineno']);
		});

		foreach ($rows as $row) {
			$entries[] = array(
				'instance_name'   => '',
				'logentry_time'   => $this->datetime($row['time']),
				'entry_time'      => $this->datetime($row['time']),
				'entry_time_usec' => 0,
				'logentry_type'   => $row['class'],
				'logentry_data'   => $row['message'],
			);
		}

		$query->numRecords = count($entries);

		return array_slice($entries, $this->offset($query), $this->limit($query));
	}

	public function processInfo($query) {
		$rows = $this->client()->fetch('status', array(
			'program_version', 'nagios_pid', 'program_start', 'last_command_check',
			'last_log_rotation', 'enable_notifications', 'execute_service_checks',
			'accept_passive_service_checks', 'execute_host_checks',
			'accept_passive_host_checks', 'enable_event_handlers',
			'enable_flap_detection', 'process_performance_data',
			'obsess_over_hosts', 'obsess_over_services',
		));

		if (!cacti_sizeof($rows)) {
			return array();
		}

		$row = $rows[0];

		return array(array(
			'instance_id'                    => 0,
			'status_update_time'             => $this->datetime(time()),
			'program_start_time'             => $this->datetime($row['program_start']),
			'program_end_time'               => $this->datetime(0),
			'is_currently_running'           => 1,
			'process_id'                     => $row['nagios_pid'],
			'last_command_check'             => $this->datetime($row['last_command_check']),
			'last_log_rotation'              => $this->datetime($row['last_log_rotation']),
			'notifications_enabled'          => $row['enable_notifications'],
			'active_service_checks_enabled'  => $row['execute_service_checks'],
			'passive_service_checks_enabled' => $row['accept_passive_service_checks'],
			'active_host_checks_enabled'     => $row['execute_host_checks'],
			'passive_host_checks_enabled'    => $row['accept_passive_host_checks'],
			'event_handlers_enabled'         => $row['enable_event_handlers'],
			'flap_detection_enabled'         => $row['enable_flap_detection'],
			'process_performance_data'       => $row['process_performance_data'],
			'obsess_over_hosts'              => $row['obsess_over_hosts'],
			'obsess_over_services'           => $row['obsess_over_services'],
			'server_time'                    => date('Y-m-d H:i:s'),
			'program_version'                => $row['program_version'],
		));
	}

	public function hostgroups($query) {
		$groups = $this->client()->fetch('hostgroups', array('name', 'alias'));
		$hosts  = $this->client()->fetch('hosts', array('name', 'groups', 'state', 'has_been_checked', 'plugin_output'));

		$groupIds = $this->objectIds(3, array_map(function ($group) {
			return array($group['name'], '');
		}, $groups));

		$hostIds = $this->objectIds(1, array_map(function ($host) {
			return array($host['name'], '');
		}, $hosts));

		$rows = array();

		foreach ($groups as $group) {
			$groupId = $groupIds[$group['name'] . "\0"] ?? 0;

			if ($query->id && (int) $query->id !== $groupId) {
				continue;
			}

			foreach ($hosts as $host) {
				if (!in_array($group['name'], (array) $host['groups'], true)) {
					continue;
				}

				$rows[] = array(
					'instance_name'       => '',
					'hostgroup_name'      => $group['name'],
					'host_object_id'      => $hostIds[$host['name'] . "\0"] ?? 0,
					'current_state'       => $host['has_been_checked'] ? $host['state'] : -1,
					'output'              => $host['plugin_output'],
					'host_name'           => $host['name'],
					'hostgroup_id'        => $groupId,
					'instance_id'         => 0,
					'config_type'         => $query->config_type,
					'hostgroup_object_id' => $groupId,
					'alias'               => $group['alias'],
				);
			}
		}

		usort($rows, function ($a, $b) {
			return array($a['hostgroup_name'], $a['host_name']) <=> array($b['hostgroup_name'], $b['host_name']);
		});

		return $rows;
	}

	public function servicegroups($query) {
		$groups   = $this->client()->fetch('servicegroups', array('name', 'alias'));
		$lines    = $this->searchFilter($query, array(
			'host_name'           => 'host_name',
			'service_description' => 'description',
			'output'              => 'plugin_output',
		));
		$services = $this->client()->fetch('services', array_merge(self::SERVICE_COLUMNS, array('groups')), $lines);

		$groupIds = $this->objectIds(4, array_map(function ($group) {
			return array($group['name'], '');
		}, $groups));

		$serviceIds = $this->objectIds(2, array_map(function ($service) {
			return array($service['host_name'], $service['description']);
		}, $services));

		$rows = array();

		foreach ($groups as $group) {
			$groupId = $groupIds[$group['name'] . "\0"] ?? 0;

			if ($query->id && (int) $query->id !== $groupId) {
				continue;
			}

			foreach ($services as $service) {
				if (!in_array($group['name'], (array) $service['groups'], true)) {
					continue;
				}

				$rows[] = array(
					'instance_name'          => '',
					'servicegroup_name'      => $group['name'],
					'host_name'              => $service['host_name'],
					'service_description'    => $service['description'],
					'service_object_id'      => $serviceIds[$service['host_name'] . "\0" . $service['description']] ?? 0,
				) + $this->statusFields($service) + array(
					'servicegroup_id'        => $groupId,
					'instance_id'            => 0,
					'config_type'            => $query->config_type,
					'servicegroup_object_id' => $groupId,
					'alias'                  => $group['alias'],
				);
			}
		}

		usort($rows, function ($a, $b) {
			return array($a['servicegroup_name'], $a['host_name'], $a['service_description']) <=> array($b['servicegroup_name'], $b['host_name'], $b['service_description']);
		});

		return $rows;
	}

	public function commandSetupError() {
		if (npc_livestatus_parse_address($this->address) === null) {
			return __('The Livestatus address must be set under console->Settings->NPC', 'npc');
		}

		return null;
	}

	public function sendCommand($command) {
		try {
			$this->client()->command($command);
		} catch (NpcLivestatusException $e) {
			cacti_log('ERROR: NPC Livestatus command failed: ' . $e->getMessage(), false, 'NPC');

			return __('The command could not be sent to Livestatus. The Cacti log has the details.', 'npc');
		}

		return true;
	}

	/**
	 * Object ids for names, adding an npc_objects row for a name that has
	 * none yet. The lowest id of a name wins, so two requests that add the
	 * same name at once still agree on one id.
	 *
	 * @param int   $objecttype 1 host, 2 service, 3 hostgroup, 4 servicegroup
	 * @param array $names      Pairs of name1 and name2 ('' for hosts and groups)
	 *
	 * @return array Ids keyed "name1\0name2"
	 */
	public function objectIds($objecttype, array $names) {
		$keys = array();

		foreach ($names as $name) {
			/* npc_objects keeps 128 characters of a name */
			if (strlen($name[0]) <= 128 && strlen($name[1]) <= 128) {
				$keys[$name[0] . "\0" . $name[1]] = $name;
			}
		}

		if (!count($keys)) {
			return array();
		}

		$ids = $this->lookupIds($objecttype, $keys);

		$missing = array_diff_key($keys, $ids);

		if (count($missing)) {
			foreach ($missing as $name) {
				db_execute_prepared('INSERT INTO npc_objects (instance_id, objecttype_id, name1, name2, is_active) VALUES (0, ?, ?, ?, 1)',
					array($objecttype, $name[0], $name[1]));
			}

			$ids = $this->lookupIds($objecttype, $keys);
		}

		return $ids;
	}

	/**
	 * The names and type of an object id.
	 *
	 * @param int      $id
	 * @param int|null $objecttype Only an object of this type
	 *
	 * @return array|null array(name1, name2, objecttype)
	 */
	public function objectName($id, $objecttype = null) {
		$row = db_fetch_row_prepared('SELECT objecttype_id, name1, name2 FROM npc_objects WHERE object_id = ?', array((int) $id));

		if (!cacti_sizeof($row) || ($objecttype !== null && (int) $row['objecttype_id'] !== (int) $objecttype)) {
			return null;
		}

		return array($row['name1'], (string) $row['name2'], (int) $row['objecttype_id']);
	}

	private function lookupIds($objecttype, array $keys) {
		$first = array_unique(array_column($keys, 0));
		$ids   = array();

		foreach (array_chunk($first, 500) as $chunk) {
			$rows = db_fetch_assoc_prepared('SELECT name1, COALESCE(name2, \'\') AS name2, MIN(object_id) AS object_id
				FROM npc_objects
				WHERE objecttype_id = ? AND name1 IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
				GROUP BY name1, COALESCE(name2, \'\')',
				array_merge(array($objecttype), $chunk));

			foreach ($rows as $row) {
				$key = $row['name1'] . "\0" . $row['name2'];

				/* The comparison in SQL ignores case; the keys do not. */
				if (isset($keys[$key])) {
					$ids[$key] = (int) $row['object_id'];
				}
			}
		}

		return $ids;
	}

	/**
	 * The ids of the hosts and services rows from the comments or downtimes
	 * table refer to, keyed "host\0service" ("host\0" for a host).
	 */
	private function objectIdsFor(array $rows) {
		$hosts    = array();
		$services = array();

		foreach ($rows as $row) {
			if ($row['is_service']) {
				$services[] = array($row['host_name'], $row['service_description']);
			} else {
				$hosts[] = array($row['host_name'], '');
			}
		}

		return $this->objectIds(1, $hosts) + $this->objectIds(2, $services);
	}

	private function commentRows(array $lines) {
		$rows = $this->client()->fetch('comments', array(
			'id', 'type', 'is_service', 'host_name', 'service_description', 'author',
			'comment', 'entry_time', 'entry_type', 'persistent', 'source', 'expires',
			'expire_time', 'host_icon_image', 'host_icon_image_alt',
		), $lines);

		$ids      = $this->objectIdsFor($rows);
		$comments = array();

		foreach ($rows as $row) {
			$comments[] = array(
				'instance_name'       => '',
				'host_name'           => $row['host_name'],
				'service_description' => $row['is_service'] ? $row['service_description'] : null,
				'comment_type'        => $row['type'],
				'entry_type'          => $row['entry_type'],
				'object_id'           => $ids[$row['host_name'] . "\0" . ($row['is_service'] ? $row['service_description'] : '')] ?? 0,
				'comment_time'        => $this->datetime($row['entry_time']),
				'entry_time'          => $this->datetime($row['entry_time']),
				'internal_comment_id' => $row['id'],
				'author_name'         => $row['author'],
				'comment_data'        => $row['comment'],
				'is_persistent'       => $row['persistent'],
				'comment_source'      => $row['source'],
				'expires'             => $row['expires'],
				'expiration_time'     => $this->datetime($row['expire_time']),
				'host_icon_image'     => $row['host_icon_image'],
				'host_icon_image_alt' => $row['host_icon_image_alt'],
			);
		}

		return $comments;
	}

	/**
	 * The status fields hosts and services share, in the NDO shape.
	 */
	private function statusFields(array $row) {
		return array(
			'output'                        => $row['plugin_output'],
			'long_output'                   => $row['long_plugin_output'],
			'perfdata'                      => $row['perf_data'],
			'current_state'                 => $row['has_been_checked'] ? $row['state'] : -1,
			'has_been_checked'              => $row['has_been_checked'],
			'state_type'                    => $row['state_type'],
			'current_check_attempt'         => $row['current_attempt'],
			'max_check_attempts'            => $row['max_check_attempts'],
			'last_check'                    => $this->datetime($row['last_check']),
			'next_check'                    => $this->datetime($row['next_check']),
			'last_state_change'             => $this->datetime($row['last_state_change']),
			'problem_has_been_acknowledged' => $row['acknowledged'],
			'acknowledgement_type'          => $row['acknowledgement_type'],
			'scheduled_downtime_depth'      => $row['scheduled_downtime_depth'],
			'is_flapping'                   => $row['is_flapping'],
			'percent_state_change'          => $row['percent_state_change'],
			'latency'                       => $row['latency'],
			'execution_time'                => $row['execution_time'],
			'notifications_enabled'         => $row['notifications_enabled'],
			'active_checks_enabled'         => $row['active_checks_enabled'],
			'passive_checks_enabled'        => $row['accept_passive_checks'],
			'event_handler_enabled'         => $row['event_handler_enabled'],
			'flap_detection_enabled'        => $row['flap_detection_enabled'],
			'process_performance_data'      => $row['process_performance_data'],
			'check_command'                 => $row['check_command'],
			'event_handler'                 => $row['event_handler'],
		);
	}

	/**
	 * Filter lines for a state name of Controller::$stringToState. Unchecked
	 * objects are pending (-1) whatever their state column says.
	 */
	public function stateFilter($state, $type, array $map) {
		$states = array_map('intval', explode(',', $map[$state] ?? $map['any']));
		$all    = $type === 'host' ? array(-1, 0, 1, 2) : array(-1, 0, 1, 2, 3);

		if (!count(array_diff($all, $states))) {
			return array();
		}

		$checked = array_values(array_diff($states, array(-1)));
		$lines   = array();

		if (count($checked)) {
			$lines[] = NpcLql::filter('has_been_checked', '=', 1);

			foreach ($checked as $value) {
				$lines[] = NpcLql::filter('state', '=', $value);
			}

			if (count($checked) > 1) {
				$lines[] = NpcLql::header('Or', count($checked));
			}

			$lines[] = NpcLql::header('And', 2);
		}

		if (in_array(-1, $states, true)) {
			$lines[] = NpcLql::filter('has_been_checked', '=', 0);

			if (count($checked)) {
				$lines[] = NpcLql::header('Or', 2);
			}
		}

		return $lines;
	}

	/**
	 * Filter lines for the request's search: a case-insensitive substring
	 * match on each requested field, any of which may match.
	 */
	public function searchFilter($query, array $fieldMap) {
		if (!$query->searchString) {
			return array();
		}

		$fields = json_decode(stripslashes((string) $query->searchFields));

		if (!is_array($fields)) {
			return array();
		}

		$pattern = preg_replace('/[\\\\.^$|?*+()\[\]{}]/', '\\\\$0', (string) $query->searchString);
		$lines   = array();

		foreach ($fields as $field) {
			if (is_string($field) && isset($fieldMap[$field])) {
				$lines[] = NpcLql::filter($fieldMap[$field], '~~', $pattern);
			}
		}

		if (count($lines) > 1) {
			$lines[] = NpcLql::header('Or', count($lines));
		}

		return $lines;
	}

	/**
	 * Count objects per state with one Stats query.
	 */
	private function stateCounts($table, array $states) {
		$lines = array(NpcLql::stats('has_been_checked', '=', 0));

		foreach ($states as $state) {
			$lines[] = NpcLql::stats('has_been_checked', '=', 1);
			$lines[] = NpcLql::stats('state', '=', $state);
			$lines[] = NpcLql::header('StatsAnd', 2);
		}

		$rows   = $this->client()->query(NpcLql::get($table, array(), $lines));
		$values = isset($rows[0]) && is_array($rows[0]) ? $rows[0] : array();

		if (count($values) !== count($states) + 1) {
			throw new NpcLivestatusException('Livestatus sent an unexpected count');
		}

		$counts = array(-1 => (int) $values[0]);

		foreach ($states as $i => $state) {
			$counts[$state] = (int) $values[$i + 1];
		}

		return $counts;
	}

	/**
	 * The mapped Cacti graph of each object id.
	 */
	private function graphs($table, $column, array $ids) {
		if (!count($ids)) {
			return array();
		}

		$ids  = array_values(array_unique($ids));
		$rows = db_fetch_assoc_prepared('SELECT ' . $column . ' AS id, local_graph_id
			FROM ' . $table . '
			WHERE ' . $column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
			$ids);

		$graphs = array();

		foreach ($rows as $row) {
			$graphs[(int) $row['id']] = $row['local_graph_id'];
		}

		return $graphs;
	}

	/**
	 * Sort and cut a listing to the request's page. Livestatus answers in its
	 * own order and has no offset, so this happens here.
	 */
	private function page($query, array $rows, array $sorts, array $default) {
		$keys = in_array($query->sort, $sorts, true) ? array($query->sort) : $default;
		$dir  = in_array($query->sort, $sorts, true) && $query->dir === 'DESC' ? -1 : 1;

		usort($rows, function ($a, $b) use ($keys, $dir) {
			foreach ($keys as $key) {
				$order = is_numeric($a[$key]) && is_numeric($b[$key]) ? $a[$key] <=> $b[$key] : strcasecmp((string) $a[$key], (string) $b[$key]);

				if ($order !== 0) {
					return $order * $dir;
				}
			}

			return 0;
		});

		$query->numRecords = count($rows);

		return array_slice($rows, $this->offset($query), $this->limit($query));
	}

	private function limit($query) {
		return max(1, (int) $query->limit);
	}

	private function offset($query) {
		return max(0, ((int) $query->currentPage - 1) * $this->limit($query));
	}

	/**
	 * A Livestatus time as NDOUtils stores it.
	 */
	private function datetime($time) {
		return (int) $time > 0 ? date('Y-m-d H:i:s', (int) $time) : '0000-00-00 00:00:00';
	}
}
