'use strict';

/*
 * Runs js/npc.js against a minimal stand-in for jQuery and the DOM, so the
 * rendering code can be exercised without a browser. The stand-in records the
 * HTML written to each selector, the requests sent, the dialogs opened and the
 * event handlers registered.
 *
 * Text escaping follows what a browser does for a text node: & < > only, quotes
 * stay as they are.
 */

const path = require('path');

const script = path.join(__dirname, '../../js/npc.js');

function load(options) {
	const opts = options || {};
	const env = {
		html: {},
		requests: [],
		dialogs: [],
		handlers: {},
		alerts: []
	};
	const ready = [];

	function wrap(target) {
		const sel = typeof target === 'string' ? target : null;
		const obj = {
			html(value) {
				if (value === undefined) {
					return env.html[sel] || '';
				}
				env.html[sel] = value;
				return obj;
			},
			append(value) {
				env.html[sel] = (env.html[sel] || '') + value;
				return obj;
			},
			off() {
				return obj;
			},
			on(event, a, b) {
				env.handlers[(sel || 'element') + ' ' + event + ' ' + (typeof a === 'string' ? a : '')] = typeof a === 'function' ? a : b;
				return obj;
			},
			val() {
				return (opts.values || {})[sel];
			},
			data(name) {
				return target && target.__data ? target.__data[name] : undefined;
			},
			find(selector) {
				return wrap(selector);
			},
			each(fn) {
				((opts.elements || {})[sel] || []).forEach((element, index) => fn.call(element, index, element));
				return obj;
			},
			attr(name) {
				return target && target.__attrs ? target.__attrs[name] : undefined;
			},
			toggleClass(name, on) {
				if (target && typeof target === 'object') {
					target.__classes = Object.assign({}, target.__classes, {[name]: on});
				}
				return obj;
			},
			toggle(show) {
				if (target && typeof target === 'object') {
					target.__shown = show;
				}
				return obj;
			},
			serializeArray() {
				return (opts.forms || {})[sel] || [];
			},
			dialog(settings) {
				if (typeof settings === 'object') {
					env.dialogs.push({markup: target, settings});
				} else if (target && typeof target.dialog === 'function') {
					/* $(this).dialog('close') inside a button handler */
					target.dialog(settings);
				}
				return obj;
			},
			remove() {
				return obj;
			}
		};
		return obj;
	}

	function jq(target) {
		if (typeof target === 'function') {
			ready.push(target);
			return undefined;
		}
		return wrap(target);
	}

	jq.getJSON = function(url, params, callback) {
		const request = {method: 'GET', params, aborted: false};
		let done = false;
		let complete = () => {};
		request.resolve = function(data) { callback(data); done = true; complete(); };
		request.reject = function() { done = true; complete(); };
		request.abort = function() { request.aborted = true; request.reject(); };
		request.always = function(fn) { complete = fn; if (done) { fn(); } return request; };
		env.requests.push(request);
		const key = params.module + '/' + params.action;
		if (!opts.defer && opts.responses && key in opts.responses) {
			request.resolve(opts.responses[key]);
		}
		return request;
	};

	jq.post = function(url, params, callback) {
		env.requests.push({method: 'POST', params});
		if (opts.postFailure) {
			return {fail(fn) { fn(opts.postFailure); return this; }};
		}
		callback(opts.postResponse || {success: true});
		return {fail() { return this; }};
	};

	/* js/npc.js reads these as globals when it is evaluated. Each load gets a
	   fresh copy of the module so no state carries over between tests. */
	global.jQuery = jq;
	global.window = {
		npcConfig: Object.assign({npcUrl: 'npc.php', csrfToken: 'token', userName: 'admin', portletRefresh: 60}, opts.config || {})
	};
	global.document = {
		createElement() {
			return {
				appendChild(node) {
					this.text = node.text;
				},
				get innerHTML() {
					return String(this.text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
				}
			};
		},
		createTextNode(text) {
			return {text};
		}
	};
	env.timers = new Map();
	let timer = 0;
	global.setInterval = fn => { env.timers.set(++timer, fn); return timer; };
	global.clearInterval = id => env.timers.delete(id);
	global.confirm = () => true;
	global.alert = (message) => {
		env.alerts.push(message);
	};

	delete require.cache[require.resolve(script)];
	env.npc = require(script);
	env.ready = function() {
		ready.forEach((fn) => fn());
	};

	return env;
}

module.exports = {load};
