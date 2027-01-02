// A real Chromium for the end-to-end tests. Playwright is resolved from PLAYWRIGHT_DIR.
//   node browser.mjs visit URL JSON      open a page as a visitor, print what it did
//   node browser.mjs settings SITE JSON  click through the NitroSpark settings card
//   node browser.mjs author SITE JSON    read the author setting, or pick a name in it
//   node browser.mjs connect SITE JSON   read the Connect screen
//   node browser.mjs journey URL JSON    read a page, click both of its links, read the next page, leave
//   node browser.mjs notice SITE JSON    read the notice about new data features, and press a button in it
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';

const { chromium } = createRequire(`${process.env.PLAYWRIGHT_DIR}/`)('playwright');
const [command, url, json = '{}'] = process.argv.slice(2);
const opts = JSON.parse(json);
const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

// Set for the whole browser too: beacons of a page that is being left do not use the context's user agent,
// and the plugin drops "HeadlessChrome" as a bot.
const browser = await chromium.launch({ args: [
	...(opts.automation ? [] : ['--disable-blink-features=AutomationControlled']),
	...(opts.headlessUa ? [] : [`--user-agent=${CHROME}`]),
] });
const context = await browser.newContext({
	userAgent: opts.headlessUa ? undefined : CHROME,
	extraHTTPHeaders: opts.headers || {},
	viewport: { width: 1280, height: 1000 },
});
// The platform is never contacted from a test.
await context.route(/nitrospark\.ai/, (route) => route.fulfill({ status: 200, contentType: 'application/json', headers: { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*' }, body: JSON.stringify({ wpc_user_name: 'Test Owner', wpc_user_email: 'owner@example.test', wpc_content_items: [], wpc_total: 0, ...opts.platform }) }));
if (opts.navigator) {
	await context.addInitScript((props) => {
		for (const [k, v] of Object.entries(props)) Object.defineProperty(navigator, k, { get: () => v });
	}, opts.navigator);
}
const page = await context.newPage();

async function login(site) {
	await page.goto(`${site}/wp-login.php`);
	// WordPress moves the cursor to the username shortly after loading. Text typed at that moment lands in the wrong field.
	await page.waitForFunction(() => document.activeElement?.id === 'user_login');
	await page.fill('#user_login', opts.user);
	await page.fill('#user_pass', opts.password);
	if (await page.inputValue('#user_login') !== opts.user) throw new Error('The sign-in form was not filled in correctly.');
	await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
}

if (command === 'visit') {
	if (opts.user) await login(new URL(url).origin);
	let beacons = 0;
	page.on('request', (r) => { if (r.url().includes('/insights/hit')) beacons++; });
	await page.goto(url, { waitUntil: 'load' });
	await page.waitForTimeout(1500);
	if (opts.forceBeacon) {
		await page.evaluate(([u, p]) => navigator.sendBeacon('/wp-json/nitrospark/v1/insights/hit', JSON.stringify({ u, r: '', p })), [url, opts.forceBeacon]);
		await page.waitForTimeout(1000);
	}
	console.log(JSON.stringify({
		beacons,
		script: await page.locator('script[src*="/assets/insights/"]').count(),
		cookies: (await context.cookies()).map((c) => c.name),
		// WordPress itself keeps one emoji setting in sessionStorage.
		storage: await page.evaluate(() => [...Object.keys(localStorage), ...Object.keys(sessionStorage)].filter((k) => k !== 'wpEmojiSettingsSupports')),
	}));
}

if (command === 'settings') {
	mkdirSync(opts.out, { recursive: true });
	await login(url);
	await page.goto(`${url}/wp-admin/admin.php?page=nitrospark`);
	const card = page.getByTestId('insights-settings');
	await card.waitFor();
	await page.waitForTimeout(800);
	const state = () => page.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-testid=insights-settings] [role=switch]')].map((s) => [s.id, s.getAttribute('aria-checked')])));
	const log = [await state()];
	await page.screenshot({ path: `${opts.out}/1-off.png` });
	for (const id of opts.click) {
		const before = await page.locator(`#${id}`).getAttribute('aria-checked');
		await page.locator(`#${id}`).click();
		await page.waitForFunction(([i, b]) => { const s = document.getElementById(i); return s && !s.disabled && s.getAttribute('aria-checked') !== b; }, [id, before]);
		log.push(await state());
	}
	await page.waitForTimeout(500);
	await page.screenshot({ path: `${opts.out}/2-on.png` });
	await page.setViewportSize({ width: 390, height: 1100 });
	await page.waitForTimeout(500);
	await page.screenshot({ path: `${opts.out}/3-phone.png` });
	console.log(JSON.stringify({ log, sideways: await page.evaluate(() => document.querySelector('[data-testid=insights-settings]').scrollWidth > window.innerWidth) }));
}

/** Desktop and phone pictures of the open page. Returns everything in NitroSpark's page that runs off the phone screen. */
async function pictures() {
	mkdirSync(opts.out, { recursive: true });
	await page.waitForTimeout(500);
	await page.screenshot({ path: `${opts.out}/${opts.name}-desktop.png` });
	await page.setViewportSize({ width: 390, height: 1100 });
	await page.waitForTimeout(500);
	await page.screenshot({ path: `${opts.out}/${opts.name}-phone.png` });
	return page.evaluate(() => {
		const wide = [];
		const measure = (what, name) => {
			for (const box of what.getClientRects()) {
				if (box.width && (box.left < -0.5 || box.right > window.innerWidth + 0.5)) wide.push(`${name} ${Math.round(box.left)} to ${Math.round(box.right)}`);
			}
		};
		const nodes = document.createTreeWalker(document.getElementById('nitrospark-admin'), NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
		let seen = 0;
		while (nodes.nextNode()) {
			const node = nodes.currentNode;
			seen++;
			if (node.nodeType === Node.ELEMENT_NODE) { measure(node, `<${node.localName}>`); continue; }
			// Text can run out of an element that is not too wide itself.
			const text = document.createRange();
			text.selectNodeContents(node);
			measure(text, `"${node.data.trim().slice(0, 40)}"`);
		}
		if (seen < 10) throw new Error('The page was empty when it was measured.');
		return wide;
	});
}

if (command === 'author') {
	await login(url);
	await page.goto(`${url}/wp-admin/admin.php?page=nitrospark`);
	const select = page.getByLabel('Author of new articles');
	await select.waitFor();
	await page.getByText(opts.platform?.wpc_user_email ?? 'owner@example.test').waitFor();
	if (opts.pick) {
		await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/author') && r.request().method() === 'POST'), select.selectOption({ label: opts.pick })]);
		await page.waitForFunction(() => !document.getElementById('ns-author').disabled);
	}
	const card = page.getByTestId('author-setting');
	const note = card.getByRole('status');
	console.log(JSON.stringify({
		shown: await select.evaluate((s) => s.selectedOptions[0].label),
		options: await select.evaluate((s) => [...s.options].map((o) => o.label)),
		note: await note.count() ? (await note.innerText()).trim() : '',
		alerts: await card.getByRole('alert').count(),
		wide: await pictures(),
	}));
}

if (command === 'connect') {
	await login(url);
	await page.goto(`${url}/wp-admin/admin.php?page=nitrospark`);
	await page.getByRole('button', { name: 'Connect NitroSpark account' }).waitFor();
	const text = (await page.getByTestId('new-author').innerText()).replace(/\s+/g, ' ').trim();
	console.log(JSON.stringify({ text, wide: await pictures() }));
}

if (command === 'journey') {
	const read = async () => {
		await page.mouse.wheel(0, 2000);
		await page.waitForTimeout(900);
	};
	await page.goto(url, { waitUntil: 'load' });
	await read();
	// The click is real, only the other site is not opened.
	await page.evaluate(() => document.getElementById('out').addEventListener('click', (e) => e.preventDefault()));
	await page.click('#out');
	await Promise.all([page.waitForURL(/page-two/), page.click('#in')]);
	await page.waitForLoadState('load');
	await read();
	const storage = await page.evaluate(() => [...Object.keys(localStorage), ...Object.keys(sessionStorage)].filter((k) => k !== 'wpEmojiSettingsSupports'));
	await page.goto('about:blank');
	await page.waitForTimeout(1500);
	console.log(JSON.stringify({ storage, cookies: (await context.cookies()).map((c) => c.name) }));
}

if (command === 'notice') {
	await login(url);
	await page.goto(`${url}/wp-admin/index.php`);
	const notice = page.locator('#nitrospark-features');
	const text = await notice.count() ? (await notice.innerText()).replace(/\s+/g, ' ').trim() : '';
	if (text && !opts.press) {
		mkdirSync(opts.out, { recursive: true });
		await page.screenshot({ path: `${opts.out}/notice-desktop.png` });
		await page.setViewportSize({ width: 390, height: 1100 });
		await page.screenshot({ path: `${opts.out}/notice-phone.png` });
	}
	if (opts.press) {
		const button = opts.press === 'cross' ? notice.locator('.notice-dismiss') : notice.locator(`button[value="${opts.press}"]`);
		await Promise.all([page.waitForResponse((r) => r.url().includes('admin-post.php')), button.click()]);
		await page.waitForTimeout(1000);
	}
	console.log(JSON.stringify({ text }));
}
await browser.close();
