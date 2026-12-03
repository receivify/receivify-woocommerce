<?php
/**
 * On-site crypto checkout ("Checkout display: Show on my store").
 *
 * OVERRIDE: copy this file to yourtheme/woocommerce/receivify/checkout.php.
 * Keep the data-receivify-* attributes — assets/js/receivify-checkout.js finds
 * the elements by them (not by class), so you can change every class, tag and
 * layout freely. Colours, radius and font come from the --receivify-* CSS
 * variables on .receivify-checkout (see assets/css/receivify-checkout.css).
 *
 * Hooks: receivify_checkout_before / receivify_checkout_after ($order, $invoice).
 * JS:    the root element fires a `receivify:status` CustomEvent on every status
 *        change ({ detail: <public invoice> }).
 *
 * @var WC_Order $order
 * @var array    $invoice          The invoice (GET /api/v1/invoices/{id}).
 * @var string   $coin_label
 * @var string   $qr_url
 * @var string   $status_url       Public, read-only, CORS-enabled status endpoint.
 * @var string   $thankyou_url     Where to go once paid.
 * @var string   $retry_url        Starts a new payment attempt after expiry.
 * @var string   $change_coin_url  '' when the coin is fixed.
 * @var int      $poll_ms
 * @var string   $heading          Plain text (setting "Heading", or "Pay with <coin>").
 * @var string   $instructions     Basic HTML (setting "Instructions").
 * @var array    $show             qr, copy, timer, status, wallet, explorer => bool
 * @var string   $explorer_url     '' when off or unknown for this network.
 * @var string   $expiry_display   countdown|clock|both
 *
 * Added in 1.5.0 (shared by every design in templates/receivify/designs/):
 * @var string   $design           original|classic|split|receipt|steps|compact
 * @var string   $amount           The API's amount_decimal, exactly (never recomputed).
 * @var string   $symbol
 * @var string   $address          The API's address, exactly.
 * @var string   $network          e.g. "Tron (TRC-20)"; '' for a coin that is its own network.
 * @var array    $coin             label, symbol, name, network, logo, chain_logo (bundled image URLs).
 * @var string   $wallet_uri       The API's payment_uri (or solana_pay_uri); '' = no "Open in wallet" button.
 * @var string[] $wallet_schemes   URI schemes esc_url() may keep for $wallet_uri.
 * @var string   $wallet_url       The API's wallet-mode page URL ('' until the status poll reports it).
 * @var string   $api_origin       The Receivify origin wallet popup messages must come from.
 * @var array    $summary          number, date, items [name, qty, total], shipping, tax, total, store (plain text).
 * @var bool     $preview          true in the admin preview (no hooks run, nothing polls).
 * $show also carries logos and badges (bool).
 *
 * @version 1.5.1
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$amount = isset($invoice['amount_decimal']) ? (string) $invoice['amount_decimal'] : '';
$symbol = strtoupper(isset($invoice['asset']) ? (string) $invoice['asset'] : '');
$address = isset($invoice['address']) ? (string) $invoice['address'] : '';
$chain = isset($invoice['chain']) ? (string) $invoice['chain'] : '';
$chain_names = array(
    'ethereum' => 'Ethereum', 'tron' => 'Tron (TRC-20)', 'solana' => 'Solana', 'bsc' => 'BNB Chain (BEP-20)',
    'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism', 'avalanche' => 'Avalanche',
    'linea' => 'Linea', 'berachain' => 'Berachain', 'sepolia' => 'Sepolia (testnet)', 'base-sepolia' => 'Base Sepolia (testnet)',
    'polygon-amoy' => 'Polygon Amoy (testnet)',
);
$chain_name = isset($chain_names[$chain]) ? $chain_names[$chain] : ucfirst($chain);
$wallet_schemes = array('bitcoin', 'litecoin', 'dogecoin', 'bitcoincash', 'monero', 'zcash', 'solana', 'ethereum', 'tron');
$show = array_merge(array('qr' => true, 'copy' => true, 'timer' => true, 'status' => true, 'wallet' => true, 'explorer' => false), isset($show) && is_array($show) ? $show : array());
/* translators: %s: coin */
$heading = isset($heading) && $heading !== '' ? $heading : sprintf(__('Pay with %s', 'receivify-payments'), $coin_label);
$instructions = isset($instructions) && $instructions !== '' ? $instructions : __('Send exactly this amount. Network fees are on top.', 'receivify-payments');
$expiry_display = isset($expiry_display) ? $expiry_display : 'countdown';
$preview = !empty($preview);
// "Open in wallet": only the URI the API returned.
$wallet_uri = isset($wallet_uri) ? (string) $wallet_uri : (!empty($invoice['payment_uri']) ? (string) $invoice['payment_uri'] : '');
?>
<div class="receivify-checkout<?php echo $show['qr'] ? '' : ' receivify-checkout--no-qr'; ?>"
     data-receivify-root
     data-status-url="<?php echo esc_url($status_url); ?>"
     data-thankyou-url="<?php echo esc_url($thankyou_url); ?>"
     data-expires-at="<?php echo esc_attr(isset($invoice['expires_at']) ? $invoice['expires_at'] : ''); ?>"
     data-expiry-display="<?php echo esc_attr($expiry_display); ?>"
     data-status="<?php echo esc_attr($invoice['status']); ?>"
     data-poll-ms="<?php echo esc_attr((int) $poll_ms); ?>"
     data-invoice-id="<?php echo esc_attr(isset($invoice['id']) ? $invoice['id'] : ''); ?>"
     data-api-origin="<?php echo esc_attr(isset($api_origin) ? $api_origin : ''); ?>"
     data-wallet-url="<?php echo esc_url(isset($wallet_url) ? $wallet_url : ''); ?>">

    <?php if (!$preview) do_action('receivify_checkout_before', $order, $invoice); ?>

    <div class="receivify-checkout__pay" data-receivify-pay>
        <div class="receivify-checkout__head">
            <h2 class="receivify-checkout__title"><?php echo esc_html($heading); ?></h2>
            <?php if ($show['timer']) : ?>
                <span class="receivify-checkout__timer" data-receivify-countdown aria-live="off" role="timer"></span>
            <?php endif; ?>
        </div>

        <?php if ($chain !== '') : ?>
            <p class="receivify-checkout__warning">
                <?php
                /* translators: 1: coin symbol, 2: network name */
                echo esc_html(sprintf(__('Send %1$s on the %2$s network only. Coins sent on another network are lost.', 'receivify-payments'), $symbol, $chain_name));
                ?>
            </p>
        <?php endif; ?>

        <div class="receivify-checkout__grid">
            <?php if ($show['qr']) : ?>
                <div class="receivify-checkout__qr">
                    <img data-receivify-qr onerror="this.setAttribute('data-failed','1')" src="<?php echo esc_url($qr_url); ?>" width="240" height="240" alt="<?php esc_attr_e('Payment QR code', 'receivify-payments'); ?>" loading="eager">
                    <p class="receivify-qr-note" data-receivify-qr-note role="status" hidden><?php esc_html_e('QR code unavailable. Copy the payment address instead.', 'receivify-payments'); ?></p>
                </div>
            <?php endif; ?>

            <div class="receivify-checkout__fields">
                <span class="receivify-checkout__label"><?php esc_html_e('Amount', 'receivify-payments'); ?></span>
                <div class="receivify-checkout__field">
                    <code class="receivify-checkout__value" data-receivify-amount><?php echo esc_html($amount); ?></code>
                    <span class="receivify-checkout__unit"><?php echo esc_html($symbol); ?></span>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="receivify-checkout__copy" data-receivify-copy="<?php echo esc_attr($amount); ?>"><?php esc_html_e('Copy', 'receivify-payments'); ?></button>
                    <?php endif; ?>
                </div>
                <div class="receivify-checkout__hint"><?php echo wp_kses_post($instructions); ?></div>

                <span class="receivify-checkout__label"><?php esc_html_e('Address', 'receivify-payments'); ?></span>
                <div class="receivify-checkout__field">
                    <code class="receivify-checkout__value receivify-checkout__value--address" data-receivify-address><?php echo esc_html($address); ?></code>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="receivify-checkout__copy" data-receivify-copy="<?php echo esc_attr($address); ?>"><?php esc_html_e('Copy', 'receivify-payments'); ?></button>
                    <?php endif; ?>
                </div>

                <button type="button" class="receivify-checkout__wallet-pay button alt" data-receivify-wallet-pay hidden><?php esc_html_e('Pay with wallet', 'receivify-payments'); ?></button>
                <?php if ($show['wallet']) : ?>
                    <?php $wallet_href = $wallet_uri !== '' ? esc_url($wallet_uri, $wallet_schemes) : ''; ?>
                    <a class="receivify-checkout__wallet button" data-receivify-wallet-link href="<?php echo esc_attr($wallet_href !== '' ? $wallet_href : '#'); ?>"<?php echo $wallet_href === '' ? ' hidden' : ''; ?>><?php esc_html_e('Open in wallet', 'receivify-payments'); ?></a>
                <?php endif; ?>
                <?php if ($show['explorer'] && !empty($explorer_url)) : ?>
                    <a class="receivify-checkout__explorer" href="<?php echo esc_url($explorer_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View the address on a block explorer', 'receivify-payments'); ?></a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($show['status']) : ?>
            <div class="receivify-checkout__status" data-receivify-status-box>
                <span class="receivify-checkout__dot" aria-hidden="true"></span>
                <span data-receivify-status role="status" aria-live="polite"><?php esc_html_e('Waiting for your payment…', 'receivify-payments'); ?></span>
                <span class="receivify-checkout__confirmations" data-receivify-confirmations></span>
            </div>
        <?php endif; ?>

        <?php if ($change_coin_url) : ?>
            <p class="receivify-checkout__change"><a href="<?php echo esc_url($change_coin_url); ?>" data-receivify-change-coin><?php esc_html_e('Pay with a different coin', 'receivify-payments'); ?></a></p>
        <?php endif; ?>
    </div>

    <div class="receivify-checkout__expired" data-receivify-expired hidden>
        <h2 class="receivify-checkout__title"><?php esc_html_e('This payment window has closed', 'receivify-payments'); ?></h2>
        <p><?php esc_html_e('Do not send funds to the address shown before — it is no longer watched. Start a new payment for this order instead.', 'receivify-payments'); ?></p>
        <a class="button receivify-checkout__retry" href="<?php echo esc_url($retry_url); ?>"><?php esc_html_e('Start a new payment', 'receivify-payments'); ?></a>
    </div>

    <?php if (!$preview) do_action('receivify_checkout_after', $order, $invoice); ?>
</div>
