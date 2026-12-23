/* Deals page: ?zfi_destination= / ?zfi_max_price= / ?zfi_page= over /data/clanky.json (same behaviour as the WP shortcode). */
(function () {
  'use strict';
  var q = new URLSearchParams(location.search), dest = (q.get('zfi_destination') || '').trim(), max = parseInt(q.get('zfi_max_price'), 10) || 0, page = Math.max(1, parseInt(q.get('zfi_page'), 10) || 1);
  var form = document.querySelector('.zfi-filters'), grid = document.querySelector('.zfi-card-grid'), nav = document.querySelector('.zfi-pagination');
  if (!form || !grid) return;
  form.elements.zfi_destination.value = dest; form.elements.zfi_max_price.value = max || '';
  if (!dest && !max && page === 1) return;
  function norm(s) { return String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function url(n) { var p = new URLSearchParams(); if (dest) p.set('zfi_destination', dest); if (max) p.set('zfi_max_price', max); if (n > 1) p.set('zfi_page', n); var s = p.toString(); return location.pathname.replace(/strana\/\d+\/$/, '') + (s ? '?' + s : ''); }
  fetch('/data/clanky.json').then(function (r) { return r.json(); }).then(function (all) {
    var rows = all.filter(function (p) { return p.d && (!dest || norm(p.d.x).indexOf(norm(dest)) > -1) && (!max || p.d.c <= max); });
    var total = Math.ceil(rows.length / 12), list = rows.slice((page - 1) * 12, page * 12);
    grid.innerHTML = list.length ? list.map(function (p) {
      var u = '/' + p.s + '/', price = String(p.d.c).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
      var bg = p.i ? ' style="background-image:linear-gradient(180deg,rgba(7,18,44,.12) 0%,rgba(7,18,44,.56) 100%),url(' + esc(p.i) + ');"' : '';
      return '<article class="zfi-card"><a class="zfi-card-image' + (p.i ? ' zfi-has-photo' : '') + '" href="' + u + '" aria-label="' + esc(p.t) + '"' + bg + '><span class="zfi-card-route"><span>' + esc(p.d.o) + '</span><strong>' + esc(p.d.l) + '</strong></span><span class="zfi-card-price">' + price + ' Kč</span></a>' +
        '<div class="zfi-card-body"><h2><a href="' + u + '">' + esc(p.t) + '</a></h2><div class="zfi-card-meta"><span>' + esc(p.d.o) + '</span><span>' + esc(p.d.t) + '</span></div><p>' + esc(p.e) + '</p><a class="zfi-card-link" href="' + u + '">Zobrazit detail</a></div></article>';
    }).join('') : '<p class="zfi-empty">Zatím tu nejsou žádné aktuální akční letenky. Zkuste to prosím později.</p>';
    if (!nav) return;
    if (total < 2) { nav.remove(); return; }
    var out = '', dots = false;
    if (page > 1) out += '<li><a class="prev page-numbers" href="' + esc(url(page - 1)) + '">Předchozí</a></li>';
    for (var n = 1; n <= total; n++) {
      if (n === 1 || n === total || Math.abs(n - page) <= 2) { out += '<li>' + (n === page ? '<span aria-current="page" class="page-numbers current">' + n + '</span>' : '<a class="page-numbers" href="' + esc(url(n)) + '">' + n + '</a>') + '</li>'; dots = true; }
      else if (dots) { out += '<li><span class="page-numbers dots">…</span></li>'; dots = false; }
    }
    if (page < total) out += '<li><a class="next page-numbers" href="' + esc(url(page + 1)) + '">Další</a></li>';
    nav.innerHTML = '<ul class="page-numbers">' + out + '</ul>';
  }).catch(function () {});
})();
