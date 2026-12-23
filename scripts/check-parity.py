#!/usr/bin/env python3
"""Migration check: dist/ vs. the WordPress snapshot (SEO head, JSON-LD, visible text of <main>, links, images)."""
import collections, difflib, gzip, html, json, re, sys, urllib.parse
from pathlib import Path
B = Path('/home/kenny/ai/backups/zaletet-wp-2026-12-23'); D = Path('dist')
idx = json.loads((B / 'crawl.json').read_text())
MAIL = re.compile(r'<(a|span)[^>]*data-cfemail=.*?</\1>', re.S)
strip = lambda s: re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style)\b.*?</\1>', ' ', s, flags=re.S))).replace('\xa0', ' ')).strip()
def one(h, r):
    m = re.search(r, h, re.S); return re.sub(r'\s+', ' ', html.unescape(m[1])).strip() if m else ''
def info(h):
    h = MAIL.sub('MAIL', h); h = re.sub(r'<a href="mailto:[^"]*">[^<]*@[^<]*</a>', 'MAIL', h)
    main = re.search(r'<main.*?</main>', h, re.S)[0]
    ld = [json.loads(x) for x in re.findall(r'<script[^>]*application/ld\+json[^>]*>(.*?)</script>', h, re.S)]
    links = [re.sub(r'^https?://zaletet\.cz', '', html.unescape(x)) or '/' for x in re.findall(r'<a\b[^>]*href="([^"]*)"', main)]
    return dict(title=one(h, r'<title>(.*?)</title>'), desc=one(h, r'<meta name="description" content="(.*?)"'), robots=one(h, r'<meta name="robots" content="(.*?)"'),
        canonical=one(h, r'<link rel="canonical" href="(.*?)"'), h1=[strip(x) for x in re.findall(r'<h1.*?</h1>', h, re.S)], og=sorted(html.unescape(a + '=' + b) for a, b in re.findall(r'<meta (?:property|name)="((?:og|article|twitter):[^"]+)" content="(.*?)"', h)),
        ld=sorted(json.dumps(x, sort_keys=True, ensure_ascii=False) for x in ld), text=strip(main), links=links,
        imgs=[re.sub(r'^https?://zaletet\.cz', '', x) for x in re.findall(r'<img[^>]*?\ssrc="([^"]*)"', main)], srcset=re.findall(r'<img[^>]*?\ssrcset="([^"]*)"', main))
bad = collections.Counter(); ex = collections.defaultdict(list); n = 0
for p, v in idx.items():
    if v['s'] != 200 or '?' in p or p == '/feed/' or 'pagefind' in p: continue
    f = B / 'html' / (urllib.parse.quote(p, safe='')[:200] + '.html.gz'); g = D / p.strip('/') / 'index.html'
    if not f.exists(): continue
    if not g.exists(): bad['PAGE MISSING'] += 1; ex['PAGE MISSING'].append((p, '', '')); continue
    n += 1; a, b = info(gzip.decompress(f.read_bytes()).decode()), info(g.read_text())
    # deliberate: the deals category always answered 301 -> deals page, links now go straight there
    fix = lambda t: t.replace('/category/levne-letenky-za-akcni-cenu/', '/levne-letenky-za-akcni-cenu/')
    a['links'] = [fix(u) for u in a['links']]; a['ld'] = sorted(fix(u) for u in a['ld']); b['ld'] = sorted(b['ld'])
    for k in a:
        x, y = a[k], b[k]
        if k == 'srcset': x = [re.sub(r'https?://zaletet\.cz', '', s) for s in x]
        if x != y:
            bad[k] += 1
            if k == 'text':
                sm = difflib.SequenceMatcher(None, x.split(' '), y.split(' '), autojunk=False)
                d = [(' '.join(x.split(' ')[i1:i2]), ' '.join(y.split(' ')[j1:j2])) for t, i1, i2, j1, j2 in sm.get_opcodes() if t != 'equal']
                ex[k].append((p, d[:3], len(d)))
            elif isinstance(x, list): ex[k].append((p, [s for s in x if s not in y][:3], [s for s in y if s not in x][:3]))
            else: ex[k].append((p, x, y))
print('compared', n, dict(bad))
for k in ex:
    print('==', k)
    for e in ex[k][:int(sys.argv[1]) if len(sys.argv) > 1 else 4]: print('  ', str(e)[:700])
