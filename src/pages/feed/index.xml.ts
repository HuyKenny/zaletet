// RSS. Cloudflare serves /feed/ from this file through a 200 rewrite in _redirects.
import { SITE, categories, posts } from '../../lib/site';
const abs = (h: string) => h.replace(/(href|src)="\//g, `$1="${SITE}/`).replace(/(srcset="|, )\//g, `$1${SITE}/`);
const cd = (s: string) => `<![CDATA[${s.replaceAll(']]>', ']]]]><![CDATA[>')}]]>`;
const rfc = (s: string) => new Date(s).toUTCString().replace('GMT', '+0000');
const xml = (s: string) => s.replace(/&(?!#?\w+;)/g, '&amp;').replace(/&nbsp;/g, '&#160;').replace(/</g, '&lt;');
export const GET = () => new Response(`<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:sy="http://purl.org/rss/1.0/modules/syndication/">
<channel>
	<title>Zaletět</title>
	<atom:link href="${SITE}/feed/" rel="self" type="application/rss+xml" />
	<link>${SITE}</link>
	<description>Levné letenky za akční ceny</description>
	<lastBuildDate>${rfc(posts.map((p) => p.modified).sort().at(-1)!)}</lastBuildDate>
	<language>cs</language>
	<sy:updatePeriod>daily</sy:updatePeriod>
	<sy:updateFrequency>1</sy:updateFrequency>
	<image><url>${SITE}/wp-content/uploads/2026/09/zaletet-site-icon-2026-150x150.png</url><title>Zaletět</title><link>${SITE}</link><width>32</width><height>32</height></image>
${posts.slice(0, 10).map((p) => `	<item>
		<title>${xml(p.title)}</title>
		<link>${SITE}/${p.slug}/</link>
		${p.author ? `<dc:creator>${cd(p.author)}</dc:creator>` : ''}
		<pubDate>${rfc(p.date)}</pubDate>
		${p.cats.map((c) => `<category>${cd(categories.find((x) => x.slug === c)?.name || c)}</category>`).join('')}
		<guid isPermaLink="false">${p.id < 1e6 ? `${SITE}/?p=${p.id}` : `${SITE}/${p.slug}/`}</guid>
		<description>${cd(p.excerpt)}</description>
		<content:encoded>${cd(abs(p.content))}</content:encoded>
	</item>`).join('\n')}
</channel>
</rss>
`, { headers: { 'Content-Type': 'application/rss+xml; charset=utf-8' } });
