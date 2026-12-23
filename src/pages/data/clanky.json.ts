// Index for the deals filter and /hledat/: s slug, t title, e excerpt, i image, k date, g category, d deal
import { dFull, dealDest, posts, postCats } from '../../lib/site';
const un = (s: string) => s.replace(/<[^>]*>/g, '').replace(/&nbsp;/g, '\u00a0').replace(/&amp;/g, '&').replace(/&#8211;/g, '–').replace(/&#8222;/g, '„').replace(/&#8220;/g, '“').replace(/&#8217;/g, '’').replace(/&#8230;/g, '…');
export const GET = () => new Response(JSON.stringify(posts.map((p) => ({
	s: p.slug, t: un(p.title), e: p.excerpt, i: (p.img?.sizes.medium_large || [p.img?.src])[0], k: dFull(p.date), g: postCats(p)[0]?.name,
	d: p.deal && p.cats.includes('levne-letenky-za-akcni-cenu') ? { o: p.deal.origin || 'Praha', l: dealDest(p), x: p.deal.destination, c: p.deal.price, t: p.deal.trip || 'letenka' } : undefined,
}))));
