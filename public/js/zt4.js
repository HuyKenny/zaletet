/* Zaletět v4 — frontend. Config: window.ZT4 = { origin, searchBase, marker } */
(function () {
  'use strict';
  /* old WordPress search URL */
  var qs = new URLSearchParams(location.search).get('s');
  if (qs !== null && location.pathname === '/') { location.replace('/hledat/?s=' + encodeURIComponent(qs)); return; }
  var CFG = window.ZT4 || {};

  /* GA4 (gtag from Rank Math); falls back to dataLayer for GTM setups. */
  function track(name, params, done) {
    params = Object.assign({ transport_type: 'beacon' }, params || {});
    var called = false, finish = function () { if (!called) { called = true; if (done) done(); } };
    if (typeof window.gtag === 'function') {
      if (window.zt4LoadGtag) window.zt4LoadGtag();
      if (done) { params.event_callback = finish; setTimeout(finish, 1200); }
      window.gtag('event', name, params);
    } else {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push(Object.assign({ event: name }, params));
      finish();
    }
  }
  function pad(n) { return n < 10 ? '0' + n : '' + n; }
  function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function ddmm(s) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || ''); return m ? m[3] + m[2] : ''; }
  function debounce(fn, ms) { var t; return function () { var a = arguments; clearTimeout(t); t = setTimeout(function () { fn.apply(null, a); }, ms); }; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  /* Autocomplete: Czech dictionary (/data/places.json) first, then the public Travelpayouts index (English only). */
  var dict = null, memo = {};
  function norm(s) { return String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ''); }
  function loadDict() {
    return dict || (dict = fetch('/data/places.json').then(function (r) { return r.json(); }).catch(function () { dict = null; return { places: [], countries: {}, cities: {} }; }));
  }
  function place(code, name, country) { return { code: code, name: name, country_name: country, label: name + ' (' + code + ')' + (country ? ', ' + country : '') }; }
  function places(term) {
    var n = norm(term);
    if (n.length < 2) return Promise.resolve([]);
    if (memo[n]) return memo[n];
    return (memo[n] = loadDict().then(function (d) {
      var local = d.places.filter(function (p) {
        return p[0].toLowerCase() === n || p[3].split(' ').some(function (w) { return w.indexOf(n) === 0 || (n.length >= 4 && n.indexOf(w) === 0); });
      }).map(function (p) { return place(p[0], p[1], p[2]); });
      var ctl = window.AbortController ? new AbortController() : null, t = setTimeout(function () { if (ctl) ctl.abort(); }, 4000);
      return fetch('https://autocomplete.travelpayouts.com/places2?locale=cs&types[]=airport&types[]=city&term=' + encodeURIComponent(term), ctl ? { signal: ctl.signal } : {})
        .then(function (r) { return r.ok ? r.json() : []; }).catch(function () { delete memo[n]; return []; })
        .then(function (list) {
          clearTimeout(t);
          var remote = (Array.isArray(list) ? list : []).filter(function (p) {
            return p.code && (norm((p.name || p.city_name || p.code) + ' ' + (p.main_airport_name || '')).indexOf(n) > -1 || p.code.toLowerCase() === n);
          }).map(function (p) {
            var c = p.code.toUpperCase(), prg = c === 'PRG' || p.city_code === 'PRG';
            var name = prg ? 'Praha' : (p.type === 'city' && d.cities[c]) || p.name || p.city_name || c;
            return place(c, name, prg ? 'Česká republika' : d.countries[p.country_name] || p.country_name || '');
          });
          var seen = {};
          return local.concat(remote).filter(function (p) { return seen[p.code] ? false : (seen[p.code] = true); }).slice(0, 8);
        });
    }));
  }

  /* cheapest known fare per destination: [code, city, country, price, depart, return], cheapest first */
  var fares = null;
  function loadFares() {
    return fares || (fares = fetch('/data/fares.json').then(function (r) { return r.json(); }).then(function (l) {
      var t = iso(new Date()); return l.filter(function (f) { return f[4] >= t; });
    }).catch(function () { fares = null; return []; }));
  }
  function kc(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0') + '\u00a0Kč'; }
  function range(a, b) {
    var d = +a.slice(8, 10) + '. ' , m = +a.slice(5, 7) + '. ', e = b ? +b.slice(8, 10) + '. ' + +b.slice(5, 7) + '.' : '';
    return !b ? (d + m).trim() : a.slice(0, 7) === b.slice(0, 7) ? d.trim() + '–' + e : (d + m).trim() + ' – ' + e;
  }
  function plus(s, n) { var d = new Date(s + 'T12:00:00'); d.setDate(d.getDate() + n); return iso(d); }

  /* ---------- search form ---------- */
  function initSearch(form) {
    var q = function (role) { return form.querySelector('[data-role="' + role + '"]'); };
    var from = q('from'), fromCode = q('from-code'), to = q('to'), toCode = q('to-code');
    var dep = q('dep'), ret = q('ret'), retField = q('ret-field'), pax = q('pax'), status = q('status');
    var cta = form.getAttribute('data-cta') || 'search';

    var today = iso(new Date()), touched = false, fareEl = q('fare'), chips = form.querySelectorAll('[data-quick]'), given = dep && dep.value;
    if (dep) {
      dep.min = today;
      if (!dep.value || dep.value < today) { var d1 = new Date(); d1.setDate(d1.getDate() + 21); dep.value = iso(d1); }
    }
    if (ret) {
      if (!ret.value || ret.value < dep.value) { var d2 = new Date(dep.value + 'T12:00:00'); d2.setDate(d2.getDate() + 7); ret.value = iso(d2); }
      ret.min = dep.value;
      dep.addEventListener('change', function () {
        ret.min = dep.value;
        if (ret.value < dep.value) { var d = new Date(dep.value + 'T12:00:00'); d.setDate(d.getDate() + 7); ret.value = iso(d); }
      });
    }

    if (given && given < today) showFare(null); /* the page is older than its cheapest date */
    function press(k) { chips.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-quick') === k ? 'true' : 'false'); }); }
    function setDates(a, b) { dep.value = a; ret.min = a; ret.value = b || plus(a, 7); }
    function showFare(f) {
      chips.forEach(function (b) { if (b.getAttribute('data-quick') === 'cheap') b.hidden = !f; });
      if (!fareEl) return;
      fareEl.hidden = !f;
      if (f) fareEl.innerHTML = 'Vyplněný je nejlevnější termín, který jsme našli: <b>' + range(f[4], f[5]) + ', zpáteční od ' + kc(f[3]) + '</b>. Cena se může změnit.';
    }
    /* destination chosen: offer its cheapest dates, but never overwrite dates the visitor picked */
    function useFare(code, force) {
      return loadFares().then(function (l) {
        var f = l.filter(function (x) { return x[0] === code; })[0];
        if ((fromCode.value || 'PRG') !== 'PRG') f = null;
        showFare(f && (force || !touched) ? f : null);
        if (f) chips[0].hidden = false;
        if (f && (force || !touched)) { setDates(f[4], f[5]); press('cheap'); } else if (!touched) press('');
      });
    }
    chips.forEach(function (b) {
      b.addEventListener('click', function () {
        var k = b.getAttribute('data-quick');
        track('date_quick', { choice: k, cta_location: cta });
        if (k === 'cheap') { useFare(toCode.value, true); return; }
        touched = true; showFareText(false); press(k);
        if (k === 'week') { setDates(dep.value, plus(dep.value, 7)); return; }
        var d = new Date(today + 'T12:00:00'); d.setDate(d.getDate() + 14 + (5 - d.getDay() + 7) % 7); setDates(iso(d), plus(iso(d), 2));
      });
    });
    function showFareText(on) { if (fareEl) fareEl.hidden = !on; }
    [dep, ret].forEach(function (i) { if (i) i.addEventListener('change', function () { touched = true; showFareText(false); press(''); }); });

    function oneway() { var c = form.querySelector('input[type=radio]:checked'); return !!c && c.value === 'oneway'; }
    form.querySelectorAll('input[type=radio]').forEach(function (r) {
      r.addEventListener('change', function () { if (retField) retField.classList.toggle('is-off', oneway()); if (oneway()) showFareText(false); });
    });

    var swap = q('swap');
    if (swap) swap.addEventListener('click', function () {
      var v = from.value; from.value = to.value; to.value = v;
      var c = fromCode.value; fromCode.value = toCode.value; toCode.value = c; showFare(null); press('');
    });

    function setStatus(msg, type) {
      if (!status) return;
      status.textContent = msg || '';
      status.hidden = !msg;
      status.setAttribute('data-type', type || 'info');
    }

    function auto(input, codeEl, box) {
      if (!input || !box) return;
      var items = [], active = -1;
      function close() { box.classList.remove('is-open'); box.innerHTML = ''; active = -1; input.setAttribute('aria-expanded', 'false'); }
      function pick(p) {
        input.value = p.name + ' (' + p.code + ')'; codeEl.value = p.code; close();
        input.closest('.zt4-field').classList.remove('is-error'); setStatus('');
        if (input === to) { useFare(p.code); if (p.price) track('destination_pick', { destination: p.code, cta_location: cta }); } else if (p.code !== 'PRG') { showFare(null); press(''); }
      }
      function render() {
        if (!items.length) { close(); return; }
        box.innerHTML = items.map(function (p, i) {
          return '<button type="button" role="option" id="' + box.id + '-' + i + '" data-i="' + i + '"><span>' + esc(p.name) +
            '<small>' + esc(p.country_name || '') + '</small></span><b>' + (p.price ? 'od ' + kc(p.price) : esc(p.code)) + '</b></button>';
        }).join('');
        if (items[0].price) box.insertAdjacentHTML('afterbegin', '<p>Nejlevnější zpáteční letenky z Prahy</p>');
        box.classList.add('is-open'); input.setAttribute('aria-expanded', 'true'); active = -1;
        box.querySelectorAll('button').forEach(function (b) {
          b.addEventListener('mousedown', function (e) { e.preventDefault(); pick(items[+b.getAttribute('data-i')]); });
        });
      }
      /* nothing typed yet: offer destinations with prices instead of an empty box */
      function popular() {
        if (input !== to || (fromCode.value || 'PRG') !== 'PRG') return false;
        loadFares().then(function (l) {
          if (input.value.trim() || document.activeElement !== input) return;
          items = l.map(function (f) { return { code: f[0], name: f[1], country_name: f[2], price: f[3] }; }); render();
        });
        return true;
      }
      var run = debounce(function () {
        var term = input.value.trim();
        if (term.length < 2) { if (term || !popular()) close(); return; }
        places(term).then(function (list) { items = Array.isArray(list) ? list : []; render(); });
      }, 200);
      input.addEventListener('input', function () { codeEl.value = ''; run(); });
      input.addEventListener('focus', function () { if (input === to && codeEl.value) input.select(); if (!input.value.trim()) popular(); });
      input.addEventListener('blur', function () { setTimeout(close, 150); });
      input.addEventListener('keydown', function (e) {
        var btns = box.querySelectorAll('button');
        if (e.key === 'Escape') { close(); return; }
        if (!btns.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, btns.length - 1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); }
        else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(items[active]); return; }
        else return;
        btns.forEach(function (b, i) { b.classList.toggle('is-active', i === active); });
        input.setAttribute('aria-activedescendant', btns[active].id);
      });
    }
    auto(from, fromCode, q('from-suggest'));
    auto(to, toCode, q('to-suggest'));

    function buildUrl(o, d) {
      var n = pax ? (parseInt(pax.value, 10) || 1) : 1;
      var route = o + ddmm(dep.value) + d + (oneway() ? '' : ddmm(ret.value)) + n;
      var base = (CFG.searchBase || 'https://www.aviasales.com').replace(/\/$/, '');
      return base + '/search/' + route + (CFG.marker ? '?marker=' + encodeURIComponent(CFG.marker + '_' + cta) : '');
    }
    function resolve(input, codeEl) {
      var c = (codeEl.value || '').toUpperCase();
      if (c.length === 3) return Promise.resolve(c);
      var m = /\(([A-Z]{3})\)\s*$/.exec(input.value || '');
      if (m) return Promise.resolve(m[1]);
      var term = (input.value || '').trim();
      if (term.length < 2) return Promise.resolve('');
      return places(term).then(function (l) { return l && l[0] ? String(l[0].code || '').toUpperCase() : ''; });
    }
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      Promise.all([resolve(from, fromCode), resolve(to, toCode)]).then(function (codes) {
        var o = codes[0] || CFG.origin || 'PRG', d = codes[1];
        if (!d) {
          var f = to.closest('.zt4-field'); f.classList.add('is-error');
          setStatus('Vyberte, kam chcete letět — stačí začít psát město.', 'error');
          to.focus(); return;
        }
        if (o === d) { setStatus('Odkud a kam musí být jiná místa.', 'error'); return; }
        setStatus('Hledám nejlepší spojení…', 'info');
        var url = buildUrl(o, d);
        track('flight_search_submit', { origin: o, destination: d, oneway: oneway(), cta_location: cta }, function () { window.location.assign(url); });
      });
    });
  }

  /* ---------- header menu ---------- */
  function initMenu() {
    var b = document.querySelector('.zt4-burger'), nav = document.getElementById('zt4-nav');
    if (!b || !nav) return;
    b.addEventListener('click', function () {
      var open = nav.classList.toggle('is-open');
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      b.setAttribute('aria-label', open ? 'Zavřít menu' : 'Otevřít menu');
    });
  }

  /* ---------- sticky mobile CTA: shows once the first form scrolls away ---------- */
  function initSticky() {
    var bar = document.querySelector('.zt4-sticky:not(.zt4-sticky--deal)'), form = document.querySelector('.zt4-search');
    if (!bar || !form || !('IntersectionObserver' in window)) return;
    bar.hidden = false;
    new IntersectionObserver(function (es) { bar.classList.toggle('is-on', !es[0].isIntersecting && es[0].boundingClientRect.top < 0); }).observe(form);
    bar.querySelector('a').addEventListener('click', function (e) {
      e.preventDefault();
      form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      var to = form.querySelector('[data-role="to"]');
      setTimeout(function () { if (to) to.focus({ preventScroll: true }); }, 450);
      track('cta_click', { cta_location: 'sticky_mobile' });
    });
  }

  /* ---------- deal articles: price bar between the box under the headline and the search form at the end ---------- */
  function initBuyBar() {
    var bar = document.querySelector('[data-role="buy-bar"]'), box = document.querySelector('[data-role="buy"]'), end = document.querySelector('.zt4-post__cta');
    if (!bar || !box || !('IntersectionObserver' in window)) return;
    var past = false, atEnd = false;
    function draw() { bar.classList.toggle('is-on', past && !atEnd); }
    new IntersectionObserver(function (es) { past = !es[0].isIntersecting && es[0].boundingClientRect.top < 0; draw(); }).observe(box);
    if (end) new IntersectionObserver(function (es) { atEnd = es[0].isIntersecting || es[0].boundingClientRect.top < 0; draw(); }).observe(end);
  }

  /* ---------- hub filter (#mesto, #more, #levne, #daleko) ---------- */
  function initFilter() {
    var bar = document.querySelector('.zt4-filter'), grid = document.querySelector('[data-role="dest-grid"]');
    if (!bar || !grid) return;
    var map = { mesto: 'city', more: 'sea', daleko: 'far' }, empty = document.querySelector('[data-role="dest-empty"]');
    function apply(key, push) {
      var shown = 0;
      grid.querySelectorAll('.zt4-dcard').forEach(function (c) {
        var ok = key === 'vse' || !key ||
          (key === 'levne' ? (+c.getAttribute('data-price') > 0 && +c.getAttribute('data-price') <= 1500) : (' ' + c.getAttribute('data-moods') + ' ').indexOf(' ' + map[key] + ' ') > -1);
        c.hidden = !ok; if (ok) shown++;
      });
      if (empty) empty.hidden = shown > 0;
      bar.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-filter') === (key || 'vse') ? 'true' : 'false'); });
      if (push) history.replaceState(null, '', key && key !== 'vse' ? '#' + key : location.pathname + location.search);
    }
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      apply(b.getAttribute('data-filter'), true);
      track('hub_filter', { filter: b.getAttribute('data-filter') });
    });
    var h = location.hash.replace('#', '');
    if (map[h] || h === 'levne') { apply(h, false); document.getElementById('destinace').scrollIntoView(); }
  }

  /* ---------- outbound / CTA click tracking ---------- */
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-zaletet-event]');
    if (!a) { /* affiliate links inside article text */
      var s = e.target.closest('.zt4-post__content a');
      if (s && (s.classList.contains('zfi-cta-button') || /sponsored/.test(s.rel))) track(s.host === location.host ? 'cta_click' : 'deal_click', { cta_location: 'post_content', link_url: s.href });
      return;
    }
    track(a.getAttribute('data-zaletet-event'), { cta_location: a.getAttribute('data-cta-location') || '', route: a.getAttribute('data-route') || '', link_url: a.href || '' });
  });

  function boot() {
    document.querySelectorAll('form.zt4-search').forEach(initSearch);
    initMenu(); initSticky(); initBuyBar(); initFilter();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
