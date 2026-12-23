// Cheapest return fare per destination for the search form (suggestions before typing, cheapest dates).
import { board, byCode } from '../../lib/site';
export const GET = () => new Response(JSON.stringify(board(99).map((r) => { const d = byCode(r.code)!; return [r.code, d.city, d.country, Math.round(r.price), r.depart, r.return]; })), { headers: { 'content-type': 'application/json' } });
