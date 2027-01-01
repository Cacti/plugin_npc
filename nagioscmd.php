<?php
/**
 * Nagios command class
 *
 * An object oriented interface for submitting Nagios
 * commands via the Nagios command file.
 *
 * @filesource
 * @author              Billy Gunn <billy@gunn.org>
 * @copyright           Copyright (c) 2007
 * @link                http://trac2.assembla.com/npc
 * @package             npc
 * @since               NPC 2.0
 * @version             $Id$
 */

require_once('include/auth.php');

/**
 * Nagios command class
 *
 * An object oriented interface for submitting Nagios
 * commands via the Nagios command file.
 *
 * Attempts to check commands for accuracy and completeness
 * prior to submitting. For a full list of commands and parameters see:
 * http://www.nagios.org/developerinfo/externalcommands/commandlist.php
 *
 * @package     npc
 */
class NagiosCmd {
    /**
     * The status message from the last action
     *
     * @var string
     * @access public
     */
    var $message = null;

    /**
     * The current command string
     *
     * The preferred way to set this is using setCommand.
     * setCommand has a simple interface and validates
     * all the parameters. On success $command is set
     * with a properly formatted string.
     *
     * You can set the command string directly by
     * accessing this property.
     *
     * @var string
     * @access public
     */
    var $command = null;

    /**
     * The full path to the Nagios command file
     *
     * @var string
     * @access public
     */
    private $commandFile = null;

    /**
     * A list of the commands and their required attributes
     *
     * @var array
     * @access private
     */
    private $commands = array(
		'ACKNOWLEDGE_HOST_PROBLEM' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'sticky' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'notify' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'persistent' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ACKNOWLEDGE_SVC_PROBLEM' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'sticky' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'notify' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'persistent' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ADD_HOST_COMMENT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'persistent' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ADD_SVC_COMMENT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'persistent' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'CHANGE_CONTACT_HOST_NOTIFICATION_TIMEPERIOD' => array(
			'contact_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'notification_timeperiod' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'CHANGE_CONTACT_MODATTR' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'value' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_CONTACT_MODHATTR' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'value' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_CONTACT_MODSATTR' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'value' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_CONTACT_SVC_NOTIFICATION_TIMEPERIOD' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'notification_timeperiod' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'CHANGE_CUSTOM_CONTACT_VAR' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varname' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varvalue' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_CUSTOM_HOST_VAR' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varname' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varvalue' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_CUSTOM_SVC_VAR' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varname' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'varvalue' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_GLOBAL_HOST_EVENT_HANDLER' => array(
			'event_handler_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_GLOBAL_SVC_EVENT_HANDLER' => array(
			'event_handler_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_HOST_CHECK_COMMAND' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_HOST_CHECK_TIMEPERIOD' => array(),

 		'CHANGE_HOST_EVENT_HANDLER' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'event_handler_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_HOST_MODATTR' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'value' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_MAX_HOST_CHECK_ATTEMPTS' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_attempts' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_MAX_SVC_CHECK_ATTEMPTS' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_attempts' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_NORMAL_HOST_CHECK_INTERVAL' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_interval' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_NORMAL_SVC_CHECK_INTERVAL' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_interval' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

        /* FIXME I think documentation is incorrect for this command
         * http://www.nagios.org/developerinfo/externalcommands/commandinfo.php?command_id=136
         * parameters listed as <host_name>;<service_description>;<check_interval>
         * example shows: CHANGE_RETRY_HOST_CHECK_INTERVAL;host1;5\n" $now > $commandfile
         * which should be command;<host_name>;<check_interval> (no service_description)
		*/
 		'CHANGE_RETRY_HOST_CHECK_INTERVAL' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_interval' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_RETRY_SVC_CHECK_INTERVAL' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_interval' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_SVC_CHECK_COMMAND' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_SVC_CHECK_TIMEPERIOD' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'check_timeperiod' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_SVC_EVENT_HANDLER' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'event_handler_command' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'CHANGE_SVC_MODATTR' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'value' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'CHANGE_SVC_NOTIFICATION_TIMEPERIOD' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'notification_timeperiod' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DELAY_HOST_NOTIFICATION' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'notification_time' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'DELAY_SVC_NOTIFICATION' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'notification_time' => array(
        		'required' => true,
        		'type' => 'integer'
			)
		),

 		'DEL_ALL_HOST_COMMENTS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DEL_ALL_SVC_COMMENTS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DEL_HOST_COMMENT' => array(
			'comment_id' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

 		'DEL_HOST_DOWNTIME' => array(
			'downtime_id' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

 		'DEL_SVC_COMMENT' => array(
			'comment_id' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

 		'DEL_SVC_DOWNTIME' => array(
			'downtime_id' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

 		'DISABLE_ALL_NOTIFICATIONS_BEYOND_HOST' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_CONTACTGROUP_HOST_NOTIFICATIONS' => array(
			'contactgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_CONTACTGROUP_SVC_NOTIFICATIONS' => array(
			'contactgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_CONTACT_HOST_NOTIFICATIONS' => array(
			'contact_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_CONTACT_SVC_NOTIFICATIONS' => array(
			'contact_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_EVENT_HANDLERS' => array(),
 		'DISABLE_FAILURE_PREDICTION' => array(),
 		'DISABLE_FLAP_DETECTION' => array(),

 		'DISABLE_HOSTGROUP_HOST_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOSTGROUP_HOST_NOTIFICATIONS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOSTGROUP_PASSIVE_HOST_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOSTGROUP_PASSIVE_SVC_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOSTGROUP_SVC_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOSTGROUP_SVC_NOTIFICATIONS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_AND_CHILD_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_EVENT_HANDLER' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_FLAP_DETECTION' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_FRESHNESS_CHECKS' => array(),

 		'DISABLE_HOST_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_SVC_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_HOST_SVC_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_NOTIFICATIONS' => array(),

 		'DISABLE_PASSIVE_HOST_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_PASSIVE_SVC_CHECKS' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DISABLE_PERFORMANCE_DATA' => array(),

 		'DISABLE_SERVICEGROUP_HOST_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICEGROUP_HOST_NOTIFICATIONS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICEGROUP_PASSIVE_HOST_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICEGROUP_PASSIVE_SVC_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICEGROUP_SVC_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICEGROUP_SVC_NOTIFICATIONS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'DISABLE_SERVICE_FLAP_DETECTION' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DISABLE_SERVICE_FRESHNESS_CHECKS' => array(),

 		'DISABLE_SVC_CHECK' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DISABLE_SVC_EVENT_HANDLER' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DISABLE_SVC_FLAP_DETECTION' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'DISABLE_SVC_NOTIFICATIONS' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'ENABLE_ALL_NOTIFICATIONS_BEYOND_HOST' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'ENABLE_CONTACTGROUP_HOST_NOTIFICATIONS' => array(
			'contactgroup_name' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'ENABLE_CONTACTGROUP_SVC_NOTIFICATIONS' => array(
			'contactgroup_name' => array(
        		'required' => true,
        		'type' => 'string')
		),

 		'ENABLE_CONTACT_HOST_NOTIFICATIONS' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'ENABLE_CONTACT_SVC_NOTIFICATIONS' => array(
			'contact_name' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

 		'ENABLE_EVENT_HANDLERS' => array(),
 		'ENABLE_FAILURE_PREDICTION' => array(),
 		'ENABLE_FLAP_DETECTION' => array(),

 		'ENABLE_HOSTGROUP_HOST_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOSTGROUP_HOST_NOTIFICATIONS' => array(
		'hostgroup_name' => array(
			'required' => true,
			'type' => 'string')
		),

 		'ENABLE_HOSTGROUP_PASSIVE_HOST_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOSTGROUP_PASSIVE_SVC_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOSTGROUP_SVC_CHECKS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOSTGROUP_SVC_NOTIFICATIONS' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_AND_CHILD_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_EVENT_HANDLER' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_FLAP_DETECTION' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_FRESHNESS_CHECKS' => array(),

 		'ENABLE_HOST_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_SVC_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_HOST_SVC_NOTIFICATIONS' => array(
		'host_name' => array(
			'required' => true,
			'type' => 'string')
		),

 		'ENABLE_NOTIFICATIONS' => array(),

 		'ENABLE_PASSIVE_HOST_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

 		'ENABLE_PASSIVE_SVC_CHECKS' => array(
			'host_name' => array(
        		'required' => true,
        		'type' => 'string'
			),
			'service_description' => array(
        		'required' => true,
        		'type' => 'string'
			)
		),

		'ENABLE_PERFORMANCE_DATA' => array(),

		'ENABLE_SERVICEGROUP_HOST_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICEGROUP_HOST_NOTIFICATIONS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICEGROUP_PASSIVE_HOST_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICEGROUP_PASSIVE_SVC_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICEGROUP_SVC_CHECKS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICEGROUP_SVC_NOTIFICATIONS' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SERVICE_FRESHNESS_CHECKS' => array(),

		'ENABLE_SVC_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SVC_EVENT_HANDLER' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SVC_FLAP_DETECTION' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'ENABLE_SVC_NOTIFICATIONS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'PROCESS_HOST_CHECK_RESULT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'status_code' => array(
				'required' => true,
				'type' => 'integer'
			),
			'plugin_output' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'PROCESS_SERVICE_CHECK_RESULT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'return_code' => array(
				'required' => true,
				'type' => 'integer'
			),
			'plugin_output' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'READ_STATE_INFORMATION' => array(),

		'REMOVE_HOST_ACKNOWLEDGEMENT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'REMOVE_SVC_ACKNOWLEDGEMENT' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'RESTART_PROGRAM' => array(),
		'SAVE_STATE_INFORMATION' => array(),

		'SCHEDULE_AND_PROPAGATE_HOST_DOWNTIME' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_AND_PROPAGATE_TRIGGERED_HOST_DOWNTIME' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_FORCED_HOST_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_FORCED_HOST_SVC_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_FORCED_SVC_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_HOSTGROUP_HOST_DOWNTIME' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_HOSTGROUP_SVC_DOWNTIME' => array(
			'hostgroup_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_HOST_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_HOST_DOWNTIME' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_HOST_SVC_CHECKS' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_HOST_SVC_DOWNTIME' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_SERVICEGROUP_HOST_DOWNTIME' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_SERVICEGROUP_SVC_DOWNTIME' => array(
			'servicegroup_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SCHEDULE_SVC_CHECK' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'check_time' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SCHEDULE_SVC_DOWNTIME' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'start_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'end_time' => array(
				'required' => true,
				'type' => 'integer'
			),
			'fixed' => array(
				'required' => true,
				'type' => 'boolean'
			),
			'trigger_id' => array(
				'required' => true,
				'type' => 'integer'
			),
			'duration' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SEND_CUSTOM_HOST_NOTIFICATION' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'options' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SEND_CUSTOM_SVC_NOTIFICATION' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'options' => array(
				'required' => true,
				'type' => 'integer'
			),
			'author' => array(
				'required' => true,
				'type' => 'string'
			),
			'comment' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'SET_HOST_NOTIFICATION_NUMBER' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'notification_number' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SET_SVC_NOTIFICATION_NUMBER' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			),
			'notification_number' => array(
				'required' => true,
				'type' => 'integer'
			)
		),

		'SHUTDOWN_PROGRAM' => array(),
		'START_ACCEPTING_PASSIVE_HOST_CHECKS' => array(),
		'START_ACCEPTING_PASSIVE_SVC_CHECKS' => array(),
		'START_EXECUTING_HOST_CHECKS' => array(),
		'START_EXECUTING_SVC_CHECKS' => array(),
		'START_OBSESSING_OVER_HOST' => array(
			'host_name' => array(
			'required' => true,
			'type' => 'string')
		),

		'START_OBSESSING_OVER_HOST_CHECKS' => array(),
		'START_OBSESSING_OVER_SVC' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'START_OBSESSING_OVER_SVC_CHECKS' => array(),
		'STOP_ACCEPTING_PASSIVE_HOST_CHECKS' => array(),
		'STOP_ACCEPTING_PASSIVE_SVC_CHECKS' => array(),
		'STOP_EXECUTING_HOST_CHECKS' => array(),
		'STOP_EXECUTING_SVC_CHECKS' => array(),
		'STOP_OBSESSING_OVER_HOST' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'STOP_OBSESSING_OVER_HOST_CHECKS' => array(),
		'STOP_OBSESSING_OVER_SVC' => array(
			'host_name' => array(
				'required' => true,
				'type' => 'string'
			),
			'service_description' => array(
				'required' => true,
				'type' => 'string'
			)
		),

		'STOP_OBSESSING_OVER_SVC_CHECKS' => array(),
    );

    /**
     * getCommand
     *
     * An accessor method to return var $command
     *
     * @return string
     */
    function getCommand() {
        return($this->command);
    }

    /**
     * getCommands
     *
     * An accessor method to return var $commands
     *
     * @return array
     */
    function getCommands($cmd=null) {
        if ($cmd) {
            return(isset($this->commands[$cmd]) ? $this->commands[$cmd] : array());
        }
        return($this->commands);
    }

    /**
     * getMessage
     *
     * An accessor method to return var $message
     *
     * @return array
     */
    function getMessage() {
        return($this->message);
    }

    /**
     * getCommandFile
     *
     * An accessor method to return var $commandFile
     *
     * @return string
     */
    function getCommandFile() {
        return($this->commandFile);
    }

    /**
     * setCommandFile
     *
     * A simple setter method to set var $commandFile.
     *
     * @return boolean
     */
    function setCommandFile($file) {
        if (!file_exists($file)) {
            cacti_log('ERROR: NPC Nagios command file ' . $file . ' does not exist', false, 'NPC');
            $this->message = __('The Nagios command file does not exist. The Cacti log names the path.', 'npc');
            return(false);
        }

        if (!is_writable($file) || !is_readable($file)) {
            cacti_log('ERROR: NPC Nagios command file ' . $file . ' is not readable and writable by the web server user', false, 'NPC');
            $this->message = __('The Nagios command file must be readable and writable by the web server user. The Cacti log names the path.', 'npc');
            return(false);
        }

        $this->commandFile = $file;
        return(true);
    }

    /**
     * setCommand
     *
     * Validate the command based on the passed parameters
     *
     * Example of the expected parameters:
     *
     * $cmd = 'ACKNOWLEDGE_HOST_PROBLEM';
     * $args = array('host_name'  => 'localhost',
     *   		'sticky'     => 1,
     *   		'notify'     => 1,
     *   		'persistent' => 0,
     *   		'author'     => 'jdoe',
     *   		'comment'    => 'I am working on this problem');
     *
     * @param  string    $cmd - The command
     * @param  array     $args - The command arguments
     * @return boolean
     */
    function setCommand($cmd, $args) {

        // Check that the command is valid
        if (!is_string($cmd) || !array_key_exists($cmd, $this->commands)) {
            $this->message = __('%s is not a valid command.', is_string($cmd) ? $cmd : '', 'npc');
            return(false);
        }

        // Check that the command is implemented
        if (!is_array($this->commands[$cmd])) {
            $this->message = 'Command ' . $cmd . ' is not yet implemented.';
            return(false);
        }

        $values = array();

        foreach ($this->commands[$cmd] as $param => $attrib) {
            /* Every argument of every command is required; an empty one is missing. */
            if (!array_key_exists($param, $args) || $args[$param] === '' || $args[$param] === null) {
                $this->message = __('Missing required parameter: %s', $param, 'npc');
                return(false);
            }

            $value = $this->validateValue($param, $attrib['type'], $args[$param]);

            if ($value === false) {
                return(false);
            }

            /* The dialog's Sticky box is a 0 or 1, but Nagios Core takes the
               acknowledgement type there: ACKNOWLEDGEMENT_STICKY is 2 and any
               other value is a normal acknowledgement (include/common.h lines
               412-413; base/commands.c line 2569 reads it with atoi(), lines
               4330 and 4364 apply it). Naemon reads 1 and 2 as sticky. */
            if ($param === 'sticky' && $value === '1') {
                $value = '2';
            }

            /* Nagios Core reads the comment of these four commands to the end of
               the line. In a downtime or custom notification it stops at the
               next semicolon (base/commands.c, cmd_schedule_downtime()), so the
               rest would be lost. */
            if ($param === 'comment' && !in_array($cmd, array('ADD_HOST_COMMENT', 'ADD_SVC_COMMENT', 'ACKNOWLEDGE_HOST_PROBLEM', 'ACKNOWLEDGE_SVC_PROBLEM'), true)) {
                $value = str_replace(';', ' ', $value);
            }

            $values[$param] = $value;
        }

        if (!$this->validateCommand($cmd, $values)) {
            return(false);
        }

        // Build the command string
        $this->command = '[' . date('U') . '] ' . $cmd;

        foreach ($values as $value) {
            $this->command .= ';' . $value;
        }

        $this->command .= "\n";

        return(true);
    }

    /**
     * validateValue
     *
     * Check one argument against its type. A Nagios command is one line of
     * fields separated by semicolons, so no argument may contain a line break,
     * another control character or, except for the free text at the end of a
     * command, a semicolon.
     *
     * @param  string $param The parameter name
     * @param  string $type  boolean, integer or string
     * @param  mixed  $value The value from the request
     * @return string|false  The value as written to the command, false when invalid
     */
    private function validateValue($param, $type, $value) {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (!is_string($value)) {
            $this->message = __('%s is not valid.', $param, 'npc');
            return(false);
        }

        switch ($type) {
            case 'boolean':
                if ($value !== '0' && $value !== '1') {
                    $this->message = __('%s must be equal to 1 or 0', $param, 'npc');
                    return(false);
                }

                return($value);
            case 'integer':
                if (!preg_match('/^[0-9]{1,10}$/D', $value) || (int) $value > 2147483647) {
                    $this->message = __('%s must be a whole number from 0 to 2147483647.', $param, 'npc');
                    return(false);
                }

                return((string) (int) $value);
            default:
                $max = $param === 'comment' ? 1024 : 255;

                if (strlen($value) > $max) {
                    $this->message = __('%s must not be longer than %d characters.', $param, $max, 'npc');
                    return(false);
                }

                if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    $this->message = __('%s must not contain a line break or another control character.', $param, 'npc');
                    return(false);
                }

                if ($param !== 'comment' && $param !== 'plugin_output' && strpos($value, ';') !== false) {
                    $this->message = __('%s must not contain a semicolon, which separates the fields of a Nagios command.', $param, 'npc');
                    return(false);
                }

                return($value);
        }
    }

    /**
     * validateCommand
     *
     * Checks that involve more than one argument.
     *
     * @param  string $cmd    The command
     * @param  array  $values The validated arguments
     * @return boolean
     */
    private function validateCommand($cmd, $values) {
        if (isset($values['start_time'], $values['end_time']) && $values['start_time'] !== '' && $values['end_time'] !== ''
            && (int) $values['end_time'] <= (int) $values['start_time']) {
            $this->message = __('The end time must be after the start time.', 'npc');
            return(false);
        }

        if (isset($values['fixed'], $values['duration']) && $values['fixed'] === '0' && (int) $values['duration'] <= 0) {
            $this->message = __('A flexible downtime needs a duration.', 'npc');
            return(false);
        }

        return(true);
    }

    /**
     * execute
     *
     * Write the command to the Nagios command file.
     * No command validation is done here. The passed
     * command will be written to the Nagios command file.
     *
     * @return boolean
     */
    function execute($cmd = null) {

        if ($cmd) {
            $this->command = $cmd;
        }

        // Verify the command is set
        if (!$this->command) {
            $this->message = 'You must supply a command.';
            return(false);
        }

        // Verify the command file is set
        if (!$this->commandFile) {
            $this->message = 'You must supply the command file path.';
            return(false);
        }

        // Write the command to the command file
        try {
            if (!$pipe = fopen($this->commandFile, 'r+')) {
                throw new Exception('Failed to open '.$this->commandFile);
            }
            if (fwrite($pipe, $this->command) === FALSE) {
                throw new Exception('Failed to write to file: '.$this->commandFile);
            }
            fclose($pipe);
        } catch (Exception $e) {
            cacti_log('ERROR: NPC ' . $e->getMessage(), false, 'NPC');
            $this->message = __('The command could not be written to the Nagios command file. The Cacti log has the details.', 'npc');
            return(false);
        }

        return(true);
    }

}
