/*
 * relationships/checkin-report.js -- Customer Check-in Report Writer (added 2026-12-17, per Michael).
 *
 * Opened from a customer's page in Relationships (header button "Check-in Report"):
 *   checkin-report.html?customer=<Relationships customer id>[&report=<saved report id>]
 *
 * Left: a tray of report elements. Drag one onto the report (or click +) to add it; drag a section's
 * handle to move it. Right: the report itself, editable in place (titles, talking points, text blocks,
 * hide any row).
 *
 * Elements and where their data comes from (all read live; nothing is copied into the draft):
 *   Active Customer Contacts  api/contacts-admin.php?action=list        (ConnectWise, inactive left out)
 *   Computers (Automate)      api/automate.php?action=computers         (same list as the Computers card)
 *   Computers (Details)       api/automate.php?action=network           (same map as Show Customer Network)
 *   License Usage             api/itglue.php?action=assignments         (IT Glue "Microsoft Licenses" assets)
 *   Risk Scans                api/risk-scans.php?action=list
 *   Important Items           api/automate.php?action=network           (computers/servers older than 3 years)
 *   Marketing                 /marketing/api/folders.php + documents.php (Marketing Hub files)
 *   Text / Notes, Page Break  typed by the rep
 *
 * Drafts (layout + edits) save automatically to api/checkin-reports.php. Export makes a PDF
 * (html2pdf), Word .docx (docx) or PowerPoint .pptx (PptxGenJS); "Save final" files the export in
 * Customer Documents (category "Check-in Report") through api/documents.php, which also attaches it to
 * the customer's ConnectWise company.
 */
(function () {
  'use strict';

  var root = document.getElementById('cr-root');
  var params = new URLSearchParams(location.search);
  var customerId = parseInt(params.get('customer') || '0', 10);
  var LOGO = '../assets/brand/codeblue-logo-color.png';
  var LIB = {
    html2canvas: 'https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js',
    html2pdf: 'https://cdn.jsdelivr.net/npm/html2pdf.js@0.10.2/dist/html2pdf.bundle.min.js',
    docx: 'https://cdn.jsdelivr.net/npm/docx@8.5.0/build/index.umd.js',
    pptx: 'https://cdn.jsdelivr.net/npm/pptxgenjs@3.12.0/dist/pptxgen.bundle.js',
    pdfjs: 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js',
    pdfjsWorker: 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js'
  };
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var STANDARD = ['contacts', 'computers', 'network', 'licenses', 'riskscan', 'important'];

  var ELEMENTS = [
    { type: 'contacts', name: 'Active Customer Contacts', desc: 'First and last name and email of every active contact in ConnectWise.', src: 'contacts', icon: 'people' },
    { type: 'services', name: 'Active Services', desc: 'Active services by pillar from the ConnectWise agreement: description and quantity.', src: 'services', icon: 'layers' },
    { type: 'computers', name: 'Computers (Automate)', desc: 'The computer list from the Computers card.', src: 'computers', icon: 'pc' },
    { type: 'network', name: 'Computers (Details)', desc: 'The customer network map from Show Customer Network.', src: 'network', icon: 'net' },
    { type: 'licenses', name: 'License Usage', desc: 'Microsoft 365 licenses from IT Glue: who has each one, and how many are available.', src: 'itglue', icon: 'key' },
    { type: 'riskscan', name: 'Risk Scans', desc: 'The date of the last risk scan.', src: 'scans', icon: 'shield' },
    { type: 'important', name: 'Important Items', desc: 'Computers older than 3 years, called out for upgrade.', src: 'network', icon: 'alert' },
    { type: 'marketing', name: 'Marketing', desc: 'Product info, flysheets and other files from the Marketing Hub.', src: null, icon: 'mega' },
    { type: 'text', name: 'Text / Notes', desc: 'A heading and your own paragraph.', src: null, icon: 'text' },
    { type: 'pagebreak', name: 'Page Break', desc: 'Start what follows on a new page.', src: null, icon: 'break' }
  ];
  var TRAY_ICONS = {
    people: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    layers: '<path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5M2 12l10 5 10-5"/>',
    pc: '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>',
    net: '<rect x="9" y="2" width="6" height="5" rx="1"/><rect x="2" y="16" width="6" height="5" rx="1"/><rect x="16" y="16" width="6" height="5" rx="1"/><path d="M12 7v4M5 16v-3h14v3"/>',
    key: '<circle cx="7.5" cy="15.5" r="5.5"/><path d="M21 2l-9.6 9.6M15.5 7.5l3 3L22 7l-3-3"/>',
    shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/>',
    alert: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><path d="M12 9v4M12 17h.01"/>',
    mega: '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/>',
    text: '<path d="M4 7V4h16v3M9 20h6M12 4v16"/>',
    'break': '<path d="M3 12h4M10 12h4M17 12h4M6 3v5h12V3M6 21v-5h12v5"/>'
  };

  var S = {
    customer: null, user: null, reports: [], report: null, title: 'Customer Check-in Report', blocks: [],
    dirty: false, saving: false, saveError: '', savedAt: null, data: {}, mkCache: {}, modal: null, busy: '', exportMenu: false,
    drag: null, flash: null
  };

  // ------------------------------------------------------------------ helpers
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function el(id) { return document.getElementById(id); }
  function elementDef(type) { for (var i = 0; i < ELEMENTS.length; i++) if (ELEMENTS[i].type === type) return ELEMENTS[i]; return null; }
  function blockById(id) { for (var i = 0; i < S.blocks.length; i++) if (S.blocks[i].id === id) return S.blocks[i]; return null; }
  function niceDate(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
    return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : '';
  }
  function todayNice() { var d = new Date(); return MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear(); }
  function todayIso() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  // SQLite datetime('now') values are UTC "YYYY-MM-DD HH:MM:SS"
  function utcToLocal(s) { var t = Date.parse(String(s || '').replace(' ', 'T') + 'Z'); return isNaN(t) ? null : new Date(t); }
  function daysSince(s) { var d = utcToLocal(s); return d ? Math.floor((Date.now() - d.getTime()) / 86400000) : null; }
  function whenShort(s) {
    var d = utcToLocal(s); if (!d) return '';
    var h = d.getHours(), ap = h >= 12 ? 'PM' : 'AM';
    return MON[d.getMonth()] + ' ' + d.getDate() + ', ' + (h % 12 || 12) + ':' + ('0' + d.getMinutes()).slice(-2) + ' ' + ap;
  }
  function automateWhen(str) {
    var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(str || '');
    if (!m) return str || '-';
    return MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1];
  }
  function prettyUser(u) {
    u = String(u || '').replace(/^.*[\\\/]/, '').replace(/@.*$/, '');
    if (/[._-]/.test(u)) u = u.replace(/[._-]+/g, ' ');
    else u = u.replace(/([a-z])([A-Z])/g, '$1 $2');
    return u.replace(/\b([a-z])/g, function (c) { return c.toUpperCase(); }).trim();
  }
  function uid() { return 'b' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7); }
  function safeFileName(s) { return String(s || '').replace(/[^\w\- .]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120) || 'Check-in Report'; }

  var scriptP = {};
  function loadScript(src) {
    if (!scriptP[src]) {
      scriptP[src] = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = src;
        s.onload = function () { resolve(); };
        s.onerror = function () { delete scriptP[src]; reject(new Error('Could not load a component the export needs. Check your connection and try again.')); };
        document.head.appendChild(s);
      });
    }
    return scriptP[src];
  }

  function api(url, opts) {
    return fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {})).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Unexpected response from the server (HTTP ' + r.status + ').' }; }).then(function (d) {
        if (r.status === 401) throw new Error('You are signed out. Sign in to Relationships and open this page again.');
        if (!d || d.ok === false) throw new Error((d && d.error) || 'Request failed (HTTP ' + r.status + ').');
        return d;
      });
    });
  }
  function apiPost(url, body) { return api(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }); }

  function blobToDataUrl(blob) {
    return new Promise(function (resolve, reject) {
      var fr = new FileReader();
      fr.onload = function () { resolve(fr.result); };
      fr.onerror = function () { reject(new Error('Could not read a file.')); };
      fr.readAsDataURL(blob);
    });
  }
  function imageSize(src) {
    return new Promise(function (resolve) {
      var im = new Image();
      im.onload = function () { resolve({ w: im.naturalWidth || 800, h: im.naturalHeight || 600 }); };
      im.onerror = function () { resolve({ w: 800, h: 600 }); };
      im.src = src;
    });
  }
  function dataUrlBytes(u) {
    var b64 = String(u).split(',')[1] || '';
    var bin = atob(b64), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }
  function downloadBlob(blob, name) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
  }

  // ------------------------------------------------------------------ rich text (Text / Notes sections, 2026-12-17)
  // Stored as a small allow-listed HTML: p, h3, b, i, u, ul/ol/li, br, and pictures uploaded through
  // api/checkin-reports.php (img src="api/checkin-reports.php?action=image&id=N" data-size="s|m|l").
  var IMG_SRC_RE = /^api\/checkin-reports\.php\?action=image&id=\d+$/;
  var IMG_FRAC = { s: 0.33, m: 0.6, l: 1 };
  function textToHtml(t) {
    t = String(t || '').trim();
    if (!t) return '';
    return t.split(/\n{2,}/).map(function (p) { return '<p>' + esc(p).replace(/\n/g, '<br>') + '</p>'; }).join('');
  }
  function sanitizeRich(html) {
    var doc = new DOMParser().parseFromString('<div id="x">' + String(html || '') + '</div>', 'text/html');
    var MAP = { P: 'p', DIV: 'p', H1: 'h3', H2: 'h3', H3: 'h3', H4: 'h3', H5: 'h3', H6: 'h3', B: 'b', STRONG: 'b', I: 'i', EM: 'i', U: 'u', UL: 'ul', OL: 'ol', LI: 'li' };
    var DROP = { SCRIPT: 1, STYLE: 1, META: 1, TITLE: 1, LINK: 1, IFRAME: 1, OBJECT: 1, SVG: 1, TEMPLATE: 1 };
    function clean(n) {
      if (n.nodeType === 3) return esc(n.nodeValue);
      if (n.nodeType !== 1 || DROP[n.tagName]) return '';
      if (n.tagName === 'BR') return '<br>';
      if (n.tagName === 'IMG') {
        var src = n.getAttribute('src') || '', size = n.getAttribute('data-size');
        return IMG_SRC_RE.test(src) ? '<img src="' + esc(src) + '" data-size="' + (IMG_FRAC[size] ? size : 'm') + '">' : '';
      }
      var inner = Array.prototype.map.call(n.childNodes, clean).join('');
      var t = MAP[n.tagName];
      if ((t === 'p' || t === 'h3' || t === 'li') && !inner) return ''; // empty leftovers from editing
      return t ? '<' + t + '>' + inner + '</' + t + '>' : inner;
    }
    var out = Array.prototype.map.call(doc.getElementById('x').childNodes, clean).join('');
    var probe = document.createElement('div'); probe.innerHTML = out;
    return (probe.textContent.trim() || probe.querySelector('img')) ? out : '';
  }
  function richHtmlOf(b) { return b.html != null ? b.html : textToHtml(b.text); }

  // Rich HTML -> paragraphs / list items / pictures, for Word and PowerPoint.
  function parseRich(html) {
    var doc = new DOMParser().parseFromString('<div id="x">' + sanitizeRich(html) + '</div>', 'text/html');
    var items = [];
    function para(type, nodes, extra) {
      var runs = [];
      function flush() {
        var txt = runs.map(function (r) { return r.text; }).join('');
        if (txt.replace(/\n/g, '').trim()) items.push(Object.assign({ type: type, runs: runs.slice() }, extra || {}));
        runs.length = 0;
      }
      (function walk(list, f) {
        list.forEach(function (c) {
          if (c.nodeType === 3) { if (c.nodeValue) runs.push({ text: c.nodeValue.replace(/\s+/g, ' '), b: f.b, i: f.i, u: f.u }); return; }
          if (c.nodeType !== 1) return;
          if (c.tagName === 'BR') { runs.push({ text: '\n', b: f.b, i: f.i, u: f.u }); return; }
          if (c.tagName === 'IMG') { flush(); items.push({ type: 'img', src: c.getAttribute('src'), size: c.getAttribute('data-size') || 'm' }); return; }
          walk(Array.prototype.slice.call(c.childNodes), { b: f.b || c.tagName === 'B', i: f.i || c.tagName === 'I', u: f.u || c.tagName === 'U' });
        });
      })(nodes, {});
      flush();
    }
    var loose = [];
    function flushLoose() { if (loose.length) { para('p', loose.splice(0)); } }
    Array.prototype.forEach.call(doc.getElementById('x').childNodes, function (c) {
      var tag = c.nodeType === 1 ? c.tagName : '';
      if (tag === 'P' || tag === 'H3' || tag === 'UL' || tag === 'OL' || tag === 'IMG') {
        flushLoose();
        if (tag === 'P') para('p', Array.prototype.slice.call(c.childNodes));
        else if (tag === 'H3') para('h', Array.prototype.slice.call(c.childNodes));
        else if (tag === 'IMG') items.push({ type: 'img', src: c.getAttribute('src'), size: c.getAttribute('data-size') || 'm' });
        else {
          var n = 0;
          Array.prototype.forEach.call(c.children, function (li) { n++; para('li', Array.prototype.slice.call(li.childNodes), { ordered: tag === 'OL', n: n }); });
        }
      } else loose.push(c);
    });
    flushLoose();
    // trim stray spaces at the edges of each paragraph
    items.forEach(function (it) {
      if (!it.runs) return;
      if (it.runs.length) { it.runs[0].text = it.runs[0].text.replace(/^ +/, ''); var l = it.runs[it.runs.length - 1]; l.text = l.text.replace(/ +$/, ''); }
    });
    return items;
  }
  // Every picture in Text / Notes sections as a data URL, for Word and PowerPoint.
  function richImages() {
    var srcs = {};
    S.blocks.forEach(function (b) {
      if (b.type !== 'text') return;
      parseRich(richHtmlOf(b)).forEach(function (it) { if (it.type === 'img') srcs[it.src] = 1; });
    });
    var out = {};
    return Promise.all(Object.keys(srcs).map(function (src) {
      return fetch(src, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw new Error(); return r.blob(); })
        .then(blobToDataUrl).then(function (d) { return imageSize(d).then(function (sz) { out[src] = { src: d, w: sz.w, h: sz.h }; }); })
        .catch(function () { /* a missing picture is left out */ });
    })).then(function () { return out; });
  }

  // Shrink big photos before upload (longest side 2000 px); GIFs go as they are.
  function shrinkImage(file) {
    if (/gif/i.test(file.type)) return Promise.resolve(file);
    return new Promise(function (resolve) {
      var url = URL.createObjectURL(file), im = new Image();
      im.onload = function () {
        var w = im.naturalWidth, h = im.naturalHeight, r = Math.min(1, 2000 / Math.max(w, h));
        if (r === 1 && file.size <= 4 * 1024 * 1024) { URL.revokeObjectURL(url); return resolve(file); }
        var c = document.createElement('canvas'); c.width = Math.round(w * r); c.height = Math.round(h * r);
        var png = /png/i.test(file.type);
        var ctx = c.getContext('2d');
        if (!png) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); }
        ctx.drawImage(im, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (blob) {
          resolve(blob ? new File([blob], (file.name || 'picture').replace(/\.\w+$/, '') + (png ? '.png' : '.jpg'), { type: png ? 'image/png' : 'image/jpeg' }) : file);
        }, png ? 'image/png' : 'image/jpeg', 0.88);
      };
      im.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      im.src = url;
    });
  }

  // ------------------------------------------------------------------ data sources (live)
  var SOURCES = {
    contacts: 'api/contacts-admin.php?action=list&customer_id=',
    services: 'api/customers.php?action=detail&id=',
    computers: 'api/automate.php?action=computers&customer_id=',
    network: 'api/automate.php?action=network&customer_id=',
    itglue: 'api/itglue.php?action=assignments&customer_id=',
    scans: 'api/risk-scans.php?action=list&customer_id='
  };
  var LOADING_TEXT = {
    contacts: 'Loading contacts from ConnectWise…',
    services: 'Loading active services…',
    computers: 'Loading computers from Automate…',
    network: 'Loading the network from Automate. This can take up to a minute…',
    itglue: 'Loading licenses from IT Glue…',
    scans: 'Loading risk scans…'
  };
  function ensureSource(src, force) {
    if (!src || !SOURCES[src]) return;
    var cur = S.data[src];
    if (cur && !force && (cur.status === 'ok' || cur.status === 'loading')) return;
    S.data[src] = { status: 'loading' };
    api(SOURCES[src] + customerId + (force && src === 'itglue' ? '&refresh=1' : '')).then(function (d) {
      S.data[src] = { status: 'ok', value: d };
      refreshBodies(src);
    }).catch(function (e) {
      S.data[src] = { status: 'error', error: e.message };
      refreshBodies(src);
    });
  }
  function ensureAll(force) {
    var seen = {};
    S.blocks.forEach(function (b) {
      var def = elementDef(b.type);
      if (def && def.src && !seen[def.src]) { seen[def.src] = 1; ensureSource(def.src, force); }
      if (b.type === 'marketing') (b.docs || []).forEach(function (d) { ensureMarketing(d, force); });
    });
  }
  function val(src) { var d = S.data[src]; return d && d.status === 'ok' ? d.value : null; }
  function pending(src) {
    var d = S.data[src];
    if (!d || d.status === 'loading') return [{ kind: 'loading', text: LOADING_TEXT[src] || 'Loading…' }];
    return [{ kind: 'error', text: d.error || 'Could not load this information.' }];
  }

  // Marketing files: images and PDF pages are turned into pictures once and kept for the session.
  function ensureMarketing(doc, force) {
    var c = S.mkCache[doc.id];
    if (c && !force && c.status !== 'error') return;
    S.mkCache[doc.id] = { status: 'loading' };
    var ext = String(doc.ext || '').toLowerCase();
    var isImg = /^(png|jpe?g|gif|webp)$/.test(ext), isPdf = ext === 'pdf';
    if (!isImg && !isPdf) { S.mkCache[doc.id] = { status: 'ok', kind: 'file', pages: [] }; refreshMarketing(); return; }
    fetch('/marketing/api/documents.php?action=download&id=' + encodeURIComponent(doc.id), { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error(r.status === 404 ? 'This file is no longer in the Marketing Hub.' : 'Could not open this file (HTTP ' + r.status + ').');
      return r.blob();
    }).then(function (blob) {
      if (isImg) {
        if (!/^image\//.test(blob.type || '')) blob = new Blob([blob], { type: 'image/' + (ext === 'jpg' ? 'jpeg' : ext) });
        return blobToDataUrl(blob).then(function (src) {
          return imageSize(src).then(function (sz) { return { status: 'ok', kind: 'image', pages: [{ src: src, w: sz.w, h: sz.h }] }; });
        });
      }
      return renderPdfPages(blob, 8).then(function (pages) { return { status: 'ok', kind: 'pdf', pages: pages }; });
    }).then(function (res) {
      S.mkCache[doc.id] = res;
      refreshMarketing();
    }).catch(function (e) {
      S.mkCache[doc.id] = { status: 'error', error: e.message };
      refreshMarketing();
    });
  }
  function renderPdfPages(blob, maxPages) {
    return loadScript(LIB.pdfjs).then(function () {
      window.pdfjsLib.GlobalWorkerOptions.workerSrc = LIB.pdfjsWorker;
      return blob.arrayBuffer();
    }).then(function (buf) {
      return window.pdfjsLib.getDocument({ data: buf }).promise;
    }).then(function (pdf) {
      var pages = [], n = Math.min(pdf.numPages, maxPages), chain = Promise.resolve();
      for (var i = 1; i <= n; i++) {
        (function (no) {
          chain = chain.then(function () { return pdf.getPage(no); }).then(function (page) {
            var v1 = page.getViewport({ scale: 1 });
            var scale = Math.min(2.2, 1400 / v1.width);
            var vp = page.getViewport({ scale: scale });
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(vp.width); canvas.height = Math.round(vp.height);
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () {
              pages.push({ src: canvas.toDataURL('image/jpeg', 0.9), w: canvas.width, h: canvas.height });
            });
          });
        })(i);
      }
      return chain.then(function () { return pages; });
    });
  }

  // ------------------------------------------------------------------ element content (one model, drawn as HTML / Word / PowerPoint)
  // Part kinds: kpis {items:[{label,value,tone}]}, text {text,muted,tone}, table {head,rows:[{key,cells,tone}],hidden,widths},
  // group {key,title,meta,parts}, map {data}, images {items:[{src,w,h}]}, file {name}, empty/loading/error {text}.
  function tableOf(b, head, rows, widths) {
    var hidden = b.hidden || [];
    var vis = rows.filter(function (r) { return hidden.indexOf(r.key) < 0; });
    return { kind: 'table', head: head, rows: vis, hidden: rows.length - vis.length, widths: widths };
  }

  function modelContacts(b) {
    var v = val('contacts'); if (!v) return pending('contacts');
    var list = (v.contacts || []).filter(function (c) { return !c.inactive; });
    list.sort(function (a, c) { return (a.last_name || '').localeCompare(c.last_name || '') || (a.first_name || '').localeCompare(c.first_name || ''); });
    if (!list.length) return [{ kind: 'empty', text: 'No active contacts on file in ConnectWise.' }];
    var rows = list.map(function (c) { return { key: 'c' + c.id, cells: [c.first_name || '', c.last_name || '', c.email || '-'] }; });
    return [{ kind: 'text', muted: true, text: list.length + ' active contact' + (list.length === 1 ? '' : 's') + ' in ConnectWise.' },
      tableOf(b, ['First name', 'Last name', 'Email'], rows, [24, 24, 52])];
  }

  // Active Services (2026-12-17): the same agreement lines as the pillar tiles on the customer's page
  // (customers.php?action=detail -> pillars[].services[].products[]), grouped by pillar.
  function fmtQty(q) { var n = Number(q); return isNaN(n) ? String(q == null ? '' : q) : (n % 1 ? n.toFixed(2).replace(/0+$/, '') : String(n)); }
  function modelServices(b) {
    var v = val('services'); if (!v) return pending('services');
    var hidden = b.hidden || [];
    var groups = [];
    (v.pillars || []).forEach(function (pl) {
      var inUse = (pl.services || []).filter(function (sv) { return sv.active; });
      if (!inUse.length) return;
      var rows = [];
      inUse.forEach(function (sv) {
        (sv.products || []).forEach(function (pr, i) {
          rows.push({ key: 's' + pl.id + '-' + sv.id + '-' + i, cells: [pr.label || sv.name, fmtQty(pr.qty)] });
        });
      });
      groups.push({ kind: 'group', key: 'P' + pl.id, title: pl.name, meta: inUse.length + ' of ' + (pl.services || []).length + ' service areas in use',
        parts: [tableOf(b, ['Description', 'Quantity'], rows, [80, 20])] });
    });
    if (!groups.length) return [{ kind: 'empty', text: 'No active services on file in ConnectWise for this customer.' }];
    var vis = groups.filter(function (g) { return hidden.indexOf(g.key) < 0; });
    var parts = vis.slice();
    if (groups.length - vis.length) parts.push({ kind: 'hiddenNote', count: groups.length - vis.length, what: 'pillar' });
    return parts;
  }

  function modelComputers(b) {
    var v = val('computers'); if (!v) return pending('computers');
    if (v.configured === false) return [{ kind: 'empty', text: 'Automate is not connected on this server yet.' }];
    if (!v.matched_client) return [{ kind: 'empty', text: 'This customer was not found in Automate.' }];
    var list = v.computers || [];
    if (!list.length) return [{ kind: 'empty', text: 'Automate has no computers on file for this customer.' }];
    var sum = v.summary || {};
    var rows = list.map(function (c) {
      return { key: 'pc' + c.id, tone: String(c.status).toLowerCase() === 'online' ? '' : 'muted',
        cells: [c.name, c.os || '-', c.status || '-', automateWhen(c.last_contact), c.last_user ? prettyUser(c.last_user) : '-'] };
    });
    var k = [{ label: 'Computers', value: sum.total }, { label: 'Online', value: sum.online, tone: 'good' }, { label: 'Offline', value: sum.offline, tone: sum.offline ? 'warn' : '' }];
    if (sum.reboot_needed) k.push({ label: 'Need a reboot', value: sum.reboot_needed, tone: 'warn' });
    return [{ kind: 'kpis', items: k }, tableOf(b, ['Computer', 'Operating system', 'Status', 'Last contact', 'Last user'], rows, [22, 26, 12, 18, 22])];
  }

  function networkMissing(v) {
    if (v.configured === false) return [{ kind: 'empty', text: 'Automate is not connected on this server yet.' }];
    if (!v.matched_client) return [{ kind: 'empty', text: 'This customer was not found in Automate.' }];
    return null;
  }
  function usedBy(d) { return prettyUser(d.last_user) || d.friendly || ''; }
  function makeModel(d) { return [d.make, d.model].filter(Boolean).join(' '); }

  function modelNetwork(b) {
    var v = val('network'); if (!v) return pending('network');
    var miss = networkMissing(v); if (miss) return miss;
    var all = [].concat(v.network || [], v.servers || [], v.computers || []);
    if (!all.length) return [{ kind: 'empty', text: 'Automate has no devices on file for this customer.' }];
    var off = all.filter(function (d) { return !d.online; }).length;
    var parts = [
      { kind: 'kpis', items: [{ label: 'Network devices', value: (v.network || []).length }, { label: 'Servers', value: (v.servers || []).length }, { label: 'Computers', value: (v.computers || []).length }, { label: 'Offline', value: off, tone: off ? 'warn' : 'good' }] },
      { kind: 'map', data: v }
    ];
    if (b.opts.table) {
      numberDevices(v);
      var rows = (v.servers || []).concat(v.computers || []).map(function (d) {
        return { key: 'd' + d.id, cells: [String(d.no), d.name + (d.kind === 'server' ? ' (server)' : ''), usedBy(d) || '-', d.os || '-', d.age_years == null ? '-' : d.age_years.toFixed(1) + ' yrs', disk(d.storage_mb), gb(d.ram_bytes)] };
      });
      parts.push(tableOf(b, ['#', 'Computer', 'Used by', 'Operating system', 'Age', 'Storage', 'RAM'], rows, [5, 20, 18, 25, 10, 11, 11]));
    }
    return parts;
  }

  function freeLicense(name) { return /\b(free|trial|exploratory|viral|developer)\b/i.test(name || ''); }
  function modelLicenses(b) {
    var v = val('itglue'); if (!v) return pending('itglue');
    if (v.configured === false) return [{ kind: 'empty', text: 'IT Glue is not connected on this server yet.' }];
    if (!v.matched_org) return [{ kind: 'empty', text: 'This customer was not found in IT Glue.' }];
    var people = {};
    (v.contacts || []).forEach(function (c) { people[c.id] = c; });
    var lic = (v.licenses || []).filter(function (l) { return !(b.opts.hideFree && freeLicense(l.name)); });
    lic.sort(function (a, c) { return (c.active || 0) - (a.active || 0) || String(a.name).localeCompare(String(c.name)); });
    if (!lic.length) return [{ kind: 'empty', text: 'IT Glue has no Microsoft 365 licenses recorded for this customer.' }];
    var hidden = b.hidden || [];
    var tot = 0, used = 0, avail = 0, parts = [], groups = [];
    lic.forEach(function (l) {
      var total = l.active || 0, consumed = l.consumed || 0;
      // IT Glue's "Unused" count when it has one; otherwise purchased minus assigned.
      var free = (typeof l.unused === 'number' && l.unused > 0) ? l.unused : Math.max(0, total - consumed);
      if (hidden.indexOf('L' + l.id) < 0) { tot += total; used += consumed; avail += free; }
      // Licensed Users from the license record itself (name as IT Glue shows it), with the email from the
      // matching IT Glue contact when there is one. Older server versions send only contact_ids.
      var tagged = (l.users && l.users.length) ? l.users : (l.contact_ids || []).map(function (id) { return { id: id, name: '' }; });
      var users = tagged.map(function (t) {
        var c = people[t.id] || {};
        return { id: t.id, name: t.name || c.name || '', email: c.email || '' };
      }).filter(function (u) { return u.name; });
      users.sort(function (a, c) { return String(a.name).localeCompare(String(c.name)); });
      var rows = users.map(function (u) { return { key: 'u' + l.id + '-' + u.id, cells: [u.name || '-', u.email || '-'] }; });
      var gp = [];
      if (rows.length) gp.push(tableOf(b, ['Assigned to', 'Email'], rows, [40, 60]));
      else if (consumed) gp.push({ kind: 'text', muted: true, text: 'IT Glue does not list who holds these ' + consumed + ' license' + (consumed === 1 ? '' : 's') + '.' });
      if (rows.length && rows.length < consumed) gp.push({ kind: 'text', muted: true, text: 'IT Glue lists ' + rows.length + ' of the ' + consumed + ' assigned users.' });
      gp.push({ kind: 'text', tone: free ? 'good' : 'muted', text: free ? 'Available licenses: ' + free + ' not assigned to anyone.' : 'Available licenses: none.' });
      groups.push({ kind: 'group', key: 'L' + l.id, title: l.name, meta: consumed + ' assigned · ' + free + ' available · ' + total + ' total', parts: gp });
    });
    parts.push({ kind: 'kpis', items: [{ label: 'Licenses', value: tot }, { label: 'Assigned', value: used }, { label: 'Available', value: avail, tone: avail ? 'good' : '' }] });
    var visGroups = groups.filter(function (g) { return hidden.indexOf(g.key) < 0; });
    var hiddenGroups = groups.length - visGroups.length;
    parts = parts.concat(visGroups);
    if (hiddenGroups) parts.push({ kind: 'hiddenNote', count: hiddenGroups, what: 'license type' });
    return parts;
  }

  function modelRiskScan(b) {
    var v = val('scans'); if (!v) return pending('scans');
    var scans = (v.scans || []).slice().sort(function (a, c) { return String(c.uploaded_at).localeCompare(String(a.uploaded_at)); });
    if (!scans.length) return [{ kind: 'kpis', items: [{ label: 'Last risk scan', value: 'None on file', tone: 'bad' }] }, { kind: 'text', muted: true, text: 'No risk scan has been uploaded for this customer yet.' }];
    var last = scans[0], days = daysSince(last.uploaded_at), d = utcToLocal(last.uploaded_at);
    var lastNice = d ? MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() : niceDate(last.uploaded_at);
    var parts = [{ kind: 'kpis', items: [
      { label: 'Last risk scan', value: lastNice, tone: days != null && days > 90 ? 'warn' : 'good' },
      { label: 'Days ago', value: days == null ? '-' : days, tone: days != null && days > 90 ? 'warn' : '' },
      { label: 'Reviewed', value: last.reviewed_at ? 'Yes' : 'Not yet', tone: last.reviewed_at ? 'good' : 'warn' }
    ] }];
    if (days != null && days > 90) parts.push({ kind: 'text', tone: 'warn', text: 'The last scan is more than 90 days old. A new risk scan is due.' });
    if (b.opts.history) {
      var rows = scans.slice(0, 6).map(function (s) {
        var sd = utcToLocal(s.uploaded_at);
        return { key: 's' + s.id, cells: [sd ? MON[sd.getMonth()] + ' ' + sd.getDate() + ', ' + sd.getFullYear() : niceDate(s.uploaded_at), s.original_filename, s.uploaded_by_name || '-', s.reviewed_at ? 'Reviewed by ' + (s.reviewed_by_name || '') : 'Not reviewed'] };
      });
      parts.push({ kind: 'text', muted: true, text: 'Recent scans' });
      parts.push(tableOf(b, ['Date', 'File', 'Uploaded by', 'Review'], rows, [18, 38, 18, 26]));
    }
    return parts;
  }

  function modelImportant(b) {
    var v = val('network'); if (!v) return pending('network');
    var miss = networkMissing(v); if (miss) return miss;
    var devs = [].concat(v.servers || [], v.computers || []);
    var old = devs.filter(function (d) { return d.age_years != null && d.age_years > 3; });
    old.sort(function (a, c) { return c.age_years - a.age_years; });
    if (!old.length) {
      return [{ kind: 'kpis', items: [{ label: 'Older than 3 years', value: 0, tone: 'good' }, { label: 'Computers checked', value: devs.length }] },
        { kind: 'text', tone: 'good', text: 'No computers or servers on the network are older than 3 years.' }];
    }
    var today = todayIso(), expired = 0, priority = 0;
    var rows = old.map(function (d) {
      var warrExp = d.warranty_end && d.warranty_end < today;
      var pri = d.age_years >= 5 || (d.flags || []).indexOf('os_old') >= 0;
      if (warrExp) expired++;
      if (pri) priority++;
      return { key: 'i' + d.id, tone: pri ? 'bad' : 'warn',
        cells: [d.name + (d.kind === 'server' ? ' (server)' : ''), usedBy(d) || '-', makeModel(d) || '-', d.os || '-', d.age_years.toFixed(1) + ' yrs',
          d.warranty_end ? (warrExp ? 'Expired ' : '') + niceDate(d.warranty_end) : 'Not recorded', pri ? 'Replace soon' : 'Plan upgrade'] };
    });
    var k = [{ label: 'Older than 3 years', value: old.length, tone: 'warn' }, { label: 'Of all computers', value: devs.length }];
    if (priority) k.push({ label: 'Replace soon', value: priority, tone: 'bad' });
    if (expired) k.push({ label: 'Warranty expired', value: expired, tone: 'bad' });
    return [{ kind: 'kpis', items: k },
      { kind: 'text', text: 'These computers are more than 3 years old and should be considered for upgrade. "Replace soon" marks devices 5 or more years old or running an older operating system.' },
      tableOf(b, ['Computer', 'Used by', 'Make / model', 'Operating system', 'Age', 'Warranty', 'Recommendation'], rows, [16, 14, 18, 18, 8, 14, 12]),
      { kind: 'text', muted: true, text: 'Age is counted from when the device was added to monitoring in Automate, which usually tracks the purchase date.' }];
  }

  function modelMarketing(b) {
    var docs = b.docs || [];
    if (!docs.length) return [{ kind: 'empty', editOnly: true, text: 'No marketing added yet. Use Add marketing to pick product info, flysheets or other files from the Marketing Hub.' }];
    var max = b.opts.maxPages || 4;
    return docs.map(function (d) {
      var c = S.mkCache[d.id], inner;
      if (!c || c.status === 'loading') inner = [{ kind: 'loading', text: 'Preparing ' + d.name + '…' }];
      else if (c.status === 'error') inner = [{ kind: 'error', text: c.error }];
      else if (c.kind === 'file') inner = [{ kind: 'file', name: d.name }];
      else inner = [{ kind: 'images', items: c.pages.slice(0, max) }];
      return { kind: 'group', key: 'm' + d.id, title: d.name, meta: d.pillar_name || '', parts: inner, removeDoc: d.id, plain: true };
    });
  }

  function modelText(b) {
    var html = sanitizeRich(richHtmlOf(b));
    if (!html) return [{ kind: 'empty', editOnly: true, text: '' }];
    return [{ kind: 'rich', html: html }];
  }

  function modelFor(b) {
    switch (b.type) {
      case 'contacts': return modelContacts(b);
      case 'services': return modelServices(b);
      case 'computers': return modelComputers(b);
      case 'network': return modelNetwork(b);
      case 'licenses': return modelLicenses(b);
      case 'riskscan': return modelRiskScan(b);
      case 'important': return modelImportant(b);
      case 'marketing': return modelMarketing(b);
      case 'text': return modelText(b);
      default: return [];
    }
  }

  // ------------------------------------------------------------------ network map (same drawing as Show Customer Network)
  var ICONS = {
    laptop: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="9" y="5" width="34" height="23" rx="2" stroke-width="2"/><path class="stroke" d="M3 33h46l-4-5H7z" fill="none" stroke-width="2" stroke-linejoin="round"/></svg>',
    desktop: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="8" y="3" width="36" height="25" rx="2" stroke-width="2"/><path class="stroke" d="M26 28v6M17 36h18" stroke-width="2" fill="none" stroke-linecap="round"/></svg>',
    server: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="12" y="2" width="28" height="10" rx="2" stroke-width="2"/><rect class="fill stroke" x="12" y="14" width="28" height="10" rx="2" stroke-width="2"/><rect class="fill stroke" x="12" y="26" width="28" height="10" rx="2" stroke-width="2"/><circle class="stroke" cx="18" cy="7" r="1.5"/><circle class="stroke" cx="18" cy="19" r="1.5"/><circle class="stroke" cx="18" cy="31" r="1.5"/></svg>',
    firewall: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="5" y="15" width="42" height="22" rx="2" stroke-width="2"/><path class="stroke" d="M5 22h42M5 29.5h42M16 15v7M30 15v7M38 22v7.5M22 22v7.5M12 29.5v7.5M30 29.5v7.5" fill="none" stroke-width="1.6"/><path class="stroke" d="M26 2c1 4 6 6 6 10a6 6 0 0 1-12 0c0-2 1-3 2-4 0 2 1 3 2 3 0-3-1-5 2-9z" fill="#ffd7a1" stroke-width="1.8" stroke-linejoin="round"/></svg>',
    'switch': '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="3" y="12" width="46" height="16" rx="2" stroke-width="2"/><path class="stroke" d="M10 18h4v6h-4zM17 18h4v6h-4zM24 18h4v6h-4zM31 18h4v6h-4zM38 18h4v6h-4z" fill="none" stroke-width="1.5"/></svg>',
    wifi: '<svg viewBox="0 0 52 40"><path class="stroke" d="M8 17a26 26 0 0 1 36 0M14 23a17 17 0 0 1 24 0M20 29a8 8 0 0 1 12 0" fill="none" stroke-width="2.2" stroke-linecap="round"/><circle class="stroke" cx="26" cy="34" r="2.4"/></svg>',
    router: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="5" y="18" width="42" height="14" rx="3" stroke-width="2"/><path class="stroke" d="M14 18L10 6M38 18l4-12M26 18V5" stroke-width="2" fill="none" stroke-linecap="round"/><circle class="stroke" cx="14" cy="25" r="1.6"/><circle class="stroke" cx="21" cy="25" r="1.6"/></svg>',
    phone: '<svg viewBox="0 0 52 40"><path class="fill stroke" d="M6 12c0-4 8-7 20-7s20 3 20 7v3c0 1-1 2-2 2h-6c-1 0-2-1-2-2v-2c-4-1-8-1-12-1s-8 0-12 1v2c0 1-1 2-2 2H8c-1 0-2-1-2-2z" stroke-width="2" stroke-linejoin="round"/><rect class="fill stroke" x="12" y="20" width="28" height="16" rx="3" stroke-width="2"/></svg>',
    printer: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="8" y="14" width="36" height="16" rx="2" stroke-width="2"/><path class="stroke" d="M15 14V5h22v9M15 24h22v10H15z" fill="none" stroke-width="2" stroke-linejoin="round"/></svg>',
    generic: '<svg viewBox="0 0 52 40"><rect class="fill stroke" x="6" y="9" width="40" height="22" rx="3" stroke-width="2"/><circle class="stroke" cx="14" cy="20" r="2"/></svg>'
  };
  function iconFor(d) {
    if (d.kind === 'server') return 'server';
    if (d.kind === 'net') {
      var t = (d.type + ' ' + d.template).toLowerCase();
      if (/voip|phone|telephon|\bsip\b|polycom|yealink|grandstream|cisco spa/.test(t)) return 'phone';
      if (/firewall/.test(t)) return 'firewall';
      if (/switch|bridge/.test(t)) return 'switch';
      if (/wireless|access point|wifi|wi-fi|\bap\b/.test(t)) return 'wifi';
      if (/router|gateway/.test(t)) return 'router';
      if (/printer/.test(t)) return 'printer';
      return 'generic';
    }
    var s = (d.name + ' ' + (d.model || '')).toLowerCase();
    return /-lt|lap|book|thinkpad|latitude|elitebook|probook|surface|\bnb\b/.test(s) ? 'laptop' : 'desktop';
  }
  function gb(bytes) { return bytes > 0 ? Math.round(bytes / 1e9) + ' GB' : '-'; }
  function disk(mb) {
    if (!(mb > 0)) return '-';
    var g = mb / 1024;
    return g >= 1000 ? (g / 1024).toFixed(1).replace(/\.0$/, '') + ' TB' : Math.round(g) + ' GB';
  }
  function numberDevices(v) {
    var n = 0;
    ['network', 'servers', 'computers'].forEach(function (k) { (v[k] || []).forEach(function (d) { d.no = ++n; }); });
  }
  function mapHtml(v) {
    numberDevices(v);
    function tile(d) {
      var who = d.kind === 'net' ? d.ip : usedBy(d);
      var line = d.kind === 'net' ? (d.template || d.type) : (makeModel(d) || d.os);
      var old = d.kind !== 'net' && d.age_years != null && d.age_years > 3;
      return '<div class="cr-tile ' + (d.online ? 'on' : 'off') + (old ? ' old' : '') + '">' +
        '<span class="no">' + d.no + '</span><span class="st ' + (d.online ? 'on' : 'off') + '"></span>' +
        '<div class="ico">' + ICONS[iconFor(d)] + '</div>' +
        '<div class="nm">' + esc(d.name) + '</div>' +
        (line ? '<div class="md">' + esc(line) + '</div>' : '') +
        (who ? '<div class="who">' + esc(who) + '</div>' : '') +
        (d.online ? '' : '<div class="offtag">OFFLINE' + (d.offline_days >= 1 ? ' · ' + d.offline_days + 'd' : '') + '</div>') +
        (old ? '<div class="agetag">' + d.age_years.toFixed(1) + ' YRS</div>' : '') + '</div>';
    }
    var bands = [];
    if ((v.network || []).length) bands.push('<div class="cr-band net"><span class="cr-band-label">Network devices</span>' + v.network.map(tile).join('') + '</div>');
    if ((v.servers || []).length) bands.push('<div class="cr-band srv"><span class="cr-band-label">Servers</span>' + v.servers.map(tile).join('') + '</div>');
    if ((v.computers || []).length) bands.push('<div class="cr-band pcs"><span class="cr-band-label">Computers</span>' + v.computers.map(tile).join('') + '</div>');
    return '<div class="cr-map"><div class="cr-pyramid">' + bands.join('<div class="cr-stem"></div>') + '</div>' +
      '<div class="cr-map-legend"><span><i class="cr-dot on"></i>Online</span><span><i class="cr-dot off"></i>Offline</span><span><i class="cr-dot old"></i>Older than 3 years</span><span>As of ' + esc(niceDate(v.generated_at)) + '</span></div></div>';
  }

  // ------------------------------------------------------------------ HTML drawing
  function partsHtml(parts, b, edit) {
    return parts.map(function (p) { return partHtml(p, b, edit); }).join('');
  }
  function partHtml(p, b, edit) {
    switch (p.kind) {
      case 'loading': return '<div class="cr-loading"><span class="cr-spin"></span>' + esc(p.text) + '</div>';
      case 'error': return '<div class="cr-error">' + esc(p.text) + (edit ? ' <button type="button" class="cr-link cr-ctl" data-act="retry">Try again</button>' : '') + '</div>';
      case 'empty': return p.editOnly && !edit ? '' : (p.text ? '<div class="cr-empty">' + esc(p.text) + '</div>' : '');
      case 'text': return '<p class="cr-p' + (p.muted ? ' muted' : '') + (p.tone ? ' tone-' + p.tone : '') + '">' + esc(p.text).replace(/\n/g, '<br>') + '</p>';
      case 'kpis': return '<div class="cr-kpis cr-avoid">' + p.items.map(function (k) {
        return '<div class="cr-kpi' + (k.tone ? ' tone-' + k.tone : '') + '"><div class="v">' + esc(k.value) + '</div><div class="l">' + esc(k.label) + '</div></div>';
      }).join('') + '</div>';
      case 'table':
        var h = '<table class="cr-table"><thead><tr>' + p.head.map(function (x, i) { return '<th' + (p.widths ? ' style="width:' + p.widths[i] + '%"' : '') + '>' + esc(x) + '</th>'; }).join('') + (edit ? '<th class="cr-ctl cr-x-col"></th>' : '') + '</tr></thead><tbody>';
        h += p.rows.map(function (r) {
          return '<tr' + (r.tone ? ' class="tone-' + r.tone + '"' : '') + '>' + r.cells.map(function (c) { return '<td>' + esc(c) + '</td>'; }).join('') +
            (edit ? '<td class="cr-ctl cr-x-col"><button type="button" class="cr-x" data-act="hide" data-key="' + esc(r.key) + '" title="Leave this row out of the report">×</button></td>' : '') + '</tr>';
        }).join('');
        h += '</tbody></table>';
        if (!p.rows.length) h += '<div class="cr-empty">Every row is hidden.</div>';
        if (p.hidden && edit) h += '<button type="button" class="cr-link cr-ctl" data-act="unhide">Show ' + p.hidden + ' hidden row' + (p.hidden === 1 ? '' : 's') + '</button>';
        return h;
      case 'hiddenNote': return edit ? '<button type="button" class="cr-link cr-ctl" data-act="unhide">Show ' + p.count + ' hidden ' + p.what + (p.count === 1 ? '' : 's') + '</button>' : '';
      case 'group':
        var gh = '<div class="cr-group-h"><b>' + esc(p.title) + '</b>' + (p.meta ? '<span>' + esc(p.meta) + '</span>' : '') +
          (edit ? (p.removeDoc ? '<button type="button" class="cr-x cr-ctl" data-act="mk-remove" data-doc="' + esc(p.removeDoc) + '" title="Remove this file">×</button>'
            : '<button type="button" class="cr-x cr-ctl" data-act="hide" data-key="' + esc(p.key) + '" title="Leave this out of the report">×</button>') : '') + '</div>';
        // On export the header travels with its first piece, so a heading is never left alone at the foot of a page.
        var gp = p.parts.map(function (x) { return partHtml(x, b, edit); });
        var gbody = edit || !gp.length ? gh + gp.join('') : '<div class="cr-avoid">' + gh + gp[0] + '</div>' + gp.slice(1).join('');
        return '<div class="cr-group' + (p.plain ? ' plain' : '') + '">' + gbody + '</div>';
      case 'map': return mapHtml(p.data);
      case 'rich': return '<div class="cr-rich">' + p.html + '</div>';
      case 'images': return '<div class="cr-images">' + p.items.map(function (im) { return '<img class="cr-avoid" src="' + im.src + '" alt="">'; }).join('') + '</div>';
      case 'file': return '<div class="cr-file"><b>' + esc(p.name) + '</b><span>This file type can\'t be shown inside the report. Send it to the customer separately.</span></div>';
      default: return '';
    }
  }

  function blockOptionsHtml(b) {
    var h = '';
    function chk(opt, label) { return '<label class="cr-opt"><input type="checkbox" data-opt="' + opt + '"' + (b.opts[opt] ? ' checked' : '') + '> ' + label + '</label>'; }
    if (b.type === 'licenses') h += chk('hideFree', 'Hide free and trial licenses');
    if (b.type === 'network') h += chk('table', 'Include the computer list');
    if (b.type === 'riskscan') h += chk('history', 'Show recent scans');
    if (b.type === 'marketing') {
      h += '<button type="button" class="cr-btn sm" data-act="mk-open">+ Add marketing</button>' +
        '<label class="cr-opt">Pages per PDF <select data-opt-sel="maxPages">' + [1, 2, 4, 8].map(function (n) { return '<option value="' + n + '"' + ((b.opts.maxPages || 4) === n ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select></label>';
    }
    return h;
  }

  function blockHtml(b, i, edit) {
    var def = elementDef(b.type) || { name: b.type };
    if (b.type === 'pagebreak') {
      return edit
        ? '<section class="cr-block cr-pb" data-id="' + b.id + '"><div class="cr-block-bar cr-ctl"><span class="cr-grip" draggable="true" title="Drag to move">⠿</span><span class="cr-pb-line">Page break</span>' + moveBtns(i) + '</div></section>'
        : '<div class="html2pdf__page-break cr-pb-out"></div>';
    }
    if (!edit) {
      var parts = modelFor(b);
      var notes = String(b.notes || '').trim();
      var pieces = parts.map(function (x) { return partHtml(x, b, false); }).filter(Boolean);
      if (!pieces.length && !notes && !b.title) return '';
      var head = b.title ? '<h2>' + esc(b.title) + '</h2>' : '';
      return '<section class="cr-block" data-id="' + b.id + '">' +
        '<div class="cr-block-body"><div class="cr-avoid">' + head + (pieces[0] || '') + '</div>' + pieces.slice(1).join('') + '</div>' +
        (notes ? '<div class="cr-notes-out"><b>Notes</b>' + esc(notes).replace(/\n/g, '<br>') + '</div>' : '') + '</section>';
    }
    return '<section class="cr-block" data-id="' + b.id + '">' +
      '<div class="cr-block-bar cr-ctl"><span class="cr-grip" draggable="true" title="Drag to move">⠿</span><span class="cr-kind">' + esc(def.name) + '</span>' +
        '<span class="cr-opts">' + blockOptionsHtml(b) + '</span>' + moveBtns(i) + '</div>' +
      '<input class="cr-block-title" data-id="' + b.id + '" value="' + esc(b.title) + '" placeholder="' + (b.type === 'text' ? 'Heading (optional)' : 'Section title') + '" maxlength="160">' +
      (b.type === 'text' ? richEditorHtml(b)
        : '<div class="cr-block-body">' + partsHtml(modelFor(b), b, true) + '</div>' +
          '<textarea class="cr-notes" data-id="' + b.id + '" rows="1" placeholder="Talking points or notes for this section (optional)">' + esc(b.notes || '') + '</textarea>') +
      '</section>';
  }
  function richEditorHtml(b) {
    function btn(cmd, label, title, extra) { return '<button type="button" class="cr-rt-btn" data-act="rt" data-cmd="' + cmd + '" title="' + title + '"' + (extra || '') + '>' + label + '</button>'; }
    function size(sz, label) { return '<button type="button" class="cr-rt-btn cr-rt-img-only" data-act="rt-size" data-size="' + sz + '" title="Picture size: ' + label + '" disabled>' + label + '</button>'; }
    return '<div class="cr-rt-bar cr-ctl" data-id="' + b.id + '">' +
        btn('bold', '<b>B</b>', 'Bold (Ctrl+B)') + btn('italic', '<i>I</i>', 'Italic (Ctrl+I)') + btn('underline', '<u>U</u>', 'Underline (Ctrl+U)') +
        '<span class="cr-rt-sep"></span>' + btn('heading', 'H', 'Heading') + btn('insertUnorderedList', '• List', 'Bulleted list') + btn('insertOrderedList', '1. List', 'Numbered list') +
        btn('removeFormat', '⌫ Clear', 'Clear formatting') +
        '<span class="cr-rt-sep"></span><button type="button" class="cr-rt-btn" data-act="rt-img" title="Insert a picture (or paste / drag one in)">🖼 Picture</button>' +
        size('s', 'Small') + size('m', 'Medium') + size('l', 'Full') +
        '<button type="button" class="cr-rt-btn cr-rt-img-only" data-act="rt-img-del" title="Remove the selected picture" disabled>✕</button>' +
        '<span class="cr-rt-status"></span></div>' +
      '<div class="cr-rich-edit cr-rich" contenteditable="true" data-id="' + b.id + '" data-placeholder="Type your text. Paste or drag pictures in, or use Picture.">' + sanitizeRich(richHtmlOf(b)) + '</div>';
  }

  function moveBtns(i) {
    return '<span class="cr-move">' +
      '<button type="button" class="cr-icon-btn" data-act="up" title="Move up"' + (i === 0 ? ' disabled' : '') + '>↑</button>' +
      '<button type="button" class="cr-icon-btn" data-act="down" title="Move down"' + (i === S.blocks.length - 1 ? ' disabled' : '') + '>↓</button>' +
      '<button type="button" class="cr-icon-btn danger" data-act="remove" title="Remove from the report">✕</button></span>';
  }

  function docHeaderHtml(edit) {
    var who = S.user ? S.user.name : '';
    return '<header class="cr-doc-head"><img class="cr-logo" src="' + LOGO + '" alt="CodeBlue Technology">' +
      (edit ? '<input id="cr-title" class="cr-title-in" value="' + esc(S.title) + '" maxlength="160" placeholder="Report title">' : '<h1>' + esc(S.title) + '</h1>') +
      '<div class="cr-doc-meta"><span>Prepared for <b>' + esc(S.customer ? S.customer.name : '') + '</b></span><span>' + esc(todayNice()) + '</span>' + (who ? '<span>Prepared by ' + esc(who) + '</span>' : '') + '</div></header>';
  }

  function docHtml(edit) {
    var blocks = S.blocks.map(function (b, i) { return blockHtml(b, i, edit); }).join('');
    if (edit && !S.blocks.length) {
      blocks = '<div class="cr-drop-empty">Drag elements here from the left, or <button type="button" class="cr-link" data-act="standard">start with the standard check-in</button>.</div>';
    }
    return docHeaderHtml(edit) + '<div id="cr-blocks" class="cr-blocks">' + blocks + '</div>';
  }

  function trayHtml() {
    return '<aside class="cr-tray"><div class="cr-tray-h">Report elements</div><div class="cr-tray-sub">Drag onto the report, or click +.</div>' +
      ELEMENTS.map(function (e) {
        return '<div class="cr-tray-item" draggable="true" data-type="' + e.type + '">' +
          '<span class="cr-tray-ico"><svg viewBox="0 0 24 24">' + TRAY_ICONS[e.icon] + '</svg></span>' +
          '<span class="cr-tray-txt"><b>' + esc(e.name) + '</b><span>' + esc(e.desc) + '</span></span>' +
          '<button type="button" class="cr-tray-add" data-act="add" data-type="' + e.type + '" title="Add to the end of the report">+</button></div>';
      }).join('') +
      '<div class="cr-tray-foot"><button type="button" class="cr-btn ghost wide" data-act="standard">Add the standard check-in set</button>' +
      '<button type="button" class="cr-btn ghost wide" data-act="refresh">Refresh data</button></div></aside>';
  }

  function saveStatusText() {
    if (S.saving) return 'Saving…';
    if (S.saveError) return S.saveError;
    if (S.dirty) return 'Unsaved changes';
    if (S.report && S.report.id) return 'Draft saved' + (S.savedAt ? ' ' + S.savedAt : '');
    return 'New report: saves when you make a change';
  }

  function topbarHtml() {
    var opts = '<option value="new"' + (!S.report || !S.report.id ? ' selected' : '') + '>' + (!S.report || !S.report.id ? 'New report (not saved yet)' : '+ Start a new report') + '</option>' +
      S.reports.map(function (r) {
        return '<option value="' + r.id + '"' + (S.report && S.report.id === r.id ? ' selected' : '') + '>' + esc(r.title) + ' · ' + esc(whenShort(r.updated_at)) + (r.final_saved_at ? ' · final saved' : '') + '</option>';
      }).join('');
    var fin = S.report && S.report.final_saved_at ? '<span class="cr-final-tag">Final saved to Documents ' + esc(whenShort(S.report.final_saved_at)) + '</span>' : '';
    return '<div class="cr-top">' +
      '<div class="cr-top-l"><a class="cr-back" href="index.html' + (S.customer && S.customer.connectwise_id ? '?cw_company=' + encodeURIComponent(S.customer.connectwise_id) : '') + '">← '+ esc(S.customer ? S.customer.name : 'Relationships') + '</a>' +
        '<div class="cr-top-title">Check-in Report Writer</div></div>' +
      '<div class="cr-top-r">' +
        '<select id="cr-report-sel" class="cr-select" title="Saved reports for this customer">' + opts + '</select>' +
        (S.report && S.report.id ? '<button type="button" class="cr-btn ghost" data-act="report-dup" title="Start a new report with this layout">Duplicate</button><button type="button" class="cr-btn ghost" data-act="report-delete">Delete</button>' : '') +
        '<span class="cr-save-state' + (S.saveError ? ' err' : '') + '" id="cr-save-state">' + esc(saveStatusText()) + '</span>' + fin +
        '<div class="cr-export"><button type="button" class="cr-btn" data-act="export-menu">Export ▾</button>' +
          (S.exportMenu ? '<div class="cr-menu"><button type="button" data-act="export" data-fmt="pdf">PDF</button><button type="button" data-act="export" data-fmt="docx">Word (.docx)</button><button type="button" data-act="export" data-fmt="pptx">PowerPoint (.pptx)</button></div>' : '') +
        '</div>' +
        '<button type="button" class="cr-btn primary" data-act="final-open">Save final to Client Documents</button>' +
      '</div></div>';
  }

  function render() {
    root.innerHTML = topbarHtml() +
      (S.flash ? '<div class="cr-flash ' + (S.flash.bad ? 'bad' : '') + '">' + S.flash.html + ' <button type="button" class="cr-link" data-act="flash-close">Dismiss</button></div>' : '') +
      '<div class="cr-main">' + trayHtml() + '<div class="cr-canvas" id="cr-canvas"><div class="cr-paper" id="cr-paper">' + docHtml(true) + '</div></div></div>' +
      '<div id="cr-modal">' + modalHtml() + '</div>' +
      (S.busy ? '<div class="cr-busy"><div><span class="cr-spin big"></span>' + esc(S.busy) + '</div></div>' : '');
    autoGrowAll();
  }
  function renderTop() {
    var t = root.querySelector('.cr-top');
    if (!t) return render();
    var tmp = document.createElement('div');
    tmp.innerHTML = topbarHtml();
    t.parentNode.replaceChild(tmp.firstChild, t);
  }
  function renderBlocks() {
    var c = el('cr-blocks');
    if (!c) return render();
    var tmp = document.createElement('div');
    tmp.innerHTML = docHtml(true);
    c.innerHTML = tmp.querySelector('#cr-blocks').innerHTML;
    autoGrowAll();
  }
  function refreshBlockBody(b) {
    var sec = root.querySelector('.cr-block[data-id="' + b.id + '"] .cr-block-body');
    if (sec) sec.innerHTML = partsHtml(modelFor(b), b, true);
  }
  function refreshBodies(src) {
    S.blocks.forEach(function (b) {
      var def = elementDef(b.type);
      if (!src || (def && def.src === src)) refreshBlockBody(b);
    });
  }
  function refreshMarketing() { S.blocks.forEach(function (b) { if (b.type === 'marketing') refreshBlockBody(b); }); }
  function renderModal() { var m = el('cr-modal'); if (m) m.innerHTML = modalHtml(); }
  function autoGrow(t) { t.style.height = 'auto'; t.style.height = Math.max(t.scrollHeight, 34) + 'px'; }
  function autoGrowAll() { Array.prototype.forEach.call(root.querySelectorAll('textarea.cr-notes, textarea.cr-text'), autoGrow); }

  // ------------------------------------------------------------------ editing
  function newBlock(type) {
    var def = elementDef(type);
    var b = { id: uid(), type: type, title: type === 'pagebreak' ? '' : def.name, notes: '', hidden: [], opts: {} };
    if (type === 'licenses') { b.title = 'Microsoft 365 License Usage'; b.opts.hideFree = true; }
    if (type === 'important') b.title = 'Important Items: Computers Older Than 3 Years';
    if (type === 'riskscan') { b.title = 'Risk Scan'; b.opts.history = true; }
    if (type === 'network') { b.title = 'Customer Network'; b.opts.table = false; }
    if (type === 'computers') b.title = 'Computers';
    if (type === 'services') b.title = 'Active Services';
    if (type === 'contacts') b.title = 'Active Contacts';
    if (type === 'marketing') { b.title = 'Recommended for You'; b.docs = []; b.opts.maxPages = 4; }
    if (type === 'text') { b.title = ''; b.html = ''; }
    return b;
  }
  function insertBlock(type, index) {
    var b = newBlock(type);
    if (index == null || index < 0 || index > S.blocks.length) index = S.blocks.length;
    S.blocks.splice(index, 0, b);
    changed(true);
    var def = elementDef(type);
    if (def && def.src) ensureSource(def.src);
    if (type === 'marketing') openMarketing(b.id);
    setTimeout(function () {
      var sec = root.querySelector('.cr-block[data-id="' + b.id + '"]');
      if (sec && sec.scrollIntoView) sec.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      var inp = sec && sec.querySelector(type === 'text' ? '.cr-rich-edit' : '.cr-block-title');
      if (type === 'text' && inp) inp.focus();
    }, 30);
    return b;
  }
  function moveBlock(id, toIndex) {
    var from = -1;
    S.blocks.forEach(function (b, i) { if (b.id === id) from = i; });
    if (from < 0) return;
    var b = S.blocks.splice(from, 1)[0];
    if (toIndex > from) toIndex--;
    S.blocks.splice(Math.max(0, Math.min(toIndex, S.blocks.length)), 0, b);
    changed(true);
  }
  function addStandard() {
    STANDARD.forEach(function (t) { S.blocks.push(newBlock(t)); });
    changed(true);
    ensureAll();
  }

  var saveTimer = null;
  function changed(structural) {
    S.dirty = true;
    if (structural) renderBlocks();
    var st = el('cr-save-state');
    if (st) { st.textContent = saveStatusText(); st.className = 'cr-save-state'; }
    clearTimeout(saveTimer);
    saveTimer = setTimeout(saveNow, 1200);
  }
  function stateForSave() {
    return { v: 1, blocks: S.blocks.map(function (b) {
      var o = { id: b.id, type: b.type, title: b.title || '', notes: b.notes || '', hidden: b.hidden || [], opts: b.opts || {} };
      if (b.type === 'text') o.html = sanitizeRich(richHtmlOf(b));
      if (b.type === 'marketing') o.docs = (b.docs || []).map(function (d) { return { id: d.id, name: d.name, ext: d.ext, pillar_name: d.pillar_name || '' }; });
      return o;
    }) };
  }
  var savingP = null;
  function saveNow() {
    clearTimeout(saveTimer);
    if (savingP) return savingP.then(function () { return S.dirty ? saveNow() : null; });
    if (!S.dirty && S.report && S.report.id) return Promise.resolve();
    S.saving = true; S.saveError = '';
    var st = el('cr-save-state'); if (st) st.textContent = saveStatusText();
    S.dirty = false;
    savingP = apiPost('api/checkin-reports.php?action=save', { id: S.report && S.report.id ? S.report.id : 0, customer_id: customerId, title: S.title, state: stateForSave() }).then(function (d) {
      var isNew = !S.report || !S.report.id;
      S.report = d.report;
      var now = new Date();
      S.savedAt = (now.getHours() % 12 || 12) + ':' + ('0' + now.getMinutes()).slice(-2) + (now.getHours() >= 12 ? ' PM' : ' AM');
      var found = false;
      S.reports = S.reports.map(function (r) { if (r.id === d.report.id) { found = true; return d.report; } return r; });
      if (!found) S.reports.unshift(d.report);
      if (isNew) history.replaceState(null, '', 'checkin-report.html?customer=' + customerId + '&report=' + d.report.id);
    }).catch(function (e) {
      S.dirty = true;
      S.saveError = 'Not saved: ' + e.message;
    }).then(function () {
      S.saving = false; savingP = null;
      renderTop();
    });
    return savingP;
  }

  function openReport(id) {
    S.busy = 'Opening the report…'; render();
    api('api/checkin-reports.php?action=get&id=' + encodeURIComponent(id)).then(function (d) {
      S.report = d.report;
      S.title = d.report.title;
      S.blocks = (d.report.state.blocks || []).filter(function (b) { return elementDef(b.type); }).map(function (b) {
        b.hidden = b.hidden || []; b.opts = b.opts || {}; if (b.type === 'marketing') b.docs = b.docs || [];
        if (b.type === 'text' && b.html == null) b.html = textToHtml(b.text);
        return b;
      });
      S.dirty = false; S.saveError = ''; S.savedAt = null;
      history.replaceState(null, '', 'checkin-report.html?customer=' + customerId + '&report=' + id);
    }).catch(function (e) {
      S.flash = { bad: true, html: esc(e.message) };
    }).then(function () { S.busy = ''; render(); ensureAll(); });
  }
  function startNew(copyFrom) {
    S.report = null; S.dirty = false; S.saveError = ''; S.savedAt = null;
    S.title = 'Customer Check-in Report';
    S.blocks = (copyFrom || []).map(function (b) {
      var c = JSON.parse(JSON.stringify(b));
      c.id = uid(); c.notes = ''; c.hidden = [];
      if (c.type === 'text') { c.text = ''; c.html = ''; }
      return c;
    });
    history.replaceState(null, '', 'checkin-report.html?customer=' + customerId);
    render();
    ensureAll();
  }

  // ------------------------------------------------------------------ marketing picker
  var MK = { pillars: [], folders: [], loaded: false, error: '', pillar: '', folderId: 0, docs: null, docsLoading: false, q: '', results: null, searching: false };
  function openMarketing(blockId) {
    S.modal = { kind: 'marketing', blockId: blockId };
    renderModal();
    if (!MK.loaded) {
      api('/marketing/api/folders.php?action=list').then(function (d) {
        MK.pillars = d.pillars || []; MK.folders = d.folders || []; MK.loaded = true;
        if (!MK.pillar && MK.pillars.length) MK.pillar = MK.pillars[0].id;
      }).catch(function (e) { MK.error = e.message; }).then(renderModal);
    }
    setTimeout(function () { var q = el('cr-mk-q'); if (q) q.focus(); }, 30);
  }
  function mkFolderTree(pillar) {
    var out = [];
    function walk(parent, depth) {
      MK.folders.filter(function (f) { return f.pillar === pillar && (f.parent_id || 0) === parent; }).forEach(function (f) {
        out.push({ f: f, depth: depth }); walk(f.id, depth + 1);
      });
    }
    walk(0, 0);
    return out;
  }
  function pillarName(id) { for (var i = 0; i < MK.pillars.length; i++) if (MK.pillars[i].id === id) return MK.pillars[i].name; return ''; }
  function mkDocRow(d, b) {
    var added = (b.docs || []).some(function (x) { return x.id === d.id; });
    var ext = String(d.ext || '').toUpperCase();
    return '<div class="cr-mk-doc"><span class="cr-mk-ext">' + esc(ext) + '</span><span class="cr-mk-name">' + esc(d.original_filename) +
      (d.folder_name ? '<small>' + esc(pillarName(d.pillar) + ' › ' + d.folder_name) + '</small>' : '') + '</span>' +
      (added ? '<span class="cr-mk-added">Added</span>' : '<button type="button" class="cr-btn sm" data-act="mk-add" data-doc="' + d.id + '" data-name="' + esc(d.original_filename) + '" data-ext="' + esc(d.ext) + '" data-pillar="' + esc(d.pillar || MK.pillar) + '">Add</button>') + '</div>';
  }
  function modalHtml() {
    var m = S.modal;
    if (!m) return '';
    if (m.kind === 'marketing') {
      var b = blockById(m.blockId);
      if (!b) return '';
      var h = '<div class="cr-modal-bg" data-act="modal-close"></div><div class="cr-modal wide"><div class="cr-modal-h"><b>Add marketing</b><button type="button" class="cr-icon-btn" data-act="modal-close">✕</button></div>';
      h += '<div class="cr-modal-sub">Pick files from the Marketing Hub. Pictures and PDFs (product info, flysheets) appear in the report; other file types are listed so you can send them separately.</div>';
      h += '<input id="cr-mk-q" class="cr-input" placeholder="Search all marketing by file name…" value="' + esc(MK.q) + '">';
      if (MK.error) h += '<div class="cr-error">' + esc(MK.error) + '</div>';
      else if (!MK.loaded) h += '<div class="cr-loading"><span class="cr-spin"></span>Loading the Marketing Hub…</div>';
      else if (MK.q.trim()) {
        h += '<div class="cr-mk-list">' + (MK.searching && !MK.results ? '<div class="cr-loading"><span class="cr-spin"></span>Searching…</div>'
          : (MK.results && MK.results.length ? MK.results.map(function (d) { return mkDocRow(d, b); }).join('') : '<div class="cr-empty">No marketing files match that search.</div>')) + '</div>';
      } else {
        h += '<div class="cr-mk-pillars">' + MK.pillars.map(function (p) { return '<button type="button" class="cr-chip' + (MK.pillar === p.id ? ' on' : '') + '" data-act="mk-pillar" data-pillar="' + esc(p.id) + '">' + esc(p.name) + '</button>'; }).join('') + '</div>';
        var tree = mkFolderTree(MK.pillar);
        h += '<div class="cr-mk-cols"><div class="cr-mk-folders">' + (tree.length ? tree.map(function (t) {
          return '<button type="button" class="cr-mk-folder' + (MK.folderId === t.f.id ? ' on' : '') + '" style="padding-left:' + (10 + t.depth * 14) + 'px" data-act="mk-folder" data-folder="' + t.f.id + '">' + esc(t.f.name) + '</button>';
        }).join('') : '<div class="cr-empty">No folders in this pillar yet.</div>') + '</div><div class="cr-mk-list">';
        if (!MK.folderId) h += '<div class="cr-empty">Choose a folder.</div>';
        else if (MK.docsLoading) h += '<div class="cr-loading"><span class="cr-spin"></span>Loading…</div>';
        else if (MK.docs && MK.docs.length) h += MK.docs.map(function (d) { return mkDocRow(d, b); }).join('');
        else h += '<div class="cr-empty">This folder has no files.</div>';
        h += '</div></div>';
      }
      h += '<div class="cr-modal-f"><span class="cr-muted">' + (b.docs || []).length + ' on this section</span><button type="button" class="cr-btn primary" data-act="modal-close">Done</button></div></div>';
      return h;
    }
    if (m.kind === 'final') {
      var name = m.name;
      return '<div class="cr-modal-bg" data-act="modal-close"></div><div class="cr-modal"><div class="cr-modal-h"><b>Save final to Client Documents</b><button type="button" class="cr-icon-btn" data-act="modal-close">✕</button></div>' +
        '<div class="cr-modal-sub">Saves this report to ' + esc(S.customer.name) + '’s Documents (category Check-in Report) and attaches it to the company in ConnectWise.</div>' +
        '<div class="cr-field"><div class="cr-lbl">Format</div><div class="cr-radios">' +
          [['pdf', 'PDF'], ['docx', 'Word'], ['pptx', 'PowerPoint']].map(function (f) {
            return '<label class="cr-radio' + (m.fmt === f[0] ? ' on' : '') + '"><input type="radio" name="cr-fmt" value="' + f[0] + '"' + (m.fmt === f[0] ? ' checked' : '') + '> ' + f[1] + '</label>';
          }).join('') + '</div></div>' +
        '<div class="cr-field"><div class="cr-lbl">File name</div><div class="cr-fname"><input id="cr-final-name" class="cr-input" value="' + esc(name) + '" maxlength="120"><span>.' + m.fmt + '</span></div></div>' +
        (m.error ? '<div class="cr-error">' + esc(m.error) + '</div>' : '') +
        '<div class="cr-modal-f"><button type="button" class="cr-btn ghost" data-act="modal-close">Cancel</button><button type="button" class="cr-btn primary" data-act="final-save">Save to Client Documents</button></div></div>';
    }
    return '';
  }
  var mkSearchTimer = null;
  function mkSearch() {
    clearTimeout(mkSearchTimer);
    var q = MK.q.trim();
    if (!q) { MK.results = null; renderModal(); refocusSearch(); return; }
    MK.searching = true;
    mkSearchTimer = setTimeout(function () {
      api('/marketing/api/documents.php?action=search&q=' + encodeURIComponent(q)).then(function (d) {
        if (MK.q.trim() !== q) return;
        MK.results = d.documents || [];
      }).catch(function (e) { MK.results = []; MK.error = e.message; }).then(function () { MK.searching = false; renderModal(); refocusSearch(); });
    }, 250);
  }
  function refocusSearch() { var q = el('cr-mk-q'); if (q) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); } }

  // ------------------------------------------------------------------ export
  function waitForData(timeoutMs) {
    ensureAll();
    var start = Date.now();
    return new Promise(function (resolve) {
      (function check() {
        var busy = Object.keys(S.data).some(function (k) { return S.data[k].status === 'loading'; }) ||
          Object.keys(S.mkCache).some(function (k) { return S.mkCache[k].status === 'loading'; });
        if (!busy || Date.now() - start > timeoutMs) return resolve();
        setTimeout(check, 400);
      })();
    });
  }
  function waitImages(node) {
    var imgs = Array.prototype.slice.call(node.querySelectorAll('img'));
    return Promise.all(imgs.map(function (im) {
      return im.complete ? null : new Promise(function (r) { im.onload = im.onerror = r; });
    }));
  }
  function offscreen(widthPx, html) {
    var host = document.createElement('div');
    host.className = 'cr-export-host';
    host.style.width = widthPx + 'px';
    host.innerHTML = '<div class="cr-paper cr-exporting">' + html + '</div>';
    document.body.appendChild(host);
    return host;
  }
  function logoData() {
    return fetch(LOGO, { credentials: 'same-origin' }).then(function (r) { return r.blob(); }).then(blobToDataUrl).then(function (src) {
      return imageSize(src).then(function (sz) { return { src: src, w: sz.w, h: sz.h }; });
    }).catch(function () { return null; });
  }
  // Pictures of each network map, for Word and PowerPoint.
  function mapImages() {
    var needs = S.blocks.filter(function (b) { return b.type === 'network' && val('network') && !networkMissing(val('network')); });
    if (!needs.length) return Promise.resolve({});
    return loadScript(LIB.html2canvas).then(function () {
      var host = offscreen(1100, '<div class="cr-block">' + mapHtml(val('network')) + '</div>');
      var target = host.querySelector('.cr-map');
      return atTop(function () { return window.html2canvas(target, { scale: 2, backgroundColor: '#ffffff', logging: false, scrollX: 0, scrollY: 0 }); }).then(function (canvas) {
        host.remove();
        var img = { src: canvas.toDataURL('image/png'), w: canvas.width, h: canvas.height };
        var out = {};
        needs.forEach(function (b) { out[b.id] = img; });
        return out;
      }, function (e) { host.remove(); throw e; });
    });
  }

  // html2canvas measures from the top of the page, so captures run with the window scrolled to the top.
  function atTop(fn) {
    var x = window.scrollX, y = window.scrollY;
    window.scrollTo(0, 0);
    var restore = function () { window.scrollTo(x, y); };
    return Promise.resolve().then(fn).then(function (v) { restore(); return v; }, function (e) { restore(); throw e; });
  }

  function buildPdf() {
    return loadScript(LIB.html2pdf).then(function () {
      var host = offscreen(720, docHtml(false));
      var out = null;
      return waitImages(host).then(function () {
        return atTop(function () { return window.html2pdf().set({
          margin: [0.5, 0.5, 0.6, 0.5],
          image: { type: 'jpeg', quality: 0.95 },
          html2canvas: { scale: 2, backgroundColor: '#ffffff', logging: false, scrollX: 0, scrollY: 0 },
          jsPDF: { unit: 'in', format: 'letter', orientation: 'portrait' },
          pagebreak: { mode: ['css', 'legacy'], avoid: ['tr', '.cr-avoid', 'h2', '.cr-tile'] }
        }).from(host.firstChild).toPdf().get('pdf').then(function (pdf) {
          var n = pdf.internal.getNumberOfPages();
          for (var i = 1; i <= n; i++) {
            pdf.setPage(i);
            pdf.setFontSize(8); pdf.setTextColor(120);
            pdf.text(S.customer.name + ' · ' + S.title, 0.5, 10.65);
            pdf.text('Page ' + i + ' of ' + n, 8.0, 10.65, { align: 'right' });
          }
          out = pdf.output('blob');
        }); });
      }).then(function () { host.remove(); if (!out) throw new Error('The PDF could not be made.'); return out; }, function (e) { host.remove(); throw e; });
    });
  }

  // Shared walk over the report for Word and PowerPoint.
  function exportModel() {
    return S.blocks.map(function (b) {
      if (b.type === 'pagebreak') return { b: b, pagebreak: true };
      var parts = modelFor(b).filter(function (p) { return !(p.kind === 'empty' && p.editOnly) && p.kind !== 'hiddenNote'; });
      return { b: b, title: b.title || '', parts: parts, notes: String(b.notes || '').trim() };
    });
  }

  function buildDocx() {
    return Promise.all([loadScript(LIB.docx), logoData(), mapImages(), richImages()]).then(function (res) {
      var D = window.docx, logo = res[1], maps = res[2], pics = res[3];
      var FONT = 'Calibri', MAXW = 670, MAXH = 860;
      function run(text, o) { o = o || {}; return new D.TextRun({ text: String(text == null ? '' : text), bold: !!o.bold, italics: !!o.italics, size: o.size || 21, color: o.color || '1A2238', font: FONT }); }
      function para(text, o) {
        o = o || {};
        var lines = String(text).split('\n'), kids = [];
        lines.forEach(function (l, i) { kids.push(new D.TextRun({ text: l, bold: !!o.bold, italics: !!o.italics, size: o.size || 21, color: o.color || '1A2238', font: FONT, break: i ? 1 : 0 })); });
        return new D.Paragraph({ children: kids, spacing: { after: o.after == null ? 120 : o.after, before: o.before || 0 }, heading: o.heading, keepNext: !!o.keepNext });
      }
      function img(im, maxW, maxH) {
        var w = im.w, h = im.h, r = Math.min(1, (maxW || MAXW) / w, (maxH || MAXH) / h);
        return new D.Paragraph({ children: [new D.ImageRun({ data: dataUrlBytes(im.src), transformation: { width: Math.round(w * r), height: Math.round(h * r) } })], spacing: { after: 160 } });
      }
      var TONE = { good: '3F5A06', warn: '8A5200', bad: 'B42318', muted: '5A6275' };
      function cell(text, o) {
        o = o || {};
        return new D.TableCell({
          children: [new D.Paragraph({ children: [run(text, { bold: o.bold, size: o.size || 18, color: o.color })] })],
          shading: o.fill ? { type: D.ShadingType.CLEAR, color: 'auto', fill: o.fill } : undefined,
          width: o.width ? { size: o.width, type: D.WidthType.PERCENTAGE } : undefined,
          margins: { top: 60, bottom: 60, left: 90, right: 90 }
        });
      }
      var border = { style: D.BorderStyle.SINGLE, size: 4, color: 'DDE2EC' };
      var borders = { top: border, bottom: border, left: border, right: border, insideHorizontal: border, insideVertical: border };
      function table(p) {
        var rows = [new D.TableRow({ tableHeader: true, children: p.head.map(function (h, i) { return cell(h, { bold: true, color: 'FFFFFF', fill: '1F4290', width: p.widths && p.widths[i] }); }) })];
        p.rows.forEach(function (r) {
          rows.push(new D.TableRow({ cantSplit: true, children: r.cells.map(function (c, i) {
            return cell(c, { color: r.tone === 'bad' && i === r.cells.length - 1 ? TONE.bad : (r.tone === 'muted' ? TONE.muted : undefined), fill: r.tone === 'bad' ? 'FDECEA' : (r.tone === 'warn' ? 'FFF8EA' : undefined), width: p.widths && p.widths[i] });
          }) }));
        });
        return new D.Table({ rows: rows, width: { size: 100, type: D.WidthType.PERCENTAGE }, borders: borders });
      }
      function kpis(p) {
        return new D.Table({ width: { size: 100, type: D.WidthType.PERCENTAGE }, borders: borders, rows: [new D.TableRow({ children: p.items.map(function (k) {
          return new D.TableCell({ shading: { type: D.ShadingType.CLEAR, color: 'auto', fill: k.tone === 'bad' ? 'FDECEA' : k.tone === 'warn' ? 'FFF3DC' : k.tone === 'good' ? 'EEF6D9' : 'F1F3F8' },
            margins: { top: 100, bottom: 100, left: 120, right: 120 },
            children: [new D.Paragraph({ children: [run(k.value, { bold: true, size: 32, color: TONE[k.tone] || '1F4290' })] }), new D.Paragraph({ children: [run(k.label, { size: 17, color: '5A6275' })] })] });
        }) })] });
      }
      function spacer() { return new D.Paragraph({ children: [], spacing: { after: 100 } }); }
      function richRuns(runs, o) {
        var kids = [];
        runs.forEach(function (r) {
          String(r.text).split('\n').forEach(function (piece, i) {
            kids.push(new D.TextRun({ text: piece, bold: !!(r.b || o.bold), italics: !!r.i, underline: r.u ? {} : undefined, size: o.size || 21, color: o.color || '1A2238', font: FONT, break: i ? 1 : 0 }));
          });
        });
        return kids;
      }
      function rich(html, out) {
        parseRich(html).forEach(function (it) {
          if (it.type === 'img') { var im = pics[it.src]; if (im) out.push(img(im, MAXW * (IMG_FRAC[it.size] || 0.6), MAXH)); return; }
          if (it.type === 'h') { out.push(new D.Paragraph({ children: richRuns(it.runs, { bold: true, size: 26, color: '1F2A44' }), keepNext: true, spacing: { before: 160, after: 80 } })); return; }
          if (it.type === 'li') {
            var kids = richRuns(it.runs, {});
            if (it.ordered) kids.unshift(run(it.n + '.  '));
            out.push(new D.Paragraph(it.ordered ? { children: kids, indent: { left: 360, hanging: 300 }, spacing: { after: 60 } } : { children: kids, bullet: { level: 0 }, spacing: { after: 60 } }));
            return;
          }
          out.push(new D.Paragraph({ children: richRuns(it.runs, {}), spacing: { after: 120 } }));
        });
      }
      function parts(list, out, mapImg) {
        list.forEach(function (p) {
          if (p.kind === 'text') out.push(para(p.text, { color: TONE[p.tone] || (p.muted ? TONE.muted : undefined), italics: !!p.muted }));
          else if (p.kind === 'kpis') { out.push(kpis(p)); out.push(spacer()); }
          else if (p.kind === 'table') { if (p.rows.length) { out.push(table(p)); out.push(spacer()); } }
          else if (p.kind === 'group') {
            out.push(para(p.title, { bold: true, size: 24, color: '1F2A44', before: 160, after: 40, keepNext: true }));
            if (p.meta) out.push(para(p.meta, { size: 18, color: TONE.muted, after: 80, keepNext: true }));
            parts(p.parts, out, mapImg);
          }
          else if (p.kind === 'map') { if (mapImg) out.push(img(mapImg)); }
          else if (p.kind === 'rich') rich(p.html, out);
          else if (p.kind === 'images') p.items.forEach(function (im) { out.push(img(im)); });
          else if (p.kind === 'file') out.push(para('Sent separately: ' + p.name, { italics: true, color: TONE.muted }));
          else if (p.kind === 'empty' || p.kind === 'error' || p.kind === 'loading') { if (p.text) out.push(para(p.text, { italics: true, color: TONE.muted })); }
        });
      }
      var kids = [];
      if (logo) kids.push(img(logo, 190, 60));
      kids.push(para(S.title, { bold: true, size: 44, color: '1F2A44', after: 80 }));
      kids.push(para('Prepared for ' + S.customer.name + '   ·   ' + todayNice() + (S.user ? '   ·   Prepared by ' + S.user.name : ''), { size: 20, color: '5A6275', after: 240 }));
      exportModel().forEach(function (m) {
        if (m.pagebreak) { kids.push(new D.Paragraph({ children: [new D.PageBreak()] })); return; }
        if (m.title) kids.push(new D.Paragraph({ heading: D.HeadingLevel.HEADING_1, keepNext: true, spacing: { before: 280, after: 120 }, children: [run(m.title, { bold: true, size: 30, color: '1F4290' })] }));
        parts(m.parts, kids, maps[m.b.id]);
        if (m.notes) { kids.push(para('Notes', { bold: true, size: 20, after: 40, keepNext: true })); kids.push(para(m.notes)); }
      });
      var doc = new D.Document({
        creator: 'CodeBlue Technology', title: S.title, description: 'Customer check-in report for ' + S.customer.name,
        styles: { default: { document: { run: { font: FONT, size: 21 } } } },
        sections: [{
          properties: { page: { margin: { top: 1080, bottom: 1080, left: 1080, right: 1080 } } },
          footers: { 'default': new D.Footer({ children: [new D.Paragraph({ children: [run(S.customer.name + ' · ' + S.title + ' · Page ', { size: 16, color: '7A8296' }), new D.TextRun({ children: [D.PageNumber.CURRENT], size: 16, color: '7A8296', font: FONT })] })] }) },
          children: kids
        }]
      });
      return D.Packer.toBlob(doc);
    });
  }

  function buildPptx() {
    return Promise.all([loadScript(LIB.pptx), logoData(), mapImages(), richImages()]).then(function (res) {
      var logo = res[1], maps = res[2], pics = res[3];
      var pptx = new window.PptxGenJS();
      pptx.layout = 'LAYOUT_WIDE'; // 13.33 x 7.5 in
      pptx.title = S.title; pptx.company = 'CodeBlue Technology';
      var W = 13.33, X = 0.55, CW = W - 1.1, TOP = 1.25, BOTTOM = 6.85, FONT = 'Calibri';
      var TONE = { good: '3F5A06', warn: '8A5200', bad: 'B42318', muted: '5A6275' };
      var logoH = 0.42, logoW = logo ? logoH * logo.w / logo.h : 0;
      var footer = S.customer.name + ' · ' + S.title;
      var masterN = 0;
      function master(title) {
        var name = 'CR' + (++masterN);
        var objs = [
          { rect: { x: 0, y: 0, w: W, h: 0.09, fill: { color: '2F5BB8' } } },
          { text: { text: title || '', options: { x: X, y: 0.32, w: CW - logoW - 0.3, h: 0.6, fontFace: FONT, fontSize: 24, bold: true, color: '1F2A44' } } },
          { text: { text: footer, options: { x: X, y: 7.05, w: 9, h: 0.3, fontFace: FONT, fontSize: 9, color: '7A8296' } } }
        ];
        if (logo) objs.push({ image: { x: W - X - logoW, y: 0.36, w: logoW, h: logoH, data: logo.src } });
        pptx.defineSlideMaster({ title: name, background: { color: 'FFFFFF' }, objects: objs, slideNumber: { x: W - 1.0, y: 7.05, fontFace: FONT, fontSize: 9, color: '7A8296' } });
        return name;
      }
      // title slide
      var t = pptx.addSlide();
      t.background = { color: '1F2A44' };
      t.addShape(pptx.ShapeType.rect, { x: 0, y: 5.2, w: W, h: 0.08, fill: { color: '9DC22C' } });
      if (logo) t.addShape(pptx.ShapeType.roundRect, { x: X, y: 0.6, w: 2.9, h: 0.95, fill: { color: 'FFFFFF' }, rectRadius: 0.1 });
      if (logo) t.addImage({ data: logo.src, x: X + 0.2, y: 0.6 + (0.95 - 0.55) / 2, w: 0.55 * logo.w / logo.h, h: 0.55 });
      t.addText(S.title, { x: X, y: 2.3, w: CW, h: 1.1, fontFace: FONT, fontSize: 40, bold: true, color: 'FFFFFF' });
      t.addText('Prepared for ' + S.customer.name, { x: X, y: 3.4, w: CW, h: 0.6, fontFace: FONT, fontSize: 22, color: 'C9D6F2' });
      t.addText(todayNice() + (S.user ? '   ·   ' + S.user.name : ''), { x: X, y: 5.45, w: CW, h: 0.5, fontFace: FONT, fontSize: 16, color: 'C9D6F2' });

      exportModel().forEach(function (m) {
        if (m.pagebreak) return; // every section already starts on its own slide
        // Slides are made only when something goes on them, so no blank slide is left after a long table.
        var mName = master(m.title), slide = null, y = TOP;
        function cur() { if (!slide) { slide = pptx.addSlide({ masterName: mName }); y = TOP; } return slide; }
        function fresh() { slide = null; y = TOP; }
        function room(h) { if (slide && y + h > BOTTOM && y > TOP + 0.01) fresh(); }
        cur();
        function text(s, o) {
          o = o || {};
          var size = o.size || 14, perLine = Math.max(20, Math.floor(CW * 120 / size));
          var lines = String(s).split('\n').reduce(function (n, l) { return n + Math.max(1, Math.ceil(l.length / perLine)); }, 0);
          var h = Math.min(BOTTOM - TOP, lines * size / 72 * 1.35 + 0.12);
          room(h);
          cur().addText(String(s), { x: X, y: y, w: CW, h: h, fontFace: FONT, fontSize: size, bold: !!o.bold, italic: !!o.italic, color: o.color || '1A2238', valign: 'top', margin: 0 });
          y += h + 0.08;
        }
        function image(im, maxW) {
          var avail = BOTTOM - y;
          if (slide && avail < 2.2) fresh();
          cur(); avail = BOTTOM - y;
          var r = Math.min((maxW || CW) / im.w, avail / im.h), w = im.w * r, h = im.h * r;
          cur().addImage({ data: im.src, x: X + (CW - w) / 2, y: y, w: w, h: h });
          y += h + 0.15;
        }
        // Formatted text: consecutive paragraphs go in one text box; a picture ends the box.
        function rich(html) {
          var pend = [], chars = 0;
          function flush() {
            if (!pend.length) return;
            var lines = pend.reduce(function (n, para) { return n + Math.max(1, Math.ceil(para.len / Math.floor(CW * 120 / para.size))) * para.size / 13; }, 0);
            var h = Math.min(BOTTOM - TOP, lines * 13 / 72 * 1.4 + 0.15);
            room(h); cur();
            var runs = [];
            pend.forEach(function (para) { para.runs.forEach(function (r, i) { if (i === para.runs.length - 1) r.options.breakLine = true; runs.push(r); }); });
            slide.addText(runs, { x: X, y: y, w: CW, h: h, fontFace: FONT, valign: 'top', margin: 0, paraSpaceAfter: 4 });
            y += h + 0.08; pend = []; chars = 0;
          }
          parseRich(html).forEach(function (it) {
            if (it.type === 'img') { flush(); var im = pics[it.src]; if (im) image(im, CW * (IMG_FRAC[it.size] || 0.6)); return; }
            var size = it.type === 'h' ? 17 : 13, len = 0, runs = [];
            it.runs.forEach(function (r, i) {
              var o = { fontSize: size, bold: !!(r.b || it.type === 'h'), italic: !!r.i, underline: r.u ? { style: 'sng' } : undefined, color: it.type === 'h' ? '1F2A44' : '1A2238' };
              if (i === 0 && it.type === 'li') { o.bullet = it.ordered ? { type: 'number' } : true; o.indentLevel = 0; }
              String(r.text).split('\n').forEach(function (piece, k, arr) {
                var oo = Object.assign({}, o); if (k < arr.length - 1) oo.breakLine = true;
                if (k > 0) delete oo.bullet;
                runs.push({ text: piece, options: oo }); len += piece.length;
              });
            });
            if (runs.length) pend.push({ runs: runs, len: len, size: size });
            chars += len;
          });
          flush();
        }
        function walk(list) {
          list.forEach(function (p) {
            if (p.kind === 'text') text(p.text, { size: 13, color: TONE[p.tone] || (p.muted ? TONE.muted : undefined), italic: !!p.muted });
            else if (p.kind === 'kpis') {
              room(1.15); cur();
              var n = p.items.length, bw = Math.min(2.8, (CW - (n - 1) * 0.2) / n);
              p.items.forEach(function (k, i) {
                var fill = k.tone === 'bad' ? 'FDECEA' : k.tone === 'warn' ? 'FFF3DC' : k.tone === 'good' ? 'EEF6D9' : 'F1F3F8';
                cur().addShape(pptx.ShapeType.roundRect, { x: X + i * (bw + 0.2), y: y, w: bw, h: 1.0, fill: { color: fill }, line: { color: 'DDE2EC', width: 0.75 }, rectRadius: 0.08 });
                cur().addText([{ text: String(k.value), options: { fontSize: 24, bold: true, color: TONE[k.tone] || '1F4290', breakLine: true } }, { text: k.label, options: { fontSize: 11, color: '5A6275' } }],
                  { x: X + i * (bw + 0.2) + 0.1, y: y + 0.05, w: bw - 0.2, h: 0.9, fontFace: FONT, valign: 'middle', margin: 0.05 });
              });
              y += 1.2;
            }
            else if (p.kind === 'table') {
              if (!p.rows.length) return;
              room(1.4); cur();
              var rows = [p.head.map(function (h) { return { text: h, options: { bold: true, color: 'FFFFFF', fill: { color: '1F4290' } } }; })];
              p.rows.forEach(function (r) {
                rows.push(r.cells.map(function (c, i) {
                  return { text: String(c), options: { color: r.tone === 'muted' ? TONE.muted : (r.tone === 'bad' && i === r.cells.length - 1 ? TONE.bad : '1A2238'), fill: { color: r.tone === 'bad' ? 'FDECEA' : (r.tone === 'warn' ? 'FFF8EA' : 'FFFFFF') } } };
                }));
              });
              var colW = p.widths ? p.widths.map(function (w) { return CW * w / 100; }) : p.head.map(function () { return CW / p.head.length; });
              // rough height: 0.3 in per line of 11 pt text, wrapping long cells by column width
              var est = 0.32 + p.rows.reduce(function (h, r) {
                var lines = r.cells.reduce(function (mx, c, i) { return Math.max(mx, Math.ceil(String(c).length / Math.max(6, colW[i] * 13))); }, 1);
                return h + 0.08 + lines * 0.2;
              }, 0);
              var tblOpts = { x: X, y: y, w: CW, colW: colW, fontFace: FONT, fontSize: 11, valign: 'middle', margin: 0.05, border: { type: 'solid', pt: 0.5, color: 'DDE2EC' } };
              if (y + est <= BOTTOM) {
                cur().addTable(rows, tblOpts);
                y += est + 0.15;
              } else {
                if (y > TOP + 0.01 && BOTTOM - y < 2) { fresh(); tblOpts.y = TOP; }
                cur().addTable(rows, Object.assign(tblOpts, { y: y, autoPage: true, autoPageRepeatHeader: true, autoPageHeaderRows: 1, autoPageSlideStartY: TOP, autoPageLineWeight: 0.1 }));
                fresh(); // it continued onto more slides; carry on after it
              }
            }
            else if (p.kind === 'group') {
              room(1.2);
              cur().addText([{ text: p.title, options: { bold: true, fontSize: 16, color: '1F2A44' } }].concat(p.meta ? [{ text: '    ' + p.meta, options: { fontSize: 12, color: '5A6275' } }] : []),
                { x: X, y: y, w: CW, h: 0.4, fontFace: FONT, margin: 0, valign: 'middle' });
              y += 0.48;
              walk(p.parts);
            }
            else if (p.kind === 'map') { if (maps[m.b.id]) image(maps[m.b.id]); }
            else if (p.kind === 'rich') rich(p.html);
            else if (p.kind === 'images') p.items.forEach(image);
            else if (p.kind === 'file') text('Sent separately: ' + p.name, { italic: true, color: TONE.muted, size: 13 });
            else if (p.text) text(p.text, { italic: true, color: TONE.muted, size: 13 });
          });
        }
        walk(m.parts);
        if (m.notes) { text('Notes', { bold: true, size: 14 }); text(m.notes, { size: 13 }); }
      });
      return pptx.write({ outputType: 'blob' });
    });
  }

  var BUILDERS = { pdf: buildPdf, docx: buildDocx, pptx: buildPptx };
  var FMT_NAME = { pdf: 'PDF', docx: 'Word document', pptx: 'PowerPoint' };
  function defaultFileName() { return safeFileName(S.customer.name + ' - ' + S.title + ' - ' + todayIso()); }
  function build(fmt) {
    S.busy = 'Gathering the latest data…'; S.exportMenu = false; render();
    return waitForData(90000).then(function () {
      S.busy = 'Building the ' + FMT_NAME[fmt] + '…'; render();
      return BUILDERS[fmt]();
    }).then(function (blob) { S.busy = ''; render(); return blob; }, function (e) { S.busy = ''; render(); throw e; });
  }
  function exportDownload(fmt) {
    build(fmt).then(function (blob) {
      downloadBlob(blob, defaultFileName() + '.' + fmt);
    }).catch(function (e) {
      S.flash = { bad: true, html: 'Export failed: ' + esc(e && e.message ? e.message : String(e)) }; render();
    });
  }
  function saveFinal() {
    var m = S.modal, nameIn = el('cr-final-name');
    var name = safeFileName(nameIn ? nameIn.value : m.name) + '.' + m.fmt;
    var fmt = m.fmt;
    S.modal = null;
    saveNow().then(function () {
      if (!S.report || !S.report.id) throw new Error('The draft could not be saved, so the final copy was not filed.');
      return build(fmt);
    }).then(function (blob) {
      S.busy = 'Saving to Client Documents and ConnectWise…'; render();
      var fd = new FormData();
      fd.append('customer_id', String(customerId));
      fd.append('category', 'Check-in Report');
      fd.append('file', new File([blob], name, { type: blob.type || 'application/octet-stream' }));
      return api('api/documents.php?action=upload', { method: 'POST', body: fd });
    }).then(function (d) {
      var doc = d.document;
      return apiPost('api/checkin-reports.php?action=mark_final', { id: S.report.id, document_id: doc.id, format: fmt }).then(function (r) {
        S.report = r.report;
        S.reports = S.reports.map(function (x) { return x.id === r.report.id ? r.report : x; });
        return doc;
      }, function () { return doc; });
    }).then(function (doc) {
      S.busy = '';
      var cw = doc.cw_upload_status === 'uploaded' ? ' and attached to the company in ConnectWise'
        : doc.cw_upload_status === 'skipped' ? '. This customer has no ConnectWise company, so it was not attached there'
        : '. ConnectWise did not accept the attachment (' + esc(doc.cw_upload_error || 'unknown error') + '); use Retry on the Documents card';
      S.flash = { bad: doc.cw_upload_status === 'failed', html: '<b>' + esc(doc.original_filename) + '</b> was saved to Client Documents' + cw + '.' };
      render();
    }).catch(function (e) {
      S.busy = '';
      S.flash = { bad: true, html: 'The final copy was not saved: ' + esc(e && e.message ? e.message : String(e)) };
      render();
    });
  }

  // ------------------------------------------------------------------ events
  root.addEventListener('click', function (e) {
    var t = e.target.closest('[data-act]');
    if (!t) { if (S.exportMenu && !e.target.closest('.cr-export')) { S.exportMenu = false; renderTop(); } return; }
    var act = t.getAttribute('data-act');
    var sec = t.closest('.cr-block');
    var b = sec ? blockById(sec.getAttribute('data-id')) : null;
    var idx = b ? S.blocks.indexOf(b) : -1;
    if (act !== 'export-menu' && S.exportMenu) { S.exportMenu = false; renderTop(); }
    switch (act) {
      case 'add': insertBlock(t.getAttribute('data-type')); break;
      case 'standard': addStandard(); break;
      case 'refresh':
        Object.keys(S.data).forEach(function (k) { delete S.data[k]; });
        renderBlocks(); ensureAll(true); break;
      case 'retry': ensureAll(); renderBlocks(); break;
      case 'up': if (idx > 0) moveBlock(b.id, idx - 1); break;
      case 'down': if (idx >= 0 && idx < S.blocks.length - 1) moveBlock(b.id, idx + 2); break;
      case 'remove': if (b) { S.blocks.splice(idx, 1); changed(true); } break;
      case 'hide': if (b) { b.hidden = (b.hidden || []).concat([t.getAttribute('data-key')]); refreshBlockBody(b); changed(false); } break;
      case 'unhide': if (b) { b.hidden = []; refreshBlockBody(b); changed(false); } break;
      case 'mk-open': if (b) openMarketing(b.id); break;
      case 'mk-remove':
        if (b) { var did = Number(t.getAttribute('data-doc')); b.docs = (b.docs || []).filter(function (d) { return d.id !== did; }); refreshBlockBody(b); changed(false); }
        break;
      case 'mk-pillar': MK.pillar = t.getAttribute('data-pillar'); MK.folderId = 0; MK.docs = null; renderModal(); break;
      case 'mk-folder':
        MK.folderId = Number(t.getAttribute('data-folder')); MK.docs = null; MK.docsLoading = true; renderModal();
        var fid = MK.folderId;
        api('/marketing/api/documents.php?action=list&sort=name&dir=asc&folder_id=' + fid).then(function (d) {
          if (MK.folderId !== fid) return;
          MK.docs = (d.documents || []).map(function (x) { x.pillar = MK.pillar; return x; });
        }).catch(function (er) { MK.docs = []; MK.error = er.message; }).then(function () { MK.docsLoading = false; renderModal(); });
        break;
      case 'mk-add':
        var mb = S.modal && blockById(S.modal.blockId);
        if (mb) {
          var doc = { id: Number(t.getAttribute('data-doc')), name: t.getAttribute('data-name'), ext: t.getAttribute('data-ext'), pillar_name: pillarName(t.getAttribute('data-pillar')) };
          mb.docs = (mb.docs || []).concat([doc]);
          ensureMarketing(doc);
          refreshBlockBody(mb); changed(false); renderModal();
        }
        break;
      case 'rt': rtCommand(t); break;
      case 'rt-img': rtPickImage(t); break;
      case 'rt-size': if (RT.img && root.contains(RT.img)) { RT.img.setAttribute('data-size', t.getAttribute('data-size')); rtSync(RT.img.closest('.cr-rich-edit')); } break;
      case 'rt-img-del': if (RT.img && root.contains(RT.img)) { var ed0 = RT.img.closest('.cr-rich-edit'); RT.img.remove(); rtSelectImg(null); rtSync(ed0); } break;
      case 'modal-close': S.modal = null; renderModal(); break;
      case 'export-menu': S.exportMenu = !S.exportMenu; renderTop(); break;
      case 'export': exportDownload(t.getAttribute('data-fmt')); break;
      case 'final-open':
        if (!S.blocks.length) { S.flash = { bad: true, html: 'Add something to the report first.' }; render(); break; }
        S.modal = { kind: 'final', fmt: 'pdf', name: defaultFileName() }; renderModal(); break;
      case 'final-save': saveFinal(); break;
      case 'flash-close': S.flash = null; render(); break;
      case 'report-dup': saveNow().then(function () { var keepTitle = S.title; startNew(S.blocks); S.title = keepTitle; render(); changed(false); }); break;
      case 'report-delete':
        if (!S.report || !confirm('Delete the saved report "' + S.title + '"? Copies already saved to Client Documents are kept.')) break;
        var rid = S.report.id;
        apiPost('api/checkin-reports.php?action=delete', { id: rid }).then(function () {
          S.reports = S.reports.filter(function (r) { return r.id !== rid; });
          startNew(S.blocks);
        }).catch(function (er) { S.flash = { bad: true, html: esc(er.message) }; render(); });
        break;
    }
  });

  root.addEventListener('input', function (e) {
    var t = e.target;
    if (t.id === 'cr-title') { S.title = t.value; changed(false); return; }
    if (t.id === 'cr-mk-q') { MK.q = t.value; MK.results = null; mkSearch(); return; }
    if (t.id === 'cr-final-name' && S.modal) { S.modal.name = t.value; return; }
    var id = t.getAttribute('data-id'), b = id ? blockById(id) : null;
    if (!b) return;
    if (t.classList.contains('cr-rich-edit')) { b.html = t.innerHTML; changed(false); return; }
    if (t.classList.contains('cr-block-title')) { b.title = t.value; changed(false); }
    else if (t.classList.contains('cr-notes')) { b.notes = t.value; autoGrow(t); changed(false); }
    else if (t.classList.contains('cr-text')) { b.text = t.value; autoGrow(t); changed(false); }
  });

  root.addEventListener('change', function (e) {
    var t = e.target;
    if (t.id === 'cr-report-sel') {
      var v = t.value;
      saveNow().then(function () {
        if (v === 'new') startNew(S.blocks.length ? S.blocks : null);
        else openReport(Number(v));
      });
      return;
    }
    if (t.name === 'cr-fmt' && S.modal) { var ni = el('cr-final-name'); if (ni) S.modal.name = ni.value; S.modal.fmt = t.value; renderModal(); return; }
    var sec = t.closest('.cr-block'), b = sec ? blockById(sec.getAttribute('data-id')) : null;
    if (!b) return;
    if (t.hasAttribute('data-opt')) { b.opts[t.getAttribute('data-opt')] = t.checked; refreshBlockBody(b); changed(false); }
    if (t.hasAttribute('data-opt-sel')) { b.opts[t.getAttribute('data-opt-sel')] = Number(t.value); refreshBlockBody(b); changed(false); }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && S.modal) { S.modal = null; renderModal(); }
  });

  // ---- rich text editor (Text / Notes)
  var RT = { range: null, editor: null, img: null };
  function rtEditorFor(el) { var sec = el.closest('.cr-block'); return sec && sec.querySelector('.cr-rich-edit'); }
  function rtSync(ed) {
    if (!ed) return;
    var b = blockById(ed.getAttribute('data-id'));
    if (b) { b.html = ed.innerHTML; changed(false); }
    rtToolbarState();
  }
  function rtSaveRange() {
    var sel = window.getSelection();
    if (!sel.rangeCount) return;
    var r = sel.getRangeAt(0), ed = r.startContainer.nodeType === 1 ? r.startContainer.closest('.cr-rich-edit') : (r.startContainer.parentElement && r.startContainer.parentElement.closest('.cr-rich-edit'));
    if (ed) { RT.range = r.cloneRange(); RT.editor = ed; }
  }
  function rtRestore(ed) {
    ed.focus();
    var sel = window.getSelection();
    if (RT.range && RT.editor === ed && ed.contains(RT.range.startContainer)) { sel.removeAllRanges(); sel.addRange(RT.range); return; }
    var r = document.createRange(); r.selectNodeContents(ed); r.collapse(false);
    sel.removeAllRanges(); sel.addRange(r);
  }
  function rtCommand(btn) {
    var ed = rtEditorFor(btn); if (!ed) return;
    rtRestore(ed);
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* older browsers */ }
    var cmd = btn.getAttribute('data-cmd');
    if (cmd === 'heading') {
      var cur = String(document.queryCommandValue('formatBlock') || '').toLowerCase();
      document.execCommand('formatBlock', false, cur === 'h3' ? '<p>' : '<h3>');
    } else if (cmd === 'removeFormat') {
      document.execCommand('removeFormat');
      document.execCommand('formatBlock', false, '<p>');
    } else document.execCommand(cmd);
    rtSaveRange();
    rtSync(ed);
  }
  function rtToolbarState() {
    var sel = window.getSelection();
    var node = sel.rangeCount ? sel.getRangeAt(0).startContainer : null;
    var ed = node && (node.nodeType === 1 ? node : node.parentElement);
    ed = ed && ed.closest ? ed.closest('.cr-rich-edit') : null;
    Array.prototype.forEach.call(root.querySelectorAll('.cr-rt-bar'), function (bar) {
      var mine = ed && bar.getAttribute('data-id') === ed.getAttribute('data-id');
      Array.prototype.forEach.call(bar.querySelectorAll('[data-act="rt"]'), function (bt) {
        var c = bt.getAttribute('data-cmd'), on = false;
        if (mine) {
          try { on = c === 'heading' ? String(document.queryCommandValue('formatBlock')).toLowerCase() === 'h3' : (c !== 'removeFormat' && document.queryCommandState(c)); } catch (e) { on = false; }
        }
        bt.classList.toggle('on', !!on);
      });
      var imgHere = RT.img && root.contains(RT.img) && RT.img.closest('.cr-rich-edit').getAttribute('data-id') === bar.getAttribute('data-id');
      Array.prototype.forEach.call(bar.querySelectorAll('.cr-rt-img-only'), function (bt) {
        bt.disabled = !imgHere;
        bt.classList.toggle('on', !!(imgHere && bt.getAttribute('data-size') === (RT.img.getAttribute('data-size') || 'm')));
      });
    });
  }
  function rtSelectImg(img) {
    Array.prototype.forEach.call(root.querySelectorAll('.cr-rich-edit img.cr-img-sel'), function (x) { x.classList.remove('cr-img-sel'); });
    RT.img = img || null;
    if (img) img.classList.add('cr-img-sel');
    rtToolbarState();
  }
  function rtStatus(ed, text) {
    var bar = ed && ed.closest('.cr-block') && ed.closest('.cr-block').querySelector('.cr-rt-status');
    if (bar) bar.textContent = text || '';
  }
  function rtUpload(ed, files) {
    var list = Array.prototype.filter.call(files || [], function (f) { return /^image\/(png|jpe?g|gif|webp)$/i.test(f.type); });
    if (!list.length) { if (files && files.length) rtStatus(ed, 'Pictures must be PNG, JPEG, GIF or WebP.'); return; }
    var left = list.length;
    rtStatus(ed, 'Uploading ' + left + ' picture' + (left === 1 ? '' : 's') + '…');
    var chain = Promise.resolve();
    list.forEach(function (f) {
      chain = chain.then(function () { return shrinkImage(f); }).then(function (file) {
        var fd = new FormData();
        fd.append('customer_id', String(customerId));
        fd.append('file', file, file.name || 'picture');
        return api('api/checkin-reports.php?action=upload_image', { method: 'POST', body: fd });
      }).then(function (d) {
        rtRestore(ed);
        document.execCommand('insertHTML', false, '<img src="' + esc(d.image.url) + '" data-size="' + (d.image.width < 500 ? 's' : 'm') + '"><p><br></p>');
        rtSaveRange();
        rtSync(ed);
        left--;
        rtStatus(ed, left ? 'Uploading ' + left + ' more…' : '');
      }).catch(function (e) { rtStatus(ed, 'Picture not added: ' + e.message); });
    });
  }
  function rtPickImage(btn) {
    var ed = rtEditorFor(btn); if (!ed) return;
    rtSaveRange();
    var inp = document.createElement('input');
    inp.type = 'file'; inp.accept = 'image/png,image/jpeg,image/gif,image/webp'; inp.multiple = true;
    inp.onchange = function () { rtUpload(ed, inp.files); };
    inp.click();
  }
  // keep the text selection when a toolbar button is pressed
  root.addEventListener('mousedown', function (e) { if (e.target.closest('.cr-rt-btn')) e.preventDefault(); });
  document.addEventListener('selectionchange', function () { rtSaveRange(); rtToolbarState(); });
  root.addEventListener('focusin', function (e) {
    if (e.target.classList && e.target.classList.contains('cr-rich-edit')) { try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (er) { /* ok */ } }
  });
  root.addEventListener('click', function (e) {
    var img = e.target.closest && e.target.closest('.cr-rich-edit img');
    if (img) { rtSelectImg(img); return; }
    if (RT.img && !e.target.closest('.cr-rt-bar')) rtSelectImg(null);
  }, true);
  root.addEventListener('keydown', function (e) {
    if ((e.key === 'Delete' || e.key === 'Backspace') && RT.img && root.contains(RT.img) && e.target.closest && e.target.closest('.cr-rich-edit')) {
      e.preventDefault(); var ed = RT.img.closest('.cr-rich-edit'); RT.img.remove(); rtSelectImg(null); rtSync(ed);
    }
  });
  root.addEventListener('paste', function (e) {
    var ed = e.target.closest && e.target.closest('.cr-rich-edit');
    if (!ed || !e.clipboardData) return;
    var files = e.clipboardData.files;
    if (files && files.length) { e.preventDefault(); rtSaveRange(); rtUpload(ed, files); return; }
    var html = e.clipboardData.getData('text/html');
    if (html) { e.preventDefault(); document.execCommand('insertHTML', false, sanitizeRich(html) || esc(e.clipboardData.getData('text/plain'))); rtSync(ed); }
  });
  root.addEventListener('dragover', function (e) {
    if (!S.drag && e.target.closest && e.target.closest('.cr-rich-edit') && e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0) {
      e.preventDefault(); e.dataTransfer.dropEffect = 'copy';
    }
  });
  root.addEventListener('drop', function (e) {
    var ed = !S.drag && e.target.closest && e.target.closest('.cr-rich-edit');
    if (!ed || !e.dataTransfer || !e.dataTransfer.files.length) return;
    e.preventDefault();
    var r = document.caretRangeFromPoint ? document.caretRangeFromPoint(e.clientX, e.clientY) : null;
    if (r && ed.contains(r.startContainer)) { RT.range = r; RT.editor = ed; }
    rtUpload(ed, e.dataTransfer.files);
  });

  // ---- drag and drop: tray items -> report, and section handles -> new position
  var dropMarker = document.createElement('div');
  dropMarker.className = 'cr-drop-marker';
  function dropIndex(y) {
    var secs = Array.prototype.slice.call(root.querySelectorAll('#cr-blocks > .cr-block'));
    for (var i = 0; i < secs.length; i++) {
      var r = secs[i].getBoundingClientRect();
      if (y < r.top + r.height / 2) return { index: i, before: secs[i] };
    }
    return { index: secs.length, before: null };
  }
  root.addEventListener('dragstart', function (e) {
    var tray = e.target.closest && e.target.closest('.cr-tray-item');
    var grip = e.target.closest && e.target.closest('.cr-grip');
    var sec = grip && grip.closest('.cr-block');
    if (tray) { S.drag = { kind: 'new', type: tray.getAttribute('data-type') }; e.dataTransfer.effectAllowed = 'copy'; }
    else if (sec) {
      S.drag = { kind: 'move', id: sec.getAttribute('data-id') };
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setDragImage(sec, 20, 16); } catch (er) { /* older browsers */ }
      setTimeout(function () { sec.classList.add('dragging'); }, 0);
    }
    else return;
    try { e.dataTransfer.setData('text/plain', S.drag.kind); } catch (er) { /* IE */ }
  });
  root.addEventListener('dragover', function (e) {
    if (!S.drag || !e.target.closest('#cr-canvas')) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = S.drag.kind === 'new' ? 'copy' : 'move';
    var list = el('cr-blocks'); if (!list) return;
    var at = dropIndex(e.clientY);
    if (at.before) list.insertBefore(dropMarker, at.before); else list.appendChild(dropMarker);
    list.classList.add('drop-on');
  });
  root.addEventListener('drop', function (e) {
    if (!S.drag) return;
    e.preventDefault();
    var at = dropIndex(e.clientY), d = S.drag;
    endDrag();
    if (d.kind === 'new') insertBlock(d.type, at.index);
    else moveBlock(d.id, at.index);
  });
  function endDrag() {
    S.drag = null;
    if (dropMarker.parentNode) dropMarker.parentNode.removeChild(dropMarker);
    var list = el('cr-blocks'); if (list) list.classList.remove('drop-on');
    Array.prototype.forEach.call(root.querySelectorAll('.cr-block.dragging'), function (s) { s.classList.remove('dragging'); });
  }
  root.addEventListener('dragend', endDrag);
  root.addEventListener('dragleave', function (e) {
    if (!S.drag) return;
    var to = e.relatedTarget;
    if (!to || !to.closest || !to.closest('#cr-canvas')) { if (dropMarker.parentNode) dropMarker.parentNode.removeChild(dropMarker); }
  });

  window.addEventListener('beforeunload', function (e) {
    if (S.dirty || S.saving) { saveNow(); e.preventDefault(); e.returnValue = ''; }
  });

  // ------------------------------------------------------------------ start
  function start() {
    if (!customerId) { root.innerHTML = '<div class="cr-msg">Open the Check-in Report Writer from a customer in <a href="index.html">Relationships</a>.</div>'; return; }
    Promise.all([
      api('api/customers.php?action=detail&id=' + customerId),
      api('api/auth.php?action=me').catch(function () { return { user: null }; }),
      api('api/checkin-reports.php?action=list&customer_id=' + customerId)
    ]).then(function (r) {
      S.customer = r[0].customer;
      S.data.services = { status: 'ok', value: r[0] }; // the same response feeds Active Services
      S.user = r[1].user;
      S.reports = r[2].reports || [];
      document.title = 'Check-in Report - ' + S.customer.name;
      var want = parseInt(params.get('report') || '0', 10);
      if (want) { openReport(want); return; }
      if (S.reports.length) {
        // A new report starts with the layout of the most recent one.
        api('api/checkin-reports.php?action=get&id=' + S.reports[0].id).then(function (d) {
          startNew((d.report.state.blocks || []).filter(function (b) { return elementDef(b.type); }));
        }).catch(function () { startNew(null); });
      } else {
        startNew(null);
      }
    }).catch(function (e) {
      root.innerHTML = '<div class="cr-msg">' + esc(e.message) + '<br><a href="index.html">Back to Relationships</a></div>';
    });
  }
  start();
})();
