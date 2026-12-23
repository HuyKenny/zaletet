#!/usr/bin/env python3
"""Snapshot every public URL of the live WordPress site (HTML gz + status) into the backup folder.
Resumable and gentle: 2 workers, back-off on 5xx (shared WEDOS pool). Follows internal links it finds."""
import gzip, html, json, re, sys, threading, time, urllib.parse, urllib.request, urllib.error, queue
from pathlib import Path
B = Path('/home/kenny/ai/backups/zaletet-wp-2026-12-23'); H = B / 'html'; IDX = B / 'crawl.json'
HOST = 'https://zaletet.cz'
idx = json.loads(IDX.read_text()) if IDX.exists() else {}
seen, q, lock = set(), queue.Queue(), threading.Lock()
class NoRedir(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
op = urllib.request.build_opener(NoRedir)
def name(p): return urllib.parse.quote(p, safe='') [:200] + '.html.gz'
def add(u):
    u = html.unescape(u).split('#')[0]
    if u.startswith('/') and not u.startswith('//'): u = HOST + u
    if not u.startswith(HOST): return
    p = u[len(HOST):] or '/'
    if re.search(r'^/(wp-content|wp-json|wp-admin|wp-includes|cdn-cgi|xmlrpc)|/feed/$|zt_v4|\.(js|css|png|jpe?g|webp|svg|ico|xml)$', p) and p != '/feed/': return
    if '?' in p and 'zfi_page' not in p: return
    with lock:
        if p in seen: return
        seen.add(p)
    q.put(p)
def fetch(p):
    for i in range(6):
        try:
            r = op.open(urllib.request.Request(HOST + urllib.parse.quote(p, safe='/%?=&+,;:@~'), headers={'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64)', 'Accept-Encoding': 'gzip'}), timeout=60)
            b = r.read(); return r.status, '', gzip.decompress(b) if r.headers.get('Content-Encoding') == 'gzip' else b
        except urllib.error.HTTPError as e:
            if e.code in (301, 302, 307, 308): return e.code, e.headers.get('Location', ''), b''
            if e.code in (404, 410): return e.code, '', b''
            time.sleep(8 * (i + 1))
        except Exception: time.sleep(5 * (i + 1))
    return 0, '', b''
def work():
    while True:
        p = q.get()
        try:
            f = H / name(p)
            if p in idx and (idx[p]['s'] != 200 or f.exists()) and idx[p]['s']:
                body = gzip.decompress(f.read_bytes()) if f.exists() else b''
            else:
                s, loc, body = fetch(p)
                if s == 200: f.write_bytes(gzip.compress(body))
                with lock: idx[p] = {'s': s, 'to': loc}
                time.sleep(.25)
            for m in re.findall(rb'href=["\']([^"\']+)["\']', body): add(m.decode('utf8', 'replace'))
        except Exception as e: print('ERR', p, e, flush=True)
        q.task_done()
for u in ['/', '/blog/', '/feed/', '/author/kenny/', '/blog/page/2/', '/category/levne-letenky-za-akcni-cenu/page/2/', '/tag/barcelona/page/2/']: add(HOST + u)
for t in ('pages', 'categories', 'tags'):
    f = B / 'rest' / f'{t}.json'
    if f.exists():
        for r in json.loads(f.read_text()):
            if r.get('status', 'publish') == 'publish': add(r['link'])
for l in open(B / 'db-extract' / 'posts.ndjson'):
    r = json.loads(l)
    if r['post_status'] == 'publish' and r['post_type'] == 'post': add('/' + r['post_name'] + '/')
for l in open(B / 'db-extract' / 'prli_links.ndjson'): add('/' + json.loads(l)['slug'])
for u in ['/', '/blog/', '/feed/', '/author/kenny/'] + sys.argv[1:]: add(HOST + u)
for _ in range(2): threading.Thread(target=work, daemon=True).start()
def save():
    with lock: IDX.write_text(json.dumps(idx, ensure_ascii=False, indent=0))
while q.unfinished_tasks:
    time.sleep(10); save(); print(len(idx), 'left', q.unfinished_tasks, flush=True)
save()
from collections import Counter; print('DONE', Counter(v['s'] for v in idx.values()))
