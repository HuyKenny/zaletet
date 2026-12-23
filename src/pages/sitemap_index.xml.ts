import { index, xml } from '../lib/sitemap';
export const GET = () => xml(index());
