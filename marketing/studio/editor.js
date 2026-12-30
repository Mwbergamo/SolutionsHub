/*
 * marketing/studio/editor.js -- the Design Studio editor (added 2026-12-30).
 *
 * The plain design object (`doc`) is the source of truth; Fabric only draws
 * the page being edited. Every change goes: canvas -> commit() reads the
 * page back into doc -> undo history -> autosave. See render.js for the
 * element format and brand.js for what may be used.
 */
(function () {
  'use strict';
  var B = window.STUDIO_BRAND, C = B.C, R = window.STUDIO_RENDER, T = window.STUDIO_TEMPLATES, U = window.STUDIO_UI, F = window.fabric, esc = U.esc;
  var $ = function (id) { return document.getElementById(id); };
  var designId = +new URLSearchParams(location.search).get('id') || 0;
  var meta = null, doc = null, cur = 0, cv = null, zoom = 1, PAD = 44, guides = [], showGuides = true;
  var hist = [], hi = -1, dirty = false, saving = false, saveT = null, stopped = false, loadingPage = false, loadSeq = 0;
  var lib = { items: [], pillars: [] }, assets = [], tab = 'templates', libQ = '', clip = null, pageThumbs = [];

  var I = {
    back: '<path d="M15 6l-6 6 6 6"/>', undo: '<path d="M9 7L4 12l5 5M4 12h10a6 6 0 0 1 6 6"/>', redo: '<path d="M15 7l5 5-5 5M20 12H10a6 6 0 0 0-6 6"/>',
    templates: '<rect x="3" y="4" width="8" height="16" rx="1.5"/><rect x="14" y="4" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="6" rx="1.5"/>',
    text: '<path d="M5 6V4h14v2M12 4v16M9 20h6"/>', wording: '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
    products: '<path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5l9 4.5 9-4.5M12 12v9"/>', photos: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.8"/><path d="M3 17l5-4 4 3 4-5 5 5"/>',
    brand: '<path d="M4 20L9 4h4L8 20zM14 20l5-16h2"/>', shapes: '<circle cx="8" cy="8" r="4.5"/><rect x="12" y="12" width="8.5" height="8.5" rx="1"/>',
    bold: '<path d="M7 4h6a4 4 0 0 1 0 8H7zM7 12h7a4 4 0 0 1 0 8H7z"/>', left: '<path d="M4 6h16M4 12h10M4 18h13"/>', center: '<path d="M4 6h16M7 12h10M6 18h12"/>', right: '<path d="M4 6h16M10 12h10M7 18h13"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11"/><path d="M4.5 6h.01M4.5 12h.01M4.5 18h.01" stroke-width="3"/>', dup: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>', lock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>', unlock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/>',
    layers: '<path d="M12 3l9 5-9 5-9-5zM3 13l9 5 9-5"/>', up: '<path d="M6 15l6-6 6 6"/>', down: '<path d="M6 9l6 6 6-6"/>', plus: '<path d="M12 5v14M5 12h14"/>', minus: '<path d="M5 12h14"/>', spark: '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 16v4M17 18h4"/>'
  };
  function svg(n) { return '<svg viewBox="0 0 24 24" aria-hidden="true">' + I[n] + '</svg>'; }
  function ico(act, name, label, on, dis) { return '<button type="button" class="ico' + (on ? ' on' : '') + '" data-a="' + act + '" title="' + esc(label) + '" aria-label="' + esc(label) + '"' + (dis ? ' disabled' : '') + '>' + svg(name) + '</button>'; }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function isDeck() { return !!(B.format(doc.format) || {}).deck; }
  function unitScale() { return Math.min(doc.w, doc.h) / 612; }           // text and shapes start at a size that suits the page

  // ================= canvas =================
  function setupCanvas() {
    cv = new F.Canvas($('cv'), { preserveObjectStacking: true, selectionColor: 'rgba(47,91,184,.1)', selectionBorderColor: '#2F5BB8', stopContextMenu: true, renderOnAddRemove: false });
    cv.on('before:render', function (o) {
      var c = o.ctx; if (c !== cv.contextContainer) return;
      c.save(); c.setTransform.apply(c, vt());
      c.shadowColor = 'rgba(31,42,68,.25)'; c.shadowBlur = 14; c.fillStyle = page().bg || '#fff'; c.fillRect(0, 0, doc.w, doc.h); c.restore();
    });
    cv.on('after:render', function (o) { if (o.ctx === cv.contextContainer) drawOver(o.ctx); });
    cv.on('object:modified', function (e) {
      guides = [];
      var t = e.target, scaled = t && (Math.abs(t.scaleX - 1) > 1e-4 || Math.abs(t.scaleY - 1) > 1e-4);
      var idx = selIndexes(); commit(); if (scaled) loadPage(cur, idx); else ctxBar();
    });
    cv.on('object:moving', snap);
    cv.on('object:rotating', function (e) { var a = e.target, n = Math.round(a.angle / 45) * 45; if (Math.abs(a.angle - n) < 3) a.rotate(n); });
    cv.on('mouse:up', function () { if (guides.length) { guides = []; cv.requestRenderAll(); } });
    cv.on('text:changed', function () { queueCommit(); });
    cv.on('text:editing:exited', function (e) {
      if (loadingPage) return;
      if (!e.target.text.trim()) { cv.remove(e.target); cv.discardActiveObject(); }
      commit(); ctxBar();
    });
    ['selection:created', 'selection:updated', 'selection:cleared'].forEach(function (n) { cv.on(n, function () { if (!loadingPage) { styleSelection(); ctxBar(); } }); });
    cv.on('text:selection:changed', function () { var b = document.querySelector('[data-a=bold]'); if (b) b.classList.toggle('on', isBold(cv.getActiveObject())); });
    cv.on('mouse:dblclick', function (e) { if (e.target && e.target.el && e.target.el.type === 'image' && !e.target.el.logo) setTab('photos'); });
  }
  function vt() { var z = zoom * cv.getRetinaScaling(), p = PAD * cv.getRetinaScaling(); return [z, 0, 0, z, p, p]; }
  function page() { return doc.pages[cur]; }
  function setZoom(z) {
    var max = Math.min(6, 6000 / Math.max(doc.w, doc.h)); zoom = Math.max(.05, Math.min(max, z));
    cv.setDimensions({ width: Math.ceil(doc.w * zoom + PAD * 2), height: Math.ceil(doc.h * zoom + PAD * 2) });
    cv.setViewportTransform([zoom, 0, 0, zoom, PAD, PAD]); cv.requestRenderAll();
    var z1 = $('zoomSel'); if (z1) z1.options[0].textContent = Math.round(zoom * 100) + '%', z1.selectedIndex = 0;
  }
  function fit() { var s = $('stage'); setZoom(Math.min((s.clientWidth - PAD * 2 - 4) / doc.w, (s.clientHeight - PAD * 2 - 4) / doc.h)); }

  function drawOver(c) {
    var r = cv.getRetinaScaling(), W = cv.width, H = cv.height, x0 = PAD, y0 = PAD, x1 = PAD + doc.w * zoom, y1 = PAD + doc.h * zoom;
    c.save(); c.setTransform(r, 0, 0, r, 0, 0);
    c.fillStyle = 'rgba(228,232,240,.86)'; c.beginPath(); c.rect(0, 0, W, H); c.rect(x0, y1, x1 - x0, y0 - y1); c.fill('evenodd');   // dim what falls outside the page
    if (showGuides) {
      if (doc.bleed) { var b = doc.bleed * zoom; c.strokeStyle = 'rgba(180,35,24,.55)'; c.setLineDash([4, 4]); c.strokeRect(x0 - b, y0 - b, x1 - x0 + 2 * b, y1 - y0 + 2 * b); }
      var folds = R.foldsFor(doc, cur);
      if (folds) { c.strokeStyle = 'rgba(47,91,184,.6)'; c.setLineDash([6, 5]); folds.forEach(function (f) { c.beginPath(); c.moveTo(x0 + f * doc.w * zoom, y0); c.lineTo(x0 + f * doc.w * zoom, y1); c.stroke(); }); }
    }
    c.setLineDash([]); c.strokeStyle = '#C22BA6'; c.lineWidth = 1;
    guides.forEach(function (g) { c.beginPath(); if (g.x != null) { var gx = PAD + g.x * zoom; c.moveTo(gx, 0); c.lineTo(gx, H); } else { var gy = PAD + g.y * zoom; c.moveTo(0, gy); c.lineTo(W, gy); } c.stroke(); });
    c.restore();
  }

  function snap(e) {
    var o = e.target, tol = 6 / zoom, bb = o.getBoundingRect(), xs = [0, doc.w / 2, doc.w], ys = [0, doc.h / 2, doc.h], active = cv.getActiveObjects();
    guides = []; if (e.e && e.e.altKey) return;
    cv.getObjects().forEach(function (p) {
      if (p === o || active.indexOf(p) >= 0 || p.el.locked) return;
      var r = p.getBoundingRect(); xs.push(r.left, r.left + r.width / 2, r.left + r.width); ys.push(r.top, r.top + r.height / 2, r.top + r.height);
    });
    function best(list, a, len) { var b = null; list.forEach(function (v) { [a, a + len / 2, a + len].forEach(function (p) { var d = v - p; if (Math.abs(d) < tol && (!b || Math.abs(d) < Math.abs(b.d))) b = { d: d, v: v }; }); }); return b; }
    var bx = best(xs, bb.left, bb.width), by = best(ys, bb.top, bb.height);
    if (bx) { o.set('left', o.left + bx.d); guides.push({ x: bx.v }); }
    if (by) { o.set('top', o.top + by.d); guides.push({ y: by.v }); }
    o.setCoords();
  }

  function dress(o) {
    var el = o.el, uni = (el.type === 'image' && (el.logo || el.fit === 'contain')) || (el.type === 'vec' && (el.shape === 'icon' || el.shape === 'qr' || (B.graphics[el.name] || {}).square));
    o.set({ borderColor: '#2F5BB8', cornerColor: '#fff', cornerStrokeColor: '#2F5BB8', cornerStyle: 'circle', cornerSize: 11, transparentCorners: false, touchCornerSize: 26, padding: 0, lockScalingFlip: true, minScaleLimit: .02 });
    if (el.type === 'text') { o.setControlsVisibility({ mt: false, mb: false }); o.set({ editingBorderColor: '#2F5BB8', cursorColor: '#2F5BB8' }); }
    if (uni) o.setControlsVisibility({ mt: false, mb: false, ml: false, mr: false });
    if (el.locked) o.set({ selectable: false, evented: false });
    return o;
  }
  function styleSelection() {
    var a = cv.getActiveObject();
    if (a instanceof F.ActiveSelection) { a.set({ borderColor: '#2F5BB8', cornerColor: '#fff', cornerStrokeColor: '#2F5BB8', cornerStyle: 'circle', cornerSize: 11, transparentCorners: false, lockScalingFlip: true }); a.setControlsVisibility({ mt: false, mb: false, ml: false, mr: false }); }
  }
  function selIndexes() { var all = cv.getObjects(); return cv.getActiveObjects().map(function (o) { return all.indexOf(o); }).sort(function (a, b) { return a - b; }); }

  function loadPage(i, select) {
    var seq = ++loadSeq; loadingPage = true; cur = i; var pg = page();
    return R.loadPage(pg).then(function () {
      if (seq !== loadSeq) return;
      cv.discardActiveObject(); cv.remove.apply(cv, cv.getObjects());
      pg.els.forEach(function (e) { cv.add(dress(R.toFabric(e))); });
      if (select && select.length) {
        var all = cv.getObjects(), objs = select.map(function (k) { return all[k]; }).filter(function (o) { return o && !o.el.locked; });
        if (objs.length === 1) cv.setActiveObject(objs[0]); else if (objs.length) cv.setActiveObject(new F.ActiveSelection(objs, { canvas: cv }));
      }
      loadingPage = false; styleSelection(); cv.requestRenderAll(); ctxBar(); renderPages();
      $('notes').hidden = !isDeck(); $('notesText').value = pg.notes || '';
    });
  }

  // ================= history and saving =================
  var qT = null;
  function queueCommit() { clearTimeout(qT); qT = setTimeout(commit, 500); markDirty(); }
  function flush() { if (qT) commit(); }
  /** Reads the canvas back into the design and records an undo step if anything changed. */
  function commit() {
    clearTimeout(qT); qT = null; if (loadingPage) return;
    page().els = cv.getObjects().map(function (o) { return R.fromFabric(o); });
    record();
  }
  function record() {
    var s = JSON.stringify({ doc: doc, cur: cur });
    if (hi >= 0 && JSON.parse(hist[hi]).doc && JSON.stringify(JSON.parse(hist[hi]).doc) === JSON.stringify(doc)) return;
    hist = hist.slice(0, hi + 1); hist.push(s); if (hist.length > 80) hist.shift(); hi = hist.length - 1;
    markDirty(); topState(); pageThumb(cur);
  }
  function travel(d) {
    flush(); if (hi + d < 0 || hi + d >= hist.length) return;
    // Go to the page the change was made on: for undo that is the step being undone, for redo the step being redone.
    var at = JSON.parse(hist[d < 0 ? hi : hi + 1]).cur;
    hi += d; var s = JSON.parse(hist[hi]), old = doc.pages.length, size = doc.w + 'x' + doc.h; doc = s.doc;
    if (doc.pages.length !== old) pageThumbs = [];
    markDirty(); topState();
    loadPage(Math.min(at, doc.pages.length - 1)).then(function () { if (size !== doc.w + 'x' + doc.h) fit(); pageThumb(cur); });
  }
  function markDirty() { dirty = true; status('Saving…'); clearTimeout(saveT); saveT = setTimeout(save, 1400); }
  function status(t, bad) { var s = $('saveState'); if (s) { s.textContent = t; s.classList.toggle('bad', !!bad); } }
  function save(opts) {
    opts = opts || {}; clearTimeout(saveT);
    if (stopped) return Promise.reject(new Error('Saving is paused.'));
    if (saving) { saveT = setTimeout(save, 700); return Promise.resolve(); }
    if (!dirty && !opts.force) return Promise.resolve();
    flush(); clearTimeout(saveT); saving = true; dirty = false; status('Saving…');
    var snap = clone(doc);
    return R.thumb(snap).catch(function () { return ''; }).then(function (th) {
      return U.post('save', { id: designId, version: meta.version, doc: snap, thumb: th, force_version: !!opts.version });
    }).then(function (r) { meta.version = r.version; saving = false; if (!dirty) status('Saved'); }, function (e) {
      saving = false; dirty = true;
      if (e.conflict) { stopped = true; status('Not saved', true); conflict(e.message); }
      else { status('Not saved', true); U.toast(e.message + ' Trying again shortly.'); clearTimeout(saveT); saveT = setTimeout(save, 8000); }
      throw e;
    }).catch(function (e) { if (opts.wait) throw e; });
  }
  /** Resolves once everything on screen is on the server. */
  function saveNow() {
    flush();
    return new Promise(function (res, rej) { (function wait() { if (saving) return setTimeout(wait, 150); save({ wait: true }).then(function () { if (dirty || saving) wait(); else res(); }, rej); })(); });
  }
  function conflict(msg) {
    var done = false, m = U.modal('<h2>This design changed somewhere else</h2><p>' + esc(msg) + ' Your latest changes are still on this screen but haven’t been saved.</p><div class="modal-acts"><button class="btn" id="cNew">Open the newer copy</button><button class="btn primary" id="cCopy">Save mine as a separate design</button></div>', function () { if (!done) status('Not saved. Click to fix', true); });
    m.el.querySelector('#cNew').onclick = function () { done = true; dirty = false; location.reload(); };
    m.el.querySelector('#cCopy').onclick = function () { done = true; copyAs(meta.title + ' (my copy)', 'design'); };
  }
  function copyAs(title, kind, d) {
    flush(); d = clone(d || doc);
    return R.thumb(d).then(function (th) { return U.post('create', { title: title, kind: kind, doc: d, thumb: th }); }).then(function (r) { if (kind === 'design') { dirty = false; location.href = 'edit.html?id=' + r.design.id; } return r; }).catch(function (e) { U.toast(e.message); });
  }
  window.addEventListener('beforeunload', function (e) { if (dirty || saving) { save(); e.preventDefault(); e.returnValue = ''; } });

  // ================= adding things =================
  function center(w, h) { var s = $('stage'), x = (s.scrollLeft + s.clientWidth / 2 - PAD) / zoom, y = (s.scrollTop + s.clientHeight / 2 - PAD) / zoom; var c = $('cv').parentNode; x -= Math.max(0, (s.clientWidth - c.offsetWidth) / 2) / zoom; y -= Math.max(0, (s.clientHeight - c.offsetHeight) / 2) / zoom; return { x: Math.max(0, Math.min(doc.w - w, x - w / 2)), y: Math.max(0, Math.min(doc.h - h, y - h / 2)) }; }
  function addEls(els, atBack) {
    flush(); var n = cv.getObjects().length;
    if (n + els.length > 250) return U.toast('This page has reached its limit of 250 items.');
    els.forEach(R.measure); commit();
    if (atBack) page().els = els.concat(page().els); else page().els = page().els.concat(els);
    record();
    return loadPage(cur, els.map(function (_, i) { return atBack ? i : n + i; }));
  }
  function textEl(text, font, size, o) {
    var k = unitScale(), w = Math.min(doc.w * .8, (o && o.w || 340) * k), s = Math.round(size * k * 10) / 10, el = Object.assign({ type: 'text', w: w, h: s * 1.4, text: text, font: font, size: s, color: font === 'display' ? C.blue : font === 'heading' ? C.blue : C.black, align: 'left', lh: font === 'body' ? 1.25 : 1, track: 0, rot: 0, op: 1 }, o || {}); el.w = w;
    if (lum(page().bg) < .2) el.color = C.white;
    R.measure(el); var p = center(el.w, el.h); el.x = p.x; el.y = p.y; return el;
  }
  function lum(h) { return parseInt((h || '#FFFFFF').substr(3, 2), 16) / 255; }
  function active(type) { var a = cv.getActiveObjects(); return a.length === 1 && a[0].el.type === type ? a[0] : null; }
  function useText(text, font, size, o) {
    var a = active('text');
    if (!a) return addEls([textEl(text, font, size, o)]);
    if (a.isEditing) a.exitEditing();
    a.styles = {}; a.set('text', text); a.initDimensions(); a.setCoords(); cv.requestRenderAll(); commit(); ctxBar();
  }
  function imageEl(it, o) {
    var logo = !!(o && o.logo), max = Math.min(doc.w, doc.h) * (logo ? .35 : .5), s = Math.min(max / it.w, max / it.h), w = it.w * s, h = it.h * s, p = center(w, h);
    return Object.assign({ type: 'image', src: it.src, x: p.x, y: p.y, w: w, h: h, fit: logo || it.category === 'product' || /^\/assets\//.test(it.src) ? 'contain' : 'cover', r: 0, fx: .5, fy: .5, iw: it.w, ih: it.h, rot: 0, op: 1 }, o || {});
  }
  function usePhoto(it) {
    var a = active('image');
    if (a && !a.el.logo) { var i = selIndexes(); commit(); var el = page().els[i[0]]; el.src = it.src; el.fx = el.fy = .5; if (it.category === 'product') el.fit = 'contain'; record(); return loadPage(cur, i); }
    return R.loadImage(it.src).then(function (im) { if (!im) return U.toast('That picture could not be loaded.'); return addEls([imageEl(it)]); });
  }
  function vecEl(shape, w, h, o) { var k = unitScale(); w *= k; h *= k; var p = center(w, h); return Object.assign({ type: 'vec', shape: shape, x: p.x, y: p.y, w: w, h: h, rot: 0, op: 1 }, o || {}); }
  function addGraphic(name) {
    var gr = B.graphics[name], b = doc.bleed || 0, w = gr.w * doc.w, h = gr.h * doc.h, x, y, back = gr.at !== 'center';
    if (gr.square) w = h = Math.min(doc.w, doc.h) * .12;
    if (gr.at === 'right') { x = doc.w - w; y = -b; w += b; h = doc.h + 2 * b; }
    else if (gr.at === 'topright') { x = doc.w - w; y = -b; w += b; h += b; }
    else if (gr.at === 'bottomright') { x = doc.w - w; y = doc.h - h; w += b; h += b; }
    else if (gr.at === 'bottom') { x = -b; y = doc.h - h; w = doc.w + 2 * b; h += b; }
    else if (gr.at === 'topleft') { x = doc.w * .01; y = doc.h * .015; }
    else { var p = center(w, h); x = p.x; y = p.y; }
    var el = { type: 'vec', shape: 'graphic', name: name, x: x, y: y, w: w, h: h, rot: 0, op: 1 }; if (gr.color) el.fill = gr.color;
    addEls([el], back);
  }

  // ================= editing the selection =================
  /** Changes the selected elements through the plain design, then redraws them. */
  function change(fn) { flush(); var i = selIndexes(); if (!i.length) return; commit(); i.forEach(function (k) { fn(page().els[k]); R.measure(page().els[k]); }); record(); return loadPage(cur, i); }
  function removeSel() { var a = cv.getActiveObjects(); if (!a.length) return; cv.discardActiveObject(); cv.remove.apply(cv, a); cv.requestRenderAll(); commit(); ctxBar(); }
  function copySel() { flush(); commit(); clip = selIndexes().map(function (i) { return clone(page().els[i]); }); try { sessionStorage.setItem('studioClip', JSON.stringify(clip)); } catch (e) { /* storage may be blocked */ } }
  function paste(shift) {
    if (!clip) { try { clip = JSON.parse(sessionStorage.getItem('studioClip')); } catch (e) { clip = null; } }
    if (!clip || !clip.length) return; var d = shift ? 12 * unitScale() : 0;
    clip = clip.map(function (e) { e = clone(e); e.x += d; e.y += d; delete e.locked; return e; }); addEls(clone(clip));
  }
  function order(dir) {
    flush(); var i = selIndexes(); if (!i.length) return; commit(); var els = page().els, pick = i.map(function (k) { return els[k]; }), rest = els.filter(function (_, k) { return i.indexOf(k) < 0; });
    var at = dir === 'front' ? rest.length : dir === 'back' ? 0 : dir === 'up' ? Math.min(rest.length, i[0] + 1) : Math.max(0, i[0] - 1);
    rest.splice.apply(rest, [at, 0].concat(pick)); page().els = rest; record(); loadPage(cur, pick.map(function (e) { return rest.indexOf(e); }));
  }
  function align(how) {
    flush(); var i = selIndexes(); if (!i.length) return; commit(); var els = i.map(function (k) { return page().els[k]; });
    var x0 = 0, y0 = 0, x1 = doc.w, y1 = doc.h;
    if (els.length > 1) { x0 = Math.min.apply(null, els.map(function (e) { return e.x; })); y0 = Math.min.apply(null, els.map(function (e) { return e.y; })); x1 = Math.max.apply(null, els.map(function (e) { return e.x + e.w; })); y1 = Math.max.apply(null, els.map(function (e) { return e.y + e.h; })); }
    if (how === 'spread-x' || how === 'spread-y') {
      if (els.length < 3) return U.toast('Select three or more items to space them evenly.');
      var ax = how === 'spread-x' ? ['x', 'w'] : ['y', 'h'], s = els.slice().sort(function (a, b) { return a[ax[0]] - b[ax[0]]; }), sum = s.reduce(function (t, e) { return t + e[ax[1]]; }, 0), gap = ((ax[0] === 'x' ? x1 - x0 : y1 - y0) - sum) / (s.length - 1), p = ax[0] === 'x' ? x0 : y0;
      s.forEach(function (e) { e[ax[0]] = p; p += e[ax[1]] + gap; });
    } else els.forEach(function (e) {
      if (how === 'l') e.x = x0; if (how === 'c') e.x = (x0 + x1 - e.w) / 2; if (how === 'r') e.x = x1 - e.w;
      if (how === 't') e.y = y0; if (how === 'm') e.y = (y0 + y1 - e.h) / 2; if (how === 'b') e.y = y1 - e.h;
    });
    record(); loadPage(cur, i);
  }
  function isBold(o) {
    if (!o || !o.el || o.el.type !== 'text') return false;
    if (o.isEditing && o.selectionStart !== o.selectionEnd) return o.getSelectionStyles(o.selectionStart, o.selectionEnd, true).every(function (s) { return s.fontWeight === 'bold'; });
    return o.fontWeight === 'bold';
  }
  function toggleBold() {
    var o = cv.getActiveObject(); if (!o) return; var on = !isBold(o);
    if (o.isEditing && o.selectionStart !== o.selectionEnd) {
      if (!B.fonts[o.el.font].bold) return;
      if (o.fontWeight === 'bold') { o.setSelectionStyles({ fontWeight: 'bold' }, 0, o.text.length); o.set('fontWeight', 'normal'); o.el.bold = false; }
      o.setSelectionStyles({ fontWeight: on ? 'bold' : 'normal' }, o.selectionStart, o.selectionEnd); o.initDimensions(); cv.requestRenderAll(); commit(); ctxBar(); return;
    }
    change(function (e) { if (e.type === 'text') { e.bold = on; delete e.runs; } });
  }
  function toggleList() {
    change(function (e) {
      if (e.type !== 'text') return; var lines = e.text.split('\n'), all = lines.every(function (l) { return !l.trim() || /^•\s/.test(l); }), pos = 0, runs = [];
      var next = lines.map(function (l) { return all ? l.replace(/^•\s/, '') : (!l.trim() || /^•\s/.test(l) ? l : '• ' + l); });
      lines.forEach(function (l, i) { var shift = next.slice(0, i + 1).join('\n').length - lines.slice(0, i + 1).join('\n').length, end = pos + l.length; (e.runs || []).forEach(function (r) { var a = Math.max(r[0], pos), b = Math.min(r[1], end); if (a < b) runs.push([Math.max(0, a + shift), b + shift]); }); pos = end + 1; });
      e.text = next.join('\n'); if (runs.length) e.runs = runs;
    });
  }

  // ================= toolbar for the selected item =================
  function swatch(c, act, label) { return '<button type="button" class="sw' + (c ? '' : ' none') + '" style="' + (c ? 'background:' + c : '') + '" data-a="' + act + '" title="' + label + '" aria-label="' + label + '"></button>'; }
  function ctxBar() {
    var sel = cv.getActiveObjects(), h = '';
    if (!sel.length) {
      h = '<span class="lab">Page color</span>' + swatch(page().bg, 'bg', 'Page color') + '<span class="bar"></span><button class="btn quiet small" data-a="layers">' + svg('layers') + 'Layers</button><span class="hint">' + (page().els.length ? 'Click anything to edit it. Double-click text to type.' : 'Add text, wording, pictures or brand graphics from the left.') + '</span>';
      return void ($('ctx').innerHTML = h);
    }
    var one = sel.length === 1 ? sel[0] : null, e = one && one.el, types = {}; sel.forEach(function (o) { types[o.el.type] = 1; });
    if (Object.keys(types).length === 1 && types.text) {
      var o = sel[0], f = o.el.font;
      h += '<select data-c="font" aria-label="Font">' + ['display', 'heading', 'body'].map(function (k) { return '<option value="' + k + '"' + (k === f ? ' selected' : '') + '>' + B.fonts[k].name + ' font</option>'; }).join('') + '</select>' + ico('size-', 'minus', 'Smaller') + '<input type="number" data-c="size" aria-label="Text size" min="3" step="1" value="' + Math.round(R.fromFabric(o).size * 10) / 10 + '">' + ico('size+', 'plus', 'Larger') +
        swatch(o.el.color, 'color', 'Text color') + ico('bold', 'bold', B.fonts[f].bold ? 'Bold' : 'The Heading font has one weight', isBold(o), !B.fonts[f].bold) + ico('al-left', 'left', 'Align left', o.el.align === 'left') + ico('al-center', 'center', 'Center', o.el.align === 'center') + ico('al-right', 'right', 'Align right', o.el.align === 'right') + ico('list', 'list', 'Bulleted list') +
        '<span class="lab">Line spacing</span><select data-c="lh" aria-label="Line spacing">' + [.9, 1, 1.1, 1.18, 1.25, 1.35, 1.5, 1.75, 2].concat([.9, 1, 1.1, 1.18, 1.25, 1.35, 1.5, 1.75, 2].indexOf(o.el.lh) < 0 ? [o.el.lh] : []).sort(function (a, b) { return a - b; }).map(function (v) { return '<option' + (v === o.el.lh ? ' selected' : '') + '>' + v + '</option>'; }).join('') + '</select><span class="bar"></span>';
      if (one) h += '<button class="btn small" data-a="ask">' + svg('spark') + 'Ask Clyde</button><span class="bar"></span>';
    } else if (one && e.type === 'image') {
      if (!e.logo) h += '<button class="btn small" data-a="replace">' + (e.src ? 'Replace' : 'Choose picture') + '</button><select data-c="fit" aria-label="Fit"><option value="cover"' + (e.fit === 'cover' ? ' selected' : '') + '>Fill the frame</option><option value="contain"' + (e.fit === 'contain' ? ' selected' : '') + '>Show whole picture</option></select>' +
        (e.fit === 'cover' && e.src ? '<span class="lab">Across</span><input type="range" data-c="fx" min="0" max="1" step=".02" value="' + e.fx + '" aria-label="Move picture across"><span class="lab">Down</span><input type="range" data-c="fy" min="0" max="1" step=".02" value="' + e.fy + '" aria-label="Move picture down">' : '') + '<span class="lab">Corners</span><input type="range" data-c="r" min="0" max=".5" step=".01" value="' + (e.r / Math.min(e.w, e.h)) + '" aria-label="Rounded corners">';
      else h += '<span class="hint">Logo colors and proportions are fixed.</span>';
      h += '<span class="bar"></span>';
    } else if (one && e.type === 'vec') {
      if (e.shape === 'graphic' && !B.graphics[e.name].color) h += '<span class="hint">Brand graphic: colors are fixed.</span>';
      else h += '<span class="lab">Color</span>' + swatch(e.fill, 'fill', 'Color');
      if (e.shape === 'rect' || e.shape === 'ellipse') h += '<span class="lab">Outline</span>' + swatch(e.stroke, 'stroke', 'Outline color') + '<input type="number" data-c="sw" min="0" step=".5" value="' + (e.sw || 0) + '" aria-label="Outline thickness">';
      if (e.shape === 'rect') h += '<span class="lab">Corners</span><input type="range" data-c="r" min="0" max=".5" step=".01" value="' + ((e.r || 0) / Math.min(e.w, e.h)) + '" aria-label="Rounded corners">';
      if (e.shape === 'qr') h += '<span class="lab">Opens</span><input type="text" data-c="qr" style="width:230px" value="' + esc(e.text) + '" aria-label="QR code link">';
      h += '<span class="bar"></span>';
    } else if (!one) h += '<span class="hint">' + sel.length + ' items selected</span><span class="bar"></span>';
    h += '<button class="btn quiet small" data-a="position">Position</button><button class="btn quiet small" data-a="opacity">See-through</button>' + ico('dup', 'dup', 'Duplicate') + ico('lock', 'lock', 'Lock in place') + ico('del', 'trash', 'Delete') + '<span class="bar"></span>' + ico('layers', 'layers', 'Layers');
    $('ctx').innerHTML = h;
  }
  $('ctx').addEventListener('mousedown', function (e) { if (e.target.closest('button')) e.preventDefault(); });   // keep the text cursor where it is
  $('ctx').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-a]'); if (!b) return; var a = b.dataset.a, o = cv.getActiveObjects()[0];
    if (a === 'bg') pickColor(b, page().bg, false, function (c) { flush(); page().bg = c; record(); cv.requestRenderAll(); ctxBar(); });
    else if (a === 'color') pickColor(b, o.el.color, false, function (c) { change(function (e) { e.color = c; }); });
    else if (a === 'fill') pickColor(b, o.el.fill, o.el.shape === 'rect' || o.el.shape === 'ellipse', function (c) { change(function (e) { if (c) e.fill = c; else { delete e.fill; if (!e.stroke) { e.stroke = C.blue; e.sw = 2 * unitScale(); } } }); });
    else if (a === 'stroke') pickColor(b, o.el.stroke, true, function (c) { change(function (e) { if (c) { e.stroke = c; e.sw = e.sw || 2 * unitScale(); } else { delete e.stroke; e.sw = 0; if (!e.fill) e.fill = C.blue; } }); });
    else if (a === 'size+' || a === 'size-') change(function (e) { var st = e.size >= 60 ? 6 : e.size >= 24 ? 2 : 1; e.size = Math.max(3, Math.round(e.size) + (a === 'size+' ? st : -st)); });
    else if (a === 'bold') toggleBold();
    else if (a.indexOf('al-') === 0) change(function (e) { e.align = a.slice(3); });
    else if (a === 'list') toggleList();
    else if (a === 'ask') askClyde();
    else if (a === 'replace') setTab('photos');
    else if (a === 'dup') { copySel(); paste(true); }
    else if (a === 'del') removeSel();
    else if (a === 'lock') { change(function (e) { e.locked = true; }); U.toast('Locked. Use Layers to unlock it.'); }
    else if (a === 'layers') layers(b);
    else if (a === 'opacity') {
      var p = pop(b, '<label class="field" style="margin:0"><span>See-through</span><input type="range" min="5" max="100" value="' + Math.round((o.opacity || 1) * 100) + '" style="direction:rtl"></label>');
      p.querySelector('input').oninput = function () { var v = this.value / 100; cv.getActiveObjects().forEach(function (x) { x.set('opacity', v); x.el.op = v; }); cv.requestRenderAll(); queueCommit(); };
    } else if (a === 'position') {
      var q = pop(b, '<div class="menu">' + [['front', 'Bring to front'], ['up', 'Forward one'], ['down', 'Back one'], ['back', 'Send to back']].map(function (x) { return '<button class="btn quiet small" data-o="' + x[0] + '">' + x[1] + '</button>'; }).join('') + '<hr style="border:0;border-top:1px solid #DDE2EC;width:100%">' + [['l', 'Left'], ['c', 'Center across'], ['r', 'Right'], ['t', 'Top'], ['m', 'Middle'], ['b', 'Bottom']].concat(cv.getActiveObjects().length > 2 ? [['spread-x', 'Space evenly across'], ['spread-y', 'Space evenly down']] : []).map(function (x) { return '<button class="btn quiet small" data-l="' + x[0] + '">' + (cv.getActiveObjects().length > 1 ? '' : 'On page: ') + x[1] + '</button>'; }).join('') + '</div>');
      q.onclick = function (e) { var d = (e.target.closest('button') || { dataset: {} }).dataset; if (d.o) order(d.o); if (d.l) align(d.l); };
    }
  });
  $('ctx').addEventListener('input', function (ev) {      // live preview while dragging a slider
    var k = ev.target.dataset.c, o = cv.getActiveObjects()[0]; if (!o || ['fx', 'fy', 'r'].indexOf(k) < 0) return;
    var v = +ev.target.value; o.el[k] = k === 'r' ? v * Math.min(o.width, o.height) : v; cv.requestRenderAll(); queueCommit();
  });
  $('ctx').addEventListener('change', function (ev) {
    var k = ev.target.dataset.c, v = ev.target.value; if (!k || k === 'fx' || k === 'fy' || k === 'r') return;
    if (k === 'font') change(function (e) { e.font = v; if (!B.fonts[v].bold) { delete e.bold; delete e.runs; } });
    else if (k === 'size') change(function (e) { e.size = Math.max(3, Math.min(2000, +v || e.size)); });
    else if (k === 'lh') change(function (e) { e.lh = +v; });
    else if (k === 'fit') change(function (e) { e.fit = v; });
    else if (k === 'sw') change(function (e) { e.sw = Math.max(0, +v || 0); if (e.sw && !e.stroke) e.stroke = C.blue; if (!e.sw) { delete e.stroke; if (!e.fill) e.fill = C.blue; } });
    else if (k === 'qr') change(function (e) { v = v.trim(); e.text = v && !/^[a-z]+:/i.test(v) && /^[^\s@]+\.[^\s]+$/.test(v) ? 'https://' + v : v || 'https://' + B.contact.web; });
  });

  // ================= pop-ups =================
  function pop(anchor, html) {
    closePop(); var p = document.createElement('div'), r = anchor.getBoundingClientRect(); p.className = 'pop'; p.innerHTML = html; document.body.appendChild(p);
    p.style.left = Math.max(8, Math.min(innerWidth - p.offsetWidth - 8, r.left)) + 'px'; p.style.top = Math.min(innerHeight - p.offsetHeight - 8, r.bottom + 6) + 'px';
    setTimeout(function () { document.addEventListener('mousedown', outside, true); }, 0); return p;
  }
  function outside(e) { var p = document.querySelector('.pop'); if (p && !p.contains(e.target)) closePop(); }
  function closePop() { var p = document.querySelector('.pop'); if (p) p.remove(); document.removeEventListener('mousedown', outside, true); }
  function pickColor(anchor, now, none, fn) {
    var p = pop(anchor, '<div class="grid">' + B.colors.map(function (c) { return '<button class="sw" style="background:' + c.hex + (c.hex === now ? ';outline:3px solid #2F5BB8;outline-offset:2px' : '') + '" data-hex="' + c.hex + '" title="' + c.name + '" aria-label="' + c.name + '"></button>'; }).join('') + (none ? '<button class="sw none" data-hex="" title="None" aria-label="None"></button>' : '') + '</div>');
    p.onclick = function (e) { var b = e.target.closest('[data-hex]'); if (b) { closePop(); fn(b.dataset.hex || null); } };
  }
  function layerName(e) { return e.type === 'text' ? e.text.replace(/\s+/g, ' ').slice(0, 40) || 'Text' : e.type === 'image' ? (e.logo ? 'Logo' : 'Picture') : e.shape === 'graphic' ? B.graphics[e.name].name : e.shape === 'icon' ? (B.icons[e.name] || ['Icon'])[0] + ' icon' : { rect: 'Box', ellipse: 'Circle', line: 'Line', qr: 'QR code' }[e.shape]; }
  function layers(anchor) {
    flush(); var sel = selIndexes(), els = page().els;
    var p = pop(anchor, els.length ? els.map(function (e, i) { return '<div class="layer' + (sel.indexOf(i) >= 0 ? ' on' : '') + '"><button data-pick="' + i + '">' + esc(layerName(e)) + '</button>' + ['up', 'down'].map(function (d) { return '<button class="ico" data-mv="' + d + '" data-i="' + i + '" aria-label="Move ' + d + '" title="Move ' + d + '">' + svg(d) + '</button>'; }).join('') + '<button class="ico' + (e.locked ? ' on' : '') + '" data-lk="' + i + '" aria-label="' + (e.locked ? 'Unlock' : 'Lock') + '" title="' + (e.locked ? 'Unlock' : 'Lock') + '">' + svg(e.locked ? 'lock' : 'unlock') + '</button></div>'; }).reverse().join('') : '<span class="muted">This page is empty.</span>');
    p.onclick = function (ev) {
      var b = ev.target.closest('button'); if (!b) return; var d = b.dataset, i;
      if (d.pick != null) { i = +d.pick; if (els[i].locked) { U.toast('Unlock this item to edit it.'); return; } closePop(); loadPage(cur, [i]); return; }
      if (d.lk != null) { i = +d.lk; if (els[i].locked) delete els[i].locked; else els[i].locked = true; record(); }
      if (d.mv) { i = +d.i; var j = i + (d.mv === 'up' ? 1 : -1); if (j < 0 || j >= els.length) return; var t = els[i]; els[i] = els[j]; els[j] = t; record(); }
      loadPage(cur, d.lk != null && !els[i].locked ? [i] : []).then(function () { layers(document.querySelector('#ctx [data-a=layers]')); });
    };
  }

  // ================= left panel =================
  var TABS = [['templates', 'Templates'], ['text', 'Text'], ['wording', 'Wording'], ['products', 'Services'], ['photos', 'Pictures'], ['brand', 'Brand'], ['shapes', 'Shapes']];
  function setTab(t) { tab = t; libQ = ''; $('rail').innerHTML = TABS.map(function (x) { return '<button data-t="' + x[0] + '" class="' + (x[0] === tab ? 'on' : '') + '">' + svg(x[0]) + x[1] + '</button>'; }).join(''); panel(); }
  $('rail').onclick = function (e) { var b = e.target.closest('[data-t]'); if (b) setTab(b.dataset.t); };

  function libCard(it) {
    var p = [], prod = it.type === 'product';
    if (prod) p.push('<button class="chip" data-block="' + it.id + '">Add as a block</button>');
    if (prod) p.push('<button class="chip" data-use="title" data-id="' + it.id + '">Name</button>');
    if (it.short) p.push('<button class="chip" data-use="short" data-id="' + it.id + '">' + (prod || it.body || it.bullets.length ? 'Short' : 'Use') + '</button>');
    if (it.body && it.body !== it.short) p.push('<button class="chip" data-use="body" data-id="' + it.id + '">' + (it.short ? 'Full' : 'Use') + '</button>');
    if (it.bullets.length) p.push('<button class="chip" data-use="bullets" data-id="' + it.id + '">Bullets</button>');
    return '<div class="lib"><b>' + esc(it.title) + '</b><p>' + esc(it.short || it.body || it.bullets.join(', ')) + '</p><div class="lib-acts">' + p.join('') + '<button class="chip edit" data-ed="' + it.id + '" aria-label="Edit ' + esc(it.title) + '">Edit</button></div></div>';
  }
  function libList(type) {
    var q = libQ.toLowerCase(), out = '';
    lib.pillars.slice().sort(function (a, b) { return (b.id === 'general') - (a.id === 'general'); }).forEach(function (pl) {
      var items = lib.items.filter(function (i) { return i.type === type && i.pillar === pl.id && (!q || (i.title + ' ' + i.short + ' ' + i.body + ' ' + i.bullets.join(' ')).toLowerCase().indexOf(q) >= 0); });
      if (items.length) out += '<h3>' + esc(pl.name) + '</h3>' + items.map(libCard).join('');
    });
    return out || '<p class="empty">' + (q ? 'Nothing matches that search.' : 'Nothing here yet.') + '</p>';
  }
  function picBtn(it, act) { return '<div class="pic-wrap"><button class="pic' + (it.dark ? ' dark' : '') + '" data-' + act + '="' + esc(it.src) + '" title="' + esc(it.name) + '"><img loading="lazy" src="' + esc(R.urlFor(it.src, true)) + '" alt="' + esc(it.name) + '"></button>' + (it.id ? '<button class="pic-del" data-delpic="' + it.id + '" aria-label="Remove ' + esc(it.name) + ' from the library" title="Remove from the library">×</button>' : '') + '</div>'; }
  function panel() {
    var P = $('panel'), h = ''; P.scrollTop = 0;
    if (tab === 'templates') {
      h = '<h2>Templates</h2><p class="note">Adds the template’s pages after this one, fitted to this design’s size.</p><div class="pics">' + T.list.filter(function (t) { var a = B.format(t.format), r = (a.w / a.h) / (doc.w / doc.h); return r > .7 && r < 1.43; }).map(function (t) { return '<button class="pic" data-tpl="' + t.id + '"><img alt="" data-th="' + t.id + '">' + esc(t.name) + '</button>'; }).join('') + '</div>';
    } else if (tab === 'text') {
      h = '<h2>Add text</h2><button class="add-text" data-txt="display,Title,44,b" style="font:700 27px CB Display;color:#182857">Title</button><button class="add-text" data-txt="display,Light title,40" style="font:400 25px CB Display;color:#182857">Light title</button><button class="add-text" data-txt="heading,Section heading,30" style="font:400 25px CB Heading">Section heading</button><button class="add-text" data-txt="body,Write your text here.,14" style="font:400 16px CB Body">Body text</button><button class="add-text" data-list style="font:400 16px CB Body">• Bulleted list</button><h3>Need words?</h3><button class="btn" style="width:100%" data-ask>' + svg('spark') + 'Ask Clyde to write it</button><p class="note" style="margin-top:12px">Only the approved title, heading and body fonts are used, so everything matches.</p>';
    } else if (tab === 'wording' || tab === 'products') {
      var w = tab === 'wording';
      h = '<div class="p-head"><h2>' + (w ? 'Approved wording' : 'Services and products') + '</h2><button class="btn small" data-new="' + (w ? 'wording' : 'product') + '">Add</button></div><input class="input" type="search" id="libQ" placeholder="Search" aria-label="Search" value="' + esc(libQ) + '"><p class="note" style="margin:10px 0 0">' + 'Select a text box first to replace its words, or add a new one.</p><div id="libList">' + libList(w ? 'wording' : 'product') + '</div>';
    } else if (tab === 'photos') {
      var ph = assets.filter(function (a) { return a.category === 'photo'; }).concat(B.builtin.filter(function (a) { return a.category === 'photo'; })), pr = assets.filter(function (a) { return a.category === 'product'; }).concat(B.builtin.filter(function (a) { return a.category === 'product'; }));
      h = '<div class="p-head"><h2>Pictures</h2><button class="btn small primary" data-up="photo">Upload</button></div><p class="note">Uploads join everyone’s library. You can also drop pictures onto the page. Select a picture frame first to fill it.</p><button class="btn" style="width:100%;margin-bottom:12px" data-frame>Add an empty picture frame</button><h3>Photos</h3><div class="pics">' + ph.map(function (a) { return picBtn(a, 'photo'); }).join('') + '</div><div class="p-head" style="margin-top:18px"><h3 style="margin:0 auto 0 0">Products</h3><button class="btn small" data-up="product">Upload</button></div><div class="pics">' + pr.map(function (a) { return picBtn(a, 'photo'); }).join('') + '</div>';
    } else if (tab === 'brand') {
      h = '<div class="p-head"><h2>Logos</h2><button class="btn small" data-up="logo">Upload</button></div><div class="pics">' + B.logos.concat(assets.filter(function (a) { return a.category === 'logo'; })).map(function (a) { return picBtn(a, 'logo'); }).join('') + '</div><h3>Brand graphics</h3><div class="pics">' + Object.keys(B.graphics).map(function (k) { return '<button class="pic" data-gr="' + k + '"><canvas width="220" height="152" data-draw="' + k + '"></canvas>' + B.graphics[k].name + '</button>'; }).join('') + '</div><h3>Icons</h3><div class="pics three">' + Object.keys(B.icons).map(function (k) { return '<button class="pic" data-ic="' + k + '" title="' + B.icons[k][0] + '" aria-label="' + B.icons[k][0] + ' icon"><canvas width="80" height="80" style="width:36px" data-icon="' + k + '"></canvas></button>'; }).join('') + '</div>';
    } else {
      h = '<h2>Shapes</h2><div class="pics"><button class="pic" data-sh="rect"><svg width="60" height="44"><rect x="4" y="6" width="52" height="32" fill="#182857"/></svg>Box</button><button class="pic" data-sh="round"><svg width="60" height="44"><rect x="4" y="6" width="52" height="32" rx="9" fill="#E8EBF3" stroke="#C1C6CB"/></svg>Rounded box</button><button class="pic" data-sh="ellipse"><svg width="60" height="44"><circle cx="30" cy="22" r="18" fill="#799B3E"/></svg>Circle</button><button class="pic" data-sh="line"><svg width="60" height="44"><rect x="4" y="21" width="52" height="3" fill="#182857"/></svg>Line</button></div><h3>QR code</h3><input class="input" id="qrT" placeholder="codebluetechnology.com" aria-label="Link for the QR code"><button class="btn" style="width:100%;margin-top:8px" data-qr>Add QR code</button>';
    }
    P.innerHTML = h;
    P.querySelectorAll('[data-draw]').forEach(function (c) { var g = B.graphics[c.dataset.draw], x = c.getContext('2d'), w = Math.max(.12, g.w) * 612, hh = Math.max(.03, g.h) * 792; if (g.square) w = hh = 60; var s = Math.min(200 / w, 136 / hh); x.translate((220 - w * s) / 2, (152 - hh * s) / 2); x.scale(s, s); R.drawParts(x, { shape: 'graphic', name: c.dataset.draw, w: w, h: hh }); });
    P.querySelectorAll('[data-icon]').forEach(function (c) { var x = c.getContext('2d'); x.scale(80 / 24, 80 / 24); R.drawParts(x, { shape: 'icon', name: c.dataset.icon, w: 24, h: 24 }); });
    (function next() { var im = P.querySelector('img[data-th]:not([src])'); if (im) { var t = T.list.filter(function (x) { return x.id === im.dataset.th; })[0]; R.thumb(t.build()).then(function (u) { im.src = u; next(); }); } })();
  }
  $('panel').addEventListener('input', function (e) { if (e.target.id === 'libQ') { libQ = e.target.value.trim(); $('libList').innerHTML = libList(tab === 'wording' ? 'wording' : 'product'); } });
  $('panel').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return; var d = b.dataset, it = d.id && lib.items.filter(function (i) { return i.id === +d.id; })[0];
    if (d.txt) { var a = d.txt.split(','); addEls([textEl(a[1], a[0], +a[2], a[3] ? { bold: true } : {})]); }
    else if ('list' in d) addEls([textEl('• First point\n• Second point\n• Third point', 'body', 14, { lh: 1.4 })]);
    else if ('ask' in d) askClyde();
    else if (d.use) { var txt = d.use === 'bullets' ? it.bullets.map(function (x) { return '• ' + x; }).join('\n') : it[d.use]; if (d.use === 'title') useText(txt, 'display', 32, { bold: true }); else useText(txt, 'body', 14); }
    else if (d.block) block(lib.items.filter(function (i) { return i.id === +d.block; })[0]);
    else if (d.ed) editLib(lib.items.filter(function (i) { return i.id === +d.ed; })[0]);
    else if (d.new) editLib({ type: d.new, pillar: 'general', title: '', short: '', body: '', bullets: [] });
    else if (d.photo) usePhoto(find(d.photo));
    else if (d.logo) { var l = find(d.logo); R.loadImage(l.src).then(function () { addEls([imageEl(l, { logo: true, fit: 'contain' })]); }); }
    else if (d.up) upload(d.up);
    else if ('frame' in d) { var k = Math.min(doc.w, doc.h) * .45, p = center(k * 1.3, k); addEls([{ type: 'image', src: '', x: p.x, y: p.y, w: k * 1.3, h: k, fit: 'cover', r: 0, fx: .5, fy: .5, rot: 0, op: 1 }]); }
    else if (d.delpic) { if (confirm('Remove this picture from everyone’s library? Designs that already use it keep it.')) U.post('asset_remove', { id: +d.delpic }).then(function () { assets = assets.filter(function (x) { return x.id !== +d.delpic; }); panel(); }).catch(function (x) { U.toast(x.message); }); }
    else if (d.gr) addGraphic(d.gr);
    else if (d.ic) addEls([vecEl('icon', 60, 60, { name: d.ic, fill: C.blue })]);
    else if (d.sh) addEls([d.sh === 'round' ? vecEl('rect', 200, 120, { fill: C.tintblue, r: 10 * unitScale() }) : d.sh === 'line' ? vecEl('line', 220, 3, { fill: C.blue }) : d.sh === 'ellipse' ? vecEl('ellipse', 120, 120, { fill: C.green }) : vecEl('rect', 200, 120, { fill: C.blue })]);
    else if ('qr' in d) { var q = $('qrT').value.trim() || B.contact.web; if (!/^[a-z]+:/i.test(q) && /^[^\s@]+\.[^\s]+$/.test(q)) q = 'https://' + q; addEls([vecEl('qr', 110, 110, { text: q, fill: C.blue })]); }
    else if (d.tpl) insertTemplate(T.list.filter(function (t) { return t.id === d.tpl; })[0]);
  });
  function find(src) { return assets.concat(B.logos, B.builtin).filter(function (a) { return a.src === src; })[0]; }
  function block(it) {
    var k = unitScale(), a = textEl(it.title, 'display', 24, { bold: true, w: 300 }), els = [a], y;
    y = a.y + a.h + 6 * k; var s = textEl(it.body || it.short, 'body', 13.5, { w: 300 }); s.x = a.x; s.y = y; els.push(s); y += s.h + 8 * k;
    if (it.bullets.length) { var l = textEl(it.bullets.map(function (x) { return '• ' + x; }).join('\n'), 'body', 13.5, { w: 300, lh: 1.4 }); l.x = a.x; l.y = y; els.push(l); y += l.h; }
    var over = y - doc.h * .97; if (over > 0) els.forEach(function (e) { e.y = Math.max(0, e.y - over); });
    addEls(els);
  }
  function insertTemplate(t) {
    flush(); var d = fitDoc(t.build(), doc); d.pages.forEach(function (p) { p.els.forEach(R.measure); });
    if (doc.pages.length + d.pages.length > 60) return U.toast('A design can have up to 60 pages.');
    if (doc.pages.length === 1 && !page().els.length) { doc.pages = d.pages; cur = 0; } else { doc.pages.splice.apply(doc.pages, [cur + 1, 0].concat(d.pages)); cur++; }
    pageThumbs = []; record(); loadPage(cur);
  }

  function editLib(it) {
    var prod = it.type === 'product', m = U.modal('<h2>' + (it.id ? 'Edit' : 'Add') + (prod ? ' service or product' : ' wording') + '</h2><p class="note">Everyone at CodeBlue can use this. Add only wording that’s approved for customers.</p><p class="error" hidden></p><div class="two"><label class="field"><span>Name</span><input class="input" id="lT" maxlength="140" value="' + esc(it.title) + '"></label><label class="field"><span>Service area</span><select class="input" id="lP">' + lib.pillars.map(function (p) { return '<option value="' + p.id + '"' + (p.id === it.pillar ? ' selected' : '') + '>' + esc(p.name) + '</option>'; }).join('') + '</select></label></div><label class="field"><span>Short version</span><input class="input" id="lS" maxlength="300" value="' + esc(it.short) + '"></label><label class="field"><span>Full version</span><textarea class="input" id="lB" rows="5" maxlength="4000">' + esc(it.body) + '</textarea></label><label class="field"><span>Bullet points, one per line</span><textarea class="input" id="lL" rows="4">' + esc(it.bullets.join('\n')) + '</textarea></label>' + (it.updated_by_name ? '<p class="note">Last changed by ' + esc(it.updated_by_name) + ', ' + U.when(it.updated_at) + '</p>' : '') + '<div class="modal-acts">' + (it.id ? '<button class="btn danger" id="lD" style="margin-right:auto">Remove</button>' : '') + '<button class="btn" data-close>Cancel</button><button class="btn primary" id="lOk">Save</button></div>');
    var q = function (i) { return m.el.querySelector(i); }, bad = function (e) { q('.error').hidden = false; q('.error').textContent = e.message; };
    q('#lOk').onclick = function () { U.post('library_save', { id: it.id, type: it.type, pillar: q('#lP').value, title: q('#lT').value, short: q('#lS').value, body: q('#lB').value, bullets: q('#lL').value.split('\n').map(function (l) { return l.replace(/^[•\-*]\s*/, ''); }) }).then(function (r) { lib.items = lib.items.filter(function (x) { return x.id !== r.item.id; }).concat([r.item]); m.close(); panel(); U.toast('Saved to the library.'); }).catch(bad); };
    if (it.id) q('#lD').onclick = function () { if (confirm('Remove this from everyone’s library?')) U.post('library_remove', { id: it.id }).then(function () { lib.items = lib.items.filter(function (x) { return x.id !== it.id; }); m.close(); panel(); }).catch(bad); };
  }
  function upload(cat) { var i = document.createElement('input'); i.type = 'file'; i.accept = 'image/png,image/jpeg,image/webp'; i.multiple = true; i.onchange = function () { sendFiles(i.files, cat); }; i.click(); }
  function sendFiles(files, cat, place) {
    var list = Array.prototype.slice.call(files), done = 0, bad = [], first = null;
    return list.reduce(function (p, f) {
      return p.then(function () { U.toast('Uploading ' + (done + 1) + ' of ' + list.length + '…'); var fd = new FormData(); fd.append('file', f); fd.append('category', cat); return U.call(R.API + '?action=asset_upload', { method: 'POST', body: fd }); }).then(function (r) { done++; assets.unshift(r.asset); first = first || r.asset; }, function (e) { done++; bad.push(f.name + ': ' + e.message); });
    }, Promise.resolve()).then(function () { if (['photos', 'brand'].indexOf(tab) >= 0) panel(); U.toast(bad.length ? bad.join(' ') : list.length === 1 ? 'Picture added.' : list.length + ' pictures added.'); if (place && first) return usePhoto(first); });
  }
  ['dragover', 'dragleave', 'drop'].forEach(function (n) { $('stage').addEventListener(n, function (e) { if (!e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') < 0) return; e.preventDefault(); $('stage').classList.toggle('drop', n === 'dragover'); if (n === 'drop') sendFiles(e.dataTransfer.files, 'photo', true); }); });

  // ================= Ask Clyde =================
  function askClyde() {
    var a = active('text'); if (a && a.isEditing) a.exitEditing();
    var i = a ? selIndexes() : null, now = a ? a.text : '';
    var m = U.modal('<h2>Ask Clyde to write</h2><p class="note">Clyde uses CodeBlue’s brand voice and approved service descriptions. Check the facts before you share it.</p><p class="error" hidden></p><label class="field"><span>What do you need?</span><select class="input" id="aK">' + (now ? '<option value="rewrite">Rewrite the selected text</option>' : '') + '<option value="headline">A headline</option><option value="short">A sentence or two</option><option value="paragraph">A paragraph</option><option value="bullets">Bullet points</option></select></label><label class="field"><span>' + (now ? 'What should change?' : 'What is it about?') + '</span><textarea class="input" id="aQ" rows="3" placeholder="' + (now ? 'Shorter, and aimed at dental offices' : 'Security cameras for retail stores') + '"></textarea></label><div id="aO"></div><div class="modal-acts"><button class="btn" data-close>Close</button><button class="btn primary" id="aGo">Write 3 options</button></div>');
    var q = function (s) { return m.el.querySelector(s); }; q('#aQ').focus();
    q('#aGo').onclick = function () {
      var go = this, kind = q('#aK').value; q('.error').hidden = true; go.disabled = true; go.textContent = 'Writing…';
      U.call('/marketing/api/studio-write.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ kind: kind, ask: q('#aQ').value, current: kind === 'rewrite' || now ? now : '', max_chars: kind === 'rewrite' ? Math.max(40, Math.round(now.length * 1.15)) : 0 }) }).then(function (r) {
        q('#aO').innerHTML = '<span class="note">Click one to use it.</span>' + r.options.map(function (o) { return '<button class="answer">' + esc(o) + '</button>'; }).join('');
        q('#aO').onclick = function (e) { var b = e.target.closest('.answer'); if (!b) return; m.close(); var use = function () { if (kind === 'headline') useText(b.textContent, 'display', 34, { bold: true }); else useText(b.textContent, 'body', 14); }; if (i) loadPage(cur, i).then(use); else use(); };
      }).catch(function (e) { q('.error').hidden = false; q('.error').textContent = e.message; }).then(function () { go.disabled = false; go.textContent = 'Write 3 more'; });
    };
  }

  // ================= pages =================
  function pageThumb(i) {
    clearTimeout(pageThumb['t' + i]);
    pageThumb['t' + i] = setTimeout(function () { if (!doc.pages[i]) return; R.pageCanvas(doc, i, Math.min(1, 150 / Math.max(doc.w, doc.h) * 1.6)).then(function (c) { pageThumbs[i] = c.toDataURL('image/jpeg', .8); var im = document.querySelector('.pg[data-p="' + i + '"] img'); if (im) im.src = pageThumbs[i]; }); }, 250);
  }
  function renderPages() {
    var n = doc.pages.length, word = isDeck() ? 'slide' : 'page';
    $('pages').innerHTML = doc.pages.map(function (_, i) { return '<button class="pg' + (i === cur ? ' on' : '') + '" data-p="' + i + '" aria-label="' + word + ' ' + (i + 1) + '"' + (i === cur ? ' aria-current="true"' : '') + '><img alt="" ' + (pageThumbs[i] ? 'src="' + pageThumbs[i] + '"' : '') + '><span>' + (i + 1) + '</span></button>'; }).join('') +
      '<button class="btn small" data-pa="add">' + svg('plus') + 'Add ' + word + '</button><span class="sep"></span><button class="btn quiet small" data-pa="dup">Duplicate</button><button class="btn quiet small" data-pa="left"' + (cur ? '' : ' disabled') + '>Move left</button><button class="btn quiet small" data-pa="right"' + (cur < n - 1 ? '' : ' disabled') + '>Move right</button><button class="btn quiet small danger" data-pa="del"' + (n > 1 ? '' : ' disabled') + '>Delete</button>';
    doc.pages.forEach(function (_, i) { if (!pageThumbs[i]) pageThumb(i); });
    var on = document.querySelector('.pg.on'); if (on) on.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }
  $('pages').onclick = function (e) {
    var b = e.target.closest('button'); if (!b) return; var a = b.dataset.pa; leave();
    if (b.dataset.p != null) return loadPage(+b.dataset.p);
    if ((a === 'add' || a === 'dup') && doc.pages.length >= 60) return U.toast('A design can have up to 60 pages.');
    if (a === 'add') { var fresh = { bg: C.white, els: slideFrame() }; doc.pages.splice(++cur, 0, fresh); }
    if (a === 'dup') { doc.pages.splice(cur + 1, 0, clone(page())); cur++; }
    if (a === 'del') { doc.pages.splice(cur, 1); cur = Math.min(cur, doc.pages.length - 1); }
    if (a === 'left' || a === 'right') { var j = cur + (a === 'left' ? -1 : 1), t = doc.pages[cur]; doc.pages[cur] = doc.pages[j]; doc.pages[j] = t; cur = j; }
    pageThumbs = []; record(); loadPage(cur);
  };
  /** A new slide starts with the corner bands and logo of the nearest content slide. */
  function slideFrame() {
    if (!isDeck()) return [];
    var content = function (p) { return p.els.some(function (e) { return e.name === 'bands-corner' && e.locked; }); };
    var src = content(page()) ? page() : doc.pages.slice(cur).concat(doc.pages).filter(content)[0];
    return src ? src.els.filter(function (e) { return e.logo || (e.shape === 'graphic' && e.locked); }).map(clone) : [];
  }
  function leave() { var o = cv.getActiveObject(); if (o && o.isEditing) o.exitEditing(); flush(); commit(); }
  $('notesText').addEventListener('input', function () { page().notes = this.value; clearTimeout(this.t); this.t = setTimeout(record, 600); markDirty(); });

  // ================= size =================
  /** Refits a design to another size: page-edge graphics stretch with the page, the content keeps its layout. */
  function fitDoc(d, f) {
    var sx = f.w / d.w, sy = f.h / d.h, s = Math.min(sx, sy), b0 = d.bleed || 0, b1 = f.bleed || 0, W = d.w, H = d.h;
    function edge(v, len, k, size0, size1) { return v < 0 ? -b1 : v > size0 ? size1 + b1 : v * k; }
    d.pages.forEach(function (p) {
      var texts = p.els.filter(function (e) { return e.type === 'text'; }), mids = texts.filter(function (e) { return e.align === 'center'; }).length;
      var ax = mids * 2 > texts.length ? .5 : 0;               // centered pages stay centered; the rest keep the left margin
      p.els.forEach(function (e) {
        var full = (e.shape === 'graphic' && !(B.graphics[e.name] || {}).square && e.name !== 'badge' && e.name !== 'rule' && e.name !== 'dots' && e.name !== 'squares') || (e.type === 'vec' && e.shape === 'rect' && e.locked);
        if (full) {
          var x0 = edge(e.x, 0, sx, W, f.w), y0 = edge(e.y, 0, sy, H, f.h), x1 = edge(e.x + e.w, 0, sx, W, f.w), y1 = edge(e.y + e.h, 0, sy, H, f.h);
          e.x = x0; e.y = y0; e.w = x1 - x0; e.h = y1 - y0; return;
        }
        // Everything else scales as one piece, so text stays inside its box and columns stay lined up.
        e.x = e.x * s + (f.w - W * s) * ax; e.y = e.y * s + (f.h - H * s) / 2; e.w *= s; e.h *= s;
        if (e.size) e.size = Math.floor(e.size * s * 100) / 100; if (e.r) e.r *= s; if (e.sw) e.sw *= s;
      });
    });
    d.w = f.w; d.h = f.h; d.unit = f.unit; d.bleed = b1; d.format = f.id || f.format || 'custom'; return d;
  }
  function resize() {
    leave(); var m = U.modal('<h2>Change size</h2><label class="field"><span>Standard sizes</span><select class="input" id="std"><option value="">Custom size</option>' + B.formats.map(function (f) { return '<option value="' + f.id + '"' + (f.id === doc.format ? ' selected' : '') + '>' + esc(f.name) + ' (' + U.sizeText(f) + ')</option>'; }).join('') + '</select></label><div id="szBox"' + (B.format(doc.format) ? ' hidden' : '') + '>' + U.sizeFields(doc) + '</div><p class="note">Everything is refitted to the new size. Check the layout afterward, especially if the shape is very different.</p><div class="modal-acts"><button class="btn" data-close>Cancel</button><button class="btn" id="rHere">Change this design</button><button class="btn primary" id="rCopy">Make a copy in this size</button></div>');
    var read = U.wireSize(m.el, doc.unit), std = m.el.querySelector('#std'), size = function () { return std.value ? B.format(std.value) : read(); };
    std.onchange = function () { m.el.querySelector('#szBox').hidden = !!std.value; };
    m.el.querySelector('#rHere').onclick = function () { var f = size(); if (!f) return; m.close(); fitDoc(doc, f); doc.pages.forEach(function (p) { p.els.forEach(R.measure); }); pageThumbs = []; record(); loadPage(cur).then(function () { fit(); topBar(); }); };
    m.el.querySelector('#rCopy').onclick = function () { var f = size(); if (!f) return; var d = fitDoc(clone(doc), f); d.pages.forEach(function (p) { p.els.forEach(R.measure); }); saveNow().then(function () { return copyAs(meta.title + ' (' + (f.name || U.sizeText(f)) + ')', 'design', d); }).catch(function (e) { U.toast(e.message); }); };
  }

  // ================= export =================
  var scripts = {};
  function need(src) { return scripts[src] = scripts[src] || new Promise(function (res, rej) { var s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = function () { delete scripts[src]; rej(new Error('The export tool could not be loaded. Check your connection.')); }; document.head.appendChild(s); }); }
  function fileName(ext) { return (meta.title.replace(/[\\/:*?"<>|&#%{}~]+/g, ' ').replace(/\s+/g, ' ').trim() || 'CodeBlue design').slice(0, 90) + '.' + ext; }
  function build(kind, pages) {
    var opts = { pages: pages, title: meta.title };
    if (kind === 'print' || kind === 'pdf') return need('vendor/jspdf.umd.min.js?v=4').then(function () { opts.print = kind === 'print'; return R.toPdf(doc, opts); }).then(function (b) { return [{ blob: b, name: fileName('pdf') }]; });
    if (kind === 'pptx') return need('vendor/pptxgen.bundle.js?v=4').then(function () { return R.toPptx(doc, opts); }).then(function (b) { return [{ blob: b, name: fileName('pptx') }]; });
    var px = doc.unit === 'px' ? 1 : Math.min(300 / 72, 7000 / Math.max(doc.w, doc.h)), out = [];
    return pages.reduce(function (p, i) { return p.then(function () { return R.pageCanvas(doc, i, px); }).then(function (c) { return new Promise(function (r) { c.toBlob(r, kind === 'jpg' ? 'image/jpeg' : 'image/png', .92); }); }).then(function (b) { if (!b) throw new Error('This picture is too large for the browser. Try a PDF.'); var n = fileName(kind); if (pages.length > 1) n = n.replace(/(\.\w+)$/, ' ' + (i + 1) + '$1'); out.push({ blob: b, name: n }); }); }, Promise.resolve()).then(function () { return out; });
  }
  function exportBox() {
    leave(); var deck = isDeck(), px = doc.unit === 'px', issues = R.review(doc), n = doc.pages.length;
    var kinds = [['pptx', 'PowerPoint', 'Text and shapes stay editable. Uses standard Office fonts so it looks right on any computer.'], ['print', 'PDF for a print shop', 'With crop marks' + (doc.bleed ? ' and 1/8 inch bleed.' : '. This design has no bleed.')], ['pdf', 'PDF to email or print here', 'Trimmed to size, sharp text.'], ['png', 'PNG picture', px ? 'Best for social posts.' : 'High resolution.'], ['jpg', 'JPG picture', 'Smaller file.']];
    var first = deck ? 'pptx' : px ? 'png' : 'print'; if (px || deck) kinds = kinds.filter(function (k) { return k[0] !== 'print'; }); kinds.sort(function (a, b) { return (b[0] === first) - (a[0] === first); }); if (!deck) kinds.sort(function (a, b) { return (a[0] === 'pptx') - (b[0] === 'pptx'); });
    var m = U.modal('<h2>Export</h2>' + (issues.length ? '<div class="checks"><b>' + (issues.length === 1 ? 'One thing to check' : issues.length + ' things to check') + '</b>' + issues.slice(0, 8).map(function (x, i) { return '<button data-is="' + i + '">' + (n > 1 ? (deck ? 'Slide ' : 'Page ') + (x.page + 1) + ': ' : '') + esc(x.msg) + '</button>'; }).join('') + (issues.length > 8 ? '<span>and ' + (issues.length - 8) + ' more</span>' : '') + '</div>' : '<div class="checks ok">No problems found with blanks, page edges, contrast or picture quality.</div>') +
      '<p class="error" hidden></p><div class="opts">' + kinds.map(function (k) { return '<label class="opt"><input type="radio" name="xk" value="' + k[0] + '"' + (k[0] === first ? ' checked' : '') + '><span><b>' + k[1] + '</b><small>' + k[2] + '</small></span></label>'; }).join('') + '</div>' + (n > 1 ? '<label class="field"><span>' + (deck ? 'Slides' : 'Pages') + '</span><select class="input" id="xP"><option value="all">All ' + n + '</option><option value="one">Only ' + (deck ? 'slide ' : 'page ') + (cur + 1) + '</option></select></label>' : '') +
      '<div class="modal-acts"><button class="btn" data-close>Close</button><button class="btn" id="xS">Save to Marketing files</button><button class="btn primary" id="xD">Download</button></div>');
    var q = function (s) { return m.el.querySelector(s); };
    m.el.addEventListener('click', function (e) { var b = e.target.closest('[data-is]'); if (b) { var x = issues[+b.dataset.is]; m.close(); loadPage(x.page, [x.el]); } });
    function run(btn, fn) {
      var label = btn.textContent, pages = q('#xP') && q('#xP').value === 'one' ? [cur] : doc.pages.map(function (_, i) { return i; }); btn.disabled = true; btn.textContent = 'Preparing…'; q('.error').hidden = true;
      build(q('[name=xk]:checked').value, pages).then(fn).catch(function (e) { q('.error').hidden = false; q('.error').textContent = e.message || 'The export failed.'; }).then(function () { btn.disabled = false; btn.textContent = label; });
    }
    q('#xD').onclick = function () { run(this, function (files) { files.forEach(function (f, i) { setTimeout(function () { var a = document.createElement('a'); a.href = URL.createObjectURL(f.blob); a.download = f.name; a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000); }, i * 350); }); }); };
    q('#xS').onclick = function () { run(this, function (files) { m.close(); return saveFiles(files); }); };
  }
  function saveFiles(files) {
    return U.call('/marketing/api/folders.php?action=list').then(function (r) {
      var kids = function (p) { return r.folders.filter(function (f) { return f.parent_id === p; }).sort(function (a, b) { return a.name.localeCompare(b.name); }); }, opts = '';
      (function walk(p, d) { kids(p).forEach(function (f) { opts += '<option value="' + f.id + '">' + '\u00a0\u00a0\u00a0'.repeat(d) + esc(f.name) + '</option>'; walk(f.id, d + 1); }); })(null, 0);
      var big = files.some(function (f) { return f.blob.size > 3 * 1048576; });
      var m = U.modal('<h2>Save to Marketing files</h2><p class="error" hidden></p><label class="field"><span>Folder</span><select class="input" id="fF">' + opts + '</select></label><p class="note">' + esc(files.map(function (f) { return f.name; }).join(', ')) + '<br>From there it can be emailed to a customer contact' + (big ? '. This file is over 3 MB, so it can be downloaded but not emailed from Marketing' : '') + '.</p><div class="modal-acts"><button class="btn" data-close>Cancel</button><button class="btn primary" id="fOk">Save</button></div>');
      m.el.querySelector('#fOk').onclick = function () {
        var b = this; b.disabled = true;
        files.reduce(function (p, f) { return p.then(function () { var fd = new FormData(); fd.append('folder_id', m.el.querySelector('#fF').value); fd.append('file', f.blob, f.name); return U.call('/marketing/api/documents.php?action=upload', { method: 'POST', body: fd }); }); }, Promise.resolve()).then(function () { m.close(); U.toast('Saved to Marketing files.'); }).catch(function (e) { b.disabled = false; var er = m.el.querySelector('.error'); er.hidden = false; er.textContent = e.message; });
      };
    });
  }

  // ================= versions, templates =================
  function versions() {
    saveNow().then(function () { return U.get('versions', { id: designId }); }).then(function (r) {
      var m = U.modal('<h2>Earlier versions</h2>' + (r.versions.length ? '<p class="note">Opening one replaces what’s on screen. Your current version is kept in this list.</p><div class="opts">' + r.versions.map(function (v) { return '<button class="answer" data-v="' + v.id + '" style="margin:0">' + esc(U.when(v.saved_at)) + '<br><small class="muted">' + esc(v.saved_by_name) + '</small></button>'; }).join('') + '</div>' : '<p>No earlier versions yet. Studio keeps one about every five minutes while you work.</p>') + '<div class="modal-acts"><button class="btn" data-close>Close</button></div>');
      m.el.addEventListener('click', function (e) { var b = e.target.closest('[data-v]'); if (b) U.get('version', { id: b.dataset.v }).then(function (x) { m.close(); doc = x.doc; pageThumbs = []; record(); return loadPage(0).then(function () { fit(); topBar(); dirty = true; return save({ version: true }); }); }).then(function () { U.toast('Earlier version restored.'); }).catch(function (x) { U.toast(x.message); }); });
    }).catch(function (e) { U.toast(e.message); });
  }
  function asTemplate() {
    leave(); var m = U.modal('<h2>Save as a team template</h2><p class="note">Everyone at CodeBlue will see it under Team templates and start from their own copy.</p><label class="field"><span>Template name</span><input class="input" id="tN" maxlength="140" value="' + esc(meta.title) + '"></label><div class="modal-acts"><button class="btn" data-close>Cancel</button><button class="btn primary" id="tOk">Save template</button></div>');
    m.el.querySelector('#tOk').onclick = function () { this.disabled = true; copyAs(m.el.querySelector('#tN').value, 'template').then(function (r) { m.close(); if (r) U.toast('Template saved.'); }); };
  }

  // ================= top bar and keys =================
  function topBar() {
    $('top').innerHTML = '<a class="ico" href="/marketing/studio/" title="All designs" aria-label="All designs">' + svg('back') + '</a><input class="title" id="title" aria-label="Design name" maxlength="140" value="' + esc(meta.title) + '">' + (meta.kind === 'template' ? '<span class="chip" style="cursor:default">Team template</span>' : '') + '<span class="save" id="saveState" role="status">Saved</span>' + ico('undo', 'undo', 'Undo (Ctrl+Z)') + ico('redo', 'redo', 'Redo (Ctrl+Y)') + '<span class="sp"></span>' +
      '<select class="btn quiet small" id="zoomSel" aria-label="Zoom"><option></option><option value="fit">Fit page</option>' + [50, 75, 100, 150, 200, 300].map(function (z) { return '<option value="' + z / 100 + '">' + z + '%</option>'; }).join('') + '</select><button class="btn quiet small" data-a="size">' + esc(U.sizeText(doc)) + '</button>' + (doc.bleed || R.foldsFor(doc, 0) ? '<button class="btn quiet small wide" data-a="guides" aria-pressed="' + showGuides + '">' + (showGuides ? 'Hide' : 'Show') + ' print guides</button>' : '') + '<button class="btn quiet small wide" data-a="versions">Versions</button>' + (meta.kind === 'template' ? '' : '<button class="btn quiet small wide" data-a="template">Save as template</button>') + '<button class="btn primary" data-a="export">Export</button>';
    topState(); setZoom(zoom);
    $('title').onchange = function () { U.post('rename', { id: designId, title: this.value }).then(function (r) { meta.title = r.title; $('title').value = r.title; document.title = r.title + ' — Design Studio'; }).catch(function (e) { U.toast(e.message); }); };
    $('title').onkeydown = function (e) { if (e.key === 'Enter') this.blur(); };
    $('zoomSel').onchange = function () { if (this.value === 'fit') fit(); else setZoom(+this.value); };
  }
  function topState() { var u = document.querySelector('[data-a=undo]'), r = document.querySelector('[data-a=redo]'); if (u) { u.disabled = hi <= 0; r.disabled = hi >= hist.length - 1; } }
  $('top').addEventListener('click', function (e) {
    if (e.target.id === 'saveState' && stopped) return conflict('Someone saved a newer copy of this design.');
    var b = e.target.closest('[data-a]'); if (!b) return;
    ({ undo: function () { travel(-1); }, redo: function () { travel(1); }, size: resize, versions: versions, template: asTemplate, export: exportBox, guides: function () { showGuides = !showGuides; topBar(); status(dirty ? 'Saving…' : 'Saved'); cv.requestRenderAll(); } })[b.dataset.a]();
  });
  document.addEventListener('keydown', function (e) {
    if (!doc || document.querySelector('.shade')) return;
    var t = e.target, o = cv.getActiveObject(), typing = o && o.isEditing, field = /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) && !typing, mod = e.ctrlKey || e.metaKey, k = e.key.toLowerCase();
    if (mod && k === 's') { e.preventDefault(); saveNow().catch(function () {}); return; }
    if (field) return;
    if (mod && k === 'b' && o) { e.preventDefault(); toggleBold(); return; }
    if (typing) return;
    if (mod && k === 'z') { e.preventDefault(); travel(e.shiftKey ? 1 : -1); }
    else if (mod && k === 'y') { e.preventDefault(); travel(1); }
    else if (mod && k === 'c' && o) copySel();
    else if (mod && k === 'x' && o) { copySel(); removeSel(); }
    else if (mod && k === 'v') { e.preventDefault(); paste(true); }
    else if (mod && k === 'd' && o) { e.preventDefault(); copySel(); paste(true); }
    else if (mod && k === 'a') { e.preventDefault(); loadPage(cur, page().els.map(function (_, i) { return i; })); }
    else if ((k === 'delete' || k === 'backspace') && o) { e.preventDefault(); removeSel(); }
    else if (k === 'escape') { closePop(); cv.discardActiveObject(); cv.requestRenderAll(); }
    else if (k.indexOf('arrow') === 0 && o) { e.preventDefault(); var d = (e.shiftKey ? 10 : 1) * unitScale(); o.set({ left: o.left + (k === 'arrowleft' ? -d : k === 'arrowright' ? d : 0), top: o.top + (k === 'arrowup' ? -d : k === 'arrowdown' ? d : 0) }); o.setCoords(); cv.requestRenderAll(); queueCommit(); }
  });
  $('stage').addEventListener('mousedown', function (e) { if (e.target === this || e.target.classList.contains('stage-in')) { cv.discardActiveObject(); cv.requestRenderAll(); } });
  $('stage').addEventListener('wheel', function (e) { if (e.ctrlKey || e.metaKey) { e.preventDefault(); setZoom(zoom * (e.deltaY < 0 ? 1.12 : 1 / 1.12)); } }, { passive: false });

  // ================= start =================
  if (!designId) { location.replace('/marketing/studio/'); return; }
  Promise.all([U.get('get', { id: designId }), U.get('library'), U.get('assets'), R.loadFonts()]).then(function (r) {
    meta = r[0].design; doc = meta.doc; delete meta.doc; lib = { items: r[1].items, pillars: r[1].pillars }; assets = r[2].assets;
    document.title = meta.title + ' — Design Studio';
    setupCanvas(); topBar(); setTab(doc.pages[0].els.length ? 'wording' : 'templates');
    return loadPage(0).then(function () { fit(); page().els = cv.getObjects().map(function (o) { return R.fromFabric(o); }); hist = [JSON.stringify({ doc: doc, cur: 0 })]; hi = 0; topState(); });
  }).catch(function (e) { $('stage').innerHTML = '<div class="empty"><p class="error">' + esc(e.message) + '</p><a class="btn" href="/marketing/studio/">Back to designs</a></div>'; });
  window.STUDIO_EDITOR = { get doc() { return doc; }, get canvas() { return cv; }, get page() { return cur; } };   // for tests and support
})();
