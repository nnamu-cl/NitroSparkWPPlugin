/*! NitroSpark: counts one page view on this site. Sets no cookies and stores nothing in the browser. */
(function (w, d, n) {
	var c = w.nsInsights;
	if (!c || !c.endpoint || n.doNotTrack === '1' || w.doNotTrack === '1' || n.globalPrivacyControl || n.webdriver) return;
	function send() {
		var body = JSON.stringify({ u: location.href, r: d.referrer, p: c.post || 0 });
		try {
			if (n.sendBeacon && n.sendBeacon(c.endpoint, new Blob([body], { type: 'text/plain' }))) return;
		} catch (e) {}
		if (w.fetch) fetch(c.endpoint, { method: 'POST', body: body, keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'text/plain' } }).catch(function () {});
	}
	if (d.visibilityState === 'prerender' || d.prerendering) {
		d.addEventListener('prerenderingchange', send, { once: true });
	} else {
		send();
	}
})(window, document, navigator);
