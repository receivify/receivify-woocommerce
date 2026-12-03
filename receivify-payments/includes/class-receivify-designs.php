<?php
/**
 * On-site payment page designs (setting "Payment page design").
 *
 * "original" is the 1.4 page (templates/receivify/checkout.php +
 * assets/css/receivify-checkout.css) and stays the default, so an upgraded
 * store, and any theme override of receivify/checkout.php, look exactly as
 * before. The other five are full template sets:
 *
 *   templates/receivify/designs/<slug>/checkout.php   the markup
 *   templates/receivify/designs/<slug>/style.css      every rule under .receivify-d-<slug>
 *
 * Both are overridable from the theme:
 *   yourtheme/woocommerce/receivify/designs/<slug>/checkout.php
 *   yourtheme/woocommerce/receivify/designs/<slug>/style.css
 *
 * All designs share one data contract (see WC_Gateway_Receivify::checkout_args())
 * and one script (assets/js/receivify-checkout.js), which finds elements by
 * data-receivify-* attributes only.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Designs {
    const DEFAULT_SLUG = 'original';

    /** slug => [name, one-line description]. Order = order on the settings screen. */
    public static function all() {
        return array(
            'original' => array(__('Original', 'receivify-payments'), __('The standard page: QR code next to the amount and address. Default.', 'receivify-payments')),
            'classic' => array(__('Classic card', 'receivify-payments'), __('One centred box: QR code on top, amount and address below.', 'receivify-payments')),
            'split' => array(__('Split', 'receivify-payments'), __('Order summary on the left, payment on the right. Stacks on narrow screens.', 'receivify-payments')),
            'receipt' => array(__('Receipt', 'receivify-payments'), __('Looks like a paper receipt listing the order and the amount to pay.', 'receivify-payments')),
            'steps' => array(__('Steps', 'receivify-payments'), __('Shows the payment as three steps: Send, Confirming, Paid.', 'receivify-payments')),
            'compact' => array(__('Compact', 'receivify-payments'), __('Small and tidy, for narrow themes. The QR code opens when tapped.', 'receivify-payments')),
        );
    }

    /** A known slug, else the default. */
    public static function sanitize($slug) {
        $slug = sanitize_key((string) $slug);
        return array_key_exists($slug, self::all()) ? $slug : self::DEFAULT_SLUG;
    }

    /** The template name for wc_get_template(). */
    public static function template($slug) {
        $slug = self::sanitize($slug);
        return $slug === 'original' ? 'receivify/checkout.php' : 'receivify/designs/' . $slug . '/checkout.php';
    }

    /**
     * The stylesheet URL: the theme's override when there is one (child theme
     * first), else the plugin's. '' for "original", which uses receivify-checkout.css.
     */
    public static function style_url($slug) {
        $slug = self::sanitize($slug);
        if ($slug === 'original') return '';
        $rel = 'receivify/designs/' . $slug . '/style.css';
        $theme_rel = (function_exists('WC') ? WC()->template_path() : 'woocommerce/') . $rel;
        if (file_exists(trailingslashit(get_stylesheet_directory()) . $theme_rel)) return trailingslashit(get_stylesheet_directory_uri()) . $theme_rel;
        if (file_exists(trailingslashit(get_template_directory()) . $theme_rel)) return trailingslashit(get_template_directory_uri()) . $theme_rel;
        return plugins_url('templates/' . $rel, RECEIVIFY_PAYMENTS_FILE);
    }

    /** The settings-screen thumbnail (static SVG in assets/designs/). */
    public static function thumbnail_url($slug) {
        return plugins_url('assets/designs/' . self::sanitize($slug) . '.svg', RECEIVIFY_PAYMENTS_FILE);
    }

    /** The admin-only sample rendering (admin-post.php, capability + nonce, never calls the API). */
    public static function preview_url($slug) {
        return wp_nonce_url(add_query_arg(array('action' => 'receivify_preview_design', 'design' => self::sanitize($slug)), admin_url('admin-post.php')), 'receivify_preview_design');
    }

    /** Payment URI schemes the "Open in wallet" link may use (payment_uri / solana_pay_uri from the API). */
    public static function wallet_schemes() {
        return array('bitcoin', 'litecoin', 'dogecoin', 'bitcoincash', 'monero', 'zcash', 'solana', 'ethereum', 'tron');
    }
}
