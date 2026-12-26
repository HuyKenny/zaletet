// <head> SEO block. Existing URLs carry the values Rank Math printed on WordPress (post.seo / data/seo.json);
// new posts get the same block from postSeo().
import seoPages from '../data/seo.json';
import overrides from '../data/seo-overrides.json';
import { SITE, postCats, type Post } from './site';
export type Seo = { title: string; desc?: string; robots: string; canonical?: string; og: [string, string][]; ld?: any; ldx?: any[] };
const INDEX = 'index, follow, max-snippet:-1, max-video-preview:-1, max-image-preview:large';
const e = (s: string) => String(s).replace(/&(?!(#\d+|#x[\da-f]+|[a-z]+\d*);)/gi, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
export function headHtml(s: Seo) {
	const o = [`<title>${e(s.title)}</title>`];
	if (s.desc) o.push(`<meta name="description" content="${e(s.desc)}">`);
	o.push(`<meta name="robots" content="${s.robots}">`);
	if (s.canonical) o.push(`<link rel="canonical" href="${s.canonical}">`);
	for (const [k, v] of s.og) o.push(`<meta ${k.startsWith('twitter:') ? 'name' : 'property'}="${k}" content="${e(v)}">`);
	if (s.ld) o.push(`<script type="application/ld+json" class="rank-math-schema">${JSON.stringify(s.ld).replace(/</g, '\\u003c')}</script>`);
	for (const x of s.ldx || []) o.push(`<script type="application/ld+json">${JSON.stringify(x).replace(/</g, '\\u003c')}</script>`);
	return o.join('\n');
}

/** New title / description everywhere the old one is used: <title>, meta, Open Graph, Twitter and JSON-LD. */
export function retitle(s: Seo, title = s.title, desc = s.desc): Seo {
	const swap = (v: any): any => typeof v === 'string' ? (v === s.title ? title : s.desc && v === s.desc ? desc : v) : Array.isArray(v) ? v.map(swap) : v && typeof v === 'object' ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, swap(x)])) : v;
	const og = swap(s.og) as [string, string][];
	if (desc && !s.desc) for (const k of ['og:description', 'twitter:description']) og.splice(og.findIndex((x) => x[0] === k.replace('description', 'title')) + 1, 0, [k, desc]);
	return { ...s, title, desc, og, ld: swap(s.ld) };
}
/** Hand-written titles and descriptions: src/data/seo-overrides.json {"/path/": {"title": …, "desc": …}} */
const over = (path: string, s: Seo): Seo => { const o = (overrides as Record<string, { title?: string; desc?: string }>)[path]; return o ? retitle(s, o.title, o.desc) : s; };
export const pageSeo = (path: string): Seo | undefined => { const s = (seoPages as any)[path]; return s && over(path, s); };

const LOGO = { '@type': 'ImageObject', '@id': `${SITE}/#logo`, url: `${SITE}/wp-content/uploads/2024/08/logo-1-e1723803799267.png`, contentUrl: `${SITE}/wp-content/uploads/2024/08/logo-1-e1723803799267.png`, caption: 'Zaletět', inLanguage: 'cs', width: '500', height: '236' };
const PERSON = { '@type': ['Person', 'Organization'], '@id': `${SITE}/#person`, name: 'Ha Duy Huy', logo: LOGO, image: LOGO };
const WEBSITE = { '@type': 'WebSite', '@id': `${SITE}/#website`, url: SITE, name: 'Zaletět', alternateName: 'Zaletět', publisher: { '@id': `${SITE}/#person` }, inLanguage: 'cs' };
const mime = (u: string) => (/\.png$/i.test(u) ? 'image/png' : /\.webp$/i.test(u) ? 'image/webp' : 'image/jpeg');
const plain = (s: string) => s.replace(/&nbsp;/g, '\u00a0').replace(/&amp;/g, '&').replace(/&#8211;/g, '–').replace(/&#8217;/g, '’').replace(/&#8222;/g, '„').replace(/&#8220;/g, '“').replace(/&quot;/g, '"');

const BRAND = / [-–|] Zaletět$/, REDAKCE = { '@type': 'Organization', name: 'Redakce Zaletět', url: `${SITE}/o-projektu/` };
/** Rules for every article, old and new: the brand only fits into titles up to 60 characters; headline without it; a named author. */
export function postSeo(p: Post): Seo {
	let s = over(`/${p.slug}/`, rawPostSeo(p));
	if (s.title.length > 60 && BRAND.test(s.title)) s = retitle(s, s.title.replace(BRAND, ''));
	// imported articles carry a frozen SEO snapshot; an edited article must report its real date
	s = { ...s, og: s.og.map(([k, v]) => [k, k === 'og:updated_time' || k === 'article:modified_time' ? p.modified : v] as [string, string]) };
	const g: any[] = s.ld?.['@graph'];
	if (!g) return s;
	const named = new Set(g.filter((n) => n.name).map((n) => n['@id']));
	const graph = g.filter((n) => !(n['@type'] === 'Person' && !n.name)).map((n) => n['@type'] !== 'BlogPosting' ? n
		: { ...n, headline: plain(p.title), author: p.deal || !n.author?.name || !named.has(n.author['@id']) ? REDAKCE : { '@type': 'Person', ...n.author } });
	return { ...s, ld: { ...s.ld, '@graph': graph.map((n) => (n.dateModified ? { ...n, dateModified: p.modified } : n)) } };
}

function rawPostSeo(p: Post): Seo {
	if (p.seo) return p.seo;
	const url = `${SITE}/${p.slug}/`, title = `${plain(p.title)} - Zaletět`, desc = p.excerpt, sec = postCats(p)[0]?.name || 'Blog';
	const im = p.img, iu = im && SITE + im.src;
	const og: [string, string][] = [['og:locale', 'cs_CZ'], ['og:type', 'article'], ['og:title', title], ['og:description', desc], ['og:url', url], ['og:site_name', 'Zaletět'], ['article:section', sec]];
	if (p.modified !== p.date) og.push(['og:updated_time', p.modified]);
	if (im) og.push(['og:image', iu!], ['og:image:secure_url', iu!], ['og:image:width', String(im.w)], ['og:image:height', String(im.h)], ['og:image:alt', im.alt], ['og:image:type', mime(im.src)]);
	og.push(['article:published_time', p.date]);
	if (p.modified !== p.date) og.push(['article:modified_time', p.modified]);
	og.push(['twitter:card', 'summary_large_image'], ['twitter:title', title], ['twitter:description', desc]);
	if (im) og.push(['twitter:image', iu!]);
	const graph: any[] = [PERSON, WEBSITE];
	if (im) graph.push({ '@type': 'ImageObject', '@id': iu, url: iu, width: String(im.w), height: String(im.h), caption: im.alt, inLanguage: 'cs' });
	graph.push({ '@type': 'WebPage', '@id': `${url}#webpage`, url, name: title, datePublished: p.date, dateModified: p.modified, isPartOf: { '@id': `${SITE}/#website` }, ...(im ? { primaryImageOfPage: { '@id': iu } } : {}), inLanguage: 'cs' });
	graph.push({ '@type': 'BlogPosting', headline: title, datePublished: p.date, dateModified: p.modified, articleSection: sec, author: { '@id': `${SITE}/#person` }, publisher: { '@id': `${SITE}/#person` }, description: desc, name: title, '@id': `${url}#richSnippet`, isPartOf: { '@id': `${url}#webpage` }, ...(im ? { image: { '@id': iu } } : {}), inLanguage: 'cs', mainEntityOfPage: { '@id': `${url}#webpage` } });
	return { title, desc, robots: INDEX, canonical: url, og, ld: { '@context': 'https://schema.org', '@graph': graph } };
}

/** Archive page N: SEO of page 1 with its own URL, title and description. */
export function archiveSeo(base: string, n: number, total: number): Seo {
	const live = pageSeo(base)!;
	if (n === 1) return live;
	const url = `${SITE}${base}page/${n}/`, name = live.title.replace(BRAND, '');
	const s = retitle(live, `${name} – strana ${n} z ${total}`, live.desc && `${live.desc.replace(/[.\s]*$/, '')} (strana ${n} z ${total}).`);
	const swap = (o: any): any => JSON.parse(JSON.stringify(o).replaceAll(`${SITE}${base}`, url));
	return { ...s, canonical: s.canonical && url, og: swap(s.og), ld: s.ld && swap(s.ld) };
}
