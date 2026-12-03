/**
 * NPC - Nagios Plugin for Cacti
 *
 * Cacti-native jQuery UI frontend replacing ExtJS 2.2.
 * Uses Cacti's bundled jQuery and standard table patterns.
 *
 * @package npc
 */
var npc = (function($) {
	'use strict';

	var cfg = window.npcConfig || {};
	var refreshTimers = {};
	var requests = {};
	var requestVersions = {};
	var pendingGets = {};
	var viewVersion = 0;
	var currentTab = 'dashboard';

	/* The page passes the translations of the interface text in npcConfig.text,
	   keyed by the English text. */
	function t(text) {
		return cfg.text && Object.prototype.hasOwnProperty.call(cfg.text, text) ? cfg.text[text] : text;
	}

	/* --- state helpers --- */

	var hostStateMap  = {0: 'Up', 1: 'Down', 2: 'Unreachable', '-1': 'Pending'};
	var hostStateClass = {0: 'hostUp', 1: 'hostDown', 2: 'hostUnreachable', '-1': 'hostPending'};

	var svcStateMap   = {0: 'Ok', 1: 'Warning', 2: 'Critical', 3: 'Unknown', '-1': 'Pending'};
	var svcStateClass = {0: 'svcOk', 1: 'svcWarning', 2: 'svcCritical', 3: 'svcUnknown', '-1': 'svcPending'};

	/* --- ajax wrapper --- */

	function npcGet(params, callback) {
		var key = params.module + '/' + params.action;
		var version = (requestVersions[key] || 0) + 1;
		var view = viewVersion;
		requestVersions[key] = version;
		if (requests[key]) {
			requests[key].abort();
		}
		pendingGets[key] = true;
		params.__csrf_magic = cfg.csrfToken;
		requests[key] = $.getJSON(cfg.npcUrl, params, function(data) {
			if (view === viewVersion && version === requestVersions[key] && data && typeof callback === 'function') {
				callback(data);
			}
		}).always(function() {
			if (view === viewVersion && version === requestVersions[key]) {
				delete pendingGets[key];
				delete requests[key];
			}
		});
	}

	/* onFail gets the JSON body of a failed request, when it has one: npc.php
	   answers an unreachable Livestatus with a 502 and the reason. */
	function npcPost(params, callback, onFail) {
		params.__csrf_magic = cfg.csrfToken;
		var request = $.post(cfg.npcUrl, params, function(data) {
			if (typeof callback === 'function') {
				callback(data);
			}
		}, 'json');

		if (typeof onFail === 'function') {
			request.fail(function(xhr) {
				onFail(xhr && xhr.responseJSON ? xhr.responseJSON : null);
			});
		}
	}

	/* --- rendering helpers --- */

	function escHtml(str) {
		if (str === null || str === undefined) {
			return '';
		}
		var div = document.createElement('div');
		div.appendChild(document.createTextNode(String(str)));
		return div.innerHTML;
	}

	/* escHtml leaves quotes alone, which is fine between tags but not inside an
	   attribute value */
	function escAttr(str) {
		return escHtml(str).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	/* Rows of a list response. The grid controllers answer with
	   {data: [...]} or with {response: {value: {items: [...]}}}. */
	function rowsOf(data) {
		if (data && Array.isArray(data.data)) {
			return data.data;
		}

		if (data && data.response && data.response.value && Array.isArray(data.response.value.items)) {
			return data.response.value.items;
		}

		return [];
	}

	/* The summary actions answer with one object of counts per state. */
	function summaryRows(data) {
		var counts = rowsOf(data)[0] || {};
		var rows   = [];

		Object.keys(counts).forEach(function(state) {
			rows.push({label: state.charAt(0).toUpperCase() + state.slice(1), count: counts[state]});
		});

		return rows;
	}

	function stateLabel(val, map, classMap) {
		var label = t(map[val] || 'Unknown');
		var cls   = classMap[val] || '';
		return '<span class="npc-state ' + cls + '">' + escHtml(label) + '</span>';
	}

	function startAutoRefresh(key, fn, interval, requestKey) {
		stopAutoRefresh(key);
		var secs = interval || cfg.portletRefresh || 60;
		refreshTimers[key] = setInterval(function() {
			if (!pendingGets[requestKey]) {
				fn();
			}
		}, secs * 1000);
	}

	function stopAutoRefresh(key) {
		if (refreshTimers[key]) {
			clearInterval(refreshTimers[key]);
			delete refreshTimers[key];
		}
	}

	/* --- table builder --- */

	function buildTable(id, title, columns, rows, options) {
		var opts = options || {};
		var html = '';

		html += '<div id="' + id + '-box" class="cactiTable">';
		html += '<div class="cactiTableTitle"><span>' + escHtml(title) + '</span></div>';
		html += '<div class="cactiTableBody">';
		html += '<table class="cactiTable" style="width:100%;">';

		/* header */
		html += '<thead><tr class="tableHeader">';
		for (var c = 0; c < columns.length; c++) {
			html += '<th class="tableSubHeaderColumn">' + escHtml(columns[c].label) + '</th>';
		}
		html += '</tr></thead>';

		/* body */
		html += '<tbody>';
		if (rows.length === 0) {
			html += '<tr><td colspan="' + columns.length + '" style="text-align:center;padding:8px;">' +
				escHtml(opts.emptyText || 'No records found.') + '</td></tr>';
		} else {
			for (var r = 0; r < rows.length; r++) {
				var rowClass = (r % 2 === 0) ? 'odd' : 'even';
				html += '<tr class="selectable tableRow ' + rowClass + '">';
				for (var ci = 0; ci < columns.length; ci++) {
					var col = columns[ci];
					var val = rows[r][col.field];
					var rendered = (typeof col.render === 'function') ? col.render(val, rows[r]) : escHtml(val);
					html += '<td class="' + (col.cls || '') + '">' + rendered + '</td>';
				}
				html += '</tr>';
			}
		}
		html += '</tbody></table></div></div>';

		return html;
	}

	/* --- dashboard tab --- */

	function renderDashboard() {
		var html = '<div class="npc-dashboard">';
		html += '<div id="npc-summary-row" style="display:flex;gap:10px;margin-bottom:10px;"></div>';
		html += '<div style="display:flex;gap:10px;">';
		html += '<div id="npc-dash-col1" style="flex:1;"></div>';
		html += '<div id="npc-dash-col2" style="flex:1;"></div>';
		html += '</div></div>';

		$('#npc-content').html(html);

		loadHostSummary();
		loadServiceSummary();
		loadHostProblems();
		loadServiceProblems();
	}

	function loadHostSummary() {
		npcGet({module: 'hosts', action: 'summary'}, function(data) {
			var rows = summaryRows(data);
			var html = buildTable('host-summary', 'Host Status Summary', [
				{label: 'State', field: 'label'},
				{label: 'Count', field: 'count'}
			], rows);
			$('#npc-summary-row').append('<div style="flex:1;">' + html + '</div>');
		});
	}

	function loadServiceSummary() {
		npcGet({module: 'services', action: 'summary'}, function(data) {
			var rows = summaryRows(data);
			var html = buildTable('svc-summary', 'Service Status Summary', [
				{label: 'State', field: 'label'},
				{label: 'Count', field: 'count'}
			], rows);
			$('#npc-summary-row').append('<div style="flex:1;">' + html + '</div>');
		});
	}

	function loadHostProblems() {
		npcGet({module: 'hosts', action: 'getHosts', p_state: 'not_ok'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('host-problems', 'Host Problems', [
				{label: 'Host', field: 'host_name'},
				{label: 'State', field: 'current_state', render: function(v) { return stateLabel(v, hostStateMap, hostStateClass); }},
				{label: 'Output', field: 'output'},
				{label: 'Duration', field: 'last_state_change'}
			], rows);
			$('#npc-dash-col1').html(html);
		});
	}

	function loadServiceProblems() {
		npcGet({module: 'services', action: 'getServices', p_state: 'not_ok'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('svc-problems', 'Service Problems', [
				{label: 'Host', field: 'host_name'},
				{label: 'Service', field: 'service_description'},
				{label: 'State', field: 'current_state', render: function(v) { return stateLabel(v, svcStateMap, svcStateClass); }},
				{label: 'Output', field: 'output'}
			], rows);
			$('#npc-dash-col2').html(html);
		});
	}

	/* --- hosts and services tabs ---

	   The classic Nagios status layout: a header with the time of the last
	   update, the host and service totals, and one row per host or service. */

	var hostStates = [
		{state: 'up', value: 0, label: 'Up'},
		{state: 'down', value: 1, label: 'Down', problem: true},
		{state: 'unreachable', value: 2, label: 'Unreachable', problem: true},
		{state: 'pending', value: -1, label: 'Pending'}
	];

	var svcStates = [
		{state: 'ok', value: 0, label: 'Ok'},
		{state: 'warning', value: 1, label: 'Warning', problem: true},
		{state: 'unknown', value: 3, label: 'Unknown', problem: true},
		{state: 'critical', value: 2, label: 'Critical', problem: true},
		{state: 'pending', value: -1, label: 'Pending'}
	];

	/* Seconds as Nagios shows a state duration: 2d 3h 4m 5s. */
	function formatDuration(seconds) {
		var s = Number.parseInt(seconds, 10);

		if (!(s >= 0)) {
			return '';
		}

		return Math.floor(s / 86400) + 'd ' + Math.floor((s % 86400) / 3600) + 'h ' +
			Math.floor((s % 3600) / 60) + 'm ' + (s % 60) + 's';
	}

	function statusCell(value, map, classMap) {
		return '<td class="npc-status ' + escAttr(classMap[value] || '') + '">' + escHtml(t(map[value] || 'Unknown')) + '</td>';
	}

	/* Nagios writes the zero date for an object it has not checked yet. */
	function checkTime(value) {
		return /^0000-00-00/.test(String(value || '')) ? '' : value;
	}

	function attempt(row) {
		if (row.current_check_attempt === undefined || row.current_check_attempt === null) {
			return '';
		}

		return escHtml(row.current_check_attempt) + '/' + escHtml(row.max_check_attempts);
	}

	function graphLink(row) {
		var id = Number.parseInt(row.local_graph_id, 10);

		if (!(id > 0)) {
			return '';
		}

		return '<a href="' + escAttr((cfg.cactiUrl || '') + 'graph.php?action=view&local_graph_id=' + id + '&rra_id=all') +
			'" title="' + escAttr(t('Graph')) + '">' + escHtml(t('Graph')) + '</a>';
	}

	/* One totals table: a column per state with its count, a status colour when
	   the count is not zero, and a link that lists the objects in that state. */
	function totalsTable(id, title, states, counts, classMap, view) {
		var html = '<div id="' + id + '" class="cactiTable npc-totals">' +
			'<div class="cactiTableTitle"><span>' + escHtml(t(title)) + '</span></div>' +
			'<table class="cactiTable"><thead><tr class="tableHeader">';
		var problems = 0;
		var all = 0;

		states.forEach(function(s) {
			html += '<th class="tableSubHeaderColumn"><a href="#" class="npc-state-filter" data-view="' + view + '" data-state="' + s.state + '">' +
				escHtml(t(s.label)) + '</a></th>';
		});

		html += '</tr></thead><tbody><tr>';

		states.forEach(function(s) {
			var n = Number.parseInt(counts[s.state], 10) || 0;

			all += n;
			problems += s.problem ? n : 0;
			html += '<td class="npc-count' + (n > 0 ? ' npc-status ' + classMap[s.value] : '') + '">' + n + '</td>';
		});

		html += '</tr></tbody></table><table class="cactiTable"><thead><tr class="tableHeader">' +
			'<th class="tableSubHeaderColumn"><a href="#" class="npc-state-filter" data-view="' + view + '" data-state="not_ok">' + escHtml(t('All Problems')) + '</a></th>' +
			'<th class="tableSubHeaderColumn"><a href="#" class="npc-state-filter" data-view="' + view + '" data-state="any">' + escHtml(t('All Types')) + '</a></th>' +
			'</tr></thead><tbody><tr>' +
			'<td class="npc-count' + (problems > 0 ? ' npc-status npc-problems' : '') + '">' + problems + '</td>' +
			'<td class="npc-count">' + all + '</td>' +
			'</tr></tbody></table></div>';

		return html;
	}

	function loadTotals() {
		npcGet({module: 'hosts', action: 'summary'}, function(data) {
			$('#npc-host-totals').html(totalsTable('npc-host-totals-box', 'Host Status Totals', hostStates, rowsOf(data)[0] || {}, hostStateClass, 'hosts'));
		});

		npcGet({module: 'services', action: 'summary'}, function(data) {
			$('#npc-svc-totals').html(totalsTable('npc-svc-totals-box', 'Service Status Totals', svcStates, rowsOf(data)[0] || {}, svcStateClass, 'services'));
		});
	}

	function statusHeader(title, filter) {
		var interval = cfg.portletRefresh || 60;

		return '<div id="npc-status-header" class="cactiTable">' +
			'<div class="cactiTableTitle"><span>' + escHtml(t(title)) + '</span></div>' +
			'<table class="cactiTable"><tr>' +
			'<td>' + escHtml(t('Last Updated:')) + ' <span id="npc-updated"></span></td>' +
			'<td>' + escHtml(t('Updated every {seconds} seconds').replace('{seconds}', interval)) + '</td>' +
			'<td><label><input type="checkbox" id="npc-problems"' + (filter === 'not_ok' ? ' checked' : '') + '> ' +
			escHtml(t('Problems only')) + '</label></td>' +
			'<td id="npc-shown"></td>' +
			'</tr></table></div>' +
			'<div class="npc-totals-row"><div id="npc-host-totals"></div><div id="npc-svc-totals"></div></div>';
	}

	/* Renders the hosts or services tab for a state filter. */
	function renderStatus(view, state) {
		var filter = state || 'any';
		var title  = view === 'hosts' ? 'Host Status Details For All Hosts' : 'Service Status Details For All Hosts';
		var table  = view === 'hosts' ? 'npc-host-table' : 'npc-svc-table';
		var load   = view === 'hosts' ? loadHostTable : loadServiceTable;

		$('#npc-content').html(statusHeader(title, filter) + '<div id="' + table + '"></div>');

		$('#npc-problems').on('change', function() {
			route(view, this.checked ? 'not_ok' : 'any');
		});

		/* A host count lists the hosts in that state, a service count the services. */
		$('#npc-content').off('click', '.npc-state-filter').on('click', '.npc-state-filter', function(e) {
			e.preventDefault();
			route($(this).data('view'), $(this).data('state'));
		});

		loadTotals();
		load(filter);
	}

	function renderHosts(state) {
		renderStatus('hosts', state);
	}

	function renderServices(state) {
		renderStatus('services', state);
	}

	function shownCount(data, rows) {
		var total = data && data.response && data.response.value ? Number.parseInt(data.response.value.total_count, 10) : rows.length;

		$('#npc-updated').html(escHtml(new Date().toLocaleString()));
		$('#npc-shown').html(total > rows.length ? escHtml(t('Showing {shown} of {total}').replace('{shown}', rows.length).replace('{total}', total)) : '');
	}

	function commandLink(cls, host, svc) {
		if (!cfg.canCommand) {
			return '';
		}

		return ' <a href="#" class="' + cls + '" data-host="' + escAttr(host) + '"' +
			(svc === undefined ? '' : ' data-svc="' + escAttr(svc) + '"') +
			' title="' + escAttr(t('Commands')) + '" aria-label="' + escAttr(t('Commands')) + '">&#9881;</a>';
	}

	function statusTable(id, headers, body) {
		var html = '<div id="' + id + '-box" class="cactiTable"><table class="cactiTable npc-status-table"><thead><tr class="tableHeader">';

		headers.forEach(function(label) {
			html += '<th class="tableSubHeaderColumn">' + escHtml(t(label)) + '</th>';
		});

		html += '</tr></thead><tbody>';

		if (body === '') {
			html += '<tr><td colspan="' + headers.length + '" class="npc-empty">' + escHtml(t('No records found.')) + '</td></tr>';
		}

		return html + body + '</tbody></table></div>';
	}

	function loadHostTable(filter) {
		npcGet({module: 'hosts', action: 'getHosts', p_state: filter, limit: 1000}, function(data) {
			var rows = rowsOf(data);
			var body = '';

			rows.forEach(function(row, i) {
				body += '<tr class="selectable tableRow ' + (i % 2 === 0 ? 'odd' : 'even') + '">' +
					'<td><a href="#" class="npc-host-link" data-id="' + escAttr(row.host_object_id) + '">' + escHtml(row.host_name) + '</a>' +
					commandLink('npc-cmd-link', row.host_name) + '</td>' +
					statusCell(row.current_state, hostStateMap, hostStateClass) +
					'<td>' + escHtml(checkTime(row.last_check)) + '</td>' +
					'<td>' + escHtml(formatDuration(row.state_duration)) + '</td>' +
					'<td>' + attempt(row) + '</td>' +
					'<td>' + escHtml(row.output) + '</td>' +
					'<td>' + graphLink(row) + '</td></tr>';
			});

			$('#npc-host-table').html(statusTable('hosts-grid', ['Host', 'Status', 'Last Check', 'Duration', 'Attempt', 'Status Information', 'Graph'], body));
			shownCount(data, rows);

			$('#npc-host-table').off('click', '.npc-host-link').on('click', '.npc-host-link', function(e) {
				e.preventDefault();
				showHostDetail($(this).data('id'));
			});

			$('#npc-host-table').off('click', '.npc-cmd-link').on('click', '.npc-cmd-link', function(e) {
				e.preventDefault();
				showHostCommandDialog($(this).data('host'));
			});
		});

		startAutoRefresh('hosts', function() { loadTotals(); loadHostTable(filter); }, null, 'hosts/getHosts');
	}

	/* Services grouped by host in host name order; the host name is shown on
	   the first row of each host only. */
	function sortServices(rows) {
		return rows.map(function(row, i) { return {row: row, i: i}; }).sort(function(a, b) {
			var host = String(a.row.host_name).localeCompare(String(b.row.host_name));

			return host !== 0 ? host : (String(a.row.service_description).localeCompare(String(b.row.service_description)) || a.i - b.i);
		}).map(function(item) { return item.row; });
	}

	function loadServiceTable(filter) {
		npcGet({module: 'services', action: 'getServices', p_state: filter, limit: 1000}, function(data) {
			var rows = sortServices(rowsOf(data));
			var body = '';
			var last = null;

			rows.forEach(function(row, i) {
				var first = row.host_name !== last;

				last = row.host_name;
				body += '<tr class="selectable tableRow ' + (i % 2 === 0 ? 'odd' : 'even') + (first ? ' npc-host-first' : '') + '">' +
					'<td>' + (first ? escHtml(row.host_name) : '') + '</td>' +
					'<td><a href="#" class="npc-svc-link" data-id="' + escAttr(row.service_object_id) + '">' + escHtml(row.service_description) + '</a>' +
					commandLink('npc-svc-cmd-link', row.host_name, row.service_description) + '</td>' +
					statusCell(row.current_state, svcStateMap, svcStateClass) +
					'<td>' + escHtml(checkTime(row.last_check)) + '</td>' +
					'<td>' + escHtml(formatDuration(row.state_duration)) + '</td>' +
					'<td>' + attempt(row) + '</td>' +
					'<td>' + escHtml(row.output) + '</td>' +
					'<td>' + graphLink(row) + '</td></tr>';
			});

			$('#npc-svc-table').html(statusTable('svc-grid', ['Host', 'Service', 'Status', 'Last Check', 'Duration', 'Attempt', 'Status Information', 'Graph'], body));
			shownCount(data, rows);

			$('#npc-svc-table').off('click', '.npc-svc-link').on('click', '.npc-svc-link', function(e) {
				e.preventDefault();
				showServiceDetail($(this).data('id'));
			});

			$('#npc-svc-table').off('click', '.npc-svc-cmd-link').on('click', '.npc-svc-cmd-link', function(e) {
				e.preventDefault();
				showServiceCommandDialog($(this).data('host'), $(this).data('svc'));
			});
		});

		startAutoRefresh('services', function() { loadTotals(); loadServiceTable(filter); }, null, 'services/getServices');
	}

	/* --- comments tab --- */

	function renderComments() {
		$('#npc-content').html('<div id="npc-comments-table"></div>');

		npcGet({module: 'comments', action: 'getHostComments'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('host-comments', 'Host Comments', [
				{label: 'Host', field: 'host_name'},
				{label: 'Author', field: 'author_name'},
				{label: 'Comment', field: 'comment_data'},
				{label: 'Entry Time', field: 'comment_time'},
				{label: 'Persistent', field: 'is_persistent', render: function(v) { return v == 1 ? 'Yes' : 'No'; }},
				{label: 'Actions', field: 'internal_comment_id', render: function(v) {
					return '<a href="#" class="npc-del-comment" data-id="' + escAttr(v) + '" title="Delete">&#10005;</a>';
				}}
			], rows);
			$('#npc-comments-table').html(html);

			npcGet({module: 'comments', action: 'getServiceComments'}, function(sdata) {
				var srows = rowsOf(sdata);
				var shtml = buildTable('svc-comments', 'Service Comments', [
					{label: 'Host', field: 'host_name'},
					{label: 'Service', field: 'service_description'},
					{label: 'Author', field: 'author_name'},
					{label: 'Comment', field: 'comment_data'},
					{label: 'Entry Time', field: 'comment_time'}
				], srows);
				$('#npc-comments-table').append(shtml);
			});

			$('#npc-comments-table').off('click', '.npc-del-comment').on('click', '.npc-del-comment', function(e) {
				e.preventDefault();
				var commentId = $(this).data('id');
				if (confirm('Delete this comment?')) {
					npcPost({module: 'nagios', action: 'command', p_command: 'DEL_HOST_COMMENT', p_comment_id: commentId}, function() {
						renderComments();
					});
				}
			});
		});
	}

	/* --- downtime tab --- */

	function renderDowntime() {
		$('#npc-content').html('<div id="npc-downtime-table"></div>');

		npcGet({module: 'downtime', action: 'getHostDowntime'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('host-downtime', 'Host Downtime', [
				{label: 'Host', field: 'host_name'},
				{label: 'Author', field: 'author_name'},
				{label: 'Comment', field: 'comment_data'},
				{label: 'Start', field: 'scheduled_start_time'},
				{label: 'End', field: 'scheduled_end_time'},
				{label: 'Fixed', field: 'is_fixed', render: function(v) { return v == 1 ? 'Yes' : 'No'; }}
			], rows);
			$('#npc-downtime-table').html(html);
		});

		npcGet({module: 'downtime', action: 'getServiceDowntime'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('svc-downtime', 'Service Downtime', [
				{label: 'Host', field: 'host_name'},
				{label: 'Service', field: 'service_description'},
				{label: 'Author', field: 'author_name'},
				{label: 'Comment', field: 'comment_data'},
				{label: 'Start', field: 'scheduled_start_time'},
				{label: 'End', field: 'scheduled_end_time'}
			], rows);
			$('#npc-downtime-table').append(html);
		});
	}

	/* --- event log tab --- */

	function renderEventLog() {
		$('#npc-content').html('<div id="npc-eventlog-table"></div>');

		npcGet({module: 'logentries', action: 'getLogs'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('eventlog', 'Event Log', [
				{label: 'Entry Time', field: 'entry_time'},
				{label: 'Log Entry', field: 'logentry_data'}
			], rows);
			$('#npc-eventlog-table').html(html);
		});

		startAutoRefresh('eventlog', renderEventLog, null, 'logentries/getLogs');
	}

	/* --- process info tab --- */

	function renderProcessInfo() {
		$('#npc-content').html('<div id="npc-process-table"></div>');

		npcGet({module: 'nagios', action: 'getProcessInfoGrid'}, function(data) {
			var rows = rowsOf(data);
			var html = buildTable('process-info', 'Nagios Process Information', [
				{label: 'Property', field: 'name'},
				{label: 'Value', field: 'value'}
			], rows);
			$('#npc-process-table').html(html);
		});
	}

	/* --- host detail dialog --- */

	function showHostDetail(hostObjectId) {
		npcGet({module: 'hosts', action: 'getHosts', p_id: hostObjectId}, function(data) {
			var rows = rowsOf(data);
			if (rows.length === 0) {
				return;
			}
			var host = rows[0];

			var html = '<table class="cactiTable" style="width:100%;">';
			var fields = [
				['Host Name', 'host_name'], ['Address', 'address'],
				['State', 'current_state'], ['Output', 'output'],
				['Last Check', 'last_check'], ['Next Check', 'next_check'],
				['Last State Change', 'last_state_change'],
				['Notifications', 'notifications_enabled'],
				['Active Checks', 'active_checks_enabled'],
				['Acknowledged', 'problem_has_been_acknowledged']
			];

			for (var i = 0; i < fields.length; i++) {
				var val = host[fields[i][1]];
				if (fields[i][1] === 'current_state') {
					val = hostStateMap[val] || val;
				}
				html += '<tr class="' + ((i % 2 === 0) ? 'odd' : 'even') + '">' +
					'<td style="font-weight:bold;width:200px;">' + escHtml(fields[i][0]) + '</td>' +
					'<td>' + escHtml(val) + '</td></tr>';
			}
			html += '</table>';

			var $dlg = $('<div title="Host Detail: ' + escAttr(host.host_name) + '">' + html + '</div>');
			$dlg.dialog({
				width: 600,
				modal: true,
				buttons: {
					'Close': function() { $(this).dialog('close'); }
				},
				close: function() { $(this).remove(); }
			});
		});
	}

	/* --- service detail dialog --- */

	function showServiceDetail(svcObjectId) {
		npcGet({module: 'services', action: 'getServices', p_id: svcObjectId}, function(data) {
			var rows = rowsOf(data);
			if (rows.length === 0) {
				return;
			}
			var svc = rows[0];

			var html = '<table class="cactiTable" style="width:100%;">';
			var fields = [
				['Host Name', 'host_name'], ['Service', 'service_description'],
				['State', 'current_state'], ['Output', 'output'],
				['Last Check', 'last_check'], ['Next Check', 'next_check'],
				['Last State Change', 'last_state_change'],
				['Notifications', 'notifications_enabled'],
				['Active Checks', 'active_checks_enabled'],
				['Acknowledged', 'problem_has_been_acknowledged']
			];

			for (var i = 0; i < fields.length; i++) {
				var val = svc[fields[i][1]];
				if (fields[i][1] === 'current_state') {
					val = svcStateMap[val] || val;
				}
				html += '<tr class="' + ((i % 2 === 0) ? 'odd' : 'even') + '">' +
					'<td style="font-weight:bold;width:200px;">' + escHtml(fields[i][0]) + '</td>' +
					'<td>' + escHtml(val) + '</td></tr>';
			}
			html += '</table>';

			var $dlg = $('<div title="Service Detail: ' + escAttr(svc.service_description) + '">' + html + '</div>');
			$dlg.dialog({
				width: 600,
				modal: true,
				buttons: {
					'Close': function() { $(this).dialog('close'); }
				},
				close: function() { $(this).remove(); }
			});
		});
	}

	/* --- command dialogs --- */

	/* The Nagios commands the dialogs offer need more than a host, an author and a
	   comment: which extra values depend on the kind of command. */
	function commandKind(cmd) {
		if (/^ACKNOWLEDGE_/.test(cmd)) {
			return 'ack';
		}

		if (/^ADD_(HOST|SVC)_COMMENT$/.test(cmd)) {
			return 'comment';
		}

		if (/^SCHEDULE_(HOST|SVC)_DOWNTIME$/.test(cmd)) {
			return 'downtime';
		}

		if (/^SCHEDULE_(HOST|SVC)_CHECK$/.test(cmd)) {
			return 'check';
		}

		return 'plain';
	}

	/* A time for an input of type datetime-local, in the browser's time zone. */
	function localInputTime(seconds) {
		var d = new Date(seconds * 1000);

		function pad(n) {
			return (n < 10 ? '0' : '') + n;
		}

		return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
	}

	/* Seconds since the epoch of a datetime-local value, NaN when it is not one. */
	function parseInputTime(value) {
		if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(String(value || ''))) {
			return NaN;
		}

		return Math.floor(new Date(value).getTime() / 1000);
	}

	/* Turns the dialog form into the parameters of the command, or names what
	   is missing or wrong: {params: {...}} or {error: '...'}. The server checks
	   the same again. */
	function buildCommandParams(form, now) {
		var cmd    = form.p_command;
		var kind   = commandKind(cmd);
		var params = {module: form.module, action: form.action, p_command: cmd, p_host_name: form.p_host_name};

		if (form.p_service_description !== undefined) {
			params.p_service_description = form.p_service_description;
		}

		if (kind === 'ack' || kind === 'comment' || kind === 'downtime') {
			if (!String(form.p_author || '').trim()) {
				return {error: t('Enter an author.')};
			}

			if (!String(form.p_comment || '').trim()) {
				return {error: t('Enter a comment.')};
			}

			params.p_author  = form.p_author;
			params.p_comment = form.p_comment;
		}

		if (kind === 'ack') {
			params.p_sticky     = form.ack_sticky ? 1 : 0;
			params.p_notify     = form.ack_notify ? 1 : 0;
			params.p_persistent = form.ack_persistent ? 1 : 0;
		} else if (kind === 'comment') {
			params.p_persistent = form.comment_persistent ? 1 : 0;
		} else if (kind === 'downtime') {
			var start = parseInputTime(form.start_time);
			var end   = parseInputTime(form.end_time);
			var fixed = form.fixed === '0' ? 0 : 1;

			if (isNaN(start) || isNaN(end)) {
				return {error: t('Enter a valid start and end time.')};
			}

			if (end <= start) {
				return {error: t('The end time must be after the start time.')};
			}

			var duration = fixed ? end - start :
				(Number.parseInt(form.duration_hours, 10) || 0) * 3600 + (Number.parseInt(form.duration_minutes, 10) || 0) * 60;

			if (duration <= 0) {
				return {error: t('A flexible downtime needs a duration.')};
			}

			params.p_start_time = start;
			params.p_end_time   = end;
			params.p_fixed      = fixed;
			params.p_trigger_id = 0;
			params.p_duration   = duration;
		} else if (kind === 'check') {
			var when = form.check_time ? parseInputTime(form.check_time) : now;

			if (isNaN(when)) {
				return {error: t('Enter a valid check time.')};
			}

			if (form.force_check) {
				params.p_command = cmd.replace(/^SCHEDULE_/, 'SCHEDULE_FORCED_');
			}

			params.p_check_time = when;
		}

		return {params: params};
	}

	function checkbox(name, label, checked) {
		return '<label><input type="checkbox" name="' + name + '" value="1"' + (checked ? ' checked' : '') + '> ' + escHtml(t(label)) + '</label> ';
	}

	function optionRow(kinds, label, field, forId) {
		return '<tr class="npc-opt" data-kinds="' + kinds + '"><td>' +
			(forId ? '<label for="' + forId + '">' + escHtml(t(label)) + '</label>' : escHtml(t(label))) +
			'</td><td>' + field + '</td></tr>';
	}

	function commandOptionRows(prefix, now) {
		return optionRow('ack comment downtime', 'Author:', '<input type="text" id="' + prefix + '-author" name="p_author" value="' + escAttr(cfg.userName) + '" maxlength="255" style="width:250px;">', prefix + '-author') +
			optionRow('ack comment downtime', 'Comment:', '<textarea id="' + prefix + '-comment" name="p_comment" rows="3" maxlength="1024" style="width:250px;"></textarea>', prefix + '-comment') +
			optionRow('ack', 'Options:', checkbox('ack_sticky', 'Sticky', true) + checkbox('ack_notify', 'Send Notification', true) + checkbox('ack_persistent', 'Persistent Comment', false)) +
			optionRow('comment', 'Options:', checkbox('comment_persistent', 'Persistent', true)) +
			optionRow('downtime', 'Start Time:', '<input type="datetime-local" id="' + prefix + '-start" name="start_time" value="' + localInputTime(now) + '">', prefix + '-start') +
			optionRow('downtime', 'End Time:', '<input type="datetime-local" id="' + prefix + '-end" name="end_time" value="' + localInputTime(now + 7200) + '">', prefix + '-end') +
			optionRow('downtime', 'Type:', '<select id="' + prefix + '-fixed" name="fixed"><option value="1">' + escHtml(t('Fixed')) + '</option>' +
				'<option value="0">' + escHtml(t('Flexible')) + '</option></select>', prefix + '-fixed') +
			optionRow('downtime', 'Flexible Duration:', '<input type="number" name="duration_hours" value="2" min="0" style="width:60px;" aria-label="' + escAttr(t('Hours')) + '"> ' +
				escHtml(t('Hours')) + ' <input type="number" name="duration_minutes" value="0" min="0" max="59" style="width:60px;" aria-label="' + escAttr(t('Minutes')) + '"> ' + escHtml(t('Minutes'))) +
			optionRow('check', 'Check Time:', '<input type="datetime-local" id="' + prefix + '-check" name="check_time" value="' + localInputTime(now) + '">', prefix + '-check') +
			optionRow('check', 'Options:', checkbox('force_check', 'Force Check', true));
	}

	function showCommandOptions($form) {
		var kind = commandKind($form.find('select[name="p_command"]').val());

		$form.find('.npc-opt').each(function() {
			$(this).toggle((' ' + $(this).data('kinds') + ' ').indexOf(' ' + kind + ' ') !== -1);
		});
	}

	function bindCommandOptions($form) {
		$form.find('select[name="p_command"]').on('change', function() {
			showCommandOptions($form);
		});

		showCommandOptions($form);
	}

	/* Sends the command. The dialog stays open with the reason when the
	   values are incomplete or Nagios refused them, and closes on success. */
	function submitCommand($form, done) {
		var formData = {};
		var $error   = $form.find('.npc-cmd-error');

		$form.serializeArray().forEach(function(item) {
			formData[item.name] = item.value;
		});

		var built = buildCommandParams(formData, Math.floor(Date.now() / 1000));

		if (built.error) {
			$error.html(escHtml(built.error));
			return;
		}

		function refused(resp) {
			$error.html(escHtml((resp && resp.msg) || t('The command failed.')));
		}

		npcPost(built.params, function(resp) {
			if (resp && resp.success) {
				done();
			} else {
				refused(resp);
			}
		}, refused);
	}

	function showCommandDialog(formId, title, options, fields) {
		var now  = Math.floor(Date.now() / 1000);
		var html = '<form id="' + formId + '">' +
			'<input type="hidden" name="module" value="nagios">' +
			'<input type="hidden" name="action" value="command">' +
			'<div class="npc-cmd-error" role="alert"></div>' +
			'<table class="cactiTable" style="width:100%;">' +
			'<tr><td><label for="' + formId + '-command">' + escHtml(t('Command:')) + '</label></td>' +
			'<td><select id="' + formId + '-command" name="p_command">';

		options.forEach(function(option) {
			html += '<option value="' + option[0] + '">' + escHtml(t(option[1])) + '</option>';
		});

		html += '</select></td></tr>' + fields + commandOptionRows(formId, now) + '</table></form>';

		var buttons = {};

		buttons[t('Submit')] = function() {
			var dialog = this;

			submitCommand($('#' + formId), function() {
				$(dialog).dialog('close');
				route(currentTab);
			});
		};

		buttons[t('Cancel')] = function() {
			$(this).dialog('close');
		};

		var $dlg = $('<div title="' + escAttr(title) + '">' + html + '</div>');
		$dlg.dialog({
			width: 520,
			modal: true,
			buttons: buttons,
			close: function() { $(this).remove(); }
		});

		bindCommandOptions($dlg.find('form'));
	}

	function readonlyRow(label, name, value) {
		return '<tr><td>' + escHtml(t(label)) + '</td>' +
			'<td><input type="text" name="' + name + '" value="' + escAttr(value) + '" readonly class="ui-state-disabled" style="width:250px;"></td></tr>';
	}

	function showHostCommandDialog(hostName) {
		showCommandDialog('npc-host-cmd-form', t('Host Command:') + ' ' + hostName, [
			['ACKNOWLEDGE_HOST_PROBLEM', 'Acknowledge Problem'],
			['ADD_HOST_COMMENT', 'Add Comment'],
			['SCHEDULE_HOST_DOWNTIME', 'Schedule Downtime'],
			['SCHEDULE_HOST_CHECK', 'Schedule Check'],
			['ENABLE_HOST_NOTIFICATIONS', 'Enable Notifications'],
			['DISABLE_HOST_NOTIFICATIONS', 'Disable Notifications']
		], readonlyRow('Host:', 'p_host_name', hostName));
	}

	function showServiceCommandDialog(hostName, svcDesc) {
		showCommandDialog('npc-svc-cmd-form', t('Service Command:') + ' ' + svcDesc, [
			['ACKNOWLEDGE_SVC_PROBLEM', 'Acknowledge Problem'],
			['ADD_SVC_COMMENT', 'Add Comment'],
			['SCHEDULE_SVC_DOWNTIME', 'Schedule Downtime'],
			['SCHEDULE_SVC_CHECK', 'Schedule Check'],
			['ENABLE_SVC_NOTIFICATIONS', 'Enable Notifications'],
			['DISABLE_SVC_NOTIFICATIONS', 'Disable Notifications']
		], readonlyRow('Host:', 'p_host_name', hostName) + readonlyRow('Service:', 'p_service_description', svcDesc));
	}

	/* --- tab routing --- */

	/* Marks the NPC tab of the view shown, which a totals link can change.
	   Only the links of the NPC tabs carry module=layout. */
	function markTab(tab) {
		$('.tabs a[href*="module=layout"]').each(function() {
			var match = /[?&]tab=([a-z]+)/.exec(String($(this).attr('href') || ''));

			$(this).toggleClass('selected', match !== null && match[1] === tab);
		});
	}

	function route(tab, state) {
		if (tab !== currentTab) {
			markTab(tab);
		}

		currentTab = tab;
		viewVersion++;
		Object.keys(requests).forEach(function(key) { requests[key].abort(); });
		requests = {};
		pendingGets = {};
		/* stop any running refresh timers */
		for (var key in refreshTimers) {
			stopAutoRefresh(key);
		}

		switch (tab) {
			case 'hosts':
				renderHosts(state);
				break;
			case 'services':
				renderServices(state);
				break;
			case 'comments':
				renderComments();
				break;
			case 'downtime':
				renderDowntime();
				break;
			case 'eventlog':
				renderEventLog();
				break;
			case 'process':
				renderProcessInfo();
				break;
			case 'import':
				/* drawn by the server */
				break;
			default:
				renderDashboard();
				break;
		}
	}

	/* --- init --- */

	$(function() {
		route(cfg.currentTab);
	});

	/* public API for extensibility */
	return {
		route: route,
		npcGet: npcGet,
		npcPost: npcPost,
		showHostDetail: showHostDetail,
		rowsOf: rowsOf,
		summaryRows: summaryRows,
		escAttr: escAttr,
		commandKind: commandKind,
		buildCommandParams: buildCommandParams,
		formatDuration: formatDuration,
		sortServices: sortServices,
		parseInputTime: parseInputTime,
		localInputTime: localInputTime,
		showServiceDetail: showServiceDetail
	};

})(jQuery);

/* The Node tests load this file with require(); browsers have no module object. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = npc;
}
