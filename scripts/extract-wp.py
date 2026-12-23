#!/usr/bin/env python3
"""One-off: WordPress snapshot (backups/zaletet-wp-2026-12-23) → src/data/*. Safe to re-run until the cut-over."""
import gzip, html, json, re, sys, urllib.parse
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo
B = Path('/home/kenny/ai/backups/zaletet-wp-2026-12-23'); H = B / 'html'
A = Path(__file__).resolve().parent.parent; D = A / 'src/data'
SITE = 'https://zaletet.cz'
nd = lambda n: [json.loads(l) for l in open(B / 'db-extract' / f'{n}.ndjson')]
rest = lambda n: json.loads((B / 'rest' / f'{n}.json').read_text())
def cfmail(h):
    """Cloudflare hid e-mails on the live zone; the static site needs the plain address."""
    dec = lambda x: ''.join(chr(int(x[i:i + 2], 16) ^ int(x[:2], 16)) for i in range(2, len(x), 2))
    h = re.sub(r'href="/cdn-cgi/l/email-protection#([0-9a-f]+)"', lambda m: 'href="mailto:' + dec(m[1]) + '"', h)
    h = re.sub(r'<a href="/cdn-cgi/l/email-protection"[^>]*data-cfemail="([0-9a-f]+)"[^>]*>.*?</a>', lambda m: '<a href="mailto:%s">%s</a>' % (dec(m[1]), dec(m[1])), h, flags=re.S)
    return re.sub(r'<span[^>]*data-cfemail="([0-9a-f]+)"[^>]*>.*?</span>', lambda m: dec(m[1]), h, flags=re.S)
def page(path):
    f = H / (urllib.parse.quote(path, safe='')[:200] + '.html.gz')
    return cfmail(gzip.decompress(f.read_bytes()).decode()) if f.exists() else None
def dump(name, o, **k): (D / name).write_text(json.dumps(o, ensure_ascii=False, **(k or {'indent': 1})) + '\n')
rel = lambda s: re.sub(r'https?://(?:www\.)?zaletet\.cz(?=[/"\'\s])', '', re.sub(r'(href=["\'])https?://(?:www\.)?zaletet\.cz(["\'])', r'\1/\2', s))
u = lambda s: html.unescape(s)

def seo(h, keep_faq=True):
    head = h[:h.index('</head>')]
    g = lambda r: (re.search(r, head, re.S) or [None, ''])[1]
    o = {'title': u(g(r'<title>(.*?)</title>')), 'desc': u(g(r'<meta name="description" content="(.*?)"')), 'robots': g(r'<meta name="robots" content="(.*?)"')}
    c = g(r'<link rel="canonical" href="(.*?)"')
    if c: o['canonical'] = c
    o['og'] = [[k, u(v)] for k, v in re.findall(r'<meta (?:property|name)="((?:og|article|twitter):[^"]+)" content="(.*?)"', head)]
    x = []
    for cls, body in re.findall(r'<script type="application/ld\+json"([^>]*)>(.*?)</script>', h, re.S):
        j = json.loads(body)
        if 'rank-math' in cls: o['ld'] = j
        elif j.get('@type') == 'BreadcrumbList' or (j.get('@type') == 'FAQPage' and not keep_faq): pass
        else: x.append(j)
    if x: o['ldx'] = x
    return {k: v for k, v in o.items() if v not in ('', None)}

# ---- images
up = SITE + '/wp-content/uploads/'
imgs = {}
def img(mid):
    m = MEDIA.get(int(mid)) if str(mid).isdigit() else None
    if not m: return None
    d = m['media_details']; s = m['source_url'].replace(SITE, '')
    if not d.get('width'): return None
    sizes = {}
    for k, v in (d.get('sizes') or {}).items():
        if k in ('full', 'thumbnail'): continue
        sizes[k] = [v['source_url'].replace(SITE, ''), int(v['width']), int(v['height'])]
    r = {'src': s, 'w': int(d['width']), 'h': int(d['height']), 'alt': m['alt_text'], 'sizes': sizes}
    cap = u(re.sub(r'<[^>]+>', '', m['caption'].get('raw') or m['caption'].get('rendered') or '')).strip()
    if cap: r['cap'] = cap
    return r
MEDIA = {m['id']: m for m in rest('media')}

# ---- taxonomies
tax = {}
for n in ('categories', 'tags'):
    tax[n] = [{'id': t['id'], 'slug': t['slug'], 'name': u(t['name']), 'desc': u(re.sub(r'<[^>]+>', '', t.get('description') or '')).strip()} for t in rest(n)]
dump('taxonomy.json', tax)
cid = {n: {t['id']: t['slug'] for t in tax[n]} for n in tax}
terms = {}  # post id → slugs, from the REST posts export if it exists, otherwise from the archives
meta = {}
for r in nd('postmeta'): meta.setdefault(int(r['id']), {})[r['meta_key']] = r['meta_value']
rel_terms = nd('term_rel') if (B / 'db-extract/term_rel.ndjson').exists() else []
for r in rel_terms: terms.setdefault(int(r['id']), {}).setdefault(r['taxonomy'], []).append(r['slug'])

# ---- posts
tz = ZoneInfo('Europe/Prague')
iso = lambda s: datetime.fromisoformat(s).replace(tzinfo=tz).isoformat()
P = D / 'posts'; P.mkdir(exist_ok=True)
missing, n = [], 0
for r in nd('posts'):
    if r['post_type'] != 'post' or r['post_status'] != 'publish': continue
    h = page(f"/{r['post_name']}/")
    if not h: missing.append(r['post_name']); continue
    pid = int(r['id']); m = meta.get(pid, {})
    c = re.search(r'<div class="zt4-prose zt4-post__content">(.*?)</div>\s*<div class="zt4-post__cta">', h, re.S)
    t = re.search(r'<h1 class="zt4-post__title">(.*?)</h1>', h, re.S)[1]
    mt = re.search(r'<p class="zt4-post__meta">(.*?)</p>', h, re.S)[1]
    spans = [s for s in re.findall(r'<span>(.*?)</span>', mt)]
    o = {'id': pid, 'slug': r['post_name'], 'title': t, 'date': iso(r['post_date']), 'modified': iso(r['post_modified']),
         'cats': terms.get(pid, {}).get('category', []), 'tags': terms.get(pid, {}).get('post_tag', []),
         'excerpt': u(re.sub(r'<[^>]+>', '', r['post_excerpt'])).strip(), 'min': int(re.search(r'\d+', spans[0])[0])}
    if len(spans) > 1: o['author'] = spans[1]
    i = img(m.get('_thumbnail_id', ''))
    if i and 'zt4-post__hero' in h: o['img'] = i
    if m.get('_zfi_source_url'):
        o['deal'] = {'destination': m.get('_zfi_destination', ''), 'origin': m.get('_zfi_origin', ''), 'price': int(m.get('_zfi_price_numeric') or 0), 'trip': m.get('_zfi_trip_type', ''), 'airline': m.get('_zfi_airline', '')}
    o['content'] = rel(c[1]).strip()
    lead = next((x for x in re.findall(r'/category/([^/"]+)/', h[h.index('<nav class="zt4-crumbs'):h.index('<h1 class="zt4-post__title">')]) if x in o['cats']), None)
    CN = {'recko': 'rz', 'spanelsko': 'sz'}
    o['cats'].sort(key=lambda x: (x != lead, CN.get(x, x)))  # Rank Math primary category first
    if 'Najděte letenku k příštímu výletu' in h and re.search(r'CDF:C[A-Z]{3},CDT:C[A-Z]{3}', o['content']): o['noRoute'] = True
    o['seo'] = seo(h)
    (P / f"{r['post_name']}.json").write_text(json.dumps(o, ensure_ascii=False, indent=1) + '\n'); n += 1
print('posts', n, 'missing', len(missing), missing[:3])

# ---- pages, archives
S = {}
dest = json.loads((D / 'destinations.json').read_text()); pj = json.loads((D / 'pages.json').read_text())
routes = {'/' + v['slug'] + '/' for v in pj.values()}
paths = [p['link'].replace(SITE, '') for p in rest('pages') if p['status'] == 'publish'] + ['/author/kenny/']
for k, b in (('categories', 'category'), ('tags', 'tag')): paths += [f"/{b}/{t['slug']}/" for t in tax[k]]
for p in paths + [x + 'page/2/' for x in paths]:
    h = page(p)
    if h: S[p] = seo(h, p not in routes)
    elif not p.endswith('page/2/'): print('no snapshot', p)
S['404'] = seo((A / 'seed/live-404.html').read_text())
dump('seo.json', S)

M = D / 'main'; M.mkdir(exist_ok=True)
main = lambda p: rel(re.search(r'<main id="obsah" class="zt4-main">(.*?)</main>', page(p), re.S)[1])
for s in ('hotely', 'o-projektu', 'podminky-pouziti', 'ochrana-osobnich-udaju', 'cookies'):
    if page(f'/{s}/'): (M / f'{s}.html').write_text(main(f'/{s}/').strip() + '\n')
sec = lambda p: re.split(r'(?=<section )', main(p))[1:]
h = sec('/')
(M / 'home-moods.html').write_text(h[1]); (M / 'home-how.html').write_text(h[4] + h[5]); (M / 'home-band.html').write_text(h[7] + h[8])
h = sec('/levne-letenky-z-prahy/'); print([re.sub(r'\s+', ' ', x)[:60] for x in h])
(M / 'hub-text.html').write_text(''.join(h[-2:]))
d = page('/levne-letenky-za-akcni-cenu/')
if d:
    dm = rel(re.search(r'<div class="zt4-prose zt4-prose--wide">(.*?)</div>\s*</div>\s*</section>\s*</main>', d, re.S)[1])
    i, j = dm.index('<section class="zfi-landing'), dm.index('<div class="zfi-seo-copy">')
    (M / 'deals-top.html').write_text(dm[:i]); k = dm.index('</section>', j)
    (M / 'deals-note.html').write_text(dm[j:k]); (M / 'deals-bottom.html').write_text(dm[k + 10:])
    (A / 'src/styles/zfi.css').write_text((Path('/home/kenny/ai/weby/zaletet/flight-importer/assets/css/frontend.css')).read_text() + re.search(r'<style id="zfi-frontend-inline-css">(.*?)</style>', d, re.S)[1])
ids = {str(m['id']) for m in json.loads((D / 'media.json').read_text()).values()}
dump('images.json', {i: img(i) for i in sorted(ids)})

# ---- prices: last good copies the plugin kept
import subprocess
opts = {r['option_name']: r['option_value'] for r in nd('options') if r['option_name'].startswith('zt4s_')}
dec = json.loads(subprocess.run(['php', '-r', '$a=json_decode(stream_get_contents(STDIN),true);echo json_encode(array_map("unserialize",$a));'], input=json.dumps(opts), capture_output=True, text=True).stdout)
pr = {'cheapest': {}, 'months': {}, 'offers': {}}
fix = lambda r: {k: r[k] for k in ('code', 'price', 'airline', 'transfers', 'depart', 'return', 'url', 'fetched')} if r else None
for k, v in dec.items():
    a = k.split('_')
    if a[1] == 'c': pr['cheapest'][a[2]] = fix(v)
    elif a[1] == 'm': pr['months'].setdefault(a[2], {})[a[3]] = fix(v)
    else: pr['offers'][a[2]] = [fix(x) for x in v]
if not (D / 'prices.json').exists() or '--prices' in sys.argv: dump('prices.json', pr)
