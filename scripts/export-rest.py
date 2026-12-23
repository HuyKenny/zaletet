#!/usr/bin/env python3
"""Read-only export of the WordPress content over REST into the backup folder (not committed)."""
import base64, json, sys, time, urllib.request, urllib.error
from pathlib import Path
OUT = Path('/home/kenny/ai/backups/zaletet-wp-2026-12-23/rest')
env = {}
for l in open('/home/kenny/ai/credentials/.zaletet-credentials.env'):
    if '=' in l and not l.startswith('#'):
        k, v = l.rstrip('\n').split('=', 1); env[k.strip()] = v.strip().strip('"\'')
AUTH = 'Basic ' + base64.b64encode(f"{env['WP_USER']}:{env['WP_APP_PASSWORD']}".encode()).decode()
def get(path):
    for i in range(5):
        try:
            r = urllib.request.Request('https://zaletet.cz/wp-json/' + path, headers={'Authorization': AUTH, 'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64)'})
            with urllib.request.urlopen(r, timeout=60) as f:
                return json.load(f), int(f.headers.get('X-WP-TotalPages') or 1)
        except Exception as e:
            print('retry', path[:60], e, file=sys.stderr); time.sleep(5 * (i + 1))
    raise SystemExit('failed ' + path)
def dump(t, extra='', per=100):
    rows, p, n = [], 1, 1
    while p <= n:
        d, n = get(f'wp/v2/{t}?per_page={per}&page={p}{extra}'); rows += d; p += 1; time.sleep(.5)
    (OUT / f'{t}.json').write_text(json.dumps(rows, ensure_ascii=False)); print(t, len(rows), flush=True)
for t in sys.argv[1:] or ['categories', 'tags', 'pages', 'media', 'posts']:
    dump(t, '&context=edit' + ('&status=any' if t in ('posts', 'pages') else ''), 50 if t == 'posts' else 100)
