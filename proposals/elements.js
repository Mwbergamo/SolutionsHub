/*
 * proposals/elements.js -- brings Marketing's Design Studio elements into a
 * proposal (added 2026-12-30, per Michael): approved wording, service
 * descriptions, library pictures, brand graphics, QR codes, and whole pages
 * designed in Design Studio.
 *
 * Wording, services, pictures and designs are read live from the same
 * library Design Studio uses (marketing/api/studio.php). What a rep inserts
 * is copied into the proposal as a "block" (content.blocks), so it can be
 * reworded for this customer without touching the shared library:
 *   { id, after: <section it follows>, kind, title, body, bullets, icon, image_id, size, name, url }
 * proposal-render.js draws blocks; export.js handles them for Word.
 *
 * app.js calls ProposalElements.init(ctx) once with the pieces it shares.
 */
(function () {
  'use strict';
  var S = window.STUDIO_BRAND;
  var STUDIO = '/marketing/api/studio.php?action=';
  var cx = null, lib = null, assets = null, place = 'solution_overview';
  var TABS = [['wording', 'Wording'], ['product', 'Services'], ['picture', 'Pictures'], ['graphic', 'Brand graphics and QR'], ['page', 'Design Studio pages']];
  var SECTIONS = [['cover', 'Right after the cover'], ['executive_summary', 'Executive summary'], ['situation', 'Current situation'], ['solution_overview', 'Solution overview'], ['outcomes', 'Business outcomes'], ['program', 'Program explanation'],
    ['products', 'Product detail'], ['investment', 'Investment'], ['timeline', 'Timeline'], ['why_codeblue', 'Why CodeBlue'], ['assumptions', 'Assumptions'], ['next_steps', 'Next steps'], ['acceptance', 'Acceptance']];

  function esc(s) { return cx.esc(s); }
  function read(action) { return cx.api(STUDIO + action).then(function (r) { if (!r.data.ok) throw new Error(r.data.error); return r.data; }); }
  function blocks() { var c = cx.state.p.content; if (!c.blocks) c.blocks = []; return c.blocks; }

  // ---- left panel card ------------------------------------------------------
  function card() {
    var ready = !!cx.state.p.content, on = cx.state.p.prefs.sections;
    var opts = SECTIONS.filter(function (s) { return s[0] === 'cover' || on[s[0]]; });
    if (!opts.some(function (s) { return s[0] === place; })) place = opts[Math.min(1, opts.length - 1)][0];
    return '<section class="pc-card"><div class="pc-card-h"><span class="pc-step">4</span><h2>Marketing elements</h2></div>' +
      '<p class="pc-hint">' + (ready ? 'Add approved pieces from Design Studio, then reword them on the page for this customer. They stay in place if Clyde rewrites the proposal.' : 'Once the proposal is written, you can add approved wording, services, pictures and designed pages from Marketing here.') + '</p>' +
      (ready ? '<label class="pc-field"><span>Place after</span><select class="pc-input" id="pc-el-place">' + opts.map(function (s) { return '<option value="' + s[0] + '"' + (s[0] === place ? ' selected' : '') + '>' + s[1] + '</option>'; }).join('') + '</select></label>' +
        '<div class="pc-el-btns">' + TABS.map(function (t) { return '<button type="button" class="pc-btn" data-el-tab="' + t[0] + '">' + t[1] + '</button>'; }).join('') + '</div>' : '') + '</section>';
  }
  function bind(el) {
    var sel = el.querySelector('#pc-el-place');
    if (sel) sel.addEventListener('change', function () { place = sel.value; });
    Array.prototype.forEach.call(el.querySelectorAll('[data-el-tab]'), function (b) { b.addEventListener('click', function () { open(b.getAttribute('data-el-tab')); }); });
  }

  // ---- inserting --------------------------------------------------------------
  function insert(b) {
    var list = blocks();
    if (list.length >= 40) { cx.toast('A proposal can hold up to 40 marketing elements.', 'warn'); return; }
    b.id = 'b' + Date.now().toString(36) + Math.floor(Math.random() * 1e4).toString(36);
    b.after = place;
    var at = list.length;                         // after the last one already in that spot
    list.forEach(function (x, i) { if (x.after === place) at = i + 1; });
    list.splice(at, 0, b);
    changed(b.id);
  }
  function changed(id) {
    cx.queueSave({ content: cx.state.p.content });
    cx.renderPreview();
    var n = id && document.querySelector('[data-block="' + id + '"]');
    if (n) n.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }
  var ICON_WORDS = [[/backup|recovery|failover/i, 'backup'], [/firewall|security camera/i, null], [/secur|protect|threat|cyber/i, 'shield'], [/peoplefirst|team|training/i, 'people'], [/phone|voice|sip|call/i, 'phone'], [/cloud|365|azure/i, 'cloud'], [/network|internet/i, 'network'], [/server|hosting|closet/i, 'server']];
  var ICON_AREA = { it: 'laptop', dc: 'cloud', security: 'camera', cabling: 'cable', voip: 'phone', general: 'star' };
  function iconFor(it) {
    if (/firewall/i.test(it.title)) return 'shield';
    if (/camera/i.test(it.title)) return 'camera';
    if (/access control/i.test(it.title)) return 'door';
    for (var i = 0; i < ICON_WORDS.length; i++) if (ICON_WORDS[i][1] && ICON_WORDS[i][0].test(it.title)) return ICON_WORDS[i][1];
    return ICON_AREA[it.pillar] || 'star';
  }

  // ---- pictures: the proposal keeps its own copy -------------------------------
  function assetUrl(src) { var m = /^asset:(\d+)$/.exec(src); return m ? STUDIO + 'asset&id=' + m[1] : src; }
  function thumbUrl(src) { return assetUrl(src) + (/^asset:/.test(src) ? '&thumb=1' : ''); }
  function toBlob(canvas, type) { return new Promise(function (res, rej) { canvas.toBlob(function (b) { if (b) res(b); else rej(new Error('That picture could not be prepared.')); }, type, .9); }); }
  function shrink(url, max) {
    return new Promise(function (res, rej) { var im = new Image(); im.onload = function () { res(im); }; im.onerror = function () { rej(new Error('That picture could not be loaded.')); }; im.src = url; }).then(function (im) {
      var k = Math.min(1, max / Math.max(im.naturalWidth, im.naturalHeight)), c = document.createElement('canvas');
      c.width = Math.max(1, Math.round(im.naturalWidth * k)); c.height = Math.max(1, Math.round(im.naturalHeight * k));
      var x = c.getContext('2d'); x.imageSmoothingQuality = 'high'; x.drawImage(im, 0, 0, c.width, c.height);
      var d = x.getImageData(0, 0, c.width, c.height).data, alpha = false;
      for (var i = 3; i < d.length; i += 40) if (d[i] < 250) { alpha = true; break; }
      return toBlob(c, alpha ? 'image/png' : 'image/jpeg');
    });
  }
  function store(blob, key, caption, use) {
    var fd = new FormData();
    fd.append('proposal_id', cx.state.p.id); fd.append('key', key); fd.append('caption', caption || ''); fd.append('use', use);
    fd.append('file', blob, 'picture' + (blob.type === 'image/png' ? '.png' : '.jpg'));
    return cx.api('api/elements.php?action=image', { method: 'POST', body: fd }).then(function (r) {
      if (!r.data.ok) throw new Error(r.data.error);
      cx.state.images = r.data.images; cx.renderImages();
      return r.data.image_id;
    });
  }
  function storeAsset(it, use) { return shrink(assetUrl(it.src), 1600).then(function (b) { return store(b, it.src, it.name, use); }); }
  function loadAssets() { return assets ? Promise.resolve(assets) : read('assets').then(function (d) { assets = d.assets.concat(S.logos, S.builtin); return assets; }); }
  function pictureGrid(list) {
    return '<div class="pc-pick-grid">' + list.map(function (a, i) { return '<button type="button" class="pc-pick' + (a.dark ? ' pc-pick--dark' : '') + '" data-asset="' + i + '"><img loading="lazy" src="' + esc(thumbUrl(a.src)) + '" alt=""><span>' + esc(a.name) + '</span></button>'; }).join('') + '</div>';
  }

  // ---- Design Studio pages: drawn here, once, by Design Studio's own renderer ----
  var drawing = null;
  function script(src) { return new Promise(function (res, rej) { var s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = function () { rej(new Error('Design Studio could not be loaded. Try again.')); }; document.head.appendChild(s); }); }
  function renderer() {
    if (!drawing) drawing = script('/marketing/studio/vendor/fabric.min.js?v=7').then(function () { return script('/marketing/studio/render.js?v=2'); }).then(function () { return window.STUDIO_RENDER; }, function (e) { drawing = null; throw e; });
    return drawing;
  }
  function insertDesign(d, pages, note) {
    return Promise.all([renderer(), read('get&id=' + d.id)]).then(function (r) {
      var R = r[0], doc = r[1].design.doc, ver = r[1].design.version;
      return pages.filter(function (p) { return p < doc.pages.length; }).reduce(function (chain, p, n) {
        return chain.then(function () {
          note('Adding page ' + (n + 1) + ' of ' + pages.length + '…');
          return R.pageCanvas(doc, p, 2300 / Math.max(doc.w, doc.h));
        }).then(function (c) { return toBlob(c, 'image/jpeg'); })
          .then(function (b) { return store(b, 'design:' + d.id + ':v' + ver + ':p' + p, d.title + (doc.pages.length > 1 ? ', page ' + (p + 1) : ''), 'element'); })
          .then(function (id) { insert({ kind: 'page', title: d.title, image_id: id }); });
      }, Promise.resolve());
    });
  }

  // ---- the picker ---------------------------------------------------------------
  function open(tab) {
    var m = cx.modal('<div class="pc-el-head"><h3>Marketing elements</h3><input type="search" class="pc-input pc-input--sm" id="el-q" placeholder="Search" aria-label="Search"></div><div class="pc-seg pc-el-tabs" role="group" aria-label="Kind of element"></div><div id="el-body" class="pc-el-body"></div><div class="pc-modal-actions"><span class="pc-muted" id="el-note" role="status"></span><button type="button" class="pc-btn" data-close>Done</button></div>');
    m.querySelector('.pc-modal').classList.add('pc-modal--wide');
    var body = m.querySelector('#el-body'), q = m.querySelector('#el-q'), tabs = m.querySelector('.pc-el-tabs'), note = function (t) { m.querySelector('#el-note').textContent = t || ''; }, designs = null, shown = [], busy = false;
    var added = function (what) { note(what + ' added. Add another, or click Done.'); };
    var fail = function (e) { note(''); cx.toast(e.message, 'error'); };
    function match(t) { return !q.value.trim() || t.toLowerCase().indexOf(q.value.trim().toLowerCase()) >= 0; }

    function draw() {
      tabs.innerHTML = TABS.map(function (t) { return '<button type="button" data-tab="' + t[0] + '" class="' + (t[0] === tab ? 'on' : '') + '">' + t[1] + '</button>'; }).join('');
      q.hidden = tab === 'graphic';
      var now = tab, wait = function (p, fn) { body.innerHTML = '<div class="pc-empty">Loading…</div>'; p.then(function () { if (now === tab) fn(); }, function (e) { body.innerHTML = '<div class="pc-banner pc-banner--error">' + esc(e.message) + '</div>'; }); };
      if (tab === 'wording' || tab === 'product') {
        if (!lib) return wait(read('library').then(function (d) { lib = d; }), draw);
        var h = '';
        lib.pillars.forEach(function (pl) {
          var items = lib.items.filter(function (i) { return i.type === tab && i.pillar === pl.id && match([i.title, i.short, i.body].concat(i.bullets).join(' ')); });
          if (items.length) h += '<div class="pc-sub-h">' + esc(pl.name) + '</div>' + items.map(function (i) { return '<button type="button" class="pc-el-item" data-lib="' + i.id + '"><b>' + esc(i.title) + '</b><span>' + esc(i.body || i.short || i.bullets.join(', ')) + '</span></button>'; }).join('');
        });
        body.innerHTML = h || '<div class="pc-empty">Nothing matches that search.</div>';
      } else if (tab === 'picture') {
        if (!assets) return wait(loadAssets(), draw);
        shown = assets.filter(function (a) { return match(a.name); });
        body.innerHTML = shown.length ? pictureGrid(shown) : '<div class="pc-empty">Nothing matches that search.</div>';
      } else if (tab === 'graphic') {
        body.innerHTML = '<button type="button" class="pc-el-item" data-g="badge">' + S.svg({ shape: 'graphic', name: 'badge', w: 220, h: 38 }) + '<b>Section badge</b><span>A heading you can type in.</span></button>' +
          '<button type="button" class="pc-el-item" data-g="bands-footer">' + S.svg({ shape: 'graphic', name: 'bands-footer', w: 400, h: 24 }) + '<b>Band divider</b></button>' +
          '<button type="button" class="pc-el-item" data-g="rule">' + S.svg({ shape: 'graphic', name: 'rule', w: 400, h: 5 }) + '<b>Three-color line</b></button>' +
          '<div class="pc-sub-h">QR code</div><div class="pc-add-row"><input class="pc-input" id="el-url" placeholder="codebluetechnology.com" aria-label="Link for the QR code"><button type="button" class="pc-btn" data-qr>Add QR code</button></div>';
      } else {
        if (!designs) return wait(read('list').then(function (d) { designs = d.designs; }), draw);
        shown = designs.filter(function (d) { return match(d.title + ' ' + d.created_by_name); });
        body.innerHTML = '<p class="pc-muted">Each page you add takes a full page of the proposal. It’s a snapshot: if the design changes later, add it again.</p>' + (shown.length ? '<div class="pc-pick-grid">' + shown.map(function (d, i) {
          return '<div class="pc-pick"><img loading="lazy" src="' + esc(d.thumb) + '" alt=""><span>' + esc(d.title) + '</span>' + (d.page_count > 1 ? '<select class="pc-input pc-input--sm" aria-label="Pages of ' + esc(d.title) + '"><option value="all">All ' + d.page_count + ' pages</option>' + Array.apply(null, Array(d.page_count)).map(function (_, p) { return '<option value="' + p + '">Page ' + (p + 1) + '</option>'; }).join('') + '</select>' : '') + '<button type="button" class="pc-btn pc-btn--sm" data-design="' + i + '">Add</button></div>';
        }).join('') + '</div>' : '<div class="pc-empty">' + (q.value ? 'Nothing matches that search.' : 'No designs yet. <a href="/marketing/studio/" target="_blank">Make one in Design Studio</a>, then come back.') + '</div>');
      }
    }
    tabs.addEventListener('click', function (e) { var b = e.target.closest('[data-tab]'); if (b) { tab = b.getAttribute('data-tab'); q.value = ''; note(''); draw(); } });
    q.addEventListener('input', draw);
    body.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || busy) return; var d = b.dataset, it;
      if (d.lib) {
        it = lib.items.filter(function (i) { return i.id === +d.lib; })[0];
        if (it.type === 'product') insert({ kind: 'service', title: it.title, body: it.body || it.short, bullets: it.bullets.slice(), icon: iconFor(it) });
        else insert({ kind: 'text', title: '', body: it.body || it.short, bullets: it.bullets.slice() });   // the library name is a label, not a heading
        added(it.title);
      } else if (d.asset) {
        it = shown[+d.asset]; busy = true; note('Adding…');
        storeAsset(it, 'element').then(function (id) { insert({ kind: 'picture', title: '', image_id: id, size: it.w / it.h > 2 ? 'l' : it.h > it.w * 1.3 ? 's' : 'm' }); added(it.name); }).catch(fail).then(function () { busy = false; });
      } else if (d.g) {
        insert(d.g === 'badge' ? { kind: 'badge', title: 'Your heading' } : { kind: 'graphic', name: d.g, title: '' }); added('Brand graphic');
      } else if ('qr' in d) {
        var u = body.querySelector('#el-url').value.trim() || 'codebluetechnology.com';
        if (!/^(https?:\/\/|mailto:|tel:)/i.test(u)) u = 'https://' + u;
        if (!/^(https?:\/\/[^\s]+\.[^\s]+|mailto:\S+@\S+|tel:\S+)$/i.test(u)) { cx.toast('That doesn’t look like a web address.', 'warn'); return; }
        insert({ kind: 'qr', title: 'Scan to learn more', body: '', url: u }); added('QR code');
      } else if (d.design) {
        it = shown[+d.design]; var sel = b.parentNode.querySelector('select'), pages = sel && sel.value !== 'all' ? [+sel.value] : Array.apply(null, Array(it.page_count)).map(function (_, i) { return i; });
        busy = true; note('Preparing…');
        insertDesign(it, pages, note).then(function () { added(it.title); }).catch(fail).then(function () { busy = false; });
      }
    });
    draw();
  }

  // ---- tools on an element in the document -----------------------------------------
  function order() { var on = cx.state.p.prefs.sections; return SECTIONS.map(function (s) { return s[0]; }).filter(function (id) { return id === 'cover' || on[id]; }); }
  /** Section order as this proposal type prints it. */
  function printed() { var on = order(); return ['cover'].concat(cx.brand().order.filter(function (id) { return on.indexOf(id) >= 0; })); }
  function act(name, i) {
    var list = blocks(), b = list[i]; if (!b) return;
    if (name === 'block-remove') { list.splice(i, 1); changed(); cx.toast('Removed. Add it again from Marketing elements.'); return; }
    if (name === 'block-size') { b.size = { s: 'm', m: 'l', l: 's' }[b.size || 'm']; changed(b.id); return; }
    var dir = name === 'block-up' ? -1 : 1, j = i + dir;
    while (list[j] && list[j].after !== b.after) j += dir;
    if (list[j]) { list[i] = list[j]; list[j] = b; }                       // swap with its neighbor in the same spot
    else {
      var spots = printed(), k = spots.indexOf(b.after) + dir;             // or step over the section
      if (k < 0 || k >= spots.length) return;
      b.after = spots[k]; list.splice(i, 1);
      if (dir > 0) list.unshift(b); else list.push(b);
    }
    changed(b.id);
  }

  /** "From Marketing" part of the product picture picker. */
  function productPictures(el, done) {
    loadAssets().then(function (all) {
      var list = all.filter(function (a) { return a.category === 'product' || a.category === 'photo'; });
      el.innerHTML = '<div class="pc-sub-h">From Marketing</div>' + pictureGrid(list);
      el.addEventListener('click', function (e) {
        var b = e.target.closest('[data-asset]'); if (!b) return; b.disabled = true;
        storeAsset(list[+b.dataset.asset], 'product').then(done, function (x) { b.disabled = false; cx.toast(x.message, 'error'); });
      });
    }, function () { el.innerHTML = ''; });
  }

  window.ProposalElements = { init: function (c) { cx = c; }, card: card, bind: bind, act: act, productPictures: productPictures };
})();
