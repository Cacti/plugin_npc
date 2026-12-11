<?php
/* ex: set tabstop=4 expandtab: */
/**
 * Nagios controller class
 *
 * This is the access point to various tables used to
 * access Nagios application data.
 *
 *
 * @filesource
 * @author              Billy Gunn <billy@gunn.org>
 * @copyright           Copyright (c) 2007
 * @link                http://trac2.assembla.com/npc
 * @package             npc
 * @subpackage          npc.controllers
 * @since               NPC 2.0
 * @version             $Id$
 */

require_once('plugins/npc/nagioscmd.php');

/**
 * Nagios controller class
 *
 * This is the access point to various tables used to
 * access data specific to an entire Nagios install.
 * This includes the Nagios process, check performance,
 * and other Nagios statistics.
 *
 * @package     npc
 * @subpackage  npc.controllers
 */
class NpcNagiosController extends Controller {
	/**
	 * The commands the host and service screens send. The NPC Global Commands
	 * realm allows these; every other Nagios command, such as program
	 * shutdown, passive check results or changing check commands and event
	 * handlers, also needs the NPC Program Commands realm.
	 *
	 * @var array
	 */
	var $screenCommands = array(
		'ACKNOWLEDGE_HOST_PROBLEM', 'ACKNOWLEDGE_SVC_PROBLEM',
		'ADD_HOST_COMMENT', 'ADD_SVC_COMMENT',
		'DEL_HOST_COMMENT', 'DEL_SVC_COMMENT',
		'DEL_ALL_HOST_COMMENTS', 'DEL_ALL_SVC_COMMENTS',
		'SCHEDULE_HOST_DOWNTIME', 'SCHEDULE_SVC_DOWNTIME',
		'SCHEDULE_HOST_CHECK', 'SCHEDULE_SVC_CHECK',
		'SCHEDULE_FORCED_HOST_CHECK', 'SCHEDULE_FORCED_SVC_CHECK',
		'ENABLE_HOST_NOTIFICATIONS', 'DISABLE_HOST_NOTIFICATIONS',
		'ENABLE_SVC_NOTIFICATIONS', 'DISABLE_SVC_NOTIFICATIONS',
	);

	/**
	 * getProgramStatus
	 *
	 * Fetches the npc_programstatus
	 *
	 * @return string   json output
	 */
	function getProgramStatus() {
		return($this->jsonOutput(npc_backend()->processInfo($this)));
	}

	/**
	 * getProcessInfoGrid
	 *
	 * Gets and formats Nagios process state information
	 *
	 * @return string   json output
	 */
	function getProcessInfoGrid() {
		$fields = array(
			'program_version',
			'instance_id',
			'process_id',
			'status_update_time',
			'program_start_time',
			'program_end_time',
			//'is_currently_running',
			'last_command_check',
			'last_log_rotation',
			'notifications_enabled',
			'active_service_checks_enabled',
			'passive_service_checks_enabled',
			'active_host_checks_enabled',
			'passive_host_checks_enabled',
			'event_handlers_enabled',
			'flap_detection_enabled',
			'process_performance_data',
			'obsess_over_hosts',
			'obsess_over_services'
		);

		$results = npc_backend()->processInfo($this);

		$x = 0;
		foreach ($fields as $key) {
			$output[$x] = array('name' => $this->columnAlias[$key], 'value' => $this->formatProcessInfo($key, $results[0]));
			$x++;
		}

		return($this->jsonOutput($output));
	}

	/**
	 * processInfo
	 *
	 * Gets and formats Nagios process state information
	 *
	 * @return string   json output
	 */
	function processInfo() {
		$results = db_fetch_assoc_prepared('SELECT ps.*
			FROM npc_programstatus ps', array());

		if (cacti_sizeof($results)) {
			$version = db_fetch_assoc_prepared('SELECT p.instance_id, p.program_version, MAX(p.processevent_id) AS max_id
				FROM npc_processevents p
				WHERE p.instance_id = ?
				GROUP BY p.program_version',
				array($results[0]['instance_id']));

			$results[0]['server_time'] = date('Y-m-d H:i:s');
			if (isset($version[0])) {
				$results[0]['program_version'] = $version[0]['program_version'];
			} else {
				$results[0]['program_version'] = 'unknown';
			}
		}

		return($results);
	}

	/**
	 * command
	 *
	 * Creates a nagios command object passing in command
	 * arguments from the client.
	 *
	 * @param  array    $params - The command and parameters
	 * @return string
	 */
	function command($params) {
		/* Get the passed command */
		$cmd = isset($params['command']) && is_string($params['command']) ? $params['command'] : '';

		$nagios = new NagiosCmd;
		$args = array();

		/* Check that the user has permission to execute the command */
		if (!api_plugin_user_realm_auth('npc1.php')) {
			$response = array('success' => false, 'msg' => __('You do not have permission to execute this command.', 'npc'));
			return(json_encode($response));
		}

		/* Do some sanity checking */

		if (!read_config_option('npc_nagios_commands')) {
			$response = array('success' => false, 'msg' => __('Remote Commands must be enabled under console->Settings->NPC', 'npc'));
			return(json_encode($response));
        }

		/* The command file for NDO, the Livestatus socket for Livestatus */
		$backend = npc_backend();
		$error   = $backend->commandSetupError();

		if ($error !== null) {
			$response = array('success' => false, 'msg' => $error);
			return(json_encode($response));
		}

		/* Get the command definition */
		$commandDef = $nagios->getCommands($cmd);

		/* A known command the screens do not send needs the program command realm */
		if ($cmd !== '' && array_key_exists($cmd, $nagios->getCommands()) && !in_array($cmd, $this->screenCommands, true) && !api_plugin_user_realm_auth('npc2.php')) {
			$response = array('success' => false, 'msg' => __('You do not have permission to execute this command.', 'npc'));
			return(json_encode($response));
		}

		/* Comments, acknowledgements and downtime carry the name of the user who sends them */
		if (isset($commandDef['author']) && isset($_SESSION['sess_user_id'])) {
			$params['author'] = (string) db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', array($_SESSION['sess_user_id']));
		}

		/* Build the args array */
		foreach ($commandDef as $k => $v) {
			if (isset($params[$k])) {
				$value = $params[$k];

				/* Checkboxes come as a string of either "true" or "false"; only flags
				   are converted, never text such as an author or a host name. */
				if (($v['type'] ?? '') === 'boolean') {
					if ($value == 'true') {
						$value = 1;
					}

					if ($value == 'false') {
						$value = 0;
					}
				}

				if ($k == 'comment') {
					$value = str_replace(array("\r", "\n"), '<br />', $value);
					$value = str_replace("&nbsp;", ' ', $value);
					$value = str_replace(";", ' ', $value);
				}

				$args[$k] = $value;
			}
		}

		/* Build the command string */
        if (!$nagios->setCommand($cmd, $args)) {
			$response = array('success' => false, 'msg' => $nagios->message);
			return(json_encode($response));
		}

		/* Execute the command */
		$sent = $backend->sendCommand(rtrim($nagios->getCommand(), "\n"));

		if ($sent !== true) {
			$response = array('success' => false, 'msg' => $sent);
			return(json_encode($response));
		}

		/* Some forms require extra business logic */
		if ($cmd == "SCHEDULE_HOSTGROUP_SVC_DOWNTIME" && isset($params['hosts']) && $params['hosts'] === 'true') {
			$cmd = 'SCHEDULE_HOSTGROUP_HOST_DOWNTIME';
			$nagios->setCommand($cmd, $args);
			$backend->sendCommand(rtrim($nagios->getCommand(), "\n"));
		}

		return(json_encode(array('success' => true)));
	}

	/**
	 * checkPerf
	 *
	 * Returns a summary of service and host check performance
	 *
	 * @return string   json output
	 */
	function checkPerf($params) {
		if (isset($params['resolution'])) {
			$resolution = $params['resolution'];
		} else {
			$resolution = 7;
		}

		$hostPerf = db_fetch_assoc_prepared('SELECT
				ROUND(MIN(hc.execution_time), 3) AS min_execution,
				ROUND(MAX(hc.execution_time), 3) AS max_execution,
				ROUND(AVG(hc.execution_time), 3) AS avg_execution,
				ROUND(MIN(hc.latency), 3) AS min_latency,
				ROUND(MAX(hc.latency), 3) AS max_latency,
				ROUND(AVG(hc.latency), 3) AS avg_latency
			FROM npc_hostchecks hc, npc_hosts h, npc_objects o
			WHERE hc.host_object_id = o.object_id
				AND o.is_active = 1
				AND hc.start_time > DATE_SUB(NOW(), INTERVAL ? DAY)
				AND hc.host_object_id = h.host_object_id
				AND h.active_checks_enabled = 1',
			array($resolution));

		$servicePerf = db_fetch_assoc_prepared('SELECT
				ROUND(MIN(sc.execution_time), 3) AS min_execution,
				ROUND(MAX(sc.execution_time), 3) AS max_execution,
				ROUND(AVG(sc.execution_time), 3) AS avg_execution,
				ROUND(MIN(sc.latency), 3) AS min_latency,
				ROUND(MAX(sc.latency), 3) AS max_latency,
				ROUND(AVG(sc.latency), 3) AS avg_latency
			FROM npc_servicechecks sc, npc_services s, npc_objects o
			WHERE sc.service_object_id = o.object_id
				AND o.is_active = 1
				AND sc.start_time > DATE_SUB(NOW(), INTERVAL ? DAY)
				AND sc.service_object_id = s.service_object_id
				AND s.active_checks_enabled = 1',
			array($resolution));

		$output = array(
			array_merge(array('name' => __('Service Check Execution Time', 'npc')), array_slice($servicePerf[0], 0, 3)),
			array_merge(array('name' => __('Service Check Latency', 'npc')), array_slice($servicePerf[0], 3)),
			array_merge(array('name' => __('Host Check Execution Time', 'npc')), array_slice($hostPerf[0], 0, 3)),
			array_merge(array('name' => __('Host Check Latency', 'npc')), array_slice($hostPerf[0], 3))
		);

		for ($i = 0; $i < count($output); $i++) {
			foreach ($output[$i] as $key => $value) {
				$newKey = preg_replace('/(_\S+)/', '', $key);
				unset($output[$i][$key]);
				$output[$i][$newKey] = $value;
			}
		}

		return($this->jsonOutput($output));
	}

	/**
	 * formatProcessInfo
	 *
	 * Formats the process info results for display.
	 *
	 * @return string   The formatted results
	 */
	function formatProcessInfo($key, $results) {
		$return = $results[$key];

		$toggle = array(
			'notifications_enabled',
			'active_service_checks_enabled',
			'passive_service_checks_enabled',
			'active_host_checks_enabled',
			'passive_host_checks_enabled',
			'event_handlers_enabled',
			'obsess_over_services',
			'obsess_over_hosts',
			'flap_detection_enabled',
			'process_performance_data'
		);

		if (in_array($key, $toggle, true)) {
			$return = $results[$key] ? __('Yes', 'npc') : __('No', 'npc');
		}

		if ($key == 'program_start_time' || $key == 'status_update_time' || $key == 'last_command_check' || $key == 'last_log_rotation' || $key == 'program_end_time') {
			$format = read_config_option('npc_date_format') . ' ' . read_config_option('npc_time_format');
			$date = date($format, strtotime($results[$key]));

			if (preg_match("/1969/", $date)) {
				return('NA');
			}

			return($date);
        }

		if ($return == '' || !$return) {
			$return = 'NA';
		}

		return($return);
    }
}
