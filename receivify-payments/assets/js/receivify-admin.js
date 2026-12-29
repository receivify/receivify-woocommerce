/**
 * Receivify gateway settings screen:
 *   - the tabs (Connection, Coins, Checkout, Appearance, Order handling,
 *     Advanced) on the ONE settings form: role=tablist/tab/tabpanel, arrow
 *     keys (mirrored in RTL), Home/End, the active tab in the URL hash
 *     (#receivify-appearance) and in localStorage; a field that fails the
 *     browser's checks or the server's checks opens its tab;
 *   - rows shown only when another setting has a value (data-show-if), and
 *     unit labels after number fields ("seconds");
 *   - the accepted-coins grid: search filter, "Select all / None" per
 *     category, and a live "N selected" count;
 *   - "Test connection", "Send test webhook", "Import settings" and the
 *     Refresh buttons (admin-ajax, nonce + capability checked server-side).
 * Every string from the server arrives already escaped; text is still set with
 * .text() so nothing is ever parsed as HTML.
 */
(function ($) {
  var cfg = window.receivifyAdmin || {};
  var i18n = cfg.i18n || {};
  var STORE = i18n.storageKey || 'receivify-settings-tab';

  function store(get, value) {
    try {
      if (get) return window.localStorage.getItem(STORE);
      window.localStorage.setItem(STORE, value);
    } catch (e) { /* private window or blocked storage: the hash still works */ }
    return null;
  }
  function json(el, attr) {
    try { return JSON.parse(el.getAttribute(attr) || '') || {}; } catch (e) { return {}; }
  }

  /* ------------------------------------------------------------------ tabs */
  function initTabs() {
    var root = document.querySelector('[data-receivify-settings]');
    if (!root) return;
    var list = root.querySelector('[data-receivify-tablist]');
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-receivify-tab]'));
    var panels = {};
    Array.prototype.forEach.call(root.querySelectorAll('[data-receivify-panel]'), function (p) {
      panels[p.getAttribute('data-receivify-panel')] = p;
      p.setAttribute('role', 'tabpanel');
    });
    list.setAttribute('role', 'tablist');
    tabs.forEach(function (t) { t.setAttribute('role', 'tab'); });
    root.classList.add('is-tabbed');

    function slugOf(tab) { return tab.getAttribute('data-receivify-tab'); }
    function activate(slug, opts) {
      opts = opts || {};
      if (!panels[slug]) return;
      tabs.forEach(function (t) {
        var on = slugOf(t) === slug;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.setAttribute('tabindex', on ? '0' : '-1');
        t.classList.toggle('nav-tab-active', on);
        panels[slugOf(t)].hidden = !on;
      });
      store(false, slug);
      if (opts.hash !== false && window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '#receivify-' + slug);
      }
      if (opts.focus) {
        for (var i = 0; i < tabs.length; i++) if (slugOf(tabs[i]) === slug) tabs[i].focus();
      }
    }
    function panelOf(el) {
      var p = el && el.closest ? el.closest('[data-receivify-panel]') : null;
      return p ? p.getAttribute('data-receivify-panel') : '';
    }
    // Opens the tab (and "More options") holding an element.
    function reveal(el) {
      var slug = panelOf(el);
      if (!slug) return false;
      var more = el.closest('details');
      if (more) more.open = true;
      if (panels[slug].hidden) activate(slug);
      return true;
    }
    root.receivifyReveal = reveal;

    tabs.forEach(function (t) {
      t.addEventListener('click', function (e) {
        e.preventDefault();
        activate(slugOf(t), { focus: true });
      });
      t.addEventListener('keydown', function (e) {
        var i = tabs.indexOf(t);
        var rtl = (document.documentElement.getAttribute('dir') || window.getComputedStyle(list).direction) === 'rtl';
        var next = null;
        if (e.key === 'ArrowRight') next = rtl ? i - 1 : i + 1;
        else if (e.key === 'ArrowLeft') next = rtl ? i + 1 : i - 1;
        else if (e.key === 'Home') next = 0;
        else if (e.key === 'End') next = tabs.length - 1;
        else return;
        e.preventDefault();
        next = (next + tabs.length) % tabs.length;
        activate(slugOf(tabs[next]), { focus: true });
      });
    });

    // A link to #receivify-<tab> or to any field id (e.g. #woocommerce_receivify_payouts).
    function fromHash() {
      var h = decodeURIComponent((window.location.hash || '').slice(1));
      if (!h) return false;
      var m = /^receivify-(.+)$/.exec(h);
      if (m && panels[m[1]]) { activate(m[1], { hash: false }); return true; }
      var el = document.getElementById(h);
      if (el && reveal(el)) { el.scrollIntoView({ block: 'center' }); return true; }
      return false;
    }
    window.addEventListener('hashchange', fromHash);

    // Fields the server flagged on save: mark them and open the first one's tab.
    var errors = json(root, 'data-errors');
    var first = null;
    (Array.isArray(errors) ? errors : []).forEach(function (id) {
      var el = document.getElementById(id) || document.querySelector('[name="' + id + '"]');
      if (!el) return;
      el.setAttribute('aria-invalid', 'true');
      var row = el.closest('tr');
      if (row) row.classList.add('receivify-has-error');
      if (!first) first = el;
    });

    if (first) {
      reveal(first);
      if (!panels[panelOf(first)].hidden) activate(panelOf(first));
    } else if (!fromHash()) {
      var saved = store(true);
      activate(saved && panels[saved] ? saved : slugOf(tabs[0]), { hash: false });
    }

    // The browser's own checks (number ranges…) on a field in a hidden tab:
    // open that tab first, or the browser cannot show the message.
    var form = root.closest('form');
    if (form) {
      var reporting = false;
      form.addEventListener('invalid', function (e) {
        var slug = panelOf(e.target);
        if (!slug || reporting) return;
        var more = e.target.closest('details');
        var wasHidden = panels[slug].hidden || (more && !more.open);
        reveal(e.target);
        // Only the first invalid field, and only when it was out of sight.
        if (!wasHidden) return;
        reporting = true;
        window.setTimeout(function () {
          if (e.target.reportValidity) e.target.reportValidity();
          reporting = false;
        }, 0);
      }, true);
    }

    // Unit labels after number fields.
    var suffix = json(root, 'data-suffix');
    Object.keys(suffix).forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      var unit = document.createElement('span');
      unit.className = 'receivify-suffix';
      unit.id = id + '-unit';
      unit.textContent = suffix[id];
      el.insertAdjacentElement('afterend', unit);
      el.setAttribute('aria-describedby', ((el.getAttribute('aria-describedby') || '') + ' ' + unit.id).trim());
    });

    // Rows that only matter for one value of another setting.
    var showIf = json(root, 'data-show-if');
    function valueOf(name) {
      var els = form ? form.querySelectorAll('[name="' + name + '"]') : [];
      for (var i = 0; i < els.length; i++) {
        var el = els[i];
        if (el.type === 'radio') { if (el.checked) return el.value; continue; }
        if (el.type === 'checkbox') return el.checked ? 'yes' : 'no';
        return el.value;
      }
      return '';
    }
    function rowOf(name) {
      var el = form ? form.querySelector('[name="' + name + '"], [name="' + name + '[]"]') : null;
      return el ? el.closest('tr') : null;
    }
    function applyShowIf() {
      Object.keys(showIf).forEach(function (target) {
        var row = rowOf(target);
        if (!row) return;
        var ok = true;
        Object.keys(showIf[target]).forEach(function (dep) { if (valueOf(dep) !== showIf[target][dep]) ok = false; });
        row.hidden = !ok;   // hidden rows still submit their values
      });
    }
    if (form && Object.keys(showIf).length) {
      form.addEventListener('change', applyShowIf);
      applyShowIf();
    }
  }

  $(function () {
    initTabs();

    // Accepted coins grid.
    $('[data-receivify-admin-coins]').each(function () {
      var $root = $(this);
      var $boxes = $root.find('input[type=checkbox]');
      var $count = $root.find('[data-receivify-admin-count]');
      var $empty = $root.find('[data-receivify-admin-empty]');

      function count() {
        var n = $boxes.filter(':checked').length;
        $count.text((i18n.selected || '%d selected').replace('%d', n) + ' / ' + $boxes.length);
      }
      $boxes.on('change', count);
      count();

      $root.on('click', '[data-receivify-admin-all], [data-receivify-admin-none]', function () {
        var on = this.hasAttribute('data-receivify-admin-all');
        // Only the coins visible under the current search.
        $(this).closest('[data-receivify-admin-group]').find('label:not([hidden]) input[type=checkbox]').prop('checked', on).trigger('change');
      });

      $root.on('input', '[data-receivify-admin-search]', function () {
        var words = $.trim(String(this.value).toLowerCase()).split(/\s+/);
        var shown = 0;
        $root.find('[data-receivify-admin-coin]').each(function () {
          var hay = String($(this).attr('data-search') || '');
          var ok = true;
          for (var i = 0; i < words.length; i++) if (words[i] && hay.indexOf(words[i]) === -1) { ok = false; break; }
          this.hidden = !ok;
          if (ok) shown++;
        });
        $root.find('[data-receivify-admin-group]').each(function () {
          this.hidden = $(this).find('[data-receivify-admin-coin]:not([hidden])').length === 0;
        });
        $empty.prop('hidden', shown !== 0);
      });
      // Enter in the search box must not submit (and save) the settings form.
      $root.on('keydown', '[data-receivify-admin-search]', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    });

    // Tools: each tools row has its own result list.
    function resultFor(el) { return $(el).closest('.receivify-tools').find('[data-receivify-tool-result]'); }
    function show($result, lines) {
      $result.empty();
      $.each(lines || [], function (_, l) {
        // l.text is escaped by the server; decode entities by assigning as text of a textarea.
        var txt = $('<textarea></textarea>').html(l.text).text();
        $('<li></li>').addClass('is-' + l.level).text(txt).appendTo($result);
      });
    }
    function failMsg(res) {
      var msg = res && res.responseJSON && res.responseJSON.data && res.responseJSON.data.message;
      return [{ level: 'error', text: msg || i18n.failed || 'Request failed.' }];
    }

    $('[data-receivify-tool]').on('click', function () {
      var $btn = $(this);
      var $result = resultFor(this);
      var action = $btn.attr('data-receivify-tool');
      $btn.prop('disabled', true);
      show($result, [{ level: 'info', text: action === 'receivify_test_webhook' ? (i18n.sending || 'Sending…') : (i18n.testing || 'Testing…') }]);
      $.post(cfg.ajaxUrl, { action: action, nonce: cfg.nonce })
        .done(function (res) {
          if (res && res.success) show($result, res.data.lines);
          else show($result, [{ level: 'error', text: (res && res.data && res.data.message) || i18n.failed }]);
        })
        .fail(function (res) { show($result, failMsg(res)); })
        .always(function () { $btn.prop('disabled', false); });
    });

    // Connect (1.7.0): email -> code (-> two-factor code) -> key + secret saved server-side, then reload.
    $('[data-receivify-connect]').each(function () {
      var $box = $(this);
      var $result = $box.find('[data-receivify-tool-result]');
      function post(action, data, $btn) {
        $btn.prop('disabled', true);
        show($result, [{ level: 'info', text: i18n.connecting || 'Connecting…' }]);
        return $.post(cfg.ajaxUrl, $.extend({ action: action, nonce: cfg.nonce }, data))
          .fail(function (res) { show($result, failMsg(res)); })
          .always(function () { $btn.prop('disabled', false); });
      }
      $box.on('click', '[data-receivify-connect-start]', function () {
        var $btn = $(this);
        post('receivify_connect_start', { email: $.trim($('#receivify-connect-email').val() || '') }, $btn).done(function (res) {
          if (res && res.success) {
            show($result, res.data.lines);
            $box.find('[data-receivify-connect-step="code"]').prop('hidden', false);
            $('#receivify-connect-code').trigger('focus');
          } else {
            show($result, [{ level: 'error', text: (res && res.data && res.data.message) || i18n.failed }]);
          }
        });
      });
      $box.on('click', '[data-receivify-connect-verify]', function () {
        var $btn = $(this);
        post('receivify_connect_verify', { code: $.trim($('#receivify-connect-code').val() || ''), totp: $.trim($('#receivify-connect-totp').val() || '') }, $btn).done(function (res) {
          if (res && res.success) {
            show($result, res.data.lines);
            if (res.data.totp) { $box.find('[data-receivify-connect-totp]').prop('hidden', false); $('#receivify-connect-totp').trigger('focus'); }
            if (res.data.done) window.setTimeout(function () { window.location.reload(); }, 1200);
          } else {
            show($result, [{ level: 'error', text: (res && res.data && res.data.message) || i18n.failed }]);
          }
        });
      });
      // Enter in these fields must not submit (and save) the settings form.
      $box.on('keydown', 'input', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    });

    // Payout addresses / account panel: "Refresh" re-reads now, then reloads the screen.
    $('[data-receivify-payouts-refresh], [data-receivify-account-refresh]').on('click', function () {
      var action = this.hasAttribute('data-receivify-account-refresh') ? 'receivify_refresh_account' : 'receivify_refresh_payouts';
      $(this).prop('disabled', true).text(i18n.refreshing || 'Refreshing…');
      $.post(cfg.ajaxUrl, { action: action, nonce: cfg.nonce })
        .always(function () { window.location.reload(); });
    });

    $('[data-receivify-import-button]').on('click', function () {
      var json = $.trim($('[data-receivify-import]').val() || '');
      if (!json || !window.confirm(i18n.confirmImport || 'Import?')) return;
      var $btn = $(this).prop('disabled', true);
      var $result = resultFor(this);
      show($result, [{ level: 'info', text: i18n.importing || 'Importing…' }]);
      $.post(cfg.ajaxUrl, { action: 'receivify_import_settings', nonce: cfg.nonce, json: json })
        .done(function (res) {
          if (res && res.success) {
            show($result, [{ level: 'ok', text: res.data.message }]);
            window.setTimeout(function () { window.location.reload(); }, 800);
          } else {
            show($result, [{ level: 'error', text: (res && res.data && res.data.message) || i18n.failed }]);
          }
        })
        .fail(function (res) { show($result, failMsg(res)); })
        .always(function () { $btn.prop('disabled', false); });
    });
  });
})(jQuery);
