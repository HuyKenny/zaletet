#!/usr/bin/env python3
"""Migration: download every /wp-content/uploads image referenced by the built site (dist/) into public/.
Static files only, through Cloudflare, 4 workers; resumable."""
import concurrent.futures as cf, html, re, sys, time, urllib.parse, urllib.request
from pathlib import Path
D, P = Path('dist'), Path('public'); need = set()
for f in [*D.rglob('*.html'), *D.rglob('*.xml'), *D.rglob('*.json')]:
    need |= {html.unescape(u) for u in re.findall(r'/wp-content/uploads/[^"\'\s,)<>\\]+', f.read_text(errors='ignore'))}
todo = [u for u in sorted(need) if not (P / urllib.parse.unquote(u.lstrip('/'))).exists()]
print('referenced', len(need), 'todo', len(todo), flush=True)
def get(u):
    for i in range(3):
        try:
            r = urllib.request.urlopen(urllib.request.Request('https://zaletet.cz' + urllib.parse.quote(urllib.parse.unquote(u)), headers={'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64)'}), timeout=40)
            b = r.read()
            if not r.headers.get('content-type', '').startswith(('image/', 'video/', 'application/pdf')): return u, 'type ' + r.headers.get('content-type', '')
            t = P / urllib.parse.unquote(u.lstrip('/')); t.parent.mkdir(parents=True, exist_ok=True); t.write_bytes(b); return u, None
        except urllib.error.HTTPError as e:
            if e.code == 404: return u, '404'
            time.sleep(4)
        except Exception as e: time.sleep(4); err = str(e)
    return u, 'failed'
bad = []; end = time.time() + (float(sys.argv[1]) if len(sys.argv) > 1 else 1e9)
with cf.ThreadPoolExecutor(4) as ex:
    for i, (u, e) in enumerate(ex.map(lambda u: get(u) if time.time() < end else (u, 'later'), todo)):
        if e: bad.append((u, e))
        if i % 200 == 0: print(i, len(bad), flush=True)
print('bad', len([b for b in bad if b[1] != 'later']), [b for b in bad if b[1] != 'later'][:15], 'later', len([b for b in bad if b[1] == 'later']))
