/*!
 * NitroSpark: records page views, time on page, scroll depth and link clicks on this site.
 * Everything goes to this site's own address. Sets no cookies and stores nothing in the browser.
 */
(function (w, d, n) {
	var c = w.nsInsights;
	if (!c || !c.endpoint) return;
	var page, shown, visible, scroll, off;

	function send(data) {
		if (off) return;
		var body = JSON.stringify(data);
		try {
			if (n.sendBeacon && n.sendBeacon(c.endpoint, new Blob([body], { type: 'text/plain' }))) return;
		} catch (e) {}
		if (w.fetch) fetch(c.endpoint, { method: 'POST', body: body, keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'text/plain' } }).catch(function () {});
	}

	// The button of the [nitrospark_visitor_choice] shortcode.
	d.addEventListener('click', function (e) {
		var button = e.target.closest && e.target.closest('[data-nitrospark-object]');
		if (!button) return;
		send({ t: 'object' });
		off = true;
		button.disabled = true;
		button.textContent = button.getAttribute('data-nitrospark-object');
	});

	if (n.doNotTrack === '1' || w.doNotTrack === '1' || n.globalPrivacyControl || n.webdriver || !w.crypto) return;

	// Names this one opened page, in memory only.
	function newId() {
		return Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(8)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
	}

	function timeZone() {
		try { return Intl.DateTimeFormat().resolvedOptions().timeZone; } catch (e) { return ''; }
	}

	function measureScroll() {
		var height = d.documentElement.scrollHeight;
		if (height) scroll = Math.max(scroll, Math.min(100, Math.round((w.scrollY + w.innerHeight) / height * 100)));
	}

	function view() {
		var width = w.innerWidth;
		page = newId();
		visible = scroll = 0;
		shown = d.visibilityState === 'hidden' ? 0 : Date.now();
		send({
			t: 'view', i: page, u: location.href, r: d.referrer, p: c.post || 0, l: n.language, z: timeZone(),
			s: width < 480 ? 'xs' : width < 768 ? 's' : width < 1024 ? 'm' : width < 1440 ? 'l' : 'xl'
		});
	}

	function leave() {
		if (!shown) return;
		measureScroll();
		visible += Date.now() - shown;
		shown = 0;
		send({ t: 'leave', i: page, v: visible, d: scroll });
	}

	function click(e) {
		var a = e.target.closest && e.target.closest('a[href]');
		if (!a || !/^https?:$/.test(a.protocol) || (e.type === 'auxclick' && e.button !== 1)) return;
		if (a.host === location.host && a.pathname === location.pathname) return;
		send({ t: 'click', i: page, h: a.protocol + '//' + a.host + a.pathname });
	}

	function start() {
		view();
		w.addEventListener('scroll', measureScroll, { passive: true });
		d.addEventListener('click', click, true);
		d.addEventListener('auxclick', click, true);
		d.addEventListener('visibilitychange', function () {
			if (d.visibilityState === 'hidden') leave();
			else if (!shown) shown = Date.now();
		});
		w.addEventListener('pagehide', leave);
		// Back button: the browser shows the page again without loading it.
		w.addEventListener('pageshow', function (e) { if (e.persisted) view(); });
	}

	if (d.prerendering) d.addEventListener('prerenderingchange', start, { once: true });
	else start();
})(window, document, navigator);
