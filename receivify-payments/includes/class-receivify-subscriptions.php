<?php
/**
 * WooCommerce Subscriptions (1.7.0).
 *
 * CRYPTO CANNOT BE CHARGED AUTOMATICALLY: nothing can pull money from a
 * customer's wallet. So when Subscriptions asks this gateway to take a renewal
 * payment, the plugin does the next best thing, at once and by itself:
 *
 *   1. creates a Receivify invoice for the renewal order (in the coin the
 *      subscription was first paid with, or the fixed coin; if neither is
 *      known the customer picks one on the payment page),
 *   2. emails the customer the renewal invoice with the pay link, plus a line
 *      saying plainly why they have to pay it themselves,
 *   3. leaves the renewal order Pending payment. The existing signed webhook
 *      marks it paid (payment_complete()), and Subscriptions reactivates the
 *      subscription from there — no extra path, no manual step.
 *
 * Each renewal email is sent once per renewal order (meta _receivify_renewal_mailed).
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Subscriptions {
    /** What the gateway declares when Subscriptions is active. No automatic charging is claimed beyond this flow. */
    const SUPPORTS = array(
        'subscriptions',
        'subscription_cancellation',
        'subscription_suspension',
        'subscription_reactivation',
        'subscription_amount_changes',
        'subscription_date_changes',
        'multiple_subscriptions',
    );

    const MAILED_META = '_receivify_renewal_mailed';
    const RENEWAL_META = '_receivify_renewal';

    /** Hooks that do not need the gateway instance. Called once on plugins_loaded. */
    public static function init() {
        add_action('woocommerce_email_before_order_table', array(__CLASS__, 'email_notice'), 5, 4);
    }

    /** Is WooCommerce Subscriptions (or a compatible plugin) active? */
    public static function active() {
        return class_exists('WC_Subscriptions') || function_exists('wcs_get_subscriptions_for_renewal_order');
    }

    /** Is this order a subscription renewal order? */
    public static function is_renewal($order) {
        if (!$order instanceof WC_Order) return false;
        if (function_exists('wcs_order_contains_renewal')) return (bool) wcs_order_contains_renewal($order);
        return (string) $order->get_meta(self::RENEWAL_META) === 'yes';
    }

    /**
     * The coin the subscription was paid with before: the renewal's
     * subscription(s), then their parent order. '' when unknown.
     */
    public static function previous_ticker($renewal_order) {
        if (!function_exists('wcs_get_subscriptions_for_renewal_order')) return '';
        foreach ((array) wcs_get_subscriptions_for_renewal_order($renewal_order) as $subscription) {
            if (!is_object($subscription)) continue;
            $t = (string) $subscription->get_meta('_receivify_ticker');
            if ($t !== '') return $t;
            $parent = method_exists($subscription, 'get_parent') ? $subscription->get_parent() : null;
            if ($parent instanceof WC_Order) {
                $t = (string) $parent->get_meta('_receivify_ticker');
                if ($t !== '') return $t;
            }
        }
        return '';
    }

    /**
     * Email the customer the renewal invoice (Subscriptions' "Customer renewal
     * invoice" when it exists, else WooCommerce's "Customer invoice / Order
     * details"), once per renewal order. email_notice() adds the explanation.
     *
     * @return bool sent
     */
    public static function send_renewal_email($order) {
        if (!$order instanceof WC_Order || (string) $order->get_meta(self::MAILED_META) !== '') return false;
        $mailer = function_exists('WC') ? WC()->mailer() : null;
        $emails = $mailer ? $mailer->get_emails() : array();
        $email = null;
        foreach (array('WCS_Email_Customer_Renewal_Invoice', 'WC_Email_Customer_Invoice') as $id) {
            if (!empty($emails[$id]) && is_object($emails[$id]) && method_exists($emails[$id], 'trigger')) { $email = $emails[$id]; break; }
        }
        if (!$email) return false;
        $order->update_meta_data(self::RENEWAL_META, 'yes');
        $order->update_meta_data(self::MAILED_META, (string) time());
        $order->save();
        $email->trigger($order->get_id(), $order);
        return true;
    }

    /**
     * The paragraph on a renewal order's customer emails while it is unpaid:
     * why it is not charged automatically, and the direct pay link.
     */
    public static function email_notice($order, $sent_to_admin = false, $plain_text = false, $email = null) {
        if ($sent_to_admin || !$order instanceof WC_Order || $order->get_payment_method() !== 'receivify') return;
        if (!$order->needs_payment() || !self::is_renewal($order)) return;
        $text = __('Your subscription has renewed. Crypto payments cannot be taken from your wallet automatically, so please pay this renewal yourself using the link below. Your subscription continues as soon as the payment is confirmed.', 'receivify-payments');
        $url = (string) $order->get_meta('_receivify_renewal_pay_url');
        if ($url === '') $url = $order->get_checkout_payment_url();
        if ($plain_text) {
            echo esc_html($text) . "\n\n" . esc_html__('Pay now:', 'receivify-payments') . ' ' . esc_url_raw($url) . "\n\n";
            return;
        }
        echo '<p>' . esc_html($text) . '</p><p><a href="' . esc_url($url) . '"><strong>' . esc_html__('Pay this renewal', 'receivify-payments') . '</strong></a></p>';
    }
}
