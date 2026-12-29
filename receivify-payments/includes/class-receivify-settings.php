<?php
/**
 * The gateway's settings: the form fields (in tabs and headed groups), the versioned
 * settings migrations, and the export / import of non-secret settings.
 *
 * DEFAULTS KEEP 1.3 BEHAVIOUR. Every setting added in 1.4.0 defaults to what
 * the plugin already did: no gateway icon, grid picker with logos and badges,
 * the same order statuses per event, stock reduced when the order is placed,
 * no extra emails, the normal thank-you page. The 1.5.0 settings do the same:
 * the "Original" payment page design, and the hosted page's 3-second return.
 *
 * Stored in the option `woocommerce_receivify_settings` (WooCommerce's
 * WC_Settings_API); the settings schema version is in `receivify_settings_version`.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Settings {
    const OPTION = 'woocommerce_receivify_settings';
    const VERSION_OPTION = 'receivify_settings_version';
    const HEALTH_OPTION = 'receivify_webhook_health';

    /** Never exported, never imported. */
    const SECRET_KEYS = array('api_key', 'webhook_secret', 'webhook_secret_previous');

    /** Field types that hold no value (headings, buttons, read-outs). */
    const NO_VALUE_TYPES = array('title', 'receivify_tools', 'receivify_health', 'receivify_payouts', 'receivify_account');

    /* ----------------------------------------------------------- migrations */

    /**
     * Run every migration newer than the stored schema version, once, in order.
     * Each step is idempotent, so a half-finished run is safe to repeat.
     * Hooked on plugins_loaded (priority 5), before the gateway reads settings.
     */
    public static function migrate() {
        $from = (string) get_option(self::VERSION_OPTION, '0');
        if (version_compare($from, RECEIVIFY_PAYMENTS_VERSION, '>=')) return;

        if (version_compare($from, '1.3.0', '<')) {
            Receivify_Coins::migrate_settings();
        }
        if (version_compare($from, '1.5.0', '<')) {
            // 1.4.0 and 1.5.0 both only add settings: fill in the missing ones.
            self::migrate_140();
        }
        if (version_compare($from, '1.5.1', '<')) {
            self::migrate_151();
        }
        update_option(self::VERSION_OPTION, RECEIVIFY_PAYMENTS_VERSION);
    }

    /**
     * 1.4.0: write the new settings with the values that keep 1.3 behaviour,
     * so an upgraded store's export and settings screen show them explicitly.
     * Only fills keys that are missing; a fresh install (no settings) is left alone.
     */
    private static function migrate_140() {
        $settings = get_option(self::OPTION, null);
        if (!is_array($settings)) return;
        foreach (self::defaults() as $key => $value) {
            if (!array_key_exists($key, $settings)) $settings[$key] = $value;
        }
        update_option(self::OPTION, $settings);
    }

    /**
     * 1.5.1: "After payment on the Receivify page" (return_mode) and "Return
     * delay" became one field, "Back to your store after N seconds", where 0
     * means "show a Back to store button only". A store that had chosen the
     * button gets a delay of 0, so it keeps the same behaviour; return_mode
     * itself is still stored (derived from the delay on every save).
     */
    private static function migrate_151() {
        $settings = get_option(self::OPTION, null);
        if (!is_array($settings)) return;
        if (isset($settings['return_mode']) && $settings['return_mode'] === 'button') $settings['return_delay'] = '0';
        self::sync_return_mode($settings);
        update_option(self::OPTION, $settings);
    }

    /** return_mode follows return_delay: 0 seconds = "button", anything else = "auto". */
    public static function sync_return_mode(array &$settings) {
        $delay = isset($settings['return_delay']) ? $settings['return_delay'] : '3';
        $delay = trim((string) (is_scalar($delay) ? $delay : ''));
        // Same rule as WC_Gateway_Receivify::clamp_delay(): only a whole number 0 means 0.
        $settings['return_mode'] = (preg_match('/^\d{1,6}$/', $delay) && (int) $delay === 0) ? 'button' : 'auto';
    }

    /** key => default, for every field that stores a value. */
    public static function defaults() {
        $out = array();
        foreach (self::fields(false) as $key => $field) {
            if (in_array($field['type'], self::NO_VALUE_TYPES, true)) continue;
            $out[$key] = isset($field['default']) ? $field['default'] : '';
        }
        return $out;
    }

    /* ---------------------------------------------------- order status map */

    /** Allowed WooCommerce statuses per Receivify event ('' = leave the status, add a note). */
    public static function status_choices($event) {
        $keep = __('Do not change the status (note only)', 'receivify-payments');
        $choices = array(
            'paid' => array(
                '' => __('WooCommerce default (Processing, or Completed for virtual/downloadable orders)', 'receivify-payments'),
                'processing' => _x('Processing', 'Order status', 'receivify-payments'),
                'completed' => _x('Completed', 'Order status', 'receivify-payments'),
            ),
            'confirming' => array('on-hold' => _x('On hold', 'Order status', 'receivify-payments'), '' => $keep),
            'partial' => array('on-hold' => _x('On hold', 'Order status', 'receivify-payments'), 'failed' => _x('Failed', 'Order status', 'receivify-payments'), '' => $keep),
            'expired' => array('cancelled' => _x('Cancelled', 'Order status', 'receivify-payments'), 'failed' => _x('Failed', 'Order status', 'receivify-payments'), 'on-hold' => _x('On hold', 'Order status', 'receivify-payments'), '' => $keep),
            'cancelled' => array('cancelled' => _x('Cancelled', 'Order status', 'receivify-payments'), 'failed' => _x('Failed', 'Order status', 'receivify-payments'), 'on-hold' => _x('On hold', 'Order status', 'receivify-payments'), '' => $keep),
            'failed' => array('failed' => _x('Failed', 'Order status', 'receivify-payments'), 'cancelled' => _x('Cancelled', 'Order status', 'receivify-payments'), 'on-hold' => _x('On hold', 'Order status', 'receivify-payments'), '' => $keep),
        );
        return isset($choices[$event]) ? $choices[$event] : array('' => $keep);
    }

    /** 1.3 behaviour per event. */
    const STATUS_DEFAULTS = array('paid' => '', 'confirming' => 'on-hold', 'partial' => 'on-hold', 'expired' => 'cancelled', 'cancelled' => 'cancelled', 'failed' => 'failed');

    /* ---------------------------------------------------------------- tabs */

    /**
     * The settings screen's tabs, in order: slug => label. The slug is the URL
     * hash (#receivify-<slug>) that opens the tab.
     */
    public static function tabs() {
        return array(
            'connection' => __('Connection', 'receivify-payments'),
            'coins' => __('Coins', 'receivify-payments'),
            'checkout' => __('Checkout', 'receivify-payments'),
            'appearance' => __('Appearance', 'receivify-payments'),
            'orders' => __('Order handling', 'receivify-payments'),
            'advanced' => __('Advanced', 'receivify-payments'),
        );
    }

    /* -------------------------------------------------------------- fields */

    /**
     * The form fields. Every field carries `tab` (a key of tabs()) and may carry
     * `more` (shown in the tab's collapsed "More options" area) and `show_if`
     * (key => value: the row is only shown while that other setting has that
     * value). `title` fields are the small group headings, each with a
     * one-sentence intro. The option keys and stored values are the same as in
     * 1.5.0; only labels, order and grouping changed in 1.5.1 (and the
     * return_mode / return_delay pair became one field, see migrate_151()).
     *
     * @param bool $with_options false skips building long option lists
     *                           (countries, currencies, shipping methods) — they
     *                           are only needed on the settings screen.
     */
    public static function fields($with_options = true) {
        $countries = array();
        $currencies = array();
        $shipping = array();
        if ($with_options) {
            if (function_exists('WC') && WC()->countries) $countries = WC()->countries->get_countries();
            if (function_exists('get_woocommerce_currencies')) $currencies = get_woocommerce_currencies();
            if (function_exists('WC') && WC()->shipping()) {
                foreach (WC()->shipping()->get_shipping_methods() as $id => $method) {
                    $shipping[$id] = $method->get_method_title();
                }
            }
        }
        $yes = 'yes';
        $f = array();
        $tab = 'connection';
        $more = false;
        // Adds a field in the current tab (and "More options" area while $more is true).
        $add = function ($key, $field) use (&$f, &$tab, &$more) {
            $field['tab'] = $tab;
            if ($more) $field['more'] = true;
            $f[$key] = $field;
        };
        $toggle = array('role' => 'switch');
        $webhook = $with_options && class_exists('Receivify_Admin') ? Receivify_Admin::webhook_url() : '';

        /* ============================================================ Connection */
        $tab = 'connection';
        $add('section_general', array('type' => 'title', 'title' => __('Your Receivify account', 'receivify-payments'),
            'description' => __('Click Connect and sign in with your email and a one-time code: the API key and webhook secret are created and saved for you. Or paste them from your Receivify dashboard, click Save changes, then click Test connection.', 'receivify-payments')));
        $add('enabled', array('title' => __('Offer crypto at checkout', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Customers see "Pay with crypto" as a payment option.', 'receivify-payments'),
            'description' => __('Default: off. Turn it on once Test connection says everything is OK.', 'receivify-payments')));
        $add('connect', array('title' => __('Connect this store', 'receivify-payments'), 'type' => 'receivify_connect'));
        $add('api_key', array('title' => __('API key', 'receivify-payments'), 'type' => 'password', 'default' => '', 'placeholder' => 'rcv_live_…',
            'description' => __('Starts with rcv_live_. Find it in your Receivify dashboard under Settings → API keys. It stays on your server and is never shown to customers.', 'receivify-payments')));
        $add('webhook_secret', array('title' => __('Webhook secret', 'receivify-payments'), 'type' => 'password', 'default' => '', 'placeholder' => 'whsec_…',
            'description' => $webhook !== ''
                /* translators: %s: this store's webhook address */
                ? sprintf(__('Starts with whsec_. Lets this store check that payment updates really come from Receivify. In your Receivify dashboard, add a webhook for this address: %s', 'receivify-payments'), '<code>' . esc_html($webhook) . '</code>')
                : __('Starts with whsec_. Lets this store check that payment updates really come from Receivify.', 'receivify-payments')));
        $add('tools', array('title' => __('Check the connection', 'receivify-payments'), 'type' => 'receivify_tools', 'mode' => 'connection'));
        $add('account', array('title' => __('Account summary', 'receivify-payments'), 'type' => 'receivify_account'));
        $add('section_payouts', array('type' => 'title', 'title' => __('Where your money goes', 'receivify-payments'),
            'description' => __('Each coin is paid out to the address you set in your Receivify dashboard. Coins without an address are hidden from customers.', 'receivify-payments')));
        $add('payouts', array('title' => __('Payout addresses', 'receivify-payments'), 'type' => 'receivify_payouts'));
        $more = true;
        $add('api_url', array('title' => __('Receivify address', 'receivify-payments'), 'type' => 'text', 'default' => 'https://receivify.io', 'placeholder' => 'https://receivify.io',
            'description' => __('Only change this if Receivify gave you a different address. Must start with https:// and be a public address. Default: https://receivify.io', 'receivify-payments')));
        $add('webhook_secret_previous', array('title' => __('Old webhook secret (while switching)', 'receivify-payments'), 'type' => 'password', 'default' => '',
            'description' => __('Only for the 24 hours after you create a new webhook secret: paste the old one here so payments already under way still update. Empty it afterwards.', 'receivify-payments')));
        $more = false;

        /* ================================================================= Coins */
        $tab = 'coins';
        $add('section_coins', array('type' => 'title', 'title' => __('Which coins you accept', 'receivify-payments'),
            'description' => __('Tick the coins customers can pay with. A coin marked "needs payout address" stays hidden until you add an address for it in Receivify.', 'receivify-payments')));
        $add('coin_mode', array('title' => __('How customers pick a coin', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'choose',
            'options' => array('choose' => __('Customers choose', 'receivify-payments'), 'fixed' => __('One coin only', 'receivify-payments')),
            'hints' => array('choose' => __('They pick from the coins you tick below. Recommended.', 'receivify-payments'), 'fixed' => __('No choice: every order is paid in the one coin you pick.', 'receivify-payments')),
            'icons' => array('choose' => 'screenoptions', 'fixed' => 'marker')));
        $add('asset', array('title' => __('The one coin', 'receivify-payments'), 'type' => 'select', 'default' => 'btc', 'show_if' => array('coin_mode' => 'fixed'),
            'options' => $with_options ? Receivify_Coins::options() : array(),
            'description' => __('Every order is paid in this coin. Default: Bitcoin.', 'receivify-payments')));
        $add('assets_enabled', array('title' => __('Accepted coins', 'receivify-payments'), 'type' => 'receivify_coins', 'default' => Receivify_Coins::DEFAULTS, 'show_if' => array('coin_mode' => 'choose'),
            'description' => __('Each coin on its network, in groups. Coins your Receivify account cannot accept right now are hidden from customers automatically.', 'receivify-payments')));

        /* ============================================================== Checkout */
        $tab = 'checkout';
        $add('section_behaviour', array('type' => 'title', 'title' => __('Where customers pay', 'receivify-payments'),
            'description' => __('Choose whether customers pay on Receivify\'s secure page or stay on your store.', 'receivify-payments')));
        $add('display_mode', array('title' => __('Where customers pay', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'redirect',
            'options' => array('redirect' => __('On Receivify\'s page', 'receivify-payments'), 'onsite' => __('On your store', 'receivify-payments')),
            'hints' => array(
                'redirect' => __('Customers go to a secure Receivify page to pay, then come back to your store. Default.', 'receivify-payments'),
                'onsite' => __('Customers stay on your site and pay on your order page instead of going to Receivify.', 'receivify-payments'),
            ),
            'icons' => array('redirect' => 'external', 'onsite' => 'store')));
        $add('wc_order_summary', array('title' => __('WooCommerce order summary above the payment', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'hide',
            'options' => array('hide' => __('Hide it', 'receivify-payments'), 'cards' => __('Show it as cards', 'receivify-payments')),
            'hints' => array(
                'hide' => __('WooCommerce\'s own list (order number, date, total, payment method) is hidden, because the payment box already shows the order. Default.', 'receivify-payments'),
                'cards' => __('Shows that list as a neat row of labelled cards in your theme\'s style, above the payment box.', 'receivify-payments'),
            ),
            'icons' => array('hide' => 'hidden', 'cards' => 'grid-view')));
        $add('section_onsite', array('type' => 'title', 'title' => __('Payment page design', 'receivify-payments'),
            'description' => __('How the payment page looks when customers pay on your store. It sits inside your theme, between your own header and footer.', 'receivify-payments')));
        $add('checkout_design', array('title' => __('Design', 'receivify-payments'), 'type' => 'receivify_designs', 'default' => 'original',
            'description' => __('Pick a card, then Save changes. "Preview" opens a sample with made-up data in a new tab. Colours and texts come from the Appearance tab. Default: Original.', 'receivify-payments')));
        $add('section_after', array('type' => 'title', 'title' => __('After payment', 'receivify-payments'),
            'description' => __('Where customers end up once they have paid.', 'receivify-payments')));
        $add('return_delay', array('title' => __('Back to your store after', 'receivify-payments'), 'type' => 'number', 'default' => '3', 'css' => 'width:6em;',
            'custom_attributes' => array('min' => 0, 'max' => 30, 'step' => 1), 'suffix' => __('seconds', 'receivify-payments'),
            'description' => __('On Receivify\'s page, the "Paid" message shows this long before customers are sent back automatically. 0 = show a "Back to store" button instead. Default: 3 seconds.', 'receivify-payments')));
        $add('redirect_after_paid', array('title' => __('Page they come back to', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'thankyou',
            'options' => array('thankyou' => __('Your thank-you page', 'receivify-payments'), 'custom' => __('A page you choose', 'receivify-payments')),
            'hints' => array('thankyou' => __('WooCommerce\'s normal "Order received" page. Default.', 'receivify-payments'), 'custom' => __('Any https page on your site, e.g. a special thank-you page.', 'receivify-payments')),
            'icons' => array('thankyou' => 'yes-alt', 'custom' => 'admin-links')));
        $add('redirect_url', array('title' => __('Your page\'s address', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => 'https://', 'show_if' => array('redirect_after_paid' => 'custom'),
            'description' => __('e.g. https://yourshop.com/thanks/?order={order}. {order} becomes the order number and {key} the order key. Must start with https://.', 'receivify-payments')));

        // 1.6.0: extras on the payment page while the customer waits. All off by default.
        $add('section_live', array('type' => 'title', 'title' => __('Live status', 'receivify-payments'),
            'description' => __('Extra detail on the payment page on your store while the customer waits for their payment to go through. Only when customers pay on your store.', 'receivify-payments')));
        $add('live_txid', array('title' => __('Transaction ID', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show the transaction ID once payment is seen.', 'receivify-payments'),
            'description' => __('A short version of the ID with a Copy button and a "View on explorer" link, so customers can see their payment on the network. Default: off.', 'receivify-payments')));
        $add('live_progress', array('title' => __('Progress bar', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show a confirmations progress bar.', 'receivify-payments'),
            'description' => __('e.g. "2 of 6 confirmations". For networks that finalise instead of counting (Ethereum, Solana, Tron…) it shows "Waiting for the network to finalise". Default: off.', 'receivify-payments')));
        $add('live_celebrate', array('title' => __('Celebrate when paid', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'none',
            'options' => array('none' => __('Nothing', 'receivify-payments'), 'confetti' => __('Confetti', 'receivify-payments'), 'checkmark' => __('Checkmark', 'receivify-payments')),
            'hints' => array(
                'none' => __('Just the "Payment received" message. Default.', 'receivify-payments'),
                'confetti' => __('A short burst of confetti (a checkmark for customers who prefer less motion).', 'receivify-payments'),
                'checkmark' => __('A green tick that draws itself.', 'receivify-payments'),
            ),
            'icons' => array('none' => 'minus', 'confetti' => 'star-filled', 'checkmark' => 'yes-alt')));
        $more = true;
        $placeholders = __('You can use {confirmations}, {required} and {txid}. Empty = the standard text.', 'receivify-payments');
        $add('msg_detected', array('title' => __('Message: payment seen', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('Payment detected — waiting for confirmations.', 'receivify-payments'),
            /* translators: %s: the list of placeholders */
            'description' => sprintf(__('Shown as soon as the payment appears on the network. %s', 'receivify-payments'), $placeholders)));
        $add('msg_confirming', array('title' => __('Message: confirming', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('Payment detected — waiting for confirmations.', 'receivify-payments'),
            /* translators: %s: the list of placeholders */
            'description' => sprintf(__('Shown once it has at least one confirmation, e.g. "Confirming: {confirmations} of {required}". %s', 'receivify-payments'), $placeholders)));
        $add('msg_paid', array('title' => __('Message: paid', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('Payment received! Taking you to your order…', 'receivify-payments'),
            /* translators: %s: the list of placeholders */
            'description' => sprintf(__('Shown when the payment is complete. %s', 'receivify-payments'), $placeholders)));
        $add('msg_expired', array('title' => __('Message: time ran out', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('This payment window has closed.', 'receivify-payments'),
            /* translators: %s: the list of placeholders */
            'description' => sprintf(__('Shown when nobody paid in time. %s', 'receivify-payments'), $placeholders)));
        $more = false;

        /* ============================================================ Appearance */
        $tab = 'appearance';
        $add('section_appearance', array('type' => 'title', 'title' => __('At checkout', 'receivify-payments'),
            'description' => __('What customers see in your list of payment methods.', 'receivify-payments')));
        $add('title', array('title' => __('Name at checkout', 'receivify-payments'), 'type' => 'text', 'default' => __('Pay with crypto', 'receivify-payments'),
            'description' => __('The name of this payment option, e.g. "Pay with crypto". Default: Pay with crypto.', 'receivify-payments')));
        $add('description', array('title' => __('Text under the name', 'receivify-payments'), 'type' => 'textarea', 'default' => __('Pay with Bitcoin, USDT, USDC or another cryptocurrency.', 'receivify-payments'),
            'description' => __('One short sentence customers see when they choose crypto.', 'receivify-payments')));
        $add('icon_mode', array('title' => __('Icon next to the name', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'none',
            'options' => array('none' => __('No icon', 'receivify-payments'), 'default' => __('Coin logos', 'receivify-payments'), 'custom' => __('My own image', 'receivify-payments')),
            'hints' => array('none' => __('Just the name. Default.', 'receivify-payments'), 'default' => __('Small logos of the first coins you accept.', 'receivify-payments'), 'custom' => __('An image from a web address.', 'receivify-payments')),
            'icons' => array('none' => 'minus', 'default' => 'money-alt', 'custom' => 'format-image')));
        $add('icon_url', array('title' => __('Image address', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => 'https://', 'show_if' => array('icon_mode' => 'custom'),
            'description' => __('An https image about 24 pixels high, e.g. one from your Media Library.', 'receivify-payments')));
        $add('button_label', array('title' => __('Order button text', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('Place order', 'receivify-payments'),
            'description' => __('Text on the order button when crypto is chosen, e.g. "Continue to payment". Empty keeps "Place order".', 'receivify-payments')));

        $add('section_colours', array('type' => 'title', 'title' => __('Colours', 'receivify-payments'),
            'description' => __('By default everything uses your theme\'s font and colours. Set a colour only to change it.', 'receivify-payments')));
        $add('theme', array('title' => __('Light or dark', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'light',
            'options' => array('light' => __('Match my theme', 'receivify-payments'), 'dark' => __('Dark', 'receivify-payments'), 'auto' => __('Follow the device', 'receivify-payments')),
            'hints' => array('light' => __('Uses your theme\'s colours. Best for most shops. Default.', 'receivify-payments'), 'dark' => __('Dark boxes with light text, for dark themes.', 'receivify-payments'), 'auto' => __('Dark when the customer\'s phone or computer is set to dark mode.', 'receivify-payments')),
            'icons' => array('light' => 'admin-appearance', 'dark' => 'visibility', 'auto' => 'smartphone')));
        $add('accent_color', array('title' => __('Main colour', 'receivify-payments'), 'type' => 'color', 'default' => '', 'css' => 'width:7em;', 'placeholder' => '#2271b1',
            'description' => __('Buttons and the chosen coin, e.g. your brand colour #2271b1. Button text turns black or white by itself so it stays readable. Empty = theme default.', 'receivify-payments')));
        $add('text_color', array('title' => __('Text colour', 'receivify-payments'), 'type' => 'color', 'default' => '', 'css' => 'width:7em;', 'placeholder' => '#1d2327',
            'description' => __('Empty = your theme\'s text colour.', 'receivify-payments')));
        $add('bg_color', array('title' => __('Background colour', 'receivify-payments'), 'type' => 'color', 'default' => '', 'css' => 'width:7em;', 'placeholder' => '#ffffff',
            'description' => __('Behind the coin list and payment page. Empty = no background of its own.', 'receivify-payments')));

        $add('section_picker', array('type' => 'title', 'title' => __('Coin list', 'receivify-payments'),
            'description' => __('How the coins look when customers choose one.', 'receivify-payments')));
        $add('picker_layout', array('title' => __('Layout', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'grid',
            'options' => array('grid' => __('Cards', 'receivify-payments'), 'list' => __('List', 'receivify-payments'), 'compact' => __('Dropdown', 'receivify-payments')),
            'hints' => array('grid' => __('A grid of coin cards. Default.', 'receivify-payments'), 'list' => __('One coin per row.', 'receivify-payments'), 'compact' => __('A single dropdown, saves space.', 'receivify-payments')),
            'icons' => array('grid' => 'grid-view', 'list' => 'list-view', 'compact' => 'arrow-down-alt2')));
        $add('show_logos', array('title' => __('Coin logos', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show logos next to coins.', 'receivify-payments'), 'description' => __('Default: on.', 'receivify-payments')));
        $add('show_badges', array('title' => __('Network marks', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show a small network mark on tokens, e.g. the Tron mark on USDT, so customers pick the right network.', 'receivify-payments'), 'description' => __('Default: on.', 'receivify-payments')));
        $add('show_names', array('title' => __('Full coin names', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show the full name under the symbol, e.g. "Tether" under USDT.', 'receivify-payments'), 'description' => __('Default: off.', 'receivify-payments')));
        $add('checkout_group', array('title' => __('Coin groups', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Sort coins into groups such as Popular and Stablecoins.', 'receivify-payments'),
            'description' => __('Default: off. A search box appears by itself when more than 8 coins are shown.', 'receivify-payments')));

        $add('section_page', array('type' => 'title', 'title' => __('Payment page', 'receivify-payments'),
            'description' => __('What the payment page on your store shows (only when customers pay on your store, see the Checkout tab).', 'receivify-payments')));
        $add('show_qr', array('title' => __('QR code', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show a QR code customers can scan with their wallet app.', 'receivify-payments')));
        $add('show_copy', array('title' => __('Copy buttons', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show "Copy" buttons next to the amount and address.', 'receivify-payments')));
        $add('show_timer', array('title' => __('Time limit', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show how long the customer has left to pay.', 'receivify-payments')));
        $add('expiry_display', array('title' => __('Show the time limit as', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'countdown', 'show_if' => array('show_timer' => 'yes'),
            'options' => array('countdown' => __('Countdown', 'receivify-payments'), 'clock' => __('Clock time', 'receivify-payments'), 'both' => __('Both', 'receivify-payments')),
            'hints' => array('countdown' => __('e.g. 14:59 left. Default.', 'receivify-payments'), 'clock' => __('e.g. "Expires at 14:32".', 'receivify-payments'), 'both' => __('The countdown and the clock time.', 'receivify-payments')),
            'icons' => array('countdown' => 'backup', 'clock' => 'clock', 'both' => 'calendar-alt')));
        $add('show_status', array('title' => __('Live status', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show "Waiting for payment", "Confirming…" and "Paid" as it happens.', 'receivify-payments')));
        $add('show_wallet_link', array('title' => __('"Open in wallet" link', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show a link that opens the customer\'s wallet app with the payment filled in.', 'receivify-payments')));
        $add('show_explorer_link', array('title' => __('Block explorer link', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Show a link to view the payment address on a public block explorer.', 'receivify-payments'), 'description' => __('Default: off.', 'receivify-payments')));

        $add('section_texts', array('type' => 'title', 'title' => __('Text', 'receivify-payments'),
            'description' => __('Your own wording. Leave a box empty to use the standard text, translated into the customer\'s language.', 'receivify-payments')));
        $add('heading_text', array('title' => __('Payment page heading', 'receivify-payments'), 'type' => 'text', 'default' => '', 'placeholder' => __('Pay with {coin}', 'receivify-payments'),
            'description' => __('e.g. "Pay {amount} {symbol} for order {order}". You can use {coin}, {symbol}, {amount} and {order}.', 'receivify-payments')));
        $add('instructions_text', array('title' => __('Payment instructions', 'receivify-payments'), 'type' => 'textarea', 'default' => '', 'placeholder' => __('Send exactly this amount. Network fees are on top.', 'receivify-payments'),
            'description' => __('Shown under the amount. Same {placeholders} as the heading. Simple HTML such as <strong> is allowed.', 'receivify-payments')));
        $add('thankyou_message', array('title' => __('Thank-you page message', 'receivify-payments'), 'type' => 'textarea', 'default' => '',
            'description' => __('Extra text on the "Order received" page for crypto orders, e.g. "Thanks! Your order {order} ships today." Empty = nothing extra.', 'receivify-payments')));

        $more = true;
        $add('border_radius', array('title' => __('Corner roundness', 'receivify-payments'), 'type' => 'number', 'default' => '', 'css' => 'width:6em;', 'suffix' => __('pixels', 'receivify-payments'),
            'custom_attributes' => array('min' => 0, 'max' => 32, 'step' => 1), 'description' => __('0 = square corners, 32 = very round. Empty = 10 pixels.', 'receivify-payments')));
        $add('font_scale', array('title' => __('Text size', 'receivify-payments'), 'type' => 'select', 'default' => '100',
            'options' => array('90' => __('Smaller (90%)', 'receivify-payments'), '100' => __('Same as my theme (100%)', 'receivify-payments'), '110' => __('Larger (110%)', 'receivify-payments'), '125' => __('Largest (125%)', 'receivify-payments')),
            'description' => __('Default: same as your theme.', 'receivify-payments')));
        $more = false;

        /* ======================================================== Order handling */
        $tab = 'orders';
        $add('section_status', array('type' => 'title', 'title' => __('Order status', 'receivify-payments'),
            'description' => __('What happens to the WooCommerce order at each step. An order that is already paid is never moved back.', 'receivify-payments')));
        $events = array(
            'paid' => array(__('When the payment is complete', 'receivify-payments'), __('Default: WooCommerce decides (Processing, or Completed for downloads and virtual products).', 'receivify-payments'), false),
            'confirming' => array(__('When a payment is on its way', 'receivify-payments'), __('The customer has paid but the network is still confirming it. Default: On hold.', 'receivify-payments'), false),
            'expired' => array(__('When the time to pay runs out', 'receivify-payments'), __('Nobody paid in time. Default: Cancelled (stock goes back).', 'receivify-payments'), false),
            'partial' => array(__('When the customer paid too little', 'receivify-payments'), __('Default: On hold, so you can contact the customer.', 'receivify-payments'), true),
            'cancelled' => array(__('When the payment is cancelled', 'receivify-payments'), __('Default: Cancelled.', 'receivify-payments'), true),
            'failed' => array(__('When the payment fails', 'receivify-payments'), __('Rare: Receivify could not complete the payout. Default: Failed.', 'receivify-payments'), true),
        );
        foreach ($events as $event => $info) {
            if ($info[2] && !$more) {
                $more = true;
            }
            $add('status_' . $event, array('title' => $info[0], 'type' => 'select', 'default' => self::STATUS_DEFAULTS[$event],
                'options' => self::status_choices($event), 'description' => $info[1]));
        }
        $more = false;
        $add('section_rules', array('type' => 'title', 'title' => __('When to offer crypto', 'receivify-payments'),
            'description' => __('Hide crypto payments for some orders. Leave a box empty to always offer it.', 'receivify-payments')));
        $add('min_total', array('title' => __('Smallest order total', 'receivify-payments'), 'type' => 'price', 'default' => '', 'placeholder' => __('No minimum', 'receivify-payments'),
            'description' => __('Hide crypto for orders below this amount, in your store currency, e.g. 5.', 'receivify-payments')));
        $add('max_total', array('title' => __('Largest order total', 'receivify-payments'), 'type' => 'price', 'default' => '', 'placeholder' => __('No maximum', 'receivify-payments'),
            'description' => __('Hide crypto for orders above this amount, e.g. 5000.', 'receivify-payments')));
        $add('restrict_countries', array('title' => __('Only for these countries', 'receivify-payments'), 'type' => 'multiselect', 'default' => array(), 'css' => 'width:400px;max-width:100%;',
            'class' => 'wc-enhanced-select', 'options' => $countries, 'description' => __('Uses the billing country. Empty = every country.', 'receivify-payments')));
        $add('section_messages', array('type' => 'title', 'title' => __('Emails and notes', 'receivify-payments'),
            'description' => __('Keep you and your customer informed.', 'receivify-payments')));
        $add('send_instructions_email', array('title' => __('Payment details email', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Email the customer how to pay (coin, amount, address and a payment link) as soon as the order is placed.', 'receivify-payments'),
            'description' => __('Default: off. Change its subject under WooCommerce → Settings → Emails → "Receivify payment instructions".', 'receivify-payments')));
        $add('event_notes', array('title' => __('Order notes', 'receivify-payments'), 'type' => 'checkbox', 'default' => $yes, 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Add a note to the order for every payment update.', 'receivify-payments'),
            'description' => __('Default: on. Off = a note only when the order status changes.', 'receivify-payments')));
        $more = true;
        // 1.7.0: per-invoice payment rules. Empty = your Receivify account's own setting.
        $add('underpay_tolerance_pct', array('title' => __('Accept a small underpayment', 'receivify-payments'), 'type' => 'number', 'default' => '', 'css' => 'width:6em;', 'suffix' => '%',
            'custom_attributes' => array('min' => '0', 'max' => '5', 'step' => '0.01'),
            'description' => __('Up to this percentage short still counts as paid (0 to 5, e.g. 0.5 covers a wallet that rounds down). Empty: your Receivify account setting.', 'receivify-payments')));
        $add('expires_in_minutes', array('title' => __('Time to pay', 'receivify-payments'), 'type' => 'number', 'default' => '', 'css' => 'width:6em;', 'suffix' => __('minutes', 'receivify-payments'),
            'custom_attributes' => array('min' => '15', 'max' => '1440', 'step' => '1'),
            'description' => __('How long the customer has to send the payment (15 to 1440 minutes). Empty: your Receivify account setting.', 'receivify-payments')));
        $add('stock_reduction', array('title' => __('Take items out of stock', 'receivify-payments'), 'type' => 'receivify_choice', 'default' => 'order',
            'options' => array('order' => __('When the order is placed', 'receivify-payments'), 'paid' => __('When the payment arrives', 'receivify-payments')),
            'hints' => array('order' => __('Items are reserved straight away. Default.', 'receivify-payments'), 'paid' => __('Items stay available until the customer has paid.', 'receivify-payments')),
            'icons' => array('order' => 'cart', 'paid' => 'money-alt')));
        $add('restrict_currencies', array('title' => __('Only for these currencies', 'receivify-payments'), 'type' => 'multiselect', 'default' => array(), 'css' => 'width:400px;max-width:100%;',
            'class' => 'wc-enhanced-select', 'options' => $currencies, 'description' => __('For shops with a currency switcher. Empty = every currency.', 'receivify-payments')));
        $add('restrict_shipping', array('title' => __('Only for these shipping methods', 'receivify-payments'), 'type' => 'multiselect', 'default' => array(), 'css' => 'width:400px;max-width:100%;',
            'class' => 'wc-enhanced-select', 'options' => $shipping, 'description' => __('e.g. hide crypto for "Cash on pickup". Empty = any shipping method.', 'receivify-payments')));
        $more = false;

        /* ============================================================== Advanced */
        $tab = 'advanced';
        $add('section_developer', array('type' => 'title', 'title' => __('Testing and problems', 'receivify-payments'),
            'description' => __('Switch these on only while you test or when Receivify support asks you to.', 'receivify-payments')));
        $add('sandbox', array('title' => __('Test coins', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Offer free test-network coins (Sepolia, Base Sepolia, Polygon Amoy) to logged-in shop managers only.', 'receivify-payments'),
            'description' => __('Default: off. Customers never see them. Only works for Receivify test accounts; tick the coins under Coins → group "Testnet".', 'receivify-payments')));
        $add('debug', array('title' => __('Debug log', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Write every Receivify request and update to WooCommerce → Status → Logs (source "receivify").', 'receivify-payments'),
            'description' => __('Default: off. Keys and secrets are never written. Turn it off when you are done.', 'receivify-payments')));
        $add('section_health', array('type' => 'title', 'title' => __('Payment updates', 'receivify-payments'),
            'description' => __('Receivify tells this store about payments through a webhook. This shows the last one that arrived.', 'receivify-payments')));
        $add('webhook_health', array('title' => __('Last update received', 'receivify-payments'), 'type' => 'receivify_health'));
        $add('section_backup', array('type' => 'title', 'title' => __('Back up or copy settings', 'receivify-payments'),
            'description' => __('Save these settings to a file, or copy them to another shop. The API key and secrets are never included.', 'receivify-payments')));
        $add('tools_transfer', array('title' => __('Export and import', 'receivify-payments'), 'type' => 'receivify_tools', 'mode' => 'transfer'));
        // 1.6.0: the merchant's own JavaScript on the payment page. Only users who
        // may post unfiltered HTML (WordPress capability `unfiltered_html`: admins
        // on a single site, super admins on multisite) can change it; for everyone
        // else the box is read-only and saving keeps the stored code unchanged
        // (WC_Gateway_Receivify::validate_textarea_field).
        $add('section_developer_js', array('type' => 'title', 'title' => __('For developers', 'receivify-payments'),
            'description' => __('The payment page sends browser events (receivify:detected, receivify:confirming, receivify:paid, receivify:underpaid, receivify:expired, receivify:cancelled, receivify:wallet_sent, receivify:status) on document. Listen to them from your own theme or analytics code, e.g. document.addEventListener(\'receivify:paid\', e => { /* e.detail */ }). See the plugin README.', 'receivify-payments')));
        $more = true;
        $add('delete_data', array('title' => __('When you delete the plugin', 'receivify-payments'), 'type' => 'checkbox', 'default' => 'no', 'class' => 'receivify-toggle', 'custom_attributes' => $toggle,
            'label' => __('Also delete these Receivify settings.', 'receivify-payments'),
            'description' => __('Default: off. Orders and their payment details are always kept.', 'receivify-payments')));
        $more = false;

        return $f;
    }

    /** The fields of one tab, split into the main area and the "More options" area. */
    public static function tab_fields($fields, $tab) {
        $main = array();
        $more = array();
        foreach ($fields as $key => $field) {
            if ((isset($field['tab']) ? $field['tab'] : 'advanced') !== $tab) continue;
            if (!empty($field['more'])) $more[$key] = $field;
            else $main[$key] = $field;
        }
        return array($main, $more);
    }

    /* ------------------------------------------------------ export / import */

    /** The non-secret settings, as an export document. */
    public static function export() {
        $settings = get_option(self::OPTION, array());
        $settings = is_array($settings) ? $settings : array();
        $out = array();
        foreach (self::defaults() as $key => $default) {
            if (in_array($key, self::SECRET_KEYS, true)) continue;
            $out[$key] = array_key_exists($key, $settings) ? $settings[$key] : $default;
        }
        return array(
            'plugin' => 'receivify-payments',
            'version' => RECEIVIFY_PAYMENTS_VERSION,
            'exported_at' => gmdate('c'),
            'settings' => $out,
        );
    }
}
