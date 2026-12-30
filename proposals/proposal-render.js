/*
 * proposals/proposal-render.js -- turns a proposal's content (written by
 * Clyde, edited by the rep) into the branded document, for the on-screen
 * preview, print/PDF and the HTML export. Pure function of its input: no
 * fetching, no state. All money math lives here (the AI never totals).
 *
 *   ProposalDoc.compute(content)     -> { groups, totals, missing }
 *   ProposalDoc.html(model)          -> '<article class="pdoc ...">...</article>'
 *
 * model = { content, type, prefs, customer_name, contact_name, contact_title,
 *           sell_quote_number, rep: {name,email}, imageUrl: fn(id) -> url,
 *           logoUrl?: fn(kind) -> url, editable: bool }
 */
(function () {
  'use strict';

  var B = window.CB_PROPOSAL_BRAND;
  var S = window.STUDIO_BRAND; // Design Studio's brand graphics and icons

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function money(n, cents) {
    if (n == null || isNaN(n)) return '';
    return n.toLocaleString('en-US', { style: 'currency', currency: 'USD', minimumFractionDigits: cents === false ? 0 : 2, maximumFractionDigits: cents === false ? 0 : 2 });
  }

  function qtyText(q) {
    if (q == null || isNaN(q)) return '';
    return (Math.round(q * 100) / 100).toLocaleString('en-US');
  }

  var BILLING_LABEL = { 'one-time': 'One-time', monthly: 'Monthly', annual: 'Annual' };
  var BILLING_SUFFIX = { 'one-time': '', monthly: ' / mo', annual: ' / yr' };

  function compute(content) {
    var totals = { 'one-time': 0, monthly: 0, annual: 0 };
    var missing = 0;
    var groups = ((content && content.product_groups) || []).map(function (g) {
      var sub = { 'one-time': 0, monthly: 0, annual: 0 };
      (g.items || []).forEach(function (it) {
        var q = it.qty == null ? null : Number(it.qty);
        var p = it.unit_price == null ? null : Number(it.unit_price);
        if (q == null || p == null || isNaN(q) || isNaN(p)) { missing++; return; }
        var b = BILLING_LABEL[it.billing] ? it.billing : 'one-time';
        var line = Math.round(q * p * 100) / 100;
        sub[b] += line;
        totals[b] += line;
      });
      Object.keys(sub).forEach(function (k) { sub[k] = Math.round(sub[k] * 100) / 100; });
      return { subtotals: sub };
    });
    Object.keys(totals).forEach(function (k) { totals[k] = Math.round(totals[k] * 100) / 100; });
    return { groups: groups, totals: totals, missing: missing };
  }

  function fmtDate(iso) {
    var d = iso ? new Date(iso + 'T12:00:00') : new Date();
    if (isNaN(d.getTime())) d = new Date();
    return d.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
  }

  function addDays(iso, days) {
    var d = iso ? new Date(iso + 'T12:00:00') : new Date();
    if (isNaN(d.getTime())) d = new Date();
    d.setDate(d.getDate() + days);
    return d.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
  }

  function cssVars(brand) {
    var c = brand.colors;
    var f = B.common.fonts;
    return '--pd-primary:' + c.primary + ';--pd-deep:' + c.primaryDeep + ';--pd-accent:' + c.accent +
      ';--pd-accent-ink:' + c.accentInk + ';--pd-accent2:' + c.accent2 + ';--pd-tint:' + c.tint + ';--pd-tint2:' + c.tint2 + ';--pd-text:' + c.text +
      ';--pd-muted:' + c.muted + ';--pd-rule:' + c.rule + ';--pd-cover-text:' + c.coverText +
      ';--pd-font-head:' + f.heading + ';--pd-font-body:' + f.body + ';';
  }

  // ---- editable text helpers ---------------------------------------------
  function ed(model, path, tag, cls, text, opts) {
    opts = opts || {};
    var attrs = model.editable ? ' data-edit="' + esc(path) + '" contenteditable="true" spellcheck="true"' + (opts.placeholder ? ' data-placeholder="' + esc(opts.placeholder) + '"' : '') : '';
    return '<' + tag + (cls ? ' class="' + cls + '"' : '') + attrs + '>' + esc(text) + '</' + tag + '>';
  }

  function paras(model, path, text, cls) {
    var body = String(text || '').split(/\n\s*\n/).map(function (p) { return p.trim(); }).filter(Boolean);
    if (model.editable) {
      return '<div class="pd-paras' + (cls ? ' ' + cls : '') + '" data-edit="' + esc(path) + '" data-multiline="1" contenteditable="true" spellcheck="true">' +
        (body.length ? body.map(function (p) { return '<p>' + esc(p) + '</p>'; }).join('') : '<p><br></p>') + '</div>';
    }
    if (!body.length) return '';
    return '<div class="pd-paras' + (cls ? ' ' + cls : '') + '">' + body.map(function (p) { return '<p>' + esc(p) + '</p>'; }).join('') + '</div>';
  }

  function bullets(model, path, list, cls) {
    list = list || [];
    if (!list.length && !model.editable) return '';
    var lis = list.map(function (t, i) { return ed(model, path + '.' + i, 'li', '', t); }).join('');
    if (model.editable) {
      lis += '<li class="pd-ctl pd-add"><button type="button" class="pd-ctl-btn" data-act="add-bullet" data-path="' + esc(path) + '">+ Add point</button></li>';
    }
    return '<ul class="pd-bullets' + (cls ? ' ' + cls : '') + '">' + lis + '</ul>';
  }

  function heading(text, eyebrow) {
    return '<header class="pd-h">' + (eyebrow ? '<div class="pd-eyebrow">' + esc(eyebrow) + '</div>' : '') + '<h2>' + esc(text) + '</h2></header>';
  }

  function isOn(prefs, id) { return !prefs.sections || prefs.sections[id] !== false; }

  // ---- sections ------------------------------------------------------------
  function cover(model, brand) {
    var c = model.content || {};
    var style = model.prefs.cover === 'classic' ? 'classic' : 'bands';
    var logoKind = style === 'classic' ? 'white' : 'color';
    var logo = model.logoUrl ? model.logoUrl(logoKind) : B.common.logo[logoKind];
    var art = brand.cover.image ? (model.logoUrl ? model.logoUrl('cover') : brand.cover.image) : null;
    var prepFor = [model.contact_name, model.contact_title].filter(Boolean).join(', ');
    var h = '<section class="pd-cover pd-cover--' + style + (art ? ' pd-cover--art' : '') + '">';
    if (style === 'bands') h += S.svg({ shape: 'graphic', name: 'bands-cover', w: 263, h: 792, stretch: true }, 'pd-cover-bands');
    h += '<div class="pd-cover-band">';
    h += '<img class="pd-cover-logo" src="' + esc(logo) + '" alt="CodeBlue Technology">';
    h += '<div class="pd-cover-eyebrow">' + esc(brand.eyebrow) + '</div>';
    h += ed(model, 'title', 'h1', 'pd-cover-title', c.title || (model.customer_name ? model.customer_name + ' Proposal' : 'Proposal'), { placeholder: 'Proposal title' });
    h += ed(model, 'subtitle', 'div', 'pd-cover-sub', c.subtitle || '', { placeholder: 'Subtitle' });
    h += '<div class="pd-cover-accent">' + S.svg({ shape: 'graphic', name: 'rule', w: 180, h: 6 }) + '</div>';
    if (art) h += '<img class="pd-cover-art" src="' + esc(art) + '" alt="">';
    h += '</div>';
    h += '<div class="pd-cover-meta">';
    h += '<div><span>Prepared for</span><b>' + esc(model.customer_name || 'Your organization') + '</b>' + (prepFor ? '<em>' + esc(prepFor) + '</em>' : '') + '</div>';
    h += '<div><span>Prepared by</span><b>' + esc((model.rep && model.rep.name) || B.common.company) + '</b><em>' + esc((model.rep && model.rep.email) || B.common.website) + '</em></div>';
    h += '<div><span>Date</span><b>' + esc(fmtDate(model.prefs.proposal_date)) + '</b>' + (model.sell_quote_number ? '<em>Quote #' + esc(model.sell_quote_number) + '</em>' : '') + '</div>';
    h += '</div>';
    h += '<div class="pd-cover-foot">' + esc(B.common.confidentialText.replace('{customer}', model.customer_name || 'your organization')) + '</div>';
    h += '</section>';
    return h;
  }

  function secExecutive(model, brand) {
    var c = model.content;
    if (!c.executive_summary && !model.editable) return '';
    return '<section class="pd-sec pd-exec">' + heading(brand.headings.executive_summary) +
      paras(model, 'executive_summary', c.executive_summary, 'pd-lead') + '</section>';
  }

  function secSituation(model) {
    var s = model.content.situation || {};
    if (!s.body && !(s.challenges || []).length && !model.editable) return '';
    return '<section class="pd-sec pd-situation">' + '<header class="pd-h"><h2>' + (model.editable ? '<span data-edit="situation.heading" contenteditable="true">' + esc(s.heading) + '</span>' : esc(s.heading)) + '</h2></header>' +
      paras(model, 'situation.body', s.body) +
      ((s.challenges || []).length || model.editable ? '<div class="pd-callout"><div class="pd-callout-label">Key challenges</div>' + bullets(model, 'situation.challenges', s.challenges, 'pd-bullets--x') + '</div>' : '') +
      '</section>';
  }

  function secSolution(model) {
    var s = model.content.solution_overview || {};
    if (!s.body && !model.editable) return '';
    return '<section class="pd-sec pd-solution">' + '<header class="pd-h"><h2>' + (model.editable ? '<span data-edit="solution_overview.heading" contenteditable="true">' + esc(s.heading) + '</span>' : esc(s.heading)) + '</h2></header>' +
      paras(model, 'solution_overview.body', s.body) + '</section>';
  }

  function secOutcomes(model, brand) {
    var list = model.content.outcomes || [];
    if (!list.length) return '';
    var h = '<section class="pd-sec pd-outcomes">' + heading(brand.headings.outcomes) + '<div class="pd-outcome-grid">';
    list.forEach(function (o, i) {
      h += '<div class="pd-outcome"><span class="pd-outcome-dot"></span>' + ed(model, 'outcomes.' + i + '.title', 'h3', '', o.title) +
        ed(model, 'outcomes.' + i + '.detail', 'p', '', o.detail) + '</div>';
    });
    return h + '</div></section>';
  }

  function secProgram(model, brand) {
    var p = model.content.program;
    if (!p) return '';
    var h = '<section class="pd-sec pd-program">' +
      '<header class="pd-h"><div class="pd-eyebrow">' + (brand.id === 'peoplefirst' ? 'Your support program' : 'Program') + '</div><h2>' +
      (model.editable ? '<span data-edit="program.name" contenteditable="true">' + esc(p.name) + '</span>' : esc(p.name)) + '</h2></header>';
    h += '<div class="pd-program-panel">' + paras(model, 'program.summary', p.summary);
    if ((p.included || []).length || model.editable) {
      h += '<div class="pd-program-label">What’s included</div>' + bullets(model, 'program.included', p.included, 'pd-bullets--check pd-bullets--cols');
    }
    h += '</div></section>';
    return h;
  }

  function itemPriceCells(model, it, gi, ii) {
    var p = model.prefs.pricing;
    if (p !== 'itemized') return '';
    var b = BILLING_LABEL[it.billing] ? it.billing : 'one-time';
    var priced = it.qty != null && it.unit_price != null;
    var line = priced ? Math.round(Number(it.qty) * Number(it.unit_price) * 100) / 100 : null;
    var qtyHtml = model.editable
      ? '<span data-edit="product_groups.' + gi + '.items.' + ii + '.qty" data-num="1" contenteditable="true">' + esc(qtyText(it.qty)) + '</span>'
      : esc(qtyText(it.qty) || '—');
    var unitHtml = model.editable
      ? '<span data-edit="product_groups.' + gi + '.items.' + ii + '.unit_price" data-num="1" contenteditable="true" data-placeholder="price">' + esc(it.unit_price == null ? '' : Number(it.unit_price).toFixed(2)) + '</span>'
      : esc(it.unit_price == null ? 'TBD' : money(Number(it.unit_price)));
    var h = '<div class="pd-item-price">';
    h += '<div class="pd-ip-row"><span>Qty</span><b>' + qtyHtml + '</b></div>';
    h += '<div class="pd-ip-row"><span>Unit</span><b>' + (model.editable ? '$' : '') + unitHtml + '</b></div>';
    h += '<div class="pd-ip-total">' + (line == null ? (model.editable ? '<span class="pd-missing">Price needed</span>' : 'TBD') : esc(money(line))) +
      '<small>' + (model.editable
        ? '<select class="pd-billing" data-edit-select="product_groups.' + gi + '.items.' + ii + '.billing">' +
            ['one-time', 'monthly', 'annual'].map(function (k) { return '<option value="' + k + '"' + (k === b ? ' selected' : '') + '>' + BILLING_LABEL[k] + '</option>'; }).join('') + '</select>'
        : esc(BILLING_LABEL[b])) + '</small></div>';
    return h + '</div>';
  }

  function secProducts(model, brand, calc) {
    var groups = model.content.product_groups || [];
    if (!groups.length) return '';
    var showImg = model.prefs.show_images !== false;
    var h = '<section class="pd-sec pd-products">' + heading(brand.headings.products);
    groups.forEach(function (g, gi) {
      h += '<div class="pd-group">';
      h += '<div class="pd-group-head">' + ed(model, 'product_groups.' + gi + '.heading', 'h3', '', g.heading);
      if (model.prefs.pricing === 'subtotals' || model.prefs.pricing === 'itemized') {
        var st = calc.groups[gi] ? calc.groups[gi].subtotals : null;
        if (st) {
          var parts = [];
          ['one-time', 'monthly', 'annual'].forEach(function (k) { if (st[k]) parts.push(money(st[k]) + BILLING_SUFFIX[k]); });
          if (parts.length) h += '<div class="pd-group-sub">' + esc(parts.join(' + ')) + '</div>';
        }
      }
      h += '</div>';
      if (g.intro || model.editable) h += ed(model, 'product_groups.' + gi + '.intro', 'p', 'pd-group-intro', g.intro, { placeholder: 'One line on what this group does for the customer' });
      (g.items || []).forEach(function (it, ii) {
        var img = showImg && it.image_id != null && model.imageUrl ? model.imageUrl(it.image_id) : null;
        var cls = 'pd-item' + (model.prefs.pricing === 'itemized' ? ' pd-item--priced' : '') + (showImg ? ' pd-item--img' : '');
        h += '<div class="' + cls + '">';
        if (showImg) {
          h += '<div class="pd-item-img' + (!img && !model.editable ? ' pd-item-img--none' : '') + '">' + (img ? '<img src="' + esc(img) + '" alt="' + esc(it.name) + '">' : '');
          if (model.editable) h += '<button type="button" class="pd-ctl-btn pd-img-btn" data-act="pick-image" data-g="' + gi + '" data-i="' + ii + '">' + (img ? 'Change' : '+ Picture') + '</button>';
          h += '</div>';
        }
        h += '<div class="pd-item-body">';
        h += ed(model, 'product_groups.' + gi + '.items.' + ii + '.name', 'h4', '', it.name);
        var meta = [];
        if (it.manufacturer || model.editable) meta.push(ed(model, 'product_groups.' + gi + '.items.' + ii + '.manufacturer', 'span', '', it.manufacturer, { placeholder: 'Manufacturer' }));
        if (model.prefs.show_part_numbers !== false && (it.part_number || model.editable)) meta.push(ed(model, 'product_groups.' + gi + '.items.' + ii + '.part_number', 'span', 'pd-pn', it.part_number, { placeholder: 'Part #' }));
        if (meta.length) h += '<div class="pd-item-meta">' + meta.join('<i>·</i>') + '</div>';
        h += ed(model, 'product_groups.' + gi + '.items.' + ii + '.description', 'p', 'pd-item-desc', it.description, { placeholder: 'What it is' });
        if (it.value || model.editable) {
          h += '<p class="pd-item-value"><b>Why it matters:</b> ' + (model.editable
            ? '<span data-edit="product_groups.' + gi + '.items.' + ii + '.value" contenteditable="true">' + esc(it.value) + '</span>'
            : esc(it.value)) + '</p>';
        }
        if (model.editable) h += '<button type="button" class="pd-ctl-btn pd-remove" data-act="remove-item" data-g="' + gi + '" data-i="' + ii + '" title="Remove this item">Remove item</button>';
        h += '</div>';
        h += itemPriceCells(model, it, gi, ii);
        h += '</div>';
      });
      h += '</div>';
    });
    return h + '</section>';
  }

  function secInvestment(model, brand, calc) {
    if (model.prefs.pricing === 'none') return '';
    var t = calc.totals;
    var cards = [];
    var order = brand.id === 'peoplefirst' ? ['monthly', 'one-time', 'annual'] : ['one-time', 'monthly', 'annual'];
    var labels = { 'one-time': 'One-time investment', monthly: 'Monthly investment', annual: 'Annual investment' };
    order.forEach(function (k) {
      if (t[k]) cards.push('<div class="pd-invest-card' + (cards.length === 0 ? ' pd-invest-card--lead' : '') + '"><span>' + labels[k] + '</span><b>' + esc(money(t[k])) + '<small>' + BILLING_SUFFIX[k] + '</small></b></div>');
    });
    if (!cards.length && !model.content.investment_note && !model.editable) return '';
    var h = '<section class="pd-sec pd-invest">' + heading(brand.headings.investment);
    if (cards.length) h += '<div class="pd-invest-grid">' + cards.join('') + '</div>';
    if (calc.missing) h += '<p class="pd-invest-missing">' + (model.editable ? calc.missing + ' item' + (calc.missing === 1 ? ' has' : 's have') + ' no price yet and ' + (calc.missing === 1 ? 'is' : 'are') + ' not counted above.' : 'Items marked TBD will be priced separately.') + '</p>';
    h += paras(model, 'investment_note', model.content.investment_note);
    var valid = Number(model.prefs.valid_days);
    if (valid > 0) h += '<p class="pd-fine">Pricing valid through ' + esc(addDays(model.prefs.proposal_date, valid)) + '.' + (model.sell_quote_number ? ' Reference: ConnectWise quote #' + esc(model.sell_quote_number) + '.' : '') + '</p>';
    return h + '</section>';
  }

  function secTimeline(model, brand) {
    var list = model.content.timeline || [];
    if (!list.length) return '';
    var h = '<section class="pd-sec pd-timeline">' + heading(brand.headings.timeline) + '<ol class="pd-steps">';
    list.forEach(function (p, i) {
      h += '<li><span class="pd-step-num">' + (i + 1) + '</span><div>' + ed(model, 'timeline.' + i + '.phase', 'h4', '', p.phase) + ed(model, 'timeline.' + i + '.detail', 'p', '', p.detail) + '</div></li>';
    });
    return h + '</ol></section>';
  }

  function secList(model, brand, id, cls) {
    var list = model.content[id] || [];
    if (!list.length && !model.editable) return '';
    return '<section class="pd-sec pd-' + id.replace('_', '-') + '">' + heading(brand.headings[id]) + bullets(model, id, list, cls) + '</section>';
  }

  function secAcceptance(model, brand) {
    var h = '<section class="pd-sec pd-accept">' + heading(brand.headings.acceptance);
    h += '<p class="pd-fine">' + esc(B.common.acceptanceText) + '</p>';
    h += '<div class="pd-sign"><div><span></span><label>Authorized signature</label></div><div><span></span><label>Printed name &amp; title</label></div><div><span></span><label>Date</label></div></div>';
    h += '<div class="pd-contact"><b>Questions?</b> ' + esc((model.rep && model.rep.name) || 'Your CodeBlue account manager') +
      (model.rep && model.rep.email ? ' · ' + esc(model.rep.email) : '') + ' · ' + esc(B.common.phone) + ' · ' + esc(B.common.website) + '</div>';
    return h + '</section>';
  }

  // ---- marketing elements a rep added (content.blocks; see elements.js) -------
  function blockHtml(model, b, i) {
    var P = 'blocks.' + i + '.', h = '', img = b.image_id != null && model.imageUrl ? model.imageUrl(b.image_id) : null;
    if (b.kind === 'page') {
      h = img ? '<div class="pd-page"><img src="' + esc(img) + '" alt="' + esc(b.title) + '"></div>' : '';
    } else if (b.kind === 'picture') {
      h = img ? '<figure class="pd-pic pd-pic--' + esc(b.size || 'm') + '"><img src="' + esc(img) + '" alt="' + esc(b.title) + '">' + (b.title || model.editable ? ed(model, P + 'title', 'figcaption', '', b.title, { placeholder: 'Caption (optional)' }) : '') + '</figure>' : '';
    } else if (b.kind === 'badge') {
      h = '<div class="pd-badge">' + S.svg({ shape: 'graphic', name: 'badge', w: 300, h: 50, stretch: true }) + ed(model, P + 'title', 'div', 'pd-badge-text', b.title, { placeholder: 'Heading' }) + '</div>';
    } else if (b.kind === 'graphic') {
      h = '<div class="pd-graphic">' + S.svg(b.name === 'bands-footer' ? { shape: 'graphic', name: 'bands-footer', w: 680, h: 34 } : { shape: 'graphic', name: 'rule', w: 680, h: 5 }) + '</div>';
    } else if (b.kind === 'qr') {
      h = '<div class="pd-qr">' + S.svg({ shape: 'qr', text: b.url, fill: S.C.blue, w: 100, h: 100 }) + '<div>' + ed(model, P + 'title', 'h3', '', b.title, { placeholder: 'Heading' }) + ed(model, P + 'body', 'p', '', b.body, { placeholder: 'What the reader finds there' }) + '<small>' + esc(b.url.replace(/^https?:\/\//, '').replace(/\/$/, '')) + '</small></div></div>';
    } else {
      var on = b.kind === 'service';
      h = '<div class="pd-block' + (on ? ' pd-block--service' : '') + '">' + (on && b.icon && S.icons[b.icon] ? '<span class="pd-block-ico">' + S.svg({ shape: 'icon', name: b.icon, w: 40, h: 40, fill: S.C.white }) + '</span>' : '') +
        '<div class="pd-block-main">' + (b.title || model.editable ? ed(model, P + 'title', 'h3', '', b.title, { placeholder: 'Heading (optional)' }) : '') + (b.body || model.editable ? paras(model, P + 'body', b.body) : '') +
        ((b.bullets || []).length ? bullets(model, P + 'bullets', b.bullets, 'pd-bullets--check' + (b.bullets.length > 3 ? ' pd-bullets--cols' : '')) : '') + '</div></div>';
    }
    if (!model.editable) return h;
    var btn = function (act, label, title) { return '<button type="button" class="pd-ctl-btn" data-act="' + act + '" data-b="' + i + '" title="' + title + '">' + label + '</button>'; };
    return '<div class="pd-el" data-block="' + esc(b.id) + '">' + (h || '<p class="pd-fine">This picture is no longer available.</p>') + '<div class="pd-el-tools pd-ctl">' + btn('block-up', '↑ Up', 'Move up') + btn('block-down', '↓ Down', 'Move down') + (b.kind === 'picture' ? btn('block-size', 'Size', 'Change size') : '') + btn('block-remove', 'Remove', 'Remove from the proposal') + '</div></div>';
  }
  /** Elements placed after one section ('cover' = first thing on page 2). */
  function blocksAfter(model, id) {
    return (model.content.blocks || []).map(function (b, i) { return b.after === id ? blockHtml(model, b, i) : ''; }).join('');
  }

  function html(model) {
    var brand = B.forType(model.type);
    var prefs = model.prefs || {};
    model.prefs = prefs;
    var c = model.content || {};
    model.content = c;
    var calc = compute(c);
    var out = '<article class="pdoc pdoc--' + brand.id + (model.editable ? ' pdoc--editable' : '') + '" style="' + cssVars(brand) + '">';
    out += cover(model, brand);
    out += '<div class="pd-body">' + blocksAfter(model, 'cover');
    brand.order.forEach(function (id) {
      if (isOn(prefs, id)) switch (id) {
        case 'executive_summary': out += secExecutive(model, brand); break;
        case 'situation': out += secSituation(model); break;
        case 'solution_overview': out += secSolution(model); break;
        case 'outcomes': out += secOutcomes(model, brand); break;
        case 'program': out += secProgram(model, brand); break;
        case 'products': out += secProducts(model, brand, calc); break;
        case 'investment': out += secInvestment(model, brand, calc); break;
        case 'timeline': out += secTimeline(model, brand); break;
        case 'why_codeblue': out += secList(model, brand, 'why_codeblue', 'pd-bullets--check'); break;
        case 'assumptions': out += secList(model, brand, 'assumptions', ''); break;
        case 'next_steps': out += secList(model, brand, 'next_steps', 'pd-bullets--num'); break;
        case 'acceptance': out += secAcceptance(model, brand); break;
      }
      out += blocksAfter(model, id); // stays put even when the section before it is switched off
    });
    out += '</div>';
    out += '<footer class="pd-foot"><span>' + esc(B.common.footerText) + '</span></footer>';
    out += '</article>';
    return out;
  }

  window.ProposalDoc = { compute: compute, html: html, money: money, fmtDate: fmtDate, addDays: addDays, esc: esc, BILLING_LABEL: BILLING_LABEL, BILLING_SUFFIX: BILLING_SUFFIX };
})();
