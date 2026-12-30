/* proposals/app.js -- Proposal Creator (added 2026-12-11), per Michael:
   reps feed in what they have (Sell exports, spreadsheets, PDFs, Word docs,
   pasted notes, web links), say how they want the proposal to look, pick
   Custom Solution or PeopleFirst Solution, and Clyde writes a branded
   proposal with value statements, product pictures and a program
   explanation. The rep can edit any text right on the page, ask Clyde for
   changes, step back to an earlier version, and export to PDF, Word or HTML.

   Vanilla JS, no build step (same as every other SolutionsHub app). Unlike
   marketing/app.js this page does NOT re-render everything on each change:
   the left panel and the document preview are rendered separately so typing
   in a field or editing the document never loses the cursor. */
(function () {
  'use strict';

  var root = document.getElementById('app-root');
  var DOC = window.ProposalDoc;
  var BRAND = window.CB_PROPOSAL_BRAND;

  var state = {
    user: null,
    view: 'list',
    list: { items: [], q: '', mine: false, loading: false, error: null },
    p: null,            // full proposal (proposal row + prefs + content)
    sources: [],
    images: [],
    revisions: [],
    version: 0,
    pending: null,      // unsaved patch
    saving: false,
    saveState: 'saved', // saved | saving | unsaved | error
    conflict: false,
    error: null,
    uploads: [],        // { name, status, error }
    linkBusy: false,
    pollTimer: null,
    tickTimer: null,
    refineText: '',
    pasteOpen: false
  };

  // ------------------------------------------------------------------ helpers
  function esc(s) { return DOC.esc(s); }
  function $(sel, el) { return (el || document).querySelector(sel); }
  function $all(sel, el) { return Array.prototype.slice.call((el || document).querySelectorAll(sel)); }

  function api(url, opts) {
    opts = opts || {};
    opts.credentials = 'same-origin';
    if (opts.json !== undefined) {
      opts.method = opts.method || 'POST';
      opts.headers = { 'Content-Type': 'application/json' };
      opts.body = JSON.stringify(opts.json);
      delete opts.json;
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (data) {
        if (r.status === 401) { window.location.href = 'login.html'; }
        return { status: r.status, data: data || { ok: false, error: 'The server returned an unexpected response (HTTP ' + r.status + ').' } };
      });
    }, function () { return { status: 0, data: { ok: false, error: 'Network error. Check your connection and try again.' } }; });
  }

  function debounce(fn, ms) {
    var t = null;
    var d = function () { var a = arguments; clearTimeout(t); t = setTimeout(function () { fn.apply(null, a); }, ms); };
    d.flush = function () { clearTimeout(t); fn(); };
    return d;
  }

  function fmtWhen(iso) {
    if (!iso) return '';
    var d = new Date(iso);
    if (isNaN(d.getTime())) return iso;
    var now = new Date();
    var sameDay = d.toDateString() === now.toDateString();
    return sameDay ? d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })
      : d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric' });
  }

  function fmtBytes(n) {
    n = Number(n) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(0) + ' KB';
    return (n / 1048576).toFixed(1) + ' MB';
  }

  function getPath(obj, path) {
    var parts = path.split('.');
    for (var i = 0; i < parts.length; i++) { if (obj == null) return undefined; obj = obj[parts[i]]; }
    return obj;
  }
  function setPath(obj, path, val) {
    var parts = path.split('.');
    for (var i = 0; i < parts.length - 1; i++) {
      var k = parts[i];
      if (obj[k] == null) obj[k] = /^\d+$/.test(parts[i + 1]) ? [] : {};
      obj = obj[k];
    }
    obj[parts[parts.length - 1]] = val;
  }

  function icon(name) {
    var P = {
      file: '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>',
      link: '<path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
      note: '<path d="M4 4h16v12l-4 4H4z"/><path d="M8 9h8M8 13h5"/>',
      x: '<path d="M6 6l12 12M18 6L6 18"/>',
      upload: '<path d="M12 16V4"/><path d="M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
      spark: '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
      back: '<path d="M15 6l-6 6 6 6"/>',
      copy: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>',
      trash: '<path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/>',
      send: '<path d="M4 12l16-8-6 16-2-6z"/>',
      image: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 17l-5-5-9 8"/>'
    };
    return '<svg class="pc-i" viewBox="0 0 24 24" aria-hidden="true">' + (P[name] || '') + '</svg>';
  }

  function toast(msg, kind) {
    var t = document.createElement('div');
    t.className = 'pc-toast' + (kind ? ' pc-toast--' + kind : '');
    t.setAttribute('role', 'status');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.classList.add('show'); }, 10);
    setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 300); }, 3800);
  }

  // ------------------------------------------------------------------ boot / routing
  function boot() {
    api('api/auth.php?action=me').then(function (r) {
      if (!r.data.ok) { root.innerHTML = '<div class="pc-empty pc-empty--error">' + esc(r.data.error || 'Could not load.') + '</div>'; return; }
      state.user = r.data.user;
      route();
    });
    window.addEventListener('popstate', route);
    window.addEventListener('beforeunload', function (e) {
      if (state.pending || state.saving) { flushSave(); e.preventDefault(); e.returnValue = ''; }
    });
  }

  function route() {
    var id = parseInt(new URLSearchParams(location.search).get('id') || '0', 10);
    stopPolling();
    if (id > 0) openProposal(id); else showList();
  }

  function go(id) {
    flushSave();
    history.pushState(null, '', id ? '?id=' + id : location.pathname);
    route();
  }

  // ------------------------------------------------------------------ list view
  function showList() {
    state.view = 'list';
    state.p = null;
    document.title = 'Proposal Creator — CodeBlue Technology';
    renderListShell();
    loadList();
  }

  function renderListShell() {
    root.innerHTML =
      '<div class="pc-page">' +
      '<div class="pc-hero">' +
        '<div><h1>Proposal Creator</h1><p>Turn a ConnectWise Sell quote and whatever context you have into a branded customer proposal, with value statements, product pictures and a program explanation. Clyde writes it; you polish it and export to PDF, Word or HTML.</p></div>' +
        '<button type="button" class="pc-btn pc-btn--primary pc-btn--lg" data-act="new">' + icon('spark') + 'New proposal</button>' +
      '</div>' +
      '<div class="pc-list-tools">' +
        '<input type="search" class="pc-input" id="pc-list-q" placeholder="Search by title, customer, quote # or rep" value="' + esc(state.list.q) + '" aria-label="Search proposals">' +
        '<div class="pc-seg" role="group" aria-label="Whose proposals">' +
          '<button type="button" data-mine="0" class="' + (!state.list.mine ? 'on' : '') + '">Everyone’s</button>' +
          '<button type="button" data-mine="1" class="' + (state.list.mine ? 'on' : '') + '">Mine</button>' +
        '</div>' +
      '</div>' +
      '<div id="pc-list"></div>' +
      '</div>';
    $('#pc-list-q').addEventListener('input', debounce(function (e) { state.list.q = e.target.value; loadList(); }, 250));
    $all('[data-mine]').forEach(function (b) {
      b.addEventListener('click', function () { state.list.mine = b.getAttribute('data-mine') === '1'; renderListShell(); loadList(); });
    });
    $('[data-act="new"]').addEventListener('click', openNewModal);
  }

  function loadList() {
    state.list.loading = true;
    renderListBody();
    var url = 'api/proposals.php?action=list&q=' + encodeURIComponent(state.list.q) + (state.list.mine ? '&mine=1' : '');
    api(url).then(function (r) {
      state.list.loading = false;
      state.list.error = r.data.ok ? null : r.data.error;
      state.list.items = r.data.ok ? r.data.proposals : [];
      renderListBody();
    });
  }

  var STATUS_LABEL = { draft: 'Draft', generating: 'Writing…', ready: 'Ready', error: 'Needs attention' };

  function renderListBody() {
    var el = $('#pc-list');
    if (!el) return;
    if (state.list.loading && !state.list.items.length) { el.innerHTML = '<div class="pc-empty">Loading…</div>'; return; }
    if (state.list.error) { el.innerHTML = '<div class="pc-banner pc-banner--error">' + esc(state.list.error) + '</div>'; return; }
    if (!state.list.items.length) {
      el.innerHTML = '<div class="pc-empty-card"><img src="/assets/clyde/clyde-solutions-creator.png" alt="" onerror="this.remove()"><h2>' +
        (state.list.q ? 'No proposals match that search.' : 'No proposals yet') + '</h2><p>' +
        (state.list.q ? 'Try a customer name or quote number.' : 'Start one from a Sell quote export, a spreadsheet, a spec sheet or just your notes.') + '</p></div>';
      return;
    }
    var h = '<table class="pc-table"><thead><tr><th>Proposal</th><th>Type</th><th>Status</th><th>Updated</th><th>Rep</th><th></th></tr></thead><tbody>';
    state.list.items.forEach(function (p) {
      h += '<tr data-open="' + p.id + '" tabindex="0">' +
        '<td><div class="pc-row-title">' + esc(p.title || 'Untitled proposal') + '</div><div class="pc-row-sub">' + esc(p.customer_name || 'No customer yet') + (p.sell_quote_number ? ' · Quote #' + esc(p.sell_quote_number) : '') + '</div></td>' +
        '<td><span class="pc-type pc-type--' + p.type + '">' + esc(p.type_label) + '</span></td>' +
        '<td><span class="pc-status pc-status--' + p.status + '">' + esc(STATUS_LABEL[p.status] || p.status) + '</span></td>' +
        '<td class="pc-nowrap">' + esc(fmtWhen(p.updated_at)) + '</td>' +
        '<td class="pc-nowrap">' + esc(p.created_by_name) + '</td>' +
        '<td class="pc-row-actions"><button type="button" class="pc-icon-btn" data-dup="' + p.id + '" title="Duplicate">' + icon('copy') + '</button>' +
        '<button type="button" class="pc-icon-btn pc-icon-btn--danger" data-del="' + p.id + '" title="Delete">' + icon('trash') + '</button></td>' +
        '</tr>';
    });
    el.innerHTML = h + '</tbody></table>';
    $all('[data-open]', el).forEach(function (tr) {
      var open = function (e) { if (e.target.closest('button')) return; go(parseInt(tr.getAttribute('data-open'), 10)); };
      tr.addEventListener('click', open);
      tr.addEventListener('keydown', function (e) { if (e.key === 'Enter') open(e); });
    });
    $all('[data-dup]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        api('api/proposals.php?action=duplicate', { json: { id: parseInt(b.getAttribute('data-dup'), 10) } }).then(function (r) {
          if (!r.data.ok) { toast(r.data.error, 'error'); return; }
          go(r.data.proposal.id);
        });
      });
    });
    $all('[data-del]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        if (!confirm('Delete this proposal? This can’t be undone from here.')) return;
        api('api/proposals.php?action=delete', { json: { id: parseInt(b.getAttribute('data-del'), 10) } }).then(function (r) {
          if (!r.data.ok) { toast(r.data.error, 'error'); return; }
          loadList();
        });
      });
    });
  }

  function openNewModal() {
    var m = modal(
      '<h3>New proposal</h3>' +
      '<p class="pc-muted">Pick the kind of proposal. You can switch later.</p>' +
      '<div class="pc-type-cards">' + typeCard('custom', true) + typeCard('peoplefirst', false) + '</div>' +
      '<label class="pc-field"><span>Customer</span><input class="pc-input" id="pc-new-customer" placeholder="Company name (optional)"></label>' +
      '<div class="pc-modal-actions"><button type="button" class="pc-btn" data-close>Cancel</button><button type="button" class="pc-btn pc-btn--primary" id="pc-new-go">Start</button></div>'
    );
    var chosen = 'custom';
    $all('.pc-type-card', m).forEach(function (c) {
      c.addEventListener('click', function () {
        chosen = c.getAttribute('data-type');
        $all('.pc-type-card', m).forEach(function (x) { x.classList.toggle('on', x === c); x.setAttribute('aria-pressed', x === c ? 'true' : 'false'); });
      });
    });
    $('#pc-new-customer', m).focus();
    var go2 = function () {
      var btn = $('#pc-new-go', m);
      btn.disabled = true;
      api('api/proposals.php?action=create', { json: { type: chosen, customer_name: $('#pc-new-customer', m).value } }).then(function (r) {
        if (!r.data.ok) { btn.disabled = false; toast(r.data.error, 'error'); return; }
        closeModal(m);
        go(r.data.proposal.id);
      });
    };
    $('#pc-new-go', m).addEventListener('click', go2);
    $('#pc-new-customer', m).addEventListener('keydown', function (e) { if (e.key === 'Enter') go2(); });
  }

  function typeCard(type, on) {
    var t = BRAND.forType(type);
    var desc = type === 'peoplefirst'
      ? 'A PeopleFirst managed IT membership. Explains the program, what each member gets, and the monthly investment.'
      : 'A solution built for this customer’s project: hardware, software, services. Value statement for every product.';
    return '<button type="button" class="pc-type-card pc-type-card--' + type + (on ? ' on' : '') + '" data-type="' + type + '" aria-pressed="' + (on ? 'true' : 'false') + '" style="--tc:' + t.colors.primary + ';--tc-deep:' + t.colors.primaryDeep + '">' +
      '<span class="pc-type-swatch"></span><b>' + esc(t.label) + '</b><span>' + esc(desc) + '</span></button>';
  }

  // ------------------------------------------------------------------ modal
  function modal(inner) {
    var back = document.createElement('div');
    back.className = 'pc-modal-back';
    back.innerHTML = '<div class="pc-modal" role="dialog" aria-modal="true">' + inner + '</div>';
    document.body.appendChild(back);
    back.addEventListener('click', function (e) { if (e.target === back || e.target.closest('[data-close]')) closeModal(back); });
    back.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(back); });
    return back;
  }
  function closeModal(m) { if (m && m.parentNode) m.parentNode.removeChild(m); }

  // ------------------------------------------------------------------ workspace
  function openProposal(id) {
    state.view = 'edit';
    root.innerHTML = '<div class="pc-empty">Loading proposal…</div>';
    api('api/proposals.php?action=get&id=' + id).then(function (r) {
      if (!r.data.ok) { root.innerHTML = '<div class="pc-page"><div class="pc-banner pc-banner--error">' + esc(r.data.error) + '</div><button class="pc-btn" id="pc-back">Back to proposals</button></div>'; $('#pc-back').onclick = function () { go(0); }; return; }
      absorb(r.data, true);
      renderWorkspace();
      if (state.p.status === 'generating') startPolling();
    });
  }

  /** Takes a full payload from the server. `all` replaces local fields too. */
  function absorb(d, all) {
    if (all || !state.p) {
      state.p = d.proposal;
    } else {
      // keep the rep's local, possibly-unsaved fields; take server-owned ones
      ['status', 'job_error', 'job_started_at', 'generated_at', 'updated_at', 'updated_by_name', 'version'].forEach(function (k) { state.p[k] = d.proposal[k]; });
      if (!state.pending || !state.pending.content) { state.p.content = d.proposal.content; }
      if (d.proposal.title && !state.p.title) state.p.title = d.proposal.title;
    }
    state.version = d.proposal.version;
    if (d.sources) state.sources = d.sources;
    if (d.images) state.images = d.images;
    if (d.revisions) state.revisions = d.revisions;
    document.title = (state.p.title || 'New proposal') + ' — Proposal Creator';
  }

  function renderWorkspace() {
    var p = state.p;
    root.innerHTML =
      '<div class="pc-work">' +
        '<aside class="pc-panel" id="pc-panel"></aside>' +
        '<main class="pc-stage">' +
          '<div class="pc-stage-bar" id="pc-bar"></div>' +
          '<div id="pc-notices"></div>' +
          '<div class="pc-sheet-wrap" id="pc-sheet"></div>' +
        '</main>' +
      '</div>';
    renderPanel();
    renderBar();
    renderNotices();
    renderPreview();
    bindPreview();
    void p;
  }

  // ---------- left panel ----------
  function renderPanel() {
    var p = state.p;
    var pr = p.prefs;
    var el = $('#pc-panel');
    var h = '';
    h += '<button type="button" class="pc-back" id="pc-to-list">' + icon('back') + 'All proposals</button>';

    // 1. Basics
    h += '<section class="pc-card"><div class="pc-card-h"><span class="pc-step">1</span><h2>Proposal basics</h2></div>';
    h += '<div class="pc-seg pc-seg--type" role="group" aria-label="Proposal type">' +
      ['custom', 'peoplefirst'].map(function (t) {
        var b = BRAND.forType(t);
        return '<button type="button" data-type="' + t + '" class="' + (p.type === t ? 'on' : '') + '" style="--tc:' + b.colors.primary + '">' + esc(b.label) + '</button>';
      }).join('') + '</div>';
    h += field('customer_name', 'Customer', p.customer_name, 'Company name');
    h += '<div class="pc-2col">' + field('contact_name', 'Prepared for', p.contact_name, 'Contact name') + field('contact_title', 'Their title', p.contact_title, 'e.g. Office Manager') + '</div>';
    h += '<div class="pc-2col">' + field('sell_quote_number', 'Sell quote #', p.sell_quote_number, 'Optional') + field('title', 'Proposal title', p.title, 'Clyde suggests one') + '</div>';
    h += '</section>';

    // 2. Context
    h += '<section class="pc-card"><div class="pc-card-h"><span class="pc-step">2</span><h2>Context for Clyde</h2></div>';
    h += '<p class="pc-hint">Your Sell quote export is the most important source: Clyde copies part numbers, quantities and prices from it exactly. Add spec sheets, notes, emails and product links for value statements and pictures.</p>';
    h += '<label class="pc-drop" id="pc-drop"><input type="file" id="pc-file" multiple accept=".pdf,.docx,.xlsx,.xlsm,.pptx,.csv,.txt,.md,.png,.jpg,.jpeg,.gif,.webp" class="pc-visually-hidden">' +
      icon('upload') + '<b>Drop files here or browse</b><span>PDF, Word, Excel, PowerPoint, CSV, text, pictures · up to 25 MB each</span></label>';
    h += '<div id="pc-uploads"></div>';
    h += '<div class="pc-add-row"><input class="pc-input" id="pc-link" type="url" placeholder="Paste a product or vendor web link" aria-label="Web link"><button type="button" class="pc-btn" id="pc-link-add"' + (state.linkBusy ? ' disabled' : '') + '>' + (state.linkBusy ? 'Reading…' : 'Add link') + '</button></div>';
    h += '<div class="pc-paste' + (state.pasteOpen ? ' open' : '') + '">' +
      (state.pasteOpen
        ? '<input class="pc-input" id="pc-paste-label" placeholder="Label (e.g. Discovery call notes)"><textarea class="pc-input pc-textarea" id="pc-paste-text" rows="6" placeholder="Paste quote lines, email threads, meeting notes…"></textarea><div class="pc-add-row pc-add-row--end"><button type="button" class="pc-btn" id="pc-paste-cancel">Cancel</button><button type="button" class="pc-btn pc-btn--primary" id="pc-paste-add">Add text</button></div>'
        : '<button type="button" class="pc-link-btn" id="pc-paste-open">' + icon('note') + 'Paste text or notes instead</button>') +
      '</div>';
    h += '<div id="pc-sources"></div>';
    h += '<div id="pc-images"></div>';
    h += '</section>';

    // 3. Direction & style
    h += '<section class="pc-card"><div class="pc-card-h"><span class="pc-step">3</span><h2>Direction &amp; style</h2></div>';
    h += '<label class="pc-field"><span>Tell Clyde what you want</span><textarea class="pc-input pc-textarea" id="pc-prompt" rows="5" placeholder="Who is this for, what do they care about, what should stand out? e.g. “Owner is cost-conscious and worried about ransomware after a neighbor got hit. Lead with protection and predictable cost. Keep it short.”">' + esc(p.rep_prompt) + '</textarea></label>';
    h += '<div class="pc-chips" aria-label="Quick add">' + [
      'Lead with security and risk reduction.',
      'Keep it short for a busy owner.',
      'Explain why each product was chosen.',
      'Emphasize predictable monthly cost.',
      'Written for their IT contact: more technical detail.',
      'Compare against what they have today.'
    ].map(function (c) { return '<button type="button" class="pc-chip" data-chip="' + esc(c) + '">+ ' + esc(c.replace(/\.$/, '')) + '</button>'; }).join('') + '</div>';

    h += segPref('cover', 'Cover design', BRAND.common.covers, pr.cover);
    h += segPref('tone', 'Tone', [['executive', 'Executive'], ['consultative', 'Consultative'], ['technical', 'Technical']], pr.tone);
    h += segPref('length', 'Length', [['brief', 'Brief'], ['standard', 'Standard'], ['detailed', 'Detailed']], pr.length);
    h += '<label class="pc-field"><span>Pricing</span><select class="pc-input" data-pref="pricing">' +
      [['itemized', 'Itemized: every line with qty, unit and total'], ['subtotals', 'Group subtotals only'], ['totals', 'Totals only'], ['none', 'No pricing (proposal narrative only)']]
        .map(function (o) { return '<option value="' + o[0] + '"' + (pr.pricing === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></label>';
    h += '<div class="pc-toggles">' + toggle('show_part_numbers', 'Show part numbers', pr.show_part_numbers) + toggle('show_images', 'Show product pictures', pr.show_images) + '</div>';

    var secLabels = [['executive_summary', 'Executive summary'], ['situation', 'Current situation'], ['solution_overview', 'Solution overview'], ['outcomes', 'Business outcomes'],
      ['program', 'Program explanation'], ['products', 'Product detail'], ['investment', 'Investment'], ['timeline', 'Timeline'], ['why_codeblue', 'Why CodeBlue'],
      ['assumptions', 'Assumptions'], ['next_steps', 'Next steps'], ['acceptance', 'Acceptance / signature']];
    h += '<fieldset class="pc-sections"><legend>Sections</legend>' + secLabels.map(function (s) {
      return '<label class="pc-check"><input type="checkbox" data-section="' + s[0] + '"' + (pr.sections[s[0]] ? ' checked' : '') + '><span>' + s[1] + '</span></label>';
    }).join('') + '</fieldset>';

    h += '<div class="pc-3col">' +
      '<label class="pc-field"><span>Proposal date</span><input type="date" class="pc-input" data-pref="proposal_date" value="' + esc(pr.proposal_date) + '"></label>' +
      '<label class="pc-field"><span>Pricing valid (days)</span><input type="number" min="0" max="365" class="pc-input" data-pref="valid_days" value="' + esc(pr.valid_days) + '"></label>' +
      '<label class="pc-field"><span>Page size</span><select class="pc-input" data-pref="page_size"><option value="letter"' + (pr.page_size === 'letter' ? ' selected' : '') + '>Letter</option><option value="a4"' + (pr.page_size === 'a4' ? ' selected' : '') + '>A4</option></select></label>' +
      '</div>';
    h += '<label class="pc-field"><span>Default export</span><select class="pc-input" data-pref="export_format"><option value="pdf"' + (pr.export_format === 'pdf' ? ' selected' : '') + '>PDF</option><option value="docx"' + (pr.export_format === 'docx' ? ' selected' : '') + '>Word (.docx)</option><option value="html"' + (pr.export_format === 'html' ? ' selected' : '') + '>Web page (.html)</option></select></label>';
    h += '</section>';

    h += window.ProposalElements.card();

    h += '<div class="pc-generate">' +
      '<button type="button" class="pc-btn pc-btn--primary pc-btn--lg pc-btn--block" id="pc-generate">' + icon('spark') + (p.content ? 'Rewrite from scratch' : 'Write proposal') + '</button>' +
      '<p class="pc-hint">' + (p.content ? 'Starts over from your sources and direction. Your hand edits are replaced (you can step back with Versions).' : 'Takes about a minute. You can keep working while Clyde writes.') + '</p>' +
      '</div>';

    el.innerHTML = h;
    renderSources();
    renderImages();
    renderUploads();
    bindPanel();
  }

  function field(key, label, val, ph) {
    return '<label class="pc-field"><span>' + esc(label) + '</span><input class="pc-input" data-field="' + key + '" value="' + esc(val) + '" placeholder="' + esc(ph || '') + '"></label>';
  }
  function segPref(key, label, opts, val) {
    return '<div class="pc-field"><span>' + esc(label) + '</span><div class="pc-seg pc-seg--full" role="group" aria-label="' + esc(label) + '">' +
      opts.map(function (o) { return '<button type="button" data-seg="' + key + '" data-val="' + o[0] + '" class="' + (val === o[0] ? 'on' : '') + '">' + o[1] + '</button>'; }).join('') + '</div></div>';
  }
  function toggle(key, label, on) {
    return '<label class="pc-toggle"><input type="checkbox" data-pref-bool="' + key + '"' + (on ? ' checked' : '') + '><span class="pc-toggle-ui"></span><span>' + esc(label) + '</span></label>';
  }

  function bindPanel() {
    var el = $('#pc-panel');
    $('#pc-to-list', el).addEventListener('click', function () { go(0); });
    window.ProposalElements.bind(el);

    $all('[data-type]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        var t = b.getAttribute('data-type');
        if (t === state.p.type) return;
        state.p.type = t;
        $all('[data-type]', el).forEach(function (x) { x.classList.toggle('on', x === b); });
        queueSave({ type: t });
        renderPreview();
        if (state.p.content) toast('Look switched to ' + BRAND.forType(t).label + '. Use Rewrite from scratch if you also want Clyde to rewrite the wording for it.');
      });
    });
    $all('[data-field]', el).forEach(function (inp) {
      inp.addEventListener('input', function () {
        var k = inp.getAttribute('data-field');
        state.p[k] = inp.value;
        var patch = {}; patch[k] = inp.value;
        queueSave(patch);
        renderPreviewSoon();
      });
    });
    $('#pc-prompt', el).addEventListener('input', function (e) { state.p.rep_prompt = e.target.value; queueSave({ rep_prompt: e.target.value }); });
    $all('[data-chip]', el).forEach(function (c) {
      c.addEventListener('click', function () {
        var ta = $('#pc-prompt', el);
        var add = c.getAttribute('data-chip');
        ta.value = (ta.value.trim() ? ta.value.trim() + ' ' : '') + add;
        state.p.rep_prompt = ta.value;
        queueSave({ rep_prompt: ta.value });
        ta.focus();
      });
    });
    $all('[data-seg]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        var k = b.getAttribute('data-seg');
        state.p.prefs[k] = b.getAttribute('data-val');
        $all('[data-seg="' + k + '"]', el).forEach(function (x) { x.classList.toggle('on', x === b); });
        queueSave({ prefs: state.p.prefs });
        if (k === 'cover') renderPreview();
      });
    });
    $all('[data-pref]', el).forEach(function (inp) {
      var ev = inp.tagName === 'SELECT' || inp.type === 'date' ? 'change' : 'input';
      inp.addEventListener(ev, function () {
        var k = inp.getAttribute('data-pref');
        state.p.prefs[k] = k === 'valid_days' ? parseInt(inp.value || '0', 10) : inp.value;
        queueSave({ prefs: state.p.prefs });
        renderPreviewSoon();
        if (k === 'export_format') renderBar();
      });
    });
    $all('[data-pref-bool]', el).forEach(function (inp) {
      inp.addEventListener('change', function () {
        state.p.prefs[inp.getAttribute('data-pref-bool')] = inp.checked;
        queueSave({ prefs: state.p.prefs });
        renderPreview();
      });
    });
    $all('[data-section]', el).forEach(function (inp) {
      inp.addEventListener('change', function () {
        state.p.prefs.sections[inp.getAttribute('data-section')] = inp.checked;
        queueSave({ prefs: state.p.prefs });
        renderPreview();
        if (state.p.content) renderPanelKeepScroll(); // the 'Place after' list follows the sections
      });
    });

    // files
    var drop = $('#pc-drop', el);
    $('#pc-file', el).addEventListener('change', function (e) { uploadFiles(e.target.files); e.target.value = ''; });
    ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
    drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files.length) uploadFiles(e.dataTransfer.files); });

    // links
    var addLink = function () {
      var inp = $('#pc-link', el);
      var url = inp.value.trim();
      if (!url || state.linkBusy) return;
      state.linkBusy = true;
      var btn = $('#pc-link-add', el); btn.disabled = true; btn.textContent = 'Reading…';
      api('api/sources.php?action=link', { json: { proposal_id: state.p.id, url: url } }).then(function (r) {
        state.linkBusy = false;
        btn.disabled = false; btn.textContent = 'Add link';
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        inp.value = '';
        state.sources = r.data.sources; state.images = r.data.images;
        renderSources(); renderImages();
        toast('Link added' + (r.data.images_added ? ' with ' + r.data.images_added + ' picture' + (r.data.images_added === 1 ? '' : 's') : '') + '.');
        if (r.data.warning) toast(r.data.warning, 'warn');
      });
    };
    $('#pc-link-add', el).addEventListener('click', addLink);
    $('#pc-link', el).addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addLink(); } });

    // paste
    var po = $('#pc-paste-open', el);
    if (po) po.addEventListener('click', function () { state.pasteOpen = true; renderPanelKeepScroll(); setTimeout(function () { var t = $('#pc-paste-text'); if (t) t.focus(); }, 0); });
    var pc = $('#pc-paste-cancel', el);
    if (pc) pc.addEventListener('click', function () { state.pasteOpen = false; renderPanelKeepScroll(); });
    var pa = $('#pc-paste-add', el);
    if (pa) pa.addEventListener('click', function () {
      var text = $('#pc-paste-text').value;
      if (!text.trim()) { toast('Paste some text first.', 'warn'); return; }
      pa.disabled = true;
      api('api/sources.php?action=paste', { json: { proposal_id: state.p.id, label: $('#pc-paste-label').value, text: text } }).then(function (r) {
        pa.disabled = false;
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        state.sources = r.data.sources; state.images = r.data.images;
        state.pasteOpen = false;
        renderPanelKeepScroll();
      });
    });

    $('#pc-generate', el).addEventListener('click', function () {
      if (state.p.content && !confirm('Rewrite the whole proposal from your sources and direction? Hand edits will be replaced. (Versions keeps the current one.)')) return;
      startGeneration(null);
    });
  }

  function renderPanelKeepScroll() {
    var el = $('#pc-panel');
    var y = el ? el.scrollTop : 0;
    var wy = window.scrollY;
    renderPanel();
    el = $('#pc-panel');
    if (el) el.scrollTop = y;
    window.scrollTo(0, wy);
  }

  // ---------- sources & pictures ----------
  function renderSources() {
    var el = $('#pc-sources');
    if (!el) return;
    if (!state.sources.length) { el.innerHTML = ''; return; }
    var h = '<div class="pc-sub-h">Sources (' + state.sources.length + ')</div><ul class="pc-sources">';
    state.sources.forEach(function (s) {
      var kindIcon = s.kind === 'link' ? 'link' : (s.kind === 'paste' ? 'note' : 'file');
      var meta = s.kind === 'link' ? (s.url.replace(/^https?:\/\//, '').slice(0, 60)) : (s.kind === 'paste' ? 'Pasted text' : (s.ext || '').toUpperCase() + ' · ' + fmtBytes(s.size_bytes));
      var read = s.send_as_document ? 'Clyde reads the whole PDF' : (s.text_chars ? s.text_chars.toLocaleString() + ' characters read' : 'Pictures only');
      h += '<li class="pc-source">' +
        '<div class="pc-source-top"><span class="pc-source-icon pc-source-icon--' + (s.ext || s.kind) + '">' + icon(kindIcon) + '</span>' +
        '<div class="pc-source-main"><div class="pc-source-label" title="' + esc(s.label) + '">' + esc(s.label) + '</div><div class="pc-source-meta">' + esc(meta) + ' · ' + esc(read) + '</div></div>' +
        '<button type="button" class="pc-icon-btn pc-icon-btn--danger" data-src-del="' + s.id + '" title="Remove source">' + icon('x') + '</button></div>' +
        (s.preview ? '<div class="pc-source-preview">' + esc(s.preview) + (s.text_chars > 220 ? '…' : '') + '</div>' : '') +
        '<input class="pc-input pc-input--sm" data-src-note="' + s.id + '" value="' + esc(s.note) + '" placeholder="Note for Clyde, e.g. “this is the Sell quote, use these prices”">' +
        '</li>';
    });
    el.innerHTML = h + '</ul>';
    $all('[data-src-del]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        if (!confirm('Remove this source' + (state.images.some(function (i) { return i.source_id === parseInt(b.getAttribute('data-src-del'), 10); }) ? ' and the pictures that came from it' : '') + '?')) return;
        api('api/sources.php?action=delete', { json: { source_id: parseInt(b.getAttribute('data-src-del'), 10) } }).then(function (r) {
          if (!r.data.ok) { toast(r.data.error, 'error'); return; }
          state.sources = r.data.sources; state.images = r.data.images;
          renderSources(); renderImages(); renderPreview();
        });
      });
    });
    $all('[data-src-note]', el).forEach(function (inp) {
      inp.addEventListener('change', function () {
        api('api/sources.php?action=note', { json: { source_id: parseInt(inp.getAttribute('data-src-note'), 10), note: inp.value } }).then(function (r) {
          if (!r.data.ok) toast(r.data.error, 'error');
        });
      });
    });
  }

  /** Pictures for products; ones placed as marketing elements are managed on the page itself. */
  function productImages() { return state.images.filter(function (i) { return i.origin !== 'element'; }); }

  function renderImages() {
    var el = $('#pc-images');
    if (!el) return;
    var pics = productImages();
    if (!pics.length) {
      el.innerHTML = '<div class="pc-sub-h">Product pictures</div><p class="pc-hint">None yet. Upload pictures, or add product links and Word files: Clyde pulls pictures from them and matches each to its product.</p>';
      return;
    }
    var h = '<div class="pc-sub-h">Product pictures (' + pics.length + ')</div><div class="pc-thumbs">';
    pics.forEach(function (im) {
      h += '<figure class="pc-thumb"><img src="' + esc(im.url) + '" alt="' + esc(im.caption) + '" loading="lazy">' +
        '<figcaption><input class="pc-thumb-cap" data-img-cap="' + im.id + '" value="' + esc(im.caption) + '" placeholder="What is this?" title="Caption helps Clyde match it"></figcaption>' +
        '<button type="button" class="pc-thumb-del" data-img-del="' + im.id + '" title="Remove picture">' + icon('x') + '</button></figure>';
    });
    el.innerHTML = h + '</div>';
    $all('[data-img-del]', el).forEach(function (b) {
      b.addEventListener('click', function () {
        var id = parseInt(b.getAttribute('data-img-del'), 10);
        api('api/sources.php?action=image_delete', { json: { image_id: id } }).then(function (r) {
          if (!r.data.ok) { toast(r.data.error, 'error'); return; }
          state.images = r.data.images;
          // unlink from content
          var changed = false;
          ((state.p.content && state.p.content.product_groups) || []).forEach(function (g) { (g.items || []).forEach(function (it) { if (it.image_id === id) { it.image_id = null; changed = true; } }); });
          if (changed) queueSave({ content: state.p.content });
          renderImages(); renderPreview();
        });
      });
    });
    $all('[data-img-cap]', el).forEach(function (inp) {
      inp.addEventListener('change', function () {
        api('api/sources.php?action=image_caption', { json: { image_id: parseInt(inp.getAttribute('data-img-cap'), 10), caption: inp.value } });
      });
    });
  }

  function uploadFiles(fileList) {
    var files = Array.prototype.slice.call(fileList || []);
    if (!files.length) return;
    files.forEach(function (f) { state.uploads.push({ name: f.name, status: 'queued', file: f }); });
    renderUploads();
    pumpUploads();
  }

  var uploading = false;
  function pumpUploads() {
    if (uploading) return;
    var next = state.uploads.filter(function (u) { return u.status === 'queued'; })[0];
    if (!next) {
      setTimeout(function () { state.uploads = state.uploads.filter(function (u) { return u.status === 'error'; }); renderUploads(); }, 1500);
      return;
    }
    uploading = true;
    next.status = 'uploading';
    renderUploads();
    var fd = new FormData();
    fd.append('proposal_id', state.p.id);
    fd.append('file', next.file);
    api('api/sources.php?action=upload', { method: 'POST', body: fd }).then(function (r) {
      uploading = false;
      if (r.data.ok) {
        next.status = 'done';
        state.sources = r.data.sources; state.images = r.data.images;
        renderSources(); renderImages();
      } else {
        next.status = 'error';
        next.error = r.data.error;
      }
      renderUploads();
      pumpUploads();
    });
  }

  function renderUploads() {
    var el = $('#pc-uploads');
    if (!el) return;
    if (!state.uploads.length) { el.innerHTML = ''; return; }
    el.innerHTML = '<ul class="pc-uploads">' + state.uploads.map(function (u, i) {
      var s = { queued: 'Waiting…', uploading: 'Reading…', done: 'Added', error: u.error || 'Failed' }[u.status];
      return '<li class="pc-upload pc-upload--' + u.status + '"><span>' + esc(u.name) + '</span><em>' + esc(s) + '</em>' +
        (u.status === 'error' ? '<button type="button" class="pc-icon-btn" data-up-x="' + i + '" title="Dismiss">' + icon('x') + '</button>' : '') + '</li>';
    }).join('') + '</ul>';
    $all('[data-up-x]', el).forEach(function (b) { b.addEventListener('click', function () { state.uploads.splice(parseInt(b.getAttribute('data-up-x'), 10), 1); renderUploads(); }); });
  }

  // ---------- top bar ----------
  function renderBar() {
    var el = $('#pc-bar');
    if (!el) return;
    var p = state.p;
    var fmt = p.prefs.export_format;
    var labels = { pdf: 'PDF', docx: 'Word', html: 'Web page' };
    var others = ['pdf', 'docx', 'html'].filter(function (f) { return f !== fmt; });
    var save = { saved: 'Saved', saving: 'Saving…', unsaved: 'Unsaved changes', error: 'Not saved' }[state.saveState];
    var h = '<div class="pc-bar-left">' + statusPill() + '<span class="pc-save pc-save--' + state.saveState + '">' + esc(save) + '</span></div>';
    h += '<div class="pc-bar-right">';
    if (state.revisions.length) {
      h += '<label class="pc-versions"><span class="pc-visually-hidden">Versions</span><select class="pc-input pc-input--sm" id="pc-versions"><option value="">Versions (' + state.revisions.length + ')</option>' +
        state.revisions.map(function (r, i) { return '<option value="' + r.id + '">' + esc(fmtWhen(r.created_at) + ' · ' + (i === 0 ? 'Latest: ' : '') + (r.instruction || '').slice(0, 60)) + '</option>'; }).join('') + '</select></label>';
    }
    var can = !!p.content && p.status !== 'generating';
    h += '<div class="pc-export"><button type="button" class="pc-btn pc-btn--primary" data-export="' + fmt + '"' + (can ? '' : ' disabled') + '>Export ' + labels[fmt] + '</button>' +
      others.map(function (f) { return '<button type="button" class="pc-btn" data-export="' + f + '"' + (can ? '' : ' disabled') + '>' + labels[f] + '</button>'; }).join('') + '</div>';
    h += '<button type="button" class="pc-icon-btn" id="pc-dup" title="Duplicate proposal">' + icon('copy') + '</button>';
    h += '<button type="button" class="pc-icon-btn pc-icon-btn--danger" id="pc-del" title="Delete proposal">' + icon('trash') + '</button>';
    h += '</div>';
    el.innerHTML = h;

    $all('[data-export]', el).forEach(function (b) { b.addEventListener('click', function () { doExport(b.getAttribute('data-export')); }); });
    var vs = $('#pc-versions', el);
    if (vs) vs.addEventListener('change', function () {
      var id = parseInt(vs.value, 10);
      if (!id) return;
      if (!confirm('Go back to this version? The current wording and hand edits will be replaced (the current version stays in the list if Clyde wrote it).')) { vs.value = ''; return; }
      flushSave();
      api('api/proposals.php?action=restore_revision', { json: { id: state.p.id, revision_id: id } }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        state.pending = null;
        absorb(r.data, false);
        state.p.content = r.data.proposal.content;
        renderPreview(); renderBar(); renderNotices();
        toast('Version restored.');
      });
    });
    $('#pc-dup', el).addEventListener('click', function () {
      flushSave();
      api('api/proposals.php?action=duplicate', { json: { id: state.p.id } }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        toast('Copy created.');
        go(r.data.proposal.id);
      });
    });
    $('#pc-del', el).addEventListener('click', function () {
      if (!confirm('Delete this proposal?')) return;
      api('api/proposals.php?action=delete', { json: { id: state.p.id } }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        state.pending = null;
        go(0);
      });
    });
  }

  function statusPill() {
    var p = state.p;
    if (p.status === 'generating') {
      var secs = p.job_started_at ? Math.max(0, Math.round((Date.now() - new Date(p.job_started_at).getTime()) / 1000)) : 0;
      return '<span class="pc-status pc-status--generating"><span class="pc-spin"></span>Clyde is writing… <b id="pc-elapsed">' + Math.floor(secs / 60) + ':' + ('0' + (secs % 60)).slice(-2) + '</b></span>';
    }
    return '<span class="pc-status pc-status--' + p.status + '">' + esc(STATUS_LABEL[p.status] || p.status) + '</span>';
  }

  function renderNotices() {
    var el = $('#pc-notices');
    if (!el) return;
    var p = state.p;
    var h = '';
    if (state.conflict) h += '<div class="pc-banner pc-banner--error">Someone else changed this proposal since you opened it, so your last change wasn’t saved. <button type="button" class="pc-btn pc-btn--sm" id="pc-reload">Reload</button></div>';
    if (p.job_error) h += '<div class="pc-banner pc-banner--error">' + esc(p.job_error) + '</div>';
    if (p.content) {
      h += '<div class="pc-refine"><span class="pc-refine-ico">' + icon('spark') + '</span>' +
        '<input class="pc-input" id="pc-refine" placeholder="Ask Clyde for a change: “shorten the summary”, “add a phase for training”, “more about ransomware”" value="' + esc(state.refineText) + '"' + (p.status === 'generating' ? ' disabled' : '') + '>' +
        '<button type="button" class="pc-btn pc-btn--primary" id="pc-refine-go"' + (p.status === 'generating' ? ' disabled' : '') + '>' + icon('send') + 'Revise</button></div>';
      var notes = (p.content.rep_notes || []);
      var calc = DOC.compute(p.content);
      if (notes.length || calc.missing) {
        h += '<details class="pc-notes" open><summary>Clyde’s notes for you <em>(not in the proposal)</em></summary><ul>' +
          (calc.missing ? '<li><b>' + calc.missing + ' item' + (calc.missing === 1 ? '' : 's') + ' without a price.</b> Click the price on the item to fill it in, or it shows as TBD.</li>' : '') +
          notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul></details>';
      }
      h += '<p class="pc-edit-tip">Click any text in the proposal to edit it. Prices and quantities are editable too.</p>';
    }
    el.innerHTML = h;
    var rl = $('#pc-reload', el);
    if (rl) rl.addEventListener('click', function () { state.conflict = false; state.pending = null; openProposal(state.p.id); });
    var ri = $('#pc-refine', el);
    if (ri) {
      ri.addEventListener('input', function () { state.refineText = ri.value; });
      ri.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doRefine(); } });
      $('#pc-refine-go', el).addEventListener('click', doRefine);
    }
  }

  function doRefine() {
    var t = (state.refineText || '').trim();
    if (!t) { toast('Type what you want Clyde to change.', 'warn'); return; }
    startGeneration(t);
  }

  // ---------- preview ----------
  function previewModel(editable) {
    var p = state.p;
    var imgMap = {};
    state.images.forEach(function (i) { imgMap[i.id] = i.url; });
    return {
      content: p.content ? JSON.parse(JSON.stringify(p.content)) : null,
      type: p.type, prefs: p.prefs, customer_name: p.customer_name, contact_name: p.contact_name, contact_title: p.contact_title,
      sell_quote_number: p.sell_quote_number, rep: { name: p.created_by_name || (state.user && state.user.name), email: p.created_by_email || (state.user && state.user.email) },
      imageUrl: function (id) { return imgMap[id] || null; }, editable: editable
    };
  }

  function renderPreview() {
    var el = $('#pc-sheet');
    if (!el) return;
    var p = state.p;
    if (!p.content) {
      el.innerHTML = '<div class="pc-start">' +
        (p.status === 'generating'
          ? '<div class="pc-writing"><div class="pc-writing-anim"><span></span><span></span><span></span></div><h2>Clyde is writing your proposal</h2><p>Reading ' + state.sources.length + ' source' + (state.sources.length === 1 ? '' : 's') + ' and ' + productImages().length + ' picture' + (productImages().length === 1 ? '' : 's') + '. This usually takes one to two minutes; you can leave this page and come back.</p></div>'
          : '<img src="/assets/clyde/clyde-solutions-creator.png" alt="" onerror="this.remove()"><h2>Your proposal appears here</h2><ol><li>Add your Sell quote export and any other context on the left.</li><li>Tell Clyde who it’s for and what matters.</li><li>Choose the look and sections, then <b>Write proposal</b>.</li></ol>' +
            '<div class="pc-start-type">Look: <b>' + esc(BRAND.forType(p.type).label) + '</b></div>') +
        '</div>';
      return;
    }
    var scrollY = window.scrollY;
    el.innerHTML = '<div class="pc-sheet' + (p.status === 'generating' ? ' pc-sheet--busy' : '') + '">' + DOC.html(previewModel(p.status !== 'generating')) + '</div>';
    window.scrollTo(0, scrollY);
  }
  var renderPreviewSoon = debounce(renderPreview, 250);

  function renderPreviewKeepFocus() {
    var a = document.activeElement;
    var host = a && a.closest ? a.closest('#pc-sheet [data-edit]') : null;
    var path = host ? host.getAttribute('data-edit') : null;
    renderPreview();
    renderNotices();
    if (!path) return;
    var n = $('#pc-sheet [data-edit="' + path + '"]');
    if (!n) return;
    n.focus();
    try {
      var r = document.createRange();
      r.selectNodeContents(n);
      r.collapse(false);
      var s = window.getSelection();
      s.removeAllRanges();
      s.addRange(r);
    } catch (e) { /* caret placement is best-effort */ }
  }

  function readEditable(node) {
    if (node.getAttribute('data-multiline')) {
      var ps = Array.prototype.slice.call(node.children).filter(function (c) { return /^(P|DIV)$/.test(c.tagName); });
      if (ps.length) return ps.map(function (c) { return c.innerText.replace(/\s+$/, '').trim(); }).filter(Boolean).join('\n\n');
      return node.innerText.trim().split(/\n{2,}/).map(function (s) { return s.trim(); }).filter(Boolean).join('\n\n');
    }
    return node.innerText.replace(/\s*\n\s*/g, ' ').trim();
  }

  function bindPreview() {
    var el = $('#pc-sheet');
    el.addEventListener('input', function (e) {
      var n = e.target.closest('[data-edit]');
      if (!n || !state.p.content) return;
      var path = n.getAttribute('data-edit');
      if (n.getAttribute('data-num')) return; // parsed on blur
      setPath(state.p.content, path, readEditable(n));
      if (path === 'title') { state.p.title = state.p.title || readEditable(n); }
      queueSave({ content: state.p.content });
    });
    el.addEventListener('focusout', function (e) {
      var n = e.target.closest && e.target.closest('[data-edit]');
      if (!n || !state.p.content) return;
      var path = n.getAttribute('data-edit');
      if (n.getAttribute('data-num')) {
        var raw = n.innerText.replace(/[^0-9.\-]/g, '');
        var v = raw === '' ? null : Math.round(parseFloat(raw) * 100) / 100;
        if (v != null && isNaN(v)) v = null;
        setPath(state.p.content, path, v);
        queueSave({ content: state.p.content });
        // Totals depend on this number: redraw, then put the cursor back
        // wherever the rep clicked next.
        setTimeout(renderPreviewKeepFocus, 0);
        return;
      }
      // An emptied bullet disappears.
      var m = path.match(/^(.*)\.(\d+)$/);
      if (m && Array.isArray(getPath(state.p.content, m[1])) && typeof getPath(state.p.content, path) === 'string' && !getPath(state.p.content, path)) {
        getPath(state.p.content, m[1]).splice(parseInt(m[2], 10), 1);
        queueSave({ content: state.p.content });
        setTimeout(renderPreview, 0);
      }
    });
    el.addEventListener('keydown', function (e) {
      var n = e.target.closest && e.target.closest('[data-edit]');
      if (!n) return;
      if (e.key === 'Enter' && !n.getAttribute('data-multiline')) {
        e.preventDefault();
        // Enter in a bullet adds the next bullet.
        var m = n.getAttribute('data-edit').match(/^(.*)\.(\d+)$/);
        var arr = m ? getPath(state.p.content, m[1]) : null;
        if (arr && Array.isArray(arr) && typeof arr[0] !== 'object') {
          var at = parseInt(m[2], 10) + 1;
          arr.splice(at, 0, '');
          queueSave({ content: state.p.content });
          renderPreview();
          var nn = $('[data-edit="' + m[1] + '.' + at + '"]', el);
          if (nn) nn.focus();
        } else {
          n.blur();
        }
      }
    });
    el.addEventListener('paste', function (e) {
      var n = e.target.closest && e.target.closest('[data-edit]');
      if (!n) return;
      e.preventDefault();
      var text = (e.clipboardData || window.clipboardData).getData('text/plain');
      document.execCommand('insertText', false, n.getAttribute('data-multiline') ? text : text.replace(/\s*\n\s*/g, ' '));
    });
    el.addEventListener('change', function (e) {
      var s = e.target.closest('[data-edit-select]');
      if (!s) return;
      setPath(state.p.content, s.getAttribute('data-edit-select'), s.value);
      queueSave({ content: state.p.content });
      renderPreview();
    });
    el.addEventListener('click', function (e) {
      var b = e.target.closest('[data-act]');
      if (!b || !state.p.content) return;
      var act = b.getAttribute('data-act');
      if (act === 'add-bullet') {
        var path = b.getAttribute('data-path');
        var arr = getPath(state.p.content, path);
        if (!Array.isArray(arr)) { setPath(state.p.content, path, []); arr = getPath(state.p.content, path); }
        arr.push('');
        renderPreview();
        var nn = $('[data-edit="' + path + '.' + (arr.length - 1) + '"]', el);
        if (nn) nn.focus();
      } else if (act === 'remove-item') {
        var gi = parseInt(b.getAttribute('data-g'), 10), ii = parseInt(b.getAttribute('data-i'), 10);
        var g = state.p.content.product_groups[gi];
        if (!confirm('Remove “' + g.items[ii].name + '” from the proposal?')) return;
        g.items.splice(ii, 1);
        if (!g.items.length) state.p.content.product_groups.splice(gi, 1);
        queueSave({ content: state.p.content });
        renderPreview(); renderNotices();
      } else if (act === 'pick-image') {
        pickImage(parseInt(b.getAttribute('data-g'), 10), parseInt(b.getAttribute('data-i'), 10));
      } else if (act.indexOf('block-') === 0) {
        window.ProposalElements.act(act, parseInt(b.getAttribute('data-b'), 10));
      }
    });
  }

  function pickImage(gi, ii) {
    var item = state.p.content.product_groups[gi].items[ii];
    var h = '<h3>Picture for “' + esc(item.name) + '”</h3>';
    var pics = productImages();
    if (!pics.length) {
      h += '<p class="pc-muted">This proposal has no pictures of its own yet. Pick one from Marketing below, or upload one on the left.</p>';
    } else {
      h += '<div class="pc-pick-grid">' + pics.map(function (im) {
        return '<button type="button" class="pc-pick' + (item.image_id === im.id ? ' on' : '') + '" data-pick="' + im.id + '"><img src="' + esc(im.url) + '" alt=""><span>' + esc(im.caption || 'Untitled') + '</span></button>';
      }).join('') + '</div>';
    }
    h += '<div id="pc-mkt-pics"></div>';
    h += '<div class="pc-modal-actions"><button type="button" class="pc-btn" data-pick="none">No picture</button><button type="button" class="pc-btn" data-close>Cancel</button></div>';
    var m = modal(h);
    m.querySelector('.pc-modal').classList.add('pc-modal--wide');
    var choose = function (id) {
      if (id != null) {
        // a picture is used once: take it off any other item
        state.p.content.product_groups.forEach(function (g) { g.items.forEach(function (it) { if (it.image_id === id) it.image_id = null; }); });
      }
      item.image_id = id;
      queueSave({ content: state.p.content });
      closeModal(m);
      renderPreview();
    };
    $all('[data-pick]', m).forEach(function (b) {
      b.addEventListener('click', function () { var v = b.getAttribute('data-pick'); choose(v === 'none' ? null : parseInt(v, 10)); });
    });
    window.ProposalElements.productPictures($('#pc-mkt-pics', m), choose);
  }

  // ------------------------------------------------------------------ saving
  var doSave = debounce(function () { sendSave(); }, 700);

  function queueSave(patch) {
    state.pending = state.pending || {};
    Object.keys(patch).forEach(function (k) { state.pending[k] = patch[k]; });
    state.saveState = 'unsaved';
    updateSaveLabel();
    doSave();
  }

  function flushSave() { if (state.pending) doSave.flush(); }

  function sendSave() {
    if (!state.pending || !state.p) return;
    if (state.saving) { doSave(); return; }
    if (state.conflict) return;
    var body = state.pending;
    state.pending = null;
    body.id = state.p.id;
    body.version = state.version;
    if (body.content) body.content = JSON.parse(JSON.stringify(body.content));
    state.saving = true;
    state.saveState = 'saving';
    updateSaveLabel();
    api('api/proposals.php?action=save', { json: body }).then(function (r) {
      state.saving = false;
      if (r.status === 409) {
        if (r.data.version) {
          state.conflict = true;
        }
        state.saveState = 'error';
        updateSaveLabel();
        renderNotices();
        if (!r.data.version) toast(r.data.error, 'error');
        return;
      }
      if (!r.data.ok) {
        state.saveState = 'error';
        state.pending = Object.assign({}, body, state.pending || {});
        delete state.pending.id; delete state.pending.version;
        updateSaveLabel();
        toast(r.data.error || 'Couldn’t save.', 'error');
        return;
      }
      state.version = r.data.proposal.version;
      state.p.updated_at = r.data.proposal.updated_at;
      if (body.title !== undefined || body.content) document.title = (state.p.title || (state.p.content && state.p.content.title) || 'Proposal') + ' — Proposal Creator';
      state.saveState = state.pending ? 'unsaved' : 'saved';
      updateSaveLabel();
      if (state.pending) doSave();
    });
  }

  function updateSaveLabel() {
    var s = $('.pc-save');
    if (!s) return;
    s.className = 'pc-save pc-save--' + state.saveState;
    s.textContent = { saved: 'Saved', saving: 'Saving…', unsaved: 'Unsaved changes', error: 'Not saved' }[state.saveState];
  }

  // ------------------------------------------------------------------ generation
  function startGeneration(instruction) {
    flushSave();
    var wait = state.saving || state.pending ? 600 : 0;
    setTimeout(function () {
      var body = { proposal_id: state.p.id };
      if (instruction) body.instruction = instruction;
      api('api/generate.php?action=start', { json: body }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error, 'error'); return; }
        state.p.status = 'generating';
        state.p.job_error = null;
        state.p.job_started_at = new Date().toISOString();
        if (instruction) state.refineText = '';
        renderBar(); renderNotices(); renderPreview();
        var g = $('#pc-generate'); if (g) g.disabled = true;
        startPolling();
      });
    }, wait);
  }

  function startPolling() {
    stopPolling();
    state.tickTimer = setInterval(function () {
      var e = $('#pc-elapsed');
      if (!e || !state.p || !state.p.job_started_at) return;
      var secs = Math.max(0, Math.round((Date.now() - new Date(state.p.job_started_at).getTime()) / 1000));
      e.textContent = Math.floor(secs / 60) + ':' + ('0' + (secs % 60)).slice(-2);
    }, 1000);
    var g = $('#pc-generate'); if (g) g.disabled = true;
    state.pollTimer = setInterval(function () {
      if (!state.p || state.view !== 'edit') { stopPolling(); return; }
      api('api/proposals.php?action=get&id=' + state.p.id).then(function (r) {
        if (!r.data.ok || !state.p || r.data.proposal.id !== state.p.id) return;
        if (r.data.proposal.status === 'generating') return;
        stopPolling();
        var hadContent = !!state.p.content;
        state.pending = state.pending && state.pending.content ? (delete state.pending.content, state.pending) : state.pending;
        absorb(r.data, false);
        state.p.content = r.data.proposal.content;
        if (!state.p.title && r.data.proposal.title) state.p.title = r.data.proposal.title;
        renderPanelKeepScroll(); renderBar(); renderNotices(); renderPreview();
        if (r.data.proposal.job_error) toast(r.data.proposal.job_error, 'error');
        else toast(hadContent ? 'Clyde updated the proposal.' : 'Your proposal is ready. Click any text to edit.');
      });
    }, 3000);
  }

  function stopPolling() {
    if (state.pollTimer) clearInterval(state.pollTimer);
    if (state.tickTimer) clearInterval(state.tickTimer);
    state.pollTimer = state.tickTimer = null;
  }

  // ------------------------------------------------------------------ export
  function doExport(fmt) {
    flushSave();
    var calc = DOC.compute(state.p.content);
    if (calc.missing && state.p.prefs.pricing !== 'none' && !confirm(calc.missing + ' item' + (calc.missing === 1 ? ' has' : 's have') + ' no price and will show as TBD. Export anyway?')) return;
    var model = previewModel(false);
    if (fmt === 'pdf') {
      var w = window.open('print.html?id=' + state.p.id + '&print=1', '_blank');
      if (!w) toast('Your browser blocked the new tab. Allow pop-ups for this site and try again.', 'error');
      return;
    }
    var run = fmt === 'docx' ? window.ProposalExport.docx : window.ProposalExport.html;
    toast('Preparing ' + (fmt === 'docx' ? 'Word document' : 'web page') + '…');
    run(model, state.images).then(function (name) { toast('Downloaded ' + name + '.'); }, function (err) {
      toast((err && err.message) || 'Export failed.', 'error');
    });
  }

  window.ProposalElements.init({ state: state, api: api, esc: esc, modal: modal, toast: toast, queueSave: queueSave, renderPreview: renderPreview, renderImages: renderImages,
    brand: function () { return BRAND.forType(state.p.type); } });
  boot();
})();
