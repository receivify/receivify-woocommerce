# Receivify for WooCommerce

[![CI](https://github.com/receivify/receivify-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/receivify/receivify-woocommerce/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/receivify/receivify-woocommerce)](https://github.com/receivify/receivify-woocommerce/releases/latest)
[![License: GPLv2 or later](https://img.shields.io/badge/license-GPLv2%2B-a3e635.svg)](LICENSE)

Accept Bitcoin, Ethereum, USDT, USDC and other crypto in your WooCommerce store with [Receivify](https://receivify.io).
Customers pay on a hosted checkout, the payment is checked on the blockchain, and the money is forwarded
straight to **your own wallet**, minus a 1% fee. Non-custodial, no ID checks, signed webhooks mark orders paid.

This repository is the full, readable source of the official plugin, so you can audit exactly what runs in your store.

## Requirements

- WordPress 5.8 or newer
- WooCommerce 6.0 or newer (HPOS and the block checkout are supported)
- PHP 7.2 or newer
- A Receivify account (free) with an API key and webhook secret

## Install

1. Download `receivify-woocommerce.zip` from the [latest release](https://github.com/receivify/receivify-woocommerce/releases/latest)
   (or from [receivify.io/plugins/receivify-woocommerce.zip](https://receivify.io/plugins/receivify-woocommerce.zip)).
2. In WordPress go to **Plugins → Add New → Upload Plugin**.
3. Upload `receivify-woocommerce.zip` and click **Install Now**, then **Activate**.
4. Go to **WooCommerce → Settings → Payments → Receivify (Crypto)**.

## Configure

In your Receivify dashboard create an **API key** (Dashboard → API keys) and copy your **webhook secret**
(Dashboard → Webhooks), then paste both into the plugin settings. The webhook URL (`https://your-store.com/?wc-api=receivify_webhook`) is sent with every invoice automatically, so there is nothing to paste.

## Test before going live

1. In the Receivify dashboard open **Webhooks → Send test** and check your store accepts the signed message.
2. Place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees),
   pay it from your own wallet, and watch the order move to paid when the webhook lands.

## Support

- Website: https://receivify.io
- Documentation: https://receivify.io/docs
- Terms of service: https://receivify.io/terms
- Integration guide: https://receivify.io/integrations/woocommerce
- Help: https://receivify.io/support
- Issues with this plugin: [open an issue](https://github.com/receivify/receivify-woocommerce/issues)

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Security

Please report vulnerabilities privately to **security@receivify.io** (see our
[disclosure policy](https://receivify.io/bug-bounty)). Do not open public issues for security problems.

## License

GPLv2 or later. See [LICENSE](LICENSE).

---

## Detailed guide

Accept Bitcoin & crypto in WooCommerce via Receivify. Non-custodial: funds settle
to your own payout addresses; the store only ever sees a hosted checkout URL and a
signed webhook.

## How it works
1. At checkout the customer picks a coin in the Receivify payment box: a grid of
   radio cards, each with the coin's official logo and its network as a small
   badge (USDT with a Tron or an Ethereum badge). Same picker in the classic
   checkout, the block checkout and on the order-pay page. It lists the coins
   you ticked under **Accepted coins** (any of 70+ coin/network pairs: BTC, ETH
   on Ethereum/Base/Arbitrum/Optimism/Linea, USDT and USDC on every network,
   SOL, LTC, DOGE, XMR, ...), minus any your Receivify account cannot settle
   right now (from `GET /api/v1/assets`, cached 10 minutes). The choice is
   re-checked server-side against that list. With **One fixed coin** there is no
   picker.
2. The plugin creates a **fiat-priced** Receivify invoice (`POST /api/v1/invoices`
   with `amount_fiat` + the store currency, plus `asset`/`chain`). Receivify locks
   the crypto rate.
3. **Checkout display**:
   - **Redirect to Receivify** (default): the customer pays on Receivify's hosted
     page (`/pay/…`). Once paid it shows **Back to store** and returns them to the
     order-received page after a 3-second countdown they can stop (`return_url`).
     If it expires they get a button back to the order-pay page (`cancel_url`).
   - **Show on my store**: the customer stays on your order-pay page, which shows
     the address, QR code, exact amount (copy buttons), a countdown and live
     status. It polls Receivify's public, read-only status endpoint from the
     browser and goes to your normal thank-you page when the invoice is paid.
4. When the payment settles, Receivify POSTs a **signed** webhook to
   `https://yourstore/?wc-api=receivify_webhook`. The plugin verifies the
   `x-receivify-signature` HMAC before calling `payment_complete()` on the order.

## Install
1. Copy the `receivify-payments/` folder into `wp-content/plugins/` (or upload
   `receivify-woocommerce.zip` under Plugins → Add New → Upload). Needs PHP 7.2+,
   WordPress 5.8+ and WooCommerce 6.0+; an admin notice explains what is missing.
2. Activate **Receivify Payments** in WP admin → Plugins.
3. WooCommerce → Settings → Payments → **Receivify (Crypto)** → Manage. The
   screen has six tabs on one form (one **Save changes** saves every tab; the
   open tab is in the URL, e.g. `#receivify-appearance`, and remembered). Each
   tab starts with a "Right now:" sentence, groups its fields under small
   headings, and keeps the rare ones under **More options**. A tab shows a red
   badge when something there needs attention ("Not connected", "No
   payout-ready coins", "Needs fixing").
   - **Connection**: on/off switch, *API key* (`rcv_live_…`, dashboard → API
     keys), *Webhook secret* (`whsec_…`, with this store's webhook address),
     *Test connection* / *Send test webhook*, **Your Receivify account** (plan,
     fee and next fee level, features unlocked/locked and how to unlock them,
     payouts, held payments, webhook health, 30-day activity, links; from
     `GET /api/v1/account`, cached 5 minutes, hidden on servers without it) and
     the read-only payout addresses. More options: Receivify address (API URL),
     old webhook secret (only during a rotation).
   - **Coins**: *Customers choose* (default) or *One coin only*; **Accepted
     coins** is a grid grouped by category (Popular, Stablecoins, Bitcoin &
     payments coins, Ethereum & L2 native, DeFi & other tokens, Wrapped &
     bridged, Meme) with *Select all / None* per category, a search box and a
     selected count. Default: BTC, LTC, ETH, USDT (Tron), USDT (Ethereum), USDC
     (Base), SOL.
   - **Checkout**: where customers pay (Receivify's page or your store), the
     payment page design cards with Preview, "Back to your store after N
     seconds" (0 = a Back to store button only), and the page they come back to
     (thank-you page or a custom URL with `{order}` / `{key}`).
   - **Appearance**: at checkout (name, text, icon, order button text), colours
     (match my theme / dark / follow the device; main, text and background
     colours), coin list (cards / list / dropdown, logos, network marks, full
     names, groups), payment page pieces (QR, copy buttons, time limit and how
     it is shown, live status, wallet and explorer links), your own texts
     (placeholders `{coin}`, `{symbol}`, `{amount}`, `{order}`). More options:
     corner roundness, text size, **Custom CSS** (HTML and `@import` removed,
     every selector prefixed with `.receivify-scope`).
   - **Order handling**: the WooCommerce status for each payment step (never
     moves a paid order back), smallest / largest order total, billing
     countries, the payment details email, order notes. More options: the rarer
     statuses, when stock is reduced, currencies and shipping methods.
   - **Advanced**: test coins (allowlisted test merchants; shown to logged-in
     shop managers only), debug log, the last payment update received, export /
     import of the non-secret settings (JSON). More options: delete settings on
     uninstall.

   Every default keeps the 1.3 behaviour; 1.5.1 only relabelled and regrouped
   the settings (same option keys and values).

   **Upgrading from 1.1 / 1.2** migrates automatically on first load: a single
   "Settlement coin" becomes *One fixed coin* with the same coin (nothing changes
   for your customers); the 1.2 "Let the customer choose" keeps its coins (an
   empty "Coins offered" becomes the 26 coins it used to mean).

   **Logos are bundled** in `assets/coins/` and `assets/chains/`: the checkout
   never loads an image from Receivify (no third-party request, works offline).
   The list and logos are generated from Receivify's own ticker list, so the
   plugin only offers pairs the invoice API accepts.
4. Save, then press **Test connection** (Connection tab). In your Receivify dashboard open **Webhooks → Send test** (or press **Send test webhook**) to confirm your store accepts the signed message, then place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees) and pay it from your own wallet.

## Payment details on the order (1.6.3)

Every order paid with Receivify carries a **Receivify payment** panel:

- **Order total (locked)** — the invoice's own fiat amount and currency, fixed
  when the invoice was created. Never a live conversion.
- **Crypto amount** — amount, symbol and network, e.g. *25.123 USDC on Base*,
  and what was received (with its value at that same locked rate).
- **Transactions** — every incoming payment (partial payments and top-ups add
  more), shortened for display with a **Copy** button and a link to the block
  explorer Receivify returns for that chain (`payments[].explorer_url`; only
  `http`/`https` links are ever printed). Confirmations per transaction.
- **Status**, **paid time**, and an honest **Underpaid: … short** /
  **Overpaid: … extra** line when the amount does not match.

The details are stored on the order from the signed webhook (which now carries
`asset`, `chain`, `decimals`, the locked fiat and `payments[]`), so the order
pages make no API call. Later webhooks refresh them (more confirmations, extra
payments). Repeated webhooks change nothing and add no note: each new
transaction gets exactly one order note, with its explorer link. A webhook from
an older Receivify without `payments` costs one read of the public status
endpoint instead.

Where it appears: the admin order screen (a **Receivify payment** box in the
sidebar, HPOS and legacy order storage), the customer's thank-you page and
**My account → Orders → View** (after the order table). While a payment is
still open the panel refreshes from `GET /api/public/invoices/{id}` at most
once a minute (the on-site checkout's thank-you redirect, the order screens);
a finished payment never calls the API. Stored in the order meta
`_receivify_payment` (`_receivify_noted_txids` keeps the notes idempotent).

## Live status and developer hooks (1.6.0)

**Checkout → Live status** (only when customers pay on your store; all off by
default): show the transaction ID once the payment is seen (short ID, Copy,
"View on explorer"), a confirmations progress bar ("2 of 6 confirmations", or
"Waiting for the network to finalise" on Ethereum, Base, Solana, Tron and
other chains that finalise rather than count), and a celebration when paid
(nothing / confetti / checkmark; confetti becomes the checkmark for visitors
who prefer reduced motion). Under *More options*: your own wording for the
status messages (payment seen / confirming / paid / time ran out) with the
placeholders `{confirmations}`, `{required}` and `{txid}`. Works in every
design and follows the Appearance colours. Data comes from the public status
endpoint's `payments`, `confirmations_required` and `finality` fields.

### Browser events (always on)

The order-pay page dispatches `CustomEvent`s on `document`:

| Event | When |
| --- | --- |
| `receivify:status` | every status change |
| `receivify:detected` | once, when a payment is first seen |
| `receivify:confirming` | on entering "confirming" and on every confirmation change |
| `receivify:paid` | once, when paid |
| `receivify:expired` | once, when the time to pay ran out |
| `receivify:underpaid` | once, when less than the full amount has arrived (the customer can still top up) |
| `receivify:cancelled` | once, when the invoice is cancelled |
| `receivify:wallet_sent` | the customer sent from the "Pay with wallet" popup, before the network sees it (`detail.txid` is the hash) |

`event.detail` is `{ invoiceId, orderId, status, confirmations, required, txid,
amount, asset, chain }` (`required` is `null` on chains that finalise; `txid`
is `null` until a real transaction is seen). Events describe what that page
load saw (a reload fires them again) and never change the order: only the
signed webhook does.

```js
document.addEventListener('receivify:paid', function (e) {
  gtag('event', 'purchase', { transaction_id: e.detail.orderId });
});
```

**Advanced → Custom JavaScript (runs on these events)**: code typed here runs
on the order-pay page only, as `function (event, detail) { … }` for each event
above (`event` is `detected`, `confirming`, `paid`, `expired` or `status`),
inside `try/catch`, so a bug in it cannot break checkout. Only a user with the
WordPress `unfiltered_html` capability can save it (others see it read-only,
and an import by them leaves it unchanged). It is output as a JSON-escaped
string compiled with `new Function`, so nothing in it can break out of the
`<script>` element; a Content-Security-Policy without `'unsafe-eval'` blocks
only this code.

### Server-side hook

```php
add_action('receivify_payment_status', function (WC_Order $order, string $status, array $data) {
    // $status: confirming, partial, paid, swept, expired, cancelled, failed
    // $data: the webhook's invoice, plus $data['event'] (e.g. "invoice.paid")
}, 10, 3);
```

Runs after the plugin has applied a signed, de-duplicated `invoice.*` webhook
to the order (never twice for one delivery).

### Reloading the payment page

An order moved to *On hold* while its payment confirms stays payable on the
order-pay page (filter `woocommerce_valid_order_statuses_for_payment`, our
orders with a Receivify invoice only), so a reload shows the live status rather
than WooCommerce's "cannot be paid for" error, and never a second invoice. A
paid order's order-pay URL redirects to the thank-you page. An order the plugin
cancelled because its invoice expired shows "start a new payment"; starting one
returns the order to *Pending payment*.

## Payment page designs (1.5.0)
With Checkout display **Show on my store**, pick a look under **On-site checkout
page → Payment page design**. Each card has a thumbnail and a **Preview** link
that opens a sample rendering in a new tab (admin only, dummy data, it never
contacts Receivify; a toolbar switches between waiting, wallet sent,
confirming, paid and expired).

| Design | Layout |
|---|---|
| Original (default) | The 1.4 page: QR beside amount and address. Keeps your existing `receivify/checkout.php` override. |
| Classic card | One centred card: QR on top, amount and address below, a status pill. |
| Split | Order summary on the left, payment on the right; stacks (payment first) in a narrow container. |
| Receipt | A paper receipt: perforated edges, dashed dividers, monospace amounts, a PAID stamp. |
| Steps | Send → Confirming → Paid as a vertical progress; the current step is open. |
| Compact | A dense panel for minimal themes; the QR opens from a "Show QR code" toggle. |

All of them use the Appearance settings (accent, text and background colour,
corner radius, light / dark / auto theme, font size) and the "Pieces shown"
switches, and every one has a primary **Pay with wallet** button (see below).
They are neutral, 1px-bordered, lightly shadowed cards in the Inter / system
font stack, with focus rings, `prefers-reduced-motion` and RTL (logical CSS
properties) handled.

- Each design is `templates/receivify/designs/<slug>/checkout.php` plus
  `style.css`. Override either in `yourtheme/woocommerce/receivify/designs/<slug>/`;
  a theme `style.css` there replaces the plugin's.
- Every rule is scoped under `.receivify-d-<slug>`, so a theme cannot clash
  with it. Tweak one from your theme, for example
  `.receivify-d-classic { --rd-radius: 4px; }`, or set the `--receivify-*`
  variables as for the original page.
- The data contract (the template variables) is the same for all designs and
  is documented at the top of `templates/receivify/checkout.php`. The amount,
  address and wallet links are the API's own strings (`amount_decimal`,
  `address`, `payment_uri` / `solana_pay_uri`), never recomputed, and the copy
  buttons copy exactly those strings.

### Pay with wallet (browser and dApp wallets)
The button opens Receivify's wallet-only page (`wallet_url` from the invoice,
or from the first status poll) in a 420×640 popup, passing this store's
origin. If the popup is blocked, the same page opens in this tab and returns
to the order-received page when done. While the popup is open the page listens
for `postMessage` events, accepting only those whose origin is the Receivify
API URL's and whose `source` is `receivify` and `invoice_id` is this invoice:
on `tx_submitted` it shows "Payment sent, confirming…" and polls the status at
once. **A message never marks anything paid**: only the polled status moves
the page on, and only the signed webhook moves the order. "Open in wallet"
(mobile wallets) uses only `payment_uri` / `solana_pay_uri` from the API and
is hidden when both are null.

## After payment on the Receivify page (1.5.0, one field since 1.5.1)
Checkout → **Back to your store after N seconds** (redirect mode): 0–30,
default 3 (what the hosted page always did); 0 shows a *Back to store* button
only. Sent as `return_redirect_seconds` on invoice create; the value is
validated as a whole number and clamped to 0–30. 1.5.0 had two settings for
this; a store that chose "button only" is migrated to 0 seconds, and
`return_mode` is still stored (derived from the delay).

## Payout addresses (1.5.0)
Receivify only invoices a coin whose network has an active payout address
(otherwise it answers 409 `payout_address_missing`). Connection → **Payout
addresses** shows, read-only, each network's status (✅ set, ❌ missing, ⏳
change pending until a date), the masked address and the coins it covers, a
**Refresh** button and **Change in your Receivify dashboard**.

There is deliberately no way to edit a payout address from the plugin: the API
key is stored on the store's server, and anything that can read it must never
be able to redirect your funds. Change addresses in the Receivify dashboard.

- Coins without an active payout address are never shown at checkout (next to
  the "can settle now" filter); the accepted-coins grid marks them *needs
  payout address*.
- If none of the accepted coins is ready, the gateway is hidden at checkout
  (classic and block), an admin notice explains what to set, and saving with
  *Enabled* ticked shows a warning.
- The status is cached for 5 minutes (**Refresh** re-reads it). If Receivify
  cannot be reached, the last known state is used for up to an hour; after
  that no coin is offered (fail safe).
- If an invoice is still refused with `payout_address_missing`, the customer
  sees "This coin isn't available right now, please choose another" and the
  cached status is re-read.

## Designing the on-site checkout
"Show on my store" is rendered from WooCommerce templates, so you can restyle or
rebuild it without editing the plugin:

- **Templates**: copy any of these from `receivify-payments/templates/receivify/`
  into `yourtheme/woocommerce/receivify/` and edit:
  - `checkout.php`: address, QR, amount, timer, live status, "start a new payment".
  - `coin-options.php`: the radio cards themselves (checkout, block checkout
    markup mirrors it, order-pay page).
  - `coin-picker.php`: the order-pay coin choice (and the retry screen after an expiry).
  - `continue.php`: redirect mode, invoice still open (the customer pressed Back).

  Keep the `data-receivify-*` attributes. The script finds elements by them, so
  all classes and markup are yours to change.
- **CSS variables** on `.receivify-checkout`: `--receivify-accent`,
  `--receivify-accent-text`, `--receivify-bg`, `--receivify-surface`,
  `--receivify-text`, `--receivify-muted`, `--receivify-border`,
  `--receivify-radius`, `--receivify-font`, `--receivify-mono`,
  `--receivify-success`, `--receivify-warning`, `--receivify-warning-bg`.
  Example: `.receivify-checkout { --receivify-accent: #0a7cff; --receivify-radius: 4px; }`
- **Coin picker variables** on `.receivify-coins` (it sits outside
  `.receivify-checkout` on the checkout page): `--receivify-accent` (selected
  border, focus ring), `--receivify-coin-bg`, `--receivify-coin-selected-bg`,
  `--receivify-coin-columns` (default auto-fill), `--receivify-coin-min` (card
  min width, 148px), `--receivify-coin-gap`, plus `--receivify-border`,
  `--receivify-muted`, `--receivify-radius`, `--receivify-font`.
- **Actions**: `receivify_checkout_before` / `receivify_checkout_after`
  (`$order`, `$invoice`), `receivify_coin_picker_before` /
  `receivify_coin_picker_after` (`$order`).
- **Filters**: `receivify_checkout_coins` (ticker => label shown to the customer),
  `receivify_coin_catalogue` (the whole list, ticker => [asset, chain, label]),
  `receivify_invoice_request` (the create body, `$order`, `$ticker`),
  `receivify_checkout_template_args`, `receivify_poll_interval_ms` (default 4000),
  `receivify_checkout_strings` (status texts for the script).
- **JavaScript**: the root element fires a `receivify:status` CustomEvent on every
  status change, with the public invoice as `event.detail`.
- The status endpoint is `GET <API URL>/api/public/invoices/<id>`: no API key,
  CORS-enabled, returns only status, address, amount, asset, chain, expiry and
  confirmations, rate-limited per visitor IP (120 a minute).

## Notes
- The invoice `reference` is `wc-<store token>-<order id>`, and
  `wc-<store token>-<order id>-a<n>` for a later payment attempt. The store token is a
  random value created once per install (option `receivify_store_token`), so two
  shops on one Receivify account, or a reinstalled shop that restarts its order
  numbers, never collide. The webhook maps the reference back to the order and
  ignores another shop's. Invoices created before 1.1.0 used the bare order id
  and are still recognised.
- **Retries (1.2.0).** Receivify returns the SAME invoice for a repeated
  `reference` or `Idempotency-Key`, even after it expired. So the plugin keeps an
  attempt counter (`_receivify_attempt` order meta). While the current invoice is
  still open it is reused, so a double-click or the Back button never creates a
  second one. Once it has expired, been cancelled or failed, or the customer picks
  a different coin, the next payment uses a new attempt and a fresh invoice. The
  `Idempotency-Key` is the attempt's reference plus a hash of total, currency and
  coin. Webhooks for an earlier attempt never cancel an order that a newer attempt
  is paying (a payment on any attempt still completes it).
- Events handled: `invoice.paid` / `invoice.swept` / `sweep.sent` → order
  complete; `invoice.confirming` → pending order moved to **On hold** (not paid;
  stops WooCommerce's hold-stock timer cancelling it mid-confirmation);
  `invoice.partial*` → underpaid note and On hold; `invoice.expired` /
  `invoice.cancelled` → order cancelled; `invoice.failed` → order failed (the
  last two never touch an order that is already paid). Unknown event names are
  acknowledged and ignored.
- Signature scheme: `x-receivify-signature: t=<ts>,v1=<hmac-sha256(secret, "ts.body")>`
  over the **raw** request body. A timestamp more than 5 minutes out is rejected.
- **Previous webhook secret**: fill this in only while a rotation is inside its
  grace window (24h by default). Receivify signs with the current secret, but the
  previous one stays acceptable until `prev_expires_at`, so the receiver must try
  both. Clear the field afterwards.
- The webhook envelope is `{ event, sequence, created_at, data }` — `data` is the
  invoice. Delivery is at-least-once, so the plugin de-duplicates on
  `(event, sequence)` in the `_receivify_seen_events` order meta before acting.
- Works with both the **block checkout** (the default on new WooCommerce stores
  since 8.3) and the classic `[woocommerce_checkout]` shortcode, and declares
  compatibility with High-Performance Order Storage.
- Receivify rejects a non-https `callback_url` in production, so the store's
  site URL must be https or checkout fails with `callback_url must be https`.
- `return_url` / `cancel_url` are only sent when the store is on https
  (Receivify accepts https only). A plain-http dev store gets no Back to store
  button.
- The customer picks the coin on your store, before the invoice exists. A
  Receivify invoice carries one coin and one deposit address, so the plugin
  creates it once the customer has chosen.
- **Order statuses.** Each event's WooCommerce status is a setting with the 1.3
  value as default. Whatever is chosen, an order that is already paid
  (Processing, Completed, any status in `woocommerce_order_is_paid_statuses`),
  refunded, or in a fulfilment status (`shipped`, `delivered`, … — filter
  `receivify_protected_statuses`) is never moved back; it only gets a note.
  *Payment detected* and *Underpaid* only move an order that is still Pending
  payment. *Paid* only moves forward (Processing → Completed).
- **Changing coin.** "Pay with a different coin" opens the coin picker on the
  order-pay page (`?receivify_change=1`), even while the current invoice is
  open. Picking another coin cancels the unpaid invoice and starts a new
  attempt; once money has been seen the open invoice is kept.

## Developer

- **Debug log**: WooCommerce → Status → Logs, source `receivify`. Off by
  default. Keys, secrets and signatures are never written (context is redacted
  by key name and by value prefix).
- **WooCommerce → Status → System status** has a *Receivify* table (version,
  settings version, key/secret saved, secret format, webhook URL, last webhook
  and its result, HPOS in use…), included in the status report you copy for
  support.
- **Settings migrations** are versioned (`receivify_settings_version`); each
  step runs once and fills new settings with values that keep the old
  behaviour.
- **Translations**: text domain `receivify-payments`, template
  `languages/receivify-payments.pot` (generated by `scripts/build-pot.mjs` in the
  Receivify repo when the zip is built).
- **Uninstall** removes the plugin's options only when *Delete all Receivify
  settings when the plugin is deleted* is ticked. Orders are never touched.
- More filters: `receivify_is_available` (bool, `$gateway`, `$order|null`),
  `receivify_explorer_url` (string, `$invoice`), `receivify_protected_statuses`.
- Classes: `WC_Gateway_Receivify` (includes/class-wc-gateway-receivify.php),
  `Receivify_Settings`, `Receivify_Coins`, `Receivify_Appearance`,
  `Receivify_Designs`, `Receivify_Payouts`, `Receivify_Admin`, `Receivify_Api`,
  `Receivify_Logger`.

## Changelog

### 1.6.4
- Fee Guard (opt-in in your Receivify dashboard): a coin whose network fee is unusually high is left out of the checkout coin picker for a while and returns by itself. Read from the existing assets answer (`fee_guard.hidden`), no extra request. Never empties the picker, never touches a fixed coin or a sandbox coin, never refuses a payment.

### 1.6.3
- "Receivify payment" on the order: locked fiat total, crypto amount + symbol +
  network, every transaction ID (shortened, copy button, explorer link),
  confirmations, status, paid time, under/overpaid. Admin order screen (meta
  box), thank-you page and My account order view. One order note per new
  transaction; repeated webhooks are no-ops.

### 1.6.0
- Checkout → Live status: transaction ID with explorer link, confirmations
  progress bar, confetti / checkmark when paid, own wording for the status
  messages. All off by default; every design.
- Browser events `receivify:detected|confirming|paid|expired|status` on
  `document`; optional Custom JavaScript (admins with `unfiltered_html` only);
  PHP action `receivify_payment_status`.
- Fix: reloading the payment page after the payment was detected no longer
  shows "This order's status is On hold — it cannot be paid for"; paid orders
  redirect to the thank-you page; expired ones offer a new payment.

### 1.5.1
- Settings in six tabs (Connection, Coins, Checkout, Appearance, Order handling,
  Advanced) on one form, with plain-words labels and descriptions, a "Right now"
  summary per tab, radio cards, on/off switches, "More options" areas, badges,
  and errors that open the tab holding the field. Option keys unchanged;
  "After payment on the Receivify page" and "Return delay" merged into "Back to
  your store after N seconds" (0 = button only), migrated automatically.
- "Your Receivify account" panel (GET /api/v1/account; cached, fail-soft).
- QR image from /api/public/invoices/<id>/qr.png (reachable behind the preview
  gate) with a "copy the address" fallback if it cannot load.
- Designs inherit the theme's font and text colour and have no background of
  their own by default; the admin Preview says it is a bare sample.

### 1.5.0
- Five on-site payment page designs (Classic card, Split, Receipt, Steps,
  Compact) next to the original, chosen from thumbnail cards with an admin-only
  Preview; each a full, overridable template set scoped under
  `.receivify-d-<slug>`.
- "Pay with wallet" on every design (wallet popup, postMessage listener that
  never marks anything paid); "Open in wallet" uses only the API's URIs.
- "After payment on the Receivify page": automatic return after 0–30 s, or a
  Back to store button only (`return_redirect_seconds`).
- Payout addresses: read-only status panel, coins without one hidden at
  checkout, gateway hidden (with an admin notice) when none is ready, graceful
  handling of `payout_address_missing`.

### 1.4.0
- Accepted coins grouped by category (Popular, Stablecoins, Bitcoin & payments
  coins, Ethereum & L2 native, DeFi & other tokens, Wrapped & bridged, Meme),
  with select all / none per category, search and a selected count.
- Checkout: optional category groups, search box above 8 coins, grid / list /
  compact dropdown layouts; the block checkout follows every appearance setting.
- Appearance: gateway icon, button label, logos / badges / names, light / dark /
  auto theme, colours, radius, font size, scoped custom CSS.
- On-site page: each piece can be hidden, expiry as countdown or clock, custom
  heading / instructions, thank-you page message, explorer link.
- Behaviour: status mapping per event (never downgrades a paid order), stock
  on order or on payment, per-event notes switch, payment instructions email,
  custom after-payment URL, min / max total, currency / country / shipping
  restrictions.
- Developer: Test connection, Send test webhook, webhook health, debug log,
  WooCommerce status section, sandbox testnet coins, settings export / import.
- Requirements check with an admin notice; text domain and .pot; versioned
  migrations; opt-in uninstall cleanup; WP / WC "tested up to" headers.
- Fix: "Pay with a different coin" now opens the coin picker (it used to
  bounce back with "Please choose a coin").

### 1.3.0
- Accepted-coins list with logos and network badges (70+ coin/network pairs),
  live filtering by what the account can settle, block checkout picker.

### 1.2.0
- On-site checkout, payment attempts (retry after expiry), coin choice.
