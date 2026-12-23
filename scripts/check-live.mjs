// Every known URL against a running deployment:  node scripts/check-live.mjs [base]
import { readFileSync } from 'node:fs';
const base = process.argv[2] || 'https://zaletet.cz', known = Object.entries(JSON.parse(readFileSync('seed/live-urls.json', 'utf8'))); const bad = []; let i = 0;
const UA = { 'user-agent': 'Mozilla/5.0 (X11; Linux x86_64) zaletet-check' };
await Promise.all(Array.from({ length: 12 }, async () => {
	while (i < known.length) {
		const [p, v] = known[i++]; let r; for (let t = 0; t < 3; t++) { r = await fetch(base + encodeURI(p), { redirect: 'manual', headers: UA }).catch(() => null); if (r && r.status < 500 && r.status !== 429) break; await new Promise((s) => setTimeout(s, 1500)); }
		const s = r?.status, to = r?.headers.get('location') || ''; await r?.body?.cancel();
		if (!(s === v[0] || (v[0] === 301 && s === 308))) bad.push(`${p} ${v[0]} -> ${s}`);
		else if (v[1] && to && new URL(to, 'https://zaletet.cz').href.split('?')[0].replace(base, 'https://zaletet.cz') !== new URL(v[1], 'https://zaletet.cz').href.split('?')[0]) bad.push(`${p} target ${v[1]} -> ${to}`);
	}
}));
// During a rollout the edge can store the previous script under the new ?v= address: compare what visitors get with the repo.
for (const page of ['/', '/levne-letenky-za-akcni-cenu/']) for (const [src, f] of (await (await fetch(base + page, { headers: UA })).text()).matchAll(/\/js\/([a-z0-9.-]+\.js)\?v=[a-z0-9]+/g))
	if (await (await fetch(base + src, { headers: UA })).text() !== readFileSync(`public/js/${f}`, 'utf8')) bad.push(`${src} is not the script from the repo`);
console.log(`${base}: ${known.length} URLs, ${bad.length} differences`); console.log(bad.slice(0, 25).join('\n')); process.exit(bad.length ? 1 : 0);
