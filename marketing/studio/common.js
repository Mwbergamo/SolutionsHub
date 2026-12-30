/* marketing/studio/common.js -- small helpers shared by the gallery and the editor. */
(function () {
  'use strict';
  var B = window.STUDIO_BRAND, API = window.STUDIO_RENDER.API;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function call(url, opts) {
    return fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {})).then(function (r) {
      if (r.status === 401) { location.href = '/login.php?return_to=' + encodeURIComponent(location.pathname + location.search); return new Promise(function () {}); }
      return r.json().catch(function () { return { ok: false, error: 'The server sent an unexpected reply (' + r.status + ').' }; }).then(function (d) {
        if (d.ok) return d;
        var e = new Error(d.error || 'Something went wrong.'); e.conflict = !!d.conflict; throw e;
      });
    }, function () { throw new Error('Could not reach the server. Check your connection.'); });
  }
  function get(action, q) { return call(API + '?action=' + action + (q ? '&' + new URLSearchParams(q) : '')); }
  function post(action, body) { return call(API + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }); }

  var toastT;
  function toast(msg) {
    var t = document.querySelector('.toast') || document.body.appendChild(Object.assign(document.createElement('div'), { className: 'toast' }));
    t.setAttribute('role', 'status'); t.textContent = msg; t.hidden = false;
    clearTimeout(toastT); toastT = setTimeout(function () { t.hidden = true; }, 4200);
  }
  /** Opens a dialog; returns { el, close }. Clicking outside or Escape closes it. */
  function modal(html, onClose) {
    var back = document.createElement('div'), prev = document.activeElement;
    back.className = 'shade';
    back.innerHTML = '<div class="modal" role="dialog" aria-modal="true">' + html + '</div>';
    document.body.appendChild(back);
    function close() { if (!back.parentNode) return; back.remove(); document.removeEventListener('keydown', key, true); if (prev && prev.focus) prev.focus(); if (onClose) onClose(); }
    function key(e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } }
    document.addEventListener('keydown', key, true);
    back.addEventListener('mousedown', function (e) { if (e.target === back) close(); });
    back.addEventListener('click', function (e) { if (e.target.closest('[data-close]')) close(); });
    var f = back.querySelector('input:not([type=radio]), textarea, select'); if (f) f.focus();
    return { el: back.firstChild, close: close };
  }
  function when(iso) {
    var d = new Date(iso), now = new Date(), t = d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    return d.toDateString() === now.toDateString() ? 'today at ' + t : d.toLocaleDateString([], { month: 'short', day: 'numeric', year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric' }) + ' at ' + t;
  }
  function round(n) { return Math.round(n * 100) / 100; }
  function sizeText(d) {
    if (d.unit === 'px') return Math.round(d.w) + ' x ' + Math.round(d.h) + ' px';
    var k = d.unit === 'mm' ? 25.4 / 72 : 1 / 72; return round(d.w * k) + ' x ' + round(d.h * k) + (d.unit === 'mm' ? ' mm' : ' in');
  }

  /** The size picker used for a new custom design and for resizing. `val` holds the starting size in page units. */
  function sizeFields(val) {
    var k = val.unit === 'px' ? 1 : val.unit === 'mm' ? 25.4 / 72 : 1 / 72;
    return '<div class="three"><label class="field"><span>Width</span><input class="input" id="szW" type="number" min="0" step="any" value="' + round(val.w * k) + '"></label>' +
      '<label class="field"><span>Height</span><input class="input" id="szH" type="number" min="0" step="any" value="' + round(val.h * k) + '"></label>' +
      '<label class="field"><span>Unit</span><select class="input" id="szU">' + [['in', 'inches'], ['mm', 'millimeters'], ['px', 'pixels (screen)']].map(function (u) { return '<option value="' + u[0] + '"' + (u[0] === val.unit ? ' selected' : '') + '>' + u[1] + '</option>'; }).join('') + '</select></label></div>' +
      '<div class="g-row" style="margin-bottom:12px"><button type="button" class="btn small" id="szSwap">Swap width and height</button>' +
      '<label id="szBwrap"' + (val.unit === 'px' ? ' hidden' : '') + '><input type="checkbox" id="szB"' + (val.bleed ? ' checked' : '') + '> Add 1/8 inch bleed for a print shop</label></div><p class="error" id="szErr" hidden></p>';
  }
  function wireSize(el, unit) {
    var q = function (id) { return el.querySelector('#' + id); }, cur = unit;
    q('szSwap').onclick = function () { var a = q('szW').value; q('szW').value = q('szH').value; q('szH').value = a; };
    q('szU').onchange = function () {
      var to = q('szU').value, per = { in: 1, mm: 25.4, px: 96 };
      ['szW', 'szH'].forEach(function (i) { var v = +q(i).value / per[cur] * per[to]; q(i).value = to === 'px' ? Math.round(v) : round(v); });
      cur = to; q('szBwrap').hidden = to === 'px';
    };
    return function read() {
      var u = q('szU').value, k = u === 'px' ? 1 : u === 'mm' ? 72 / 25.4 : 72, w = +q('szW').value * k, h = +q('szH').value * k, err = q('szErr');
      var bad = !(w >= 36 && h >= 36) ? 'That is too small. Use at least ' + (u === 'px' ? '36 pixels' : u === 'mm' ? '13 mm' : 'half an inch') + ' on each side.' : (w > 8640 || h > 8640) ? 'That is too large. The limit is ' + (u === 'px' ? '8640 pixels' : u === 'mm' ? '3048 mm' : '120 inches') + ' on each side.' : '';
      err.hidden = !bad; err.textContent = bad;
      return bad ? null : { id: 'custom', w: w, h: h, unit: u, bleed: u !== 'px' && q('szB').checked ? 9 : 0 };
    };
  }
  window.STUDIO_UI = { esc: esc, call: call, get: get, post: post, toast: toast, modal: modal, when: when, sizeText: sizeText, sizeFields: sizeFields, wireSize: wireSize };
})();
