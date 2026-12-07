// AK Computer - app JS (menu, billing rows, item search)

// ----- top bar: notification bell + avatar dropdowns -----
function topbarDropdown(btnId, panelId) {
  var btn = document.getElementById(btnId), panel = document.getElementById(panelId);
  if (!btn || !panel) return;
  btn.addEventListener('click', function (ev) {
    ev.stopPropagation();
    var willOpen = !panel.classList.contains('show');
    document.querySelectorAll('.bell-panel.show, .avatar-panel.show').forEach(function (p) { p.classList.remove('show'); });
    if (willOpen) panel.classList.add('show');
  });
}
topbarDropdown('bellBtn', 'bellPanel');
topbarDropdown('avatarBtn', 'avatarPanel');
document.addEventListener('click', function () {
  document.querySelectorAll('.bell-panel.show, .avatar-panel.show').forEach(function (p) { p.classList.remove('show'); });
});

// ----- global search: local sidebar-link filter (instant) + backend search
// across parties/items/sales/repairs (debounced) - wired to both the
// desktop top bar box and the mobile sidebar box (Ctrl/Cmd+K focuses
// whichever one is actually visible) -----
function wireGlobalSearch(inputId, resultsId) {
  var inp = document.getElementById(inputId);
  var box = document.getElementById(resultsId);
  if (!inp || !box) return;
  var links = Array.prototype.slice.call(document.querySelectorAll('.sidebar-links a')).map(function (a) {
    return { text: a.textContent.trim(), href: a.getAttribute('href') };
  });
  var debounce = null;
  inp.addEventListener('input', function () {
    var q = inp.value.trim();
    var qLower = q.toLowerCase();
    clearTimeout(debounce);
    if (!q) { box.classList.remove('show'); box.innerHTML = ''; return; }
    var menuMatches = links.filter(function (l) { return l.text.toLowerCase().indexOf(qLower) > -1; }).slice(0, 5);
    var menuHtml = menuMatches.length
      ? '<div class="search-group-label">Menu</div>' + menuMatches.map(function (l) { return '<a href="' + l.href + '">' + l.text + '</a>'; }).join('')
      : '';
    box.innerHTML = menuHtml || '<div class="bell-empty">Searching…</div>';
    box.classList.add('show');
    if (q.length < 2) return;
    debounce = setTimeout(function () {
      fetch('ajax.php?a=global_search&q=' + encodeURIComponent(q)).then(function (r) { return r.json(); }).then(function (d) {
        var extraHtml = (d.groups || []).map(function (g) {
          return '<div class="search-group-label">' + g.label + '</div>' +
            g.items.map(function (it) { return '<a href="' + it.href + '">' + it.label + '</a>'; }).join('');
        }).join('');
        box.innerHTML = (menuHtml + extraHtml) || '<div class="bell-empty">No matches</div>';
      });
    }, 250);
  });
  document.addEventListener('click', function (ev) { if (!ev.target.closest('#' + inputId) && !ev.target.closest('#' + resultsId)) box.classList.remove('show'); });
}
wireGlobalSearch('navSearch', 'navSearchResults');
wireGlobalSearch('sidebarSearch', 'sidebarSearchResults');

// ----- keyboard shortcuts: Ctrl/Cmd+K focuses search (desktop top bar box
// if visible, else the mobile sidebar's search box - opening the sidebar
// for it); Escape closes any open dropdown/sidebar/sheet -----
document.addEventListener('keydown', function (ev) {
  if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') {
    ev.preventDefault();
    var top = document.getElementById('navSearch');
    if (top && top.offsetParent !== null) { top.focus(); return; }
    var side = document.getElementById('sidebarSearch');
    if (side) {
      var sb = document.getElementById('sidebar'), ov = document.getElementById('sidebarOverlay');
      if (sb && ov) { sb.classList.add('open'); ov.classList.add('show'); }
      side.focus();
    }
    return;
  }
  if (ev.key === 'Escape') {
    document.querySelectorAll('.bell-panel.show, .avatar-panel.show, .topbar-search-results.show').forEach(function (p) { p.classList.remove('show'); });
    var sb2 = document.getElementById('sidebar'), ov2 = document.getElementById('sidebarOverlay');
    if (sb2 && sb2.classList.contains('open')) { sb2.classList.remove('open'); ov2.classList.remove('show'); }
    var sheet = document.getElementById('actionSheet'), sheetOv = document.getElementById('sheetOverlay');
    if (sheet && sheet.classList.contains('open')) { sheet.classList.remove('open'); sheetOv.classList.remove('show'); }
  }
});

// ----- saved filters (sales.php / parties.php / reports.php filter bars) -----
function saveCurrentFilter(page) {
  var name = prompt('Name this filter (e.g. "This month" or "Overdue only"):');
  if (!name) return;
  var fd = new FormData();
  fd.append('csrf', CSRF_TOKEN);
  fd.append('page', page);
  fd.append('name', name);
  fd.append('query_string', window.location.search.replace(/^\?/, ''));
  fetch('ajax.php?a=save_filter', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (d) {
    if (d.error) { alert(d.error); return; }
    location.reload();
  });
}
document.addEventListener('click', function (ev) {
  var btn = ev.target.closest('.saved-filter-del');
  if (!btn) return;
  if (!confirm('Delete this saved filter?')) return;
  var fd = new FormData();
  fd.append('csrf', CSRF_TOKEN);
  fd.append('id', btn.dataset.id);
  fetch('ajax.php?a=delete_filter', { method: 'POST', body: fd }).then(function () { location.reload(); });
});

// ----- dark mode toggle (avatar menu) - persisted server-side per user -----
(function () {
  var btn = document.getElementById('themeToggleBtn');
  if (!btn) return;
  var label = document.getElementById('themeToggleLabel');
  var next = { auto: 'dark', dark: 'light', light: 'auto' };
  var labels = { auto: 'Dark Mode', dark: 'Light Mode', light: 'Auto Theme' };
  btn.addEventListener('click', function (ev) {
    ev.stopPropagation();
    var cur = btn.dataset.theme || 'auto';
    var nx = next[cur] || 'auto';
    if (nx === 'auto') document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme', nx);
    btn.dataset.theme = nx;
    if (label) label.textContent = labels[nx];
    var fd = new FormData();
    fd.append('csrf', CSRF_TOKEN);
    fd.append('theme', nx);
    fetch('ajax.php?a=set_theme', { method: 'POST', body: fd });
  });
})();

// ----- sidebar -----
var menuBtn = document.getElementById('menuBtn');
var sidebar = document.getElementById('sidebar');
var overlay = document.getElementById('sidebarOverlay');
if (menuBtn) {
  menuBtn.addEventListener('click', function () {
    sidebar.classList.toggle('open');
    overlay.classList.toggle('show');
  });
  overlay.addEventListener('click', function () {
    sidebar.classList.remove('open');
    overlay.classList.remove('show');
  });
}

// ----- sidebar accordion groups: only ONE stays open -----
// Opening a group slides every other group shut, so the menu never ends up
// with all sections expanded at once. The single open group is remembered.
document.querySelectorAll('.nav-group-head').forEach(function (head) {
  head.addEventListener('click', function () {
    var g = head.parentElement;
    if (!g.classList.contains('open')) {
      document.querySelectorAll('.nav-group.open').forEach(function (x) { if (x !== g) x.classList.remove('open'); });
    }
    g.classList.toggle('open');
    try {
      var open = [];
      document.querySelectorAll('.nav-group.open').forEach(function (x) { open.push(x.dataset.group); });
      localStorage.setItem('navOpen', JSON.stringify(open));
    } catch (e) {}
  });
});
try {
  // restore at most one group, and only when the server didn't already open
  // the current page's own group
  if (!document.querySelector('.nav-group.open')) {
    (JSON.parse(localStorage.getItem('navOpen') || '[]')).slice(0, 1).forEach(function (id) {
      var g = document.querySelector('.nav-group[data-group="' + id + '"]');
      if (g) g.classList.add('open');
    });
  }
} catch (e) {}

// ----- quick action sheet (center + button lives in the footer,
// so bind via delegation - it doesn't exist when this file loads) -----
document.addEventListener('click', function (ev) {
  var sheet = document.getElementById('actionSheet');
  var sheetOverlay = document.getElementById('sheetOverlay');
  if (!sheet) return;
  if (ev.target.closest('#fabBtn')) {
    sheet.classList.toggle('open');
    sheetOverlay.classList.toggle('show');
  } else if (ev.target === sheetOverlay) {
    sheet.classList.remove('open');
    sheetOverlay.classList.remove('show');
  }
});

// ----- generic client-side table filter -----
function tableFilter(inputId, tableId) {
  var inp = document.getElementById(inputId), tbl = document.getElementById(tableId);
  if (!inp || !tbl) return;
  inp.addEventListener('input', function () {
    // word-wise: every typed word must appear somewhere in the row, any order -
    // so "ultra curved" finds "Ultra HD Gaming Monitor 27 inch Curved Display"
    var words = inp.value.toLowerCase().split(/\s+/).filter(Boolean);
    tbl.querySelectorAll('tbody tr').forEach(function (tr) {
      var txt = tr.textContent.toLowerCase();
      tr.style.display = words.every(function (w) { return txt.indexOf(w) > -1; }) ? '' : 'none';
    });
  });
}

// ================= Billing widget =================
// Used by sales / purchases / estimates / returns / tasks.
// Config via initBill({mode:'sale'|'purchase', priceField:'selling_price'|...})

// Barcode-gun feedback: quick high beep = serial accepted, low buzz =
// duplicate/problem - so a stack of boxes can be scanned eyes-free.
function scanBeep(ok) {
  try {
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!scanBeep.ctx) scanBeep.ctx = new AC();
    var c = scanBeep.ctx, o = c.createOscillator(), g = c.createGain();
    o.frequency.value = ok ? 1500 : 260;
    g.gain.value = 0.08;
    o.connect(g); g.connect(c.destination);
    o.start(); o.stop(c.currentTime + (ok ? 0.07 : 0.28));
  } catch (e) {}
}

var Bill = {
  cfg: null, rowN: 0,

  init: function (cfg) {
    this.cfg = cfg;
    var self = this;
    if (window.FormGuard && !Bill._guarded) { Bill._guarded = true; FormGuard.addCheck(function (f) { return Bill.guardItems(f); }); }
    // A barcode gun finishes every scan with an Enter keypress. On a bill
    // form that Enter must never submit the half-entered bill: single-line
    // inputs swallow it (the item search and serial boxes already run their
    // own Enter action), textareas keep it as a newline.
    var host = document.getElementById('billItems');
    var form = host ? host.closest('form') : null;
    if (form && !form.dataset.enterGuard) {
      form.dataset.enterGuard = '1';
      form.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && ev.target.tagName === 'INPUT') ev.preventDefault();
      });
    }
    // Vyapar-style 2-step flow: an "Add Items" button opens a full-screen
    // panel (the "second page") for one item at a time instead of showing
    // every item's fields inline on page 1. Only wired up when the page
    // actually has that panel markup (sales.php) - purchases.php and other
    // Bill.init() callers keep the classic always-inline row list.
    var addPanelBtn = document.getElementById('addItemsBtn');
    if (addPanelBtn) {
      addPanelBtn.addEventListener('click', function () { self.openAddPanel(); });
      var favs = document.getElementById('aipFavs');
      if (favs) favs.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-fav]'); if (!b) return;
        var panel = document.getElementById('addItemPanel');
        var div = document.querySelector('.bill-row[data-n="' + panel.dataset.activeN + '"]');
        if (!div) return;
        if (div.querySelector('.i-id').value) { self.closeAddPanel(false); div = self.openAddPanel(); }
        fetch('ajax.php?a=item_search&q=' + encodeURIComponent(b.dataset.name) + '&loc=' + (self.cfg.locSel ? document.getElementById(self.cfg.locSel).value : '') + '&mode=' + (self.cfg.mode || ''))
          .then(function (r) { return r.json(); })
          .then(function (items) { var it = items.filter(function (x) { return String(x.id) === b.dataset.fav; })[0]; if (it) self.pickItem(div, it); });
      });
      var closeBtn = document.getElementById('aipClose');
      if (closeBtn) closeBtn.addEventListener('click', function () { self.closeAddPanel(true); });
      var saveBtn = document.getElementById('aipSave');
      if (saveBtn) saveBtn.addEventListener('click', function () { self.closeAddPanel(false); });
      var saveNewBtn = document.getElementById('aipSaveNew');
      if (saveNewBtn) saveNewBtn.addEventListener('click', function () { self.closeAddPanel(false); self.openAddPanel(); });
      this.renderSummary();
    } else {
      var addBtn = document.getElementById('addRowBtn');
      if (addBtn) addBtn.addEventListener('click', function () { self.addRow(); });
      this.addRow();
    }
    ['discount', 'paid'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('input', function () { self.totals(); });
    });
    // party picked/changed AFTER items were added? refresh every row's
    // "this customer paid ₹X last time" line
    var partySel = document.getElementById('party_id');
    if (partySel) partySel.addEventListener('change', function () {
      document.querySelectorAll('.bill-row').forEach(function (d) { self.updateLastPrice(d); });
    });
    var pt = document.getElementById('price_type');
    if (pt) pt.addEventListener('change', function () { self.repriceAll(); });
  },

  /** Show a <select> as a row of buttons.
   *
   *  For the two or three choices made on every single bill - the payment
   *  terms, retail or B2B, how it was paid. A dropdown hides the answer until
   *  it is opened and costs two taps to change; these cost one and the answer
   *  is readable from across the counter.
   *
   *  The select is not replaced. It stays in the DOM, it stays the value, and
   *  the chips do nothing but click it, so every prefill, every existing
   *  handler and the form post carry on working untouched. Code that sets the
   *  value without firing a change - and there is some - calls sel.chipSync()
   *  rather than the chips keeping a second copy of the answer that can drift
   *  away from the first.
   *
   *  Used by New Bill; the other document screens can take it as they come. */
  chips: function (selectId) {
    var sel = document.getElementById(selectId);
    if (!sel || sel.classList.contains('chipped')) return;
    var box = document.createElement('div');
    box.className = 'chips';
    var btns = [];
    Array.prototype.forEach.call(sel.options, function (o) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'chip';
      b.textContent = o.textContent;
      b.addEventListener('click', function () {
        if (sel.value === o.value) return;
        sel.value = o.value;
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        sync();
      });
      btns.push(b);
      box.appendChild(b);
    });
    function sync() {
      btns.forEach(function (b, i) {
        b.className = 'chip' + (sel.options[i] && sel.options[i].value === sel.value ? ' on' : '');
      });
    }
    sel.classList.add('chipped');
    sel.parentNode.insertBefore(box, sel.nextSibling);
    sel.addEventListener('change', sync);
    sel.chipSync = sync;
    sync();
  },

  // ----- 2-step "Add Items" panel (page 1 keeps just a summary list) -----
  /** Make an item without leaving the bill, and drop it straight into this
   *  row. Only what a bill needs is asked for: a name, what it sells for,
   *  and - if the person may see costs - what it cost. Everything else about
   *  the item is filled in later on the Items screen. */
  /** A bill with no items is not a bill. Without this the form goes to the
   *  server, the server says "Add at least one item", redirects - and the
   *  customer, the discount and the notes that were typed are all gone. */
  guardItems: function (form) {
    if (!form.querySelector('#billItems')) return null;   // not a bill form
    var rows = form.querySelectorAll('#billItems .bill-row .i-id, .add-item-panel .bill-row .i-id');
    for (var i = 0; i < rows.length; i++) if (rows[i].value) return null;
    var btn = document.getElementById('addItemsBtn') || form.querySelector('#billItems');
    return { el: btn, msg: 'Add at least one item' };
  },

  quickItem: function (div, name) {
    var self = this;
    var res = div.querySelector('.isearch-results');
    if (div.querySelector('.qi-box')) { div.querySelector('.qi-name').focus(); return; }
    res.classList.remove('show');
    var box = document.createElement('div');
    box.className = 'qi-box';
    box.innerHTML =
      '<div class="qi-head">＋ New item</div>' +
      '<input type="text" class="qi-name" placeholder="Item name *">' +
      '<div class="qi-row">' +
        '<input type="number" step="any" min="0" class="qi-sell" placeholder="Selling price Rs ">' +
        (this.cfg.showPurchasePrice || this.cfg.mode === 'purchase'
          ? '<input type="number" step="any" min="0" class="qi-cost" placeholder="Cost price Rs ">' : '') +
        '<input type="text" class="qi-unit" placeholder="units" value="PCS">' +
      '</div>' +
      '<label class="check-inline"><input type="checkbox" class="qi-sn"> A serial-tracked item</label>' +
      '<div class="qi-msg"></div>' +
      '<div class="qi-act">' +
        '<button type="button" class="btn btn-sm qi-save">create it and put it on the bill</button>' +
        '<button type="button" class="btn btn-sm btn-muted qi-cancel">Leave it</button>' +
      '</div>';
    div.querySelector('.isearch-wrap, .i-search').parentNode.appendChild(box);
    var nameInp = box.querySelector('.qi-name');
    nameInp.value = name || '';
    nameInp.focus();
    box.querySelector('.qi-cancel').addEventListener('click', function () { box.remove(); });
    box.querySelector('.qi-save').addEventListener('click', function () {
      var btn = this;
      var msg = box.querySelector('.qi-msg');
      var nm = nameInp.value.trim();
      if (!nm) { msg.textContent = 'Enter the item name.'; nameInp.focus(); return; }
      var fd = new FormData();
      var csrf = document.querySelector('input[name=csrf]');
      if (csrf) fd.append('csrf', csrf.value);
      fd.append('name', nm);
      fd.append('selling_price', (box.querySelector('.qi-sell') || {}).value || 0);
      fd.append('purchase_price', (box.querySelector('.qi-cost') || {}).value || 0);
      fd.append('unit', (box.querySelector('.qi-unit') || {}).value || 'PCS');
      if (box.querySelector('.qi-sn').checked) fd.append('serial_tracked', '1');
      btn.disabled = true; msg.textContent = 'being created…';
      fetch('ajax.php?a=item_add', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          btn.disabled = false;
          if (d.error) { msg.textContent = d.error; return; }
          box.remove();
          self.pickItem(div, d);
        })
        .catch(function () { btn.disabled = false; msg.textContent = 'was not created — please try again.'; });
    });
  },

  openAddPanel: function (div) {
    var panel = document.getElementById('addItemPanel');
    if (!panel) return null;
    if (!div) div = this.addRow();
    div.classList.add('panel-mode');
    document.getElementById('aipBody').insertBefore(div, document.getElementById('aipTotalsBox'));
    panel.classList.add('show');
    panel.dataset.activeN = div.dataset.n;
    document.body.style.overflow = 'hidden';
    this.updatePanelTotal(div);
    div.querySelector('.i-search').focus();
    return div;
  },

  closeAddPanel: function (discardIfEmpty) {
    var panel = document.getElementById('addItemPanel');
    if (!panel) return;
    var div = document.querySelector('.bill-row[data-n="' + panel.dataset.activeN + '"]');
    panel.classList.remove('show');
    document.body.style.overflow = '';
    if (!div) return;
    div.classList.remove('panel-mode');
    if (discardIfEmpty && !div.querySelector('.i-id').value) {
      div.remove();
    } else {
      document.getElementById('billItems').appendChild(div);
    }
    this.renderSummary();
    this.totals();
  },

  updatePanelTotal: function (div) {
    var box = document.getElementById('aipTotalsBox');
    if (!box) return;
    var qty = parseFloat(div.querySelector('.i-qty').value) || 0;
    var price = parseFloat(div.querySelector('.i-price').value) || 0;
    box.querySelector('.aip-sub').textContent = (qty * price - this.lineDisc(div)).toFixed(2);
  },

  renderSummary: function () {
    var list = document.getElementById('billSummaryList');
    if (!list) return;
    var rows = document.querySelectorAll('#billItems .bill-row');
    var self = this;
    if (!rows.length) { list.innerHTML = '<div class="bsum-empty">No items added yet.</div>'; return; }
    list.innerHTML = '';
    rows.forEach(function (div) {
      var name = div.querySelector('.i-search').value || '(item)';
      var qty = parseFloat(div.querySelector('.i-qty').value) || 0;
      var price = parseFloat(div.querySelector('.i-price').value) || 0;
      var unit = div.dataset.unit || '';
      var desc = div.querySelector('.i-desc') ? div.querySelector('.i-desc').value : '';
      var row = document.createElement('div');
      row.className = 'bsum-row';
      row.innerHTML =
        '<div class="bsum-main"><strong></strong><div class="muted">' + qty + ' ' + unit + ' × ₹' + price.toFixed(2) + (desc ? ' · ' + '<span class="bsum-desc"></span>' : '') + '</div></div>' +
        '<div class="bsum-val">₹' + (qty * price - self.lineDisc(div)).toFixed(2) + '</div>' +
        '<button type="button" class="bsum-del" title="Remove">✕</button>';
      row.querySelector('strong').textContent = name;
      if (desc) row.querySelector('.bsum-desc').textContent = desc;
      row.addEventListener('click', function (ev) {
        if (ev.target.classList.contains('bsum-del')) return;
        self.openAddPanel(div);
      });
      row.querySelector('.bsum-del').addEventListener('click', function () {
        div.remove();
        self.renderSummary();
        self.totals();
      });
      list.appendChild(row);
    });
  },

  priceField: function () {
    if (this.cfg.mode === 'purchase') return 'purchase_price';
    var pt = document.getElementById('price_type');
    return (pt && pt.value === 'b2b') ? 'b2b_price' : 'selling_price';
  },

  addRow: function () {
    var n = ++this.rowN, self = this;
    var wrap = document.getElementById('billItems');
    var div = document.createElement('div');
    div.className = 'bill-row';
    div.dataset.n = n;
    var cfFields = (this.cfg.customFields || []).map(function (f) {
      var safeLabel = f.label.replace(/</g, '&lt;');
      return '<div><label>' + safeLabel + '</label><input type="text" class="i-cf" name="cf_' + f.id + '[]" data-label="' + safeLabel.replace(/"/g, '&quot;') + '"></div>';
    }).join('');
    div.innerHTML =
      '<div class="row-line">' +
      '<div class="cell-item isearch-wrap">' +
      '  <label>Item Name</label>' +
      '  <div style="display:flex;gap:4px">' +
      '  <input type="text" class="i-search" placeholder="Type item name..." autocomplete="off" style="flex:1">' +
      ((navigator.mediaDevices && navigator.mediaDevices.getUserMedia) ? '  <button type="button" class="btn btn-sm btn-outline i-scanbtn" title="Scan barcode with camera" style="flex-shrink:0">📷</button>' : '') +
      ((window.SpeechRecognition || window.webkitSpeechRecognition) ? '  <button type="button" class="btn btn-sm btn-outline i-micbtn" title="Say the item (e.g. 2 tempered glass)" style="flex-shrink:0">🎤</button>' : '') +
      '  </div>' +
      '  <input type="hidden" name="item_id[]" class="i-id">' +
      // This row's stable id travels alongside item_id[] so the server can pair
      // each item with ITS OWN serials (serial_sel[n][]). Without it the server
      // guessed by array position, which broke the moment a row was deleted -
      // one item then picked up another item's serial numbers.
      '  <input type="hidden" name="row_n[]" class="i-rown" value="' + n + '">' +
      '  <input type="hidden" name="tax_rate[]" class="i-tax" value="0">' +
      '  <div class="isearch-results"></div>' +
      '</div>' +
      '<div><label>Quantity</label><input type="number" step="any" min="0" name="qty[]" class="i-qty" value="1"></div>' +
      (this.cfg.freeQty ? '<div><label>Free Quantity</label><input type="number" step="any" min="0" name="free_qty[]" class="i-freeq" value="0" title="Free quantity (scheme)"></div>' : '') +
      '<div><label>Rate (Price/Unit)</label><input type="number" step="any" min="0" name="price[]" class="i-price" value="0"></div>' +
      // Per-line stock location (godown vs shop): only on sale bills and only
      // when the shop has more than one location (cfg.locations is emptied
      // server-side for location-locked users). Defaults to the bill's own
      // location so nothing changes unless the staff picks another godown.
      (this.cfg.mode === 'sale' && (this.cfg.locations || []).length > 1 ?
      '<div><label>Stock From</label><select name="line_loc[]" class="i-loc">' +
      this.cfg.locations.map(function (l) {
        var defLoc = (document.getElementById('location_id') || {value: 0}).value;
        return '<option value="' + l.id + '"' + (String(l.id) === String(defLoc) ? ' selected' : '') + '>' +
               String(l.name).replace(/</g, '&lt;') + '</option>';
      }).join('') + '</select></div>' : '') +
      // Outside-job cost, SERVICE items only (shown by pickItem): e.g. an
      // outsourced printer repair's ₹850 goes here, so profit reports charge
      // that cost to THIS bill only - other bills of the service stay at 0.
      (this.cfg.mode === 'sale' ?
      '<div class="i-cost-wrap" style="display:none"><label>Cost <small class="muted">(outside cost)</small></label>' +
      '<input type="number" step="any" min="0" name="line_cost[]" class="i-cost" value="0" title="Your real cost for this work (only if there is one)"></div>' : '') +
      (this.cfg.lineDisc ?
      '<div><label>Disc</label><div style="display:flex;gap:4px">' +
      '<input type="number" step="any" min="0" name="ldisc[]" class="i-ldisc" value="0" style="flex:1;min-width:56px" title="Discount for this item">' +
      '<select name="ldisc_t[]" class="i-ldisct" style="width:52px;flex-shrink:0"><option value="amount">\u20b9</option><option value="percent">%</option></select>' +
      '</div></div>' : '') +
      (this.cfg.mode === 'purchase'
        // purchase: type the bill's line amount and the rate per unit is worked out (6606.30 for 610 m -> 10.83)
        ? '<div class="i-total-wrap"><label>Total <span class="muted" style="font-weight:normal">(type it → rate fills)</span></label><input type="text" class="i-total" value="0.00" inputmode="decimal"></div>'
        : '<div class="i-total-wrap"><label>Total</label><input type="text" class="i-total" value="0.00" readonly tabindex="-1"></div>') +
      '<div><button type="button" class="row-del" title="Remove">✕</button></div>' +
      '</div>' +
      '<div class="i-extra"></div>' +
      '<div class="muted i-stockinfo"></div>' +
      '<div class="i-lastprice" style="color:var(--ok);font-weight:600;font-size:13px"></div>' +
      (this.cfg.mode === 'sale' ? '<div><label>Description</label><input type="text" class="i-desc" name="description[]" placeholder="Optional note for this item"></div>' : '') +
      // a salon: who did this service (kept on the bill line, for their commission)
      (this.cfg.mode === 'sale' && this.cfg.biz && this.cfg.biz.staff ?
      '<div class="i-staff-wrap" style="display:none"><label>Done by</label><select name="line_staff[]" class="i-staff"><option value="">—</option>' +
      this.cfg.biz.staff.map(function (u) { return '<option value="' + u.id + '">' + String(u.name).replace(/</g, '&lt;') + '</option>'; }).join('') +
      '</select></div>' : '') +
      (this.cfg.mode === 'sale' && cfFields ? '<div class="cf-section"><h4>Custom Fields</h4>' + cfFields + '</div>' : '');
    wrap.appendChild(div);

    div.querySelector('.row-del').addEventListener('click', function () {
      div.remove(); self.totals();
    });
    ['.i-qty', '.i-price', '.i-ldisc'].forEach(function (sel) {
      var el = div.querySelector(sel);
      if (el) el.addEventListener('input', function () { self.rowTotal(div); });
    });
    var ldtSel = div.querySelector('.i-ldisct');
    if (ldtSel) ldtSel.addEventListener('change', function () { self.rowTotal(div); });
    var totInp = div.querySelector('.i-total');
    if (totInp && !totInp.readOnly) {
      totInp.addEventListener('input', function () {
        var qty = parseFloat(div.querySelector('.i-qty').value) || 0, tot = parseFloat(totInp.value);
        if (qty <= 0 || isNaN(tot)) return;
        // rate kept to paise like every bill; the line then shows qty × rate (may differ by a few paise)
        var ld = div.querySelector('.i-ldisc'), dv = ld ? (parseFloat(ld.value) || 0) : 0, pct = ld && (div.querySelector('.i-ldisct') || {}).value === 'percent';
        var gross = pct ? (dv < 100 ? tot / (1 - dv / 100) : tot) : tot + dv;   // undo the line discount, % or ₹
        div.querySelector('.i-price').value = (gross / qty).toFixed(2);
        self.totals();
      });
      totInp.addEventListener('change', function () { self.rowTotal(div); });
    }
    var descInp = div.querySelector('.i-desc');
    if (descInp) descInp.addEventListener('input', function () { self.renderSummary(); });
    this.attachSearch(div);
    var scanBtn = div.querySelector('.i-scanbtn');
    if (scanBtn) scanBtn.addEventListener('click', function () { self.scanBarcode(div.querySelector('.i-search')); });
    var micBtn = div.querySelector('.i-micbtn');
    if (micBtn) micBtn.addEventListener('click', function () { self.voiceItem(div, micBtn); });
    return div;
  },

  attachSearch: function (div) {
    var self = this;
    var inp = div.querySelector('.i-search');
    var res = div.querySelector('.isearch-results');
    var t = null;
    // barcode scanner sends Enter - don't submit the form, just search
    inp.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); }
    });
    inp.addEventListener('input', function () {
      div.querySelector('.i-id').value = '';
      clearTimeout(t);
      var qy = inp.value.trim();
      if (qy.length < 1) { res.classList.remove('show'); return; }
      t = setTimeout(function () {
        var partySel = document.getElementById('party_id');
        fetch('ajax.php?a=item_search&q=' + encodeURIComponent(qy) + '&loc=' + (self.cfg.locSel ? document.getElementById(self.cfg.locSel).value : '') +
              '&mode=' + (self.cfg.mode || '') +
              (partySel && partySel.value > 0 ? '&party=' + partySel.value : ''))
          .then(function (r) { return r.json(); })
          .then(function (items) {
            // spoken ("2 tempered glass"): take the best match and the quantity said
            if (div.dataset.voicePick && items.length) {
              var vq = parseFloat(div.dataset.voiceQty) || 0;
              delete div.dataset.voicePick; delete div.dataset.voiceQty;
              self.pickItem(div, items[0]);
              if (vq > 0) { var qi = div.querySelector('.i-qty'); qi.value = vq; qi.dispatchEvent(new Event('input')); }
              return;
            }
            // barcode scan: exact barcode match -> auto-pick instantly
            if (items.length === 1 && items[0].barcode && items[0].barcode === qy) {
              self.pickItem(div, items[0]);
              return;
            }
            res.innerHTML = '';
            items.forEach(function (it) {
              var d = document.createElement('div');
              d.className = 'ir';
              d.innerHTML = '<strong>' + it.name + '</strong><small>' + (it.item_type === 'service' ? 'Service' : 'Stock: ' + it.stock) +
                ' | Retail: ' + it.selling_price + ' | B2B: ' + it.b2b_price +
                (self.cfg.showPurchasePrice ? ' | Purchase: ' + it.purchase_price : '') +
                (it.serial_tracked == 1 ? ' | Serial-tracked' : '') +
                (it.last_price ? '<br>👤 Last to this customer: Rs ' + it.last_price + ' (' + it.last_date + ')' : '') + '</small>';
              d.addEventListener('click', function () { self.pickItem(div, it); });
              res.appendChild(d);
            });
            // "નવી આઇટમ" - made RIGHT HERE, on this screen.
            //
            // This used to open items.php in another tab. On a phone that
            // meant leaving a half-written bill behind, and coming back to
            // find it gone. A bill must never be the price of adding an item,
            // so the item is created without the page moving at all.
            var addNew = document.createElement('div');
            addNew.className = 'ir';
            addNew.innerHTML = '<strong style="color:var(--primary)">＋ Create a new item</strong>' +
                               '<small>"' + qy + '" create an item by that name right here — the bill stays open</small>';
            addNew.addEventListener('click', function () { self.quickItem(div, qy); });
            res.appendChild(addNew);
            res.classList.add('show');
          });
      }, 250);
    });
    document.addEventListener('click', function (ev) {
      if (!div.contains(ev.target)) res.classList.remove('show');
    });
  },

  // Camera barcode scan - uses the browser's native BarcodeDetector (Chrome/
  // Android has it built in), no external library needed. Detected code is
  // typed into the item search box, which already auto-picks on an exact
  // barcode match (see attachSearch above) - same path a USB scanner uses.
  // Camera scanner. Single-shot by default (fills the input, closes).
  // With onCode: CONTINUOUS serial mode - every code detected is handed to
  // onCode (add to bill / textarea), the overlay stays open so a whole
  // stack of boxes can be scanned one after another; the same code within
  // 2.5s is ignored (camera seeing the same label across frames).
  // The phone's own barcode reader where it has one (Android Chrome); on an
  // iPhone, which has none, the ZXing library is loaded once and used the
  // same way - so the 📷 button works on every phone.
  barcodeDetector: function () {
    if ('BarcodeDetector' in window) return new BarcodeDetector();
    var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true }), reader = null;
    var ready = window.ZXing ? Promise.resolve() : new Promise(function (ok, bad) {
      var sc = document.createElement('script'); sc.src = 'https://cdn.jsdelivr.net/npm/@zxing/library@0.21.3/umd/index.min.js';
      sc.onload = ok; sc.onerror = bad; document.head.appendChild(sc);
    });
    return { detect: function (video) {
      return ready.then(function () {
        if (!video.videoWidth) return [];
        if (!reader) reader = new ZXing.MultiFormatReader();
        canvas.width = video.videoWidth; canvas.height = video.videoHeight;
        ctx.drawImage(video, 0, 0);
        try { return [{ rawValue: reader.decode(new ZXing.BinaryBitmap(new ZXing.HybridBinarizer(new ZXing.HTMLCanvasElementLuminanceSource(canvas)))).getText() }]; }
        catch (e) { return []; }
      });
    } };
  },

  scanBarcode: function (inp, onCode) {
    var overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;background:#000;z-index:9999;display:flex;flex-direction:column;align-items:center;justify-content:center';
    var video = document.createElement('video');
    video.setAttribute('playsinline', '');
    video.style.cssText = 'max-width:100%;max-height:80vh';
    var closeBtn = document.createElement('button');
    closeBtn.textContent = onCode ? '✅ Done / Close' : '✕ Close';
    closeBtn.type = 'button';
    closeBtn.className = 'btn btn-danger';
    closeBtn.style.cssText = 'margin-top:14px';
    var hint = document.createElement('div');
    hint.textContent = onCode ? 'Hold the serial barcode or QR up to the camera — scan them one after another' : 'Hold the barcode in front of the camera...';
    hint.style.cssText = 'color:#fff;margin:0 12px 10px;font-size:14px;text-align:center';
    var count = 0;
    overlay.appendChild(hint);
    overlay.appendChild(video);
    overlay.appendChild(closeBtn);
    document.body.appendChild(overlay);

    var stream = null, stopped = false, lastVal = '', lastT = 0;
    function stop() {
      stopped = true;
      if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
      overlay.remove();
    }
    closeBtn.addEventListener('click', stop);

    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (s) {
      stream = s;
      video.srcObject = s;
      video.play();
      var detector = Bill.barcodeDetector();
      function tick() {
        if (stopped) return;
        detector.detect(video).then(function (codes) {
          if (codes.length > 0) {
            var val = codes[0].rawValue;
            if (onCode) {
              var now = Date.now();
              if (val !== lastVal || now - lastT > 2500) {
                lastVal = val; lastT = now; count++;
                onCode(val);
                hint.textContent = '✔ ' + val + '  (' + count + ' scanned) — show the next one, press Done when finished';
                hint.style.color = '#4ade80';
              }
              setTimeout(function () { if (!stopped) requestAnimationFrame(tick); }, 700);
            } else {
              stop();
              inp.value = val;
              inp.dispatchEvent(new Event('input'));
            }
          } else if (!stopped) {
            requestAnimationFrame(tick);
          }
        }).catch(function () { if (!stopped) requestAnimationFrame(tick); });
      }
      requestAnimationFrame(tick);
    }).catch(function () {
      hint.textContent = 'Could not access camera - check permissions.';
      hint.style.color = '#f87171';
    });
  },

  pickItem: function (div, it) {
    var self = this;
    div.querySelector('.i-search').value = it.name;
    div.querySelector('.i-id').value = it.id;
    div.querySelector('.i-tax').value = it.tax_rate;
    div.querySelector('.i-price').value = it[this.priceField()] || 0;
    div.querySelector('.isearch-results').classList.remove('show');
    div.dataset.serialTracked = it.serial_tracked;
    div.dataset.stock = it.stock;
    div.dataset.cost = it.purchase_price || 0;
    div.dataset.unit = it.unit || '';
    div.querySelector('.i-stockinfo').textContent =
      (it.item_type !== 'service' && (this.cfg.mode === 'sale' || this.cfg.mode === 'staff')) ? 'Available: ' + it.stock + ' ' + it.unit : '';
    var costWrap = div.querySelector('.i-cost-wrap');
    if (costWrap) costWrap.style.display = it.item_type === 'service' ? '' : 'none';
    this.updateLastPrice(div);
    if (div.classList.contains('panel-mode')) this.updatePanelTotal(div);

    var extra = div.querySelector('.i-extra');
    extra.innerHTML = '';
    if (it.serial_tracked == 1 && this.cfg.serials) {
      // pickStock: choose from the serials ALREADY on the shelf instead of
      // typing new ones. A purchase RETURN is sending our own pieces back to
      // the supplier, so the question is "which of ours goes back" - the same
      // list and the same tick-boxes as selling one.
      if (this.cfg.mode === 'purchase' && !this.cfg.pickStock) {
        extra.innerHTML = '<label class="mt">' + ((this.cfg.biz || {}).serialLabel === 'IMEI' ? 'IMEI numbers (15 digits each' : 'Serial numbers (') + 'one per line, count = qty) — 🔫 barcode gun works: scan, scan, scan</label>' +
          '<textarea name="serials[]" rows="2" placeholder="SN001\nSN002"></textarea>' +
          ((navigator.mediaDevices && navigator.mediaDevices.getUserMedia) ? '<button type="button" class="btn btn-sm btn-outline pu-cam" style="margin-top:6px">📷 Scan serials with the phone camera</button>' : '');
        div.dataset.hasSerialBox = '1';
        this.wireSerialQtySync(div);
        var puCam = extra.querySelector('.pu-cam');
        if (puCam) puCam.addEventListener('click', function () {
          var ta2 = extra.querySelector('textarea');
          self.scanBarcode(ta2, function (val) {
            // append as a completed line -> qty sync + double-scan dedupe + beep
            ta2.value = (ta2.value && !/[\r\n]$/.test(ta2.value) ? ta2.value + '\n' : ta2.value) + val + '\n';
            ta2.dispatchEvent(new Event('input'));
          });
        });
        // serial-tracked item picked -> cursor straight into the serial box
        // so the barcode gun can start scanning units immediately
        extra.querySelector('textarea').focus();
      } else if (this.cfg.mode === 'sale' || this.cfg.pickStock) {
        // Vyapar-style serial picker: scan/type + Add, checkbox list, counter.
        // When editing a bill (cfg.editSaleId set), the fetch also returns
        // this item's serials already on THIS bill, and any serials passed
        // via div.dataset.preSerials come back pre-checked - so editing a
        // bill shows its current serials and lets you swap/fix them.
        var loc = this.cfg.locSel ? document.getElementById(this.cfg.locSel).value : '';
        var n = div.dataset.n;
        var saleIdQ = this.cfg.editSaleId ? '&sale_id=' + this.cfg.editSaleId : '';
        var pre = div.dataset.preSerials ? JSON.parse(div.dataset.preSerials) : [];
        // A return screen asks which piece is COMING BACK, so it lists the
        // serials that were sold rather than the ones in stock, and shows the
        // bill each went out on.
        var isRet = !!this.cfg.returnMode;
        if (isRet) saleIdQ = this.cfg.returnSaleId ? '&sale_id=' + this.cfg.returnSaleId : '';
        fetch('ajax.php?a=serials&item_id=' + it.id + '&loc=' + loc + saleIdQ + (isRet ? '&mode=return' : ''))
          .then(function (r) { return r.json(); })
          .then(function (sns) {
            var boxes = sns.map(function (s) {
              var sn = isRet ? s.serial_no : s;
              var note = (isRet && s.note) ? ' <span class="muted">— ' + s.note + '</span>' : '';
              var checked = pre.indexOf(sn) !== -1 ? ' checked' : '';
              return '<label class="sp-row"><input type="checkbox" name="serial_sel[' + n + '][]" value="' + sn + '"' + checked + '> ' + sn + note + '</label>';
            }).join('');
            extra.innerHTML =
              '<div class="serial-pick mt">' +
              '<label>' + (isRet ? 'Which serial came back?'
                          : (self.cfg.pickStock ? 'Which serial is going back to the supplier?' : 'Select ' + ((self.cfg.biz || {}).serialLabel || 'Serial No.'))) +
              ' <span class="sp-count badge badge-warn">0 / ' + (parseFloat(div.querySelector('.i-qty').value) || 1) + ' entered</span></label>' +
              '<div class="sp-scan"><input type="text" class="sp-inp" placeholder="Type / scan serial no.">' +
              '<button type="button" class="btn btn-sm sp-add">Add</button>' +
              ((navigator.mediaDevices && navigator.mediaDevices.getUserMedia) ? '<button type="button" class="btn btn-sm btn-outline sp-cam" title="Scan with the phone camera">📷</button>' : '') + '</div>' +
              '<div class="sp-list">' + (boxes || '<span class="muted">' +
                (isRet ? 'No sold serial was found for this item — you can type one below'
                       : (self.cfg.pickStock ? 'No serial of this item is in stock at this location'
                                             : 'No serials in stock (advance billing will proceed)')) + '</span>') + '</div>' +
              '</div>';
            function updCount() {
              var c = extra.querySelectorAll('input[type=checkbox]:checked').length;
              // For a serial-tracked item the number of serials picked IS the
              // quantity - each serial is one physical unit. So auto-sync qty
              // to the serial count (4 serials picked => qty becomes 4) instead
              // of forcing the user to also correct the qty box by hand.
              var qtyInp = div.querySelector('.i-qty');
              if (c > 0 && (parseFloat(qtyInp.value) || 0) !== c) {
                qtyInp.value = c;
                self.rowTotal(div);
                self.renderSummary();
              }
              var need = parseFloat(qtyInp.value) || 0;
              var el = extra.querySelector('.sp-count');
              el.textContent = c + ' / ' + need + ' entered';
              el.className = 'sp-count badge ' + (c == need ? 'badge-ok' : 'badge-warn');
            }
            updCount();
            extra.addEventListener('change', updCount);
            div.querySelector('.i-qty').addEventListener('input', updCount);
            var spInp = extra.querySelector('.sp-inp');
            spInp.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); extra.querySelector('.sp-add').click(); } });
            // serial-tracked item picked -> next step is scanning serials, so
            // put the cursor straight where the barcode gun will type
            spInp.focus();
            var spCam = extra.querySelector('.sp-cam');
            if (spCam) spCam.addEventListener('click', function () {
              // continuous mode: each camera detection goes through the same
              // Add path (tick in-stock serial / advance-billing confirm)
              self.scanBarcode(spInp, function (val) {
                spInp.value = val;
                extra.querySelector('.sp-add').click();
              });
            });
            extra.querySelector('.sp-add').addEventListener('click', function () {
              var v = spInp.value.trim();
              if (!v) return;
              var found = false, wasDup = false;
              extra.querySelectorAll('input[type=checkbox]').forEach(function (cb) {
                if (cb.value.toLowerCase() === v.toLowerCase()) {
                  if (cb.checked) wasDup = true; // same unit scanned twice
                  cb.checked = true; found = true;
                }
              });
              if (wasDup) { scanBeep(false); spInp.value = ''; spInp.focus(); updCount(); return; }
              if (found) scanBeep(true);
              if (!found) {
                // Advance billing: the unit is physically here but its purchase
                // bill hasn't been entered yet. Accept the typed serial as a NEW
                // one (marked so) - the server records it sold to this bill, and
                // the later purchase entry reconciles it automatically.
                if (!confirm('Serial "' + v + '" is not in stock.\n\nSell it anyway (advance billing - purchase bill will come later)?')) { spInp.value = ''; spInp.focus(); return; }
                var lbl = document.createElement('label');
                lbl.className = 'sp-row';
                lbl.innerHTML = '<input type="checkbox" name="serial_sel[' + n + '][]" checked> ';
                lbl.querySelector('input').value = v;
                lbl.appendChild(document.createTextNode(v + ' '));
                var b = document.createElement('span'); b.className = 'badge badge-warn'; b.textContent = 'new';
                lbl.appendChild(b);
                extra.querySelector('.sp-list').appendChild(lbl);
                scanBeep(true);
              }
              spInp.value = '';
              spInp.focus();
              updCount();
            });
          });
      }
    }
    if (!div.dataset.hasSerialBox) {
      // Keep the hidden empty serials[] placeholder aligned with the rows, so
      // the server can match serials to items by position.
      //
      // ONLY when this screen actually collects per-row serials. Without that
      // check the placeholder was injected on every purchase-mode screen, and
      // on Purchase Return - which has one plain "serials" textarea of its own
      // - PHP merged the two names into an array. That page crashed on every
      // save (preg_split on an array) and the typed serial numbers were thrown
      // away before they ever reached the server.
      if (this.cfg.mode === 'purchase' && this.cfg.serials) {
        extra.innerHTML = '<input type="hidden" name="serials[]" value="">';
      }
    }
    this.bizTools(div, it);
    this.rowTotal(div);
  },

  // ---- the kind of business (includes/biz.php sends cfg.biz) ----------------
  // Small helpers under a picked item, only where the shop switched them on:
  //   weight    - loose goods in kg / ltr: 250g, 500g, 1kg chips and grams
  //   measure   - sq ft / ft items: length x width (or x pieces) becomes qty
  //   shade     - the note box asks for the shade / colour code
  //   jewel     - weight, purity, making %: today's rate becomes the price
  //   boxes     - "boxes" for an item packed N to a box
  //   slabs     - a lower price from a quantity up, applied as qty changes
  //   staff     - who did a service (salon); its <select> sits in addRow
  // Every one only fills the ordinary qty / price / description boxes, so the
  // bill is saved and checked exactly as any other bill.
  // 🎤 voice billing: "2 tempered glass" / "બે ટેમ્પર્ડ ગ્લાસ" -> search, best match, quantity.
  // Only fills the line; the person still sees it and presses Save.
  voiceItem: function (div, btn) {
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition; if (!SR) return;
    var r = new SR(), L = document.documentElement.lang;
    r.lang = L === 'gu' ? 'gu-IN' : (L === 'hi' ? 'hi-IN' : 'en-IN'); r.interimResults = false; r.maxAlternatives = 1;
    btn.textContent = '🔴';
    r.onend = function () { btn.textContent = '🎤'; };
    r.onresult = function (ev) {
      var p = Bill.voiceParse(ev.results[0][0].transcript), inp = div.querySelector('.i-search');
      if (!p.text) return;
      div.dataset.voicePick = '1'; div.dataset.voiceQty = p.qty || '';
      inp.value = p.text; inp.dispatchEvent(new Event('input'));
    };
    r.start();
  },
  voiceParse: function (said) {
    var t = String(said || '').trim().toLowerCase()
      .replace(/[૦-૯]/g, function (d) { return '૦૧૨૩૪૫૬૭૮૯'.indexOf(d); })
      .replace(/[०-९]/g, function (d) { return '०१२३४५६७८९'.indexOf(d); });
    var words = { one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9, ten: 10,
      'એક': 1, 'બે': 2, 'ત્રણ': 3, 'ચાર': 4, 'પાંચ': 5, 'છ': 6, 'સાત': 7, 'આઠ': 8, 'નવ': 9, 'દસ': 10,
      'एक': 1, 'दो': 2, 'तीन': 3, 'चार': 4, 'पांच': 5, 'पाँच': 5, 'छह': 6, 'छः': 6, 'सात': 7, 'आठ': 8, 'नौ': 9, 'दस': 10 };
    var m = /^(\d+(?:\.\d+)?)\s+(.+)$/.exec(t), qty = 0, text = t;
    if (m) { qty = parseFloat(m[1]); text = m[2]; }
    else { var first = t.split(/\s+/)[0]; if (words[first]) { qty = words[first]; text = t.slice(first.length).trim(); } }
    return { qty: qty, text: text.replace(/\b(pieces?|pcs|nos?|નંગ|पीस)\b/g, '').trim() };
  },

  // ⚖️ Read a weighing scale on a USB / serial cable (Chrome or Edge on a
  // computer). Most counter scales send their reading as text, e.g.
  // "ST,GS,  1.250kg" - the last steady number is taken, in kg.
  _scalePort: null,
  readScale: function () {
    var self = this;
    var open = self._scalePort ? Promise.resolve(self._scalePort)
      : navigator.serial.requestPort().then(function (p) { return p.open({ baudRate: +(localStorage.getItem('scaleBaud') || 9600) }).then(function () { return (self._scalePort = p); }); });
    return open.then(function (port) {
      var reader = port.readable.getReader(), dec = new TextDecoder(), buf = '', until = Date.now() + 2500;
      var pump = function () {
        return reader.read().then(function (r) {
          if (r.value) buf += dec.decode(r.value);
          var nums = buf.match(/(\d+(?:\.\d+)?)\s*(kg|g)?/gi) || [];
          if ((nums.length >= 2 || r.done || Date.now() > until) && nums.length) {
            reader.cancel().catch(function () {}); reader.releaseLock();
            var m = /(\d+(?:\.\d+)?)\s*(kg|g)?/i.exec(nums[nums.length - 1]);
            var v = parseFloat(m[1]); return (m[2] || '').toLowerCase() === 'g' ? v / 1000 : v;
          }
          if (Date.now() > until) { reader.releaseLock(); throw new Error('no reading from the scale'); }
          return pump();
        });
      };
      return pump();
    });
  },

  bizTools: function (div, it) {
    var b = this.cfg.biz || {}, self = this;
    var old = div.querySelector('.i-biz'); if (old) old.remove();
    var unit = String(it.unit || '').toLowerCase().replace(/\s+/g, '');
    var box = document.createElement('div');
    box.className = 'i-biz';
    var qty = div.querySelector('.i-qty'), price = div.querySelector('.i-price'), desc = div.querySelector('.i-desc');
    var setQty = function (v) { qty.value = Math.round(v * 1000) / 1000; qty.dispatchEvent(new Event('input')); };
    var html = '';
    if (b.weight && /^(kg|g|gm|gram|grams|ltr|l|litre|ml)$/.test(unit)) {
      var liquid = /^(ltr|l|litre|ml)$/.test(unit), small = /^(g|gm|gram|grams|ml)$/.test(unit);
      var chips = liquid ? [[200, '200ml'], [500, '500ml'], [1000, '1L'], [2000, '2L'], [5000, '5L']]
                         : [[100, '100g'], [250, '250g'], [500, '500g'], [1000, '1kg'], [2000, '2kg'], [5000, '5kg']];
      html += '<div class="biz-line">⚖️ ' + chips.map(function (c) { return '<button type="button" class="chip biz-w" data-g="' + c[0] + '">' + c[1] + '</button>'; }).join('') +
              ' <input type="number" class="biz-g" min="0" step="any" placeholder="' + (liquid ? 'ml' : 'grams') + '" style="width:80px">' +
              (('serial' in navigator) && !liquid ? ' <button type="button" class="chip biz-scale" title="Read the weighing scale">⚖️ Scale</button>' : '') + '</div>';
      box.dataset.small = small ? '1' : '';
    }
    if (b.measure && /^(sqft|sq\.?ft|sqm|ft|rft|mtr|m|meter|metre)$/.test(unit)) {
      var area = /^(sqft|sq\.?ft|sqm)$/.test(unit);
      html += '<div class="biz-line">📐 <input type="number" class="biz-l" min="0" step="any" placeholder="length" style="width:76px"> × ' +
              '<input type="number" class="biz-wd" min="0" step="any" placeholder="' + (area ? 'width' : 'pieces') + '" style="width:76px"> = <b class="biz-m">0</b> ' + it.unit + '</div>';
    }
    if (b.jewel && /^(g|gm|gram|grams)$/.test(unit)) {
      var opts = Object.keys(b.jewel).map(function (k) { return '<option value="' + k + '">' + k + (b.jewel[k] ? ' ₹' + b.jewel[k] + '/g' : ' (set rate)') + '</option>'; }).join('');
      html += '<div class="biz-line">💍 <input type="number" class="biz-jw" min="0" step="0.001" placeholder="weight g" style="width:86px"> ' +
              '<select class="biz-jp">' + opts + '</select> making <input type="number" class="biz-jm" min="0" step="any" value="12" style="width:56px">%</div>';
    }
    if ((b.boxes || b.slabs) && (it.box_qty > 0 || (it.slabs || []).length)) {
      if (it.box_qty > 0) html += '<div class="biz-line">📦 <input type="number" class="biz-box" min="0" step="1" placeholder="boxes" style="width:76px"> boxes × ' + it.box_qty + '</div>';
      if ((it.slabs || []).length) html += '<div class="biz-line muted" style="font-size:12px">Price breaks: ' +
        it.slabs.map(function (sl) { return sl[0] + '+ → ₹' + sl[1]; }).join(' · ') + '</div>';
      div.dataset.basePrice = price.value; div.dataset.slabs = JSON.stringify(it.slabs || []);
    }
    if (b.shade && desc) desc.placeholder = 'Shade / colour code';
    var st = div.querySelector('.i-staff-wrap');
    if (st) st.style.display = it.item_type === 'service' ? '' : 'none';
    if (!html) return;
    box.innerHTML = html;
    div.querySelector('.i-extra').after(box);
    box.querySelectorAll('.biz-w').forEach(function (btn) {
      btn.addEventListener('click', function () { var g = +btn.dataset.g; setQty(box.dataset.small ? g : g / 1000); });
    });
    var sc = box.querySelector('.biz-scale');
    if (sc) sc.addEventListener('click', function () {
      sc.textContent = '⏳';
      Bill.readScale().then(function (kg) { sc.textContent = '⚖️ Scale'; if (kg > 0) setQty(box.dataset.small ? kg * 1000 : kg); })
        .catch(function (e) { sc.textContent = '⚖️ Scale'; alert('Could not read the scale: ' + (e.message || e)); });
    });
    var gIn = box.querySelector('.biz-g');
    if (gIn) gIn.addEventListener('input', function () { var g = parseFloat(gIn.value) || 0; setQty(box.dataset.small ? g : g / 1000); });
    var L = box.querySelector('.biz-l'), W = box.querySelector('.biz-wd');
    if (L) [L, W].forEach(function (el) { el.addEventListener('input', function () {
      var v = (parseFloat(L.value) || 0) * (parseFloat(W.value) || 0);
      box.querySelector('.biz-m').textContent = Math.round(v * 100) / 100; setQty(v);
    }); });
    var jw = box.querySelector('.biz-jw');
    if (jw) {
      var jcalc = function () {
        var w = parseFloat(jw.value) || 0, pur = box.querySelector('.biz-jp').value, mk = parseFloat(box.querySelector('.biz-jm').value) || 0;
        var rate = b.jewel[pur] || 0;
        setQty(w);
        price.value = Math.round(rate * (1 + mk / 100) * 100) / 100; price.dispatchEvent(new Event('input'));
        if (desc) { desc.value = pur + ' · ' + w + ' g · rate ₹' + rate + '/g · making ' + mk + '%'; desc.dispatchEvent(new Event('input')); }
      };
      box.querySelectorAll('.biz-jw, .biz-jp, .biz-jm').forEach(function (el) { el.addEventListener('input', jcalc); el.addEventListener('change', jcalc); });
    }
    var bx = box.querySelector('.biz-box');
    if (bx) bx.addEventListener('input', function () { setQty((parseFloat(bx.value) || 0) * it.box_qty); });
    if (div.dataset.slabs && div.dataset.slabs !== '[]' && !div.dataset.slabWired) {
      div.dataset.slabWired = '1';
      price.addEventListener('input', function (e) { if (e.isTrusted) div.dataset.priceManual = '1'; });
      qty.addEventListener('input', function () {
        if (div.dataset.priceManual) return;     // a price typed by hand is never overwritten
        var q = parseFloat(qty.value) || 0, p = parseFloat(div.dataset.basePrice) || 0;
        JSON.parse(div.dataset.slabs).forEach(function (sl) { if (q + 1e-9 >= sl[0]) p = sl[1]; });
        price.value = p; self.rowTotal(div);
      });
    }
  },

  repriceAll: function () {
    // price type changed - just recalc totals (prices already typed stay)
    this.totals();
  },

  // "This customer paid ₹X last time" - shown PERSISTENTLY under the item
  // once picked (not just in the search dropdown), and refreshed for every
  // row when the party changes, so it works whichever order party/items
  // get filled in.
  updateLastPrice: function (div) {
    if (this.cfg.mode !== 'sale') return;
    var lp = div.querySelector('.i-lastprice');
    if (!lp) return;
    var partySel = document.getElementById('party_id');
    var itemId = div.querySelector('.i-id').value;
    if (!partySel || !(partySel.value > 0) || !itemId) { lp.textContent = ''; return; }
    fetch('ajax.php?a=last_price&item_id=' + itemId + '&party=' + partySel.value)
      .then(function (r) { return r.json(); })
      .then(function (d) {
        lp.textContent = d.price ? '👤 Last to this customer: Rs ' + d.price + ' (' + d.date + ' · ' + d.doc + ')' : '';
      }).catch(function () {});
  },

  // Purchase serials are typed one-per-line in a textarea; the number of
  // serials IS the quantity for a serial-tracked item, so keep the qty box in
  // sync automatically (type 4 serials => qty becomes 4) instead of erroring.
  wireSerialQtySync: function (div) {
    var self = this;
    var ta = div.querySelector('textarea[name="serials[]"]');
    if (!ta) return;
    var lastCount = 0;
    var sync = function () {
      // A barcode gun types the serial then presses Enter, completing a line.
      // When the same unit gets scanned twice the repeat line is dropped on
      // the spot (low buzz) so the count stays honest; each new completed
      // line gets a short ok-beep. Only lines already terminated by Enter
      // are touched - text still being typed is left alone.
      if (/[\r\n]$/.test(ta.value)) {
        var seen = {}, out = [], dropped = false;
        ta.value.split(/[\r\n,]+/).forEach(function (s) {
          s = s.trim();
          if (!s) return;
          var k = s.toLowerCase();
          if (seen[k]) { dropped = true; return; }
          seen[k] = 1; out.push(s);
        });
        if (dropped) { ta.value = out.length ? out.join('\n') + '\n' : ''; scanBeep(false); }
        else if (out.length > lastCount) scanBeep(true);
        lastCount = out.length;
      }
      var n = ta.value.split(/[\r\n,]+/).map(function (s) { return s.trim(); }).filter(Boolean).length;
      if (n > 0) {
        var q = div.querySelector('.i-qty');
        if ((parseFloat(q.value) || 0) !== n) { q.value = n; self.rowTotal(div); self.renderSummary(); }
      }
    };
    ta.addEventListener('input', sync);
    sync();
  },

  // Rupee discount for one row: reads the row's Disc input (fixed rupees for
  // the whole line, or % of qty x rate), clamped so a line never goes negative.
  lineDisc: function (div) {
    var inp = div.querySelector('.i-ldisc');
    if (!inp) return 0;
    var qty = parseFloat(div.querySelector('.i-qty').value) || 0;
    var price = parseFloat(div.querySelector('.i-price').value) || 0;
    var gross = qty * price;
    var v = parseFloat(inp.value) || 0;
    var t = (div.querySelector('.i-ldisct') || {}).value;
    var d = t === 'percent' ? gross * v / 100 : v;
    return Math.max(0, Math.min(gross, d));
  },

  rowTotal: function (div) {
    var qty = parseFloat(div.querySelector('.i-qty').value) || 0;
    var price = parseFloat(div.querySelector('.i-price').value) || 0;
    div.querySelector('.i-total').value = (qty * price - this.lineDisc(div)).toFixed(2);
    if (div.classList.contains('panel-mode')) this.updatePanelTotal(div);
    this.totals();
  },

  totals: function () {
    var sub = 0, tax = 0, lines = 0, qtyTotal = 0, ldTotal = 0;
    var gst = this.cfg.gst;
    var self = this;
    document.querySelectorAll('#billItems .bill-row').forEach(function (div) {
      var qty = parseFloat(div.querySelector('.i-qty').value) || 0;
      var price = parseFloat(div.querySelector('.i-price').value) || 0;
      var tr = parseFloat(div.querySelector('.i-tax').value) || 0;
      var ld = self.lineDisc(div);
      var line = qty * price - ld;
      if (qty > 0) { lines++; qtyTotal += qty; }
      sub += line;
      ldTotal += ld;
      if (gst) tax += line * tr / 100;
    });
    var ldRow = document.getElementById('ldiscRow');
    if (ldRow) ldRow.style.display = ldTotal > 0.004 ? '' : 'none';
    var ldEl = document.getElementById('t_ldisc');
    if (ldEl) ldEl.textContent = ldTotal.toFixed(2);
    // discount: percent-aware when the ₹/% toggle markup is present on the page,
    // otherwise fall back to reading #discount as a plain rupee amount
    var discType = document.getElementById('discount_type');
    var discValInp = document.getElementById('discount_val');
    var discHidden = document.getElementById('discount');
    var disc = 0;
    if (discType && discValInp && discHidden) {
      var raw = parseFloat(discValInp.value) || 0;
      disc = discType.value === 'percent' ? (sub * raw / 100) : raw;
      discHidden.value = disc.toFixed(2);
    } else {
      disc = parseFloat((discHidden || {}).value) || 0;
    }
    var shipping = parseFloat((document.getElementById('shipping') || {}).value) || 0;
    var total = sub - disc + tax + shipping;
    var set = function (id, v) { var el = document.getElementById(id); if (el) el.textContent = v.toFixed(2); };
    set('t_sub', sub); set('t_tax', tax); set('t_ship', shipping); set('t_grand', total);
    // live "how many items on this bill" line (lines + total quantity)
    var ti = document.getElementById('t_items');
    if (ti) ti.textContent = lines + ' item' + (lines === 1 ? '' : 's') + ' · ' + (Math.round(qtyTotal * 100) / 100) + ' qty';
    var due = document.getElementById('t_due');
    if (due) {
      var paid = parseFloat((document.getElementById('paid') || {}).value) || 0;
      due.textContent = (total - paid).toFixed(2);
    }
  }
};

// mark paid = total shortcut
function payFull() {
  var g = document.getElementById('t_grand');
  var p = document.getElementById('paid');
  if (g && p) { p.value = g.textContent; Bill.totals(); }
}

// ----- signature pad (digital job card sign-off) -----
var SignaturePad = {
  init: function (canvasId, hiddenId, clearBtnId) {
    var canvas = document.getElementById(canvasId);
    var input = document.getElementById(hiddenId);
    if (!canvas) return;
    var ctx = canvas.getContext('2d');
    ctx.strokeStyle = '#1e293b'; ctx.lineWidth = 2.5; ctx.lineJoin = 'round'; ctx.lineCap = 'round';
    var drawing = false, last = null, hasDrawn = false;
    function pos(ev) {
      var r = canvas.getBoundingClientRect();
      var t = ev.touches && ev.touches.length ? ev.touches[0] : ev;
      return { x: (t.clientX - r.left) * (canvas.width / r.width), y: (t.clientY - r.top) * (canvas.height / r.height) };
    }
    function start(ev) { drawing = true; last = pos(ev); ev.preventDefault(); }
    function move(ev) {
      if (!drawing) return;
      var p = pos(ev);
      ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke();
      last = p; hasDrawn = true; ev.preventDefault();
    }
    function end() { if (drawing) { drawing = false; if (input && hasDrawn) input.value = canvas.toDataURL('image/png'); } }
    canvas.addEventListener('mousedown', start);
    canvas.addEventListener('mousemove', move);
    window.addEventListener('mouseup', end);
    canvas.addEventListener('touchstart', start, { passive: false });
    canvas.addEventListener('touchmove', move, { passive: false });
    canvas.addEventListener('touchend', end);
    var clearBtn = clearBtnId ? document.getElementById(clearBtnId) : null;
    if (clearBtn) clearBtn.addEventListener('click', function () {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      hasDrawn = false;
      if (input) input.value = '';
    });
  }
};

// ---------------------------------------------------------------------------
// ReturnMoney - the money half of a return screen (sales and purchase alike).
//
// Three questions the shop has to be able to answer when goods come back:
// how is the refund given, out of which bank account, and against which bill.
// Only the relevant boxes are shown: a bank account is meaningless for a cash
// refund, and there is no bill to pick when the money is being handed over.
//
// The bill list is the SAME endpoint the payment allocator uses, so "which
// bills are open" is answered in one place. Picking nothing is a real answer,
// not a missing one - the server then applies the oldest bill first.
// ---------------------------------------------------------------------------
var ReturnMoney = {
  init: function (cfg) {
    var mode = document.getElementById('refundMode');
    var bankWrap = document.getElementById('bankWrap');
    var creditWrap = document.getElementById('creditWrap');
    var bill = document.getElementById('creditBill');
    var hint = document.getElementById('creditHint');
    var party = cfg.partySel ? document.querySelector(cfg.partySel) : null;
    if (!mode) return;

    function show() {
      var m = mode.value;
      if (bankWrap) bankWrap.style.display = (m === 'bank') ? '' : 'none';
      if (creditWrap) creditWrap.style.display = (m === 'adjust') ? '' : 'none';
    }
    mode.addEventListener('change', show);
    show();

    function loadBills() {
      if (!bill) return;
      var pid = party ? party.value : (cfg.partyId || '');
      bill.innerHTML = '<option value="0">Automatic - oldest bill first</option>';
      if (!pid) { if (hint) hint.textContent = 'Pick a party to see their unpaid bills.'; return; }
      if (hint) hint.textContent = 'Loading…';
      fetch('ajax.php?a=party_bills&dir=' + cfg.dir + '&party_id=' + encodeURIComponent(pid))
        .then(function (r) { return r.json(); })
        .then(function (d) {
          var n = 0;
          (d.bills || []).forEach(function (b) {
            // the opening-balance line is not a bill and cannot be credited here
            if (b.id === 'op') return;
            var o = document.createElement('option');
            o.value = b.id;
            o.textContent = b.no + ' · ' + b.date + ' · ₹' + b.due;
            bill.appendChild(o);
            n++;
          });
          if (hint) hint.textContent = n
            ? n + ' unpaid bill(s). Leave it on Automatic to settle the oldest first.'
            : 'Nothing unpaid — the credit will sit on their account.';
        })
        .catch(function () { if (hint) hint.textContent = 'Could not load the bills; Automatic still works.'; });
    }
    if (party) party.addEventListener('change', loadBills);
    loadBills();
  }
};

// ---------------------------------------------------------------------------
// SearchPick - type-to-search over any long <select>: parties, items, anything
// with more rows than anyone can scroll while a customer waits.
//
// Typing matches WORD BY WORD, in any order. "60 monitor" finds
// "iVOOMi DREAM60 22-Inch Monitor" even though those two words are nowhere
// near each other in the name, and the closest match is always first: an exact
// name, then one that starts with what was typed, then one where a word starts
// with it, then anywhere at all. Nobody has to remember how a name was
// written, or where in the list it sits.
//
// The <select> stays the source of truth: it keeps its id, its options and its
// data-* attributes, it is what the form posts, and picking a result sets its
// value and fires 'change'. So every script hanging off it - credit days,
// loyalty points, the serial box on the stock screen, quick-add - keeps
// working untouched. If this script never runs, the plain dropdown is still
// sitting there and the screen works exactly as before.
// ---------------------------------------------------------------------------
var SearchPick = {
  // How close a row is to what was typed. Lower is better, -1 is no match.
  // The whole query is tried as one piece first, because someone who types
  // the name properly must get that row at the top; only then is it split
  // into words that may appear anywhere in the name, in any order.
  // It sits out here, not inside init(), so it can be tested on its own.
  rank: function (hay, qy, toks) {
    if (hay === qy) return 0;                          // exactly it
    if (hay.indexOf(qy) === 0) return 1;               // starts with it
    if (hay.indexOf(' ' + qy) !== -1) return 2;        // a word starts with it
    if (hay.indexOf(qy) !== -1) return 3;              // in there somewhere
    for (var t = 0; t < toks.length; t++)              // every word typed, any order
      if (hay.indexOf(toks[t]) === -1) return -1;
    return 4;
  },

  init: function (selectId, placeholder) {
    var sel = document.getElementById(selectId);
    if (!sel || sel.dataset.pickReady) return;
    // already a type-in box from searchselect.js (same search): one box, not two
    if (sel._ss) return;
    sel.dataset.pickReady = '1';

    var wrap = document.createElement('div');
    wrap.className = 'isearch-wrap';
    var inp = document.createElement('input');
    inp.type = 'text';
    inp.autocomplete = 'off';
    inp.placeholder = placeholder || 'Type a name or mobile…';
    var res = document.createElement('div');
    res.className = 'isearch-results';
    wrap.appendChild(inp);
    wrap.appendChild(res);
    sel.parentNode.insertBefore(wrap, sel);
    sel.style.display = 'none';

    var cur = -1;   // highlighted row

    function label() {
      var o = sel.options[sel.selectedIndex];
      return o ? o.textContent.trim() : '';
    }
    function showSelection() { inp.value = label(); }

    function matches(qy) {
      qy = qy.trim().toLowerCase().replace(/\s+/g, ' ');
      var toks = qy === '' ? [] : qy.split(' ');
      var out = [], blank = null;
      for (var i = 0; i < sel.options.length; i++) {
        var o = sel.options[i];
        var name = o.textContent.trim();
        var mob = (o.dataset.mobile || '');
        // The blank row ("walk-in" / "-- select --") is offered only on an
        // EMPTY box. Keeping it in the filtered list put it above the party
        // just typed, so Enter picked walk-in instead - the one keystroke a
        // bill screen must never get wrong. Clearing the box brings it back.
        if (!o.value) { if (qy === '') blank = { i: i, name: name, mob: mob, blank: true, r: -2, p: -1 }; continue; }
        // anything else worth finding a row by - a party's mobile, a code
        var hay = (name + ' ' + mob + ' ' + (o.dataset.search || '')).toLowerCase().replace(/\s+/g, ' ');
        var r = qy === '' ? 0 : SearchPick.rank(hay, qy, toks);
        if (r < 0) continue;
        out.push({ i: i, name: name, mob: mob, blank: false, r: r, p: hay.indexOf(toks[0] || ''), n: name.length });
      }
      // closest first, then the earliest hit in the name, then the shortest
      // name - the shorter one has less around the match, so it is the nearer
      if (qy !== '') out.sort(function (a, b) { return a.r - b.r || a.p - b.p || a.n - b.n || a.i - b.i; });
      if (blank) out.unshift(blank);
      return out.slice(0, 60);
    }

    function render(qy) {
      var list = matches(qy);
      res.innerHTML = '';
      cur = -1;
      if (!list.length) {
        var none = document.createElement('div');
        none.className = 'ir';
        none.innerHTML = '<small>Nothing found</small>';
        res.appendChild(none);
      }
      list.forEach(function (m, k) {
        var d = document.createElement('div');
        d.className = 'ir';
        d.innerHTML = m.blank
          ? '<strong>' + m.name + '</strong>'
          : '<strong>' + m.name + '</strong>' + (m.mob ? '<small>' + m.mob + '</small>' : '');
        d.addEventListener('mousedown', function (ev) { ev.preventDefault(); pick(m.i); });
        d.dataset.k = k;
        res.appendChild(d);
      });
      res.classList.add('show');
    }

    function pick(optIndex) {
      sel.selectedIndex = optIndex;
      sel.dispatchEvent(new Event('change', { bubbles: true }));
      showSelection();
      res.classList.remove('show');
    }

    function move(step) {
      var rows = res.querySelectorAll('.ir[data-k]');
      if (!rows.length) return;
      if (cur >= 0 && rows[cur]) rows[cur].style.background = '';
      cur += step;
      if (cur < 0) cur = rows.length - 1;
      if (cur >= rows.length) cur = 0;
      rows[cur].style.background = '#eff6ff';
      rows[cur].scrollIntoView({ block: 'nearest' });
    }

    inp.addEventListener('focus', function () { inp.select(); render(''); });
    inp.addEventListener('input', function () { render(inp.value); });
    inp.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowDown') { ev.preventDefault(); move(1); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); move(-1); }
      else if (ev.key === 'Enter') {
        // never submit the form from this box - Enter picks the highlighted row
        ev.preventDefault();
        var rows = res.querySelectorAll('.ir[data-k]');
        var row = cur >= 0 ? rows[cur] : rows[0];
        if (row) { var m = matches(inp.value)[parseInt(row.dataset.k, 10)]; if (m) pick(m.i); }
      } else if (ev.key === 'Escape') { res.classList.remove('show'); showSelection(); inp.blur(); }
    });
    inp.addEventListener('blur', function () {
      // typing something that was never picked must not look like a selection
      setTimeout(function () { res.classList.remove('show'); showSelection(); }, 120);
    });
    document.addEventListener('click', function (ev) {
      if (!wrap.contains(ev.target)) res.classList.remove('show');
    });
    // something else changed the selection (quick-add, edit mode, a preset link)
    sel.addEventListener('change', showSelection);

    showSelection();
  }
};

// ---------------------------------------------------------------------------
// "Please fill this in" — one validation behaviour for every form in the shop.
//
// What used to happen: a required field was left empty, the form went to the
// server anyway, the server flashed "Party and amount required", redirected -
// and everything typed was gone. On a long form (a bill, a purchase, a repair
// job) that is half an hour of work lost because one box was missed, and the
// owner cannot even see WHICH box.
//
// What happens now, on every form, without touching a single screen: the
// first empty required field stops the submit, the page scrolls to it, it is
// outlined in red with "Please fill this in" under it, and the cursor lands in it.
// Nothing is sent, so nothing is lost. The message clears as soon as it is
// filled in.
//
// A form can opt out with novalidate, which is what a Search or Filter form
// wants. Nothing here replaces the server's own checks - the browser is the
// polite first pass, the server is the one that decides.
// ---------------------------------------------------------------------------
var FormGuard = {
  msg: 'Please fill this in',

  clear: function (el) {
    el.classList.remove('field-bad');
    var box = el.parentNode ? el.parentNode.querySelector('.field-msg') : null;
    if (box) box.remove();
  },

  mark: function (el, text) {
    el.classList.add('field-bad');
    if (el.parentNode && !el.parentNode.querySelector('.field-msg')) {
      var d = document.createElement('div');
      d.className = 'field-msg';
      d.textContent = text || this.msg;
      // after the field itself, so it reads directly under the box
      if (el.nextSibling) el.parentNode.insertBefore(d, el.nextSibling);
      else el.parentNode.appendChild(d);
    }
  },

  /** The first field this form needs and has not got, or null. Hidden fields
   *  are skipped: a box inside a collapsed section the person never opened is
   *  not something they can be asked to fill. */
  firstMissing: function (form) {
    var els = form.querySelectorAll('[required]');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (el.disabled || el.type === 'hidden') continue;
      if (el.offsetParent === null && el.type !== 'radio') continue;   // not on screen
      var v = (el.value || '').trim();
      if (el.type === 'checkbox' && !el.checked) return el;
      if (el.type !== 'checkbox' && v === '') return el;
    }
    return null;
  },

  // A screen can add its own rule - "a bill needs at least one item" is not
  // something [required] on a box can say. Each returns {el, msg} or null.
  extra: [],
  addCheck: function (fn) { this.extra.push(fn); },

  check: function (form) {
    form.querySelectorAll('.field-bad').forEach(function (el) { FormGuard.clear(el); });
    var bad = this.firstMissing(form);
    var text = null;
    if (!bad) {
      for (var i = 0; i < this.extra.length; i++) {
        var r = null;
        try { r = this.extra[i](form); } catch (e) { r = null; }
        if (r && r.el) { bad = r.el; text = r.msg; break; }
      }
    }
    if (!bad) return true;
    if (text) { this.mark(bad, text); 
      try { bad.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { bad.scrollIntoView(); }
      return false; }
    this.mark(bad);
    // bring it into view with room above, so it is not hidden under the
    // sticky header on a phone
    try { bad.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { bad.scrollIntoView(); }
    setTimeout(function () { try { bad.focus({ preventScroll: true }); } catch (e) { bad.focus(); } }, 120);
    return false;
  }
};

// The browser refuses an empty required box on its own, but it does it in
// English, in a bubble that vanishes, and it never scrolls a long form to
// the box it is complaining about. So the refusal is taken over here: the
// browser still decides WHAT is wrong (it knows about numbers, dates and
// patterns), and this decides how the person is told - in Gujarati, on the
// field, with the page scrolled to it. Only the first one is shown; being
// handed five complaints at once is not help.
document.addEventListener('invalid', function (ev) {
  var el = ev.target;
  if (!el || !el.form) return;
  ev.preventDefault();                       // no native bubble
  var form = el.form;
  if (form.dataset.guardShown === '1') return;
  form.dataset.guardShown = '1';
  setTimeout(function () { form.dataset.guardShown = ''; }, 50);
  var v = el.validity || {};
  var text = v.valueMissing ? FormGuard.msg
           : (v.rangeUnderflow || v.rangeOverflow || v.stepMismatch) ? 'This figure is not right'
           : (v.typeMismatch || v.patternMismatch) ? 'This is not written correctly — check it again'
           : (el.validationMessage || FormGuard.msg);
  FormGuard.mark(el, text);
  try { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { el.scrollIntoView(); }
  setTimeout(function () { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }, 120);
}, true);

// one listener for the whole site, in the capture phase so it runs before a
// page's own submit handler sends anything anywhere
document.addEventListener('submit', function (ev) {
  var form = ev.target;
  if (!form || form.tagName !== 'FORM') return;
  if (form.hasAttribute('novalidate') || form.dataset.noguard === '1') return;
  if (form.method && form.method.toLowerCase() === 'get') return;   // search / filter bars
  if (!FormGuard.check(form)) { ev.preventDefault(); ev.stopPropagation(); }
}, true);

// the red goes away the moment the box is filled - being told off twice for
// the same thing is its own kind of rude
document.addEventListener('input', function (ev) {
  var el = ev.target;
  if (el && el.classList && el.classList.contains('field-bad') && (el.value || '').trim() !== '') FormGuard.clear(el);
}, true);
document.addEventListener('change', function (ev) {
  var el = ev.target;
  if (el && el.classList && el.classList.contains('field-bad') && (el.value || '').trim() !== '') FormGuard.clear(el);
}, true);

/* ===================================================================
   Tables.cards() — a wide table becomes cards on a phone
   ===================================================================
   An audit of all 84 screens at 390px found the same defect in 43 of
   them: the shared table rule carries min-width 550px, so a table of
   five or more columns has to be dragged sideways inside its own box.
   At seven to nine columns most of each row is never seen at all, and
   a box that looks static is a box nobody thinks to drag.

   Doing it in the markup would have meant editing 46 tables in 43
   files - 46 chances to differ, and no promise the next one written
   follows the pattern. Every one of those tables already has a real
   <thead>, which is the whole trick: the labels a card needs are
   sitting there, one row above the data. This copies them down and
   lets .rl-auto in the stylesheet do the drawing.

   What it will NOT touch, and why each matters:
     - a table with no <thead>, which is a layout grid or a totals
       block, not a list of records
     - anything already handled by hand (.rowlist and friends), since a
       page that was designed for a phone knows better than a guess
     - an invoice or print table, where the columns ARE the document
     - anything inside .no-cards, the deliberate way out

   Runs once, and again if rows arrive later - re-running is cheap
   because every cell it has already seen is marked. */
var Tables = {
  SKIP: /\b(rowlist|inv-table|inv-table2|inv2-table|logtbl|ptable|no-cards)\b/,

  cards: function (root) {
    var tables = (root || document).querySelectorAll('table');
    for (var i = 0; i < tables.length; i++) Tables.one(tables[i]);
  },

  one: function (t) {
    if (t.dataset.cards === '1') return;
    // .rl-cards is the opt IN, and it beats the skip list. A hand-written
    // phone table earns its exemption by being better than the automatic
    // layout; the moment it is not - the Cash & Bank wallets and transfers
    // were 153px and 310px a row, against 71px for the list beside them -
    // the page says so and gets the same treatment as everything else,
    // rather than a third hand-written variant nobody will maintain.
    if (!/\brl-cards\b/.test(t.className || '')
        && Tables.SKIP.test(t.className || '')) { t.dataset.cards = '1'; return; }
    if (t.closest('.no-cards')) { t.dataset.cards = '1'; return; }

    // The header row is the last one in <thead>: a two-tier header's
    // lower row is the one that actually names the columns.
    var headRows = t.querySelectorAll('thead tr');
    if (!headRows.length) { t.dataset.cards = '1'; return; }
    var cells = headRows[headRows.length - 1].children;
    var labels = [], j;
    for (j = 0; j < cells.length; j++) {
      var span = cells[j].colSpan || 1;
      var text = (cells[j].textContent || '').trim();
      while (span--) labels.push(text);
    }
    // Three, not four. A three-column table looks narrow and is not: the
    // shared rule gives EVERY table min-width 550px, so even three columns
    // are dragged sideways on a 390px phone. Guessing from the column count
    // is what let forecast.php through the first time.
    if (labels.length < 3) { t.dataset.cards = '1'; return; }

    var rows = t.querySelectorAll('tbody tr');
    for (j = 0; j < rows.length; j++) Tables.row(rows[j], labels);
    t.classList.add('rl-auto');
    t.dataset.cards = '1';
  },

  row: function (tr, labels) {
    var tds = tr.children, col = 0, mainDone = false, amtDone = false, k;
    // More than one figure in the row? Then the leading one is named too.
    var figures = 0;
    for (k = 0; k < tds.length; k++)
      if (tds[k].tagName === 'TD' && tds[k].classList.contains('num')) figures++;
    // "No expenses in this period." and friends - one cell across the
    // whole row. It is a sentence, not a field, so it is not given a
    // label it never had.
    if (tds.length === 1 && (tds[0].colSpan || 1) > 1) {
      tds[0].classList.add('rl-full');
      return;
    }
    for (k = 0; k < tds.length; k++) {
      var td = tds[k];
      var label = labels[col] || '';
      col += td.colSpan || 1;
      if (td.tagName !== 'TD') continue;

      var txt = (td.textContent || '').trim();
      var acts = td.querySelector('.btn, button, form');

      // A column the header never named, holding buttons, is the
      // actions column however each page chose to spell it.
      if (acts && label === '') { td.classList.add('rl-act'); continue; }
      // A tick box is a handle, not a heading. The collection queue leads
      // with one, and it was being promoted to the top line of the card
      // while the customer's name sat below as a chip - so the card said
      // nothing about whose debt it was until you read the second line.
      if (txt === '' && td.querySelector('input[type=checkbox], input[type=radio]')) {
        td.classList.add('rl-ctl'); continue;
      }
      if (txt === '' && !td.querySelector('img, svg, input')) { td.classList.add('rl-blank'); continue; }

      // The headline is the first cell with words in it. Not the
      // number: "₹450" tells you nothing about which row you are on.
      if (!mainDone && !td.classList.contains('num') && txt !== '') {
        td.classList.add('rl-main');
        if (!td.hasAttribute('data-l') && label) td.setAttribute('data-l', label);
        mainDone = true;
        continue;
      }
      // ONE number gets the top line. Only one.
      //
      // The first pass floated every .num cell right, and the Items screen
      // has four of them - cost, price, B2B, stock. They came out as a bare
      // column of "3,500.00 / 0.00 / 15 PCS" with nothing to say which was
      // which, under a heading that named none of them. A figure you cannot
      // identify is worse than a figure you have to scroll for. So the first
      // one leads the card and the rest fall back to labelled chips with
      // everything else.
      if (td.classList.contains('num')) {
        if (!td.hasAttribute('data-l') && label) td.setAttribute('data-l', label);
        if (!amtDone) {
          td.classList.add('rl-amt');
          if (figures > 1 && label) td.classList.add('rl-named');
          amtDone = true; continue;
        }
        td.classList.add('rl-rest');
        if (!label) td.classList.add('rl-nolabel');
        continue;
      }
      td.classList.add('rl-rest');
      if (label) td.setAttribute('data-l', label);
      else td.classList.add('rl-nolabel');         // nothing to call it, so call it nothing
    }
    // Every cell was a number or a button: promote the first one so the
    // card still has something to lead with.
    if (!mainDone) {
      for (k = 0; k < tds.length; k++) {
        if (tds[k].tagName === 'TD' && !tds[k].classList.contains('rl-blank')) {
          tds[k].classList.add('rl-main'); break;
        }
      }
    }
  }
};

if (document.readyState === 'loading')
  document.addEventListener('DOMContentLoaded', function () { Tables.cards(); });
else Tables.cards();


// ----- Gujarati / Hindi screens (My Account → Display). Only whole phrases
// that are in the dictionary change, and only words on the screen - never
// what is typed in a box, and never a bill (.no-tr) - so names, numbers and
// what the customer receives stay exactly as they were. -----
(function () {
  if (typeof I18N !== 'object' || !I18N) return;
  var RE = /^(\s*[^A-Za-z(]*?\s*)([A-Za-z(][^]*?)(\s*)$/;
  var tr = function (txt) {
    var m = RE.exec(txt); if (!m) return null;
    var hit = I18N[m[2]]; return hit ? m[1] + hit + m[3] : null;
  };
  var skip = function (el) { return !el || el.closest('script,style,textarea,.no-tr,[contenteditable]'); };
  var run = function (root) {
    var w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), n, todo = [];
    while ((n = w.nextNode())) { if (n.nodeValue.trim() && !skip(n.parentElement)) todo.push(n); }
    todo.forEach(function (t) { var x = tr(t.nodeValue); if (x !== null) t.nodeValue = x; });
    (root.querySelectorAll ? root.querySelectorAll('[placeholder],[title]') : []).forEach(function (el) {
      if (el.closest('.no-tr')) return;
      ['placeholder', 'title'].forEach(function (a) { var v = el.getAttribute(a), x = v && tr(v); if (x) el.setAttribute(a, x); });
    });
  };
  run(document.body);
  document.addEventListener('DOMContentLoaded', function () { run(document.body); });
  new MutationObserver(function (ms) {
    ms.forEach(function (m) { m.addedNodes.forEach(function (nd) {
      if (nd.nodeType === 1 && !skip(nd)) run(nd);
      else if (nd.nodeType === 3 && !skip(nd.parentElement)) { var x = tr(nd.nodeValue); if (x !== null) nd.nodeValue = x; }
    }); });
  }).observe(document.body, { childList: true, subtree: true });
})();


// ----- 🔊 read aloud: any button with data-say speaks its sentence, in the
// screen's language when the phone has that voice (else Indian English) -----
document.addEventListener('click', function (ev) {
  var b = ev.target.closest('[data-say]');
  if (!b || !('speechSynthesis' in window)) return;
  speechSynthesis.cancel();
  var u = new SpeechSynthesisUtterance(b.dataset.say), want = ({ gu: 'gu-IN', hi: 'hi-IN' })[document.documentElement.lang] || 'en-IN';
  var v = speechSynthesis.getVoices().filter(function (x) { return x.lang.replace('_', '-') === want; })[0];
  u.lang = want; if (v) u.voice = v; u.rate = 0.95;
  speechSynthesis.speak(u);
});


// ----- ⌨️ shortcut keys (Help lists them). Alt+letter goes somewhere; on a
// bill F2 adds an item and Ctrl+S saves; "?" shows the list. Never while
// typing in a box, except Ctrl+S which is meant for exactly that. -----
document.addEventListener('keydown', function (ev) {
  var typing = /^(INPUT|TEXTAREA|SELECT)$/.test(ev.target.tagName) || ev.target.isContentEditable;
  var go = { KeyN: 'sales.php?action=new', KeyP: 'payments.php?action=new', KeyE: 'expenses.php?action=new', KeyI: 'items.php', KeyH: 'index.php' };
  if (ev.altKey && !ev.ctrlKey && !ev.metaKey && go[ev.code]) { ev.preventDefault(); location.href = go[ev.code]; return; }
  var bill = document.getElementById('billForm');
  if (bill && (ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 's') {
    ev.preventDefault();
    var save = bill.querySelector('button[type=submit]:not([name]):not([value])'); if (save) save.click();
    return;
  }
  if (bill && ev.key === 'F2') { ev.preventDefault(); var add = document.getElementById('addItemsBtn'); if (add) add.click(); return; }
  if (!typing && ev.key === '?') {
    ev.preventDefault();
    var old = document.getElementById('keysHelp'); if (old) { old.remove(); return; }
    var d = document.createElement('div'); d.id = 'keysHelp';
    d.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9999;display:flex;align-items:center;justify-content:center';
    d.innerHTML = '<div style="background:var(--card);color:var(--text);border-radius:12px;padding:18px 22px;max-width:340px;width:90%;line-height:1.9">' +
      '<b>⌨️ Shortcut keys</b><br>Alt+N new bill · Alt+P payment in<br>Alt+E expense · Alt+I items · Alt+H dashboard<br>Ctrl+K search · F2 add item · Ctrl+S save bill<br>Esc close</div>';
    d.addEventListener('click', function () { d.remove(); });
    document.body.appendChild(d);
  }
  if (ev.key === 'Escape') { var k = document.getElementById('keysHelp'); if (k) k.remove(); }
});

// ----- 🧭 first-visit tour of the dashboard: a few bubbles pointing at the
// things a new person needs. Shown once per device, or again from Help. -----
function startTour() {
  var L = document.documentElement.lang, T = function (en, gu, hi) { return L === 'gu' ? gu : (L === 'hi' ? hi : en); };
  var steps = [
    ['#menuBtn', T('Every screen is in this menu.', 'બધી સ્ક્રીન આ મેનુમાં છે.', 'हर स्क्रीन इस मेनू में है.')],
    ['.bottomnav', T('Your everyday screens are down here.', 'રોજની સ્ક્રીન અહીં નીચે છે.', 'रोज़ की स्क्रीन यहाँ नीचे हैं.')],
    ['.hm-money', T('What customers owe you, and what you owe — tap to see who.', 'ગ્રાહકો પાસેથી લેવાના અને તમારે આપવાના — કોણ, તે જોવા દબાવો.', 'ग्राहकों से लेने और आपको देने हैं — कौन, यह देखने के लिए दबाएँ.')],
    ['#bellBtn', T('Reminders: low stock, overdue bills.', 'યાદ: ઓછો સ્ટોક, મુદત વીતેલા બિલ.', 'याद: कम स्टॉक, समय निकले बिल.')],
    ['#avatarBtn', T('Your account: language, text size, dark mode.', 'તમારું ખાતું: ભાષા, અક્ષરનું કદ, ડાર્ક મોડ.', 'आपका खाता: भाषा, अक्षर का आकार, डार्क मोड.')],
  ].filter(function (st) { var el = document.querySelector(st[0]); return el && el.offsetParent !== null; });
  var i = 0, box = document.createElement('div'), ring = document.createElement('div');
  ring.style.cssText = 'position:fixed;border:3px solid #f59e0b;border-radius:10px;z-index:9998;pointer-events:none;box-shadow:0 0 0 9999px rgba(0,0,0,.4);transition:all .2s';
  box.style.cssText = 'position:fixed;z-index:9999;background:var(--card);color:var(--text);border-radius:10px;padding:12px 14px;max-width:280px;box-shadow:0 6px 24px rgba(0,0,0,.3);font-size:15px';
  var end = function () { ring.remove(); box.remove(); try { localStorage.setItem('tourDone', '1'); } catch (e) {} };
  var show = function () {
    if (i >= steps.length) return end();
    var r = document.querySelector(steps[i][0]).getBoundingClientRect();
    ring.style.left = (r.left - 4) + 'px'; ring.style.top = (r.top - 4) + 'px'; ring.style.width = (r.width + 8) + 'px'; ring.style.height = (r.height + 8) + 'px';
    box.innerHTML = '<div>' + steps[i][1] + '</div><div style="display:flex;justify-content:space-between;margin-top:10px;gap:8px">' +
      '<button type="button" class="btn btn-sm btn-outline" data-t="skip">' + T('Skip', 'છોડો', 'छोड़ें') + '</button>' +
      '<button type="button" class="btn btn-sm" data-t="next">' + (i === steps.length - 1 ? T('Done', 'પૂરું', 'हो गया') : T('Next', 'આગળ', 'आगे') + ' (' + (i + 1) + '/' + steps.length + ')') + '</button></div>';
    var top = r.bottom + 12; if (top + 140 > innerHeight) top = Math.max(8, r.top - 150);
    box.style.top = top + 'px'; box.style.left = Math.max(8, Math.min(innerWidth - 296, r.left)) + 'px';
  };
  box.addEventListener('click', function (ev) { var t = ev.target.dataset.t; if (t === 'skip') end(); else if (t === 'next') { i++; show(); } });
  if (!steps.length) return;
  document.body.appendChild(ring); document.body.appendChild(box); show();
}
document.addEventListener('DOMContentLoaded', function () {
  // only on the dashboard: asked for from Help, or a new person's first visit on this device
  if (!document.querySelector('.hm-money, [data-tour-auto]')) return;
  var seen = '1'; try { seen = localStorage.getItem('tourDone'); } catch (e) {}
  if (/[?&]tour=1/.test(location.search) || (!seen && document.querySelector('[data-tour-auto]'))) setTimeout(startTour, 400);
});

// installable as an app (manifest.php gives each shop its own name and logo)
if ('serviceWorker' in navigator && location.protocol === 'https:') navigator.serviceWorker.register('sw.js').catch(function () {});

// A number box must never change because the mouse wheel turned over it: in a
// stock count (or a bill) scrolling the page with the cursor on a quantity
// quietly changed the count. Letting go of the box first means the wheel
// scrolls the page, as anyone expects, and the typed figure stays.
document.addEventListener('wheel', function (e) {
  var t = e.target;
  if (t && t.tagName === 'INPUT' && t.type === 'number' && document.activeElement === t) t.blur();
}, { passive: true });
