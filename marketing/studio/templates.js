/*
 * marketing/studio/templates.js -- the ready-made CodeBlue templates
 * (added 2026-12-30). Built from the approved Clyde Templates look: white
 * page, navy / blue / green bands, two-weight titles, Bebas section heads.
 *
 * Text in [square brackets] is a blank to fill in; the pre-export check
 * flags any that are left. Team templates saved from the editor live in the
 * database, not here.
 */
(function () {
  'use strict';
  var B = window.STUDIO_BRAND, C = B.C, K = B.contact;
  var LOGO = '/assets/brand/codeblue-logo-color.png', LOGOW = '/assets/brand/codeblue-logo-white.png', PROD = '/assets/products/';

  function t(x, y, w, text, font, size, color, o) {
    o = o || {}; var runs = [], out = '', re = /\*\*(.+?)\*\*/g, last = 0, m;
    while ((m = re.exec(text))) { out += text.slice(last, m.index); runs.push([out.length, out.length + m[1].length]); out += m[1]; last = re.lastIndex; }
    out += text.slice(last);
    var el = Object.assign({ type: 'text', x: x, y: y, w: w, h: size * 1.4, text: out, font: font, size: size, color: color, align: 'left', lh: font === 'body' ? 1.18 : 1, track: 0, rot: 0, op: 1 }, o);
    if (runs.length) el.runs = runs;
    return el;
  }
  function img(src, x, y, w, h, o) { return Object.assign({ type: 'image', src: src, x: x, y: y, w: w, h: h, fit: src && src.indexOf('/assets/') === 0 ? 'contain' : 'cover', r: 0, rot: 0, op: 1 }, o || {}); }
  function logo(x, y, w, white) { return img(white ? LOGOW : LOGO, x, y, w, w * (white ? 336 / 1273 : 409 / 1000), { logo: true }); }
  function v(shape, x, y, w, h, o) { return Object.assign({ type: 'vec', shape: shape, x: x, y: y, w: w, h: h, rot: 0, op: 1 }, o || {}); }
  function rect(x, y, w, h, fill, o) { return v('rect', x, y, w, h, Object.assign({ fill: fill }, o || {})); }
  function g(name, x, y, w, h, o) { return v('graphic', x, y, w, h, Object.assign({ name: name, locked: true }, o || {})); }
  function icon(name, x, y, s, fill) { return v('icon', x, y, s, s, { name: name, fill: fill || C.blue }); }
  function page(els, bg, notes) { var p = { bg: bg || C.white, els: els }; if (notes) p.notes = notes; return p; }
  function doc(fid, pages) { var f = B.format(fid); return { format: f.id, w: f.w, h: f.h, unit: f.unit, bleed: f.bleed, pages: pages }; }

  // Band sets, extended past the trim by the bleed so nothing leaves a white edge.
  function cover(W, H, b, frac) { var w = W * (frac || .43); return g('bands-cover', W - w, -b, w + b, H + 2 * b); }
  function corner(W, H, b, s) { s = s || 1; return [g('bands-corner', W - W * .19 * s, -b, W * .19 * s + b, H * .45 * s + b), g('corner-tri', W - W * .17 * s, H - H * .19 * s, W * .17 * s + b, H * .19 * s + b)]; }
  function footer(W, H, b, h) { return g('bands-footer', -b, H - h, W + 2 * b, h + b); }

  function feature(x, y, w, ic, head, body, s) {
    s = s || 1;
    return [icon(ic, x, y, 34 * s), t(x, y + 42 * s, w, head, 'heading', 19 * s, C.navy), t(x, y + 65 * s, w, body, 'body', 11.5 * s, C.black)];
  }

  var LIST = [];
  function add(id, format, name, build) { LIST.push({ id: id, format: format, name: name, build: function () { return doc(format, build()); } }); }

  // ---- flysheets and brochures -------------------------------------------------
  add('fly-service', 'letter', 'Service flysheet', function () {
    var W = 612, H = 792;
    return [page([].concat(corner(W, H, 9, .95), [
      logo(48, 40, 150),
      t(48, 128, 420, 'Managed', 'display', 50, C.indigo, { bold: true }),
      t(48, 178, 420, 'IT Services', 'display', 46, C.indigo),
      t(48, 246, 410, 'Proactive IT management keeps your infrastructure secure and performing while you focus on the business. CodeBlue becomes your dedicated IT department.', 'body', 14, C.black),
      rect(48, 328, 60, 4, C.green)
    ], feature(48, 356, 150, 'headset', 'Help desk', 'On-site and remote support for every person on your team.'),
      feature(222, 356, 150, 'shield', 'Security', 'Managed security with oversight and remediation.'),
      feature(396, 356, 150, 'backup', 'Backup', 'Image-based backup, retained for 30 days.'), [
      rect(48, 486, 516, 128, C.tintblue, { r: 8 }),
      t(66, 500, 300, 'What is included', 'heading', 24, C.navy),
      t(66, 532, 230, '• Internal support\n• External protection\n• Asset tracking', 'body', 13, C.black, { lh: 1.35 }),
      t(310, 532, 236, '• Staff onboarding\n• License review and renewals\n• Budget planning for aging assets', 'body', 13, C.black, { lh: 1.35 }),
      t(48, 640, 380, 'Let’s talk about your team.', 'display', 20, C.indigo, { bold: true }),
      t(48, 672, 380, K.phone + '\n' + K.web, 'body', 15, C.navy, { bold: true, lh: 1.25 }),
      t(48, 738, 400, K.street + ', ' + K.city, 'body', 10.5, C.gray)
    ]))];
  });

  add('fly-peoplefirst', 'letter', 'PeopleFirst flysheet', function () {
    var W = 612, H = 792;
    return [page([
      cover(W, H, 9),
      logo(48, 44, 140),
      t(48, 150, 380, 'PeopleFirst', 'display', 54, C.indigo, { bold: true }),
      t(48, 206, 380, 'SUPPORT', 'display', 50, C.indigo),
      t(48, 280, 300, 'Takes care of your team, no matter the nature of the issue.', 'body', 17, C.navy, { bold: true }),
      t(48, 342, 290, '• On-site and remote support\n• Computers, servers, phones and tablets\n• Managed security\n• Quarterly risk reporting\n• After-hours and on-call service\n• A dedicated account manager', 'body', 14, C.black, { lh: 1.5 }),
      rect(48, 520, 300, 112, C.navy, { r: 8 }),
      t(64, 534, 268, 'Priced per person, per month', 'heading', 24, C.white),
      t(64, 566, 268, 'One plan for the people on your team and the technology they use.', 'body', 13.5, C.white),
      t(48, 658, 300, K.phone, 'display', 26, C.indigo, { bold: true }),
      t(48, 692, 300, K.web, 'body', 14, C.navy),
      img('/assets/peoplefirst-illustration.png', 366, 196, 214, 500)
    ])];
  });

  add('fly-product', 'letter', 'Product spotlight', function () {
    var W = 612, H = 792;
    return [page([].concat([footer(W, H, 9, 84)], [
      logo(48, 40, 150),
      t(300, 54, 264, 'Premise security', 'heading', 22, C.green, { align: 'right' }),
      t(48, 130, 516, 'IP Security', 'display', 46, C.indigo, { bold: true }),
      t(48, 178, 516, 'Camera Systems', 'display', 42, C.indigo),
      t(48, 240, 290, 'Commercial-grade IP cameras, strategically placed and professionally installed, with storage sized to your camera count and quality.', 'body', 15, C.black),
      img(PROD + 'camera-dome-white.jpg', 362, 226, 200, 200),
      rect(48, 446, 516, 2, C.silver),
      img(PROD + 'camera-turret-white.jpg', 48, 466, 110, 110), t(170, 486, 130, '**Turret**\nSimple, clean ceiling or wall mounting.', 'body', 12.5, C.black),
      img(PROD + 'camera-bullet-white.jpg', 316, 466, 110, 110), t(438, 486, 126, '**Bullet**\nA visible, directional view of one area.', 'body', 12.5, C.black),
      t(48, 610, 516, 'Protect your space, inside and out.', 'display', 22, C.indigo, { bold: true, align: 'center' }),
      t(48, 644, 516, K.phone + '   |   ' + K.web, 'body', 15, C.navy, { align: 'center', bold: true })
    ]))];
  });

  add('overview', 'letter', 'Program overview (4 pages)', function () {
    var W = 612, H = 792;
    function inside(title, body) {
      return page([g('swoosh', 72, 146, 492 + 57, 655), g('badge', 62, 52, 240, 56, { locked: false }),
        t(80, 68, 204, title, 'heading', 24, C.white, { align: 'center' })].concat(body, [v('graphic', 278, 712, 56, 56, { name: 'pulse', fill: C.white })]));
    }
    return [
      page([cover(W, H, 9), g('squares', 4, 14, 196, 130), t(62, 226, 390, 'PeopleFirst', 'display', 58, C.indigo, { bold: true }), t(62, 288, 390, 'SUPPORT', 'display', 58, C.indigo),
        g('dots', 382, 486, 90, 28), t(62, 470, 270, 'Prepared for\n[Customer name]', 'body', 16, C.navy),
        rect(62, 560, 236, 58, C.navy, { r: 6 }), t(62, 567, 236, K.street + '\n' + K.city, 'body', 17, C.white, { align: 'center' }), logo(48, 688, 190)]),
      page([].concat(corner(W, H, 9), [
        t(82, 70, 400, 'Personalized', 'heading', 88, C.navy), t(82, 160, 400, 'Support', 'body', 30, C.black),
        t(82, 216, 430, 'CodeBlue’s PeopleFirst support program takes care of your team, no matter the nature of the issue. Technology is in most of the things we touch throughout a workday, and our program lends support to the issues that affect production the most.\n\nThe plan includes maintenance, support and service to all areas of your business. We welcome all feedback in the spirit of ensuring your unique needs are met and covered.', 'body', 14, C.black),
        t(82, 528, 330, '**[Your name]**\nDedicated Solutions Consultant\nCodeBlue Technology', 'body', 17, C.black, { lh: 1.25 }), g('dots', 0, 690, 130, 48), v('graphic', 290, 686, 52, 52, { name: 'pulse' })])),
      inside('Included support', [t(72, 140, 452, '**On-site support**\nA critical part of solving technical challenges is the ability to be in the environment. CodeBlue’s approach to resolution involves a relationship between the requestor and their workflow.\n\n**Remote support**\nFor quick-turnaround issues, our technicians can reach you where you are, when you’re ready. Email, call or chat with our support staff.\n\n**Computer and server maintenance**\nCodeBlue monitors each computer and server for manufacturer-approved patches and applies them within a maintenance window.\n\n**Firewall and network**\nMonitoring and support for device health, available updates and manufacturer-recommended maintenance.', 'body', 14, C.black, { lh: 1.22 })]),
      page([cover(W, H, 9), t(62, 200, 330, 'Let’s', 'display', 54, C.indigo), t(62, 256, 330, 'get started', 'display', 48, C.indigo, { bold: true }),
        t(62, 336, 290, K.phone + '\n' + K.email + '\n' + K.web, 'body', 15, C.navy, { lh: 1.6 }), v('qr', 62, 440, 110, 110, { text: 'https://codebluetechnology.com', fill: C.navy }), logo(48, 688, 190)])
    ];
  });

  add('trifold', 'trifold', 'Tri-fold brochure', function () {
    var W = 792, H = 612, p = 261, q = 265.5, x2 = p, x3 = p + q;       // outside: tuck-in flap, back, front
    function sec(x, y, w, head, body) { return [t(x, y, w, head, 'heading', 22, C.navy), t(x, y + 26, w, body, 'body', 12, C.black)]; }
    return [
      page([
        rect(-9, -9, p + 9, H + 18, C.tintblue, { locked: true }),
        t(26, 44, p - 48, 'You’re not a ticket number.', 'display', 25, C.indigo, { bold: true, lh: 1.05 }),
        t(26, 132, p - 48, 'And your IT shouldn’t treat you like one. PeopleFirst covers the people on your team and the technology they use.', 'body', 13.5, C.black),
        icon('headset', 26, 232, 30), t(66, 232, p - 90, '**Priority support**\nOn-site and remote', 'body', 12.5, C.black),
        icon('shield', 26, 290, 30), t(66, 290, p - 90, '**Managed security**\nOversight and remediation', 'body', 12.5, C.black),
        icon('people', 26, 348, 30), t(66, 348, p - 90, '**Dedicated account manager**\nWith a full team behind them', 'body', 12.5, C.black),
        logo(x2 + 57, 226, 150), t(x2 + 20, 312, q - 40, K.phone + '\n' + K.web + '\n' + K.street + '\n' + K.city, 'body', 13, C.navy, { align: 'center', lh: 1.4 }),
        v('qr', x2 + 93, 420, 80, 80, { text: 'https://codebluetechnology.com', fill: C.navy }),
        g('bands-cover', x3 + 142, -9, q - 142 + 9, H + 18), logo(x3 + 22, 36, 112),
        t(x3 + 22, 196, 160, 'IT that puts', 'display', 24, C.indigo), t(x3 + 22, 224, 170, 'people first', 'display', 27, C.indigo, { bold: true }),
        t(x3 + 22, 500, 130, K.tagline, 'body', 13, C.navy, { bold: true })
      ]),
      page([].concat([footer(W, H, 9, 56)], [
        t(26, 40, 480, 'One team for everything your business runs on', 'display', 24, C.indigo, { bold: true, lh: 1.05 })],
        sec(26, 118, q - 46, 'IT Services', 'Proactive IT management, cyber security and equipment, with one dedicated team.'),
        sec(26, 222, q - 46, 'Data Center Services', 'Private and public cloud hosting, hardware hosting and disaster recovery.'),
        sec(26, 326, q - 46, 'Premise Security', 'Commercial-grade cameras and smart door access, professionally installed.'),
        sec(q + 22, 118, q - 44, 'Data Cabling', 'Site assessment, best-fit connectivity, and testing on every connection.'),
        sec(q + 22, 222, q - 44, 'Voice over IP', 'Cloud and premise phone systems, SIP trunking and call centers.'),
        sec(q + 22, 326, q - 44, 'Conference Rooms', 'Displays, audio and video sourced, installed and supported.'), [
        img('', 2 * q + 16, 40, p - 42, 190, { r: 8 }),
        rect(2 * q + 16, 250, p - 42, 206, C.navy, { r: 8 }), t(2 * q + 34, 268, p - 78, 'Ready to talk?', 'heading', 30, C.white),
        t(2 * q + 34, 308, p - 78, 'Tell us what your team needs. We’ll start with a conversation.', 'body', 14, C.white),
        t(2 * q + 34, 398, p - 78, K.phone, 'display', 21, C.white, { bold: true })
      ]))
    ];
  });

  add('event', 'halfsheet', 'Event invitation', function () {
    var W = 396, H = 612;
    return [page([].concat(corner(W, H, 9, 1.1), [logo(34, 34, 130), t(34, 132, 260, 'You’re', 'display', 40, C.indigo), t(34, 172, 300, 'invited', 'display', 50, C.indigo, { bold: true }),
      t(34, 248, 300, '[Event name]', 'heading', 32, C.navy), t(34, 290, 310, '[One or two sentences about the event and who should come.]', 'body', 14, C.black),
      icon('calendar', 34, 372, 26), t(70, 376, 250, '[Day, date and time]', 'body', 15, C.black, { bold: true }), icon('pin', 34, 412, 26), t(70, 412, 250, K.street + '\n' + K.city, 'body', 14, C.black),
      v('qr', 34, 474, 84, 84, { text: 'https://codebluetechnology.com', fill: C.navy }), t(130, 492, 180, '**Scan to learn more**\nor call ' + K.phone, 'body', 13, C.navy)]))];
  });

  // ---- presentations ---------------------------------------------------------------
  add('deck', 'deck', 'CodeBlue presentation (8 slides)', function () {
    var W = 960, H = 540;
    function slide(title, els, notes) {
      return page([g('bands-corner', W - 96, 0, 96, 150), t(56, 40, 760, title, 'display', 32, C.indigo, { bold: true }), rect(56, 86, 56, 4, C.green)].concat(els, [logo(56, 490, 82), rect(150, 507, 754, 1, C.silver)]), C.white, notes);
    }
    function card(x, ic, head, body) { return [rect(x, 140, 266, 300, C.tintblue, { r: 10 }), icon(ic, x + 24, 164, 46), t(x + 24, 228, 218, head, 'display', 20, C.navy, { bold: true }), t(x + 24, 264, 218, body, 'body', 17, C.black)]; }
    return [
      page([cover(W, H, 0, .4), logo(56, 60, 170), t(56, 200, 560, '[Presentation', 'display', 54, C.indigo, { bold: true }), t(56, 262, 560, 'title]', 'display', 54, C.indigo),
        t(56, 350, 480, '[Presenter]  |  [Date]', 'body', 20, C.navy)]),
      slide('Agenda', [t(56, 130, 700, '• [First topic]\n• [Second topic]\n• [Third topic]\n• Questions and next steps', 'body', 26, C.black, { lh: 1.6 })]),
      page([g('bands-cover', 560, 0, 400, 540), rect(0, 0, 560, 540, C.navy, { locked: true }), t(56, 200, 480, 'Who we are', 'display', 50, C.white, { bold: true }), t(56, 276, 440, K.tagline, 'body', 24, C.white)]),
      slide('Five service areas, one team', [].concat.apply([], [['laptop', 'IT Services'], ['cloud', 'Data Center'], ['camera', 'Premise Security'], ['cable', 'Data Cabling'], ['phone', 'Voice over IP']].map(function (s, i) {
        var x = 56 + i * 172; return [rect(x, 150, 160, 200, C.tintblue, { r: 10 }), icon(s[0], x + 52, 184, 56), t(x + 8, 270, 144, s[1], 'display', 17, C.navy, { bold: true, align: 'center' })];
      })).concat([t(56, 384, 840, 'CodeBlue Technology serves businesses across IT Services, Data Center Services, Premise Security, Data Cabling, and Voice over IP.', 'body', 19, C.black)])),
      slide('What PeopleFirst covers', [].concat(card(56, 'headset', 'Support', 'On-site and remote support, plus after-hours and on-call service.'), card(347, 'shield', 'Security', 'Managed oversight and remediation, with quarterly risk reporting.'), card(638, 'people', 'Partnership', 'A dedicated account manager and planning for aging assets.'))),
      slide('[Topic title]', [t(56, 130, 420, '[Say the main point in one sentence.]', 'body', 24, C.navy, { bold: true }), t(56, 216, 420, '• [Supporting point]\n• [Supporting point]\n• [Supporting point]', 'body', 21, C.black, { lh: 1.5 }), img('', 520, 128, 384, 330, { r: 10 })]),
      slide('Next steps', [].concat.apply([], ['[First step and who owns it]', '[Second step and who owns it]', '[Third step and who owns it]'].map(function (s, i) {
        var y = 142 + i * 104; return [v('ellipse', 56, y, 60, 60, { fill: i === 1 ? C.blue : C.navy }), t(56, y + 13, 60, String(i + 1), 'display', 26, C.white, { bold: true, align: 'center' }), t(140, y + 16, 700, s, 'body', 22, C.black)];
      }))),
      page([cover(W, H, 0, .4), t(56, 170, 500, 'Thank', 'display', 60, C.indigo, { bold: true }), t(56, 236, 500, 'you', 'display', 60, C.indigo), t(56, 330, 500, K.phone + '\n' + K.email + '\n' + K.web, 'body', 20, C.navy, { lh: 1.4 }), logo(56, 460, 130)])
    ];
  });

  // ---- cards and signs -----------------------------------------------------------------
  add('product-card', 'product', 'Express product card', function () {
    return [page([t(24, 20, 276, 'NEW IN STORE', 'body', 12, C.gray, { align: 'center', track: 60 }), t(24, 38, 276, '[Product name]', 'display', 22, C.navy, { bold: true, align: 'center' }), t(24, 68, 276, '[Short line about who it is for]', 'body', 12.5, C.gray, { align: 'center' }),
      img(PROD + 'computer-form-laptop-14.png', 72, 88, 180, 122), rect(24, 220, 276, 1, C.navy), t(24, 226, 276, '[$000]', 'display', 28, C.indigo, { bold: true, align: 'center' }), t(24, 262, 276, 'MSRP [$000]', 'body', 11, C.gray, { align: 'center' }), rect(24, 280, 276, 1, C.navy),
      t(24, 290, 276, '**[Processor]**\n**[Memory]** and [storage]\n**[Display]**\n**[Operating system]**\n**[Other feature]**', 'body', 12, C.black, { lh: 1.3 }), logo(118, 384, 88)])];
  });
  add('postcard', 'postcard', 'Postcard', function () {
    var W = 432, H = 288;
    return [page([cover(W, H, 9, .42), logo(26, 24, 110), t(26, 92, 250, 'Your IT shouldn’t feel like a', 'display', 17, C.indigo, { lh: 1.05 }), t(26, 118, 250, 'ticket number.', 'display', 26, C.indigo, { bold: true }), t(26, 166, 200, 'PeopleFirst takes care of your team, no matter the nature of the issue.', 'body', 12, C.black), t(26, 238, 220, K.phone, 'display', 16, C.navy, { bold: true })]),
      page([t(24, 24, 180, 'Let’s talk', 'heading', 28, C.navy), t(24, 58, 176, '[A short note to the reader.]', 'body', 12, C.black), logo(24, 230, 88), rect(216, 24, 1, 240, C.silver), t(240, 140, 170, '[Name]\n[Street]\n[City, State ZIP]', 'body', 12.5, C.black, { lh: 1.4 }), rect(362, 24, 46, 54, null, { stroke: C.silver, sw: 1 }), t(364, 40, 42, 'Place stamp here', 'body', 8, C.gray, { align: 'center' })])];
  });
  add('bizcard', 'bizcard', 'Business card', function () {
    var W = 252, H = 144;
    return [page([g('bands-cover', 176, -9, 85, 162), t(18, 20, 170, '[Your name]', 'display', 15, C.indigo, { bold: true }), t(18, 40, 170, '[Your title]', 'body', 9.5, C.gray), t(18, 66, 170, K.phone + '\n[you]@codebluetechnology.com\n' + K.web, 'body', 8.5, C.navy, { lh: 1.3 }), t(18, 112, 170, K.street + '\n' + K.city, 'body', 7.5, C.gray)]),
      page([logo(51, 38, 150, true), t(26, 92, 200, K.tagline, 'body', 9.5, C.white, { align: 'center' })], C.navy)];
  });
  add('poster', 'poster', 'Poster', function () {
    var W = 1296, H = 1728;
    return [page([cover(W, H, 9), logo(96, 96, 340), t(96, 420, 800, '[Big', 'display', 150, C.indigo, { bold: true }), t(96, 580, 800, 'headline]', 'display', 136, C.indigo), t(96, 800, 640, '[One sentence people can read from across the room.]', 'body', 48, C.navy),
      v('qr', 96, 1130, 260, 260, { text: 'https://codebluetechnology.com', fill: C.navy }), t(96, 1450, 640, K.phone, 'display', 58, C.indigo, { bold: true }), t(96, 1530, 640, K.web, 'body', 40, C.navy)])];
  });
  add('yard', 'yard', 'Yard sign', function () {
    var W = 1728, H = 1296;
    return [page([footer(W, H, 9, 250), logo(434, 100, 860), t(90, 520, 1548, K.tagline, 'display', 78, C.indigo, { align: 'center' }), t(90, 690, 1548, K.phone, 'display', 190, C.indigo, { bold: true, align: 'center' }), t(90, 920, 1548, K.web, 'body', 80, C.navy, { align: 'center' })])];
  });

  // ---- social and ads --------------------------------------------------------------------
  add('sq-service', 'square', 'Service post', function () {
    return [page([cover(1080, 1080, 0, .4), logo(72, 72, 280), t(72, 300, 640, 'Endpoint', 'display', 96, C.indigo, { bold: true }), t(72, 404, 640, 'Protection', 'display', 88, C.indigo), t(72, 550, 520, 'Next-gen antivirus and ransomware protection on every computer.', 'body', 40, C.navy), icon('shield', 72, 760, 130, C.green), t(72, 946, 560, K.phone, 'display', 44, C.indigo, { bold: true })])];
  });
  add('sq-quote', 'square', 'Customer quote post', function () {
    return [page([g('bands-corner', 850, 0, 230, 470), t(80, 40, 200, '“', 'display', 260, C.green, { bold: true }), t(80, 290, 800, '[Paste the customer’s exact words here, with their permission.]', 'display', 54, C.white, { lh: 1.15 }), rect(80, 760, 120, 8, C.green), t(80, 796, 700, '**[Customer name]**\n[Company]', 'body', 36, C.white), logo(720, 920, 280, true)], C.navy)];
  });
  add('po-people', 'portrait', 'PeopleFirst post', function () {
    return [page([g('bands-footer', 0, 1170, 1080, 180), logo(72, 72, 320), t(72, 270, 640, 'You’re not a', 'display', 68, C.indigo), t(72, 350, 640, 'ticket number.', 'display', 72, C.indigo, { bold: true }), t(72, 490, 520, 'That’s why we put PeopleFirst.', 'body', 42, C.navy), icon('headset', 72, 660, 70), t(170, 670, 440, 'Tailored support', 'body', 38, C.black), icon('shield', 72, 770, 70), t(170, 780, 440, 'Managed security', 'body', 38, C.black), icon('people', 72, 880, 70), t(170, 890, 440, 'Dedicated account manager', 'body', 38, C.black), t(72, 1040, 560, K.phone, 'display', 48, C.indigo, { bold: true }), img('/assets/peoplefirst-illustration.png', 640, 230, 400, 940)])];
  });
  add('story', 'story', 'Story', function () {
    return [page([cover(1080, 1920, 0, .5), logo(80, 260, 380), t(80, 560, 640, '[Big', 'display', 130, C.indigo, { bold: true }), t(80, 700, 640, 'headline]', 'display', 116, C.indigo), t(80, 900, 540, '[One short sentence.]', 'body', 48, C.navy), t(80, 1540, 640, K.web, 'body', 42, C.navy, { bold: true })])];
  });
  add('li-post', 'linkedin', 'Link post', function () {
    return [page([cover(1200, 627, 0, .4), logo(64, 56, 240), t(64, 210, 640, 'Is your data', 'display', 62, C.indigo), t(64, 282, 640, 'backed up?', 'display', 66, C.indigo, { bold: true }), t(64, 400, 560, 'Automated daily backup of\nMicrosoft 365 mailboxes.', 'body', 32, C.navy), t(64, 530, 560, K.web, 'body', 28, C.gray)])];
  });
  add('webad', 'webad', 'Chamber web ad', function () {
    return [page([cover(1200, 400, 0, .36), logo(56, 44, 220), t(56, 164, 700, K.tagline, 'display', 38, C.indigo, { bold: true }), t(56, 290, 700, K.phone + '   |   ' + K.web, 'body', 28, C.navy)])];
  });

  window.STUDIO_TEMPLATES = { list: LIST, blank: function (f) { return { format: f.id || 'custom', w: f.w, h: f.h, unit: f.unit, bleed: f.bleed || 0, pages: [{ bg: C.white, els: [] }] }; }, t: t };
})();
