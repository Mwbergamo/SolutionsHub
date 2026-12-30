/* marketing/studio/gallery.js -- Design Studio's front page: start from a template or a custom size, and find saved designs. */
(function () {
  'use strict';
  var B = window.STUDIO_BRAND, R = window.STUDIO_RENDER, T = window.STUDIO_TEMPLATES, U = window.STUDIO_UI, esc = U.esc;
  var app = document.getElementById('app'), S = { designs: [], user: null, group: 'All', who: 'mine', q: '', trash: null }, thumbs = {}, busy = false;
  var GROUPS = ['All', 'Flysheets and brochures', 'Presentations', 'Cards and signs', 'Social and ads'];

  function groupOf(fmt) { var f = B.format(fmt); return f ? f.group : ''; }
  function fmtName(fmt) { var f = B.format(fmt); return f ? f.name : 'Custom size'; }

  function render() {
    var team = S.designs.filter(function (d) { return d.kind === 'template'; });
    var show = function (fmt) { return S.group === 'All' || groupOf(fmt) === S.group; };
    var html = '<section class="g-section"><div class="g-row"><h2>Start a design</h2>' + GROUPS.map(function (g) { return '<button class="pill" data-group="' + g + '" aria-pressed="' + (g === S.group) + '">' + g + '</button>'; }).join('') + '</div><div class="g-grid">' +
      '<div class="card card-custom"><button class="card-open" data-custom><span class="card-pic"><svg width="54" height="54" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8V4h4M16 4h4v4M20 16v4h-4M8 20H4v-4M12 9v6M9 12h6"/></svg></span><span class="card-text"><b>Blank or custom size</b><small>Any standard size, or type your own</small></span></button></div>' +
      T.list.filter(function (t) { return show(t.format); }).map(function (t) {
        return '<div class="card"><button class="card-open" data-tpl="' + t.id + '"><span class="card-pic"><img alt="" data-thumb="' + t.id + '"' + (thumbs[t.id] ? ' src="' + thumbs[t.id] + '"' : '') + '></span><span class="card-text"><b>' + esc(t.name) + '</b><small>' + esc(U.sizeText(B.format(t.format))) + '</small></span></button></div>';
      }).join('') + '</div></section>';
    if (team.length) {
      html += '<section class="g-section"><div class="g-row"><h2>Team templates</h2></div><div class="g-grid">' + (team.filter(function (d) { return show(d.format); }).map(function (d) { return card(d, true); }).join('') || '<p class="muted">None in this category.</p>') + '</div></section>';
    }
    html += '<section class="g-section"><div class="g-row"><h2>' + (S.trash ? 'Removed designs' : 'Saved designs') + '</h2>' + (S.trash ? '<button class="btn" data-trash-close>Back to saved designs</button>' :
      '<button class="pill" data-who="mine" aria-pressed="' + (S.who === 'mine') + '">Mine</button><button class="pill" data-who="all" aria-pressed="' + (S.who === 'all') + '">Everyone’s</button><input class="input" style="width:220px" id="q" type="search" placeholder="Search designs" aria-label="Search designs" value="' + esc(S.q) + '"><button class="btn quiet" data-trash>Removed designs</button>') +
      '</div><div class="g-grid" id="saved"></div></section>';
    app.innerHTML = html;
    renderSaved(); fillThumbs();
  }
  function renderSaved() {
    var el = document.getElementById('saved'), list;
    if (S.trash) list = S.trash;
    else list = S.designs.filter(function (d) { return d.kind === 'design' && (S.who === 'all' || d.created_by_email === S.user.email) && (!S.q || (d.title + ' ' + d.created_by_name).toLowerCase().indexOf(S.q.toLowerCase()) >= 0); });
    el.innerHTML = list.map(function (d) { return S.trash ? trashCard(d) : card(d); }).join('');
    if (!list.length) el.innerHTML = '<p class="muted">' + (S.trash ? 'Nothing has been removed.' : S.q ? 'No designs match that search.' : S.who === 'mine' ? 'You haven’t saved a design yet. Pick a template above to start.' : 'No designs yet.') + '</p>';
  }
  function pic(d) { return '<span class="card-pic">' + (d.thumb ? '<img alt="" src="' + esc(d.thumb) + '">' : '') + '</span>'; }
  function meta(d) { return esc(fmtName(d.format)) + (d.page_count > 1 ? ', ' + d.page_count + ' pages' : '') + '<br>' + esc(d.updated_by_name) + ', ' + U.when(d.updated_at); }
  function card(d, tpl) {
    return '<div class="card"><button class="card-open" ' + (tpl ? 'data-team="' : 'data-open="') + d.id + '">' + pic(d) + '<span class="card-text"><b>' + esc(d.title) + '</b><small>' + meta(d) + '</small></span></button><div class="card-acts">' +
      (tpl ? '<button class="btn quiet small" data-open="' + d.id + '">Edit template</button>' : '<button class="btn quiet small" data-dup="' + d.id + '">Duplicate</button>') + '<button class="btn quiet small danger" data-del="' + d.id + '">Remove</button></div></div>';
  }
  function trashCard(d) { return '<div class="card"><div class="card-open" style="cursor:default">' + pic(d) + '<span class="card-text"><b>' + esc(d.title) + '</b><small>' + meta(d) + '</small></span></div><div class="card-acts"><button class="btn small" data-restore="' + d.id + '">Restore</button></div></div>'; }

  // Template pictures are drawn from the templates themselves, one at a time, so they are never out of date.
  function fillThumbs() {
    if (fillThumbs.on) return; fillThumbs.on = true;
    (function next() {
      var im = Array.prototype.find.call(document.querySelectorAll('img[data-thumb]'), function (i) { return !i.src; });
      if (!im) { fillThumbs.on = false; return; }
      var id = im.dataset.thumb, t = T.list.filter(function (x) { return x.id === id; })[0];
      R.thumb(t.build()).then(function (u) { thumbs[id] = u; document.querySelectorAll('img[data-thumb="' + id + '"]').forEach(function (i) { i.src = u; }); }, function () { im.removeAttribute('data-thumb'); }).then(function () { setTimeout(next, 0); });
    })();
  }

  function fail(e) { busy = false; U.toast(e.message); }
  function start(doc, title) {
    if (busy) return; busy = true;
    R.loadFonts().then(function () {
      doc.pages.forEach(function (p) { p.els.forEach(R.measure); });
      return R.thumb(doc);
    }).then(function (th) { return U.post('create', { title: title, doc: doc, thumb: th }); }).then(function (r) { location.href = 'edit.html?id=' + r.design.id; }).catch(fail);
  }
  function custom() {
    var m = U.modal('<h2>Choose a size</h2><label class="field"><span>Standard sizes</span><select class="input" id="std"><option value="">Custom size</option>' + GROUPS.slice(1).map(function (g) { return '<optgroup label="' + g + '">' + B.formats.filter(function (f) { return f.group === g; }).map(function (f) { return '<option value="' + f.id + '">' + esc(f.name) + ' (' + U.sizeText(f) + ')</option>'; }).join('') + '</optgroup>'; }).join('') + '</select></label><div id="szBox">' + U.sizeFields({ w: 612, h: 792, unit: 'in', bleed: 9 }) + '</div><div class="modal-acts"><button class="btn" data-close>Cancel</button><button class="btn primary" id="go">Create blank design</button></div>');
    var read = U.wireSize(m.el, 'in'), std = m.el.querySelector('#std');
    std.onchange = function () { m.el.querySelector('#szBox').hidden = !!std.value; };
    m.el.querySelector('#go').onclick = function () { var f = std.value ? B.format(std.value) : read(); if (f) start(T.blank(f), std.value ? f.name : 'Untitled design'); };
  }

  app.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return; var d = b.dataset;
    if (d.group) { S.group = d.group; render(); }
    else if (d.who) { S.who = d.who; app.querySelectorAll('[data-who]').forEach(function (x) { x.setAttribute('aria-pressed', x.dataset.who === S.who); }); renderSaved(); }
    else if ('custom' in d) custom();
    else if (d.tpl) { var t = T.list.filter(function (x) { return x.id === d.tpl; })[0]; start(t.build(), t.name.replace(/ \(.*\)$/, '')); }
    else if (d.open) location.href = 'edit.html?id=' + d.open;
    else if (d.team || d.dup) { if (busy) return; busy = true; U.post('duplicate', { id: +(d.team || d.dup) }).then(function (r) { location.href = 'edit.html?id=' + r.design.id; }).catch(fail); }
    else if (d.del) { if (confirm('Remove this design? You can restore it from Removed designs.')) U.post('remove', { id: +d.del }).then(load).catch(fail); }
    else if (d.restore) U.post('restore', { id: +d.restore }).then(function () { S.trash = null; return load(); }).catch(fail);
    else if ('trash' in d) U.get('trash').then(function (r) { S.trash = r.designs; render(); }).catch(fail);
    else if ('trashClose' in d) { S.trash = null; render(); }
  });
  app.addEventListener('input', function (e) { if (e.target.id === 'q') { S.q = e.target.value.trim(); renderSaved(); } });

  function load() { return U.get('list').then(function (r) { S.designs = r.designs; S.user = r.user; render(); }); }
  window.addEventListener('pageshow', function (e) { if (e.persisted) { busy = false; load(); } });
  load().catch(function (e) { app.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; });
})();
