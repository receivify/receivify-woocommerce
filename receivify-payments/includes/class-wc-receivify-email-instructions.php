<?php
/**
 * "Receivify payment instructions" — an optional customer email with the coin,
 * exact amount, deposit address and a link back to the payment page, sent when
 * an invoice is created (gateway setting "Payment instructions email").
 *
 * A normal WooCommerce email: subject, heading and enable/disable live under
 * WooCommerce → Settings → Emails, and the templates can be overridden in
 * yourtheme/woocommerce/emails/receivify-payment-instructions.php (and plain/).
 */

if (!defined('ABSPATH')) exit;

class WC_Receivify_Email_Instructions extends WC_Email {
    /** @var array The invoice the instructions are for. */
    public $invoice = array();

    /** @var string */
    public $coin_label = '';

    /** @var string */
    public $pay_url = '';

    public function __construct() {
        $this->id = 'receivify_payment_instructions';
        $this->customer_email = true;
        $this->title = __('Receivify payment instructions', 'receivify-payments');
        $this->description = __('Sent to the customer when a Receivify crypto invoice is created, if "Payment instructions email" is on in the Receivify gateway settings.', 'receivify-payments');
        $this->template_html = 'emails/receivify-payment-instructions.php';
        $this->template_plain = 'emails/plain/receivify-payment-instructions.php';
        $this->template_base = plugin_dir_path(RECEIVIFY_PAYMENTS_FILE) . 'templates/';
        $this->placeholders = array('{order_number}' => '', '{order_date}' => '');
        parent::__construct();
    }

    public function get_default_subject() {
        return __('How to pay for order {order_number}', 'receivify-payments');
    }

    public function get_default_heading() {
        return __('Your crypto payment details', 'receivify-payments');
    }

    /**
     * @param WC_Order $order
     * @param array    $invoice    the Receivify invoice
     * @param string   $coin_label
     * @param string   $pay_url    the order-pay page or hosted checkout
     */
    public function trigger($order, $invoice, $coin_label, $pay_url) {
        $this->setup_locale();
        if ($order instanceof WC_Order) {
            $this->object = $order;
            $this->recipient = $order->get_billing_email();
            $this->invoice = is_array($invoice) ? $invoice : array();
            $this->coin_label = (string) $coin_label;
            $this->pay_url = (string) $pay_url;
            $this->placeholders['{order_number}'] = $order->get_order_number();
            $this->placeholders['{order_date}'] = wc_format_datetime($order->get_date_created());
        }
        if ($this->is_enabled() && $this->get_recipient()) {
            $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
        }
        $this->restore_locale();
    }

    private function template_args($plain) {
        return array(
            'order' => $this->object,
            'invoice' => $this->invoice,
            'coin_label' => $this->coin_label,
            'pay_url' => $this->pay_url,
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain,
            'email' => $this,
        );
    }

    public function get_content_html() {
        return wc_get_template_html($this->template_html, $this->template_args(false), '', $this->template_base);
    }

    public function get_content_plain() {
        return wc_get_template_html($this->template_plain, $this->template_args(true), '', $this->template_base);
    }
}
