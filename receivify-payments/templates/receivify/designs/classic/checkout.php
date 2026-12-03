<?php
/**
 * Payment page design "Classic card": one centred card, QR on top, amount and
 * address below, a status pill.
 *
 * OVERRIDE: copy this folder to yourtheme/woocommerce/receivify/designs/classic/
 * (checkout.php and/or style.css). Keep the data-receivify-* attributes: the
 * shared script (assets/js/receivify-checkout.js) finds elements by them only.
 * Every rule in style.css is scoped under .receivify-d-classic.
 *
 * Variables: the shared data contract, documented in templates/receivify/checkout.php,
 * plus (1.5.0) $amount, $symbol, $address, $network, $coin (logo, chain_logo,
 * symbol, network), $wallet_uri, $wallet_schemes, $wallet_url, $api_origin,
 * $summary, $preview. Amount and address are the API's own strings.
 *
 * @version 1.5.1
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$show = array_merge(array('qr' => true, 'copy' => true, 'timer' => true, 'status' => true, 'wallet' => true, 'explorer' => false, 'logos' => true, 'badges' => true), isset($show) && is_array($show) ? $show : array());
$amount = isset($amount) ? (string) $amount : (isset($invoice['amount_decimal']) ? (string) $invoice['amount_decimal'] : '');
$symbol = isset($symbol) ? (string) $symbol : strtoupper(isset($invoice['asset']) ? (string) $invoice['asset'] : '');
$address = isset($address) ? (string) $address : (isset($invoice['address']) ? (string) $invoice['address'] : '');
$network = isset($network) ? (string) $network : '';
$coin = isset($coin) && is_array($coin) ? $coin : array();
$wallet_uri = isset($wallet_uri) ? (string) $wallet_uri : '';
$wallet_schemes = isset($wallet_schemes) && is_array($wallet_schemes) ? $wallet_schemes : array('bitcoin', 'litecoin', 'dogecoin', 'bitcoincash', 'monero', 'zcash', 'solana', 'ethereum', 'tron');
$wallet_href = $wallet_uri !== '' ? esc_url($wallet_uri, $wallet_schemes) : '';
$preview = !empty($preview);
$change_coin_url = isset($change_coin_url) ? (string) $change_coin_url : '';
$chain = isset($invoice['chain']) ? (string) $invoice['chain'] : '';
/* translators: %s: coin */
$heading = isset($heading) && $heading !== '' ? $heading : sprintf(__('Pay with %s', 'receivify-payments'), $coin_label);
$instructions = isset($instructions) && $instructions !== '' ? $instructions : __('Send exactly this amount. Network fees are on top.', 'receivify-payments');
?>
<div class="receivify-d-classic"
     data-receivify-root
     data-status-url="<?php echo esc_url($status_url); ?>"
     data-thankyou-url="<?php echo esc_url($thankyou_url); ?>"
     data-expires-at="<?php echo esc_attr(isset($invoice['expires_at']) ? $invoice['expires_at'] : ''); ?>"
     data-expiry-display="<?php echo esc_attr(isset($expiry_display) ? $expiry_display : 'countdown'); ?>"
     data-status="<?php echo esc_attr(isset($invoice['status']) ? $invoice['status'] : 'pending'); ?>"
     data-poll-ms="<?php echo esc_attr((int) $poll_ms); ?>"
     data-invoice-id="<?php echo esc_attr(isset($invoice['id']) ? $invoice['id'] : ''); ?>"
     data-api-origin="<?php echo esc_attr(isset($api_origin) ? $api_origin : ''); ?>"
     data-wallet-url="<?php echo esc_url(isset($wallet_url) ? $wallet_url : ''); ?>">

    <?php if (!$preview) do_action('receivify_checkout_before', $order, $invoice); ?>

    <div class="rd-card">
        <div data-receivify-pay>
            <header class="rd-head">
                <?php if ($show['logos'] && !empty($coin['logo'])) : ?>
                    <span class="rd-coin" aria-hidden="true">
                        <img src="<?php echo esc_url($coin['logo']); ?>" alt="" width="36" height="36">
                        <?php if ($show['badges'] && !empty($coin['chain_logo'])) : ?><img class="rd-coin__badge" src="<?php echo esc_url($coin['chain_logo']); ?>" alt="" width="16" height="16"><?php endif; ?>
                    </span>
                <?php endif; ?>
                <div class="rd-head__text">
                    <h2 class="rd-title"><?php echo esc_html($heading); ?></h2>
                    <?php if ($network !== '') : ?><p class="rd-sub"><?php echo esc_html($network); ?></p><?php endif; ?>
                </div>
                <?php if ($show['timer']) : ?>
                    <span class="rd-timer" data-receivify-countdown role="timer" aria-live="off"></span>
                <?php endif; ?>
            </header>

            <?php if ($show['qr']) : ?>
                <div class="rd-qr">
                    <img data-receivify-qr onerror="this.setAttribute('data-failed','1')" src="<?php echo esc_url($qr_url); ?>" width="200" height="200" alt="<?php esc_attr_e('Payment QR code', 'receivify-payments'); ?>" loading="eager">
                    <p class="receivify-qr-note" data-receivify-qr-note role="status" hidden><?php esc_html_e('QR code unavailable. Copy the payment address instead.', 'receivify-payments'); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($chain !== '' && $network !== '') : ?>
                <p class="rd-warn">
                    <?php
                    /* translators: 1: coin symbol, 2: network name */
                    echo esc_html(sprintf(__('Send %1$s on the %2$s network only. Coins sent on another network are lost.', 'receivify-payments'), $symbol, $network));
                    ?>
                </p>
            <?php endif; ?>

            <div class="rd-field">
                <span class="rd-label" id="rd-classic-amount"><?php esc_html_e('Amount', 'receivify-payments'); ?></span>
                <div class="rd-box" aria-labelledby="rd-classic-amount">
                    <code class="rd-value rd-value--amount" data-receivify-amount><?php echo esc_html($amount); ?></code>
                    <span class="rd-unit"><?php echo esc_html($symbol); ?></span>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="rd-copy" data-receivify-copy="<?php echo esc_attr($amount); ?>"><span data-receivify-copy-label><?php esc_html_e('Copy', 'receivify-payments'); ?></span><span class="rd-sr"> <?php esc_html_e('amount', 'receivify-payments'); ?></span></button>
                    <?php endif; ?>
                </div>
                <div class="rd-hint"><?php echo wp_kses_post($instructions); ?></div>
            </div>

            <div class="rd-field">
                <span class="rd-label" id="rd-classic-address"><?php esc_html_e('Address', 'receivify-payments'); ?></span>
                <div class="rd-box" aria-labelledby="rd-classic-address">
                    <code class="rd-value rd-value--address" data-receivify-address><?php echo esc_html($address); ?></code>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="rd-copy" data-receivify-copy="<?php echo esc_attr($address); ?>"><span data-receivify-copy-label><?php esc_html_e('Copy', 'receivify-payments'); ?></span><span class="rd-sr"> <?php esc_html_e('address', 'receivify-payments'); ?></span></button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="rd-actions">
                <button type="button" class="rd-btn rd-btn--primary" data-receivify-wallet-pay hidden><?php esc_html_e('Pay with wallet', 'receivify-payments'); ?></button>
                <?php if ($show['wallet']) : ?>
                    <a class="rd-btn rd-btn--outline" data-receivify-wallet-link href="<?php echo esc_attr($wallet_href !== '' ? $wallet_href : '#'); ?>"<?php echo $wallet_href === '' ? ' hidden' : ''; ?>><?php esc_html_e('Open in wallet', 'receivify-payments'); ?></a>
                <?php endif; ?>
            </div>

            <?php if ($show['status']) : ?>
                <div class="rd-status-row">
                    <span class="rd-pill" data-receivify-status-box>
                        <span class="rd-dot" aria-hidden="true"></span>
                        <span data-receivify-status role="status" aria-live="polite"><?php esc_html_e('Waiting for your payment…', 'receivify-payments'); ?></span>
                        <span class="rd-conf" data-receivify-confirmations></span>
                    </span>
                </div>
            <?php endif; ?>

            <?php if (($show['explorer'] && !empty($explorer_url)) || $change_coin_url !== '') : ?>
                <p class="rd-links">
                    <?php if ($show['explorer'] && !empty($explorer_url)) : ?>
                        <a href="<?php echo esc_url($explorer_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View on a block explorer', 'receivify-payments'); ?></a>
                    <?php endif; ?>
                    <?php if ($change_coin_url !== '') : ?>
                        <a href="<?php echo esc_url($change_coin_url); ?>" data-receivify-change-coin><?php esc_html_e('Pay with a different coin', 'receivify-payments'); ?></a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>

        <div class="rd-done" data-receivify-paid hidden>
            <span class="rd-done__icon rd-done__icon--ok" aria-hidden="true">&#10003;</span>
            <h2 class="rd-title"><?php esc_html_e('Payment received', 'receivify-payments'); ?></h2>
            <p class="rd-sub"><?php esc_html_e('Taking you to your order…', 'receivify-payments'); ?></p>
            <?php if (!empty($thankyou_url)) : ?><a class="rd-btn rd-btn--outline" href="<?php echo esc_url($thankyou_url); ?>"><?php esc_html_e('View your order', 'receivify-payments'); ?></a><?php endif; ?>
        </div>

        <div class="rd-done" data-receivify-expired hidden>
            <span class="rd-done__icon" aria-hidden="true">!</span>
            <h2 class="rd-title"><?php esc_html_e('This payment window has closed', 'receivify-payments'); ?></h2>
            <p class="rd-sub"><?php esc_html_e('Do not send funds to the address shown before — it is no longer watched. Start a new payment for this order instead.', 'receivify-payments'); ?></p>
            <a class="rd-btn rd-btn--primary" href="<?php echo esc_url($retry_url); ?>"><?php esc_html_e('Start a new payment', 'receivify-payments'); ?></a>
        </div>
    </div>

    <?php if (!$preview) do_action('receivify_checkout_after', $order, $invoice); ?>
</div>
