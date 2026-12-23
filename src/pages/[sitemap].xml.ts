import { files, urlset, xml } from '../lib/sitemap';
export const getStaticPaths = () => Object.keys(files).map((sitemap) => ({ params: { sitemap } }));
export const GET = ({ params }: any) => xml(urlset(files[params.sitemap]));
