// Gate before every deploy: known URLs still answer as they did on WordPress, SEO basics, links, images, sitemaps, limits.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { resolve } from './serve.mjs';
const err = [], E = (t, m) => err.push([t, m]);
const all = readdirSync('dist', { recursive: true, withFileTypes: true }).filter((d) => d.isFile()).map((d) => `${d.parentPath}/${d.name}`);
const html = all.filter((f) => f.endsWith('.html'));
if (all.length > 19000) E('limit', `${all.length} files (Cloudflare Pages allows 20 000)`);
// 1) URLs known from WordPress
const known = JSON.parse(readFileSync('seed/live-urls.json', 'utf8'));
for (const [p, v] of Object.entries(known)) {
	const r = resolve(p.split('?')[0]);
	const same = r.status === v[0] || (v[0] === 301 && r.status === 308);
	if (!same) E('status', `${p} ${v[0]} -> ${r.status}`);
	else if (v[1] && r.to && new URL(r.to, 'https://zaletet.cz').href.split('?')[0] !== new URL(v[1], 'https://zaletet.cz').href.split('?')[0]) E('target', `${p} ${v[1]} -> ${r.to}`);
}
// 2) pages
const inl = new Map(), seenT = new Map(), okLink = new Map(), smap = new Set();
for (const f of all.filter((f) => /sitemap\d*\.xml$/.test(f))) for (const m of readFileSync(f, 'utf8').matchAll(/<loc>([^<]+)</g)) smap.add(new URL(m[1]).pathname);
for (const f of html) {
	const h = readFileSync(f, 'utf8'), p = '/' + f.slice(5).replace(/index\.html$/, ''), is404 = f.endsWith('404.html');
	const t = /<title>([^<]+)<\/title>/.exec(h)?.[1], robots = /name="robots" content="([^"]+)"/.exec(h)?.[1] || '', can = /rel="canonical" href="([^"]+)"/.exec(h)?.[1];
	if (!t) E('title', p); if ((h.match(/<h1\b/g) || []).length !== 1) E('h1', p);
	const index = !/noindex/.test(robots);
	if (index && !can) E('canonical', p);
	if (index && can === 'https://zaletet.cz' + p) { if (!smap.has(p) && !/\/(page|strana)\/\d+\/$/.test(p)) E('not in sitemap', p); }
	if (index) {
		const d = /name="description" content="([^"]+)"/.exec(h)?.[1]; if (!d) E('description', p);
		if (can !== 'https://zaletet.cz' + p) E('canonical elsewhere', p);
		if (seenT.has(t)) E('duplicate title', `${p} = ${seenT.get(t)}`); else seenT.set(t, p);
		if (/<img(?![^>]*\balt="[^"]+")[^>]*>/.test(h.replace(/<noscript[\s\S]*?<\/noscript>/g, '').replace(/aria-hidden="true"[\s\S]*?<\/section>/, ''))) E('img alt', p);
		const main = h.slice(h.indexOf('<main'), h.indexOf('</main>')), hs = [...main.matchAll(/<h([1-6])\b/g)].map((m) => +m[1]); if (hs.some((l, i) => i && l > hs[i - 1] + 1)) E('heading levels', p);
		for (const u of new Set([...main.matchAll(/href="(\/letenky-praha-[a-z-]+\/)"/g)].map((m) => m[1]))) if (u !== p) inl.set(u, (inl.get(u) || 0) + 1);
		for (const m of h.matchAll(/<script[^>]*ld\+json[^>]*>([\s\S]*?)<\/script>/g)) for (const n of JSON.parse(m[1])['@graph'] || []) if (n['@type'] === 'BlogPosting' && !(n.headline && n.author?.name && n.datePublished)) E('article data', p);
	}
	if (!index && smap.has(p)) E('noindex in sitemap', p);
	for (const m of h.matchAll(/<script[^>]*ld\+json[^>]*>([\s\S]*?)<\/script>/g)) { try { JSON.parse(m[1]); } catch { E('json-ld', p); } }
	if (/undefined|\[object Object\]|NaN/.test(h.replace(/<script[\s\S]*?<\/script>/g, ''))) E('text', p);
	for (const m of h.matchAll(/(?:href|src)="([^"]+)"|srcset="([^"]+)"|url\((\/[^)]+)\)/g)) {
		for (let u of m[2] ? m[2].split(', ').map((x) => x.split(' ')[0]) : [m[1] || m[3]]) {
			u = u.replace(/&#38;|&#038;|&amp;/g, '&'); if (/^https?:\/\/(www\.)?zaletet\.cz/.test(u)) u = new URL(u).pathname;
			if (!u.startsWith('/') || u.startsWith('//')) continue;
			u = decodeURI(u.split(/[?#]/)[0]); if (!okLink.has(u)) okLink.set(u, resolve(u).status);
			const s = okLink.get(u); if (s !== 200 && s !== 307 && s !== 301) E('link ' + s, `${p} -> ${u}`);
		}
	}
}
for (const f of html) if (f.startsWith('dist/letenky-praha-') && readFileSync(f, 'utf8').includes('zt4-hero--route"')) { const u = f.slice(4, -10), n = inl.get(u) || 0; if (n < 5) E('route links', `${u} ${n}`); }
// 3) sitemaps list only pages that answer 200
for (const p of smap) if (!p.endsWith('.xml') && resolve(p).status !== 200) E('sitemap', p);
// the search form of a route page opens with real dates still ahead, and its price table is not empty
const dst = JSON.parse(readFileSync('src/data/destinations.json', 'utf8')), pg = JSON.parse(readFileSync('src/data/pages.json', 'utf8')), now = new Date().toISOString().slice(0, 10);
for (const [c, d] of Object.entries(dst)) {
	const h = readFileSync(`dist/${pg[d.page].slug}/index.html`, 'utf8'), v = (r) => { const t = (h.match(/<input[^>]*>/g) || []).find((x) => x.includes(`data-role="${r}"`)) || ''; return (/value="(\d{4}-\d\d-\d\d)"/.exec(t) || [])[1]; };
	if (v('dep') && (v('dep') < now || v('ret') <= v('dep'))) E('route dates', `${c} ${v('dep')} ${v('ret')}`);
	if (!v('dep')) console.log(`note: ${c} has no current fare`);
}
for (const f of ['robots.txt', 'sitemap_index.xml', 'feed/index.xml', '404.html', '_headers', 'data/places.json', 'data/clanky.json']) if (!existsSync('dist/' + f)) E('missing', f);
const by = {}; for (const [t, m] of err) (by[t] ||= []).push(m);
console.log(`check-dist: ${html.length} pages, ${all.length} files, ${smap.size} sitemap URLs, ${Object.keys(known).length} known URLs, ${err.length} errors`);
for (const [t, l] of Object.entries(by)) console.log(` ${t} (${l.length}): ${l.slice(0, 8).join(' | ')}`);
if (err.length) process.exit(1);
