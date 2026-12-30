/*
 * proposals/export.js -- downloads a proposal as a file.
 *
 *   ProposalExport.html(model, images)  -> self-contained .html (pictures,
 *        logo and styles inlined; prints to PDF exactly like the preview)
 *   ProposalExport.docx(model, images)  -> Word document (.doc). Built as a
 *        Word "single file web page" (MHTML) with the pictures embedded, using
 *        a table-based layout Word renders faithfully. Opens and edits in
 *        Word, and Word's Save As turns it into .docx.
 *
 * PDF goes through print.html (the browser's Save as PDF), not this file.
 * Both functions resolve to the downloaded file name.
 */
(function () {
  'use strict';

  var DOC = window.ProposalDoc;
  var B = window.CB_PROPOSAL_BRAND;
  var esc = DOC.esc;

  function fileBase(model) {
    var cust = (model.customer_name || (model.content && model.content.title) || 'Proposal').replace(/[^A-Za-z0-9 ._-]+/g, '').replace(/\s+/g, ' ').trim().slice(0, 60);
    var d = model.prefs.proposal_date || new Date().toISOString().slice(0, 10);
    return 'CodeBlue Proposal - ' + (cust || 'Customer') + ' - ' + d;
  }

  function download(blob, name) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
  }

  function fetchBlob(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('Couldn\u2019t load ' + url);
      return r.blob();
    });
  }

  function blobToDataUrl(blob) {
    return new Promise(function (resolve, reject) {
      var fr = new FileReader();
      fr.onload = function () { resolve(fr.result); };
      fr.onerror = reject;
      fr.readAsDataURL(blob);
    });
  }

  function usedImageIds(model) {
    var ids = [];
    ((model.content && model.content.blocks) || []).forEach(function (b) { if (b.image_id != null && ids.indexOf(b.image_id) < 0) ids.push(b.image_id); });
    if (model.prefs.show_images === false) return ids;
    ((model.content && model.content.product_groups) || []).forEach(function (g) {
      (g.items || []).forEach(function (it) { if (it.image_id != null && ids.indexOf(it.image_id) < 0) ids.push(it.image_id); });
    });
    return ids;
  }

  var S = window.STUDIO_BRAND;
  /** A brand graphic, icon or QR code as a PNG, for Word (which can't show SVG reliably). */
  function drawArt(el, scale, bg) {
    var c = document.createElement('canvas');
    c.width = Math.round(el.w * scale); c.height = Math.round(el.h * scale);
    var x = c.getContext('2d');
    if (bg) { x.fillStyle = bg; x.fillRect(0, 0, c.width, c.height); }
    x.scale(scale, scale);
    S.parts(el).forEach(function (p) {
      var path = new Path2D(p.d.map(function (k) { return k[0] + k.slice(1).join(' '); }).join(''));
      if (p.fill) { x.fillStyle = p.fill; x.fill(path); }
      if (p.stroke && p.sw) { x.strokeStyle = p.stroke; x.lineWidth = p.sw; x.lineJoin = x.lineCap = 'round'; x.stroke(path); }
    });
    return c;
  }
  /** The bands cover's right-hand artwork, with the cover picture on top when there is one. */
  function coverArt(coverUrl) {
    var W = 263, H = 792, c = drawArt({ shape: 'graphic', name: 'bands-cover', w: W, h: H }, 3, '#FFFFFF');
    if (!coverUrl) return Promise.resolve(c.toDataURL('image/png'));
    return new Promise(function (res) {
      var im = new Image();
      im.onload = function () { var h = 500, w = h * im.naturalWidth / im.naturalHeight; c.getContext('2d').drawImage(im, W - w - 22, 215, w, h); res(c.toDataURL('image/png')); };
      im.onerror = function () { res(c.toDataURL('image/png')); };
      im.src = coverUrl;
    });
  }

  /** { images: {id: {dataUrl, mime, w, h}}, logos: {white, color, cover} } */
  function collectAssets(model, images) {
    var meta = {};
    (images || []).forEach(function (i) { meta[i.id] = i; });
    var brand = B.forType(model.type);
    var jobs = [];
    var out = { images: {}, logos: {} };
    usedImageIds(model).forEach(function (id) {
      if (!meta[id]) return;
      jobs.push(fetchBlob(meta[id].url).then(blobToDataUrl).then(function (d) {
        out.images[id] = { dataUrl: d, w: meta[id].width, h: meta[id].height };
      }).catch(function () {}));
    });
    jobs.push(fetchBlob(B.common.logo.white).then(blobToDataUrl).then(function (d) { out.logos.white = d; }));
    jobs.push(fetchBlob(B.common.logo.color).then(blobToDataUrl).then(function (d) { out.logos.color = d; }));
    if (brand.cover.image) jobs.push(fetchBlob(brand.cover.image).then(blobToDataUrl).then(function (d) { out.logos.cover = d; }).catch(function () {}));
    return Promise.all(jobs).then(function () { return out; });
  }

  // ------------------------------------------------------------------ HTML
  /** The two brand display fonts, built into the file so it looks right anywhere. */
  function brandFonts() {
    return Promise.all([['CB Display', 700, 'display-700'], ['CB Heading', 400, 'heading-400']].map(function (f) {
      return fetchBlob('/marketing/studio/fonts/' + f[2] + '.ttf').then(blobToDataUrl).then(function (d) {
        return "@font-face{font-family:'" + f[0] + "';font-weight:" + f[1] + ";src:url(" + d.replace(/^data:[^;]*/, 'data:font/ttf') + ")}";
      }).catch(function () { return ''; });
    })).then(function (a) { return a.join('\n'); });
  }
  function exportHtml(model, images) {
    return Promise.all([collectAssets(model, images), fetch('proposal-doc.css?v=2', { credentials: 'same-origin' }).then(function (r) { return r.text(); }), brandFonts()]).then(function (res) {
      var assets = res[0];
      var css = res[2] + '\n' + res[1];
      var m = Object.assign({}, model, {
        editable: false,
        imageUrl: function (id) { return assets.images[id] ? assets.images[id].dataUrl : null; },
        logoUrl: function (k) { return assets.logos[k] || ''; }
      });
      var size = model.prefs.page_size === 'a4' ? 'A4' : 'letter';
      var name = fileBase(model) + '.html';
      var html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
        '<title>' + esc((model.content && model.content.title) || 'Proposal') + ' \u2014 CodeBlue Technology</title>' +
        '<link rel="stylesheet" href="' + B.common.fonts.cssUrl + '">' +
        '<style>' + css + '\nhtml,body{margin:0;background:#EEF0F5;}\n.pdoc{margin:28px auto;box-shadow:0 2px 24px rgba(31,42,68,.12);}\n' +
        '@page{size:' + size + ';margin:0.55in 0 0.6in;}@page:first{margin:0;}@page pd-full{margin:0;}\n@media print{html,body{background:#fff;}.pdoc{margin:0;box-shadow:none;}}\n</style></head><body>' +
        DOC.html(m) + '</body></html>';
      download(new Blob([html], { type: 'text/html;charset=utf-8' }), name);
      return name;
    });
  }

  // ------------------------------------------------------------------ Word
  function hex(c) { return String(c || '').replace('#', ''); }

  function wordParas(text, style) {
    return String(text || '').split(/\n\s*\n/).map(function (p) { return p.trim(); }).filter(Boolean)
      .map(function (p) { return '<p style="' + (style || '') + '">' + esc(p) + '</p>'; }).join('');
  }

  function wordList(list, ordered) {
    if (!list || !list.length) return '';
    var tag = ordered ? 'ol' : 'ul';
    return '<' + tag + ' style="margin-top:2pt;margin-bottom:8pt;">' + list.map(function (t) { return '<li style="margin-bottom:3pt;">' + esc(t) + '</li>'; }).join('') + '</' + tag + '>';
  }

  function fitBox(w, h, box) {
    w = w || box; h = h || box;
    var s = Math.min(box / w, box / h, 1);
    return { w: Math.max(1, Math.round(w * s)), h: Math.max(1, Math.round(h * s)) };
  }

  function wordBody(model, assets, refs) {
    var brand = B.forType(model.type);
    var c = brand.colors;
    var f = B.common.fonts;
    var ct = model.content || {};
    var prefs = model.prefs;
    var calc = DOC.compute(ct);
    var on = function (id) { return !prefs.sections || prefs.sections[id] !== false; };
    var H = function (text, eyebrow) {
      return (eyebrow ? '<p style="margin:16pt 0 0;font-size:8pt;font-weight:bold;letter-spacing:1pt;text-transform:uppercase;color:#' + hex(c.primary) + ';">' + esc(eyebrow) + '</p>' : '') +
        '<h2 style="margin:' + (eyebrow ? '2pt' : '18pt') + ' 0 8pt;font-family:\'' + f.docxHeading + '\',' + f.docxFallback + ';font-size:16pt;color:#' + hex(c.text) + ';border-left:5pt solid #' + hex(c.accent) + ';padding-left:7pt;mso-border-left-alt:5pt solid #' + hex(c.accent) + ';">' + esc(text) + '</h2>';
    };
    var img = function (key, dataUrl, w, h) {
      var m = /^data:([^;]+);base64,(.*)$/.exec(dataUrl || '');
      if (!m) return '';
      var ext = m[1] === 'image/jpeg' ? 'jpg' : (m[1] === 'image/gif' ? 'gif' : 'png');
      if (m[1] !== 'image/jpeg' && m[1] !== 'image/png' && m[1] !== 'image/gif') return '';
      var name = 'proposal_files/' + key + '.' + ext;
      refs.push({ name: name, mime: m[1], b64: m[2] });
      return '<img src="' + name + '" width="' + w + '" height="' + h + '" style="width:' + w + 'px;height:' + h + 'px;">';
    };
    var out = '';

    // cover
    var prepFor = [model.contact_name, model.contact_title].filter(Boolean).join(', ');
    var bands = prefs.cover !== 'classic';
    var metaRows = [['Prepared for', model.customer_name || 'Your organization', prepFor, c.primary],
      ['Prepared by', (model.rep && model.rep.name) || B.common.company, (model.rep && model.rep.email) || B.common.website, c.accent],
      ['Date', DOC.fmtDate(prefs.proposal_date), model.sell_quote_number ? 'Quote #' + model.sell_quote_number : '', c.accent2]];
    var metaText = function (m) {
      return '<p style="margin:0;font-size:7.5pt;font-weight:bold;letter-spacing:1pt;text-transform:uppercase;color:#' + hex(c.muted) + ';">' + esc(m[0]) + '</p>' +
        '<p style="margin:2pt 0 0;font-size:11pt;font-weight:bold;">' + esc(m[1]) + '</p>' + (m[2] ? '<p style="margin:1pt 0 0;font-size:9pt;color:#' + hex(c.muted) + ';">' + esc(m[2]) + '</p>' : '');
    };
    var titleFont = "font-family:'Century Gothic'," + f.docxFallback + ';';
    var foot = '<p style="margin:24pt 0 0;font-size:8pt;color:#' + hex(c.muted) + ';">' + esc(B.common.confidentialText.replace('{customer}', model.customer_name || 'your organization')) + '</p>';
    if (bands) {
      out += '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr><td width="60%" valign="top" style="padding:10pt 14pt 0 0;">' +
        (assets.logos.color ? img('logo-color', assets.logos.color, 176, 72) : '') +
        '<p style="margin:80pt 0 4pt;font-size:10pt;font-weight:bold;letter-spacing:1.5pt;text-transform:uppercase;color:#' + hex(c.accent2) + ';">' + esc(brand.eyebrow) + '</p>' +
        '<p style="margin:0;' + titleFont + 'font-size:27pt;font-weight:bold;line-height:110%;color:#' + hex(c.primary) + ';">' + esc(ct.title || 'Proposal') + '</p>' +
        (ct.subtitle ? '<p style="margin:8pt 0 0;font-size:13pt;">' + esc(ct.subtitle) + '</p>' : '') +
        '<p style="margin:14pt 0 22pt;">' + img('rule', assets.art.rule, 180, 6) + '</p>' +
        metaRows.map(function (m) { return metaText(m) + '<p style="margin:0;font-size:9pt;">&nbsp;</p>'; }).join('') + foot +
        '</td><td width="40%" valign="top" align="right">' + img('cover-art', assets.art.cover, 279, 840) + '</td></tr></table>';
    } else {
      out += '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr><td style="background:#' + hex(c.primaryDeep) + ';padding:36pt 30pt 42pt;mso-shading:#' + hex(c.primaryDeep) + ';">' +
        (assets.logos.white ? img('logo-white', assets.logos.white, 190, Math.round(190 * 336 / 1273)) : '') +
        '<p style="margin:90pt 0 4pt;font-size:10pt;font-weight:bold;letter-spacing:2pt;text-transform:uppercase;color:#A9C776;">' + esc(brand.eyebrow) + '</p>' +
        '<p style="margin:0;' + titleFont + 'font-size:28pt;font-weight:bold;line-height:110%;color:#FFFFFF;">' + esc(ct.title || 'Proposal') + '</p>' +
        (ct.subtitle ? '<p style="margin:8pt 0 0;font-size:13pt;color:#FFFFFF;">' + esc(ct.subtitle) + '</p>' : '') + '</td></tr></table>' +
        '<p style="margin:0;">&nbsp;</p><table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:18pt;"><tr>' +
        metaRows.map(function (m) { return '<td width="33%" valign="top" style="border-top:3pt solid #' + hex(m[3]) + ';padding:6pt 10pt 0 0;">' + metaText(m) + '</td>'; }).join('') + '</tr></table>' + foot;
    }
    out += '<br clear="all" style="page-break-before:always;mso-break-type:page-break;">';

    var sec = {
      executive_summary: function () {
        if (!ct.executive_summary) return '';
        return H(brand.headings.executive_summary) + wordParas(ct.executive_summary, 'font-size:11pt;');
      },
      situation: function () {
        var s = ct.situation || {};
        if (!s.body && !(s.challenges || []).length) return '';
        var h = H(s.heading) + wordParas(s.body);
        if ((s.challenges || []).length) {
          h += '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr><td style="background:#' + hex(c.tint) + ';padding:8pt 12pt;mso-shading:#' + hex(c.tint) + ';">' +
            '<p style="margin:0 0 2pt;font-size:8pt;font-weight:bold;letter-spacing:1pt;text-transform:uppercase;color:#' + hex(c.accent2) + ';">Key challenges</p>' + wordList(s.challenges) + '</td></tr></table>';
        }
        return h;
      },
      solution_overview: function () {
        var s = ct.solution_overview || {};
        return s.body ? H(s.heading) + wordParas(s.body) : '';
      },
      outcomes: function () {
        var list = ct.outcomes || [];
        if (!list.length) return '';
        var rows = '';
        for (var i = 0; i < list.length; i += 2) {
          rows += '<tr>' + [list[i], list[i + 1]].map(function (o) {
            if (!o) return '<td width="50%"></td>';
            return '<td width="50%" valign="top" style="border:1pt solid #' + hex(c.rule) + ';border-top:3pt solid #' + hex(c.primary) + ';padding:7pt 9pt;">' +
              '<p style="margin:0 0 2pt;font-weight:bold;font-size:11pt;">' + esc(o.title) + '</p><p style="margin:0;font-size:9.5pt;color:#' + hex(c.muted) + ';">' + esc(o.detail) + '</p></td>';
          }).join('') + '</tr>';
        }
        return H(brand.headings.outcomes) + '<table width="100%" cellpadding="0" cellspacing="6" style="border-collapse:separate;">' + rows + '</table>';
      },
      program: function () {
        var p = ct.program;
        if (!p) return '';
        return H(p.name, brand.id === 'peoplefirst' ? 'Your support program' : 'Program') +
          '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr><td style="background:#' + hex(c.tint) + ';border-left:5pt solid #' + hex(c.primary) + ';padding:10pt 14pt;mso-shading:#' + hex(c.tint) + ';">' +
          wordParas(p.summary) +
          ((p.included || []).length ? '<p style="margin:6pt 0 2pt;font-size:8pt;font-weight:bold;letter-spacing:1pt;text-transform:uppercase;color:#' + hex(c.primary) + ';">What\u2019s included</p>' + wordList(p.included) : '') +
          '</td></tr></table>';
      },
      products: function () {
        var groups = ct.product_groups || [];
        if (!groups.length) return '';
        var priced = prefs.pricing === 'itemized';
        var showImg = prefs.show_images !== false;
        var h = H(brand.headings.products);
        groups.forEach(function (g, gi) {
          var st = calc.groups[gi] ? calc.groups[gi].subtotals : null;
          var sub = [];
          if (st && (prefs.pricing === 'itemized' || prefs.pricing === 'subtotals')) {
            ['one-time', 'monthly', 'annual'].forEach(function (k) { if (st[k]) sub.push(DOC.money(st[k]) + DOC.BILLING_SUFFIX[k]); });
          }
          h += '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:10pt;"><tr>' +
            '<td style="border-bottom:2pt solid #' + hex(c.primary) + ';padding-bottom:3pt;"><p style="margin:0;font-size:12.5pt;font-weight:bold;color:#' + hex(c.primary) + ';">' + esc(g.heading) + '</p></td>' +
            '<td align="right" style="border-bottom:2pt solid #' + hex(c.primary) + ';padding-bottom:3pt;"><p style="margin:0;font-weight:bold;" align="right">' + esc(sub.join(' + ')) + '</p></td></tr></table>';
          if (g.intro) h += '<p style="margin:4pt 0;font-size:9.5pt;color:#' + hex(c.muted) + ';">' + esc(g.intro) + '</p>';
          h += '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
          (g.items || []).forEach(function (it) {
            h += '<tr style="page-break-inside:avoid;">';
            if (showImg) {
              var a = it.image_id != null ? assets.images[it.image_id] : null;
              var box = a ? fitBox(a.w, a.h, 78) : null;
              h += '<td width="90" valign="top" style="border-bottom:1pt solid #' + hex(c.rule) + ';padding:7pt 8pt 7pt 0;">' + (a ? img('img' + it.image_id, a.dataUrl, box.w, box.h) : '') + '</td>';
            }
            var meta = [];
            if (it.manufacturer) meta.push(esc(it.manufacturer));
            if (prefs.show_part_numbers !== false && it.part_number) meta.push(esc(it.part_number));
            h += '<td valign="top" style="border-bottom:1pt solid #' + hex(c.rule) + ';padding:7pt 8pt 7pt 0;">' +
              '<p style="margin:0;font-weight:bold;font-size:11pt;">' + esc(it.name) + '</p>' +
              (meta.length ? '<p style="margin:1pt 0 2pt;font-size:8.5pt;color:#' + hex(c.muted) + ';">' + meta.join(' \u00b7 ') + '</p>' : '') +
              (it.description ? '<p style="margin:0 0 3pt;font-size:9.5pt;">' + esc(it.description) + '</p>' : '') +
              (it.value ? '<p style="margin:0;font-size:9.5pt;background:#' + hex(c.tint2) + ';mso-shading:#' + hex(c.tint2) + ';padding:3pt 5pt;"><b style="color:#' + hex(c.accentInk) + ';">Why it matters:</b> ' + esc(it.value) + '</p>' : '') +
              '</td>';
            if (priced) {
              var line = it.qty != null && it.unit_price != null ? Math.round(it.qty * it.unit_price * 100) / 100 : null;
              h += '<td width="120" valign="top" align="right" style="border-bottom:1pt solid #' + hex(c.rule) + ';padding:7pt 0;">' +
                '<p align="right" style="margin:0;font-size:9pt;color:#' + hex(c.muted) + ';">Qty ' + esc(it.qty == null ? '\u2014' : it.qty) + ' \u00d7 ' + esc(it.unit_price == null ? 'TBD' : DOC.money(it.unit_price)) + '</p>' +
                '<p align="right" style="margin:3pt 0 0;font-size:11.5pt;font-weight:bold;">' + esc(line == null ? 'TBD' : DOC.money(line)) + '</p>' +
                '<p align="right" style="margin:0;font-size:7.5pt;text-transform:uppercase;color:#' + hex(c.muted) + ';">' + esc(DOC.BILLING_LABEL[it.billing] || 'One-time') + '</p></td>';
            }
            h += '</tr>';
          });
          h += '</table>';
        });
        return h;
      },
      investment: function () {
        if (prefs.pricing === 'none') return '';
        var t = calc.totals;
        var order = brand.id === 'peoplefirst' ? ['monthly', 'one-time', 'annual'] : ['one-time', 'monthly', 'annual'];
        var labels = { 'one-time': 'One-time investment', monthly: 'Monthly investment', annual: 'Annual investment' };
        var cells = [];
        order.forEach(function (k) {
          if (!t[k]) return;
          var lead = cells.length === 0;
          cells.push('<td valign="top" style="padding:9pt 11pt;border:1pt solid #' + hex(lead ? c.primaryDeep : c.rule) + ';' + (lead ? 'background:#' + hex(c.primaryDeep) + ';mso-shading:#' + hex(c.primaryDeep) + ';' : '') + '">' +
            '<p style="margin:0;font-size:7.5pt;font-weight:bold;letter-spacing:1pt;text-transform:uppercase;color:#' + hex(lead ? c.accent : c.muted) + ';">' + labels[k] + '</p>' +
            '<p style="margin:3pt 0 0;font-size:18pt;font-weight:bold;color:#' + (lead ? 'FFFFFF' : hex(c.text)) + ';">' + esc(DOC.money(t[k])) + '<span style="font-size:10pt;">' + DOC.BILLING_SUFFIX[k] + '</span></p></td>');
        });
        if (!cells.length && !ct.investment_note) return '';
        var h = H(brand.headings.investment);
        if (cells.length) h += '<table width="100%" cellpadding="0" cellspacing="6" style="border-collapse:separate;"><tr>' + cells.join('') + '</tr></table>';
        if (calc.missing) h += '<p style="font-size:9pt;color:#8A5200;">Items marked TBD will be priced separately.</p>';
        h += wordParas(ct.investment_note);
        if (Number(prefs.valid_days) > 0) h += '<p style="font-size:8.5pt;color:#' + hex(c.muted) + ';">Pricing valid through ' + esc(DOC.addDays(prefs.proposal_date, Number(prefs.valid_days))) + '.' + (model.sell_quote_number ? ' Reference: ConnectWise quote #' + esc(model.sell_quote_number) + '.' : '') + '</p>';
        return h;
      },
      timeline: function () {
        var list = ct.timeline || [];
        if (!list.length) return '';
        return H(brand.headings.timeline) + '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' + list.map(function (p, i) {
          return '<tr style="page-break-inside:avoid;"><td width="22" align="center" valign="top" style="width:16pt;background:#' + hex(c.primary) + ';mso-shading:#' + hex(c.primary) + ';padding:2pt 0;"><p align="center" style="margin:0;color:#FFFFFF;font-weight:bold;">' + (i + 1) + '</p></td>' +
            '<td valign="top" style="padding:2pt 0 10pt 10pt;"><p style="margin:0;font-weight:bold;">' + esc(p.phase) + '</p><p style="margin:0;font-size:9.5pt;color:#' + hex(c.muted) + ';">' + esc(p.detail) + '</p></td></tr>';
        }).join('') + '</table>';
      },
      why_codeblue: function () { return (ct.why_codeblue || []).length ? H(brand.headings.why_codeblue) + wordList(ct.why_codeblue) : ''; },
      assumptions: function () { return (ct.assumptions || []).length ? H(brand.headings.assumptions) + wordList(ct.assumptions) : ''; },
      next_steps: function () { return (ct.next_steps || []).length ? H(brand.headings.next_steps) + wordList(ct.next_steps, true) : ''; },
      acceptance: function () {
        var line = function (label) { return '<td valign="bottom" style="padding:30pt 14pt 0 0;"><p style="margin:0;border-bottom:1pt solid #' + hex(c.text) + ';">&nbsp;</p><p style="margin:2pt 0 0;font-size:8pt;color:#' + hex(c.muted) + ';">' + label + '</p></td>'; };
        return H(brand.headings.acceptance) + '<p style="font-size:8.5pt;color:#' + hex(c.muted) + ';">' + esc(B.common.acceptanceText) + '</p>' +
          '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>' + line('Authorized signature') + line('Printed name &amp; title') + line('Date') + '</tr></table>' +
          '<p style="margin-top:16pt;font-size:9pt;background:#' + hex(c.tint) + ';mso-shading:#' + hex(c.tint) + ';padding:6pt 8pt;"><b style="color:#' + hex(c.primary) + ';">Questions?</b> ' +
          esc((model.rep && model.rep.name) || 'Your CodeBlue account manager') + (model.rep && model.rep.email ? ' \u00b7 ' + esc(model.rep.email) : '') + ' \u00b7 ' + esc(B.common.phone) + ' \u00b7 ' + esc(B.common.website) + '</p>';
      }
    };
    // Marketing elements (content.blocks), same order as the on-page renderer.
    var PB = '<br clear="all" style="page-break-before:always;mso-break-type:page-break;">';
    var H3 = function (t) { return t ? '<p style="margin:0 0 3pt;font-size:13pt;font-weight:bold;color:#' + hex(c.primary) + ';">' + esc(t) + '</p>' : ''; };
    var block = function (b) {
      var a = b.image_id != null ? assets.images[b.image_id] : null, box;
      if (b.kind === 'page') { if (!a) return ''; box = { w: 660, h: Math.round(660 * a.h / a.w) }; if (box.h > 850) box = { w: Math.round(850 * a.w / a.h), h: 850 }; return PB + '<p align="center" style="margin:0;">' + img('img' + b.image_id, a.dataUrl, box.w, box.h) + '</p>' + PB; }
      if (b.kind === 'picture') { if (!a) return ''; var w = { s: 235, m: 400, l: 670 }[b.size || 'm'], h = Math.round(w * a.h / a.w); if (h > 700) { w = Math.round(w * 700 / h); h = 700; } return '<p align="center" style="margin:14pt 0 4pt;">' + img('img' + b.image_id, a.dataUrl, w, h) + '</p>' + (b.title ? '<p align="center" style="font-size:9pt;color:#' + hex(c.muted) + ';">' + esc(b.title) + '</p>' : ''); }
      if (b.kind === 'badge') return '<p style="margin:12pt 0 0;font-size:4pt;">&nbsp;</p><table width="330" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr><td nowrap width="330" style="background:#' + hex(c.primary) + ';mso-shading:#' + hex(c.primary) + ';border-left:9pt solid #' + hex(c.accent2) + ';border-right:9pt solid #' + hex(c.accent2) + ';padding:7pt 22pt;"><p align="center" style="margin:0;font-family:\'Arial Narrow\',Arial;font-size:15pt;font-weight:bold;text-transform:uppercase;color:#FFFFFF;">' + esc(b.title) + '</p></td></tr></table><p style="margin:0;font-size:6pt;">&nbsp;</p>';
      if (b.kind === 'graphic') return '<p style="margin:12pt 0;">' + img('art-' + b.name, assets.art[b.name], 670, b.name === 'rule' ? 5 : 34) + '</p>';
      if (b.kind === 'qr') return '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:12pt 0;"><tr><td width="120">' + img('qr-' + b.id, assets.art[b.id], 108, 108) + '</td><td valign="middle" style="padding-left:12pt;">' + H3(b.title) + (b.body ? '<p style="margin:0 0 3pt;">' + esc(b.body) + '</p>' : '') + '<p style="margin:0;font-size:9pt;color:#' + hex(c.muted) + ';">' + esc(b.url.replace(/^https?:\/\//, '')) + '</p></td></tr></table>';
      var inner = H3(b.title) + wordParas(b.body) + wordList(b.bullets);
      if (b.kind !== 'service') return '<div style="margin:12pt 0;">' + inner + '</div>';
      return '<p style="margin:10pt 0 0;font-size:4pt;">&nbsp;</p><table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>' + (assets.art[b.id] ? '<td width="64" valign="top" style="background:#' + hex(c.tint) + ';mso-shading:#' + hex(c.tint) + ';padding:10pt 0 10pt 10pt;">' + img('icon-' + b.id, assets.art[b.id], 48, 48) + '</td>' : '') + '<td valign="top" style="background:#' + hex(c.tint) + ';mso-shading:#' + hex(c.tint) + ';padding:10pt 12pt;">' + inner + '</td></tr></table>';
    };
    var after = function (id) { return (ct.blocks || []).filter(function (b) { return b.after === id; }).map(block).join(''); };
    out += after('cover');
    brand.order.forEach(function (id) { if (on(id) && sec[id]) out += sec[id](); out += after(id); });
    while (out.indexOf(PB + PB) >= 0) out = out.replace(PB + PB, PB); // two full-page designs in a row: no blank page between
    out += '<p style="margin-top:20pt;border-top:1pt solid #' + hex(c.rule) + ';padding-top:4pt;font-size:8pt;color:#' + hex(c.muted) + ';">' + esc(B.common.footerText) + '</p>';
    return out;
  }

  function b64Utf8(str) {
    var bytes = new TextEncoder().encode(str);
    var bin = '';
    for (var i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return btoa(bin);
  }
  function wrap76(s) { return s.replace(/(.{76})/g, '$1\r\n'); }

  function exportWord(model, images) {
    return collectAssets(model, images).then(function (assets) {
      var refs = [];
      var f = B.common.fonts;
      assets.art = { rule: drawArt({ shape: 'graphic', name: 'rule', w: 670, h: 5 }, 2).toDataURL(), 'bands-footer': drawArt({ shape: 'graphic', name: 'bands-footer', w: 670, h: 34 }, 2, '#FFFFFF').toDataURL() };
      ((model.content && model.content.blocks) || []).forEach(function (b) {
        if (b.kind === 'qr') assets.art[b.id] = drawArt({ shape: 'qr', text: b.url, fill: S.C.blue, w: 108, h: 108 }, 4, '#FFFFFF').toDataURL();
        if (b.kind === 'service' && S.icons[b.icon]) assets.art[b.id] = drawArt({ shape: 'icon', name: b.icon, fill: S.C.white, w: 40, h: 40 }, 5, S.C.blue).toDataURL();
      });
      return coverArt(assets.logos.cover).then(function (d) { assets.art.cover = d; return [assets, refs, f]; });
    }).then(function (x) {
      var assets = x[0], refs = x[1], f = x[2];
      var c = B.forType(model.type).colors;
      var a4 = model.prefs.page_size === 'a4';
      var body = wordBody(model, assets, refs);
      var html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">' +
        '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"><title>' + esc((model.content && model.content.title) || 'Proposal') + '</title>' +
        '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom><w:DoNotOptimizeForBrowser/></w:WordDocument></xml><![endif]-->' +
        '<style>' +
        '@page Section1 { size: ' + (a4 ? '8.27in 11.69in' : '8.5in 11.0in') + '; margin: 0.6in 0.7in 0.6in 0.7in; mso-header-margin: 0.4in; mso-footer-margin: 0.4in; }' +
        'div.Section1 { page: Section1; }' +
        'body, p, li, td { font-family: \'' + f.docxBody + '\', ' + f.docxFallback + ', sans-serif; font-size: 10.5pt; color: #' + hex(c.text) + '; }' +
        'p { margin: 0 0 7pt; line-height: 135%; }' +
        'h2 { mso-style-name: "Heading 2"; page-break-after: avoid; }' +
        'table { mso-table-lspace: 0; mso-table-rspace: 0; }' +
        '</style></head><body><div class="Section1">' + body + '</div></body></html>';

      var boundary = '----=_NextPart_CodeBlueProposal_' + Date.now().toString(16);
      var parts = [];
      parts.push('MIME-Version: 1.0\r\nContent-Type: multipart/related; boundary="' + boundary + '"; type="text/html"\r\n\r\nThis is a multi-part message in MIME format.\r\n');
      parts.push('--' + boundary + '\r\nContent-Location: file:///C:/proposal.htm\r\nContent-Transfer-Encoding: base64\r\nContent-Type: text/html; charset="utf-8"\r\n\r\n' + wrap76(b64Utf8(html)) + '\r\n');
      var seen = {};
      refs.forEach(function (r) {
        if (seen[r.name]) return;
        seen[r.name] = true;
        parts.push('--' + boundary + '\r\nContent-Location: file:///C:/' + r.name + '\r\nContent-Transfer-Encoding: base64\r\nContent-Type: ' + r.mime + '\r\n\r\n' + wrap76(r.b64) + '\r\n');
      });
      parts.push('--' + boundary + '--\r\n');
      var name = fileBase(model) + '.doc';
      download(new Blob(parts, { type: 'application/msword' }), name);
      return name;
    });
  }

  window.ProposalExport = { html: exportHtml, docx: exportWord };
})();
