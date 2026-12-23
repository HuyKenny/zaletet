// @ts-check
import { defineConfig } from 'astro/config';

// Static build → Cloudflare Pages ($0). Every old WordPress URL ends with "/" — keep it.
export default defineConfig({
	site: 'https://zaletet.cz',
	output: 'static',
	trailingSlash: 'always',
	build: { format: 'directory', inlineStylesheets: 'never', concurrency: 4 },
	compressHTML: false,
	prefetch: false,
	devToolbar: { enabled: false },
});
