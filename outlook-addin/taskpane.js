/* outlook-addin/taskpane.js -- "Relationships Hub" Outlook add-in
   task pane. Added 2026-11-12 per Michael; see
   claude/relationships-outlook-addin-plan.md for the full product
   design this implements. Vanilla JS + Office.js, same render()-from-
   state approach as relationships/app.js and home-dashboard.js.

   AUTH: this task pane runs inside Outlook's own sandboxed webview,
   which does NOT reliably share portal.codebluetechnology.com's normal
   session cookie -- so instead of the cookie, a rep signs in once per
   device via a small OAuth dialog (Office.context.ui.displayDialogAsync
   -> auth/addin-login.php -> auth/addin-callback.php), which hands back
   a bearer token that's stored in THIS PAGE'S OWN localStorage (the task
   pane is a persistent page at a fixed URL, so localStorage here behaves
   like any other site's "remember me" -- it's scoped to this add-in's
   origin, not shared with portal.codebluetechnology.com's main site).
   Every API call after that sends `Authorization: Bearer <token>` --
   see relationships_require_login_or_bearer() in
   relationships/api/_util.php. */
(function () {
  'use strict';

  // Must be an ABSOLUTE URL (Office.context.ui.displayDialogAsync does
  // not reliably accept a relative one) and must match this add-in's
  // actual deployed domain -- same domain as manifest.xml's URLs and
  // auth-config.php's addin_redirect_uri. Change all three together if
  // this is ever deployed somewhere else.
  var SIGN_IN_DIALOG_URL = 'https://portal.codebluetechnology.com/auth/addin-login.php';
  var API_URL = '../relationships/api/outlook-addin.php';

  var LS_TOKEN = 'sendToRelationships_token';
  var LS_NAME = 'sendToRelationships_name';
  var LS_EMAIL = 'sendToRelationships_email';

  var DOCUMENT_CATEGORIES = ['General', 'Contract', 'Proposal / Quote', 'Network Diagram', 'Invoice / Billing', 'Meeting Notes', 'Assessment / Report', 'Check-in Report', 'Other'];

  var root = document.getElementById('app-root');
  var dialog = null;
  var searchSeq = 0;
  var rosterSeq = 0; // same idea, for loadRoster()
  var ROSTER_TIMEOUT_MS = 20000;

  var state = {
    // 'loading' | 'signin' | 'resolving-customer' | 'pick-customer' | 'menu' | 'upload' | 'create-meeting' | 'create-todo' | 'outgrow' | 'done'
    stage: 'loading',
    error: null,
    busy: false,

    token: null,
    userName: null,

    roster: [],
    rosterStatus: 'idle', // 'idle' | 'loading' | 'ready' | 'error' -- see loadRoster()

    email: null, // { subject, senderName, senderEmail, receivedAt, attachments: [...] }
    bodyText: null, // lazily loaded via Office.js, cached once fetched
    bodyTextLoading: false,

    customer: null, // { id, name }
    searchQuery: '',
    searchedQuery: null, // the term the current searchResults are for (null = not searched yet)
    searchResults: [],
    searching: false,

    up: null, // "Upload Files to ConnectWise" flow state -- see newUploadState()

    meetingSubject: '',
    meetingDate: '',
    meetingTime: '',
    meetingNotes: '',

    todoDescription: '',
    todoDueDate: '',
    todoAssignedTo: '',

    doneResult: null, // { kind: 'meeting'|'todo'|'documents', payload }

    // "OutGrow!" -- independent of customer match/search above; see the
    // section near the bottom of this file. outgrowReturnStage is the
    // stage "Back" restores, since this is reachable from any of them.
    outgrowReturnStage: 'menu',
    outgrowBusy: false,
    outgrowError: null,
    outgrowResult: null, // { values, warnings, touch, formstack_url } (outgrow-ticket.php's own response shape)
  };

  // ---- small helpers -------------------------------------------------

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function todayYmd() {
    var d = new Date();
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + m + '-' + day;
  }

  function fmtBytes(n) {
    n = Number(n) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
    return (n / (1024 * 1024)).toFixed(1) + ' MB';
  }

  // ---- API calls -------------------------------------------------------

  function apiGet(action, params) {
    var qs = 'action=' + encodeURIComponent(action);
    for (var k in (params || {})) {
      qs += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    }
    return fetch(API_URL + '?' + qs, {
      headers: { 'Authorization': 'Bearer ' + state.token },
    }).then(function (r) {
      return r.json().then(function (data) { return { status: r.status, data: data }; });
    });
  }

  function apiPostJson(action, body) {
    return fetch(API_URL + '?action=' + encodeURIComponent(action), {
      method: 'POST',
      headers: { 'Authorization': 'Bearer ' + state.token, 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    }).then(function (r) {
      return r.json().then(function (data) { return { status: r.status, data: data }; });
    });
  }

  function apiPostForm(action, formData) {
    return fetch(API_URL + '?action=' + encodeURIComponent(action), {
      method: 'POST',
      headers: { 'Authorization': 'Bearer ' + state.token },
      body: formData,
    }).then(function (r) {
      return r.json().then(function (data) { return { status: r.status, data: data }; });
    });
  }

  // ---- Office.js: reading the open email --------------------------------

  function loadEmailContext() {
    var item = Office.context.mailbox.item;
    var from = item.from || item.sender || {};
    var attachments = (item.attachments || []).filter(function (a) {
      // Only real file attachments -- skip inline images (signature
      // logos, etc.) and non-file attachment types (e.g. a forwarded
      // Outlook item), which getAttachmentContentAsync can't read back
      // as a plain base64 file the same way.
      return !a.isInline && (a.attachmentType === 'file' || a.attachmentType === Office.MailboxEnums.AttachmentType.File);
    });

    state.email = {
      subject: item.subject || '',
      senderName: from.displayName || '',
      senderEmail: from.emailAddress || '',
      receivedAt: item.dateTimeCreated ? new Date(item.dateTimeCreated).toString() : '',
      attachments: attachments.map(function (a) {
        return { id: a.id, name: a.name, size: a.size, contentType: a.contentType };
      }),
    };
    state.meetingSubject = state.email.subject;
  }

  function ensureBodyTextLoaded(callback) {
    if (state.bodyText !== null) {
      callback(state.bodyText);
      return;
    }
    state.bodyTextLoading = true;
    render();
    Office.context.mailbox.item.body.getAsync(Office.CoercionType.Text, function (result) {
      state.bodyTextLoading = false;
      state.bodyText = result.status === Office.AsyncResultStatus.Succeeded ? (result.value || '') : '';
      render();
      callback(state.bodyText);
    });
  }

  function getAttachmentContent(attachmentId) {
    return new Promise(function (resolve, reject) {
      Office.context.mailbox.item.getAttachmentContentAsync(attachmentId, function (result) {
        if (result.status === Office.AsyncResultStatus.Succeeded && result.value && result.value.format === 'base64') {
          resolve(result.value.content);
        } else {
          reject(new Error('Could not read that attachment\'s content.'));
        }
      });
    });
  }

  function base64ToBlob(base64, mimeType) {
    var byteChars = atob(base64);
    var byteNumbers = new Array(byteChars.length);
    for (var i = 0; i < byteChars.length; i++) {
      byteNumbers[i] = byteChars.charCodeAt(i);
    }
    return new Blob([new Uint8Array(byteNumbers)], { type: mimeType || 'application/octet-stream' });
  }

  // ---- Sign-in dialog ----------------------------------------------------

  function openSignInDialog() {
    state.error = null;
    Office.context.ui.displayDialogAsync(SIGN_IN_DIALOG_URL, { height: 60, width: 40 }, function (asyncResult) {
      if (asyncResult.status === Office.AsyncResultStatus.Failed) {
        state.error = 'Could not open the sign-in window: ' + asyncResult.error.message;
        render();
        return;
      }
      dialog = asyncResult.value;
      dialog.addEventHandler(Office.EventType.DialogMessageReceived, onDialogMessage);
      dialog.addEventHandler(Office.EventType.DialogEventReceived, onDialogClosed);
    });
  }

  function onDialogMessage(arg) {
    var payload;
    try {
      payload = JSON.parse(arg.message);
    } catch (e) {
      payload = { ok: false, error: 'Unexpected response from sign-in.' };
    }
    if (dialog) { dialog.close(); dialog = null; }

    if (payload.ok) {
      state.token = payload.token;
      state.userName = payload.name;
      try {
        localStorage.setItem(LS_TOKEN, payload.token);
        localStorage.setItem(LS_NAME, payload.name || '');
        localStorage.setItem(LS_EMAIL, payload.email || '');
      } catch (e) { /* private window / blocked storage -- token still works for this session */ }
      afterSignedIn();
    } else {
      state.error = payload.error || 'Sign-in failed. Please try again.';
      state.stage = 'signin';
      render();
    }
  }

  function onDialogClosed() {
    dialog = null;
  }

  function signOut() {
    state.token = null;
    state.userName = null;
    rosterSeq++; // drop any names still loading for the old sign-in
    state.roster = [];
    state.rosterStatus = 'idle';
    state.todoAssignedTo = '';
    state.stage = 'signin';
    try {
      localStorage.removeItem(LS_TOKEN);
      localStorage.removeItem(LS_NAME);
      localStorage.removeItem(LS_EMAIL);
    } catch (e) { /* ignore */ }
    render();
  }

  // ---- Boot / customer resolution -----------------------------------------

  function boot() {
    loadEmailContext();

    var storedToken = null;
    try { storedToken = localStorage.getItem(LS_TOKEN); } catch (e) { /* ignore */ }

    if (!storedToken) {
      state.stage = 'signin';
      render();
      return;
    }

    state.token = storedToken;
    try { state.userName = localStorage.getItem(LS_NAME); } catch (e) { /* ignore */ }

    apiGet('me').then(function (r) {
      if (!r.data || !r.data.ok) {
        // Stored token no longer valid (revoked, or crc_users row gone) --
        // same recovery as a first-time sign-in.
        signOut();
        return;
      }
      state.userName = r.data.user.name;
      afterSignedIn();
    }).catch(function () {
      state.error = 'Could not reach Relationships. Check your connection and try again.';
      state.stage = 'signin';
      render();
    });
  }

  function afterSignedIn() {
    state.stage = 'resolving-customer';
    render();

    loadRoster();

    var senderEmail = state.email.senderEmail;
    if (!senderEmail) {
      state.stage = 'pick-customer';
      render();
      return;
    }

    apiGet('match', { email: senderEmail }).then(function (r) {
      if (r.data && r.data.ok && r.data.customer) {
        state.customer = r.data.customer;
        state.stage = 'menu';
      } else {
        state.stage = 'pick-customer';
      }
      render();
    }).catch(function () {
      state.stage = 'pick-customer';
      render();
    });
  }

  // The "Assigned to" names. Fixed 2026-12-28: this used to load once at sign-in, never redraw the
  // to-do form when the names arrived, and ignore any failure -- so opening the form first (or a slow
  // or failed load) left the dropdown empty. Now only the dropdown is redrawn, so nothing typed in
  // the form is lost, and a failed load says so and offers Try again.
  function loadRoster() {
    if (state.rosterStatus === 'loading') return;
    var seq = ++rosterSeq;
    state.rosterStatus = 'loading';
    refreshAssigneeField();
    function finish(names) {
      if (seq !== rosterSeq) return; // timed out, or signed out, in the meantime
      rosterSeq++;
      clearTimeout(timer);
      state.roster = names || [];
      state.rosterStatus = state.roster.length ? 'ready' : 'error';
      if (!state.todoAssignedTo && state.roster.indexOf(state.userName) !== -1) {
        state.todoAssignedTo = state.userName;
      }
      refreshAssigneeField();
    }
    var timer = setTimeout(function () { finish(null); }, ROSTER_TIMEOUT_MS);
    apiGet('roster').then(function (r) {
      finish(r.data && r.data.ok ? r.data.roster : null);
    }).catch(function () { finish(null); });
  }

  function assigneeFieldHtml() {
    if (state.rosterStatus === 'error') {
      return '<select id="todo-assigned-to" disabled><option value="">Names unavailable</option></select>' +
        '<div class="hint">Couldn\'t load the list of names. <button class="link-btn" id="roster-retry" type="button">Try again</button></div>';
    }
    if (state.rosterStatus !== 'ready') {
      return '<select id="todo-assigned-to" disabled><option value="">Loading names…</option></select>';
    }
    return '<select id="todo-assigned-to"><option value="">Choose…</option>' + state.roster.map(function (name) {
      return '<option value="' + esc(name) + '"' + (name === state.todoAssignedTo ? ' selected' : '') + '>' + esc(name) + '</option>';
    }).join('') + '</select>';
  }

  function bindAssigneeField() {
    var select = document.getElementById('todo-assigned-to');
    if (select) select.addEventListener('change', function () { state.todoAssignedTo = select.value; });
    var retry = document.getElementById('roster-retry');
    if (retry) retry.addEventListener('click', loadRoster);
  }

  function refreshAssigneeField() {
    var field = document.getElementById('todo-assignee-field');
    if (!field) return; // the to-do form isn't open; it picks the names up when it is
    field.innerHTML = assigneeFieldHtml();
    bindAssigneeField();
  }

  // Searches run only when the rep presses Enter (or clicks Search) --
  // NOT on every keystroke, which fired a request per letter and let
  // out-of-order responses overwrite each other (changed 2026-12-03 per
  // Michael). Typing just updates state.searchQuery without re-rendering.
  function runSearch(q) {
    state.searchQuery = q;
    q = q.trim();
    if (q.length < 2) {
      state.searchedQuery = q;
      state.searchResults = [];
      render();
      return;
    }
    var seq = ++searchSeq;
    state.searching = true;
    render();
    apiGet('search', { q: q }).then(function (r) {
      if (seq !== searchSeq) return;
      state.searching = false;
      state.searchedQuery = q;
      state.searchResults = (r.data && r.data.ok) ? r.data.customers : [];
      render();
    }).catch(function () {
      if (seq !== searchSeq) return;
      state.searching = false;
      state.searchedQuery = q;
      state.searchResults = [];
      render();
    });
  }

  function pickCustomer(customer) {
    state.customer = customer;
    state.searchQuery = '';
    state.searchedQuery = null;
    state.searchResults = [];
    state.stage = 'menu';
    state.error = null;
    render();
  }

  // ---- Render ---------------------------------------------------------

  function render() {
    // Every render() rebuilds the pane's HTML, which would otherwise drop
    // focus out of a search box mid-typing whenever results arrive --
    // put focus (and the caret) back on the same text field afterwards.
    var active = document.activeElement;
    var focusId = active && active.id && active.tagName === 'INPUT' && active.type === 'text' ? active.id : null;
    var selStart = focusId ? active.selectionStart : null;
    var selEnd = focusId ? active.selectionEnd : null;

    root.innerHTML = topHtml() + bodyHtml();
    bindEvents();

    if (focusId) {
      var el = document.getElementById(focusId);
      if (el) {
        el.focus();
        try { el.setSelectionRange(selStart, selEnd); } catch (e) { /* ignore */ }
      }
    }
  }

  function topHtml() {
    if (state.stage === 'loading') return '';
    // Available as soon as you're signed in, independent of whether a
    // customer has been matched/searched yet -- "OutGrow!" doesn't use
    // that match at all (see the section near the bottom of this file),
    // so gating it behind Step 1 would just be pointless friction.
    var outgrowBtn = (state.token && state.stage !== 'outgrow')
      ? '<button class="outgrow-link" data-action="goto-outgrow" type="button">OutGrow!</button>'
      : '';
    var signOutBtn = state.token
      ? '<button class="signout-link" data-action="signout" type="button">Sign out</button>'
      : '';
    return (
      '<div class="topbar">' +
        '<div><div class="brand">Relationships Hub</div><div class="brand-sub">' + esc(state.userName || 'CodeBlue Technology') + '</div></div>' +
        '<div class="topbar-actions">' + outgrowBtn + signOutBtn + '</div>' +
      '</div>'
    );
  }

  function emailContextHtml() {
    if (!state.email) return '';
    var e = state.email;
    return (
      '<div class="email-context">' +
        '<div class="email-context-subject">' + esc(e.subject || '(no subject)') + '</div>' +
        '<div class="email-context-from">From ' + esc(e.senderName || e.senderEmail || 'unknown sender') + '</div>' +
      '</div>'
    );
  }

  function bodyHtml() {
    if (state.stage === 'loading') return '<div class="loading">Loading…</div>';

    var errorHtml = state.error ? '<div class="error-banner">' + esc(state.error) + '</div>' : '';

    switch (state.stage) {
      case 'signin': return errorHtml + signInHtml();
      case 'resolving-customer': return emailContextHtml() + '<div class="loading">Matching this email to a customer…</div>';
      case 'pick-customer': return emailContextHtml() + errorHtml + pickCustomerHtml();
      case 'menu': return emailContextHtml() + customerPillHtml() + errorHtml + menuHtml();
      case 'upload': return emailContextHtml() + errorHtml + uploadHtml();
      case 'create-meeting': return emailContextHtml() + customerPillHtml() + errorHtml + createMeetingHtml();
      case 'create-todo': return emailContextHtml() + customerPillHtml() + errorHtml + createTodoHtml();
      case 'outgrow': return emailContextHtml() + outgrowHtml();
      case 'done': return emailContextHtml() + (state.doneResult && state.doneResult.kind === 'upload' ? '' : customerPillHtml()) + errorHtml + doneHtml();
      default: return '';
    }
  }

  function signInHtml() {
    return (
      '<div class="card">' +
        '<p style="margin:0 0 10px;font-size:13px;color:#3F475C;">Sign in with your CodeBlue Microsoft 365 account to file this email in Relationships.</p>' +
        '<button class="btn btn-primary" data-action="signin" type="button">Sign in with Microsoft</button>' +
      '</div>'
    );
  }

  function customerPillHtml() {
    if (!state.customer) return '';
    return (
      '<div class="customer-pill">' +
        '<span>Customer: <span class="customer-pill-name">' + esc(state.customer.name) + '</span></span>' +
        '<button class="btn-link" data-action="change-customer" type="button">Change</button>' +
      '</div>'
    );
  }

  function searchBoxHtml(inputId, buttonAction, placeholder, value) {
    return (
      '<div class="search-row">' +
        '<input type="text" id="' + inputId + '" autocomplete="off" enterkeyhint="search" placeholder="' + esc(placeholder) + '" value="' + esc(value) + '">' +
        '<button class="search-btn" data-action="' + buttonAction + '" type="button">Search</button>' +
      '</div>'
    );
  }

  // Hint under a search box when there's nothing else to show.
  function searchStatusHint(searchedQuery, noneText) {
    if (searchedQuery === null) return '<div class="hint">Type the full name, then press Enter.</div>';
    if (searchedQuery.length < 2) return '<div class="hint">Type at least 2 characters, then press Enter.</div>';
    return '<div class="hint">' + esc(noneText) + ' for \u201c' + esc(searchedQuery) + '\u201d.</div>';
  }

  function pickCustomerHtml() {
    var resultsHtml = '';
    if (state.searching) {
      resultsHtml = '<div class="hint">Searching…</div>';
    } else if (state.searchResults.length) {
      resultsHtml = '<div class="search-results">' + state.searchResults.map(function (c) {
        return '<div class="search-result" data-action="pick-customer" data-id="' + c.id + '" data-name="' + esc(c.name) + '">' + esc(c.name) + '</div>';
      }).join('') + '</div>';
    } else {
      resultsHtml = searchStatusHint(state.searchedQuery, 'No matching customers');
    }
    return (
      '<div class="card">' +
        '<h2 class="card-title">Which customer is this?</h2>' +
        '<p class="hint" style="margin-top:-4px;">We couldn\'t match ' + esc(state.email.senderEmail || 'this sender') + ' to a customer automatically. Search by name below.</p>' +
        searchBoxHtml('customer-search-input', 'run-customer-search', 'Search customers…', state.searchQuery) +
        resultsHtml +
      '</div>'
    );
  }

  function menuHtml() {
    var n = state.email.attachments.length;
    return (
      '<div class="menu-list">' +
        '<button class="menu-item" data-action="goto-upload" type="button">' +
          '<div class="menu-item-title">Upload Files to ConnectWise</div>' +
          '<div class="menu-item-sub">Attach files to a company, service ticket or project' +
            (n ? ' — ' + n + ' attachment' + (n === 1 ? '' : 's') + ' on this email' : '') + '</div>' +
        '</button>' +
        '<button class="menu-item" data-action="goto-create-meeting" type="button">' +
          '<div class="menu-item-title">Create a Meeting</div>' +
          '<div class="menu-item-sub">Log this as a meeting, with this email filed as a Document</div>' +
        '</button>' +
        '<button class="menu-item" data-action="goto-create-todo" type="button">' +
          '<div class="menu-item-title">Create a To-Do</div>' +
          '<div class="menu-item-sub">Quick to-do from this email, with it attached</div>' +
        '</button>' +
      '</div>'
    );
  }

  // ---- Upload Files to ConnectWise (added 2026-12-03) -------------------
  //
  // 1. Upload to: Company | Service Ticket | Project
  // 2. Customer: type a name (Company lists ACTIVE companies only);
  //    starts on the customer matched from the sender, if any.
  // 3. Ticket/Project only: pick one of that customer's OPEN service
  //    tickets / open projects (live from ConnectWise).
  // 4. Files: this email's attachments and/or files from the computer.
  // The server attaches each file to that ConnectWise record
  // (outlook-addin.php ?action=upload_to_cw).

  var UP_DEPTS = [
    { key: 'company', label: 'Company', plural: 'active companies' },
    { key: 'ticket', label: 'Service Ticket', plural: 'open service tickets' },
    { key: 'project', label: 'Project', plural: 'open projects' },
  ];
  var UP_MAX_BYTES = 100 * 1024 * 1024; // documents-core.php's per-file cap
  var upSearchSeq = 0;
  var upItemsSeq = 0;

  function upDeptInfo(key) {
    for (var i = 0; i < UP_DEPTS.length; i++) {
      if (UP_DEPTS[i].key === key) return UP_DEPTS[i];
    }
    return null;
  }

  function newUploadState() {
    return {
      dept: null,
      query: '',
      results: [],
      searching: false,
      searchedQuery: null,
      company: state.customer ? { id: state.customer.id, name: state.customer.name } : null,
      items: [],
      itemsLoading: false,
      itemsError: null,
      itemFilter: '',
      item: null,
      selectedAttachmentIds: {},
      localFiles: [], // [ { file: File, base: 'editable name', ext: '.pdf' } ]
      attNames: {}, // email attachment id -> edited base name (no extension)
      category: 'General',
    };
  }

  function upTargetShort() {
    var up = state.up;
    if (up.dept === 'company') return up.company ? up.company.name : 'company';
    if (!up.item) return '';
    return (up.dept === 'ticket' ? 'Ticket #' : 'Project #') + up.item.id;
  }

  function upSelectedCount() {
    var up = state.up;
    var n = up.localFiles.length;
    Object.keys(up.selectedAttachmentIds).forEach(function (k) { if (up.selectedAttachmentIds[k]) n++; });
    return n;
  }

  // ---- Renaming before upload (added 2026-12-03) -------------------------
  // The rep can rename any picked file. Only the part before the
  // extension is editable: the server checks the extension against the
  // Documents allow-list and sniffs the file's bytes to match it, so
  // letting it change would just turn a good file into a rejected one.

  function splitFileName(name) {
    name = String(name || '');
    var dot = name.lastIndexOf('.');
    if (dot <= 0 || dot === name.length - 1) return { base: name, ext: '' };
    return { base: name.slice(0, dot), ext: name.slice(dot) };
  }

  // Strips characters Windows/ConnectWise don't allow in a file name;
  // falls back to the original name if nothing usable is left.
  function finalFileName(editedBase, originalName) {
    var parts = splitFileName(originalName);
    var base = String(editedBase == null ? parts.base : editedBase)
      .replace(/[\\/:*?"<>|\u0000-\u001f]/g, '')
      .replace(/\s+/g, ' ')
      .replace(/[. ]+$/, '')
      .trim();
    if (!base) base = parts.base;
    return base + parts.ext;
  }

  function renameRowHtml(inputId, dataAttr, dataValue, base, ext) {
    return (
      '<div class="rename-row">' +
        '<span class="rename-label">Save as</span>' +
        '<input type="text" id="' + inputId + '" ' + dataAttr + '="' + esc(dataValue) + '" value="' + esc(base) + '" autocomplete="off" spellcheck="false">' +
        (ext ? '<span class="rename-ext">' + esc(ext) + '</span>' : '') +
      '</div>'
    );
  }

  function uploadHtml() {
    var up = state.up;
    var back = '<button class="btn btn-secondary" data-action="back-to-menu" type="button">Back</button>';
    var html = '<div class="card"><h2 class="card-title">Upload Files to ConnectWise</h2>';

    html += '<label class="field-label">1. Upload to</label><div class="seg-row">' +
      UP_DEPTS.map(function (d) {
        return '<button type="button" class="seg-btn' + (up.dept === d.key ? ' active' : '') + '" data-action="up-dept" data-dept="' + d.key + '">' + esc(d.label) + '</button>';
      }).join('') + '</div>';

    if (!up.dept) {
      html += '<div class="hint">Choose where the files go: the customer’s ConnectWise company, one of their open service tickets, or one of their open projects.</div>';
      return html + back + '</div>';
    }

    html += '<label class="field-label">2. Customer</label>';
    if (up.company) {
      html += '<div class="picked-row"><span class="picked-name">' + esc(up.company.name) + '</span>' +
        '<button class="btn-link" data-action="up-change-company" type="button">Change</button></div>';
    } else {
      html += searchBoxHtml('up-search-input', 'up-run-search', 'Type a customer’s name…', up.query);
      if (up.searching) {
        html += '<div class="hint">Searching…</div>';
      } else if (up.results.length) {
        html += '<div class="search-results">' + up.results.map(function (c) {
          return '<div class="search-result" data-action="up-pick-company" data-id="' + c.id + '" data-name="' + esc(c.name) + '">' + esc(c.name) + '</div>';
        }).join('') + '</div>';
      } else {
        html += searchStatusHint(up.searchedQuery, 'No matching ' + (up.dept === 'company' ? 'active companies' : 'customers'));
        if (up.dept === 'company' && up.searchedQuery === null) {
          html += '<div class="hint">Only active companies are listed.</div>';
        }
      }
    }

    if (up.company && up.dept !== 'company') {
      html += '<label class="field-label">3. ' + (up.dept === 'ticket' ? 'Open service ticket' : 'Open project') + '</label>' + upItemsHtml();
    }

    if (up.company && (up.dept === 'company' || up.item)) {
      html += upFilesHtml();
    }

    return html + back + '</div>';
  }

  function upItemsHtml() {
    var up = state.up;
    var info = upDeptInfo(up.dept);
    if (up.itemsLoading) return '<div class="hint">Loading ' + info.plural + ' from ConnectWise…</div>';
    if (up.itemsError) {
      return '<div class="error-banner">' + esc(up.itemsError) + '</div>' +
        '<button class="btn-link" data-action="up-reload-items" type="button">Try again</button>';
    }
    if (!up.items.length) return '<div class="hint">' + esc(up.company.name) + ' has no ' + info.plural + '.</div>';
    if (up.item) {
      return '<div class="picked-row"><span class="picked-name">#' + up.item.id + ' — ' + esc(up.item.title || '(no title)') + '</span>' +
        '<button class="btn-link" data-action="up-change-item" type="button">Change</button></div>';
    }
    var f = up.itemFilter.trim().toLowerCase();
    var list = up.items.filter(function (i) {
      return !f || ('#' + i.id + ' ' + i.title + ' ' + i.status + ' ' + i.board).toLowerCase().indexOf(f) !== -1;
    });
    var html = up.items.length > 6
      ? '<input type="text" id="up-item-filter" autocomplete="off" placeholder="Filter by number or title…" value="' + esc(up.itemFilter) + '">'
      : '';
    html += '<div class="search-results pick-list">' + (list.length ? list.map(function (i) {
      var sub = [i.status, i.board, i.date].filter(Boolean).join(' · ');
      return '<div class="pick-row" data-action="up-pick-item" data-id="' + i.id + '">' +
        '<div class="pick-row-title">#' + i.id + ' — ' + esc(i.title || '(no title)') + '</div>' +
        (sub ? '<div class="pick-row-sub">' + esc(sub) + '</div>' : '') +
      '</div>';
    }).join('') : '<div class="hint">No matches.</div>') + '</div>';
    html += '<div class="hint">' + up.items.length + ' ' + info.plural + '.</div>';
    return html;
  }

  function upFilesHtml() {
    var up = state.up;
    var atts = state.email.attachments;
    var html = '<label class="field-label">' + (up.dept === 'company' ? '3' : '4') + '. Files</label>';
    if (atts.length) {
      html += '<div class="sub-label">From this email</div>' + atts.map(function (a, idx) {
        var selected = !!up.selectedAttachmentIds[a.id];
        var parts = splitFileName(a.name);
        var base = up.attNames[a.id] != null ? up.attNames[a.id] : parts.base;
        return (
          '<div class="file-block">' +
            '<label class="attachment-row">' +
              '<input type="checkbox" data-up-attachment-id="' + esc(a.id) + '"' + (selected ? ' checked' : '') + '>' +
              '<div><div class="attachment-name">' + esc(a.name) + '</div><div class="attachment-size">' + fmtBytes(a.size) + '</div></div>' +
            '</label>' +
            (selected ? renameRowHtml('up-name-a-' + idx, 'data-up-rename-att', a.id, base, parts.ext) : '') +
          '</div>'
        );
      }).join('');
    }
    if (up.localFiles.length) {
      html += '<div class="sub-label">From your computer</div>' + up.localFiles.map(function (f, idx) {
        return (
          '<div class="file-block">' +
            '<div class="attachment-row">' +
              '<button type="button" class="remove-file" data-action="up-remove-local" data-index="' + idx + '" title="Remove">×</button>' +
              '<div><div class="attachment-name">' + esc(f.file.name) + '</div><div class="attachment-size">' + fmtBytes(f.file.size) + '</div></div>' +
            '</div>' +
            renameRowHtml('up-name-l-' + idx, 'data-up-rename-local', String(idx), f.base, f.ext) +
          '</div>'
        );
      }).join('');
    }
    html += '<label class="btn btn-secondary file-pick">+ Add files from your computer<input type="file" id="up-file-input" multiple></label>';

    if (up.dept === 'company') {
      html += '<label class="field-label">Category</label><select id="up-category">' + DOCUMENT_CATEGORIES.map(function (c) {
        return '<option value="' + esc(c) + '"' + (c === up.category ? ' selected' : '') + '>' + esc(c) + '</option>';
      }).join('') + '</select>' +
      '<div class="hint">Also filed in the customer’s Documents in Relationships.</div>';
    }

    var count = upSelectedCount();
    var label = state.busy
      ? 'Uploading…'
      : (count ? 'Upload ' + count + ' file' + (count === 1 ? '' : 's') + ' to ' + upTargetShort() : 'Choose at least one file');
    html += '<button class="btn btn-primary" data-action="up-submit" type="button" ' + (count && !state.busy ? '' : 'disabled') + '>' + esc(label) + '</button>';
    return html;
  }

  function createMeetingHtml() {

    return (
      '<div class="card">' +
        '<h2 class="card-title">Create a Meeting</h2>' +
        '<label class="field-label">Subject</label>' +
        '<input type="text" id="meeting-subject" value="' + esc(state.meetingSubject) + '">' +
        '<label class="field-label">Date</label>' +
        '<input type="date" id="meeting-date" value="' + esc(state.meetingDate || todayYmd()) + '">' +
        '<label class="field-label">Time (optional)</label>' +
        '<input type="time" id="meeting-time" value="' + esc(state.meetingTime) + '">' +
        '<label class="field-label">Notes</label>' +
        '<textarea id="meeting-notes" placeholder="What happened / what\'s next…">' + esc(state.meetingNotes) + '</textarea>' +
        '<button class="btn-link" data-action="insert-email-text" type="button" style="margin-top:6px;">' +
          (state.bodyTextLoading ? 'Loading email text…' : 'Insert email text into notes') +
        '</button>' +
        '<div class="hint">The email itself is always filed as a Document on this meeting, whether or not you insert its text above.</div>' +
        '<button class="btn btn-primary" data-action="submit-create-meeting" type="button" ' + (state.busy ? 'disabled' : '') + '>' +
          (state.busy ? 'Saving…' : 'Create Meeting') +
        '</button>' +
        '<button class="btn btn-secondary" data-action="back-to-menu" type="button">Back</button>' +
      '</div>'
    );
  }

  function createTodoHtml() {
    return (
      '<div class="card">' +
        '<h2 class="card-title">Create a to-do?</h2>' +
        '<label class="field-label">What needs to happen</label>' +
        '<textarea id="todo-description" placeholder="Follow up on this email…">' + esc(state.todoDescription) + '</textarea>' +
        '<div class="hint">Leave blank to auto-fill from the email\'s subject and sender.</div>' +
        '<label class="field-label">Assigned to</label>' +
        '<div id="todo-assignee-field">' + assigneeFieldHtml() + '</div>' +
        '<label class="field-label">Due date (optional)</label>' +
        '<input type="date" id="todo-due-date" value="' + esc(state.todoDueDate) + '">' +
        '<div class="hint">This email is filed as a Document and attached to this to-do.</div>' +
        '<button class="btn btn-primary" data-action="submit-create-todo" type="button" ' + (state.busy ? 'disabled' : '') + '>' +
          (state.busy ? 'Saving…' : 'Create To-Do') +
        '</button>' +
        '<button class="btn btn-secondary" data-action="back-to-menu" type="button">Back</button>' +
      '</div>'
    );
  }

  function cwChipHtml(label, pushInfo) {
    if (!pushInfo) return '';
    var status = pushInfo.status;
    var cls = status === 'pushed' || status === 'uploaded' || status === 'sent' ? 'ok' : (status === 'error' || status === 'failed' ? 'bad' : '');
    return '<span class="cw-chip ' + cls + '">' + esc(label) + ': ' + esc(status || 'unknown') + '</span>';
  }

  function doneHtml() {
    var r = state.doneResult;
    if (!r) return '';
    var chips = '';
    var heading = '';
    var extra = '';
    var failed = false;
    if (r.kind === 'meeting') {
      heading = 'Meeting created.';
      chips = cwChipHtml('ConnectWise', r.payload.meeting.cw_push);
    } else if (r.kind === 'todo') {
      heading = 'To-do created.';
      chips = cwChipHtml('ConnectWise', r.payload.task.cw_push) + cwChipHtml('Email', r.payload.task.email);
    } else if (r.kind === 'upload') {
      var p = r.payload;
      var where = p.target.dept === 'company' ? r.companyName + '’s ConnectWise company' : p.target.label + ' (' + r.companyName + ')';
      failed = p.failed > 0;
      heading = p.uploaded + ' of ' + p.files.length + ' file' + (p.files.length === 1 ? '' : 's') + ' attached to ' + where + '.';
      chips = p.files.map(function (f) { return cwChipHtml(f.name, { status: f.status }); }).join('');
      extra = p.files.filter(function (f) { return f.error; }).map(function (f) {
        return '<div class="hint">' + esc(f.name) + ': ' + esc(f.error) + '</div>';
      }).join('') +
      '<button class="btn btn-secondary" data-action="up-again" type="button" style="margin-top:14px;">Upload more to the same place</button>';
    }
    return (
      '<div class="' + (failed ? 'error-banner' : 'success-banner') + '">' + esc(heading) + '</div>' +
      (chips ? '<div class="cw-status-row">' + chips + '</div>' : '') +
      extra +
      '<button class="btn btn-primary" data-action="back-to-menu" type="button" style="margin-top:14px;">Back to menu</button>'
    );
  }

  function outgrowHtml() {

    var o = state.outgrowResult;
    var html = '<div class="card">' +
      '<h2 class="card-title">OutGrow!</h2>' +
      '<p class="hint" style="margin-top:-4px;">Reads this email the same way Relationships\u2019 \u201cTicket \u2192 OutGrow\u201d page reads a pasted ticket \u2014 it needs a dated Discussion entry with Company/Contact lines, like a ConnectWise ticket-notification email.</p>';

    if (state.outgrowBusy) {
      html += '<div class="loading">Reading this email\u2026</div>';
    }
    if (state.outgrowError) {
      html += '<div class="error-banner">' + esc(state.outgrowError) + '</div>';
    }
    if (o) {
      var v = o.values;
      var row = function (label, value) {
        return '<div class="outgrow-row"><div class="outgrow-row-label">' + esc(label) + '</div><div class="outgrow-row-value">' + esc(value || '\u2014') + '</div></div>';
      };
      html += '<div class="outgrow-result-title">OutGrow form opened' + (v.ticket ? ' \u2014 ticket #' + esc(v.ticket) : '') + '</div>';
      if (o.touch) {
        html += '<div class="outgrow-touch outgrow-touch--' + (o.touch.status === 'updated' ? 'ok' : 'note') + '">' + esc(o.touch.message) + '</div>';
      }
      html += row('Your Email', v.email) + row('Your Name', v.name) + row('Client/Prospect Type', v.type) +
        row('Client/Prospect Company', v.company) + row('Contact', v.contact) +
        row('Actions / F-U Plan', v.actions) +
        row('Proactive Call', v.proactive_call) + row('Call Type', v.call_type) +
        row('DYK', v.dyk) + row('Pivot to Sale', v.pivot);
      (o.warnings || []).forEach(function (w) {
        html += '<div class="outgrow-warn">' + esc(w) + '</div>';
      });
      html += '<button class="btn btn-primary" data-action="outgrow-reopen-form" type="button" style="margin-top:10px;">Reopen the form</button>';
    }
    html += '<button class="btn btn-secondary" data-action="outgrow-back" type="button" style="margin-top:8px;">Back</button>' +
      '</div>';
    return html;
  }

  // ---- OutGrow! -----------------------------------------------------
  //
  // Independent of the customer match/search flow above by design (see
  // the AskUserQuestion decision 2026-11-13): the company comes straight
  // out of the parsed email text's own "Company:" line, same as the web
  // app's standalone "Ticket -> OutGrow" nav tab, which likewise has no
  // customer-selection step. Reachable from any stage via the header
  // button in topHtml().

  var outgrowDialog = null;

  function gotoOutgrow() {
    if (state.stage !== 'outgrow') {
      state.outgrowReturnStage = state.stage;
    }
    state.stage = 'outgrow';
    state.error = null;
    state.outgrowError = null;
    state.outgrowResult = null;
    render();
    runOutgrow();
  }

  function runOutgrow() {
    state.outgrowBusy = true;
    render();
    ensureBodyTextLoaded(function (bodyText) {
      apiPostJson('outgrow', { email_body_text: bodyText }).then(function (r) {
        state.outgrowBusy = false;
        if (r.data && r.data.ok) {
          state.outgrowResult = r.data;
          openOutgrowDialog(r.data.formstack_url);
        } else {
          state.outgrowError = (r.data && r.data.error) || 'Could not read this email as an OutGrow ticket.';
        }
        render();
      }).catch(function () {
        state.outgrowBusy = false;
        state.outgrowError = 'Could not reach Relationships. Please try again.';
        render();
      });
    });
  }

  function openOutgrowDialog(url) {
    // A plain informational dialog, not the sign-in dialog's messageParent
    // handshake -- Formstack is a third-party form with no Office.js of
    // its own, so there's nothing to listen for beyond the rep closing it
    // once they've reviewed/submitted.
    Office.context.ui.displayDialogAsync(url, { height: 80, width: 70 }, function (asyncResult) {
      if (asyncResult.status === Office.AsyncResultStatus.Failed) {
        state.outgrowError = 'Could not open the OutGrow form: ' + asyncResult.error.message;
        render();
        return;
      }
      outgrowDialog = asyncResult.value;
      outgrowDialog.addEventHandler(Office.EventType.DialogEventReceived, function () { outgrowDialog = null; });
    });
  }

  // ---- Submit handlers --------------------------------------------------

  // ---- Upload Files to ConnectWise: actions -----------------------------

  function gotoUpload() {
    state.up = newUploadState();
    state.stage = 'upload';
    state.error = null;
    render();
  }

  function upSetDept(key) {
    var up = state.up;
    if (up.dept === key) return;
    up.dept = key;
    up.item = null;
    up.items = [];
    up.itemsError = null;
    up.itemFilter = '';
    state.error = null;
    if (up.company) {
      if (key !== 'company') { upLoadItems(); return; }
    } else if (up.searchedQuery !== null && up.searchedQuery.length >= 2) {
      upRunSearch(up.searchedQuery); // re-run the last search: Company lists active companies only
      return;
    }
    render();
  }

  // Enter-to-search, same as runSearch() above (no per-keystroke requests).
  function upRunSearch(q) {
    var up = state.up;
    up.query = q;
    q = q.trim();
    if (q.length < 2) {
      upSearchSeq++;
      up.searchedQuery = q;
      up.results = [];
      up.searching = false;
      render();
      return;
    }
    var seq = ++upSearchSeq;
    up.searching = true;
    render();
    apiGet('upload_search', { q: q, dept: up.dept || 'company' }).then(function (r) {
      if (seq !== upSearchSeq || state.up !== up) return;
      up.searching = false;
      up.searchedQuery = q;
      up.results = (r.data && r.data.ok) ? r.data.customers : [];
      render();
    }).catch(function () {
      if (seq !== upSearchSeq || state.up !== up) return;
      up.searching = false;
      up.searchedQuery = q;
      up.results = [];
      state.error = 'Could not search customers. Please try again.';
      render();
    });
  }

  function upPickCompany(company) {
    var up = state.up;
    up.company = company;
    up.query = '';
    up.searchedQuery = null;
    up.results = [];
    up.item = null;
    state.error = null;
    if (up.dept !== 'company') { upLoadItems(); return; }
    render();
  }

  function upLoadItems() {
    var up = state.up;
    var seq = ++upItemsSeq;
    up.itemsLoading = true;
    up.itemsError = null;
    up.items = [];
    up.item = null;
    up.itemFilter = '';
    render();
    apiGet('open_items', { customer_id: up.company.id, dept: up.dept }).then(function (r) {
      if (seq !== upItemsSeq || state.up !== up) return;
      up.itemsLoading = false;
      if (r.data && r.data.ok) {
        up.items = r.data.items || [];
      } else {
        up.itemsError = (r.data && r.data.error) || 'Could not load from ConnectWise.';
      }
      render();
    }).catch(function () {
      if (seq !== upItemsSeq || state.up !== up) return;
      up.itemsLoading = false;
      up.itemsError = 'Could not reach Relationships. Please try again.';
      render();
    });
  }

  function upSubmit() {
    var up = state.up;
    var ids = Object.keys(up.selectedAttachmentIds).filter(function (k) { return up.selectedAttachmentIds[k]; });
    if (!ids.length && !up.localFiles.length) return;

    var tooBig = up.localFiles.map(function (f) { return f.file; }).filter(function (f) { return f.size > UP_MAX_BYTES; })
      .concat(state.email.attachments.filter(function (a) { return up.selectedAttachmentIds[a.id] && a.size > UP_MAX_BYTES; }));
    if (tooBig.length) {
      state.error = '"' + tooBig[0].name + '" is larger than the 100 MB limit.';
      render();
      return;
    }

    state.busy = true;
    state.error = null;
    render();

    var attachmentsById = {};
    state.email.attachments.forEach(function (a) { attachmentsById[a.id] = a; });

    Promise.all(ids.map(function (id) {
      var meta = attachmentsById[id];
      return getAttachmentContent(id).then(function (base64) {
        return { name: finalFileName(up.attNames[id], meta.name), blob: base64ToBlob(base64, meta.contentType) };
      });
    })).then(function (parts) {
      var formData = new FormData();
      formData.append('customer_id', String(up.company.id));
      formData.append('dept', up.dept);
      if (up.item) formData.append('record_id', String(up.item.id));
      formData.append('category', up.category);
      formData.append('email_subject', ids.length ? (state.email.subject || '') : '');
      parts.forEach(function (p) { formData.append('files[]', p.blob, p.name); });
      up.localFiles.forEach(function (f) { formData.append('files[]', f.file, finalFileName(f.base, f.file.name)); });
      return apiPostForm('upload_to_cw', formData);
    }).then(function (r) {
      state.busy = false;
      if (r.data && r.data.ok) {
        state.doneResult = { kind: 'upload', payload: r.data, companyName: up.company.name };
        state.stage = 'done';
      } else {
        state.error = (r.data && r.data.error) || 'Could not upload those files.';
      }
      render();
    }).catch(function (e) {
      state.busy = false;
      state.error = (e instanceof SyntaxError)
        ? 'The upload didn’t go through. If the files are large, try fewer at a time.'
        : (e.message || 'Could not upload those files.');
      render();
    });
  }

  function upAgain() {
    // Same department/customer/item, fresh file picks.
    state.up.selectedAttachmentIds = {};
    state.up.localFiles = [];
    state.up.attNames = {};
    state.doneResult = null;
    state.error = null;
    state.stage = 'upload';
    render();
  }

  function submitCreateMeeting() {

    var subject = (document.getElementById('meeting-subject') || {}).value || '';
    var date = (document.getElementById('meeting-date') || {}).value || '';
    var time = (document.getElementById('meeting-time') || {}).value || '';
    var notes = (document.getElementById('meeting-notes') || {}).value || '';
    if (!date) {
      state.error = 'Please choose a date.';
      render();
      return;
    }
    state.busy = true;
    state.error = null;
    render();

    ensureBodyTextLoaded(function (bodyText) {
      apiPostJson('create_meeting', {
        customer_id: state.customer.id,
        subject: subject,
        meeting_date: date,
        meeting_time: time,
        notes: notes,
        email_subject: state.email.subject,
        email_sender_name: state.email.senderName,
        email_sender_email: state.email.senderEmail,
        email_received_at: state.email.receivedAt,
        email_body_text: bodyText,
      }).then(function (r) {
        state.busy = false;
        if (r.data && r.data.ok) {
          state.doneResult = { kind: 'meeting', payload: r.data };
          state.stage = 'done';
        } else {
          state.error = (r.data && r.data.error) || 'Could not create that meeting.';
        }
        render();
      }).catch(function () {
        state.busy = false;
        state.error = 'Could not reach Relationships. Please try again.';
        render();
      });
    });
  }

  function gotoCreateTodo() {
    state.todoDescription = '';
    state.todoDueDate = '';
    state.todoAssignedTo = state.roster.indexOf(state.userName) !== -1 ? state.userName : '';
    state.stage = 'create-todo';
    render();
    if (state.rosterStatus !== 'ready') loadRoster();
  }

  function submitCreateTodo() {
    var description = (document.getElementById('todo-description') || {}).value || '';
    var assignedTo = (document.getElementById('todo-assigned-to') || {}).value || '';
    var dueDate = (document.getElementById('todo-due-date') || {}).value || '';
    // Every render() rebuilds the form from state, so keep what was typed.
    state.todoDescription = description;
    state.todoDueDate = dueDate;
    if (!assignedTo) {
      state.error = state.rosterStatus === 'ready' ? 'Please choose who this is assigned to.' : 'The list of names hasn\'t loaded yet.';
      render();
      return;
    }
    state.busy = true;
    state.error = null;
    render();

    ensureBodyTextLoaded(function (bodyText) {
      apiPostJson('create_todo', {
        customer_id: state.customer.id,
        description: description,
        assigned_to_name: assignedTo,
        due_date: dueDate,
        email_subject: state.email.subject,
        email_sender_name: state.email.senderName,
        email_sender_email: state.email.senderEmail,
        email_received_at: state.email.receivedAt,
        email_body_text: bodyText,
      }).then(function (r) {
        state.busy = false;
        if (r.data && r.data.ok) {
          state.doneResult = { kind: 'todo', payload: r.data };
          state.stage = 'done';
        } else {
          state.error = (r.data && r.data.error) || 'Could not create that to-do.';
        }
        render();
      }).catch(function () {
        state.busy = false;
        state.error = 'Could not reach Relationships. Please try again.';
        render();
      });
    });
  }

  // ---- Events -------------------------------------------------------

  function bindEvents() {
    bindAssigneeField();
    // Typing only remembers the text (no render, no request); Enter or
    // the Search button runs the search.
    var searchInput = document.getElementById('customer-search-input');
    if (searchInput) {
      searchInput.addEventListener('input', function () { state.searchQuery = searchInput.value; });
      searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); runSearch(searchInput.value); }
      });
    }

    var upSearch = document.getElementById('up-search-input');
    if (upSearch) {
      upSearch.addEventListener('input', function () { state.up.query = upSearch.value; });
      upSearch.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); upRunSearch(upSearch.value); }
      });
    }
    var upFilter = document.getElementById('up-item-filter');
    if (upFilter) {
      upFilter.addEventListener('input', function () { state.up.itemFilter = upFilter.value; render(); });
    }
    root.querySelectorAll('[data-up-attachment-id]').forEach(function (el) {
      el.addEventListener('change', function () {
        state.up.selectedAttachmentIds[el.getAttribute('data-up-attachment-id')] = el.checked;
        render();
      });
    });
    var upFile = document.getElementById('up-file-input');
    if (upFile) {
      upFile.addEventListener('change', function () {
        Array.prototype.forEach.call(upFile.files || [], function (f) {
          var parts = splitFileName(f.name);
          state.up.localFiles.push({ file: f, base: parts.base, ext: parts.ext });
        });
        render();
      });
    }
    // Rename boxes: just remember the text (no re-render while typing).
    root.querySelectorAll('[data-up-rename-att]').forEach(function (el) {
      el.addEventListener('input', function () { state.up.attNames[el.getAttribute('data-up-rename-att')] = el.value; });
    });
    root.querySelectorAll('[data-up-rename-local]').forEach(function (el) {
      el.addEventListener('input', function () {
        var f = state.up.localFiles[Number(el.getAttribute('data-up-rename-local'))];
        if (f) f.base = el.value;
      });
    });
    var upCategory = document.getElementById('up-category');
    if (upCategory) {
      upCategory.addEventListener('change', function () { state.up.category = upCategory.value; });
    }

    root.querySelectorAll('[data-action]').forEach(function (el) {
      el.addEventListener('click', function () {
        var action = el.getAttribute('data-action');
        if (action === 'signin') { openSignInDialog(); }
        else if (action === 'signout') { signOut(); }
        else if (action === 'change-customer') { state.customer = null; state.stage = 'pick-customer'; state.searchResults = []; state.searchedQuery = null; render(); }
        else if (action === 'pick-customer') { pickCustomer({ id: Number(el.getAttribute('data-id')), name: el.getAttribute('data-name') }); }
        else if (action === 'back-to-menu') { state.stage = 'menu'; state.error = null; state.doneResult = null; render(); }
        else if (action === 'goto-upload') { gotoUpload(); }
        else if (action === 'run-customer-search') { runSearch((document.getElementById('customer-search-input') || {}).value || state.searchQuery); }
        else if (action === 'up-run-search') { upRunSearch((document.getElementById('up-search-input') || {}).value || state.up.query); }
        else if (action === 'up-dept') { upSetDept(el.getAttribute('data-dept')); }
        else if (action === 'up-pick-company') { upPickCompany({ id: Number(el.getAttribute('data-id')), name: el.getAttribute('data-name') }); }
        else if (action === 'up-change-company') { state.up.company = null; state.up.item = null; state.up.items = []; state.up.itemsError = null; render(); }
        else if (action === 'up-pick-item') {
          var pickedId = Number(el.getAttribute('data-id'));
          state.up.item = state.up.items.filter(function (i) { return i.id === pickedId; })[0] || null;
          render();
        }
        else if (action === 'up-change-item') { state.up.item = null; state.up.itemFilter = ''; render(); }
        else if (action === 'up-reload-items') { upLoadItems(); }
        else if (action === 'up-remove-local') { state.up.localFiles.splice(Number(el.getAttribute('data-index')), 1); render(); }
        else if (action === 'up-submit') { upSubmit(); }
        else if (action === 'up-again') { upAgain(); }
        else if (action === 'goto-create-meeting') { state.meetingDate = todayYmd(); state.meetingTime = ''; state.meetingNotes = ''; state.stage = 'create-meeting'; render(); }
        else if (action === 'goto-create-todo') { gotoCreateTodo(); }
        else if (action === 'insert-email-text') {
          ensureBodyTextLoaded(function (bodyText) {
            var ta = document.getElementById('meeting-notes');
            if (ta) { ta.value = bodyText; state.meetingNotes = bodyText; }
          });
        }
        else if (action === 'submit-create-meeting') { submitCreateMeeting(); }
        else if (action === 'submit-create-todo') { submitCreateTodo(); }
        else if (action === 'goto-outgrow') { gotoOutgrow(); }
        else if (action === 'outgrow-back') { state.stage = state.outgrowReturnStage || 'menu'; state.error = null; render(); }
        else if (action === 'outgrow-reopen-form') { if (state.outgrowResult) openOutgrowDialog(state.outgrowResult.formstack_url); }
      });
    });
  }

  Office.onReady(function () {
    boot();
  });
})();
