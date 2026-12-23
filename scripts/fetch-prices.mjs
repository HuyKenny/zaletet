// Nightly prices (was: WP cron zt4_warm). TRAVELPAYOUTS_TOKEN required; a failed call keeps the last good value.
import { readFileSync, writeFileSync } from 'node:fs';
const F = 'src/data/prices.json', J = (f) => JSON.parse(readFileSync(f, 'utf8'));
const old = J(F), names = J('src/data/names.json'), dest = J('src/data/destinations.json');
const codes = Array.isArray(dest) ? dest.map((d) => d.code) : Object.keys(dest);
const token = (process.env.TRAVELPAYOUTS_TOKEN || '').trim();
if (!token) { console.log('::warning::TRAVELPAYOUTS_TOKEN chybí, ceny zůstávají z minula'); process.exit(0); }
let ok = 0, fail = 0;
async function api(destination, month, limit) {
	const q = new URLSearchParams({ origin: 'PRG', destination, currency: 'czk', market: 'cz', sorting: 'price', direct: 'false', one_way: 'false', unique: 'false', limit, page: 1, ...(month ? { departure_at: month } : {}) });
	for (let i = 0; i < 3; i++) {
		try {
			const r = await fetch(`https://api.travelpayouts.com/aviasales/v3/prices_for_dates?${q}`, { headers: { 'X-Access-Token': token }, signal: AbortSignal.timeout(15000) });
			if (r.ok) { const b = await r.json(); if (Array.isArray(b.data)) { ok++; return b.data; } }
			if (r.status === 401 || r.status === 403) break;
		} catch {}
		await new Promise((r) => setTimeout(r, 1500 * (i + 1)));
	}
	fail++; return null;
}
const ddmm = (d) => d.slice(8, 10) + d.slice(5, 7);
function row(r, code, sub) {
	const dep = (r.departure_at || '').slice(0, 10), ret = (r.return_at || '').slice(0, 10), base = 'https://hledat.zaletet.cz';
	const rel = r.link ? '/' + r.link.replace(/^\/+/, '') : `/search/PRG${ddmm(dep)}${code}${ret ? ddmm(ret) : ''}1`;
	return { code, price: +r.price || 0, airline: names.airlines[(r.airline || '').toUpperCase()] || 'dle nabídky', transfers: r.transfers ?? null, return_transfers: r.return_transfers ?? null, depart: dep, return: ret,
		url: `${base}${rel}${rel.includes('?') ? '&' : '?'}marker=207835.${sub}`, fetched: Math.floor(Date.now() / 1000) };
}
const now = new Date(), out = { cheapest: {}, months: {}, offers: {} };
const yms = Array.from({ length: 7 }, (_, i) => new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + i, 1)).toISOString().slice(0, 7));
for (const c of codes) {
	const sub = 'v4_' + c.toLowerCase();
	const [a, o, ...m] = await Promise.all([api(c, '', 3), api(c, '', 6), ...yms.map((y) => api(c, y, 1))]);
	out.cheapest[c] = a ? (a[0] ? row(a[0], c, sub) : null) : old.cheapest[c] ?? null;
	out.offers[c] = o ? o.map((r) => row(r, c, sub)) : old.offers[c] ?? [];
	out.months[c] = Object.fromEntries(yms.map((y, i) => [y, m[i] ? (m[i][0] ? row(m[i][0], c, 'v4_month') : null) : old.months[c]?.[y] ?? null]));
}
writeFileSync(F, JSON.stringify(out));
console.log(`prices: ${ok} ok, ${fail} failed, ${Object.values(out.cheapest).filter(Boolean).length}/${codes.length} destinations`);
if (fail > ok) console.log('::warning::Travelpayouts API většinou selhalo, část cen je z minula');
