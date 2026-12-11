'use strict';

const test = require('node:test');
const assert = require('node:assert');
const {load} = require('./harness');

const hostRows = [{host_object_id: 10, host_name: 'web1', address: '192.0.2.10', current_state: 1, output: 'down', last_check: 'now'}];

function gridResponse(rows) {
	return {response: {value: {items: rows, total_count: rows.length, version: 1}}};
}

test('lists hosts from the grid response shape', () => {
	const env = load({config: {currentTab: 'hosts'}, responses: {'hosts/getHosts': gridResponse(hostRows)}});

	env.npc.route('hosts');

	assert.match(env.html['#npc-host-table'], /web1/);
	assert.match(env.html['#npc-host-table'], /<td class="npc-status hostDown">Down<\/td>/);
});

test('lists hosts from the data response shape', () => {
	const env = load({responses: {'hosts/getHosts': {totalCount: 1, data: hostRows}}});

	env.npc.route('hosts');

	assert.match(env.html['#npc-host-table'], /web1/);
});

test('keeps the CSRF token out of the query string of GET requests', () => {
	const env = load({responses: {'hosts/getHosts': gridResponse(hostRows)}});

	env.npc.route('hosts');

	const gets = env.requests.filter((request) => request.method === 'GET');
	assert.ok(gets.length > 0);
	gets.forEach((request) => assert.ok(!('__csrf_magic' in request.params)));
});

test('shows the empty message when a response has no rows', () => {
	const env = load({responses: {'hosts/getHosts': gridResponse([])}});

	env.npc.route('hosts');

	assert.match(env.html['#npc-host-table'], /No records found/);
});

test('lists services, comments and log entries from the grid response shape', () => {
	const env = load({responses: {
		'services/getServices': gridResponse([{host_name: 'web1', service_description: 'Load', service_object_id: 3, current_state: 2, output: 'high'}]),
		'comments/getHostComments': gridResponse([{host_name: 'web1', author_name: 'ann', comment_data: 'looking', comment_time: 't', is_persistent: 1, internal_comment_id: 4}]),
		'comments/getServiceComments': gridResponse([{host_name: 'web1', service_description: 'Load', author_name: 'bob', comment_data: 'checked', comment_time: 't'}]),
		'logentries/getLogs': gridResponse([{entry_time: 't', logentry_data: 'restart requested'}])
	}});

	env.npc.route('services');
	assert.match(env.html['#npc-svc-table'], /Load/);

	env.npc.route('comments');
	assert.match(env.html['#npc-comments-table'], /looking/);
	assert.match(env.html['#npc-comments-table'], /checked/);

	env.npc.route('eventlog');
	assert.match(env.html['#npc-eventlog-table'], /restart requested/);
});

test('renders the state counts of the host and service summaries', () => {
	const env = load({responses: {
		'hosts/summary': {totalCount: 1, data: [{down: 2, unreachable: 0, up: 9, pending: 1}]},
		'services/summary': {totalCount: 1, data: [{critical: 3, warning: 4, unknown: 0, ok: 40, pending: 0}]},
		'hosts/getHosts': gridResponse([]),
		'services/getServices': gridResponse([])
	}});

	env.npc.route('dashboard');

	const hosts = env.html['#npc-summary-row'];
	assert.match(hosts, /<td class="">Down<\/td><td class="">2<\/td>/);
	assert.match(hosts, /<td class="">Up<\/td><td class="">9<\/td>/);
	assert.match(hosts, /<td class="">Critical<\/td><td class="">3<\/td>/);
	assert.match(hosts, /<td class="">Ok<\/td><td class="">40<\/td>/);
});

test('shows the property names of the process information', () => {
	const env = load({responses: {'nagios/getProcessInfoGrid': {totalCount: 2, data: [
		{name: 'Nagios Version', value: '4.5'},
		{name: 'Process ID', value: '321'}
	]}}});

	env.npc.route('process');

	assert.match(env.html['#npc-process-table'], /<td class="">Nagios Version<\/td><td class="">4\.5<\/td>/);
	assert.match(env.html['#npc-process-table'], /<td class="">Process ID<\/td><td class="">321<\/td>/);
});

/* Values built inside the vm context have that context's prototypes. */
function plain(value) {
	return JSON.parse(JSON.stringify(value));
}

test('rowsOf accepts either shape and nothing else', () => {
	const env = load({});

	assert.deepStrictEqual(plain(env.npc.rowsOf({data: [1]})), [1]);
	assert.deepStrictEqual(plain(env.npc.rowsOf(gridResponse([2]))), [2]);
	assert.deepStrictEqual(plain(env.npc.rowsOf({data: 'x'})), []);
	assert.deepStrictEqual(plain(env.npc.rowsOf(null)), []);
});

const quoted = 'a"b\'c';

test('escapes quotes in values placed inside attributes', () => {
	const env = load({});

	assert.strictEqual(env.npc.escAttr(quoted), 'a&quot;b&#39;c');
	assert.strictEqual(env.npc.escAttr('<b>&'), '&lt;b&gt;&amp;');
});

test('keeps a host name with quotes inside its attributes in the host grid', () => {
	const rows = [{host_object_id: 10, host_name: quoted, address: 'x', current_state: 0, output: '', last_check: ''}];
	const env  = load({config: {canCommand: true}, responses: {'hosts/getHosts': gridResponse(rows)}});

	env.npc.route('hosts');

	assert.match(env.html['#npc-host-table'], /data-host="a&quot;b&#39;c"/);
	assert.ok(!env.html['#npc-host-table'].includes('data-host="a"'));
});

test('keeps a service description with quotes inside its attributes in the service grid', () => {
	const rows = [{host_name: 'web1', service_description: quoted, service_object_id: 3, current_state: 0, output: ''}];
	const env  = load({config: {canCommand: true}, responses: {'services/getServices': gridResponse(rows)}});

	env.npc.route('services');

	assert.match(env.html['#npc-svc-table'], /data-svc="a&quot;b&#39;c"/);
});

test('keeps the user name with quotes inside the value attribute of the command dialog', () => {
	const rows = [{host_object_id: 10, host_name: 'web1', address: 'x', current_state: 0, output: '', last_check: ''}];
	const env  = load({config: {userName: quoted}, responses: {'hosts/getHosts': gridResponse(rows)}});

	env.npc.route('hosts');
	env.handlers['#npc-host-table click .npc-cmd-link'].call({__data: {host: 'web1'}}, {preventDefault() {}});

	assert.match(env.dialogs[0].markup, /name="p_author" value="a&quot;b&#39;c"/);
	/* the server writes the logged-in user as author, so the field is not editable */
	assert.match(env.dialogs[0].markup, /name="p_author"[^>]* readonly>/);
});

test('names the kind of each command the dialogs offer', () => {
	const env = load({});
	const kinds = {
		ACKNOWLEDGE_HOST_PROBLEM: 'ack',
		ACKNOWLEDGE_SVC_PROBLEM: 'ack',
		ADD_HOST_COMMENT: 'comment',
		ADD_SVC_COMMENT: 'comment',
		SCHEDULE_HOST_DOWNTIME: 'downtime',
		SCHEDULE_SVC_DOWNTIME: 'downtime',
		SCHEDULE_HOST_CHECK: 'check',
		SCHEDULE_SVC_CHECK: 'check',
		ENABLE_HOST_NOTIFICATIONS: 'plain',
		DISABLE_SVC_NOTIFICATIONS: 'plain'
	};

	Object.keys(kinds).forEach((cmd) => assert.strictEqual(env.npc.commandKind(cmd), kinds[cmd], cmd));
});

const base = {module: 'nagios', action: 'command', p_host_name: 'web1', p_author: 'ann', p_comment: 'x'};

test('completes an acknowledgement with its flags', () => {
	const env = load({});

	assert.deepStrictEqual(plain(env.npc.buildCommandParams(Object.assign({p_command: 'ACKNOWLEDGE_HOST_PROBLEM', ack_sticky: '1', ack_notify: '1'}, base), 100)),
		{params: Object.assign({p_command: 'ACKNOWLEDGE_HOST_PROBLEM', p_sticky: 1, p_notify: 1, p_persistent: 0}, base)});
	assert.deepStrictEqual(plain(env.npc.buildCommandParams(Object.assign({p_command: 'ACKNOWLEDGE_HOST_PROBLEM', ack_persistent: '1'}, base), 100)).params,
		Object.assign({p_command: 'ACKNOWLEDGE_HOST_PROBLEM', p_sticky: 0, p_notify: 0, p_persistent: 1}, base));
});

test('completes a comment with its persistence flag', () => {
	const env  = load({});
	const form = Object.assign({p_command: 'ADD_SVC_COMMENT', p_service_description: 'Load'}, base);

	assert.strictEqual(env.npc.buildCommandParams(Object.assign({comment_persistent: '1', ack_persistent: ''}, form), 100).params.p_persistent, 1);
	assert.strictEqual(env.npc.buildCommandParams(Object.assign({ack_persistent: '1'}, form), 100).params.p_persistent, 0);
	assert.strictEqual(env.npc.buildCommandParams(form, 100).params.p_service_description, 'Load');
});

test('completes a fixed downtime from its start and end', () => {
	const env    = load({});
	const start  = env.npc.parseInputTime('2026-01-01T10:00');
	const params = plain(env.npc.buildCommandParams(Object.assign({
		p_command: 'SCHEDULE_HOST_DOWNTIME', start_time: '2026-01-01T10:00', end_time: '2026-01-01T11:30', fixed: '1', duration_hours: '9'
	}, base), 1000).params);

	assert.deepStrictEqual(params, Object.assign({
		p_command: 'SCHEDULE_HOST_DOWNTIME', p_start_time: start, p_end_time: start + 5400, p_fixed: 1, p_trigger_id: 0, p_duration: 5400
	}, base));
});

test('completes a flexible downtime with its duration', () => {
	const env    = load({});
	const params = env.npc.buildCommandParams(Object.assign({
		p_command: 'SCHEDULE_SVC_DOWNTIME', start_time: '2026-01-01T10:00', end_time: '2026-01-01T18:00', fixed: '0', duration_hours: '1', duration_minutes: '30'
	}, base), 1000).params;

	assert.strictEqual(params.p_fixed, 0);
	assert.strictEqual(params.p_duration, 5400);
});

test('names what is missing or wrong instead of building the command', () => {
	const env = load({});
	const cases = [
		[{p_command: 'ACKNOWLEDGE_HOST_PROBLEM', p_author: ' '}, 'Enter an author.'],
		[{p_command: 'ADD_HOST_COMMENT', p_comment: ''}, 'Enter a comment.'],
		[{p_command: 'SCHEDULE_HOST_DOWNTIME', start_time: 'tomorrow', end_time: '2026-01-01T11:00'}, 'Enter a valid start and end time.'],
		[{p_command: 'SCHEDULE_HOST_DOWNTIME', start_time: '2026-01-01T11:00', end_time: '2026-01-01T11:00'}, 'The end time must be after the start time.'],
		[{p_command: 'SCHEDULE_HOST_DOWNTIME', start_time: '2026-01-01T11:00', end_time: '2026-01-01T12:00', fixed: '0', duration_hours: '0', duration_minutes: '0'}, 'A flexible downtime needs a duration.'],
		[{p_command: 'SCHEDULE_HOST_CHECK', check_time: '01/01/2026'}, 'Enter a valid check time.']
	];

	cases.forEach(([form, error]) => {
		assert.deepStrictEqual(plain(env.npc.buildCommandParams(Object.assign({}, base, form), 1000)), {error}, error);
	});
});

test('schedules a check at the chosen time, forced when asked', () => {
	const env = load({});

	assert.deepStrictEqual(plain(env.npc.buildCommandParams({p_command: 'SCHEDULE_HOST_CHECK', p_host_name: 'web1'}, 1000).params),
		{p_command: 'SCHEDULE_HOST_CHECK', p_host_name: 'web1', p_check_time: 1000});

	const forced = env.npc.buildCommandParams({p_command: 'SCHEDULE_SVC_CHECK', p_host_name: 'web1', p_service_description: 'Load', check_time: '2026-01-01T10:00', force_check: '1'}, 1000).params;

	assert.strictEqual(forced.p_command, 'SCHEDULE_FORCED_SVC_CHECK');
	assert.strictEqual(forced.p_check_time, env.npc.parseInputTime('2026-01-01T10:00'));
});

test('sends only the host and service for the other commands', () => {
	const env  = load({});
	const form = {p_command: 'ENABLE_HOST_NOTIFICATIONS', p_host_name: 'web1', ack_sticky: '1', p_comment: 'x'};

	assert.deepStrictEqual(plain(env.npc.buildCommandParams(form, 1000)), {params: {p_command: 'ENABLE_HOST_NOTIFICATIONS', p_host_name: 'web1'}});
});

test('writes and reads the time of a datetime-local input in local time', () => {
	const env = load({});

	assert.strictEqual(env.npc.parseInputTime(env.npc.localInputTime(1767261600)), 1767261600);
	assert.ok(Number.isNaN(env.npc.parseInputTime('')));
	assert.ok(Number.isNaN(env.npc.parseInputTime('2026-01-01')));
});

function openHostDialog(extra) {
	const rows = [{host_object_id: 10, host_name: 'web1', address: 'x', current_state: 0, output: '', last_check: ''}];
	const env  = load(Object.assign({responses: {'hosts/getHosts': gridResponse(rows)}}, extra));

	env.npc.route('hosts');
	env.handlers['#npc-host-table click .npc-cmd-link'].call({__data: {host: 'web1'}}, {preventDefault() {}});

	return env;
}

test('sends the extra values when a host acknowledgement is submitted', () => {
	const env = openHostDialog({forms: {'#npc-host-cmd-form': [
		{name: 'module', value: 'nagios'},
		{name: 'action', value: 'command'},
		{name: 'p_command', value: 'ACKNOWLEDGE_HOST_PROBLEM'},
		{name: 'p_host_name', value: 'web1'},
		{name: 'p_author', value: 'admin'},
		{name: 'p_comment', value: 'looking'},
		{name: 'ack_sticky', value: '1'},
		{name: 'comment_persistent', value: '1'}
	]}});
	let closed = false;

	env.dialogs[0].settings.buttons.Submit.call({dialog(action) { closed = action === 'close'; }});

	const post = env.requests.filter((request) => request.method === 'POST')[0].params;
	assert.strictEqual(post.p_sticky, 1);
	assert.strictEqual(post.p_notify, 0);
	assert.strictEqual(post.p_persistent, 0);
	assert.strictEqual(post.module, 'nagios');
	assert.strictEqual(post.action, 'command');
	assert.strictEqual(post.__csrf_magic, 'token');
	assert.ok(closed);
});

test('keeps the dialog open with the reason when a value is missing', () => {
	const env = openHostDialog({forms: {'#npc-host-cmd-form': [
		{name: 'p_command', value: 'ADD_HOST_COMMENT'},
		{name: 'p_host_name', value: 'web1'},
		{name: 'p_author', value: 'admin'},
		{name: 'p_comment', value: ''}
	]}});
	let closed = false;

	env.dialogs[0].settings.buttons.Submit.call({dialog() { closed = true; }});

	assert.strictEqual(env.requests.filter((request) => request.method === 'POST').length, 0);
	assert.strictEqual(env.html['.npc-cmd-error'], 'Enter a comment.');
	assert.ok(!closed);
});

test('shows only the options that fit the selected command', () => {
	const elements = [{__data: {kinds: 'ack'}}, {__data: {kinds: 'ack comment'}}, {__data: {kinds: 'downtime'}}];

	openHostDialog({
		values: {'select[name="p_command"]': 'ADD_HOST_COMMENT'},
		elements: {'.npc-opt': elements}
	});

	assert.deepStrictEqual(elements.map((element) => element.__shown), [false, true, false]);
});

test('reports a refused command in the dialog, escaped, and keeps it open', () => {
	const env = openHostDialog({
		postResponse: {success: false, msg: '<b>host_name</b> is not valid.'},
		forms: {'#npc-host-cmd-form': [{name: 'p_command', value: 'ENABLE_HOST_NOTIFICATIONS'}]}
	});
	let closed = false;

	env.dialogs[0].settings.buttons.Submit.call({dialog() { closed = true; }});

	assert.strictEqual(env.html['.npc-cmd-error'], '&lt;b&gt;host_name&lt;/b&gt; is not valid.');
	assert.deepStrictEqual(env.alerts, []);
	assert.ok(!closed);
});

const serviceRows = [{host_name: 'web1', service_description: quoted, service_object_id: 3, current_state: 2, output: 'high', last_check: 't'}];

function clickHandler(env, key, data) {
	return env.handlers[key].call({__data: data}, {preventDefault() {}});
}

test('opens the host detail dialog with the host name escaped in its title', () => {
	const rows = [{host_object_id: 10, host_name: quoted, address: 'x', current_state: 1, output: 'down', last_check: 't'}];
	const env  = load({responses: {'hosts/getHosts': gridResponse(rows)}});

	env.npc.route('hosts');
	clickHandler(env, '#npc-host-table click .npc-host-link', {id: 10});

	assert.strictEqual(env.requests[env.requests.length - 1].params.p_id, 10);
	assert.match(env.dialogs[0].markup, /^<div title="Host Detail: a&quot;b&#39;c">/);
	assert.match(env.dialogs[0].markup, /Down/);
});

test('shows nothing when the host detail request finds no host', () => {
	const env = load({responses: {'hosts/getHosts': gridResponse([])}});

	env.npc.showHostDetail(10);

	assert.strictEqual(env.dialogs.length, 0);
});

test('opens the service detail dialog with the description escaped in its title', () => {
	const env = load({responses: {'services/getServices': gridResponse(serviceRows)}});

	env.npc.route('services');
	clickHandler(env, '#npc-svc-table click .npc-svc-link', {id: 3});

	assert.match(env.dialogs[0].markup, /^<div title="Service Detail: a&quot;b&#39;c">/);
	assert.match(env.dialogs[0].markup, /Critical/);
});

test('shows nothing when the service detail request finds no service', () => {
	const env = load({responses: {'services/getServices': gridResponse([])}});

	env.npc.showServiceDetail(3);

	assert.strictEqual(env.dialogs.length, 0);
});

test('submits a service command with the service and the completed values', () => {
	const env = load({responses: {'services/getServices': gridResponse(serviceRows)}, forms: {'#npc-svc-cmd-form': [
		{name: 'p_command', value: 'SCHEDULE_SVC_DOWNTIME'},
		{name: 'p_host_name', value: 'web1'},
		{name: 'p_service_description', value: 'Load'},
		{name: 'p_author', value: 'admin'},
		{name: 'p_comment', value: 'tuning'},
		{name: 'start_time', value: '2026-01-01T10:00'},
		{name: 'end_time', value: '2026-01-01T10:15'},
		{name: 'fixed', value: '1'},
		{name: 'duration_minutes', value: '45'}
	]}});

	env.npc.route('services');
	clickHandler(env, '#npc-svc-table click .npc-svc-cmd-link', {host: 'web1', svc: 'Load'});

	assert.match(env.dialogs[0].markup, /title="Service Command: Load"/);
	assert.match(env.dialogs[0].markup, /name="p_service_description" value="Load"/);

	env.dialogs[0].settings.buttons.Submit.call({dialog() {}});

	const post = env.requests.filter((request) => request.method === 'POST')[0].params;
	assert.strictEqual(post.p_duration, 900);
	assert.strictEqual(post.p_fixed, 1);
	assert.strictEqual(post.p_end_time - post.p_start_time, 900);
	assert.strictEqual(post.p_service_description, 'Load');
	assert.strictEqual(post.duration_minutes, undefined);
});

test('closes a command dialog on cancel without sending anything', () => {
	const env = openHostDialog({});

	env.dialogs[0].settings.buttons.Cancel.call({dialog() {}});

	assert.strictEqual(env.requests.filter((request) => request.method === 'POST').length, 0);
});

const commentRows = [{host_name: 'web1', author_name: 'ann', comment_data: 'x', comment_time: 't', is_persistent: 0, internal_comment_id: 4}];

function commentEnv() {
	return load({responses: {'comments/getHostComments': gridResponse(commentRows), 'comments/getServiceComments': gridResponse([])}});
}

test('deletes a host comment after confirmation', () => {
	const env = commentEnv();

	env.npc.route('comments');
	clickHandler(env, '#npc-comments-table click .npc-del-comment', {id: 4});

	const post = env.requests.filter((request) => request.method === 'POST')[0].params;
	assert.strictEqual(post.p_command, 'DEL_HOST_COMMENT');
	assert.strictEqual(post.p_comment_id, 4);
});

test('keeps a host comment when the user declines the confirmation', () => {
	const env = commentEnv();

	env.npc.route('comments');
	global.confirm = () => false;
	clickHandler(env, '#npc-comments-table click .npc-del-comment', {id: 4});

	assert.strictEqual(env.requests.filter((request) => request.method === 'POST').length, 0);
});

test('lists host and service downtime from the grid response shape', () => {
	const env = load({responses: {
		'downtime/getHostDowntime': gridResponse([{host_name: 'web1', author_name: 'ann', comment_data: 'patching', scheduled_start_time: 's', scheduled_end_time: 'e', is_fixed: 1}]),
		'downtime/getServiceDowntime': gridResponse([{host_name: 'web1', service_description: 'Load', author_name: 'bob', comment_data: 'tuning', scheduled_start_time: 's', scheduled_end_time: 'e'}])
	}});

	env.npc.route('downtime');

	assert.match(env.html['#npc-downtime-table'], /patching/);
	assert.match(env.html['#npc-downtime-table'], /tuning/);
});

test('reloads the host and service lists for the problems filter and the totals links', () => {
	const env = load({responses: {
		'hosts/getHosts': gridResponse(hostRows),
		'services/getServices': gridResponse(serviceRows)
	}});

	env.npc.route('hosts');
	env.handlers['#npc-problems change '].call({checked: true});
	env.npc.route('services');
	clickHandler(env, '#npc-content click .npc-state-filter', {view: 'services', state: 'critical'});
	clickHandler(env, '#npc-content click .npc-state-filter', {view: 'hosts', state: 'down'});

	const lists = env.requests.filter((request) => /^get/.test(request.params.action));
	assert.deepStrictEqual(lists.map((request) => request.params.action + ' ' + request.params.p_state),
		['getHosts any', 'getHosts not_ok', 'getServices any', 'getServices critical', 'getHosts down']);
	assert.ok(env.requests.filter((request) => /^get/.test(request.params.action)).every((request) => request.params.limit === 1000));
});

test('opens the service command dialog options for each kind of command', () => {
	const elements = [{__data: {kinds: 'ack'}}, {__data: {kinds: 'downtime'}}];
	const env      = load({
		values: {'select[name="p_command"]': 'SCHEDULE_SVC_DOWNTIME'},
		elements: {'.npc-opt': elements},
		responses: {'services/getServices': gridResponse(serviceRows)}
	});

	env.npc.route('services');
	clickHandler(env, '#npc-svc-table click .npc-svc-cmd-link', {host: 'web1', svc: 'Load'});

	assert.deepStrictEqual(elements.map((element) => element.__shown), [false, true]);
});

test('shows the options again when another command is selected in the dialog', () => {
	const elements = [{__data: {kinds: 'ack'}}, {__data: {kinds: 'downtime'}}];
	const values   = {'select[name="p_command"]': 'ACKNOWLEDGE_HOST_PROBLEM'};
	const env      = openHostDialog({values, elements: {'.npc-opt': elements}});

	assert.deepStrictEqual(elements.map((element) => element.__shown), [true, false]);

	values['select[name="p_command"]'] = 'SCHEDULE_HOST_DOWNTIME';
	env.handlers['select[name="p_command"] change '].call({});

	assert.deepStrictEqual(elements.map((element) => element.__shown), [false, true]);
});

test('opens the tab named in the page configuration when the page is ready', () => {
	const env = load({config: {currentTab: 'process'}, responses: {'nagios/getProcessInfoGrid': {data: [{name: 'Nagios Version', value: '4.5'}]}}});

	env.ready();

	assert.match(env.html['#npc-process-table'], /Nagios Version/);
});

test('opens the dashboard for a tab it does not know', () => {
	const env = load({config: {currentTab: 'nonsense'}});

	env.ready();

	assert.ok(env.requests.some((request) => request.params.module === 'hosts' && request.params.action === 'summary'));
});

test('ignores a superseded filter response even if it arrives after cancellation', () => {
	const env = load({defer: true});
	const lists = () => env.requests.filter((request) => request.params.action === 'getHosts');
	env.npc.route('hosts');
	env.handlers['#npc-problems change '].call({checked: true});
	assert.strictEqual(lists()[0].aborted, true);
	lists()[1].resolve(gridResponse([{...hostRows[0], host_name: 'new-filter'}]));
	lists()[0].resolve(gridResponse([{...hostRows[0], host_name: 'obsolete'}]));
	assert.match(env.html['#npc-host-table'], /new-filter/);
	assert.doesNotMatch(env.html['#npc-host-table'], /obsolete/);
});

test('does not overlap refreshes and resumes after a failed request', () => {
	const env = load({defer: true});
	const lists = () => env.requests.filter((request) => request.params.action === 'getServices');
	env.npc.route('services');
	[...env.timers.values()][0]();
	assert.strictEqual(lists().length, 1);
	lists()[0].reject();
	[...env.timers.values()][0]();
	assert.strictEqual(lists().length, 2);
});

test('ignores responses from a previous view and stops its refreshes', () => {
	const env = load({defer: true});
	env.npc.route('hosts');
	env.npc.route('dashboard');
	env.requests[0].resolve(gridResponse(hostRows));
	assert.strictEqual(env.html['#npc-host-table'], undefined);
	assert.strictEqual(env.timers.size, 0);
});

test('shows the host and service totals with the problems and all types', () => {
	const env = load({responses: {
		'hosts/summary': {data: [{down: 2, unreachable: 1, up: 9, pending: 0}]},
		'services/summary': {data: [{critical: 3, warning: 4, unknown: 0, ok: 40, pending: 1}]},
		'services/getServices': gridResponse([])
	}});

	env.npc.route('services');

	const hosts = env.html['#npc-host-totals'];
	const svcs  = env.html['#npc-svc-totals'];

	assert.match(hosts, /Host Status Totals/);
	assert.match(hosts, /<td class="npc-count npc-status hostUp">9<\/td><td class="npc-count npc-status hostDown">2<\/td><td class="npc-count npc-status hostUnreachable">1<\/td><td class="npc-count">0<\/td>/);
	assert.match(hosts, /data-view="hosts" data-state="not_ok">All Problems<\/a>.*<td class="npc-count npc-status npc-problems">3<\/td><td class="npc-count">12<\/td>/);
	assert.match(svcs, /<td class="npc-count npc-status svcOk">40<\/td><td class="npc-count npc-status svcWarning">4<\/td><td class="npc-count">0<\/td><td class="npc-count npc-status svcCritical">3<\/td><td class="npc-count npc-status svcPending">1<\/td>/);
	assert.match(svcs, /<td class="npc-count npc-status npc-problems">7<\/td><td class="npc-count">48<\/td>/);
	assert.match(env.html['#npc-content'], /Service Status Details For All Hosts/);
	assert.match(env.html['#npc-content'], /Updated every 60 seconds/);
});

test('lists services by host with the host name on its first row only', () => {
	const rows = [
		{host_name: 'web1', service_description: 'Load', service_object_id: 3, current_state: 2, output: 'high', last_check: 't1', state_duration: 93784, current_check_attempt: 3, max_check_attempts: 3, local_graph_id: 42},
		{host_name: 'db1', service_description: 'MySQL', service_object_id: 5, current_state: 0, output: 'ok', last_check: 't2', state_duration: 5, current_check_attempt: 1, max_check_attempts: 3, local_graph_id: null},
		{host_name: 'web1', service_description: 'HTTP', service_object_id: 4, current_state: 1, output: '<script>alert(1)</script>', last_check: 't3', state_duration: 0, current_check_attempt: 1, max_check_attempts: 3, local_graph_id: 0}
	];
	const env = load({config: {cactiUrl: '/cacti/'}, responses: {'services/getServices': gridResponse(rows)}});

	env.npc.route('services');

	const html  = env.html['#npc-svc-table'];
	const order = [...html.matchAll(/class="npc-svc-link" data-id="(\d+)"/g)].map((m) => m[1]);

	assert.deepStrictEqual(order, ['5', '4', '3']);
	assert.strictEqual((html.match(/<td>web1<\/td>/g) || []).length, 1);
	assert.match(html, /<tr class="selectable tableRow odd"><td><\/td><td><a href="#" class="npc-svc-link" data-id="3">Load<\/a><\/td><td class="npc-status svcCritical">Critical<\/td><td>t1<\/td><td>1d 2h 3m 4s<\/td><td>3\/3<\/td><td>high<\/td><td><a href="\/cacti\/graph\.php\?action=view&amp;local_graph_id=42&amp;rra_id=all" title="Graph">Graph<\/a><\/td><\/tr>/);
	assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
	assert.doesNotMatch(html, /<script>/);
	assert.doesNotMatch(html, /npc-svc-cmd-link/);
	assert.match(html, /Status Information/);
});

test('offers the commands only to a user who may send them', () => {
	const env = load({config: {canCommand: true}, responses: {'services/getServices': gridResponse(serviceRows)}});

	env.npc.route('services');

	assert.match(env.html['#npc-svc-table'], /class="npc-svc-cmd-link" data-host="web1"/);
});

test('says how many rows the list shows when there are more', () => {
	const env = load({responses: {'hosts/getHosts': {response: {value: {items: hostRows, total_count: 1500}}}}});

	env.npc.route('hosts');

	assert.strictEqual(env.html['#npc-shown'], 'Showing 1 of 1500');
	assert.ok(env.html['#npc-updated'].length > 0);
});

test('formats state durations the way Nagios does', () => {
	const env = load({});

	assert.strictEqual(env.npc.formatDuration(0), '0d 0h 0m 0s');
	assert.strictEqual(env.npc.formatDuration('90061'), '1d 1h 1m 1s');
	assert.strictEqual(env.npc.formatDuration(null), '');
	assert.strictEqual(env.npc.formatDuration(-3), '');
});

test('shows the interface text in the language the page passes', () => {
	const env = load({config: {text: {Critical: 'Kritisch', 'Host Status Totals': 'Host-Status'}}, responses: {
		'hosts/summary': {data: [{down: 0, unreachable: 0, up: 1, pending: 0}]},
		'services/getServices': gridResponse(serviceRows)
	}});

	env.npc.route('services');

	assert.match(env.html['#npc-svc-table'], /<td class="npc-status svcCritical">Kritisch<\/td>/);
	assert.match(env.html['#npc-host-totals'], /Host-Status/);
});

test('reloads the open tab after a command succeeds', () => {
	const env = openHostDialog({forms: {'#npc-host-cmd-form': [{name: 'p_command', value: 'ENABLE_HOST_NOTIFICATIONS'}, {name: 'p_host_name', value: 'web1'}]}});
	const before = env.requests.filter((request) => request.params.action === 'getHosts').length;

	env.dialogs[0].settings.buttons.Submit.call({dialog() {}});

	assert.strictEqual(env.requests.filter((request) => request.params.action === 'getHosts').length, before + 1);
});

test('offers the fields of every kind of command in the dialog', () => {
	const env = openHostDialog({});
	const markup = env.dialogs[0].markup;

	['name="ack_sticky" value="1" checked', 'name="ack_notify" value="1" checked', 'name="ack_persistent" value="1">',
		'name="comment_persistent" value="1" checked', 'type="datetime-local"', 'name="start_time"', 'name="end_time"',
		'<option value="0">Flexible</option>', 'name="duration_hours"', 'name="check_time"', 'name="force_check" value="1" checked',
		'class="npc-cmd-error" role="alert"'].forEach((field) => assert.ok(markup.includes(field), field));
});

test('fills the counts into a translation that reorders them', () => {
	const env = load({config: {text: {'Showing {shown} of {total}': '{total} gesamt, {shown} angezeigt'}},
		responses: {'hosts/getHosts': {response: {value: {items: hostRows, total_count: 1500}}}}});

	env.npc.route('hosts');

	assert.strictEqual(env.html['#npc-shown'], '1500 gesamt, 1 angezeigt');
});

test('marks the tab of the list a totals link opens', () => {
	const tabs = [
		{__attrs: {href: 'npc.php?module=layout&action=drawFrame&tab=hosts'}},
		{__attrs: {href: 'npc.php?module=layout&action=drawFrame&tab=services'}},
		{__attrs: {}}
	];
	const env = load({elements: {'.tabs a[href*="module=layout"]': tabs}, responses: {'services/getServices': gridResponse([])}});

	env.npc.route('services');
	assert.deepStrictEqual(tabs.map((tab) => tab.__classes.selected), [false, true, false]);

	clickHandler(env, '#npc-content click .npc-state-filter', {view: 'hosts', state: 'down'});
	assert.deepStrictEqual(tabs.map((tab) => tab.__classes.selected), [true, false, false]);
	assert.match(env.html['#npc-content'], /Host Status Details For All Hosts/);
});

test('reports a command the server could not run, such as an unreachable Livestatus', () => {
	const form = {'#npc-host-cmd-form': [{name: 'p_command', value: 'ENABLE_HOST_NOTIFICATIONS'}, {name: 'p_host_name', value: 'web1'}]};
	const down = openHostDialog({forms: form, postFailure: {responseJSON: {success: false, msg: 'The Livestatus request failed: refused'}}});

	down.dialogs[0].settings.buttons.Submit.call({dialog() {}});
	assert.strictEqual(down.html['.npc-cmd-error'], 'The Livestatus request failed: refused');

	const other = openHostDialog({forms: form, postFailure: {status: 500}});

	other.dialogs[0].settings.buttons.Submit.call({dialog() {}});
	assert.strictEqual(other.html['.npc-cmd-error'], 'The command failed.');
});

test('leaves the last check empty for an object Nagios has not checked yet', () => {
	const rows = [{host_object_id: 10, host_name: 'new1', current_state: -1, output: '', last_check: '0000-00-00 00:00:00', state_duration: null}];
	const env  = load({responses: {'hosts/getHosts': gridResponse(rows)}});

	env.npc.route('hosts');

	assert.match(env.html['#npc-host-table'], /<td class="npc-status hostPending">Pending<\/td><td><\/td><td><\/td>/);
});

test('leaves the Import tab to the server', () => {
	const env = load({config: {currentTab: 'import'}});

	env.ready();

	assert.strictEqual(env.requests.length, 0);
	assert.strictEqual(env.html['#npc-content'], undefined);
});
