/**
 * Receivify on-site checkout: copy buttons, countdown, live status, and the
 * browser-wallet popup. Shared by every payment page design (and by the
 * plain-php pay.php, which ships a copy of this file).
 *
 * Polls Receivify's PUBLIC, read-only invoice endpoint straight from the
 * browser (it sends Access-Control-Allow-Origin: *; a plain GET needs no
 * preflight). No API key is ever in the page.
 *
 * PAID IS DECIDED BY THE POLLED STATUS ONLY. The wallet popup's postMessage
 * ("tx_submitted") just shows "Payment sent, confirming…" and polls at once;
 * it never marks anything paid. The order itself is only moved by the signed
 * webhook, server-side.
 *
 * Elements are found by data-receivify-* attributes, so a template override can
 * change all markup and classes:
 *   root      data-receivify-root  data-status-url  data-thankyou-url  data-expires-at
 *             data-expiry-display  data-status  data-poll-ms  data-invoice-id
 *             data-api-origin  data-wallet-url
 *   children  data-receivify-copy="<exact string>"   data-receivify-countdown
 *             data-receivify-status  data-receivify-confirmations  data-receivify-pay
 *             data-receivify-expired  data-receivify-paid (optional)
 *             data-receivify-wallet-pay   (the "Pay with wallet" button; shown once wallet_url is known)
 *             data-receivify-wallet-link  (the "Open in wallet" link; payment_uri / solana_pay_uri only)
 * The root gets data-status="<status>" and, after a wallet submits a
 * transaction, data-wallet="submitted" — designs style their states from those.
 * Every status change fires a `receivify:status` CustomEvent on the root
 * (detail: the public invoice), as since 1.4.
 *
 * LIVE STATUS (1.6.0). Optional extras configured by window.receivifyLive
 * (printed by the plugin / pay.php; absent = all off):
 *   { orderId, txid: bool, progress: bool, celebrate: 'none'|'confetti'|'checkmark',
 *     messages: { detected, confirming, paid, expired }  ('' = the built-in text;
 *               placeholders {confirmations} {required} {txid}),
 *     handler: function (eventName, detail) }            (the merchant's custom code)
 * The txid / progress panel is inserted right after [data-receivify-status-box]
 * (or at the end of [data-receivify-pay]), so every design gets it without a
 * template change; receivify-live.css styles it from the appearance variables.
 *
 * DEVELOPER EVENTS (always on): CustomEvents dispatched on `document`:
 *   receivify:status      every status change
 *   receivify:detected    once, when a payment is first seen
 *   receivify:confirming  entering "confirming" and on every confirmation change
 *   receivify:paid        once
 *   receivify:expired     once
 *   receivify:underpaid   once, when less than the full amount has arrived
 *   receivify:cancelled   once, when the invoice is cancelled
 *   receivify:wallet_sent the customer sent from the "Pay with wallet" popup
 *                         (before the network sees it; detail.txid = the hash)
 * detail: { invoiceId, orderId, status, confirmations, required, txid,
 *           amount, asset, chain }. They describe what THIS page load saw (a
 * reload fires them again) and never move the order: only the webhook does.
 *
 * root.receivifySetStatus(status) renders a state by hand (the admin preview).
 *
 * No build step, no dependencies: plain ES5.
 */
(function () {
  var L = window.receivifyCheckoutL10n || {};
  function t(k, fallback) { return L[k] || fallback; }
  // Payment URI schemes the "Open in wallet" link may carry.
  var WALLET_SCHEME = /^(bitcoin|litecoin|dogecoin|bitcoincash|monero|zcash|solana|ethereum|tron):/i;

  var LIVE = window.receivifyLive && typeof window.receivifyLive === 'object' ? window.receivifyLive : {};
  var LIVE_MSG = LIVE.messages && typeof LIVE.messages === 'object' ? LIVE.messages : {};
  var CELEBRATE = LIVE.celebrate === 'confetti' || LIVE.celebrate === 'checkmark' ? LIVE.celebrate : 'none';
  var EVENTS = ['status', 'detected', 'confirming', 'paid', 'expired'];

  // The merchant's custom code (setting "Custom JavaScript"), run on every
  // developer event, inside try/catch: a bug in it must never break checkout.
  if (typeof LIVE.handler === 'function') {
    for (var ei = 0; ei < EVENTS.length; ei++) {
      (function (name) {
        document.addEventListener('receivify:' + name, function (e) {
          try { LIVE.handler(name, e.detail); } catch (err) { if (window.console) window.console.error('Receivify custom JavaScript:', err); }
        });
      })(EVENTS[ei]);
    }
  }

  function fire(name, detail) {
    try { document.dispatchEvent(new CustomEvent('receivify:' + name, { detail: detail })); } catch (err) { /* old browsers */ }
  }

  function reducedMotion() {
    try { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); } catch (err) { return false; }
  }

  function shortTx(txid) {
    txid = String(txid || '');
    return txid.length > 20 ? txid.slice(0, 8) + '…' + txid.slice(-8) : txid;
  }

  // A tiny self-contained confetti burst: one fixed canvas, ~1.5s, no library.
  function confetti(host, colors) {
    var c = document.createElement('canvas');
    var ctx = c.getContext && c.getContext('2d');
    if (!ctx) return;
    var w = window.innerWidth, h = window.innerHeight, dpr = window.devicePixelRatio || 1;
    c.className = 'receivify-live-confetti';
    c.setAttribute('aria-hidden', 'true');
    c.width = w * dpr; c.height = h * dpr;
    host.appendChild(c);
    ctx.scale(dpr, dpr);
    var bits = [];
    for (var i = 0; i < 140; i++) {
      bits.push({
        x: w / 2 + (Math.random() - 0.5) * w * 0.2, y: h * 0.35,
        vx: (Math.random() - 0.5) * 14, vy: -Math.random() * 13 - 4,
        r: Math.random() * Math.PI, vr: (Math.random() - 0.5) * 0.4,
        s: 5 + Math.random() * 6, color: colors[i % colors.length]
      });
    }
    var start = null, DURATION = 1500;
    function frame(ts) {
      if (start === null) start = ts;
      var p = (ts - start) / DURATION;
      ctx.clearRect(0, 0, w, h);
      ctx.globalAlpha = p > 0.7 ? Math.max(0, (1 - p) / 0.3) : 1;
      for (var j = 0; j < bits.length; j++) {
        var b = bits[j];
        b.vy += 0.45; b.vx *= 0.99; b.x += b.vx; b.y += b.vy; b.r += b.vr;
        ctx.save(); ctx.translate(b.x, b.y); ctx.rotate(b.r);
        ctx.fillStyle = b.color; ctx.fillRect(-b.s / 2, -b.s / 4, b.s, b.s / 2);
        ctx.restore();
      }
      if (p < 1) window.requestAnimationFrame(frame);
      else if (c.parentNode) c.parentNode.removeChild(c);
    }
    window.requestAnimationFrame(frame);
  }

  // An animated checkmark badge (receivify-live.css keeps it static under reduced motion).
  function checkmark(host) {
    var d = document.createElement('div');
    d.className = 'receivify-live-check';
    d.setAttribute('aria-hidden', 'true');
    d.innerHTML = '<svg viewBox="0 0 52 52" width="72" height="72"><circle cx="26" cy="26" r="24" fill="none"/><path fill="none" d="M15 27l7 7 15-16"/></svg>';
    host.appendChild(d);
    setTimeout(function () { if (d.parentNode) d.parentNode.removeChild(d); }, 2200);
  }

  function originOf(url) {
    var m = /^(https?:\/\/[^\/?#]+)/i.exec(url || '');
    return m ? m[1].toLowerCase() : '';
  }

  function init(root) {
    var statusUrl = root.getAttribute('data-status-url') || '';
    var thankyou = root.getAttribute('data-thankyou-url');
    var expiresAt = Date.parse(root.getAttribute('data-expires-at') || '');
    var pollMs = Math.max(2000, parseInt(root.getAttribute('data-poll-ms'), 10) || 4000);
    var status = root.getAttribute('data-status') || 'pending';
    var invoiceId = root.getAttribute('data-invoice-id') || '';
    var apiOrigin = (root.getAttribute('data-api-origin') || originOf(statusUrl)).toLowerCase();
    var walletUrl = root.getAttribute('data-wallet-url') || '';
    // countdown (mm:ss), clock ("Expires at 14:32") or both (setting "Invoice expiry display").
    var expiryMode = root.getAttribute('data-expiry-display') || 'countdown';
    var clock = '';
    if (expiresAt) {
      try { clock = new Date(expiresAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); } catch (err) { clock = ''; }
    }
    var clockText = clock ? t('expiresAt', 'Expires at %s').replace('%s', clock) : '';
    var q = function (sel) { return root.querySelector(sel); };
    var qa = function (sel) { return root.querySelectorAll(sel); };
    var statusEl = q('[data-receivify-status]');
    var confEl = q('[data-receivify-confirmations]');
    var countdowns = qa('[data-receivify-countdown]');
    var payEl = q('[data-receivify-pay]');
    var expiredEl = q('[data-receivify-expired]');
    var paidEl = q('[data-receivify-paid]');
    var walletBtns = qa('[data-receivify-wallet-pay]');
    var walletLinks = qa('[data-receivify-wallet-link]');
    var done = false;
    var submitted = false;
    var timer = null;
    var inFlight = false;

    function each(list, fn) { for (var i = 0; i < list.length; i++) fn(list[i]); }

    // QR image (data-receivify-qr): if it cannot load (blocked, offline, an
    // older server), hide it and show the note (data-receivify-qr-note) so the
    // customer copies the address instead. The inline onerror marks failures
    // that happened before this script ran.
    each(qa('img[data-receivify-qr]'), function (img) {
      function failed() {
        img.hidden = true;
        img.style.display = 'none';
        var box = img.parentNode;
        if (!box || !box.setAttribute) return;
        box.setAttribute('data-qr-failed', '');
        var note = box.querySelector('[data-receivify-qr-note]');
        if (note) note.hidden = false;
      }
      if (img.hasAttribute('data-failed')) failed();
      else img.addEventListener('error', failed);
    });

    // Copy buttons: copy the attribute's string exactly (the API's amount / address / txid).
    function bindCopy(btn) {
      btn.addEventListener('click', function () {
        var value = btn.getAttribute('data-receivify-copy');
        var labelEl = btn.querySelector('[data-receivify-copy-label]') || btn;
        var label = labelEl.textContent;
        var ok = function () {
          labelEl.textContent = t('copied', 'Copied');
          btn.setAttribute('data-copied', '');
          setTimeout(function () { labelEl.textContent = label; btn.removeAttribute('data-copied'); }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(value).then(ok, function () {});
        else {
          var ta = document.createElement('textarea'); ta.value = value; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
          document.body.appendChild(ta); ta.select();
          try { document.execCommand('copy'); ok(); } catch (err) { /* ignore */ }
          document.body.removeChild(ta);
        }
      });
    }
    each(qa('[data-receivify-copy]'), bindCopy);

    // "Pay with wallet": shown once the API has given a wallet_url.
    function setWalletUrl(url) {
      if (!url || !/^https?:\/\//i.test(url)) return;
      walletUrl = url;
      each(walletBtns, function (b) { b.hidden = false; });
    }
    each(walletBtns, function (b) {
      b.hidden = !walletUrl;
      b.addEventListener('click', function (e) {
        e.preventDefault();
        if (!walletUrl || done) return;
        var sep = walletUrl.indexOf('?') === -1 ? '?' : '&';
        var popup = null;
        try {
          popup = window.open(walletUrl + sep + 'origin=' + encodeURIComponent(window.location.origin), 'receivify_wallet', 'width=420,height=640');
        } catch (err) { popup = null; }
        // Popup blocked: the same wallet page in this tab. It returns to the
        // invoice's return_url (this store's thank-you page) when done.
        if (!popup || popup.closed) window.location.assign(walletUrl);
      });
    });

    // "Open in wallet": payment_uri / solana_pay_uri exactly as the API sent them.
    function setWalletLink(inv) {
      if (!inv || (!('payment_uri' in inv) && !('solana_pay_uri' in inv))) return;   // old server: keep what PHP rendered
      var uri = inv.payment_uri || inv.solana_pay_uri || '';
      if (uri && !WALLET_SCHEME.test(uri)) uri = '';
      each(walletLinks, function (a) {
        if (uri) a.setAttribute('href', uri);
        a.hidden = !uri;
      });
    }

    // Messages from the wallet popup. Only from the Receivify API's origin,
    // only ours, only for this invoice — and they NEVER mark anything paid.
    window.addEventListener('message', function (e) {
      if (!apiOrigin || String(e.origin).toLowerCase() !== apiOrigin) return;
      var d = e.data;
      if (!d || typeof d !== 'object' || d.source !== 'receivify' || !invoiceId || d.invoice_id !== invoiceId) return;
      if (d.type === 'tx_submitted') {
        submitted = true;
        root.setAttribute('data-wallet', 'submitted');
        try { fire('wallet_sent', Object.assign({}, detailOf(status, null), { txid: d.hash || null, chain: d.chain || null })); } catch (err) { /* never block the page */ }
        if (!done && statusEl && (status === 'pending' || status === 'partial')) statusEl.textContent = t('txSubmitted', 'Payment sent, confirming…');
        pollNow();
      } else if (d.type === 'status') {
        pollNow();
      }
    });

    /* ---- live status panel (txid + confirmations progress), 1.6.0 ---- */
    var lastInv = null;
    var live = null;   // { box, tx, bar, fill, label }
    var txKey = '';

    function livePanel() {
      if (live || (!LIVE.txid && !LIVE.progress)) return live;
      var box = document.createElement('div');
      box.className = 'receivify-live';
      box.setAttribute('data-receivify-live', '');
      box.hidden = true;
      var bar = null, fill = null, label = null, tx = null;
      if (LIVE.progress) {
        bar = document.createElement('div');
        bar.className = 'receivify-live__progress';
        label = document.createElement('div');
        label.className = 'receivify-live__label';
        var track = document.createElement('div');
        track.className = 'receivify-live__track';
        track.setAttribute('role', 'progressbar');
        fill = document.createElement('div');
        fill.className = 'receivify-live__fill';
        track.appendChild(fill);
        bar.appendChild(label);
        bar.appendChild(track);
        box.appendChild(bar);
      }
      if (LIVE.txid) {
        tx = document.createElement('div');
        tx.className = 'receivify-live__txs';
        box.appendChild(tx);
      }
      live = { box: box, tx: tx, bar: bar, fill: fill, label: label };
      placeHome(box);
      return live;
    }

    // Home: right after the status line (or at the end of the pay box).
    function placeHome(box) {
      var anchor = q('[data-receivify-status-box]');
      if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(box, anchor.nextSibling);
      else (payEl || root).appendChild(box);
    }

    function confOf(inv) {
      var c = inv && typeof inv.confirmations === 'number' ? inv.confirmations : null;
      var req = inv && typeof inv.confirmations_required === 'number' ? inv.confirmations_required : null;
      // The server stores 999 for "confirmed"; never show "999 of 6".
      if (c !== null && req !== null && c > req) c = req;
      return { c: c, req: req, finalized: !!inv && inv.finality === 'finalized' };
    }

    function firstTx(inv) {
      var p = inv && inv.payments && inv.payments.length ? inv.payments[0] : null;
      return p && p.txid ? String(p.txid) : '';
    }

    function txRow(p) {
      var row = document.createElement('div');
      row.className = 'receivify-live__tx';
      var lab = document.createElement('span');
      lab.className = 'receivify-live__txlabel';
      lab.textContent = t('txLabel', 'Transaction');
      var code = document.createElement('code');
      code.className = 'receivify-live__txid';
      code.title = String(p.txid);
      code.textContent = shortTx(p.txid);
      var copy = document.createElement('button');
      copy.type = 'button';
      copy.className = 'receivify-live__copy';
      copy.setAttribute('data-receivify-copy', String(p.txid));
      copy.textContent = t('copy', 'Copy');
      bindCopy(copy);
      row.appendChild(lab); row.appendChild(code); row.appendChild(copy);
      if (p.explorer_url && /^https:\/\//i.test(String(p.explorer_url))) {
        var a = document.createElement('a');
        a.className = 'receivify-live__explorer';
        a.href = String(p.explorer_url);
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        a.textContent = t('viewExplorer', 'View on explorer');
        row.appendChild(a);
      }
      return row;
    }

    function renderLive(next, inv) {
      var lp = livePanel();
      if (!lp || !inv) return;
      var paidNow = next === 'paid' || next === 'swept';
      var active = next === 'confirming' || next === 'partial';
      // Paid: designs hide the pay box and show [data-receivify-paid]; keep the txid visible there.
      if (paidNow && paidEl && lp.box.parentNode !== paidEl) paidEl.appendChild(lp.box);
      else if (!paidNow && paidEl && lp.box.parentNode === paidEl) placeHome(lp.box);
      var shown = false;
      if (lp.tx) {
        var pays = inv.payments && inv.payments.length ? inv.payments.slice(0, 3) : [];
        var key = '';
        for (var i = 0; i < pays.length; i++) key += String(pays[i] && pays[i].txid) + '|' + String(pays[i] && pays[i].explorer_url) + ';';
        if (key !== txKey) {
          txKey = key;
          while (lp.tx.firstChild) lp.tx.removeChild(lp.tx.firstChild);
          for (var k = 0; k < pays.length; k++) if (pays[k] && pays[k].txid) lp.tx.appendChild(txRow(pays[k]));
        }
        lp.tx.hidden = !lp.tx.firstChild || !(active || paidNow);
        shown = shown || !lp.tx.hidden;
      }
      if (lp.bar) {
        var cf = confOf(inv);
        var showBar = false;
        var track = lp.fill.parentNode;
        if (active && cf.finalized) {
          showBar = true;
          lp.bar.setAttribute('data-indeterminate', '');
          lp.fill.style.width = '';
          track.removeAttribute('aria-valuenow');
          lp.label.textContent = t('finalising', 'Waiting for the network to finalise');
        } else if ((active || paidNow) && cf.req !== null && cf.req > 0) {
          showBar = true;
          var have = paidNow ? cf.req : (cf.c === null ? 0 : cf.c);
          lp.bar.removeAttribute('data-indeterminate');
          lp.fill.style.width = Math.round((have / cf.req) * 100) + '%';
          lp.label.textContent = t('progressOf', '%1$d of %2$d confirmations').replace('%1$d', have).replace('%2$d', cf.req);
          track.setAttribute('aria-valuemin', '0');
          track.setAttribute('aria-valuemax', String(cf.req));
          track.setAttribute('aria-valuenow', String(have));
        }
        lp.bar.hidden = !showBar;
        shown = shown || showBar;
      }
      lp.box.hidden = !shown;
    }

    /* ---- status text overrides + developer events, 1.6.0 ---- */
    function detailOf(next, inv) {
      var src = inv || lastInv || {};
      var cf = confOf(src);
      var amountEl = q('[data-receivify-amount]');
      return {
        invoiceId: invoiceId || src.id || '',
        orderId: LIVE.orderId != null ? String(LIVE.orderId) : '',
        status: next,
        confirmations: cf.c,
        required: cf.req,
        txid: firstTx(src) || null,
        amount: src.amount_decimal != null ? String(src.amount_decimal) : (amountEl ? amountEl.textContent : null),
        asset: src.asset || null,
        chain: src.chain || null
      };
    }

    // The merchant's wording (setting "Status messages"), or null for the built-in text.
    function message(next, inv) {
      var src = inv || lastInv;
      var cf = confOf(src);
      var key = next === 'confirming' ? (cf.c ? 'confirming' : 'detected')
        : (next === 'paid' || next === 'swept') ? 'paid' : next === 'expired' ? 'expired' : '';
      var custom = key && typeof LIVE_MSG[key] === 'string' ? LIVE_MSG[key] : '';
      if (!custom) return null;
      return custom
        .replace(/\{confirmations\}/g, cf.c === null ? '0' : String(cf.c))
        .replace(/\{required\}/g, cf.req === null ? '' : String(cf.req))
        .replace(/\{txid\}/g, shortTx(firstTx(src)));
    }

    var said = { status: null, conf: null, detected: false, paid: false, expired: false, underpaid: false, cancelled: false };
    function announce(next, inv) {
      var d = detailOf(next, inv);
      var changed = next !== said.status;
      if (changed) fire('status', d);
      if (!said.detected && (next === 'confirming' || next === 'partial' || next === 'paid' || next === 'swept' || d.txid)) {
        said.detected = true;
        fire('detected', d);
      }
      if ((next === 'confirming' || next === 'partial') && (changed || d.confirmations !== said.conf)) fire('confirming', d);
      if ((next === 'paid' || next === 'swept') && !said.paid) { said.paid = true; fire('paid', d); }
      if (next === 'expired' && !said.expired) { said.expired = true; fire('expired', d); }
      // Less than the full amount arrived (the customer can still top up).
      if (next === 'partial' && !said.underpaid) { said.underpaid = true; fire('underpaid', d); }
      if (next === 'cancelled' && !said.cancelled) { said.cancelled = true; fire('cancelled', d); }
      said.status = next;
      said.conf = d.confirmations;
    }

    var celebrated = false;
    function celebrate() {
      if (celebrated || CELEBRATE === 'none') return;
      celebrated = true;
      if (CELEBRATE === 'confetti' && !reducedMotion() && window.requestAnimationFrame) {
        var accent = '';
        try {
          var cs = window.getComputedStyle(root);
          accent = (cs.getPropertyValue('--rd-accent') || cs.getPropertyValue('--receivify-accent') || '').trim();
        } catch (err) { accent = ''; }
        confetti(root, [accent || '#111827', '#f59e0b', '#10b981', '#3b82f6', '#ef4444', '#a855f7']);
      } else {
        checkmark(root);   // also the reduced-motion fallback for confetti
      }
    }

    function render(next, inv, quiet) {
      status = next;
      if (inv) lastInv = inv;
      root.setAttribute('data-status', next);
      if (statusEl) {
        var custom = submitted && next === 'pending' ? null : message(next, inv);
        statusEl.textContent = custom !== null ? custom : (submitted && next === 'pending' ? t('txSubmitted', 'Payment sent, confirming…') : t(next, next));
      }
      if (confEl) {
        var c = confOf(inv).c;
        // With the progress bar on, the inline "(n confirmations)" steps aside.
        confEl.textContent = !LIVE.progress && c !== null && (next === 'confirming' || next === 'partial') ? '(' + t('confirmations', '%d confirmation(s)').replace('%d', c) + ')' : '';
      }
      renderLive(next, inv);
      if (next === 'expired' || next === 'cancelled') {
        done = true;
        if (payEl) payEl.hidden = true;
        if (paidEl) paidEl.hidden = true;
        if (expiredEl) expiredEl.hidden = false;
      }
      if (next === 'paid' || next === 'swept') {
        done = true;
        if (paidEl) { paidEl.hidden = false; if (payEl) payEl.hidden = true; }
        each(walletBtns, function (b) { b.disabled = true; });
        celebrate();
        if (thankyou) setTimeout(function () { window.location.assign(thankyou); }, CELEBRATE === 'none' ? 1500 : 2500);
      }
      if (!quiet) announce(next, inv);
      if (!quiet || !inv) {
        try { root.dispatchEvent(new CustomEvent('receivify:status', { detail: inv || { status: next } })); } catch (err) { /* old browsers */ }
      }
    }

    function tick() {
      if (!expiresAt) return;
      var left = expiresAt - Date.now();
      if (left <= 0) {
        each(countdowns, function (el) { el.textContent = '0:00'; });
        // The clock ran out; a payment already seen keeps the invoice open.
        if (status === 'pending' && !done && !submitted) render('expired', null);
        return;
      }
      var m = Math.floor(left / 60000), s = Math.floor((left % 60000) / 1000);
      var mmss = m + ':' + (s < 10 ? '0' : '') + s;
      var text = mmss;
      if (expiryMode === 'clock' && clockText) text = clockText;
      else if (expiryMode === 'both' && clockText) text = mmss + ' · ' + clockText;
      each(countdowns, function (el) {
        el.textContent = text;
        el.classList.toggle('is-urgent', left < 5 * 60000);
      });
    }

    function schedule(wait) {
      if (timer) clearTimeout(timer);
      timer = setTimeout(poll, wait);
    }
    function pollNow() { if (!inFlight) schedule(0); }

    function poll() {
      timer = null;
      if (done || !statusUrl || inFlight) return;
      inFlight = true;
      var xhr = new XMLHttpRequest();
      xhr.open('GET', statusUrl, true);
      xhr.onload = function () {
        inFlight = false;
        var wait = pollMs;
        if (xhr.status === 429) {
          var ra = parseInt(xhr.getResponseHeader('Retry-After'), 10);
          wait = Math.max(pollMs, (ra || 10) * 1000);
        } else if (xhr.status === 200) {
          try {
            var inv = JSON.parse(xhr.responseText);
            if (inv && inv.wallet_url) setWalletUrl(String(inv.wallet_url));
            setWalletLink(inv);
            // Every poll re-renders: confirmations and txids change without a status change.
            if (inv && inv.status) render(inv.status, inv);
          } catch (err) { /* keep polling */ }
        }
        if (!done) schedule(wait);
      };
      xhr.onerror = function () { inFlight = false; if (!done) schedule(pollMs * 2); };
      xhr.send();
    }

    root.receivifySetStatus = function (next, inv) {
      celebrated = false;   // the preview may show "Paid" more than once
      if (next === 'submitted') { submitted = true; root.setAttribute('data-wallet', 'submitted'); next = 'pending'; }
      render(next, inv || {
        status: next, confirmations: next === 'confirming' ? 1 : 0, confirmations_required: 3, finality: 'confirmations',
        payments: next === 'pending' || next === 'expired' || next === 'cancelled' ? [] : [{ txid: '9f2c41d07be35a6c18e4f0b2d9a7c3e5f61b08a4c2d7e9f3a5b1c6d8e0f2a4b6', confirmations: 1, explorer_url: null }]
      });
    };

    // First paint is what the server rendered: no developer events yet (the
    // first poll, a second later, announces with the full invoice).
    render(status, null, true);
    tick();
    setInterval(tick, 1000);
    if (statusUrl) schedule(1000);
  }

  function boot() {
    var roots = document.querySelectorAll('[data-receivify-root]');
    for (var i = 0; i < roots.length; i++) init(roots[i]);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
