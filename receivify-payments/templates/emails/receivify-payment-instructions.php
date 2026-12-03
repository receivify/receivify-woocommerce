<?php
/**
 * Receivify payment instructions email (HTML).
 *
 * OVERRIDE: copy to yourtheme/woocommerce/emails/receivify-payment-instructions.php.
 *
 * @var WC_Order $order
 * @var array    $invoice
 * @var string   $coin_label
 * @var string   $pay_url
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 *
 * @version 1.4.0
 */

if (!defined('ABSPATH')) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- template scope: these variables are local to the template function, and the core WooCommerce email hooks are called on purpose.

$amount = isset($invoice['amount_decimal']) ? (string) $invoice['amount_decimal'] : '';
$symbol = strtoupper(isset($invoice['asset']) ? (string) $invoice['asset'] : '');
$address = isset($invoice['address']) ? (string) $invoice['address'] : '';
$expires = isset($invoice['expires_at']) ? strtotime((string) $invoice['expires_at']) : false;

do_action('woocommerce_email_header', $email_heading, $email);
?>
<p>
    <?php
    /* translators: %s: order number */
    echo esc_html(sprintf(__('Thanks for your order %s. To complete it, send the exact amount below.', 'receivify-payments'), $order->get_order_number()));
    ?>
</p>

<table cellspacing="0" cellpadding="6" border="1" style="width:100%;border-collapse:collapse;margin-bottom:16px;">
    <tr><th scope="row" style="text-align:left;"><?php esc_html_e('Coin', 'receivify-payments'); ?></th><td><?php echo esc_html($coin_label); ?></td></tr>
    <tr><th scope="row" style="text-align:left;"><?php esc_html_e('Amount', 'receivify-payments'); ?></th><td><code><?php echo esc_html($amount . ' ' . $symbol); ?></code></td></tr>
    <tr><th scope="row" style="text-align:left;"><?php esc_html_e('Address', 'receivify-payments'); ?></th><td><code style="word-break:break-all;"><?php echo esc_html($address); ?></code></td></tr>
    <?php if ($expires) : ?>
        <tr><th scope="row" style="text-align:left;"><?php esc_html_e('Pay before', 'receivify-payments'); ?></th><td><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $expires)); ?></td></tr>
    <?php endif; ?>
</table>

<p><?php esc_html_e('Send on the network shown only, and send exactly this amount: network fees are on top. After the time above this address is no longer watched.', 'receivify-payments'); ?></p>

<?php if ($pay_url) : ?>
    <p><a href="<?php echo esc_url($pay_url); ?>"><?php esc_html_e('Open the payment page (QR code and live status)', 'receivify-payments'); ?></a></p>
<?php endif; ?>

<?php
if ($additional_content) echo wp_kses_post(wpautop(wptexturize($additional_content)));
do_action('woocommerce_email_footer', $email);
