<?php
/**
 * Payment page design "Receipt": a paper receipt with perforated edges, dashed
 * dividers and monospace amounts.
 *
 * OVERRIDE: copy this folder to yourtheme/woocommerce/receivify/designs/receipt/
 * (checkout.php and/or style.css). Keep the data-receivify-* attributes: the
 * shared script (assets/js/receivify-checkout.js) finds elements by them only.
 * Every rule in style.css is scoped under .receivify-d-receipt.
 *
 * Variables: see templates/receivify/designs/classic/checkout.php.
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
$summary = isset($summary) && is_array($summary) ? $summary : array();
$items = isset($summary['items']) && is_array($summary['items']) ? $summary['items'] : array();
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
<div class="receivify-d-receipt"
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

    <div class="rd-paper">
        <header class="rd-top">
            <?php if (!empty($summary['store'])) : ?><p class="rd-store"><?php echo esc_html($summary['store']); ?></p><?php endif; ?>
            <h2 class="rd-title"><?php echo esc_html($heading); ?></h2>
            <p class="rd-meta">
                <?php
                if (!empty($summary['number'])) {
                    /* translators: %s: order number */
                    echo esc_html(sprintf(__('Order #%s', 'receivify-payments'), $summary['number']));
                }
                if (!empty($summary['date'])) echo ' &middot; ' . esc_html($summary['date']);
                ?>
            </p>
        </header>

        <?php if ($items || !empty($summary['total'])) : ?>
            <hr class="rd-cut">
            <table class="rd-rows">
                <caption class="rd-sr"><?php esc_html_e('Order summary', 'receivify-payments'); ?></caption>
                <tbody>
                <?php foreach ($items as $item) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html(((int) $item['qty'] > 1 ? (int) $item['qty'] . ' × ' : '') . $item['name']); ?></th>
                        <td><?php echo esc_html($item['total']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!empty($summary['shipping'])) : ?><tr><th scope="row"><?php esc_html_e('Shipping', 'receivify-payments'); ?></th><td><?php echo esc_html($summary['shipping']); ?></td></tr><?php endif; ?>
                <?php if (!empty($summary['tax'])) : ?><tr><th scope="row"><?php esc_html_e('Tax', 'receivify-payments'); ?></th><td><?php echo esc_html($summary['tax']); ?></td></tr><?php endif; ?>
                <?php if (!empty($summary['total'])) : ?><tr class="rd-rows__total"><th scope="row"><?php esc_html_e('Total', 'receivify-payments'); ?></th><td><?php echo esc_html($summary['total']); ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <hr class="rd-cut">

        <div data-receivify-pay>
            <div class="rd-due">
                <span class="rd-label" id="rd-receipt-amount"><?php esc_html_e('Amount due', 'receivify-payments'); ?></span>
                <div class="rd-due__row" aria-labelledby="rd-receipt-amount">
                    <code class="rd-due__amount" data-receivify-amount><?php echo esc_html($amount); ?></code>
                    <span class="rd-due__unit"><?php echo esc_html($symbol); ?></span>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="rd-copy" data-receivify-copy="<?php echo esc_attr($amount); ?>"><span data-receivify-copy-label><?php esc_html_e('Copy', 'receivify-payments'); ?></span><span class="rd-sr"> <?php esc_html_e('amount', 'receivify-payments'); ?></span></button>
                    <?php endif; ?>
                </div>
                <?php if ($network !== '') : ?><p class="rd-meta"><?php echo esc_html($network); ?></p><?php endif; ?>
            </div>

            <?php if ($chain !== '' && $network !== '') : ?>
                <p class="rd-warn">
                    <?php
                    /* translators: 1: coin symbol, 2: network name */
                    echo esc_html(sprintf(__('Send %1$s on the %2$s network only. Coins sent on another network are lost.', 'receivify-payments'), $symbol, $network));
                    ?>
                </p>
            <?php endif; ?>

            <?php if ($show['qr']) : ?>
                <div class="rd-qr">
                    <img data-receivify-qr onerror="this.setAttribute('data-failed','1')" src="<?php echo esc_url($qr_url); ?>" width="168" height="168" alt="<?php esc_attr_e('Payment QR code', 'receivify-payments'); ?>" loading="eager">
                    <p class="receivify-qr-note" data-receivify-qr-note role="status" hidden><?php esc_html_e('QR code unavailable. Copy the payment address instead.', 'receivify-payments'); ?></p>
                </div>
            <?php endif; ?>

            <div class="rd-field">
                <span class="rd-label" id="rd-receipt-address"><?php esc_html_e('To address', 'receivify-payments'); ?></span>
                <div class="rd-box" aria-labelledby="rd-receipt-address">
                    <code class="rd-value rd-value--address" data-receivify-address><?php echo esc_html($address); ?></code>
                    <?php if ($show['copy']) : ?>
                        <button type="button" class="rd-copy" data-receivify-copy="<?php echo esc_attr($address); ?>"><span data-receivify-copy-label><?php esc_html_e('Copy', 'receivify-payments'); ?></span><span class="rd-sr"> <?php esc_html_e('address', 'receivify-payments'); ?></span></button>
                    <?php endif; ?>
                </div>
                <div class="rd-hint"><?php echo wp_kses_post($instructions); ?></div>
            </div>

            <div class="rd-actions">
                <button type="button" class="rd-btn rd-btn--primary" data-receivify-wallet-pay hidden><?php esc_html_e('Pay with wallet', 'receivify-payments'); ?></button>
                <?php if ($show['wallet']) : ?>
                    <a class="rd-btn rd-btn--outline" data-receivify-wallet-link href="<?php echo esc_attr($wallet_href !== '' ? $wallet_href : '#'); ?>"<?php echo $wallet_href === '' ? ' hidden' : ''; ?>><?php esc_html_e('Open in wallet', 'receivify-payments'); ?></a>
                <?php endif; ?>
            </div>

            <hr class="rd-cut">

            <dl class="rd-foot">
                <?php if ($show['status']) : ?>
                    <div data-receivify-status-box>
                        <dt><?php esc_html_e('Status', 'receivify-payments'); ?></dt>
                        <dd><span class="rd-dot" aria-hidden="true"></span> <span data-receivify-status role="status" aria-live="polite"><?php esc_html_e('Waiting for your payment…', 'receivify-payments'); ?></span> <span class="rd-conf" data-receivify-confirmations></span></dd>
                    </div>
                <?php endif; ?>
                <?php if ($show['timer']) : ?>
                    <div>
                        <dt><?php esc_html_e('Expires', 'receivify-payments'); ?></dt>
                        <dd><span class="rd-timer" data-receivify-countdown role="timer" aria-live="off"></span></dd>
                    </div>
                <?php endif; ?>
            </dl>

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
            <p class="rd-stamp"><?php esc_html_e('Paid', 'receivify-payments'); ?></p>
            <p class="rd-sub"><?php esc_html_e('Payment received. Taking you to your order…', 'receivify-payments'); ?></p>
            <?php if (!empty($thankyou_url)) : ?><a class="rd-btn rd-btn--outline" href="<?php echo esc_url($thankyou_url); ?>"><?php esc_html_e('View your order', 'receivify-payments'); ?></a><?php endif; ?>
        </div>

        <div class="rd-done" data-receivify-expired hidden>
            <p class="rd-stamp rd-stamp--void"><?php esc_html_e('Void', 'receivify-payments'); ?></p>
            <h2 class="rd-title"><?php esc_html_e('This payment window has closed', 'receivify-payments'); ?></h2>
            <p class="rd-sub"><?php esc_html_e('Do not send funds to the address shown before — it is no longer watched. Start a new payment for this order instead.', 'receivify-payments'); ?></p>
            <a class="rd-btn rd-btn--primary" href="<?php echo esc_url($retry_url); ?>"><?php esc_html_e('Start a new payment', 'receivify-payments'); ?></a>
        </div>
    </div>

    <?php if (!$preview) do_action('receivify_checkout_after', $order, $invoice); ?>
</div>
