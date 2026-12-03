<?php
/**
 * Coin picker on the order-pay page ("Coin: Let the customer choose"), the
 * "start a new payment" screen after an attempt expired, and the "pay with a
 * different coin" screen while an invoice is still open.
 *
 * OVERRIDE: copy to yourtheme/woocommerce/receivify/coin-picker.php. The form
 * must keep its hidden inputs and submit a `coin` value (a Receivify ticker
 * such as `btc` or `usdt_tron`).
 *
 * Hooks: receivify_coin_picker_before / receivify_coin_picker_after ($order).
 * Filter the coins with `receivify_checkout_coins` (ticker => label).
 *
 * @var WC_Order $order
 * @var array    $coins       ticker => label
 * @var array    $cards       picker cards (id, label, symbol, network, logo, chain_logo)
 * @var string   $action_url
 * @var array    $hidden      name => value
 * @var bool     $expired     A previous attempt exists and is no longer payable.
 * @var bool     $changing    The customer is switching coin; the old invoice is still open.
 * @var array    $picker      coin-options.php variables (layout, groups, search, …)
 *
 * @version 1.4.0
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$changing = !empty($changing);
$picker = isset($picker) && is_array($picker) ? $picker : array(
    'cards' => $cards,
    'name' => 'coin',
    'selected' => $cards ? $cards[0]['id'] : '',
    'legend' => __('Choose how you want to pay', 'receivify-payments'),
);
?>
<div class="receivify-checkout receivify-checkout--picker">
    <?php do_action('receivify_coin_picker_before', $order); ?>

    <?php if ($changing) : ?>
        <p class="receivify-checkout__warning"><?php esc_html_e('Choose another coin. Don\'t send to the previous address.', 'receivify-payments'); ?></p>
    <?php elseif ($expired) : ?>
        <p class="receivify-checkout__warning"><?php esc_html_e('The previous payment window closed. Do not send funds to its address — start a new payment below.', 'receivify-payments'); ?></p>
    <?php endif; ?>

    <?php if (!$coins) : ?>
        <p><?php esc_html_e('Crypto payments are temporarily unavailable. Please try again shortly or contact us.', 'receivify-payments'); ?></p>
    <?php else : ?>
        <form method="get" action="<?php echo esc_url($action_url); ?>" class="receivify-checkout__picker">
            <?php foreach ($hidden as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
            <?php endforeach; ?>

            <?php if (count($coins) === 1) : ?>
                <?php $only = array_keys($coins); ?>
                <input type="hidden" name="coin" value="<?php echo esc_attr($only[0]); ?>">
                <button type="submit" class="button alt receivify-checkout__submit">
                    <?php
                    /* translators: %s: coin */
                    echo esc_html(sprintf(__('Pay with %s', 'receivify-payments'), reset($coins)));
                    ?>
                </button>
            <?php else : ?>
                <?php wc_get_template('receivify/coin-options.php', $picker, '', plugin_dir_path(RECEIVIFY_PAYMENTS_FILE) . 'templates/'); ?>
                <button type="submit" class="button alt receivify-checkout__submit"><?php esc_html_e('Continue to payment', 'receivify-payments'); ?></button>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <?php do_action('receivify_coin_picker_after', $order); ?>
</div>
