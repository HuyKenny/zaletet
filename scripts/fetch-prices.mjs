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
// a usable trip: at least two nights away and leaving within seven months (the cheapest raw fare is often a same-day return or a date next autumn)
const horizon = new Date(Date.now() + 213 * 864e5).toISOString().slice(0, 10);
const nights = (r) => (Date.parse((r.return_at || '').slice(0, 10)) - Date.parse((r.departure_at || '').slice(0, 10))) / 864e5;
// long haul: nobody flies to Bali for four nights
const usable = (l, c) => l && l.filter((r) => nights(r) >= (dest[c]?.region === 'Svět' ? 6 : 2) && nights(r) <= 30 && r.departure_at.slice(0, 10) <= horizon).sort((a, b) => a.price - b.price);
/** cheapest first, one offer per pair of dates */
const pick = (l, n) => { const s = new Set(); return l.filter((r) => { const k = r.departure_at.slice(0, 10) + (r.return_at || '').slice(0, 10); return s.has(k) ? false : s.add(k); }).slice(0, n); };
const now = new Date(), out = { cheapest: {}, months: {}, offers: {} };
const yms = Array.from({ length: 7 }, (_, i) => new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + i, 1)).toISOString().slice(0, 7));
const one = async (c) => {
	const sub = 'v4_' + c.toLowerCase();
	const [o0, ...m0] = await Promise.all([api(c, '', 100), ...yms.map((y) => api(c, y, 30))]), m = m0.map((x) => usable(x, c));
	// the all-dates call may be full of dates we skip, so the monthly calls count as well
	const o = o0 || m.some(Boolean) ? pick(usable([...(o0 || []), ...m.flatMap((x) => x || [])], c), 6) : null;
	out.cheapest[c] = o ? (o[0] ? row(o[0], c, sub) : null) : old.cheapest[c] ?? null;
	out.offers[c] = o ? o.map((r) => row(r, c, sub)) : old.offers[c] ?? [];
	out.months[c] = Object.fromEntries(yms.map((y, i) => [y, m[i] ? (m[i][0] ? row(m[i][0], c, 'v4_month') : null) : old.months[c]?.[y] ?? null]));
};
for (let i = 0; i < codes.length; i += 3) await Promise.all(codes.slice(i, i + 3).map(one));
writeFileSync(F, JSON.stringify(out));
console.log(`prices: ${ok} ok, ${fail} failed, ${Object.values(out.cheapest).filter(Boolean).length}/${codes.length} destinations`);
if (fail > ok) console.log('::warning::Travelpayouts API většinou selhalo, část cen je z minula');
