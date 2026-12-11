<?php

class NpcLayoutController extends Controller {
	var $params = array();

	function drawFrame($params) {
		$config = $params['config'];

		general_header();

		$npc_base = $config['url_path'] . 'plugins/npc/';

		$tabs = array(
			'dashboard'  => __('Dashboard', 'npc'),
			'hosts'      => __('Hosts', 'npc'),
			'services'   => __('Services', 'npc'),
			'comments'   => __('Comments', 'npc'),
			'downtime'   => __('Downtime', 'npc'),
			'eventlog'   => __('Event Log', 'npc'),
			'process'    => __('Process Info', 'npc'),
		);

		/* Importing hosts adds Cacti devices, so the tab needs the Devices realm */
		if (api_user_realm_auth('host.php')) {
			$tabs['import'] = __('Import', 'npc');
		}

		/* only a known tab name is ever written into the page */
		$current_tab = 'dashboard';
		if (isset_request_var('tab')) {
			$requested_tab = get_request_var('tab');

			if (is_string($requested_tab) && isset($tabs[$requested_tab])) {
				$current_tab = $requested_tab;
			}
		}

		/* draw the tabs */
		print "<div class='tabs' style='margin-bottom:0px;'><nav><ul role='tablist'>\n";

		foreach ($tabs as $tab_short => $tab_name) {
			print "<li role='tab' tabindex='0'><a " .
				(($tab_short == $current_tab) ? "class='selected'" : '') .
				" href='" . html_escape($npc_base . 'npc.php?module=layout&action=drawFrame&tab=' . $tab_short) . "'>" .
				html_escape($tab_name) . '</a></li>';
		}

		print "</ul></nav></div>\n";

		/* The interface text of js/npc.js, keyed by its English text. Values
		   the script fills in are passed as {name} markers, which keeps their
		   order in a translation that moves them. */
		$text = array(
			'Up' => __('Up', 'npc'),
			'Down' => __('Down', 'npc'),
			'Unreachable' => __('Unreachable', 'npc'),
			'Pending' => __('Pending', 'npc'),
			'Ok' => __('Ok', 'npc'),
			'Warning' => __('Warning', 'npc'),
			'Critical' => __('Critical', 'npc'),
			'Unknown' => __('Unknown', 'npc'),
			'Host Status Details For All Hosts' => __('Host Status Details For All Hosts', 'npc'),
			'Service Status Details For All Hosts' => __('Service Status Details For All Hosts', 'npc'),
			'Host Status Totals' => __('Host Status Totals', 'npc'),
			'Service Status Totals' => __('Service Status Totals', 'npc'),
			'All Problems' => __('All Problems', 'npc'),
			'All Types' => __('All Types', 'npc'),
			'Last Updated:' => __('Last Updated:', 'npc'),
			'Updated every {seconds} seconds' => __('Updated every %s seconds', '{seconds}', 'npc'),
			'Problems only' => __('Problems only', 'npc'),
			'Showing {shown} of {total}' => __('Showing %s of %s', '{shown}', '{total}', 'npc'),
			'No records found.' => __('No records found.', 'npc'),
			'Host' => __('Host', 'npc'),
			'Service' => __('Service', 'npc'),
			'Status' => __('Status', 'npc'),
			'Last Check' => __('Last Check', 'npc'),
			'Duration' => __('Duration', 'npc'),
			'Attempt' => __('Attempt', 'npc'),
			'Status Information' => __('Status Information', 'npc'),
			'Graph' => __('Graph', 'npc'),
			'Commands' => __('Commands', 'npc'),
			'Command:' => __('Command:', 'npc'),
			'Host:' => __('Host:', 'npc'),
			'Service:' => __('Service:', 'npc'),
			'Author:' => __('Author:', 'npc'),
			'Comment:' => __('Comment:', 'npc'),
			'Options:' => __('Options:', 'npc'),
			'Sticky' => __('Sticky', 'npc'),
			'Send Notification' => __('Send Notification', 'npc'),
			'Persistent Comment' => __('Persistent Comment', 'npc'),
			'Persistent' => __('Persistent', 'npc'),
			'Start Time:' => __('Start Time:', 'npc'),
			'End Time:' => __('End Time:', 'npc'),
			'Type:' => __('Type:', 'npc'),
			'Fixed' => __('Fixed', 'npc'),
			'Flexible' => __('Flexible', 'npc'),
			'Flexible Duration:' => __('Flexible Duration:', 'npc'),
			'Hours' => __('Hours', 'npc'),
			'Minutes' => __('Minutes', 'npc'),
			'Check Time:' => __('Check Time:', 'npc'),
			'Force Check' => __('Force Check', 'npc'),
			'Acknowledge Problem' => __('Acknowledge Problem', 'npc'),
			'Add Comment' => __('Add Comment', 'npc'),
			'Schedule Downtime' => __('Schedule Downtime', 'npc'),
			'Schedule Check' => __('Schedule Check', 'npc'),
			'Enable Notifications' => __('Enable Notifications', 'npc'),
			'Disable Notifications' => __('Disable Notifications', 'npc'),
			'Host Command:' => __('Host Command:', 'npc'),
			'Service Command:' => __('Service Command:', 'npc'),
			'Submit' => __('Submit', 'npc'),
			'Cancel' => __('Cancel', 'npc'),
			'Enter an author.' => __('Enter an author.', 'npc'),
			'Enter a comment.' => __('Enter a comment.', 'npc'),
			'Enter a valid start and end time.' => __('Enter a valid start and end time.', 'npc'),
			'The end time must be after the start time.' => __('The end time must be after the start time.', 'npc'),
			'A flexible downtime needs a duration.' => __('A flexible downtime needs a duration.', 'npc'),
			'Enter a valid check time.' => __('Enter a valid check time.', 'npc'),
			'The command failed.' => __('The command failed.', 'npc'),
		);

		$can_command = api_plugin_user_realm_auth('npc1.php') && read_config_option('npc_nagios_commands');
		$json        = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

		print get_md5_include_css('plugins/npc/css/npc.css');

		/* pass config to JS */
		?>
		<script type='text/javascript' <?php print plugin_npc_csp_nonce(); ?>>
		var npcConfig = {
			baseUrl:          '<?php echo $npc_base; ?>',
			npcUrl:           '<?php echo $npc_base; ?>npc.php',
			cactiUrl:         <?php echo json_encode($config['url_path'], $json); ?>,
			canCommand:       <?php echo $can_command ? 'true' : 'false'; ?>,
			text:             <?php echo json_encode($text, $json); ?>,
			portletRefresh:   <?php echo (int) read_config_option('npc_portlet_refresh'); ?>,
			dateFormat:       <?php echo json_encode((string) read_config_option('npc_date_format'), $json); ?>,
			timeFormat:       <?php echo json_encode((string) read_config_option('npc_time_format'), $json); ?>,
			nagiosUrl:        <?php echo json_encode((string) read_config_option('npc_nagios_url'), $json); ?>,
			userName:         <?php echo json_encode((string) db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', array($_SESSION['sess_user_id'])), $json); ?>,
			hostIcons:        <?php echo json_encode((string) read_config_option('npc_host_icons'), $json); ?>,
			serviceIcons:     <?php echo json_encode((string) read_config_option('npc_service_icons'), $json); ?>,
			currentTab:       '<?php echo addslashes($current_tab); ?>',
			csrfToken:        <?php echo json_encode(csrf_get_tokens(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
		};
		</script>
		<?php print get_md5_include_js('plugins/npc/js/npc.js'); ?>
		<?php

		/* The Import tab is drawn here; js/npc.js draws the others */
		if ($current_tab === 'import') {
			require_once(dirname(__FILE__) . '/import.php');

			print "<div id='npc-import'>" . (new NpcImportController())->listHosts() . "</div>\n";
		} else {
			print "<div id='npc-content'></div>\n";
		}

		bottom_footer();
	}
}
