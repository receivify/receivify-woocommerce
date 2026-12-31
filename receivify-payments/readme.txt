=== Receivify Payments ===
Contributors: receivify
Tags: crypto, bitcoin, woocommerce, payment gateway, usdt
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.2
Requires Plugins: woocommerce
Stable tag: 1.7.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Bitcoin, USDT and other crypto in WooCommerce. Non-custodial: every payment goes straight to your own wallet.

== Description ==

Receivify Payments adds a crypto payment method to WooCommerce. Customers pick a coin at checkout and pay the exact amount by QR code or wallet link. When the payment is confirmed on its network, the order is marked paid automatically.

Receivify is non-custodial. Each payment is forwarded to the payout address you set for that network, so there is no balance to withdraw.

**Why the deposit address is not your wallet address.** Each order gets its own deposit address, so every payment can be matched to its order without asking the customer for anything. Receivify then forwards the payment to your wallet automatically, and the order screen links to that forward transaction on a public block explorer, so you and your customer can see where the money went.

**Features**

* Accept 36 coins across 16 networks, including BTC, ETH, USDT, USDC, SOL, TRX, LTC and DOGE.
* Prices stay in your store currency. Receivify locks the crypto rate when the customer pays.
* Payments go straight to your own wallet. Receivify does not hold your funds.
* Customers pay on Receivify's hosted page, or on your own order-pay page with five designs to choose from.
* Works with the classic checkout and the block checkout, and supports High-Performance Order Storage.
* Orders are updated by HMAC-signed webhooks, verified before the order is touched.
* Fee Guard hides a network from checkout while its fees spike and brings it back automatically.
* Choose the WooCommerce order status for each payment step, minimum and maximum order totals, and allowed countries.
* Payment details (coin, locked amount, transaction IDs with explorer links) are shown on the order screens.
* Appearance settings: colours, coin list layout, corner roundness, text size and texts.
* One-click Connect: sign in with your email and a one-time code, and the API key and webhook secret are saved for you. Pasting them by hand still works.
* WooCommerce Subscriptions: each renewal gets its own crypto invoice and the customer is emailed a link to pay it. Crypto cannot be charged automatically, so the customer pays each renewal themselves; the subscription continues as soon as the payment confirms.
* Translated into 16 languages: German, Spanish, French, Italian, Portuguese (Brazil), Russian, Ukrainian, Chinese (Simplified), Japanese, Arabic, Turkish, Indonesian, Korean, Romanian, Vietnamese and Hindi.

**Requirements**

* A Receivify account and API key. Sign up at [receivify.io](https://receivify.io) with an email address.
* A payout wallet address for each network you want to accept, set in your Receivify dashboard.

**Pricing**

The plugin is free. Receivify charges a fee per payment, from 1% down to 0.1% as your monthly volume grows, plus the network fee at cost. There is no setup fee and no monthly fee. See [receivify.io](https://receivify.io) for current pricing.

== External services ==

This plugin connects to the Receivify API (https://receivify.io), operated by Receivify. The service is required: it creates the crypto invoices, watches the blockchains for payments and forwards each payment to your wallet.

What is sent, and when:

* **When you click Connect in the settings (optional):** the email address you type, this store's home URL and the WordPress admin language are sent to receivify.io, which emails you a one-time code. When you enter the code (and a two-factor code if your account uses one), receivify.io sends back, once, a new API key for this store and your account's webhook secret, which are saved in the plugin settings. Connecting again replaces this store's earlier Connect key.
* **When a WooCommerce Subscriptions renewal is due:** the same invoice request as for a new order (renewal total, currency, reference, coin), then WooCommerce emails the customer the payment link from your store.
* **When a customer places an order with Receivify:** the order total and store currency, an order reference and the WooCommerce order ID, the chosen coin and network, your store's webhook address, the return and cancel URLs for your store, and the underpayment tolerance and time to pay if you set them. No customer name, email or address is sent.
* **When the checkout or order-pay page loads:** your store asks receivify.io which coins can be accepted right now (a public list, no data about the customer or the order). The answer is cached for 10 minutes.
* **When an order paid with Receivify is shown or updated:** your store's server reads that invoice's public status and payments from receivify.io (invoice ID only, no API key).
* **When the customer pays on your own order-pay page:** the customer's browser checks the invoice status at receivify.io (invoice ID only) until it is paid or expires.
* **When the customer pays on Receivify's hosted page:** the customer is sent to a receivify.io payment page for that invoice.
* **In the WooCommerce admin:** when you save settings, test the connection, send a test webhook or open the settings screen, the plugin requests your account details, payout status and the list of coins your account can accept. Your API key is sent with these requests.
* **Incoming:** Receivify sends signed webhooks to your store's webhook address (`/?wc-api=receivify_webhook`) when a payment's status changes.

Order screens show links to public block explorers (such as mempool.space, etherscan.io, solscan.io and tronscan.org) so you can look up a transaction. These are plain links. The plugin does not send any data to them.

Receivify terms of service: https://receivify.io/terms
Receivify privacy policy: https://receivify.io/privacy

== Installation ==

1. Install and activate WooCommerce.
2. In WordPress, go to Plugins > Add New, search for "Receivify Payments", then install and activate it. Or upload the plugin zip under Plugins > Add New > Upload Plugin.
3. Create a free account at https://receivify.io. Under Payouts, set a wallet address for each network you want to accept.
4. In WordPress, go to WooCommerce > Settings > Payments > Receivify (Crypto) > Manage.
5. Click Connect, enter your Receivify email and the 6-digit code we email you. The API key and webhook secret are saved for you. (Or create them in your Receivify dashboard under Developers and paste them.)
6. Click Test connection, choose your coins and save.

== Frequently Asked Questions ==

= Does Receivify hold my money? =

No. Receivify is non-custodial. Each payment is forwarded to the payout address you set for that network.

= Do I need to verify my identity to start? =

No. You can sign up with an email address and get an API key. Your own local legal and tax obligations still apply.

= Which coins can I accept? =

36 coins across 16 networks, including Bitcoin, Ethereum, Tether (USDT), USD Coin (USDC), Solana, TRON, Litecoin and Dogecoin. You choose which ones appear at checkout.

= Does it work with the block checkout? =

Yes. It supports both the classic and the block checkout, and High-Performance Order Storage.

= How is an order marked as paid? =

Receivify sends a signed webhook to your store when the payment is confirmed on its network. The plugin verifies the signature before it updates the order.

= Why does the customer pay to an address that is not my wallet? =

Each order gets its own deposit address, so the payment can be matched to the order automatically. Receivify forwards it to your wallet by itself. The order screen shows the forward transaction with a block explorer link, so anyone can check where the money went.

= Does it work with WooCommerce Subscriptions? =

Yes. Crypto cannot be taken from a customer's wallet automatically, so when a renewal is due the plugin creates an invoice for the renewal order and WooCommerce emails the customer a link to pay it. The order is marked paid by the same signed webhook as any other order, and the subscription continues.

= What happens if a network's fees spike? =

Fee Guard hides that network from checkout until fees settle, then brings it back automatically.

== Screenshots ==

1. The coin picker at WooCommerce checkout.
2. The on-site payment page with QR code and exact amount (sample data).
3. The Receivify settings in WooCommerce > Settings > Payments.

== Changelog ==

= 1.7.3 =
* Security hardening: a webhook whose reference is a bare order number is ignored, because another shop on the same Receivify account could have made it. Orders paid through this plugin are not affected.

= 1.7.2 =
* Security hardening: an order is completed only when the invoice in the webhook is itself paid. A forwarded part payment never completes an order.

= 1.7.1 =
* Security: a paid invoice completes an order only when its price and currency cover the order's current total. If the total went up after the invoice was made, the order goes on hold with a note instead.
* Fix: an open invoice is no longer reused after the order total changed; the old payment link is closed and a new invoice is made.

= 1.7.0 =
* New: WooCommerce Subscriptions support. Renewal orders get a Receivify invoice and the customer is emailed the pay link (crypto cannot be charged automatically). Marked paid by the existing signed webhook.
* New: Connect button. Sign in with your email and a one-time code; the API key and webhook secret are created and saved for you. Manual entry still works.
* New: the order screens explain why each order has its own deposit address and link the forward transaction to your wallet.
* New: bundled translations for de, es, fr, it, pt_BR, ru, uk, zh_CN, ja, ar, tr, id, ko, ro, vi and hi.
* New: optional "Accept a small underpayment" and "Time to pay" settings (Order handling tab), sent with each invoice; empty keeps your Receivify account setting.

= 1.6.4 =
* First release on WordPress.org.
* License changed to GPLv2 or later.
* Translations now load from WordPress.org language packs.
* Removed the Custom JavaScript setting. Listen to the receivify:* browser events from your own code instead.
* Removed the Custom CSS setting. Use the colour, corner and text size settings, or your theme's Additional CSS.
* Webhook and API data is sanitized after signature checking.
* The Receivify address must be a public HTTPS URL.
* The payout warning only shows on the Receivify settings page and the Plugins screen, and can be dismissed.

== Upgrade Notice ==

= 1.7.3 =
Security hardening for merchants who use one Receivify account for more than one shop.

= 1.7.2 =
Security hardening: a forwarded part payment can never complete an order.

= 1.7.1 =
Security: a paid invoice completes an order only when it covers the current order total. Please update.

= 1.7.0 =
WooCommerce Subscriptions support, one-click Connect, forward transaction links on orders and 16 bundled translations.

= 1.6.4 =
First WordPress.org release.
