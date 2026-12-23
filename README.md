# zaletet.cz

Static site (Astro) on Cloudflare Pages, migrated 1:1 from WordPress in December 2026.

- `src/data/posts/*.json` articles, `src/data/main/*.html` static page bodies, `src/data/prices.json` prices (nightly).
- `scripts/import/run.php` nightly flight-deal import: the original WordPress importer (`zfi/`, unchanged) on a small shim. `--dry` writes nothing; `ZFI_FAKE_OPENAI=fail` simulates an OpenAI outage.
- `scripts/fetch-prices.mjs` prices from Travelpayouts, failed calls keep the last value.
- `scripts/build-static.mjs` → `_redirects`, `_headers`. `scripts/check-dist.mjs` is the gate before every deploy.
- `scripts/test-browser.cjs` functional test (search, autocomplete, filter, paging, menu).

Deploy: push to `main`. Small fix: `gh workflow run build-deploy -f mode=quick`. Nightly import runs at 0:17 UTC.
Keys live only in GitHub Secrets: `OPENAI_API_KEY`, `PEXELS_API_KEY`, `TRAVELPAYOUTS_TOKEN`, `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_ACCOUNT_ID`.
