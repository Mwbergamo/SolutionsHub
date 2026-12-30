/*
 * marketing/studio/brand.js -- the CodeBlue brand rules for Design Studio
 * (added 2026-12-30, per Michael: the "Clyde Templates" look from Canva is
 * the approved standard).
 *
 * Single source of truth for colors, fonts, page sizes, brand graphics and
 * icons. The editor only ever offers what is in this file, and
 * marketing/api/studio-core.php enforces the same colors and fonts on save,
 * so keep the two lists in step.
 *
 * Every graphic is described once, as filled/stroked paths in the element's
 * own coordinates (parts()), and drawn by all three outputs from that one
 * description: screen/PNG (canvas), PDF (vector) and PowerPoint (native,
 * editable shapes). See render.js.
 */
(function () {
  'use strict';

  // The standard green, blue and red are the exact flat colors of the CodeBlue
  // logo (Michael, 2026-12-30). Proposal Creator reads its colors from here too.
  var COLORS = [
    { id: 'blue',      name: 'CodeBlue blue',  hex: '#182857' },
    { id: 'green',     name: 'CodeBlue green', hex: '#799B3E' },
    { id: 'red',       name: 'CodeBlue red',   hex: '#8B2233' },
    { id: 'black',     name: 'Black',       hex: '#1A1A1A' },
    { id: 'gray',      name: 'Gray',        hex: '#5B6670' },
    { id: 'silver',    name: 'Silver',      hex: '#C1C6CB' },
    { id: 'tintblue',  name: 'Soft blue',   hex: '#E8EBF3' },
    { id: 'tintgreen', name: 'Soft green',  hex: '#EFF3E6' },
    { id: 'tintred',   name: 'Soft red',    hex: '#F6EAEC' },
    { id: 'tintgray',  name: 'Soft gray',   hex: '#F4F6F8' },
    { id: 'white',     name: 'White',       hex: '#FFFFFF' }
  ];
  var C = {};
  COLORS.forEach(function (c) { C[c.id] = c.hex; });

  // css: family on screen and in PDF. pptx: a font that ships with Office, so
  // a deck looks right on any PC. pptxScale keeps line breaks close when the
  // Office font runs wider or narrower.
  var FONTS = {
    display: { id: 'display', name: 'Title',   css: 'CB Display', bold: true,  pptx: 'Century Gothic', pptxScale: 0.97 },
    heading: { id: 'heading', name: 'Heading', css: 'CB Heading', bold: false, pptx: 'Arial Narrow',  pptxScale: 0.82, pptxBold: true },
    body:    { id: 'body',    name: 'Body',    css: 'CB Body',    bold: true,  pptx: 'Calibri',       pptxScale: 1 }
  };

  // Page sizes. Print and slides are in points (72 = 1 inch); social is in
  // pixels. bleed is in points and only applies to print.
  var IN = 72;
  var FORMATS = [
    { id: 'letter',    group: 'Flysheets and brochures', name: 'Flysheet',            w: 8.5 * IN, h: 11 * IN,  unit: 'in', bleed: 9 },
    { id: 'letter-l',  group: 'Flysheets and brochures', name: 'Flysheet, landscape', w: 11 * IN,  h: 8.5 * IN, unit: 'in', bleed: 9 },
    { id: 'trifold',   group: 'Flysheets and brochures', name: 'Tri-fold brochure',   w: 11 * IN,  h: 8.5 * IN, unit: 'in', bleed: 9, folds: [3.6875 / 11, 7.375 / 11] },
    { id: 'halfsheet', group: 'Flysheets and brochures', name: 'Half sheet',          w: 5.5 * IN, h: 8.5 * IN, unit: 'in', bleed: 9 },
    { id: 'deck',      group: 'Presentations', name: 'Presentation (16:9)',           w: 960,      h: 540,      unit: 'in', bleed: 0, deck: true },
    { id: 'deck43',    group: 'Presentations', name: 'Presentation (4:3)',            w: 720,      h: 540,      unit: 'in', bleed: 0, deck: true },
    { id: 'product',   group: 'Cards and signs', name: 'Express product card',        w: 4.5 * IN, h: 6 * IN,   unit: 'in', bleed: 9 },
    { id: 'postcard',  group: 'Cards and signs', name: 'Postcard (6 x 4)',            w: 6 * IN,   h: 4 * IN,   unit: 'in', bleed: 9 },
    { id: 'bizcard',   group: 'Cards and signs', name: 'Business card',               w: 3.5 * IN, h: 2 * IN,   unit: 'in', bleed: 9 },
    { id: 'poster',    group: 'Cards and signs', name: 'Poster (18 x 24)',            w: 18 * IN,  h: 24 * IN,  unit: 'in', bleed: 9 },
    { id: 'yard',      group: 'Cards and signs', name: 'Yard sign (24 x 18)',         w: 24 * IN,  h: 18 * IN,  unit: 'in', bleed: 9 },
    { id: 'square',    group: 'Social and ads', name: 'Square post',                  w: 1080, h: 1080, unit: 'px', bleed: 0 },
    { id: 'portrait',  group: 'Social and ads', name: 'Portrait post (4:5)',          w: 1080, h: 1350, unit: 'px', bleed: 0 },
    { id: 'story',     group: 'Social and ads', name: 'Story',                        w: 1080, h: 1920, unit: 'px', bleed: 0 },
    { id: 'linkedin',  group: 'Social and ads', name: 'LinkedIn / Facebook link post', w: 1200, h: 627, unit: 'px', bleed: 0 },
    { id: 'webad',     group: 'Social and ads', name: 'Chamber web ad (1200 x 400)',  w: 1200, h: 400,  unit: 'px', bleed: 0 }
  ];

  // ---- path helpers: everything below returns [cmd, ...numbers] lists ----
  function poly(pts) {
    return pts.map(function (p, i) { return [i ? 'L' : 'M', p[0], p[1]]; }).concat([['Z']]);
  }
  function rrect(x, y, w, h, r) {
    r = Math.max(0, Math.min(r || 0, w / 2, h / 2));
    if (!r) return poly([[x, y], [x + w, y], [x + w, y + h], [x, y + h]]);
    var k = r * 0.4477;
    return [['M', x + r, y], ['L', x + w - r, y], ['C', x + w - k, y, x + w, y + k, x + w, y + r],
      ['L', x + w, y + h - r], ['C', x + w, y + h - k, x + w - k, y + h, x + w - r, y + h],
      ['L', x + r, y + h], ['C', x + k, y + h, x, y + h - k, x, y + h - r],
      ['L', x, y + r], ['C', x, y + k, x + k, y, x + r, y], ['Z']];
  }
  function oval(cx, cy, rx, ry) {
    var k = 0.5523, a = rx * k, b = ry * k;
    return [['M', cx + rx, cy], ['C', cx + rx, cy + b, cx + a, cy + ry, cx, cy + ry],
      ['C', cx - a, cy + ry, cx - rx, cy + b, cx - rx, cy], ['C', cx - rx, cy - b, cx - a, cy - ry, cx, cy - ry],
      ['C', cx + a, cy - ry, cx + rx, cy - b, cx + rx, cy], ['Z']];
  }
  function scaled(w, h, pts) { return poly(pts.map(function (p) { return [p[0] * w, p[1] * h]; })); }

  // ---- brand graphics ------------------------------------------------------
  // Proportions measured from the Clyde Templates cover and inside pages.
  var GRAPHICS = {
    'bands-cover': { name: 'Cover bands', w: 0.43, h: 1, at: 'right', parts: function (w, h) {
      return [
        { fill: C.blue,  d: scaled(w, h, [[.42, 0], [1, 0], [1, .564]]) },
        { fill: C.green, d: scaled(w, h, [[.216, 0], [.42, 0], [1, .564], [1, .761], [.859, .625]]) },
        { fill: C.red,   d: scaled(w, h, [[0, 0], [.129, 0], [.765, .629], [.676, .669]]) },
        { fill: C.blue,  d: scaled(w, h, [[.859, .625], [1, .761], [.509, 1], [.038, 1]]) },
        { fill: C.green, d: scaled(w, h, [[1, .761], [1, .859], [.711, 1], [.509, 1]]) },
        { fill: C.blue,  d: scaled(w, h, [[1, .859], [1, 1], [.711, 1]]) }
      ];
    } },
    'bands-corner': { name: 'Corner bands', w: 0.19, h: 0.45, at: 'topright', parts: function (w, h) {
      return [
        { fill: C.blue,  d: scaled(w, h, [[.52, 0], [1, 0], [1, .48]]) },
        { fill: C.green, d: scaled(w, h, [[.2, 0], [.44, 0], [1, .56], [1, .8]]) },
        { fill: C.red,   d: scaled(w, h, [[0, 0], [.1, 0], [1, .9], [1, 1]]) }
      ];
    } },
    'corner-tri': { name: 'Corner triangle', w: 0.18, h: 0.19, at: 'bottomright', parts: function (w, h) {
      return [{ fill: C.blue, d: scaled(w, h, [[1, 0], [1, 1], [0, 1]]) }];
    } },
    'bands-footer': { name: 'Footer bands', w: 1, h: 0.12, at: 'bottom', parts: function (w, h) {
      var x = w * .62, s = h * .75, t = h * .3;
      function slash(a, b) { return poly([[x + s * a, t], [x + s * b, t], [x + s * (b - .7), h], [x + s * (a - .7), h]]); }
      return [
        { fill: C.blue,  d: poly([[0, t], [x, t], [x - s * .7, h], [0, h]]) },
        { fill: C.green, d: slash(.22, .95) },
        { fill: C.red,   d: slash(1.17, 1.6) },
        { fill: C.blue,  d: poly([[x + s * 1.82, t], [w, t], [w, h], [x + s * 1.12, h]]) }
      ];
    } },
    'bands-slash': { name: 'Slashes', w: 0.2, h: 0.12, at: 'center', parts: function (w, h) {
      return [
        { fill: C.blue,  d: scaled(w, h, [[.24, 0], [.46, 0], [.22, 1], [0, 1]]) },
        { fill: C.green, d: scaled(w, h, [[.51, 0], [.73, 0], [.49, 1], [.27, 1]]) },
        { fill: C.red,   d: scaled(w, h, [[.78, 0], [1, 0], [.76, 1], [.54, 1]]) }
      ];
    } },
    'rule': { name: 'Three-color line', w: 0.84, h: 0.006, at: 'center', parts: function (w, h) {
      return [{ fill: C.blue, d: rrect(0, 0, w * .6, h) }, { fill: C.green, d: rrect(w * .6, 0, w * .25, h) }, { fill: C.red, d: rrect(w * .85, 0, w * .15, h) }];
    } },
    'swoosh': { name: 'Soft swoosh', w: 0.8, h: 0.77, at: 'bottomright', parts: function (w, h) {
      return [
        { fill: C.tintblue, d: [['M', w, 0], ['C', w * .88, h * .3, w * .7, h * .56, w * .42, h * .74], ['C', w * .72, h * .66, w * .93, h * .42, w, h * .2], ['Z']] },
        { fill: C.tintgreen, d: [['M', w, h * .3], ['C', w * .84, h * .86, w * .28, h * .7, 0, h], ['L', w * .24, h], ['L', w, h * .55], ['Z']] },
        { fill: '#D9DDE8', d: [['M', w, h * .34], ['C', w * .93, h * .9, w * .5, h * .82, w * .235, h], ['L', w, h], ['Z']] }
      ];
    } },
    'squares': { name: 'Rounded squares', w: 0.32, h: 0.17, at: 'topleft', parts: function (w, h) {
      var u = Math.min(w / 191, h / 127), sw = 1.3 * u;
      return [[61, 0, 27], [150, 7, 41], [60, 56, 18], [93, 57, 50], [0, 71, 18], [33, 99, 27]].map(function (s) {
        return { stroke: C.silver, sw: sw, d: rrect(s[0] * u + sw / 2, s[1] * u + sw / 2, s[2] * u - sw, s[2] * u - sw, s[2] * u * .2) };
      });
    } },
    'dots': { name: 'Dot grid', w: 0.15, h: 0.036, at: 'center', parts: function (w, h) {
      var r = 6, c = Math.max(3, Math.round(r * w / h)), g = Math.min(w / c, h / r), out = [];
      for (var i = 0; i < c; i++) for (var j = 0; j < r; j++) out = out.concat(oval(w / c * (i + .5), h / r * (j + .5), g * .3, g * .3));
      return [{ fill: C.silver, d: out }];
    } },
    'pulse': { name: 'Heartbeat circle', w: 0.09, h: 0.07, square: true, at: 'center', color: C.silver, parts: function (w, h, color) {
      var s = Math.min(w, h), ox = (w - s) / 2, oy = (h - s) / 2, sw = s * .035;
      var p = [[.02, .5], [.27, .5], [.32, .4], [.37, .62], [.43, .2], [.5, .82], [.56, .26], [.62, .66], [.67, .42], [.72, .5], [.98, .5]];
      return [
        { stroke: color, sw: sw, d: oval(ox + s / 2, oy + s / 2, s / 2 - sw, s / 2 - sw) },
        { stroke: color, sw: sw, d: p.map(function (q, i) { return [i ? 'L' : 'M', ox + q[0] * s, oy + q[1] * s]; }) }
      ];
    } },
    'badge': { name: 'Section badge', w: 0.39, h: 0.072, at: 'center', parts: function (w, h) {
      var a = h * .28, o = h * .1, sw = Math.max(.75, h * .03);
      function hex(x, y, ww, hh, n) { return poly([[x + n, y], [x + ww - n, y], [x + ww, y + hh / 2], [x + ww - n, y + hh], [x + n, y + hh], [x, y + hh / 2]]); }
      return [
        { fill: C.red, d: hex(0, o, w, h - 2 * o, a) },
        { fill: C.blue, stroke: C.white, sw: sw, d: hex(a * .95, sw / 2, w - a * 1.9, h - sw, a) }
      ];
    } }
  };

  // ---- icons: simple line icons on a 24 x 24 grid ---------------------------
  var ICONS = {
    shield:   ['Security', 'M12 2.5 L20 5.5 L20 11.5 C20 16.5 16.5 20 12 21.5 C7.5 20 4 16.5 4 11.5 L4 5.5 Z M8.5 12 L11 14.5 L15.5 9.5'],
    lock:     ['Lock', 'M5 10.5 L19 10.5 L19 21 L5 21 Z M8 10.5 L8 7.5 C8 1.8 16 1.8 16 7.5 L16 10.5 M12 14.5 L12 17'],
    cloud:    ['Cloud', 'M7 19 C1.5 19 1.5 11.5 6.5 11 C7 4 16.5 4 17.5 10 C23 10.5 22.5 19 17.5 19 Z'],
    server:   ['Server', 'M4 3.5 L20 3.5 L20 10.5 L4 10.5 Z M4 13.5 L20 13.5 L20 20.5 L4 20.5 Z M7.5 7 L8.5 7 M7.5 17 L8.5 17 M12 7 L16.5 7 M12 17 L16.5 17'],
    laptop:   ['Computer', 'M5 5 L19 5 L19 15 L5 15 Z M2.5 19 L21.5 19'],
    network:  ['Network', 'M9 3 L15 3 L15 8 L9 8 Z M3 16 L9 16 L9 21 L3 21 Z M15 16 L21 16 L21 21 L15 21 Z M12 8 L12 12 M6 16 L6 12 L18 12 L18 16'],
    wifi:     ['Wireless', 'M2.5 9.5 C8 4 16 4 21.5 9.5 M6 13.5 C9.5 10 14.5 10 18 13.5 M9.5 17 C11 15.6 13 15.6 14.5 17 M12 20 L12 20.3'],
    phone:    ['Phone', 'M5 3.5 L9 3.5 L11 8.5 L8.5 10 C9.5 12.5 11.5 14.5 14 15.5 L15.5 13 L20.5 15 L20.5 19 C20.5 20 19.7 20.7 18.7 20.6 C10.5 20 4 13.5 3.4 5.3 C3.3 4.3 4 3.5 5 3.5 Z'],
    headset:  ['Help desk', 'M4 14 L4 12 C4 1.8 20 1.8 20 12 L20 14 M4 13 L7.5 13 L7.5 19 L4 19 Z M16.5 13 L20 13 L20 19 L16.5 19 Z M20 19 C20 21.5 17 21.5 13.5 21.5'],
    camera:   ['Camera', 'M3 7 L16 4 L17.5 10 L4.5 13 Z M17 7 L20.5 8.5 M9 12 L10.5 17 L4 17 M4 14.5 L4 20'],
    door:     ['Access control', 'M6 21 L6 3 L18 3 L18 21 M3.5 21 L20.5 21 M14.5 12 L14.5 13'],
    cable:    ['Cabling', 'M7 3 L17 3 L17 11 L14.5 11 L14.5 14 L9.5 14 L9.5 11 L7 11 Z M10 3 L10 6.5 M12 3 L12 6.5 M14 3 L14 6.5 M12 14 L12 21.5'],
    mail:     ['Email', 'M3 5.5 L21 5.5 L21 18.5 L3 18.5 Z M3 6.5 L12 13 L21 6.5'],
    printer:  ['Printing', 'M7 8.5 L7 3 L17 3 L17 8.5 M7 17 L3.5 17 L3.5 8.5 L20.5 8.5 L20.5 17 L17 17 M7 14 L17 14 L17 21 L7 21 Z'],
    backup:   ['Backup', 'M4 12 C4 1.5 18 1 19.5 9 M20 4 L19.5 9 L14.5 8.5 M20 12 C20 22.5 6 23 4.5 15 M4 20 L4.5 15 L9.5 15.5'],
    people:   ['People', 'M9 11 C4.5 11 4.5 4 9 4 C13.5 4 13.5 11 9 11 Z M2.5 20 C2.5 12.5 15.5 12.5 15.5 20 M16 4.5 C19.5 5 19.5 10.5 16 11 M18 14 C20.5 15 21.5 17 21.5 20'],
    check:    ['Check', 'M12 2.5 C24.7 2.5 24.7 21.5 12 21.5 C-0.7 21.5 -0.7 2.5 12 2.5 Z M7.5 12.5 L10.7 15.5 L16.5 9'],
    clock:    ['Time', 'M12 2.5 C24.7 2.5 24.7 21.5 12 21.5 C-0.7 21.5 -0.7 2.5 12 2.5 Z M12 7 L12 12 L15.5 14'],
    chart:    ['Results', 'M3.5 3.5 L3.5 20.5 L20.5 20.5 M7 16 L11 11 L14 13.5 L20 6.5'],
    wrench:   ['Service', 'M14.5 3.5 C10.5 4 9 7.5 10.3 10.5 L3.5 17.3 L6.7 20.5 L13.5 13.7 C17 15 20.5 13 20.5 9 L17.3 11 L13.5 7.5 Z'],
    star:     ['Star', 'M12 2.8 L14.8 9 L21.5 9.7 L16.5 14.2 L18 20.8 L12 17.4 L6 20.8 L7.5 14.2 L2.5 9.7 L9.2 9 Z'],
    pin:      ['Location', 'M12 21.5 C4 13 4.5 9.5 4.5 9.5 C4.5 -0.2 19.5 -0.2 19.5 9.5 C19.5 9.5 20 13 12 21.5 Z M12 12 C8.7 12 8.7 7 12 7 C15.3 7 15.3 12 12 12 Z'],
    globe:    ['Web', 'M12 2.5 C24.7 2.5 24.7 21.5 12 21.5 C-0.7 21.5 -0.7 2.5 12 2.5 Z M2.8 12 L21.2 12 M12 2.5 C6.5 8 6.5 16 12 21.5 M12 2.5 C17.5 8 17.5 16 12 21.5'],
    calendar: ['Schedule', 'M3.5 5 L20.5 5 L20.5 20.5 L3.5 20.5 Z M3.5 10 L20.5 10 M8 2.5 L8 7 M16 2.5 L16 7']
  };

  function iconPath(str, w, h) {
    var s = Math.min(w, h) / 24, ox = (w - 24 * s) / 2, oy = (h - 24 * s) / 2, out = [], m, re = /([MLCZ])([^MLCZ]*)/g;
    while ((m = re.exec(str))) {
      var n = (m[2].match(/-?[\d.]+/g) || []).map(Number);
      out.push([m[1]].concat(n.map(function (v, i) { return v * s + (i % 2 ? oy : ox); })));
    }
    return out;
  }

  function qrParts(text, w, h, color) {
    var q = window.qrcode(0, 'M');
    try { q.addData(String(text || 'https://codebluetechnology.com')); q.make(); }
    catch (e) { return [{ fill: C.tintgray, d: rrect(0, 0, w, h, 0) }]; }
    var n = q.getModuleCount(), s = Math.min(w, h), c = s / (n + 4), d = [];
    for (var r = 0; r < n; r++) {
      for (var i = 0; i < n; i++) {
        if (!q.isDark(r, i)) continue;
        var j = i;
        while (j + 1 < n && q.isDark(r, j + 1)) j++;           // merge runs: fewer shapes, no hairlines
        d = d.concat(rrect((i + 2) * c, (r + 2) * c, (j - i + 1) * c, c * 1.02, 0));
        i = j;
      }
    }
    return [{ fill: C.white, d: rrect(0, 0, s, s, 0) }, { fill: color || C.black, d: d }];
  }

  /** The filled/stroked paths for one vector element, in its own w x h box. */
  function parts(el) {
    var w = el.w, h = el.h;
    switch (el.shape) {
      case 'rect': {
        var sw = el.sw || 0, i = el.stroke ? sw / 2 : 0;
        return [{ fill: el.fill || null, stroke: el.stroke || null, sw: sw, d: rrect(i, i, w - 2 * i, h - 2 * i, el.r || 0) }];
      }
      case 'ellipse': {
        var s2 = el.sw || 0, k = el.stroke ? s2 / 2 : 0;
        return [{ fill: el.fill || null, stroke: el.stroke || null, sw: s2, d: oval(w / 2, h / 2, w / 2 - k, h / 2 - k) }];
      }
      case 'line': return [{ fill: el.fill || C.blue, d: rrect(0, 0, w, h, 0) }];
      case 'graphic': {
        var g = GRAPHICS[el.name];
        return g ? g.parts(w, h, el.fill || g.color) : [];
      }
      case 'icon': {
        var ic = ICONS[el.name];
        return ic ? [{ stroke: el.fill || C.blue, sw: Math.min(w, h) * .065, d: iconPath(ic[1], w, h) }] : [];
      }
      case 'qr': return qrParts(el.text, w, h, el.fill);
    }
    return [];
  }

  /** One vector element as an <svg> string, for web pages (Proposal Creator's documents). */
  function svg(el, cls) {
    var n = function (v) { return Math.round(v * 100) / 100; };
    return '<svg' + (cls ? ' class="' + cls + '"' : '') + ' viewBox="0 0 ' + n(el.w) + ' ' + n(el.h) + '" preserveAspectRatio="' + (el.stretch ? 'none' : 'xMidYMid meet') + '" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">' +
      parts(el).map(function (p) {
        return '<path d="' + p.d.map(function (c) { return c[0] + c.slice(1).map(n).join(' '); }).join('') + '" fill="' + (p.fill || 'none') + '"' + (p.stroke && p.sw ? ' stroke="' + p.stroke + '" stroke-width="' + n(p.sw) + '" stroke-linejoin="round" stroke-linecap="round"' : '') + '/>';
      }).join('') + '</svg>';
  }

  var LOGOS = [
    { src: '/assets/brand/codeblue-logo-color.png', name: 'CodeBlue logo, color', w: 1000, h: 409 },
    { src: '/assets/brand/codeblue-logo-white.png', name: 'CodeBlue logo, white (for dark areas)', w: 1273, h: 336, dark: true }
  ];
  var P = '/assets/products/';
  var BUILTIN = [
    ['/assets/peoplefirst-illustration.png', 'PeopleFirst team member', 653, 1530, 'photo'],
    [P + 'computer-form-laptop-14.png', 'Laptop, 14 inch', 670, 452], [P + 'computer-form-laptop-15-16.png', 'Laptop, 15 to 16 inch', 940, 713],
    [P + 'computer-form-mini-desktop.png', 'Mini desktop', 478, 434], [P + 'computer-form-tower-desktop.png', 'Tower desktop', 370, 522],
    [P + 'computer-form-tablet.png', 'Tablet', 564, 468], [P + 'monitor.png', 'Monitor', 386, 303],
    [P + 'firewall-small.png', 'Firewall, small', 609, 235], [P + 'firewall-large.png', 'Firewall, large', 555, 122],
    [P + 'switch-24port.png', 'Network switch, 24 port', 593, 118], [P + 'switch-48port.png', 'Network switch, 48 port', 640, 208],
    [P + 'camera-dome-white.jpg', 'Dome camera', 536, 536], [P + 'camera-turret-white.jpg', 'Turret camera', 500, 500],
    [P + 'camera-bullet-white.jpg', 'Bullet camera', 500, 500], [P + 'nvr-16ch.png', 'Camera recorder', 615, 188],
    [P + 'ups-medium.png', 'Battery backup', 346, 462], [P + 'cellular-router-peplink.jpg', 'Cellular router', 640, 640]
  ].map(function (a) { return { src: a[0], name: a[1], w: a[2], h: a[3], category: a[4] || 'product' }; });

  window.STUDIO_BRAND = {
    colors: COLORS, C: C, fonts: FONTS, formats: FORMATS, graphics: GRAPHICS, icons: ICONS, logos: LOGOS, builtin: BUILTIN,
    parts: parts, svg: svg,
    format: function (id) { return FORMATS.filter(function (f) { return f.id === id; })[0] || null; },
    contact: { phone: '(804) 521-7660', web: 'codebluetechnology.com', email: 'Service@codebluetechnology.com', street: '9204 Center Oak Court', city: 'Mechanicsville, VA 23116', tagline: 'When your business depends on IT' }
  };
})();
