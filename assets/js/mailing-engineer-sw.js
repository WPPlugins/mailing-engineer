/**
 * Mailing Engineer — Self-Contained Web Push Service Worker
 *
 * Implements standard RFC 8292 VAPID push notification display and click
 * handling with zero remote executable script imports.
 */
self.addEventListener('install', function () {
	self.skipWaiting();
});

self.addEventListener('activate', function (event) {
	event.waitUntil(self.clients.claim());
});

function mailingEngineerSafeApiBase(raw) {
	try {
		if (typeof raw !== 'string' || raw.indexOf('https://') !== 0) {
			return 'https://mailing-engineer.com';
		}
		var u = new URL(raw);
		var host = String(u.hostname || '').toLowerCase();
		var isOfficial = host === 'mailing-engineer.com' || host === 'portal.mailing-engineer.com';
		var isWhiteLabel = host.indexOf('nl.') === 0 && host.slice(3).indexOf('.') !== -1;
		if (u.protocol === 'https:' && (isOfficial || isWhiteLabel)) {
			return 'https://' + host;
		}
	} catch (e) {}
	return 'https://mailing-engineer.com';
}

function mailingEngineerResolveSwConfig() {
	var cfg = self.MAILING_ENGINEER_SW_CONFIG || {};
	var qsKey = '';
	var qsApi = '';
	try {
		var swUrl = new URL(self.location.href);
		qsKey = swUrl.searchParams.get('key') || '';
		qsApi = swUrl.searchParams.get('api') || '';
	} catch (e) {}

	var apiBase = mailingEngineerSafeApiBase(qsApi || cfg.apiBase || 'https://mailing-engineer.com');
	var rawKey = qsKey || cfg.defaultKey || '';
	var defaultKey = typeof rawKey === 'string'
		? rawKey.replace(/[^a-zA-Z0-9_-]/g, '')
		: '';
	return {
		apiBase: apiBase,
		defaultKey: defaultKey
	};
}

function mailingEngineerSafeSwUrl(u) {
	var s = String(u || '').trim();
	if (!s) {
		return '';
	}
	if (s.indexOf('https://') === 0) {
		return s;
	}
	if (s.indexOf('/') === 0 && s.indexOf('//') !== 0) {
		return s;
	}
	return '';
}

self.addEventListener('push', function (event) {
	var conf = mailingEngineerResolveSwConfig();
	var apiBase = conf.apiBase;
	var defaultKey = conf.defaultKey;

	var showFromData = function (d) {
		d = d || {};
		if (d.expires_at && Number(d.expires_at) > 0 && Date.now() > Number(d.expires_at)) {
			return Promise.resolve();
		}
		var title = d.title || 'Store Notification';
		var cleanActions = [];
		if (Array.isArray(d.actions)) {
			for (var ai = 0; ai < d.actions.length && cleanActions.length < 2; ai++) {
				var actObj = d.actions[ai];
				if (actObj && actObj.action && actObj.title) {
					cleanActions.push({
						action: String(actObj.action).slice(0, 24),
						title: String(actObj.title).slice(0, 32)
					});
				}
			}
		}
		var cleanActionUrls = {};
		if (d.action_urls && typeof d.action_urls === 'object') {
			for (var ak in d.action_urls) {
				if (Object.prototype.hasOwnProperty.call(d.action_urls, ak)) {
					var su = mailingEngineerSafeSwUrl(d.action_urls[ak]);
					if (su) {
						cleanActionUrls[String(ak).slice(0, 24)] = su;
					}
				}
			}
		}
		var tagVal = d.tag ? String(d.tag).slice(0, 64) : undefined;
		var options = {
			body: d.body || 'Click to view offer.',
			icon: mailingEngineerSafeSwUrl(d.icon) || (apiBase + '/favicon.svg'),
			badge: mailingEngineerSafeSwUrl(d.badge) || (apiBase + '/favicon.svg'),
			image: mailingEngineerSafeSwUrl(d.image) || undefined,
			tag: tagVal,
			renotify: Boolean(tagVal),
			requireInteraction: Boolean(d.require_interaction),
			actions: cleanActions.length > 0 ? cleanActions : undefined,
			data: {
				url: mailingEngineerSafeSwUrl(d.url) || '/',
				action_urls: cleanActionUrls,
				campaign_id: d.campaign_id || 0,
				event_id: d.event_id || 0,
				watchlist_id: d.watchlist_id || 0,
				ab_variant: d.ab_variant || '',
				click_token: d.click_token || '',
				pixel_key: d.pixel_key || defaultKey,
				click_sig: d.click_sig || ''
			}
		};

		var delivPromise =
			d.click_sig && (d.campaign_id || d.event_id || d.watchlist_id)
				? fetch(apiBase + '/api/saas/push/delivered', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({
							campaign_id: d.campaign_id || 0,
							event_id: d.event_id || 0,
							watchlist_id: d.watchlist_id || 0,
							click_token: d.click_token || '',
							sub_token: d.sub_token || '',
							pixel_key: d.pixel_key || defaultKey,
							click_sig: d.click_sig || ''
						})
				  }).catch(function () {})
				: Promise.resolve();

		return Promise.all([self.registration.showNotification(title, options), delivPromise]);
	};

	if (event.data) {
		try {
			var parsed = event.data.json();
			event.waitUntil(showFromData(parsed));
			return;
		} catch (e) {
			try {
				var txt = event.data.text();
				if (txt) {
					event.waitUntil(showFromData({ title: 'Store Notification', body: txt }));
					return;
				}
			} catch (e2) {}
		}
	}

	if (defaultKey) {
		event.waitUntil(
			fetch(apiBase + '/api/saas/push/latest?key=' + encodeURIComponent(defaultKey))
				.then(function (r) {
					return r.json();
				})
				.then(function (res) {
					return showFromData((res && res.notification) || res || {});
				})
				.catch(function () {
					return showFromData({});
				})
		);
	}
});

self.addEventListener('notificationclick', function (event) {
	event.notification.close();
	var conf = mailingEngineerResolveSwConfig();
	var apiBase = conf.apiBase;
	var meta = (event.notification && event.notification.data) || {};
	var actKey = event.action ? String(event.action) : '';
	var rawTarget =
		actKey && meta.action_urls && meta.action_urls[actKey] ? meta.action_urls[actKey] : meta.url || '/';
	var targetUrl = mailingEngineerSafeSwUrl(rawTarget) || '/';

	var trackPromise = fetch(apiBase + '/api/saas/push/click', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({
			campaign_id: meta.campaign_id || 0,
			event_id: meta.event_id || 0,
			watchlist_id: meta.watchlist_id || 0,
			ab_variant: meta.ab_variant || '',
			click_token: meta.click_token || '',
			action: actKey || 'body',
			pixel_key: meta.pixel_key || '',
			click_sig: meta.click_sig || ''
		})
	}).catch(function () {});

	var openPromise = self.clients
		.matchAll({ type: 'window', includeUncontrolled: true })
		.then(function (clientList) {
			for (var i = 0; i < clientList.length; i++) {
				var c = clientList[i];
				if (c.url === targetUrl && 'focus' in c) {
					return c.focus();
				}
			}
			if (self.clients.openWindow) {
				return self.clients.openWindow(targetUrl);
			}
			return null;
		})
		.catch(function () {});

	event.waitUntil(Promise.all([trackPromise, openPromise]));
});
