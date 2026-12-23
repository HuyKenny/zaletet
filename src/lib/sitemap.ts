import { DEALS_CAT, SITE, categories, inCat, posts } from './site';
import seo from '../data/seo.json';
import images from '../data/sitemap-images.json';
import wpPages from '../data/sitemap-pages.json';
export const CHUNK = 200;
type U = { loc: string; mod?: string; img?: string[] };
const utc = (s: string) => new Date(s).toISOString().replace('.000Z', '+00:00');
const ok = (p: string) => !/noindex/.test((seo as any)[p]?.robots || '');
const byMod = [...posts].filter((p) => !/noindex/.test(p.seo?.robots || '')).sort((a, b) => Date.parse(b.modified) - Date.parse(a.modified));
const img = (p: string) => (images as Record<string, string[]>)[p];
const newest = (l: { modified: string }[]) => utc(l.map((p) => p.modified).reduce((a, b) => (Date.parse(a) > Date.parse(b) ? a : b)));
const blog: U = { loc: '/blog/', mod: newest(posts) };
export const files: Record<string, U[]> = {};
for (let i = 0; i * CHUNK < byMod.length; i++) files[`post-sitemap${i + 1}`] = [...(i ? [] : [blog]), ...byMod.slice(i * CHUNK, (i + 1) * CHUNK).map((p) => ({ loc: `/${p.slug}/`, mod: utc(p.modified), img: img(`/${p.slug}/`) }))];
files['page-sitemap'] = (wpPages as [string, string][]).filter(([p]) => ok(p)).map(([p, mod]) => ({ loc: p, mod, img: img(p) }));
files['category-sitemap'] = categories.filter((c) => c.slug !== DEALS_CAT && inCat(c.slug).length && ok(`/category/${c.slug}/`)).map((c) => ({ loc: `/category/${c.slug}/`, mod: newest(inCat(c.slug)) })).sort((a, b) => (a.mod < b.mod ? 1 : -1));
export const urlset = (l: U[]) => `<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">
${l.map((u) => `	<url>
		<loc>${SITE}${u.loc}</loc>${u.mod ? `
		<lastmod>${u.mod}</lastmod>` : ''}${(u.img || []).map((i) => `
		<image:image><image:loc>${i}</image:loc></image:image>`).join('')}
	</url>`).join('\n')}
</urlset>
`;
export const index = () => `<?xml version="1.0" encoding="UTF-8"?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
${Object.entries(files).map(([n, l]) => `	<sitemap>
		<loc>${SITE}/${n}.xml</loc>
		<lastmod>${l.map((u) => u.mod || '').sort().at(-1)}</lastmod>
	</sitemap>`).join('\n')}
</sitemapindex>
`;
export const xml = (s: string) => new Response(s, { headers: { 'Content-Type': 'application/xml; charset=utf-8' } });
