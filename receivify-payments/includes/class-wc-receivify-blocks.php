<?php
/**
 * Cart & Checkout Blocks support.
 *
 * Since WooCommerce 8.3 a fresh store's checkout page is the BLOCK checkout,
 * which only lists payment methods that register themselves on the client
 * through `wc.wcBlocksRegistry`. A classic WC_Payment_Gateway on its own is
 * invisible there — the customer sees "no payment methods available". This
 * class is that registration. Payment itself still runs through the gateway's
 * process_payment(), which the Store API calls for classic gateways.
 *
 * Kept in sync with the classic checkout: the same coins, layout, logos,
 * badges, names, category groups, search box, theme, CSS variables, custom CSS,
 * button label and gateway icon (assets/js/receivify-blocks.js renders them).
 */

if (!defined('ABSPATH')) exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_Receivify_Blocks_Payment_Method extends AbstractPaymentMethodType {
    /** Must equal WC_Gateway_Receivify::$id. */
    protected $name = 'receivify';

    public function initialize() {
        $this->settings = get_option('woocommerce_receivify_settings', array());
    }

    public function is_active() {
        if (!filter_var($this->get_setting('enabled', false), FILTER_VALIDATE_BOOLEAN)) return false;
        // Hidden when no accepted coin has an active payout address (as on the classic checkout).
        $gateway = $this->gateway();
        return !$gateway || !method_exists($gateway, 'has_payout_ready_coin') || $gateway->has_payout_ready_coin();
    }

    public function get_payment_method_script_handles() {
        // The picker's styles (radio cards, logos, network badges), plus the merchant's appearance.
        wp_enqueue_style('receivify-checkout', plugins_url('assets/css/receivify-checkout.css', RECEIVIFY_PAYMENTS_FILE), array(), RECEIVIFY_PAYMENTS_VERSION);
        $gateway = $this->gateway();
        if ($gateway) {
            $css = Receivify_Appearance::inline_css($gateway->appearance());
            if ($css !== '') wp_add_inline_style('receivify-checkout', $css);
        }
        wp_register_script(
            'wc-receivify-blocks',
            plugins_url('assets/js/receivify-blocks.js', RECEIVIFY_PAYMENTS_FILE),
            array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'),
            RECEIVIFY_PAYMENTS_VERSION,
            true
        );
        return array('wc-receivify-blocks');
    }

    public function get_payment_method_data() {
        $gateway = $this->gateway();
        $look = $gateway ? $gateway->appearance() : array();
        $groups = array();
        foreach (Receivify_Coins::groups() as $id => $label) $groups[] = array('id' => $id, 'label' => $label);
        $label = $gateway ? trim((string) $gateway->get_option('button_label', '')) : '';
        return array(
            'title' => $this->get_setting('title', __('Pay with crypto', 'receivify-payments')),
            'description' => $this->get_setting('description', __('Pay with Bitcoin or another cryptocurrency.', 'receivify-payments')),
            'supports' => array('products'),
            // The coins the owner enabled (and the account can settle), with
            // bundled logo URLs. Empty when one coin is fixed: no picker then.
            // The choice is posted as `receivify_coin` and re-validated server-side.
            'coins' => $gateway ? $gateway->checkout_coin_cards() : array(),
            'legend' => __('Pay with', 'receivify-payments'),
            'groups' => $groups,
            'group' => isset($look['checkout_group']) && $look['checkout_group'] === 'yes',
            'layout' => isset($look['picker_layout']) ? (string) $look['picker_layout'] : 'grid',
            'scopeClass' => Receivify_Appearance::scope_classes($look),
            'pickerClass' => Receivify_Appearance::picker_classes($look),
            'icons' => $gateway ? $gateway->icon_urls() : array(),
            'buttonLabel' => $label,
            'rules' => $gateway ? $gateway->availability_rules() : array(),
            'i18n' => array(
                'search' => __('Search coins or networks…', 'receivify-payments'),
                'noMatch' => __('No coin matches.', 'receivify-payments'),
                'choose' => __('Please choose a coin to pay with.', 'receivify-payments'),
            ),
        );
    }

    /** The gateway instance, so classic and block checkout share one source of truth. */
    private function gateway() {
        if (!function_exists('WC') || !WC()->payment_gateways()) return null;
        $gateways = WC()->payment_gateways()->payment_gateways();
        if (empty($gateways['receivify']) || !method_exists($gateways['receivify'], 'appearance')) return null;
        return $gateways['receivify'];
    }
}
