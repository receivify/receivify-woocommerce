<?php
/**
 * Plugin Name: Receivify Payments
 * Plugin URI: https://receivify.io
 * Description: Accept Bitcoin & crypto in WooCommerce via Receivify. Non-custodial, fiat-priced, signed webhooks. Hosted or on-site checkout.
 * Version: 1.7.2
 * Author: Receivify
 * Text Domain: receivify-payments
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.2
 * WC requires at least: 6.0
 * WC tested up to: 10.0
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * The order total is sent to Receivify in the store currency (fiat); Receivify
 * locks the crypto rate and calls back a SIGNED webhook when the payment
 * settles. We verify the signature before touching the order.
 *
 * FILES
 *   includes/class-wc-gateway-receivify.php   the gateway (checkout, order-pay page, webhook)
 *   includes/class-receivify-settings.php     settings fields, migrations, export
 *   includes/class-receivify-coins.php        the coin list, categories, live filter
 *   includes/class-receivify-appearance.php   appearance settings -> CSS variables
 *   includes/class-receivify-designs.php      on-site payment page designs (templates/receivify/designs/)
 *   includes/class-receivify-payouts.php      payout-address status (read-only) and the checkout gate
 *   includes/class-receivify-order-payment.php "Receivify payment" on the order: locked fiat, coin, txids with explorer links
 *   includes/class-receivify-account.php      "Your Receivify account" panel (GET /api/v1/account, read-only, cached)
 *   includes/class-receivify-admin.php        test connection, test webhook, Connect (email + code), import/export, status report
 *   includes/class-receivify-subscriptions.php WooCommerce Subscriptions: renewals invoiced + emailed (1.7.0)
 *   includes/class-receivify-api.php          one API call
 *   includes/class-receivify-logger.php       debug log (WC_Logger, source "receivify")
 *   includes/class-wc-receivify-blocks.php    block checkout registration
 *   includes/class-wc-receivify-email-instructions.php   optional payment instructions email
 *   templates/receivify/*.php                 overridable in yourtheme/woocommerce/receivify/
 *   templates/receivify/designs/<slug>/       the five on-site designs (checkout.php + style.css), overridable too
 */

if (!defined('ABSPATH')) exit;

define('RECEIVIFY_PAYMENTS_FILE', __FILE__);
define('RECEIVIFY_PAYMENTS_VERSION', '1.7.2');
define('RECEIVIFY_PAYMENTS_MIN_PHP', '7.2');
define('RECEIVIFY_PAYMENTS_MIN_WP', '5.8');
define('RECEIVIFY_PAYMENTS_MIN_WC', '6.0');

// Plain classes with no WooCommerce parent: loaded now, so the block checkout
// integration (registered before plugins_loaded runs) can use them.
require_once __DIR__ . '/includes/class-receivify-logger.php';
require_once __DIR__ . '/includes/class-receivify-api.php';
require_once __DIR__ . '/includes/class-receivify-coins.php';
require_once __DIR__ . '/includes/class-receivify-settings.php';
require_once __DIR__ . '/includes/class-receivify-appearance.php';
require_once __DIR__ . '/includes/class-receivify-designs.php';
require_once __DIR__ . '/includes/class-receivify-payouts.php';
require_once __DIR__ . '/includes/class-receivify-account.php';
require_once __DIR__ . '/includes/class-receivify-subscriptions.php';

/*
 * Declare what this plugin is compatible with. Without it WooCommerce flags the
 * plugin as incompatible with High-Performance Order Storage (the default order
 * store on new installs) and with the block checkout. Both declarations are
 * true: orders are only touched through the WC_Order CRUD API (no direct post
 * meta), and the block checkout is supported via includes/class-wc-receivify-blocks.php.
 */
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

/**
 * What is missing for this plugin to run: an empty list when PHP, WordPress
 * and WooCommerce are all new enough.
 *
 * @return string[] human-readable problems
 */
function receivify_payments_requirement_errors() {
    global $wp_version;
    $errors = array();
    if (version_compare(PHP_VERSION, RECEIVIFY_PAYMENTS_MIN_PHP, '<')) {
        /* translators: 1: required PHP version, 2: current PHP version */
        $errors[] = sprintf(__('PHP %1$s or newer (this server runs %2$s).', 'receivify-payments'), RECEIVIFY_PAYMENTS_MIN_PHP, PHP_VERSION);
    }
    if (isset($wp_version) && version_compare($wp_version, RECEIVIFY_PAYMENTS_MIN_WP, '<')) {
        /* translators: 1: required WordPress version, 2: current version */
        $errors[] = sprintf(__('WordPress %1$s or newer (this site runs %2$s).', 'receivify-payments'), RECEIVIFY_PAYMENTS_MIN_WP, $wp_version);
    }
    if (!class_exists('WooCommerce') || !defined('WC_VERSION')) {
        $errors[] = __('WooCommerce, installed and active.', 'receivify-payments');
    } elseif (version_compare(WC_VERSION, RECEIVIFY_PAYMENTS_MIN_WC, '<')) {
        /* translators: 1: required WooCommerce version, 2: current version */
        $errors[] = sprintf(__('WooCommerce %1$s or newer (this site runs %2$s).', 'receivify-payments'), RECEIVIFY_PAYMENTS_MIN_WC, WC_VERSION);
    }
    return $errors;
}

/*
 * Translations: WordPress.org language packs load by themselves; the bundled
 * languages/ files (1.7.0: 16 languages) cover sites before a pack exists.
 * WordPress looks in wp-content/languages/plugins/ first, so a language pack
 * always wins over the bundled file.
 */
add_action('init', function () {
    load_plugin_textdomain('receivify-payments', false, dirname(plugin_basename(__FILE__)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- bundled translations for languages without a pack yet.
}, 0);

add_action('plugins_loaded', function () {
    if (receivify_payments_requirement_errors()) {
        // Explain in the admin instead of failing with a fatal error.
        add_action('admin_notices', function () {
            if (!current_user_can('activate_plugins')) return;
            echo '<div class="notice notice-error"><p><strong>' . esc_html__('Receivify Payments is inactive. It needs:', 'receivify-payments') . '</strong></p><ul style="list-style:disc;margin-left:2em;">';
            foreach (receivify_payments_requirement_errors() as $e) echo '<li>' . esc_html($e) . '</li>';
            echo '</ul></div>';
        });
        return;
    }

    require_once __DIR__ . '/includes/class-wc-gateway-receivify.php';
    // 1.6.2: order-pay page reloads (on-hold / expired / paid) - see the method.
    WC_Gateway_Receivify::register_static_hooks();
    // 1.6.3: the payment (locked fiat, coin, txids) on the admin and customer order screens.
    require_once __DIR__ . '/includes/class-receivify-order-payment.php';
    Receivify_Order_Payment::init();
    // 1.7.0: WooCommerce Subscriptions renewal emails (the gateway hook lives on the gateway).
    Receivify_Subscriptions::init();

    // Versioned settings migrations (1.3.0: accepted-coins list; 1.4.0: new
    // settings with 1.3 behaviour). On init, after translations load.
    add_action('init', array('Receivify_Settings', 'migrate'), 1);

    if (is_admin()) {
        require_once __DIR__ . '/includes/class-receivify-admin.php';
        Receivify_Admin::init();
    }

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_Receivify';
        return $gateways;
    });

    // The optional "payment instructions" customer email.
    add_filter('woocommerce_email_classes', function ($emails) {
        require_once __DIR__ . '/includes/class-wc-receivify-email-instructions.php';
        $emails['WC_Receivify_Email_Instructions'] = new WC_Receivify_Email_Instructions();
        return $emails;
    });
}, 10);

/*
 * Block checkout. Since WooCommerce 8.3 a new store's checkout page is the block
 * checkout, which lists ONLY payment methods registered with the Blocks registry
 * — without this the gateway is invisible to customers there.
 */
add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) return;
    if (receivify_payments_requirement_errors()) return;
    require_once __DIR__ . '/includes/class-wc-receivify-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
        $registry->register(new WC_Receivify_Blocks_Payment_Method());
    });
});
