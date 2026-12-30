/*
 * marketing/studio/render.js -- turns a saved design into something you can
 * see or send (added 2026-12-30).
 *
 * A design is { format, w, h, unit, bleed, pages: [{ bg, els: [...] }] }.
 * Each element is a plain object in page units with its unrotated box
 * (x, y, w, h) and a rotation about its center:
 *   text  { text, font, size, color, align, lh, track, bold, runs }
 *   image { src, fit: cover|contain, r, fx, fy, iw, ih, logo }
 *   vec   { shape: rect|ellipse|line|graphic|icon|qr, name, fill, stroke, sw, r, text }
 *
 * The same description feeds four outputs: the editor (Fabric objects), PNG
 * and JPG, PDF (real text and vector shapes, bleed and crop marks), and
 * PowerPoint (native text boxes and shapes, so slides stay editable).
 */
(function () {
  'use strict';
  var B = window.STUDIO_BRAND, F = window.fabric;
  var API = '/marketing/api/studio.php';

  // ---- pictures --------------------------------------------------------------
  var images = {};   // src -> HTMLImageElement once loaded
  var loading = {};
  function urlFor(src, thumb) {
    var m = /^asset:(\d+)$/.exec(src || '');
    return m ? API + '?action=asset&id=' + m[1] + (thumb ? '&thumb=1' : '') : src;
  }
  function loadImage(src) {
    if (!src) return Promise.resolve(null);
    if (images[src]) return Promise.resolve(images[src]);
    if (!loading[src]) {
      loading[src] = new Promise(function (res) {
        var im = new Image();
        im.onload = function () { images[src] = im; delete loading[src]; res(im); };
        im.onerror = function () { delete loading[src]; res(null); };
        im.src = urlFor(src);
      });
    }
    return loading[src];
  }
  function loadFonts() {
    return Promise.all(['400 20px "CB Display"', '700 20px "CB Display"', '400 20px "CB Heading"', '400 20px "CB Body"', '700 20px "CB Body"']
      .map(function (f) { return document.fonts.load(f); }));
  }
  function loadPage(page) {
    return Promise.all(page.els.filter(function (e) { return e.type === 'image' && e.src; }).map(function (e) { return loadImage(e.src); }));
  }

  /** Where a picture lands inside its frame: source crop and destination rectangle. */
  function placeImage(el, im) {
    var iw = im.naturalWidth, ih = im.naturalHeight;
    if (el.fit === 'contain') {
      var s = Math.min(el.w / iw, el.h / ih), dw = iw * s, dh = ih * s;
      return { sx: 0, sy: 0, sw: iw, sh: ih, dx: (el.w - dw) / 2, dy: (el.h - dh) / 2, dw: dw, dh: dh };
    }
    var k = Math.max(el.w / iw, el.h / ih), sw = el.w / k, sh = el.h / k;
    return { sx: (iw - sw) * (el.fx == null ? .5 : el.fx), sy: (ih - sh) * (el.fy == null ? .5 : el.fy), sw: sw, sh: sh, dx: 0, dy: 0, dw: el.w, dh: el.h };
  }

  // ---- drawing to a canvas -----------------------------------------------------
  function tracePath(ctx, d) {
    ctx.beginPath();
    d.forEach(function (c) {
      if (c[0] === 'M') ctx.moveTo(c[1], c[2]);
      else if (c[0] === 'L') ctx.lineTo(c[1], c[2]);
      else if (c[0] === 'C') ctx.bezierCurveTo(c[1], c[2], c[3], c[4], c[5], c[6]);
      else ctx.closePath();
    });
  }
  function drawParts(ctx, el) {
    B.parts(el).forEach(function (p) {
      tracePath(ctx, p.d);
      if (p.fill) { ctx.fillStyle = p.fill; ctx.fill(); }
      if (p.stroke && p.sw) { ctx.strokeStyle = p.stroke; ctx.lineWidth = p.sw; ctx.lineJoin = 'round'; ctx.lineCap = 'round'; ctx.stroke(); }
    });
  }
  function drawImageEl(ctx, el) {
    var im = images[el.src];
    ctx.save();
    if (el.r) { tracePath(ctx, B.parts({ shape: 'rect', w: el.w, h: el.h, r: el.r })[0].d); ctx.clip(); }
    if (im) {
      var p = placeImage(el, im);
      ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(im, p.sx, p.sy, p.sw, p.sh, p.dx, p.dy, p.dw, p.dh);
    } else {
      ctx.fillStyle = B.C.tintblue; ctx.fillRect(0, 0, el.w, el.h);
      var s = Math.min(el.w, el.h) * .3;
      ctx.translate((el.w - s) / 2, (el.h - s) / 2);
      ctx.strokeStyle = '#8FA9C2'; ctx.lineWidth = s * .05; ctx.lineJoin = 'round';
      ctx.strokeRect(0, s * .12, s, s * .76);
      ctx.beginPath(); ctx.moveTo(0, s * .75); ctx.lineTo(s * .33, s * .45); ctx.lineTo(s * .55, s * .66); ctx.lineTo(s * .72, s * .52); ctx.lineTo(s, s * .78); ctx.stroke();
      ctx.beginPath(); ctx.arc(s * .7, s * .32, s * .07, 0, 7); ctx.stroke();
    }
    ctx.restore();
  }

  // ---- Fabric objects ------------------------------------------------------------
  class StudioBox extends F.FabricObject {
    static type = 'StudioBox';
    constructor(el) {
      super({ width: el.w, height: el.h, strokeWidth: 0, objectCaching: false });
      this.el = el;
    }
    _render(ctx) {
      var el = Object.assign({}, this.el, { w: this.width, h: this.height });
      ctx.translate(-this.width / 2, -this.height / 2);
      if (el.type === 'image') drawImageEl(ctx, el); else drawParts(ctx, el);
    }
  }

  function textOptions(el) {
    var f = B.fonts[el.font] || B.fonts.body;
    return { width: el.w, fontFamily: f.css, fontSize: el.size, fill: el.color, textAlign: el.align || 'left', lineHeight: el.lh || 1.2,
      charSpacing: el.track || 0, fontWeight: el.bold && f.bold ? 'bold' : 'normal', strokeWidth: 0, objectCaching: false };
  }
  function applyRuns(tb, el) {
    if (!el.runs || !(B.fonts[el.font] || {}).bold) return;
    el.runs.forEach(function (r) { tb.setSelectionStyles({ fontWeight: 'bold' }, r[0], Math.min(r[1], tb.text.length)); });
    tb.initDimensions();
  }
  function toFabric(el) {
    var o;
    if (el.type === 'text') {
      o = new F.Textbox(el.text, textOptions(el));
      o.el = el;
      applyRuns(o, el);
    } else {
      o = new StudioBox(el);
    }
    o.set({ originX: 'left', originY: 'top', left: el.x, top: el.y, opacity: el.op == null ? 1 : el.op });
    if (el.rot) { o.centeredRotation = true; o.rotate(el.rot); }
    o.setCoords();
    return o;
  }
  function r3(n) { return Math.round(n * 1000) / 1000; }   // same precision the server keeps, so reading a page back never looks like an edit
  /** Reads an edited Fabric object back into a plain element. */
  function fromFabric(o) {
    // Absolute position even while part of a multi-selection.
    var el = Object.assign({}, o.el), q = F.util.qrDecompose(o.calcTransformMatrix());
    var w = o.width * Math.abs(q.scaleX), h = o.height * Math.abs(q.scaleY);
    if (el.type === 'text') {
      el.text = o.text;
      el.size = Math.round(o.fontSize * Math.abs(q.scaleY) * 100) / 100;
      delete el.runs;
      var runs = [], from = -1, base = o.fontWeight === 'bold';
      if (!base) {
        for (var i = 0; i <= o.text.length; i++) {
          var b = i < o.text.length && (o.getSelectionStyles(i, i + 1)[0] || {}).fontWeight === 'bold';
          if (b && from < 0) from = i;
          if (!b && from >= 0) { runs.push([from, i]); from = -1; }
        }
      }
      if (runs.length) el.runs = runs;
    }
    el.w = r3(w); el.h = r3(h); el.x = r3(q.translateX - w / 2); el.y = r3(q.translateY - h / 2);
    el.rot = Math.round(((q.angle % 360) + 360) % 360 * 100) / 100;
    return el;
  }

  /** The real height of a text element (it grows with its words). */
  function measure(el) {
    if (el.type !== 'text') return el;
    var tb = new F.Textbox(el.text, textOptions(el)); applyRuns(tb, el);
    el.h = tb.height; el.w = Math.max(el.w, tb.width);
    return el;
  }

  // ---- PNG / JPG ---------------------------------------------------------------
  function pageCanvas(doc, i, scale) {
    var page = doc.pages[i];
    return Promise.all([loadFonts(), loadPage(page)]).then(function () {
      var sc = new F.StaticCanvas(null, { width: doc.w, height: doc.h, backgroundColor: page.bg || '#FFFFFF', renderOnAddRemove: false, enableRetinaScaling: false });
      page.els.forEach(function (e) { if (e.type !== 'image' || e.src) sc.add(toFabric(e)); });
      var c = sc.toCanvasElement(scale);
      sc.dispose();
      return c;
    });
  }
  function thumb(doc) {
    return pageCanvas(doc, 0, Math.min(1, 420 / Math.max(doc.w, doc.h))).then(function (c) { return c.toDataURL('image/jpeg', .82); });
  }

  // ---- text layout shared by PDF ---------------------------------------------------
  function layout(el) {
    var tb = new F.Textbox(el.text, textOptions(el)); applyRuns(tb, el);
    var y = 0, out = [];
    for (var i = 0; i < tb._textLines.length; i++) {
      var hl = tb.getHeightOfLine(i), chars = tb._textLines[i], bounds = tb.__charBounds[i] || [], left = tb._getLineLeftOffset(i);
      if (!bounds.length) { tb.getLineWidth(i); bounds = tb.__charBounds[i] || []; }
      var base = y + hl / tb.lineHeight - el.size * tb._fontSizeFraction, seg = null;
      for (var j = 0; j < chars.length; j++) {
        var bold = tb.getValueOfPropertyAt(i, j, 'fontWeight') === 'bold', b = bounds[j];
        if (!seg || seg.bold !== bold) { seg = { text: '', bold: bold, x: left + b.left, y: base, w: 0 }; out.push(seg); }
        seg.text += chars[j]; seg.w = left + b.left + b.kernedWidth - seg.x;
      }
      y += hl;
    }
    return out.filter(function (s) { return s.text.trim(); });
  }

  // ---- PDF -----------------------------------------------------------------------
  var fontData = null;
  function pdfFonts() {
    if (fontData) return Promise.resolve(fontData);
    var list = [['display', '400', 'normal'], ['display', '700', 'bold'], ['heading', '400', 'normal'], ['body', '400', 'normal'], ['body', '700', 'bold']];
    return Promise.all(list.map(function (f) {
      return fetch('/marketing/studio/fonts/' + f[0] + '-' + f[1] + '.ttf').then(function (r) {
        if (!r.ok) throw new Error('A brand font could not be loaded.');
        return r.arrayBuffer();
      }).then(function (buf) {
        var s = '', u = new Uint8Array(buf);
        for (var i = 0; i < u.length; i += 8192) s += String.fromCharCode.apply(null, u.subarray(i, i + 8192));
        return { font: f[0], style: f[2], file: f[0] + f[1] + '.ttf', data: btoa(s) };
      });
    })).then(function (r) { fontData = r; return r; });
  }
  function hasAlpha(ctx, w, h) {
    var d = ctx.getImageData(0, 0, w, h).data;
    for (var i = 3; i < d.length; i += 4 * 7) if (d[i] < 250) return true;
    return false;
  }
  /** The visible part of a picture, resampled to at most `ppu` pixels per page unit. */
  function croppedImage(el, ppu, rounded) {
    var im = images[el.src]; if (!im) return null;
    var p = placeImage(el, im), s = Math.min(ppu, p.sw / p.dw), c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(p.dw * s)); c.height = Math.max(1, Math.round(p.dh * s));
    var ctx = c.getContext('2d'); ctx.imageSmoothingQuality = 'high';
    if (rounded && el.r) { ctx.save(); ctx.scale(c.width / p.dw, c.height / p.dh); tracePath(ctx, B.parts({ shape: 'rect', w: p.dw, h: p.dh, r: el.r })[0].d); ctx.restore(); ctx.clip(); }
    ctx.drawImage(im, p.sx, p.sy, p.sw, p.sh, 0, 0, c.width, c.height);
    var alpha = hasAlpha(ctx, c.width, c.height);
    return { data: c.toDataURL(alpha ? 'image/png' : 'image/jpeg', .92), type: alpha ? 'PNG' : 'JPEG', dx: p.dx, dy: p.dy, dw: p.dw, dh: p.dh };
  }

  /** opts: { pages: [indexes], print: true for bleed and crop marks } */
  function toPdf(doc, opts) {
    opts = opts || {};
    var idx = opts.pages || doc.pages.map(function (_, i) { return i; });
    var k = doc.unit === 'px' ? .75 : 1;                       // px designs: 96 px = 72 pt
    var bleed = opts.print ? doc.bleed || 0 : 0, slug = opts.print ? 20 : 0, off = bleed + slug;
    var PW = doc.w * k + off * 2, PH = doc.h * k + off * 2, pdf;
    return Promise.all([pdfFonts(), loadFonts()].concat(idx.map(function (i) { return loadPage(doc.pages[i]); }))).then(function (r) {
      pdf = new window.jspdf.jsPDF({ unit: 'pt', format: [PW, PH], orientation: PW > PH ? 'l' : 'p', compress: true, putOnlyUsedFonts: true });
      pdf.setProperties({ title: opts.title || 'CodeBlue Technology', author: 'CodeBlue Technology' });
      r[0].forEach(function (f) { pdf.addFileToVFS(f.file, f.data); pdf.addFont(f.file, f.font, f.style); });
      idx.forEach(function (pi, n) {
        if (n) pdf.addPage([PW, PH], PW > PH ? 'l' : 'p');
        if (opts.print) {
          var ctx = pdf.internal.getCurrentPageInfo().pageContext;
          ctx.trimBox = { bottomLeftX: off, bottomLeftY: off, topRightX: PW - off, topRightY: PH - off };
          ctx.bleedBox = { bottomLeftX: slug, bottomLeftY: slug, topRightX: PW - slug, topRightY: PH - slug };
        }
        pdf.saveGraphicsState();
        if (off) { pathTo(pdf, B.parts({ shape: 'rect', w: PW - 2 * slug, h: PH - 2 * slug })[0].d, slug, slug, 1); pdf.clip(); pdf.discardPath(); }
        pdf.setFillColor(doc.pages[pi].bg || '#FFFFFF');
        pdf.rect(slug, slug, PW - 2 * slug, PH - 2 * slug, 'F');
        doc.pages[pi].els.forEach(function (el) { pdfElement(pdf, el, off, k, PH); });
        pdf.restoreGraphicsState();
        if (opts.print) cropMarks(pdf, PW, PH, off, slug, foldsFor(doc, pi), doc.w * k);
      });
      return tidyPdf(pdf.output('arraybuffer'));
    });
  }
  /** jsPDF names its font character set "Identity-H"; the standard name is "Identity". Same length, so the file's offsets stay right. */
  function tidyPdf(buf) {
    var u = new Uint8Array(buf), from = '(Identity-H)', to = '(Identity)  ';
    for (var i = 0; i < u.length - from.length; i++) {
      if (u[i] !== 40 || u[i + 1] !== 73) continue;
      for (var j = 0; j < from.length && u[i + j] === from.charCodeAt(j); j++);
      if (j === from.length) for (j = 0; j < to.length; j++) u[i + j] = to.charCodeAt(j);
    }
    return new Blob([u], { type: 'application/pdf' });
  }
  function pathTo(pdf, d, ox, oy, k) {
    d.forEach(function (c) {
      if (c[0] === 'M') pdf.moveTo(ox + c[1] * k, oy + c[2] * k);
      else if (c[0] === 'L') pdf.lineTo(ox + c[1] * k, oy + c[2] * k);
      else if (c[0] === 'C') pdf.curveTo(ox + c[1] * k, oy + c[2] * k, ox + c[3] * k, oy + c[4] * k, ox + c[5] * k, oy + c[6] * k);
      else pdf.close();
    });
  }
  function pdfElement(pdf, el, off, k, PH) {
    var ox = off + el.x * k, oy = off + el.y * k;
    pdf.saveGraphicsState();
    if (el.rot) {
      var a = -el.rot * Math.PI / 180, cx = ox + el.w * k / 2, cy = PH - (oy + el.h * k / 2), c = Math.cos(a), s = Math.sin(a);
      pdf.setCurrentTransformationMatrix(pdf.Matrix(c, s, -s, c, cx - c * cx + s * cy, cy - s * cx - c * cy));
    }
    if (el.op != null && el.op < 1) pdf.setGState(new pdf.GState({ opacity: el.op, 'stroke-opacity': el.op }));
    if (el.type === 'vec') {
      B.parts(el).forEach(function (p) {
        pathTo(pdf, p.d, ox, oy, k);
        if (p.fill) pdf.setFillColor(p.fill);
        if (p.stroke && p.sw) { pdf.setDrawColor(p.stroke); pdf.setLineWidth(p.sw * k); pdf.setLineJoin('round'); pdf.setLineCap('round'); }
        if (p.fill && p.stroke && p.sw) pdf.fillStroke(); else if (p.fill) pdf.fill(); else if (p.stroke && p.sw) pdf.stroke(); else pdf.discardPath();
      });
    } else if (el.type === 'image') {
      var im = croppedImage(el, 300 / 72 * k, false);
      if (im) {
        if (el.r) { pathTo(pdf, B.parts({ shape: 'rect', w: el.w, h: el.h, r: el.r })[0].d, ox, oy, k); pdf.clip(); pdf.discardPath(); }
        pdf.addImage(im.data, im.type, ox + im.dx * k, oy + im.dy * k, im.dw * k, im.dh * k, undefined, 'FAST');
      }
    } else {
      pdf.setFontSize(el.size * k); pdf.setTextColor(el.color);
      layout(el).forEach(function (s) {
        pdf.setFont(el.font, s.bold && B.fonts[el.font].bold ? 'bold' : 'normal');
        var text = s.text.replace(/\s+$/, ''), full = s.text.length, nat = pdf.getTextWidth(s.text);
        pdf.text(text, ox + s.x * k, oy + s.y * k, { charSpace: (s.w * k - nat) / full, baseline: 'alphabetic' });
      });
    }
    pdf.restoreGraphicsState();
  }
  /** Tri-fold lines. Page 1 is the outside, so its folds mirror page 2's and the tuck-in panel lands on the same flap. */
  function foldsFor(doc, i) {
    var f = (B.format(doc.format) || {}).folds;
    return f ? f.map(function (v) { return i % 2 ? v : 1 - v; }) : null;
  }
  function cropMarks(pdf, PW, PH, off, slug, folds, tw) {
    pdf.setDrawColor('#000000'); pdf.setLineWidth(.25);
    var L = slug - 5;
    [off, PW - off].forEach(function (x) { pdf.line(x, 0, x, L); pdf.line(x, PH - L, x, PH); });
    [off, PH - off].forEach(function (y) { pdf.line(0, y, L, y); pdf.line(PW - L, y, PW, y); });
    if (folds) {
      pdf.setLineDashPattern([2, 2], 0);
      folds.forEach(function (f) { var x = off + f * tw; pdf.line(x, 0, x, L); pdf.line(x, PH - L, x, PH); });
      pdf.setLineDashPattern([], 0);
    }
  }

  // ---- PowerPoint ------------------------------------------------------------------
  function toPptx(doc, opts) {
    opts = opts || {};
    var U = doc.unit === 'px' ? 96 : 72, k = doc.unit === 'px' ? .75 : 1;
    var idx = opts.pages || doc.pages.map(function (_, i) { return i; });
    return Promise.all([loadFonts()].concat(idx.map(function (i) { return loadPage(doc.pages[i]); }))).then(function () {
      var P = new window.PptxGenJS();
      P.defineLayout({ name: 'CB', width: doc.w / U, height: doc.h / U }); P.layout = 'CB';
      P.company = 'CodeBlue Technology'; P.title = opts.title || 'CodeBlue Technology';
      P.theme = { headFontFace: B.fonts.display.pptx, bodyFontFace: B.fonts.body.pptx };
      idx.forEach(function (i) {
        var s = P.addSlide(), page = doc.pages[i];
        s.background = { color: (page.bg || '#FFFFFF').slice(1) };
        page.els.forEach(function (el) { pptxElement(P, s, el, U, k); });
        if (page.notes) s.addNotes(page.notes);
      });
      return P.write({ outputType: 'blob' });
    });
  }
  function hx(c) { return (c || '#000000').slice(1); }
  function pptxElement(P, s, el, U, k) {
    var box = { x: el.x / U, y: el.y / U, w: el.w / U, h: el.h / U, rotate: el.rot || 0 };
    var tr = Math.round((1 - (el.op == null ? 1 : el.op)) * 100);
    if (el.type === 'image') {
      var im = croppedImage(el, 220 / U, true); if (!im) return;
      s.addImage({ data: im.data, x: (el.x + im.dx) / U, y: (el.y + im.dy) / U, w: im.dw / U, h: im.dh / U, rotate: el.rot || 0, transparency: tr, altText: el.logo ? 'CodeBlue Technology logo' : '' });
      return;
    }
    if (el.type === 'text') {
      var f = B.fonts[el.font], size = Math.round(el.size * k * f.pptxScale * 10) / 10, runs = [], pos = 0, lines = el.text.split('\n');
      lines.forEach(function (line, li) {
        var bul = /^[•]\s*/.exec(line), start = pos + (bul ? bul[0].length : 0), end = pos + line.length, cuts = [start, end];
        (el.runs || []).forEach(function (r) { r.forEach(function (c) { if (c > start && c < end) cuts.push(c); }); });
        cuts.sort(function (a, b) { return a - b; });
        for (var j = 0; j < cuts.length - 1 || (j === 0 && start === end); j++) {
          var a = cuts[j], b = cuts[j + 1] == null ? a : cuts[j + 1];
          if (a === b && start !== end) continue;
          var bold = !!(f.pptxBold || el.bold || (el.runs || []).some(function (r) { return a >= r[0] && b <= r[1]; }));
          var o = { bold: bold };
          if (bul) o.bullet = { indent: Math.max(8, size * .9) };
          runs.push({ text: el.font === 'heading' ? el.text.slice(a, b).toUpperCase() : el.text.slice(a, b), options: o });   // the brand heading font is all capitals
          if (start === end) break;
        }
        if (runs.length && li < lines.length - 1) runs[runs.length - 1].options.breakLine = true;
        pos += line.length + 1;
      });
      s.addText(runs, Object.assign(box, { fontFace: f.pptx, fontSize: size, color: hx(el.color), align: el.align || 'left', valign: 'top', margin: 0, wrap: true, fit: 'none',
        lineSpacing: Math.round(el.size * k * 1.13 * (el.lh || 1.2) * 10) / 10, charSpacing: Math.round((el.track || 0) / 1000 * el.size * k * 10) / 10 || undefined, transparency: tr }));
      return;
    }
    if (el.shape === 'qr') {
      var c = document.createElement('canvas'), z = 8 * Math.ceil(400 / 8); c.width = c.height = z;
      var x = c.getContext('2d'), m = Math.min(el.w, el.h); x.scale(z / m, z / m); drawParts(x, Object.assign({}, el, { w: m, h: m }));
      s.addImage(Object.assign(box, { data: c.toDataURL('image/png'), w: m / U, h: m / U, altText: 'QR code: ' + (el.text || '') }));
      return;
    }
    function style(o, p) {
      o.fill = p.fill ? { color: hx(p.fill), transparency: tr } : { type: 'none' };
      if (p.stroke && p.sw) o.line = { color: hx(p.stroke), width: p.sw * k, transparency: tr };
      return o;
    }
    if (el.shape === 'rect' || el.shape === 'line' || el.shape === 'ellipse') {
      var p0 = B.parts(el)[0], kind = el.shape === 'ellipse' ? 'ellipse' : (el.r ? 'roundRect' : 'rect');
      if (el.r) box.rectRadius = Math.min(el.r, el.w / 2, el.h / 2) / U;
      s.addShape(kind, style(box, p0));
      return;
    }
    B.parts(el).forEach(function (p) {
      s.addShape('custGeom', style(Object.assign({}, box, { points: p.d.map(function (c) {
        if (c[0] === 'M') return { x: c[1] / U, y: c[2] / U, moveTo: true };
        if (c[0] === 'L') return { x: c[1] / U, y: c[2] / U };
        if (c[0] === 'C') return { x: c[5] / U, y: c[6] / U, curve: { type: 'cubic', x1: c[1] / U, y1: c[2] / U, x2: c[3] / U, y2: c[4] / U } };
        return { close: true };
      }) }), p));
    });
  }

  // ---- checks before a design goes out ------------------------------------------------
  function lum(hex) {
    return [1, 3, 5].map(function (i) { var v = parseInt(hex.substr(i, 2), 16) / 255; return v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4); })
      .reduce(function (s, v, i) { return s + v * [.2126, .7152, .0722][i]; }, 0);
  }
  function review(doc) {
    var out = [], print = doc.unit !== 'px' && !(B.format(doc.format) || {}).deck, margin = print ? 9 : 0;
    doc.pages.forEach(function (pg, i) {
      pg.els.forEach(function (el, j) {
        function add(msg) { out.push({ page: i, el: j, msg: msg }); }
        var out0 = el.x < -1 || el.y < -1 || el.x + el.w > doc.w + 1 || el.y + el.h > doc.h + 1;
        if (el.type === 'text') {
          var snip = '“' + el.text.replace(/\s+/g, ' ').trim().slice(0, 32) + (el.text.length > 32 ? '…' : '') + '”';
          if (!el.text.trim()) return;
          if (/\[[^\]]*\]|^\s*\[|\]\s*$/.test(el.text)) add('Fill in or delete the placeholder ' + snip);
          if (!el.rot && out0) add('Text runs off the page: ' + snip);
          else if (!el.rot && margin && (el.x < margin || el.y < margin || el.x + el.w > doc.w - margin || el.y + el.h > doc.h - margin)) add('Text is very close to the cut edge: ' + snip);
          if (!el.rot) {
            var tb = Object.assign({}, el), under = pg.els.slice(0, j).filter(function (o) {
              return o.type === 'vec' && (o.shape === 'rect' || o.shape === 'line' || o.shape === 'ellipse') && o.fill && (o.op == null || o.op > .8) && o.x <= tb.x + 4 && o.y <= tb.y + 4 && o.x + o.w >= tb.x + Math.min(tb.w, 40) && o.y + o.h >= tb.y + Math.min(tb.h, 10);
            }).pop();
            var bg = under ? under.fill : pg.bg || '#FFFFFF', a = lum(el.color), b = lum(bg), ratio = (Math.max(a, b) + .05) / (Math.min(a, b) + .05);
            var onArt = pg.els.slice(0, j).some(function (o) { return (o.type === 'image' || o.shape === 'graphic') && o.x < el.x + el.w && o.x + o.w > el.x && o.y < el.y + el.h && o.y + o.h > el.y; });
            if (ratio < 2.2 && !onArt) add('Text is hard to read against its background: ' + snip);
          }
        } else if (el.type === 'image') {
          if (!el.src) { add('An empty picture frame will be left out'); return; }
          var im = images[el.src];
          if (im && print) {
            var p = placeImage(el, im), dpi = p.sw / p.dw * 72;
            var need = Math.max(doc.w, doc.h) > 1000 ? 70 : 140;
            if (dpi < need && !el.logo) add('A picture may print blurry (' + Math.round(dpi) + ' dots per inch)');
          }
        }
      });
    });
    return out;
  }

  window.STUDIO_RENDER = {
    API: API, images: images, urlFor: urlFor, loadImage: loadImage, loadFonts: loadFonts, loadPage: loadPage, toFabric: toFabric, fromFabric: fromFabric,
    textOptions: textOptions, measure: measure, pageCanvas: pageCanvas, thumb: thumb, toPdf: toPdf, toPptx: toPptx, review: review, foldsFor: foldsFor, StudioBox: StudioBox, drawParts: drawParts
  };
})();
