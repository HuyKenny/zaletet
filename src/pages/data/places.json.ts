import d from '../../data/places.json';
import n from '../../data/names.json';
export const GET = () => new Response(JSON.stringify({ ...d, cities: n.cities }));
