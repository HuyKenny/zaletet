#!/usr/bin/env python3
"""One-off (migration): dedupe state for the importer from the WordPress postmeta. Source URLs are stored hashed."""
import collections, hashlib, json
B = '/home/kenny/ai/backups/zaletet-wp-2026-12-23/db-extract/'
m = collections.defaultdict(dict)
for l in open(B + 'postmeta.ndjson'):
    d = json.loads(l)
    if d['meta_key'].startswith('_zfi'): m[d['id']][d['meta_key']] = d['meta_value']
h = lambda k, v: hashlib.sha1(f'{k}|{v}'.encode()).hexdigest()[:16]
seen = sorted({h(k, x[k]) for x in m.values() for k in ('_zfi_source_url', '_zfi_source_hash', '_zfi_dedupe_key') if x.get(k)})
air = {}
json.dump({'seen': seen, 'pelikan': [], 'nextId': 1000000, 'lastArticle': '2026-12-12'}, open('src/data/import-state.json', 'w'), indent=0)
print(len(seen), 'keys from', len(m), 'posts')
