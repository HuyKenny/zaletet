// Site data + formatting helpers. Port of includes/class-zt4.php from the WordPress plugin.
import { readFileSync, readdirSync } from 'node:fs';
import dest from '../data/destinations.json';
import media from '../data/media.json';
import pages from '../data/pages.json';
import names from '../data/names.json';
import taxo from '../data/taxonomy.json';
import images from '../data/images.json';

export const SITE = 'https://zaletet.cz';
export const MARKER = '207835';
export const SEARCH = 'https://hledat.zaletet.cz';
export const PER_PAGE = 10; // archives; the blog index shows 9
export const NB = '\u00a0';

/* ---------- types ---------- */
export type Img = { src: string; w: number; h: number; alt: string; cap?: string; sizes: Record<string, [string, number, number]> };
export type Row = { code: string; price: number; airline: string; transfers: number | null; depart: string; return: string; url: string; fetched: number };
export type Post = {
	id: number; slug: string; title: string; date: string; modified: string; cats: string[]; tags: string[]; author?: string;
	excerpt: string; min: number; img?: Img; content: string; seo?: any; noRoute?: boolean; deal?: { destination: string; origin: string; price: number; trip: string; source?: string };
};
export type Term = { id: number; slug: string; name: string; desc?: string; seo?: any };

/* ---------- content ---------- */
const DIR = 'src/data/posts';
export const posts: Post[] = readdirSync(DIR).filter((f) => f.endsWith('.json'))
	.map((f) => JSON.parse(readFileSync(`${DIR}/${f}`, 'utf8')) as Post)
	.sort((a, b) => (Date.parse(b.date) - Date.parse(a.date)) || b.id - a.id);
export const categories = taxo.categories as Term[];
export const tags = taxo.tags as Term[];
export const cat = (slug: string) => categories.find((c) => c.slug === slug)!;
export const DEALS_CAT = 'levne-letenky-za-akcni-cenu';
export const inCat = (slug: string) => posts.filter((p) => p.cats.includes(slug));
export const inTag = (slug: string) => posts.filter((p) => p.tags.includes(slug));
/** WordPress lists a post's categories by name. */
/** The deals category always redirected to the deals page; link there directly. */
export const catUrl = (slug: string) => (slug === DEALS_CAT ? '/levne-letenky-za-akcni-cenu/' : `/category/${slug}/`);
/** Blog index = everything except the imported flight deals. */
export const blogPosts = posts.filter((p) => !p.cats.includes(DEALS_CAT));
export const BLOG_PER = 9;
export const deals = posts.filter((p) => p.cats.includes(DEALS_CAT));
export const DEALS_PER = 12;
export function dealDest(p: Post) {
	const d = (p.deal?.destination || '').trim();
	if (d && !['linky', 'akcni destinace', 'vybrane destinace'].includes(d.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase())) return d;
	return /(Baku|Hurghada|Agadir)/u.test(p.title) ? 'Baku, Hurghada, Agadir' : /(Brazílie|Brazilie)/u.test(p.title) ? 'Brazílie' : /(Azory|Jordánsko|Tenerife|Kolumbie|Bergamo|Malta|Egypt|Portugalsko|Španělsko|Itálie)/u.exec(p.title)?.[1] || 'Akční trasa';
}
export const postCats = (p: Post) => p.cats.map(cat).filter(Boolean);

/* ---------- destinations ---------- */
export type Dest = { page: number; city: string; to: string; in: string; country: string; airport: string; flight: string; direct: boolean; stay: string; media: string; moods: string[]; region: string; blurb: string; code: string; url: string; slug: string };
export const dests: Dest[] = Object.entries(dest as Record<string, any>).map(([code, d]) => {
	const slug = (pages as any)[String(d.page)].slug;
	return { ...d, code, slug, url: `/${slug}/` };
});
export const byCode = (c: string) => dests.find((d) => d.code === c);
export const pageData = (d: Dest) => (pages as any)[String(d.page)];
export const mediaImg = (key: string): Img => {
	const m = (media as any)[key];
	return { ...(images as any)[String(m.id)], alt: m.alt };
};

/* ---------- prices (src/data/prices.json, refreshed nightly by scripts/fetch-prices.mjs) ---------- */
const prices = JSON.parse(readFileSync('src/data/prices.json', 'utf8')) as { cheapest: Record<string, Row | null>; months: Record<string, Record<string, Row | null>>; offers: Record<string, Row[]> };
const today = new Date();
const isoToday = today.toISOString().slice(0, 10);
const future = (r?: Row | null) => (r && r.price && r.depart >= isoToday ? r : null);
export const cheapest = (c: string) => future(prices.cheapest[c]);
export const offers = (c: string) => (prices.offers[c] || []).filter((r) => future(r));
export const months = (c: string) => {
	const start = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth() + (today.getUTCDate() > 20 ? 1 : 0), 1));
	return Array.from({ length: 6 }, (_, i) => {
		const d = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + i, 1));
		const ym = d.toISOString().slice(0, 7);
		return { ym, label: MONTHS[d.getUTCMonth()], row: future(prices.months[c]?.[ym]) };
	});
};
export const board = (n: number) => dests.map((d) => cheapest(d.code)).filter((r): r is Row => !!r).sort((a, b) => a.price - b.price).slice(0, n);

/* ---------- format ---------- */
export const MONTHS = ['Leden', 'Únor', 'Březen', 'Duben', 'Květen', 'Červen', 'Červenec', 'Srpen', 'Září', 'Říjen', 'Listopad', 'Prosinec'];
export const num = (n: number) => String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, NB);
export const kc = (n: number) => num(n) + NB + 'Kč';
const parts = (iso: string) => /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
export const dShort = (iso: string) => { const m = parts(iso); return m ? `${+m[3]}. ${+m[2]}.` : ''; };
export const dLong = (iso: string) => { const m = parts(iso); return m ? `${['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'][new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).getUTCDay()]} ${dShort(iso)}` : ''; };
export const dFull = (iso: string) => { const m = parts(iso); return m ? `${+m[3]}. ${+m[2]}. ${m[1]}` : ''; };
export const dStamp = (ts: number) => dFull(new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Prague' }).format(new Date(ts * 1000)));
export const dRange = (r: Row) => !r.return ? dShort(r.depart) : r.depart.slice(0, 7) === r.return.slice(0, 7) ? `${+r.depart.slice(8, 10)}.–${dShort(r.return)}` : `${dShort(r.depart)} – ${dShort(r.return)}`;
export const stops = (r: Row) => { const t = r.transfers; return t == null ? 'dle termínu' : t === 0 ? 'přímý' : `${t} ${t === 1 ? 'přestup' : t < 5 ? 'přestupy' : 'přestupů'}`; };
export const cityName = (iata: string) => (names.cities as any)[iata] || iata;
const ddmm = (iso: string) => { const m = parts(iso); return m ? m[3] + m[2] : ''; };
export const searchUrl = (o: string, d: string, dep: string, ret: string, sub: string) => `${SEARCH}/search/${o}${ddmm(dep)}${d}${ret ? ddmm(ret) : ''}1?marker=${MARKER}.${sub}`;
export const monthSearch = (code: string, ym: string) => searchUrl('PRG', code, `${ym}-15`, `${ym}-22`, 'v4_month');
export const lower = (s: string) => s.toLocaleLowerCase('cs');
export const strip = (h: string) => h.replace(/<[^>]*>/g, '');

/* ---------- images ---------- */
const ratioOk = (a: [number, number], b: [number, number]) => {
	const [s, l] = a[0] > b[0] ? [b, a] : [a, b];
	return Math.abs(Math.round(l[1] * s[0] / l[0]) - s[1]) <= 1;
};
/** src + srcset the way WordPress prints them. */
export function imgAttrs(i: Img, size: 'large' | 'medium_large') {
	const pick = i.sizes[size] || [i.src, i.w, i.h] as [string, number, number];
	const all = [...Object.values(i.sizes), [i.src, i.w, i.h] as [string, number, number]].filter((s) => ratioOk([s[1], s[2]], [pick[1], pick[2]]) && (s[1] <= 2048 || s[0] === pick[0]));
	const seen = new Map<number, string>([[pick[1], pick[0]]]);
	for (const s of all) if (!seen.has(s[1])) seen.set(s[1], s[0]);
	return { src: pick[0], width: pick[1], height: pick[2], srcset: seen.size > 1 ? [...seen].map(([w, u]) => `${u} ${w}w`).join(', ') : undefined };
}
export const usedImages = () => [...posts.map((p) => p.img).filter(Boolean) as Img[]];

/* ---------- blog helpers ---------- */
export function postRoute(html: string) {
	const a = /CDF:C([A-Z]{3}),CDT:C([A-Z]{3})/.exec(html), d = /DD:(\d{4})_(\d{2})_(\d{2})/.exec(html), r = /DR:(\d{4})_(\d{2})_(\d{2})/.exec(html);
	return { from: a?.[1] || '', to: a?.[2] || '', dep: d ? `${d[1]}-${d[2]}-${d[3]}` : '', ret: r ? `${r[1]}-${r[2]}-${r[3]}` : '' };
}
export const catCodes: Record<string, string[]> = { spanelsko: ['BCN', 'AGP', 'TFS'], portugalsko: ['LIS', 'OPO', 'FNC'], italie: ['ROM', 'MIL'], nizozemsko: ['AMS'], malta: ['MLA'] };
const ascii = (s: string) => lower(s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, '-');
/** destination a blog article is about (by slug: "pocasi-madeira", "kdy-koupit-letenky-do-parize"), if we have a route page for it */
export const postDest = (p: Post) => p.slug.includes('thajsko') ? byCode('BKK') : dests.find((d) => `-${p.slug}`.includes('-' + ascii(d.city).slice(0, 4)) || `-${p.slug}-`.includes(`-${ascii(d.to.split(' ').slice(1).join(' '))}-`));
/** script URL with a content hash: /js/* is edge-cached for an hour, new HTML must never run with the old script */
export const js = (f: string) => `/js/${f}?v=${crc32(readFileSync(`public/js/${f}`, 'utf8')).toString(36)}`;
export const pageCount = (n: number, per = PER_PAGE) => Math.max(1, Math.ceil(n / per));
/** paginate_links(mid_size 1, end_size 1) → list of page numbers and 0 for dots. */
export function pager(cur: number, total: number, mid = 1) {
	const out: number[] = []; let dots = false;
	for (let n = 1; n <= total; n++) {
		if (n === 1 || n === total || Math.abs(n - cur) <= mid) { out.push(n); dots = true; } else if (dots) { out.push(0); dots = false; }
	}
	return out;
}
/** PHP crc32 – picks the sticker colour of a destination card. */
export function crc32(s: string) {
	let c = ~0;
	for (const b of Buffer.from(s)) { c ^= b; for (let k = 0; k < 8; k++) c = c & 1 ? (c >>> 1) ^ 0xedb88320 : c >>> 1; }
	return ~c >>> 0;
}
export type Crumb = [string, string];
export const HOME_CRUMB: Crumb = ['Zaletět', '/'];
export const BLOG_CRUMB: Crumb = ['Blog', '/blog/'];
