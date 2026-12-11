/*
 * assets/codeblue-shell.js -- the shared SolutionsHub app shell (added
 * 2026-12-04, per Michael: one design language and one navigation across
 * every app in the portal).
 *
 * Injects a left sidebar (desktop) / slim top bar + slide-in menu (phone,
 * tablet) listing every app, highlights the one you're in, and shows the
 * signed-in user with a Sign out link. Styling lives in
 * assets/codeblue-theme.css. Each internal app page loads both:
 *
 *   <link rel="stylesheet" href="/assets/codeblue-theme.css?v=1">
 *   <script src="/assets/codeblue-shell.js?v=1" defer></script>
 *
 * Public / customer-facing pages (logins, rate-sheet signup and receipts,
 * greeting recording, walk-in kiosk) and the Outlook add-in load only the
 * theme, never this file.
 *
 * Opt out on a page with <body data-cb-shell="off">. The sidebar never
 * renders inside an iframe or in print.
 *
 * Permission-gated links (the Finance apps) only appear when /auth/me.php
 * says the signed-in user can open them -- the same flags the Finance
 * landing page already uses. The apps still enforce access themselves;
 * hiding a link is a convenience, not security.
 */
(function () {
  'use strict';
  if (window.__cbShell) return;
  window.__cbShell = true;
  try { if (window.self !== window.top) return; } catch (e) { return; }

  var ICONS = {
    home: '<path d="M3 11.5 12 4l9 7.5"></path><path d="M5 10v10h14V10"></path>',
    grid: '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"></rect><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"></rect><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"></rect><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"></rect>',
    people: '<circle cx="9" cy="8" r="3.4"></circle><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"></path><path d="M16 4.6a3.4 3.4 0 0 1 0 6.8"></path><path d="M21 20c0-2.6-1.6-4.8-4-5.6"></path>',
    target: '<circle cx="12" cy="12" r="8"></circle><circle cx="12" cy="12" r="3"></circle>',
    chart: '<path d="M4 18l5-6 4 3 7-9"></path><path d="M15 6h5v5"></path>',
    board: '<rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M3 9h18"></path><path d="M8 13h3M8 16h6"></path>',
    megaphone: '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"></path><path d="M15 9a4 4 0 0 1 0 6"></path>',
    sheet: '<path d="M4 4h16v4H4z"></path><path d="M4 12h7v8H4z"></path><path d="M15 12h5v8h-5z"></path>',
    phone: '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"></path>',
    search: '<circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path><path d="M8 11h6M11 8v6"></path>',
    dollar: '<line x1="12" y1="3" x2="12" y2="21"></line><path d="M16.5 7.5c0-1.7-2-3-4.5-3s-4.5 1.3-4.5 3 2 2.7 4.5 3 4.5 1.3 4.5 3-2 3-4.5 3-4.5-1.3-4.5-3"></path>',
    invoice: '<rect x="3" y="6" width="18" height="12" rx="2"></rect><circle cx="12" cy="12" r="2.5"></circle>',
    cart: '<circle cx="9" cy="20" r="1.4"></circle><circle cx="18" cy="20" r="1.4"></circle><path d="M2 3h2.5l2.6 12.6a2 2 0 0 0 2 1.6h8.2a2 2 0 0 0 2-1.6L21 7H6"></path>',
    proposal: '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><path d="M14 3v6h6"></path><path d="M12 12.5l.9 2.1 2.1.9-2.1.9-.9 2.1-.9-2.1-2.1-.9 2.1-.9z"></path>',
    help: '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v16H6.5A2.5 2.5 0 0 0 4 21.5z"></path><path d="M4 21.5V5.5"></path><path d="M9 8h7"></path>',
    chevron: '<path d="M15 6l-6 6 6 6"></path>',
    menu: '<path d="M4 7h16M4 12h16M4 17h16"></path>'
  };

  // One flat list, grouped. `match` decides the highlighted entry for the
  // current URL; the first match wins, so more specific entries come first.
  var GROUPS = [
    { label: 'Workspace', items: [
      { id: 'home', label: 'Home', href: '/index.html', icon: 'home' },
      { id: 'solutions', label: 'Solutions Creator', href: '/index.html?view=solutions', icon: 'grid' },
      { id: 'proposals', label: 'Proposal Creator', href: '/proposals/', icon: 'proposal' },
      { id: 'relationships', label: 'Relationships', href: '/relationships/', icon: 'people' },
      { id: 'prospecting', label: 'Prospecting', href: '/relationships/index.html?view=prospecting&section=sales', icon: 'target' },
      { id: 'crosssell', label: 'Cross-Sell Report', href: '/relationships/index.html?view=report&section=sales', icon: 'chart' },
      { id: 'projects', label: 'Projects', href: '/relationships/index.html?view=projects&section=projects', icon: 'board' },
      { id: 'marketing', label: 'Marketing', href: '/marketing/', icon: 'megaphone' }
    ] },
    { label: 'Customers', items: [
      { id: 'ratesheet', label: 'Customer Rate Sheet', href: '/ratesheet/', icon: 'sheet' },
      { id: 'callexp', label: 'Call Experience', href: '/call-experience-designer/', icon: 'phone' },
      { id: 'register', label: 'Register', href: '/register/', icon: 'cart' }
    ] },
    { label: 'Finance', items: [
      { id: 'clientfinance', label: 'Client Finance', href: '/client-finance/', icon: 'search', needs: 'can_view_client_finance' },
      { id: 'commissions', label: 'Commissions', href: '/commissions/', icon: 'dollar', needs: 'can_view_commissions' },
      { id: 'collections', label: 'Collections', href: '/collections/', icon: 'invoice', needs: 'can_view_collections' }
    ] }
  ];
  var HELP = { id: 'help', label: 'Help Center', href: '/help/', icon: 'help' };

  function activeId() {
    var p = location.pathname.toLowerCase();
    var q = new URLSearchParams(location.search);
    var view = (q.get('view') || '').toLowerCase();
    if (p.indexOf('/relationships/') === 0) {
      if (view === 'prospecting') return 'prospecting';
      if (view === 'report') return 'crosssell';
      if (view === 'projects') return 'projects';
      return 'relationships';
    }
    var map = [
      ['/marketing/', 'marketing'], ['/proposals/', 'proposals'], ['/ratesheet/', 'ratesheet'], ['/call-experience', 'callexp'],
      ['/register/', 'register'], ['/retail/', 'register'], ['/client-finance/', 'clientfinance'],
      ['/commissions/', 'commissions'], ['/collections/', 'collections'], ['/help/', 'help'],
      ['/projects/', 'projects'], ['/sales/', 'crosssell']
    ];
    for (var i = 0; i < map.length; i++) if (p.indexOf(map[i][0]) === 0) return map[i][1];
    if (p === '/' || p === '/index.html') return view === 'solutions' ? 'solutions' : 'home';
    return '';
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function svg(name) { return '<svg viewBox="0 0 24 24" aria-hidden="true">' + (ICONS[name] || '') + '</svg>'; }
  function link(it, current) {
    return '<a class="cb-shell-link' + (it.id === current ? ' active' : '') + '" href="' + it.href + '"' +
      (it.needs ? ' data-needs="' + it.needs + '" hidden' : '') +
      (it.id === current ? ' aria-current="page"' : '') + ' title="' + esc(it.label) + '">' +
      svg(it.icon) + '<span class="cb-shell-label">' + esc(it.label) + '</span></a>';
  }
  function brand() {
    return '<a class="cb-shell-brand" href="/index.html"><span class="cb-shell-logo" aria-hidden="true"><span></span></span>' +
      '<span class="cb-shell-name">CodeBlue<small>Solutions Hub</small></span></a>';
  }

  function build() {
    if (!document.body || document.body.getAttribute('data-cb-shell') === 'off') return;
    if (document.getElementById('cb-shell')) return;
    var current = activeId();
    var html = brand();
    GROUPS.forEach(function (g) {
      html += '<div class="cb-shell-group" data-group>' + esc(g.label) + '</div>';
      g.items.forEach(function (it) { html += link(it, current); });
    });
    html += '<div class="cb-shell-spacer"></div>' + link(HELP, current) +
      '<div class="cb-shell-user"><span class="cb-shell-avatar" aria-hidden="true">•</span>' +
      '<span class="cb-shell-who"><b>Signed in</b><a href="/logout.php">Sign out</a></span>' +
      '<button type="button" class="cb-shell-collapse" aria-label="Collapse menu" title="Collapse menu">' + svg('chevron') + '</button></div>';

    var aside = document.createElement('nav');
    aside.id = 'cb-shell';
    aside.setAttribute('aria-label', 'Solutions Hub apps');
    aside.innerHTML = html;

    var bar = document.createElement('div');
    bar.id = 'cb-shell-bar';
    bar.innerHTML = '<button type="button" aria-label="Open menu" aria-expanded="false">' + svg('menu') + '</button>' + brand();
    var scrim = document.createElement('div');
    scrim.id = 'cb-shell-scrim';

    document.body.insertBefore(scrim, document.body.firstChild);
    document.body.insertBefore(aside, document.body.firstChild);
    document.body.insertBefore(bar, document.body.firstChild);
    document.body.classList.add('cb-has-shell');
    try { if (localStorage.getItem('cb-shell-collapsed') === '1') document.body.classList.add('cb-shell-collapsed'); } catch (e) {}

    var menuBtn = bar.querySelector('button');
    function setOpen(open) {
      document.body.classList.toggle('cb-shell-open', open);
      menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    menuBtn.addEventListener('click', function () { setOpen(!document.body.classList.contains('cb-shell-open')); });
    scrim.addEventListener('click', function () { setOpen(false); });
    aside.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
    aside.querySelector('.cb-shell-collapse').addEventListener('click', function () {
      var on = !document.body.classList.contains('cb-shell-collapsed');
      document.body.classList.toggle('cb-shell-collapsed', on);
      this.setAttribute('aria-label', on ? 'Expand menu' : 'Collapse menu');
      try { localStorage.setItem('cb-shell-collapsed', on ? '1' : '0'); } catch (e) {}
      try { window.dispatchEvent(new Event('resize')); } catch (e) {}
    });

    fetch('/auth/me.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      var u = r && r.user;
      if (!u) return;
      var name = u.name || u.email || 'Signed in';
      var initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
      aside.querySelector('.cb-shell-avatar').textContent = initials || '•';
      aside.querySelector('.cb-shell-who b').textContent = name;
      aside.querySelectorAll('[data-needs]').forEach(function (a) {
        if (u[a.getAttribute('data-needs')]) a.hidden = false;
      });
      // Hide a group heading whose links are all hidden.
      aside.querySelectorAll('[data-group]').forEach(function (h) {
        var n = h.nextElementSibling, any = false;
        while (n && n.classList.contains('cb-shell-link')) { if (!n.hidden) any = true; n = n.nextElementSibling; }
        h.hidden = !any;
      });
    }).catch(function () {});
    aside.querySelectorAll('[data-group]').forEach(function (h) {
      var n = h.nextElementSibling, any = false;
      while (n && n.classList.contains('cb-shell-link')) { if (!n.hidden) any = true; n = n.nextElementSibling; }
      h.hidden = !any;
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
  else build();
})();
