# Changelog

All notable changes to Receivify for WooCommerce. Versions follow [semver](https://semver.org).

## 1.7.3 (2026-12-31)

- **Security hardening:** a payment whose reference is a bare order number is ignored, because another shop on the same Receivify account could have made it. Orders paid through this plugin are not affected.

## 1.7.2 (2026-12-29)

- **Security hardening:** an order is completed only when the invoice in the webhook is itself paid. A forwarded part payment never completes an order.

## 1.7.1 (2026-12-26)

- **Security: a paid invoice completes an order only when its price and currency cover the order's current total.** If the total went up after the invoice was made, the order goes on hold with a note instead.
- Fix: an open invoice is no longer reused after the order total changed; the old payment link is closed and a new invoice is made.

## 1.7.0

- WooCommerce Subscriptions: each renewal gets its own invoice and the customer is emailed the pay link.
- One-click Connect: the API key and webhook secret are created and saved for you. Manual entry still works.
- Order screens link the forward transaction to your wallet.
- 16 bundled translations; optional "Accept a small underpayment" and "Time to pay" settings.

## 1.6.4 (2026-12-03)

- Fee Guard (opt-in in your Receivify dashboard): a coin whose network fee is unusually high is left out of the checkout coin picker for a while and returns by itself. Read from the existing assets answer (`fee_guard.hidden`), no extra request. Never empties the picker, never touches a fixed coin or a sandbox coin, never refuses a payment.
- License changed from MIT to **GPLv2 or later** (as WordPress.org requires); the plugin header, `readme.txt` and `LICENSE` all agree.
- Passes the WordPress Plugin Check with 0 errors and 0 warnings (WordPress 7.1, WooCommerce 11.3).
- Translations load from WordPress.org language packs; `.pot` template included.
- Line endings normalised to LF (no code change).

## 1.6.3
- "Receivify payment" on the order: locked fiat total, crypto amount + symbol +
  network, every transaction ID (shortened, copy button, explorer link),
  confirmations, status, paid time, under/overpaid. Admin order screen (meta
  box), thank-you page and My account order view. One order note per new
  transaction; repeated webhooks are no-ops.

## 1.6.0
- Checkout → Live status: transaction ID with explorer link, confirmations
  progress bar, confetti / checkmark when paid, own wording for the status
  messages. All off by default; every design.
- Browser events `receivify:detected|confirming|paid|expired|status` on
  `document`; optional Custom JavaScript (admins with `unfiltered_html` only);
  PHP action `receivify_payment_status`.
- Fix: reloading the payment page after the payment was detected no longer
  shows "This order's status is On hold — it cannot be paid for"; paid orders
  redirect to the thank-you page; expired ones offer a new payment.

## 1.5.1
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

## 1.5.0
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

## 1.4.0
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

## 1.3.0
- Accepted-coins list with logos and network badges (70+ coin/network pairs),
  live filtering by what the account can settle, block checkout picker.

## 1.2.0
- On-site checkout, payment attempts (retry after expiry), coin choice.

## 1.1.0
- Previous GitHub release (hosted checkout, fiat-priced invoices, signed webhooks). See the git history for details.
