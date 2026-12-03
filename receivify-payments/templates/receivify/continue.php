<?php
/**
 * Redirect mode, order-pay page with an invoice that is still open: a button
 * back to Receivify's hosted checkout (e.g. the customer pressed Back).
 *
 * OVERRIDE: copy to yourtheme/woocommerce/receivify/continue.php.
 *
 * @var WC_Order $order
 * @var string   $checkout_url
 * @var string   $change_coin_url  '' when the coin is fixed.
 *
 * @version 1.4.0
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.
?>
<div class="receivify-checkout receivify-checkout--continue">
    <p><?php esc_html_e('Your crypto payment for this order is still open.', 'receivify-payments'); ?></p>
    <a class="button alt" href="<?php echo esc_url($checkout_url); ?>"><?php esc_html_e('Continue to payment', 'receivify-payments'); ?></a>
    <?php if (!empty($change_coin_url)) : ?>
        <p class="receivify-checkout__change"><a href="<?php echo esc_url($change_coin_url); ?>"><?php esc_html_e('Pay with a different coin', 'receivify-payments'); ?></a></p>
    <?php endif; ?>
</div>
