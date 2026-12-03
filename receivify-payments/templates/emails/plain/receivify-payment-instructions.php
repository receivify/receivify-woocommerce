<?php
/**
 * Receivify payment instructions email (plain text).
 *
 * OVERRIDE: copy to yourtheme/woocommerce/emails/plain/receivify-payment-instructions.php.
 *
 * @var WC_Order $order
 * @var array    $invoice
 * @var string   $coin_label
 * @var string   $pay_url
 * @var string   $email_heading
 * @var string   $additional_content
 *
 * @version 1.4.0
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$amount = isset($invoice['amount_decimal']) ? (string) $invoice['amount_decimal'] : '';
$symbol = strtoupper(isset($invoice['asset']) ? (string) $invoice['asset'] : '');
$address = isset($invoice['address']) ? (string) $invoice['address'] : '';
$expires = isset($invoice['expires_at']) ? strtotime((string) $invoice['expires_at']) : false;

echo '= ' . esc_html(wp_strip_all_tags($email_heading)) . " =\n\n";
/* translators: %s: order number */
echo esc_html(sprintf(__('Thanks for your order %s. To complete it, send the exact amount below.', 'receivify-payments'), $order->get_order_number())) . "\n\n";
echo esc_html__('Coin', 'receivify-payments') . ': ' . esc_html($coin_label) . "\n";
echo esc_html__('Amount', 'receivify-payments') . ': ' . esc_html($amount . ' ' . $symbol) . "\n";
echo esc_html__('Address', 'receivify-payments') . ': ' . esc_html($address) . "\n";
if ($expires) {
    echo esc_html__('Pay before', 'receivify-payments') . ': ' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $expires)) . "\n";
}
echo "\n" . esc_html__('Send on the network shown only, and send exactly this amount: network fees are on top. After the time above this address is no longer watched.', 'receivify-payments') . "\n";
if ($pay_url) {
    echo "\n" . esc_html__('Payment page:', 'receivify-payments') . ' ' . esc_url_raw($pay_url) . "\n";
}
if ($additional_content) {
    echo "\n" . esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n";
}
echo "\n----------------------------------------\n\n";
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
