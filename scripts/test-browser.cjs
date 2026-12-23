// Functional test in a real browser:  node scripts/test-browser.cjs [base] [path to puppeteer-core]
const pp = require(process.argv[3] || 'puppeteer-core'), base = process.argv[2] || 'http://localhost:8765'; let bad = 0;
const ok = (n, c, x = '') => { if (!c) bad++; console.log(c ? 'ok  ' : 'FAIL', n, c ? '' : x); };
(async () => {
	const b = await pp.launch({ executablePath: '/usr/bin/chromium', userDataDir: '/tmp/zt-test-' + Date.now(), args: ['--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage'] });
	const g = await b.newPage(), errs = []; g.on('pageerror', (e) => errs.push(e.message)); await g.setViewport({ width: 1280, height: 900 });
	const go = (p) => g.goto(base + p, { waitUntil: 'load' }), wait = (ms) => new Promise((r) => setTimeout(r, ms));
	await g.setRequestInterception(true); let nav = ''; g.on('request', (r) => { if (r.isNavigationRequest() && r.url().includes('hledat.zaletet.cz')) { nav = r.url(); r.respond({ status: 200, body: 'x' }); } else r.continue(); });
	const type = async (q) => { const el = await g.$('form.zt4-search .zt4-field--place:nth-of-type(2) input[type=text], form.zt4-search input[name="destination_text"], form.zt4-search .zt4-field--place + * input'); return el; };
	await go('/');
	const names = await g.$$eval('form.zt4-search input, form.zt4-search select', (l) => l.map((i) => i.name + ':' + i.type)); console.log('fields', names.join(' '));
	const inputs = await g.$$('form.zt4-search .zt4-field--place input:not([type=hidden])');
	for (const [q, want] of [['malaga', 'AGP'], ['Řím', 'ROM'], ['new y', 'NYC'], ['bkk', 'BKK']]) {
		await inputs[1].click({ clickCount: 3 }); await g.keyboard.press('Backspace'); await inputs[1].type(q, { delay: 30 }); await wait(1800);
		const l = await g.$$eval('[role=option]', (x) => x.map((e) => e.textContent.trim().replace(/\s+/g, ' ')).filter(Boolean)); ok(`autocomplete ${q}`, l.some((t) => t.includes(want)), JSON.stringify(l.slice(0, 5))); if (q === 'malaga') console.log('   ', l.slice(0, 4).join(' | '));
	}
	const pick = async () => { await inputs[1].click({ clickCount: 3 }); await g.keyboard.press('Backspace'); await inputs[1].type('malaga', { delay: 30 }); await wait(1800); await g.keyboard.press('ArrowDown'); await g.keyboard.press('Enter'); await wait(300); };
	await pick(); await g.evaluate(() => document.querySelector('form.zt4-search button[type=submit]').click()); await wait(1500);
	ok('return search', /hledat\.zaletet\.cz\/search\/PRG\d{4}AGP\d{4}1\?.*marker=207835/.test(decodeURIComponent(nav)), nav); console.log('   ', nav);
	nav = ''; await go('/'); const i2 = await g.$$('form.zt4-search .zt4-field--place input:not([type=hidden])'); inputs[1] = i2[1];
	await g.evaluate(() => { const r = [...document.querySelectorAll('form.zt4-search input[type=radio]')][1]; r.click(); }); await pick(); await g.evaluate(() => document.querySelector('form.zt4-search button[type=submit]').click()); await wait(1500);
	ok('one-way search', /search\/PRG\d{4}AGP1\?/.test(nav), nav);
	const cards = () => g.$$eval('.zfi-card h2', (l) => l.map((e) => e.textContent));
	await go('/levne-letenky-za-akcni-cenu/'); const p1 = await cards(); ok('deals page 1', p1.length === 12, p1.length);
	await go('/levne-letenky-za-akcni-cenu/?zfi_page=2'); await wait(900); const p2 = await cards(); ok('?zfi_page=2', p2.length === 12 && p2[0] !== p1[0]);
	await g.goto(base + '/levne-letenky-za-akcni-cenu/strana/2/'); ok('strana/2 = zfi_page=2', JSON.stringify(await cards()) === JSON.stringify(p2));
	await go('/levne-letenky-za-akcni-cenu/?zfi_destination=barcelona&zfi_max_price=2500'); await wait(900); const f = await g.$$eval('.zfi-card', (l) => l.map((e) => [e.querySelector('strong').textContent, +e.querySelector('.zfi-card-price').textContent.replace(/\D/g, '')])); ok('filter', f.length > 0 && f.every((x) => /barcelon/i.test(x[0]) && x[1] <= 2500), JSON.stringify(f));
	await go('/?s=lisabon'); await wait(1500); ok('/?s= search', g.url().includes('/hledat/') && (await g.$$('#q-list a')).length > 0, g.url());
	await g.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true }); await go('/'); const t = await g.$('header button[aria-expanded]'); await t.click(); await wait(400); ok('mobile menu', await g.$eval('header button[aria-expanded]', (e) => e.getAttribute('aria-expanded')) === 'true');
	// conversion elements (mobile): deal box + sticky bar + tracking of affiliate clicks
	const evs = () => g.evaluate(() => window.__ev.splice(0)), spy = () => g.evaluate(() => { window.__ev = []; window.gtag = (t, n, p) => { window.__ev.push(n + ':' + p.cta_location); if (p.event_callback) p.event_callback(); }; addEventListener('click', (e) => { if (e.target.closest('a[target=_blank]')) e.preventDefault(); }, true); });
	await go('/praha-larnaca-9990-smartwings/'); await spy(); await g.click('.zt4-buy .zt4-btn'); await g.evaluate(() => document.querySelector('.zt4-post__content .zfi-cta-button').click()); const e1 = (await evs()).join(); ok('deal CTA tracked', /post_top/.test(e1) && /post_content/.test(e1), e1);
	const on = () => g.$eval('.zt4-sticky--deal', (e) => getComputedStyle(e).display !== 'none'); await g.evaluate(() => scrollTo({ top: 0, behavior: 'instant' })); await wait(400); const s0 = await on(); await g.evaluate(() => scrollTo({ top: 1100, behavior: 'instant' })); await wait(400); const s1 = await on(); await g.evaluate(() => document.querySelector('.zt4-post__cta').scrollIntoView({ behavior: 'instant' })); await wait(400); const s2 = await on(); ok('sticky price bar', !s0 && s1 && !s2, [s0, s1, s2].join());
	await go('/viden-ho-ci-minovo-mesto-15490-kc/'); await g.click('.zt4-buy .zt4-btn'); await wait(1500); ok('old deal leads to the live search', await g.$eval('#hledat', (e) => { const r = e.getBoundingClientRect(); return r.top > 40 && r.top < innerHeight / 2; }));
	for (const [p, s] of [['/', 'form.zt4-search button[type=submit]'], ['/letenky-praha-barcelona/', 'form.zt4-search button[type=submit]'], ['/praha-larnaca-9990-smartwings/', '.zt4-buy .zt4-btn']]) { await go(p); ok('CTA on the first screen ' + p, await g.$eval(s, (e) => e.getBoundingClientRect().bottom <= innerHeight)); }
	await go('/pocasi-tenerife/'); ok('fare teaser in article', await g.$eval('.zt4-fare', (e) => e.getAttribute('href') === '/letenky-praha-tenerife/'));
	const ga = []; g.on('request', (r) => { if (/googletagmanager|google-analytics/.test(r.url())) ga.push(r.url()); }); await g.reload({ waitUntil: 'load' }); await g.mouse.wheel({ deltaY: 500 }); await wait(6000); console.log('   GA requests', ga.length, (ga[0] || '').slice(0, 70)); ok('GA4 G-KC1JF395RT', (await g.content()).includes('G-KC1JF395RT'));
	ok('no JS errors', !errs.length, errs.join('; ')); await b.close(); process.exit(bad ? 1 : 0);
})();
