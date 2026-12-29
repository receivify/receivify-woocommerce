<?php
/**
 * The Receivify payment gateway.
 *
 * The order total is sent to Receivify in the store currency (fiat); Receivify
 * locks the crypto rate and calls back a SIGNED webhook when the payment
 * settles. We verify the signature before touching the order.
 *
 * Two checkout displays:
 *   - Redirect (default): the customer pays on Receivify's hosted page and is
 *     sent back to the order-received page (`return_url`) when paid.
 *   - On my store: the customer stays on the store's order-pay page, which
 *     shows the address, QR, amount, countdown and live status, polling the
 *     public, read-only invoice status endpoint. Overridable as WooCommerce
 *     templates — see templates/receivify/.
 *
 * Orders are only read and written through the WC_Order CRUD API (get_meta /
 * update_meta_data / save), so High-Performance Order Storage works.
 *
 * Loaded on plugins_loaded once WC_Payment_Gateway exists (receivify-payments.php).
 */

if (!defined('ABSPATH')) exit;

class WC_Gateway_Receivify extends WC_Payment_Gateway {
    /** Invoice states that can still be paid (or are already being paid). */
    const OPEN_STATES = array('pending', 'confirming', 'partial');

    /** Invoice states that mean the money arrived. */
    const PAID_STATES = array('paid', 'swept');

    /** Invoices read during this request, by id (the order-pay page reads one twice). */
    private static $invoice_cache = array();

    /* ------------------------------------------------ order-pay page (1.6.0) */

    /**
     * Hooks that must exist before WooCommerce builds its gateways (the
     * order-pay shortcode checks needs_payment() without loading them).
     * Called from receivify-payments.php on plugins_loaded.
     */
    public static function register_static_hooks() {
        add_filter('woocommerce_valid_order_statuses_for_payment', array(__CLASS__, 'payable_statuses'), 10, 2);
        add_action('template_redirect', array(__CLASS__, 'order_pay_redirect'));
    }

    /** The configured gateway instance, or null. */
    private static function instance() {
        if (!function_exists('WC') || !WC()->payment_gateways()) return null;
        $all = WC()->payment_gateways()->payment_gateways();
        return isset($all['receivify']) && $all['receivify'] instanceof self ? $all['receivify'] : null;
    }

    /**
     * RELOADING THE PAYMENT PAGE. The plugin moves an order to On hold on
     * `invoice.confirming` (so the hold-stock cron does not cancel it while the
     * chain confirms), and WooCommerce's order-pay endpoint renders only orders
     * whose status is in this list (pending, failed): a reload used to show
     * "This order's status is 'On hold' — it cannot be paid for."
     *
     * For OUR orders with a Receivify invoice only:
     *   on-hold    is payable, so the page keeps showing the live status
     *              (receipt_page() shows the open invoice; it never mints a
     *              second one while money is on its way, see ensure_invoice()).
     *   cancelled  is payable only when WE cancelled it because the CURRENT
     *              invoice expired (meta _receivify_expired_unpaid), so a reload
     *              shows "time ran out, start a new payment" instead of an error.
     * Every other order, gateway and status is untouched.
     */
    public static function payable_statuses($statuses, $order = null) {
        if (!($order instanceof WC_Order) || $order->get_payment_method() !== 'receivify') return $statuses;
        $invoice = (string) $order->get_meta('_receivify_invoice_id');
        if ($invoice === '') return $statuses;
        $statuses = (array) $statuses;
        if (!in_array('on-hold', $statuses, true)) $statuses[] = 'on-hold';
        if ((string) $order->get_meta('_receivify_expired_unpaid') === $invoice && !in_array('cancelled', $statuses, true)) $statuses[] = 'cancelled';
        return $statuses;
    }

    /**
     * The order-pay URL of an order that is already paid goes to the
     * "Order received" page (or the merchant's chosen page), the WooCommerce
     * way, instead of an error. "Paid" = WooCommerce says so, or the invoice
     * does (the webhook can lag a page load by a few seconds).
     */
    public static function order_pay_redirect() {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) return;
        $order_id = absint(get_query_var('order-pay'));
        $order = $order_id ? wc_get_order($order_id) : null;
        if (!$order || $order->get_payment_method() !== 'receivify') return;
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential, compared in constant time.
        if (!hash_equals($order->get_order_key(), (string) $key)) return;
        $gateway = self::instance();
        if (!$gateway) return;
        $paid = $order->is_paid() || $order->has_status(array('completed'));
        if (!$paid && (string) $order->get_meta('_receivify_invoice_id') !== '') {
            $inv = $gateway->current_invoice($order);
            $paid = $inv && isset($inv['status']) && in_array($inv['status'], self::PAID_STATES, true);
            // Paid before the webhook landed: keep what the API says (and the txids) now.
            if ($paid) Receivify_Order_Payment::record($order, $inv);
            if ($paid) Receivify_Order_Payment::maybe_refresh($order);
        }
        if (!$paid) return;
        // A custom "page they come back to" on another host falls back to the thank-you page.
        wp_safe_redirect(wp_validate_redirect($gateway->paid_url($order), $gateway->get_return_url($order)), 302, 'Receivify');
        exit;
    }

    /** The order's current invoice (GET /api/v1/invoices/{id}), cached per request; null when none or unreadable. */
    public function current_invoice($order) {
        $id = (string) $order->get_meta('_receivify_invoice_id');
        if ($id === '') return null;
        if (!array_key_exists($id, self::$invoice_cache)) {
            $state = $this->api('GET', '/api/v1/invoices/' . rawurlencode($id));
            self::$invoice_cache[$id] = (!is_wp_error($state) && isset($state['status'])) ? $state : null;
        }
        return self::$invoice_cache[$id];
    }

    /** Address explorer per network (printf pattern). Monero has none on purpose. */
    const EXPLORERS = array(
        'bitcoin' => 'https://mempool.space/address/%s',
        'litecoin' => 'https://litecoinspace.org/address/%s',
        'dogecoin' => 'https://blockchair.com/dogecoin/address/%s',
        'bitcoincash' => 'https://blockchair.com/bitcoin-cash/address/%s',
        'zcash' => 'https://blockchair.com/zcash/address/%s',
        'ethereum' => 'https://etherscan.io/address/%s',
        'base' => 'https://basescan.org/address/%s',
        'arbitrum' => 'https://arbiscan.io/address/%s',
        'optimism' => 'https://optimistic.etherscan.io/address/%s',
        'polygon' => 'https://polygonscan.com/address/%s',
        'bsc' => 'https://bscscan.com/address/%s',
        'avalanche' => 'https://snowtrace.io/address/%s',
        'linea' => 'https://lineascan.build/address/%s',
        'berachain' => 'https://berascan.com/address/%s',
        'solana' => 'https://solscan.io/account/%s',
        'tron' => 'https://tronscan.org/#/address/%s',
        'sepolia' => 'https://sepolia.etherscan.io/address/%s',
        'base-sepolia' => 'https://sepolia.basescan.org/address/%s',
        'polygon-amoy' => 'https://amoy.polygonscan.com/address/%s',
    );

    /** A UTXO coin's own network, for the explorer link. */
    const UTXO_NETWORK = array('btc' => 'bitcoin', 'ltc' => 'litecoin', 'doge' => 'dogecoin', 'bch' => 'bitcoincash', 'zec' => 'zcash', 'xmr' => 'monero');

    /** Settings that shape how the plugin looks (passed to templates, CSS and the block checkout). */
    const APPEARANCE_KEYS = array('picker_layout', 'show_logos', 'show_badges', 'show_names', 'theme', 'accent_color', 'text_color',
        'bg_color', 'border_radius', 'font_scale', 'checkout_group');

    public function __construct() {
        $this->id = 'receivify';
        $this->method_title = __('Receivify (Crypto)', 'receivify-payments');
        $this->method_description = __('Accept Bitcoin, USDT, USDC and other crypto via Receivify. Non-custodial.', 'receivify-payments');
        // The coin picker renders inside the payment box (payment_fields()).
        $this->has_fields = true;
        $this->supports = array('products');
        // 1.7.0: WooCommerce Subscriptions. Renewals are invoiced and emailed, never charged (see the class).
        if (class_exists('Receivify_Subscriptions') && Receivify_Subscriptions::active()) {
            $this->supports = array_merge($this->supports, Receivify_Subscriptions::SUPPORTS);
        }

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title', __('Pay with crypto', 'receivify-payments'));
        $this->description = $this->get_option('description', '');
        $label = trim((string) $this->get_option('button_label', ''));
        if ($label !== '') $this->order_button_text = $label;

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        // Webhook endpoint: /?wc-api=receivify_webhook
        add_action('woocommerce_api_receivify_webhook', array($this, 'handle_webhook'));
        // Coin choice / retry: /?wc-api=receivify_select&order_id=…&key=…&coin=…&_wpnonce=…
        add_action('woocommerce_api_receivify_select', array($this, 'handle_select'));
        // The order-pay ("receipt") page: coin picker and the on-site checkout.
        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_message'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('woocommerce_scheduled_subscription_payment_' . $this->id, array($this, 'scheduled_subscription_payment'), 10, 2);
    }

    /**
     * WooCommerce Subscriptions asks for a renewal payment (1.7.0). Crypto
     * cannot be pulled from a wallet, so: create the Receivify invoice for the
     * renewal order, email the customer the pay link, and leave the order
     * Pending payment. The signed webhook marks it paid, as for any order, and
     * Subscriptions reactivates the subscription then.
     *
     * @param float    $amount        the renewal total (the order's own total is what is invoiced)
     * @param WC_Order $renewal_order
     */
    public function scheduled_subscription_payment($amount, $renewal_order) {
        if (!$renewal_order instanceof WC_Order || $renewal_order->is_paid()) return;
        $ticker = $this->fixed_ticker();
        if ($ticker === '') {
            $previous = Receivify_Subscriptions::previous_ticker($renewal_order);
            if ($previous !== '' && isset($this->offered_coins()[$previous])) $ticker = $previous;
        }
        $pay_url = $renewal_order->get_checkout_payment_url();
        if ($ticker !== '' && (string) $this->get_option('api_key', '') !== '') {
            $invoice = $this->ensure_invoice($renewal_order, $ticker);
            if (is_wp_error($invoice)) {
                /* translators: %s: error message */
                $this->note($renewal_order, sprintf(__('Receivify: could not create the renewal invoice (%s). The customer can still pay from the link in the email.', 'receivify-payments'), $invoice->get_error_message()));
            } elseif ($this->display_mode() === 'redirect' && !empty($invoice['checkout_url'])) {
                $pay_url = (string) $invoice['checkout_url'];
            }
        }
        $renewal_order->update_meta_data('_receivify_renewal_pay_url', esc_url_raw($pay_url, array('https', 'http')));
        $renewal_order->save();
        $sent = Receivify_Subscriptions::send_renewal_email($renewal_order);
        $this->note($renewal_order, $sent
            ? __('Receivify: renewal due. Crypto cannot be charged automatically, so the customer was emailed a link to pay this renewal. The order is marked paid when the payment confirms.', 'receivify-payments')
            : __('Receivify: renewal due. Crypto cannot be charged automatically, and no renewal email could be sent (check WooCommerce → Settings → Emails). Send the customer the order\'s payment link.', 'receivify-payments'));
    }

    public function init_form_fields() {
        // The long option lists (countries, currencies…) are only built where they are shown.
        $this->form_fields = Receivify_Settings::fields(is_admin());
    }

    /**
     * After saving: keep return_mode in step with the merged "Back to your
     * store after" field, forget the cached coin list (the sandbox setting may
     * have changed), re-read the payout addresses, and report anything that
     * needs fixing in plain words (check_settings()).
     */
    public function process_admin_options() {
        $saved = parent::process_admin_options();
        $settings = get_option($this->get_option_key(), array());
        if (is_array($settings)) {
            Receivify_Settings::sync_return_mode($settings);
            update_option($this->get_option_key(), $settings);
        }
        Receivify_Coins::reset();
        $this->init_settings();
        Receivify_Payouts::state(true);
        $this->check_settings();
        return $saved;
    }

    /** The appearance settings as one array (defaults filled in). */
    public function appearance() {
        $out = array();
        foreach (self::APPEARANCE_KEYS as $key) $out[$key] = $this->get_option($key);
        return $out;
    }

    private function yes($key) {
        return $this->get_option($key) === 'yes';
    }

    /* ------------------------------------------------------------- checkout */

    private function api_url() {
        return Receivify_Api::safe_base_url((string) $this->get_option('api_url', Receivify_Api::DEFAULT_URL));
    }

    private function display_mode() {
        return $this->get_option('display_mode', 'redirect') === 'onsite' ? 'onsite' : 'redirect';
    }

    /** The fixed coin, or '' when the customer chooses. */
    private function fixed_ticker() {
        if ($this->get_option('coin_mode', 'choose') !== 'fixed') return '';
        $t = (string) $this->get_option('asset', 'btc');
        return ($t !== '' && Receivify_Coins::resolve($t)) ? $t : '';
    }

    /**
     * ticker => label: the coins this customer may pick right now — ticked,
     * settleable ("live") and with an active payout address (payout_ready).
     */
    private function offered_coins() {
        $ready = Receivify_Payouts::ready_symbols();
        $fixed = $this->fixed_ticker();
        if ($fixed !== '') return Receivify_Payouts::ticker_ready($fixed, $ready) ? array($fixed => Receivify_Coins::label($fixed)) : array();
        $out = Receivify_Coins::offered($this->api_url(), $this->get_option('assets_enabled', Receivify_Coins::DEFAULTS));
        foreach (array_keys($out) as $ticker) {
            if (!Receivify_Payouts::ticker_ready($ticker, $ready)) unset($out[$ticker]);
        }
        return $out;
    }

    /**
     * The coins SHOWN in the picker: the payable list minus the coins Receivify reports as hidden by Fee Guard
     * right now. If that would leave none, keep the list (the server's never-empty rule covers the whole account,
     * not just the coins ticked in this shop). Only the picker uses this: validation, payment and the order-pay
     * page keep using offered_coins(), so a coin that hides mid-checkout can still be paid.
     */
    private function shown_coins() {
        $out = $this->offered_coins();
        if ($this->fixed_ticker() !== '') return $out;
        $hidden = Receivify_Payouts::hidden_pairs();
        if ($hidden) {
            $kept = array();
            foreach ($out as $ticker => $label) {
                if (!in_array(strtolower((string) $ticker), $hidden, true) || Receivify_Coins::is_testnet($ticker)) $kept[$ticker] = $label;
            }
            if ($kept) $out = $kept;
        }
        return $out;
    }

    /** The ticked coins (or the fixed one), before any live / payout filter. */
    public function configured_tickers() {
        $fixed = $this->fixed_ticker();
        if ($fixed !== '') return array($fixed);
        $list = Receivify_Coins::sanitize_list($this->get_option('assets_enabled', Receivify_Coins::DEFAULTS));
        return $list ? $list : Receivify_Coins::sanitize_list(Receivify_Coins::DEFAULTS);
    }

    /**
     * Does at least one configured coin have an active payout address?
     *
     * @param bool $fetch false = use the stored state only (no request)
     */
    public function has_payout_ready_coin($fetch = true) {
        $ready = Receivify_Payouts::ready_symbols($fetch);
        foreach ($this->configured_tickers() as $ticker) {
            if (Receivify_Payouts::ticker_ready($ticker, $ready)) return true;
        }
        return false;
    }

    /** A customer-facing message for a failed invoice create. */
    private static function error_message($err) {
        if ($err->get_error_code() === 'payout_address_missing') {
            Receivify_Payouts::invalidate();   // the cached readiness was wrong: re-read it
            return __('This coin isn\'t available right now, please choose another.', 'receivify-payments');
        }
        /* translators: %s: error message */
        return sprintf(__('Payment error: %s', 'receivify-payments'), $err->get_error_message());
    }

    /** Picker cards (label, symbol, network, logo URLs, group, search words) for the offered coins. */
    private function coin_cards() {
        $cards = array();
        foreach (array_keys($this->shown_coins()) as $ticker) $cards[] = Receivify_Coins::card($ticker);
        return $cards;
    }

    /** For the block checkout: the picker cards, or [] when one coin is fixed (no picker). */
    public function checkout_coin_cards() {
        return $this->fixed_ticker() !== '' ? array() : $this->coin_cards();
    }

    /** The coin posted by the checkout picker (classic form or block checkout), or ''. */
    private static function posted_coin() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before payment.
        if (!isset($_POST['receivify_coin'])) return '';
        // A Receivify ticker: lowercase letters, digits, underscore. Anything else is not one.
        $t = strtolower(sanitize_text_field(wp_unslash($_POST['receivify_coin']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before payment.
        return preg_match('/^[a-z0-9_]{1,40}$/', $t) ? $t : '';
    }

    /**
     * Template variables for coin-options.php: layout, groups, search.
     *
     * @param array  $cards
     * @param string $name     radio input name
     * @param string $selected ticker checked initially ('' = none)
     * @param string $legend
     */
    private function picker_args($cards, $name, $selected, $legend) {
        $look = $this->appearance();
        return array(
            'cards' => $cards,
            'name' => $name,
            'selected' => $selected,
            'legend' => $legend,
            'layout' => in_array($look['picker_layout'], array('grid', 'list', 'compact'), true) ? $look['picker_layout'] : 'grid',
            'groups' => $look['checkout_group'] === 'yes' ? Receivify_Coins::grouped($cards) : array(),
            'search' => count($cards) > 8 && $look['picker_layout'] !== 'compact',
            'classes' => Receivify_Appearance::picker_classes($look),
        );
    }

    /** Open the .receivify-scope wrapper that carries the theme and the CSS variables. */
    private function scope_open() {
        return '<div class="' . esc_attr(Receivify_Appearance::scope_classes($this->appearance())) . '">';
    }

    /* --------------------------------------------- checkout coin picker */

    /** The payment box: description, then the coin picker (customer's choice only). */
    public function payment_fields() {
        $desc = $this->get_description();
        if ($desc) echo wpautop(wptexturize(wp_kses_post($desc))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses'd above.
        if ($this->fixed_ticker() !== '') return;
        $cards = $this->coin_cards();
        if (!$cards) return;
        echo $this->scope_open(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in scope_open().
        wc_get_template('receivify/coin-options.php',
            $this->picker_args($cards, 'receivify_coin', $cards[0]['id'], __('Pay with', 'receivify-payments')),
            '', $this->template_path());
        echo '</div>';
    }

    /** Server-side check of the picked coin: it must be one the store owner enabled (and live). */
    public function validate_fields() {
        if ($this->fixed_ticker() !== '') return true;
        $ticker = self::posted_coin();
        if ($ticker === '') return true;   // no picker on this checkout: the order-pay page asks instead
        if (!isset($this->offered_coins()[$ticker])) {
            wc_add_notice(__('Please choose one of the listed coins to pay with.', 'receivify-payments'), 'error');
            return false;
        }
        return true;
    }

    /** The gateway icon: none (default), the first accepted coins' logos, or a custom image. */
    public function get_icon() {
        $mode = $this->get_option('icon_mode', 'none');
        $html = '';
        if ($mode === 'custom') {
            $url = (string) $this->get_option('icon_url', '');
            if ($url !== '') $html = '<img class="receivify-gateway-icon" src="' . esc_url($url) . '" alt="' . esc_attr($this->get_title()) . '" style="max-height:24px;width:auto;">';
        } elseif ($mode === 'default') {
            foreach ($this->icon_urls() as $src) {
                $html .= '<img class="receivify-gateway-icon" src="' . esc_url($src) . '" alt="" width="24" height="24" style="width:24px;height:24px;margin-left:2px;border-radius:50%;">';
            }
        }
        return apply_filters('woocommerce_gateway_icon', $html, $this->id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WooCommerce filter.
    }

    /** Up to four distinct logos of the accepted coins (no network call), for the icon. */
    public function icon_urls() {
        if ($this->get_option('icon_mode', 'none') === 'custom') {
            $url = (string) $this->get_option('icon_url', '');
            return $url !== '' ? array($url) : array();
        }
        if ($this->get_option('icon_mode', 'none') !== 'default') return array();
        $fixed = $this->fixed_ticker();
        $tickers = $fixed !== '' ? array($fixed) : Receivify_Coins::sanitize_list($this->get_option('assets_enabled', Receivify_Coins::DEFAULTS));
        $urls = array();
        foreach ($tickers as $t) {
            $card = Receivify_Coins::card($t);
            if ($card['logo'] && !in_array($card['logo'], $urls, true)) $urls[] = $card['logo'];
            if (count($urls) >= 4) break;
        }
        return $urls;
    }

    /**
     * Hide the gateway when the order is outside the merchant's limits: total
     * (min/max), currency, billing country, shipping method. Checked on the
     * checkout, on the order-pay page and by the Store API (block checkout).
     */
    public function is_available() {
        if (!parent::is_available()) return false;
        if (is_admin() && !wp_doing_ajax()) return true;   // settings and order screens

        $order = null;
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            $order_id = absint(get_query_var('order-pay'));
            $order = $order_id ? wc_get_order($order_id) : null;
        }
        if ($order) {
            $total = (float) $order->get_total();
            $currency = $order->get_currency();
            $country = $order->get_billing_country();
            $methods = array();
            foreach ($order->get_shipping_methods() as $item) $methods[] = $item->get_method_id();
        } elseif (function_exists('WC') && WC()->cart) {
            $total = (float) $this->get_order_total();
            $currency = get_woocommerce_currency();
            $country = WC()->customer ? WC()->customer->get_billing_country() : '';
            $methods = array();
            $chosen = WC()->session ? WC()->session->get('chosen_shipping_methods') : array();
            foreach ((array) $chosen as $rate) $methods[] = strtok((string) $rate, ':');
        } else {
            return true;
        }

        // No accepted coin with an active payout address: nothing can be invoiced.
        if (!$this->has_payout_ready_coin()) return false;

        $min = (string) $this->get_option('min_total', '');
        $max = (string) $this->get_option('max_total', '');
        if ($min !== '' && $total < (float) $min) return false;
        if ($max !== '' && $total > (float) $max) return false;

        $currencies = array_filter((array) $this->get_option('restrict_currencies', array()));
        if ($currencies && !in_array($currency, $currencies, true)) return false;

        $countries = array_filter((array) $this->get_option('restrict_countries', array()));
        // No country yet (the customer has not typed an address): do not hide.
        if ($countries && $country !== '' && !in_array($country, $countries, true)) return false;

        $shipping = array_filter((array) $this->get_option('restrict_shipping', array()));
        if ($shipping && $methods && !array_intersect($methods, $shipping)) return false;

        return (bool) apply_filters('receivify_is_available', true, $this, $order);
    }

    /** Limits for the block checkout's canMakePayment (the Store API re-checks server-side). */
    public function availability_rules() {
        return array(
            'min' => (string) $this->get_option('min_total', ''),
            'max' => (string) $this->get_option('max_total', ''),
            'currencies' => array_values(array_filter((array) $this->get_option('restrict_currencies', array()))),
            'countries' => array_values(array_filter((array) $this->get_option('restrict_countries', array()))),
            'shipping' => array_values(array_filter((array) $this->get_option('restrict_shipping', array()))),
        );
    }

    /* ------------------------------------------------- custom settings fields */

    /**
     * Settings field type `receivify_coins`: a checkbox grid with each coin's
     * logo and network badge, grouped by category (heading + All / None per
     * group), with a search filter and a selected count (assets/js/receivify-admin.js).
     */
    public function generate_receivify_coins_html($key, $data) {
        $field_key = $this->get_field_key($key);
        // get_description_html() reads desc_tip; custom field types don't get WooCommerce's defaults.
        $data = wp_parse_args($data, array('title' => '', 'description' => '', 'desc_tip' => false));
        $value = Receivify_Coins::sanitize_list($this->get_option($key, Receivify_Coins::DEFAULTS));
        $cards = array();
        foreach (array_keys(Receivify_Coins::catalogue()) as $ticker) $cards[] = Receivify_Coins::card($ticker);
        $ready = Receivify_Payouts::ready_symbols();
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <div class="receivify-admin-coins" data-receivify-admin-coins>
                    <div class="receivify-admin-coins__bar">
                        <input type="search" class="receivify-admin-coins__search" data-receivify-admin-search placeholder="<?php esc_attr_e('Search coins or networks…', 'receivify-payments'); ?>" aria-label="<?php esc_attr_e('Search coins', 'receivify-payments'); ?>">
                        <span class="receivify-admin-coins__count" data-receivify-admin-count aria-live="polite"></span>
                    </div>
                    <fieldset>
                        <legend class="screen-reader-text"><?php echo esc_html($data['title']); ?></legend>
                        <?php foreach (Receivify_Coins::grouped($cards) as $group) : ?>
                            <div class="receivify-admin-coins__group" data-receivify-admin-group>
                                <div class="receivify-admin-coins__head">
                                    <h4><?php echo esc_html($group['label']); ?></h4>
                                    <button type="button" class="button-link" data-receivify-admin-all><?php esc_html_e('Select all', 'receivify-payments'); ?></button>
                                    <span aria-hidden="true">/</span>
                                    <button type="button" class="button-link" data-receivify-admin-none><?php esc_html_e('None', 'receivify-payments'); ?></button>
                                </div>
                                <div class="receivify-admin-coins__grid">
                                    <?php foreach ($group['cards'] as $c) : ?>
                                        <label data-receivify-admin-coin data-search="<?php echo esc_attr($c['search']); ?>">
                                            <input type="checkbox" name="<?php echo esc_attr($field_key); ?>[]" value="<?php echo esc_attr($c['id']); ?>" <?php checked(in_array($c['id'], $value, true)); ?>>
                                            <span class="rcv-ic" aria-hidden="true">
                                                <?php if ($c['logo']) : ?><img src="<?php echo esc_url($c['logo']); ?>" alt=""><?php endif; ?>
                                                <?php if ($c['chain_logo']) : ?><img class="rcv-b" src="<?php echo esc_url($c['chain_logo']); ?>" alt=""><?php endif; ?>
                                            </span>
                                            <span><strong><?php echo esc_html($c['symbol']); ?></strong><small><?php echo esc_html($c['network']); ?></small>
                                                <?php if (!Receivify_Payouts::ticker_ready($c['id'], $ready)) : ?>
                                                    <em class="receivify-admin-coins__nopayout"><?php esc_html_e('needs payout address', 'receivify-payments'); ?></em>
                                                <?php endif; ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <p class="receivify-admin-coins__empty" data-receivify-admin-empty hidden><?php esc_html_e('No coin matches.', 'receivify-payments'); ?></p>
                    </fieldset>
                </div>
                <?php echo $this->get_description_html($data); // phpcs:ignore -- built by WooCommerce, already escaped ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Save only real tickers; nothing ticked falls back to the defaults (an empty picker sells nothing). */
    public function validate_receivify_coins_field($key, $value) {
        $list = Receivify_Coins::sanitize_list(is_array($value) ? wp_unslash($value) : array());
        return $list ? $list : Receivify_Coins::DEFAULTS;
    }

    /** `color`: #rrggbb or '' (theme default). */
    public function validate_color_field($key, $value) {
        return Receivify_Appearance::color(is_string($value) ? wp_unslash($value) : '');
    }

    /**
     * `number`: the corner radius (an integer 0–32 or '' for the default) and
     * the return delay (an integer 0–30; empty or not a number = 3).
     */
    public function validate_number_field($key, $value) {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($key === 'return_delay') return (string) self::clamp_delay($value);
        if ($key === 'underpay_tolerance_pct') return self::clamp_tolerance($value);
        if ($key === 'expires_in_minutes') return ($value === '' || !is_numeric($value)) ? '' : (string) max(15, min(1440, (int) $value));
        if ($value === '' || !is_numeric($value)) return '';
        return (string) max(0, min(32, (int) $value));
    }

    /** An underpayment tolerance as a decimal string 0–5 with at most two decimals; '' = the account's setting (1.7.0). */
    public static function clamp_tolerance($value) {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($value === '' || !is_numeric($value)) return '';
        return rtrim(rtrim(number_format(max(0, min(5, round((float) $value, 2))), 2, '.', ''), '0'), '.');
    }

    /** A return delay as an int 0–30; '' or not a whole number = 3 (the hosted page's default). */
    public static function clamp_delay($value) {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($value === '' || !preg_match('/^\d{1,6}$/', $value)) return 3;
        return max(0, min(30, (int) $value));
    }

    /**
     * `return_redirect_seconds` for a new invoice: 0 with "Show a Back to store
     * button only", else the delay (setting "After payment on the Receivify page").
     */
    public function return_redirect_seconds() {
        if ($this->get_option('return_mode', 'auto') === 'button') return 0;
        return self::clamp_delay($this->get_option('return_delay', '3'));
    }

    /**
     * Settings field type `receivify_designs`: the payment page designs as
     * selectable cards (thumbnail, name, one-line description, Preview link).
     */
    public function generate_receivify_designs_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $data = wp_parse_args($data, array('title' => '', 'description' => '', 'desc_tip' => false));
        $value = Receivify_Designs::sanitize($this->get_option($key, Receivify_Designs::DEFAULT_SLUG));
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <fieldset class="receivify-admin-designs">
                    <legend class="screen-reader-text"><?php echo esc_html($data['title']); ?></legend>
                    <?php foreach (Receivify_Designs::all() as $slug => $info) : ?>
                        <div class="receivify-admin-design">
                            <label>
                                <input type="radio" name="<?php echo esc_attr($field_key); ?>" value="<?php echo esc_attr($slug); ?>" <?php checked($value, $slug); ?>>
                                <img src="<?php echo esc_url(Receivify_Designs::thumbnail_url($slug)); ?>" width="240" height="160" alt="" loading="lazy">
                                <strong><?php echo esc_html($info[0]); ?></strong>
                                <span><?php echo esc_html($info[1]); ?></span>
                            </label>
                            <a href="<?php echo esc_url(Receivify_Designs::preview_url($slug)); ?>" target="_blank" rel="noopener">
                                <?php
                                /* translators: %s: design name */
                                echo esc_html(sprintf(__('Preview %s', 'receivify-payments'), $info[0]));
                                ?>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
                <?php echo $this->get_description_html($data); // phpcs:ignore -- built by WooCommerce, already escaped ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Only a known design; anything else falls back to "original". */
    public function validate_receivify_designs_field($key, $value) {
        return Receivify_Designs::sanitize(is_string($value) ? wp_unslash($value) : '');
    }

    /**
     * URLs (API URL, icon, redirect): http(s) only, cleaned. The API URL falls
     * back to receivify.io when emptied.
     */
    public function validate_text_field($key, $value) {
        $value = is_null($value) ? '' : trim(wp_unslash((string) $value));
        // Status message overrides are shown with textContent: plain text only.
        if (in_array($key, array('msg_detected', 'msg_confirming', 'msg_paid', 'msg_expired'), true)) return sanitize_text_field($value);
        if (in_array($key, array('api_url', 'icon_url', 'redirect_url'), true)) {
            if ($key === 'api_url') return Receivify_Api::safe_base_url(sanitize_text_field((string) $value));
            return esc_url_raw($value, array('https', 'http'));
        }
        return wp_kses_post($value);
    }

    /** Multiselects: only values that are real options. */
    public function validate_multiselect_field($key, $value) {
        $value = is_array($value) ? array_map('wc_clean', array_map('stripslashes', $value)) : array();
        $fields = $this->get_form_fields();
        if (isset($fields[$key]['options']) && $fields[$key]['options']) {
            $value = array_values(array_intersect($value, array_map('strval', array_keys($fields[$key]['options']))));
        }
        return $value;
    }

    /** Selects: only a real option, else the default. */
    public function validate_select_field($key, $value) {
        $value = is_null($value) ? '' : wc_clean(wp_unslash((string) $value));
        $fields = $this->get_form_fields();
        if (isset($fields[$key]['options']) && $fields[$key]['options'] && !array_key_exists($value, $fields[$key]['options'])) {
            return isset($fields[$key]['default']) ? $fields[$key]['default'] : '';
        }
        return $value;
    }

    /**
     * Tools rows. mode "connection" (Connection tab): "Test connection" and
     * "Send test webhook". mode "transfer" (Advanced tab): export / import.
     */
    public function generate_receivify_tools_html($key, $data) {
        $export = wp_nonce_url(admin_url('admin-post.php?action=receivify_export_settings'), Receivify_Admin::NONCE);
        $mode = isset($data['mode']) && $data['mode'] === 'transfer' ? 'transfer' : 'connection';
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp receivify-tools">
                <?php if ($mode === 'connection') : ?>
                <p>
                    <button type="button" class="button" data-receivify-tool="receivify_test_connection"><?php esc_html_e('Test connection', 'receivify-payments'); ?></button>
                    <button type="button" class="button" data-receivify-tool="receivify_test_webhook"><?php esc_html_e('Send test webhook', 'receivify-payments'); ?></button>
                </p>
                <p class="description"><?php esc_html_e('Click Save changes first: both buttons use the saved settings. "Test connection" checks your API key, secret and coins. "Send test webhook" asks Receivify to send a test payment update to this store.', 'receivify-payments'); ?></p>
                <ul class="receivify-tools__result" data-receivify-tool-result aria-live="polite"></ul>
                <?php else : ?>
                <p>
                    <a class="button" href="<?php echo esc_url($export); ?>"><?php esc_html_e('Export settings (JSON)', 'receivify-payments'); ?></a>
                    <span class="description"><?php esc_html_e('API key and webhook secrets are never exported.', 'receivify-payments'); ?></span>
                </p>
                <p>
                    <label for="receivify-import" class="screen-reader-text"><?php esc_html_e('Settings JSON to import', 'receivify-payments'); ?></label>
                    <textarea id="receivify-import" rows="3" class="large-text code" data-receivify-import placeholder="<?php esc_attr_e('Paste an exported settings JSON here…', 'receivify-payments'); ?>"></textarea>
                    <button type="button" class="button" data-receivify-import-button><?php esc_html_e('Import settings', 'receivify-payments'); ?></button>
                </p>
                <ul class="receivify-tools__result" data-receivify-tool-result aria-live="polite"></ul>
                <?php endif; ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function validate_receivify_tools_field($key, $value) {
        return '';
    }

    /**
     * "Connect this store" (1.7.0): email -> one-time code -> the API key and
     * webhook secret are created on Receivify and saved here by
     * Receivify_Admin::ajax_connect_verify(). They never reach the browser.
     */
    public function generate_receivify_connect_html($key, $data) {
        $connected = (string) $this->get_option('api_key', '') !== '' && (string) $this->get_option('webhook_secret', '') !== '';
        $email = wp_get_current_user() ? (string) wp_get_current_user()->user_email : '';
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp receivify-tools receivify-connect" data-receivify-connect>
                <?php if ($connected) : ?>
                <p class="description"><?php esc_html_e('This store is connected. Connect again to replace the saved API key (the old Connect key for this store stops working).', 'receivify-payments'); ?></p>
                <?php endif; ?>
                <p data-receivify-connect-step="email">
                    <label for="receivify-connect-email" class="screen-reader-text"><?php esc_html_e('Your Receivify email', 'receivify-payments'); ?></label>
                    <input type="email" id="receivify-connect-email" class="regular-text" autocomplete="email" value="<?php echo esc_attr($email); ?>" placeholder="<?php esc_attr_e('Your Receivify email', 'receivify-payments'); ?>">
                    <button type="button" class="button button-primary" data-receivify-connect-start><?php echo $connected ? esc_html__('Connect again', 'receivify-payments') : esc_html__('Connect', 'receivify-payments'); ?></button>
                </p>
                <p data-receivify-connect-step="code" hidden>
                    <label for="receivify-connect-code" class="screen-reader-text"><?php esc_html_e('6-digit code from the email', 'receivify-payments'); ?></label>
                    <input type="text" id="receivify-connect-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" size="8" placeholder="<?php esc_attr_e('6-digit code', 'receivify-payments'); ?>">
                    <span data-receivify-connect-totp hidden>
                        <label for="receivify-connect-totp" class="screen-reader-text"><?php esc_html_e('Two-factor code', 'receivify-payments'); ?></label>
                        <input type="text" id="receivify-connect-totp" inputmode="numeric" autocomplete="one-time-code" maxlength="8" size="10" placeholder="<?php esc_attr_e('Two-factor code', 'receivify-payments'); ?>">
                    </span>
                    <button type="button" class="button button-primary" data-receivify-connect-verify><?php esc_html_e('Finish connecting', 'receivify-payments'); ?></button>
                </p>
                <p class="description"><?php esc_html_e('We email you a one-time code. No account yet? Create one at receivify.io first. The key and secret are sent to this server once over HTTPS and stored in these settings; you can still paste them by hand below.', 'receivify-payments'); ?></p>
                <ul class="receivify-tools__result" data-receivify-tool-result aria-live="polite"></ul>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function validate_receivify_connect_field($key, $value) {
        return '';
    }

    /** Webhook health: last delivery received and its signature result. */
    public function generate_receivify_health_html($key, $data) {
        $h = get_option(Receivify_Settings::HEALTH_OPTION, array());
        $h = is_array($h) ? $h : array();
        $fmt = get_option('date_format') . ' ' . get_option('time_format');
        $results = array(
            'ok' => __('Signature valid, processed', 'receivify-payments'),
            'bad_signature' => __('Rejected: bad or missing signature (check the webhook secret and the server clock)', 'receivify-payments'),
            'bad_envelope' => __('Rejected: signed, but not a Receivify event', 'receivify-payments'),
        );
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <p><code><?php echo esc_html(Receivify_Admin::webhook_url()); ?></code></p>
                <?php if (empty($h['last_received'])) : ?>
                    <p><?php esc_html_e('No webhook has reached this store yet.', 'receivify-payments'); ?></p>
                <?php else : ?>
                    <p>
                        <?php
                        /* translators: %s: date and time */
                        echo esc_html(sprintf(__('Last received: %s', 'receivify-payments'), wp_date($fmt, (int) $h['last_received'])));
                        ?>
                        <br>
                        <?php
                        $r = isset($h['last_result']) ? (string) $h['last_result'] : '';
                        /* translators: %s: result description */
                        echo esc_html(sprintf(__('Result: %s', 'receivify-payments'), isset($results[$r]) ? $results[$r] : $r));
                        if (!empty($h['last_event'])) echo ' — ' . esc_html((string) $h['last_event']);
                        ?>
                        <?php if (!empty($h['last_ok'])) : ?>
                            <br><?php
                            /* translators: %s: date and time */
                            echo esc_html(sprintf(__('Last valid signature: %s', 'receivify-payments'), wp_date($fmt, (int) $h['last_ok'])));
                            ?>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function validate_receivify_health_field($key, $value) {
        return '';
    }

    /**
     * Payout addresses, READ-ONLY: per network the status, the masked address
     * and the coins it covers, a Refresh button and a link to the dashboard.
     * There is deliberately no way to edit an address here (see Receivify_Payouts).
     */
    public function generate_receivify_payouts_html($key, $data) {
        $st = Receivify_Payouts::state();
        $fmt = get_option('date_format') . ' ' . get_option('time_format');
        $stale = (int) $st['fetched_at'] === 0 || time() - (int) $st['fetched_at'] > Receivify_Payouts::STALE_MAX;
        ob_start();
        ?>
        <tr valign="top" id="<?php echo esc_attr($this->get_field_key($key)); ?>">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp receivify-payouts">
                <?php if ($st['networks']) : ?>
                    <table class="widefat striped receivify-payouts__table">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Network', 'receivify-payments'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'receivify-payments'); ?></th>
                            <th scope="col"><?php esc_html_e('Address', 'receivify-payments'); ?></th>
                            <th scope="col"><?php esc_html_e('Coins', 'receivify-payments'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($st['networks'] as $n) : ?>
                            <tr>
                                <td><?php echo esc_html($n['network']); ?></td>
                                <td class="receivify-payouts__status is-<?php echo esc_attr($n['status']); ?>">
                                    <?php
                                    if ($n['status'] === 'set') {
                                        echo '<span aria-hidden="true">&#9989;</span> ' . esc_html__('Set', 'receivify-payments');
                                    } elseif ($n['status'] === 'pending_change') {
                                        $when = $n['pending_activates_at'] !== '' ? strtotime($n['pending_activates_at']) : false;
                                        echo '<span aria-hidden="true">&#9203;</span> ' . esc_html($when
                                            /* translators: %s: date and time */
                                            ? sprintf(__('Change pending until %s', 'receivify-payments'), wp_date($fmt, $when))
                                            : __('Change pending', 'receivify-payments'));
                                    } else {
                                        echo '<span aria-hidden="true">&#10060;</span> ' . esc_html__('Missing', 'receivify-payments');
                                    }
                                    ?>
                                </td>
                                <td><code><?php echo esc_html($n['address_masked'] !== '' ? $n['address_masked'] : '—'); ?></code></td>
                                <td><?php echo esc_html($n['assets'] ? strtoupper(implode(', ', $n['assets'])) : '—'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php elseif ($st['error'] === '' && !$stale) : ?>
                    <p><?php esc_html_e('Receivify did not report payout addresses for this account.', 'receivify-payments'); ?></p>
                <?php endif; ?>
                <?php if ($st['error'] !== '') : ?>
                    <p class="receivify-payouts__error">
                        <?php
                        /* translators: %s: error message */
                        echo esc_html(sprintf(__('Could not read the payout addresses: %s', 'receivify-payments'), $st['error']));
                        if ($stale) echo ' ' . esc_html__('No coin is offered at checkout until they can be read again.', 'receivify-payments');
                        ?>
                    </p>
                <?php endif; ?>
                <p>
                    <?php if ($st['dashboard_url'] !== '') : ?>
                        <a class="button button-primary" href="<?php echo esc_url($st['dashboard_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Change in your Receivify dashboard', 'receivify-payments'); ?></a>
                    <?php endif; ?>
                    <button type="button" class="button" data-receivify-payouts-refresh><?php esc_html_e('Refresh', 'receivify-payments'); ?></button>
                    <?php if ((int) $st['fetched_at'] > 0) : ?>
                        <span class="description">
                            <?php
                            /* translators: %s: date and time */
                            echo esc_html(sprintf(__('Checked %s', 'receivify-payments'), wp_date($fmt, (int) $st['fetched_at'])));
                            ?>
                        </span>
                    <?php endif; ?>
                </p>
                <p class="description"><?php esc_html_e('Read-only on purpose. Payout addresses can only be changed in your Receivify dashboard: the API key is stored on this store\'s server, and anything that can read it must never be able to redirect your funds. Coins without an active payout address are hidden at checkout; if none of your accepted coins has one, Receivify is hidden entirely.', 'receivify-payments'); ?></p>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function validate_receivify_payouts_field($key, $value) {
        return '';
    }

    /* ------------------------------------------------------ settings tabs */

    /** Field keys that failed the checks on this request's save, for the tab switcher. */
    private static $field_errors = array();

    /** True while the tabs render their own field groups (plain WooCommerce rendering). */
    private $rendering_tabs = false;

    /**
     * The settings screen as tabs on ONE form: WooCommerce's admin_options()
     * wraps this in <table class="form-table">, so the tabs close that table
     * and reopen an empty one. Every field of every tab is in the form (hidden
     * panels still submit), so the one Save button saves everything and
     * switching tabs never loses an unsaved value. The tab bar works without
     * JavaScript too (all panels shown, the tabs are jump links);
     * assets/js/receivify-admin.js turns it into an accessible tablist.
     */
    public function generate_settings_html($form_fields = array(), $echo = true) {
        if (empty($form_fields)) $form_fields = $this->get_form_fields();
        if ($this->rendering_tabs || !isset($form_fields['section_general']) || !is_admin()) {
            return parent::generate_settings_html($form_fields, $echo);
        }
        $html = '</table>' . $this->tabs_html($form_fields) . '<table class="form-table">';
        if (!$echo) return $html;
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in tabs_html().
        return '';
    }

    private function tabs_html($fields) {
        $tabs = Receivify_Settings::tabs();
        $badges = $this->tab_badges();
        $summaries = $this->tab_summaries();
        $errors = array();
        foreach (array_unique(self::$field_errors) as $k) {
            if (!isset($fields[$k])) continue;
            $errors[] = $this->get_field_key($k);
            $badges[$fields[$k]['tab']] = __('Needs fixing', 'receivify-payments');
        }
        $show_if = array();
        $suffix = array();
        foreach ($fields as $k => $f) {
            if (!empty($f['show_if']) && is_array($f['show_if'])) {
                $dep = array();
                foreach ($f['show_if'] as $dk => $dv) $dep[$this->get_field_key($dk)] = (string) $dv;
                $show_if[$this->get_field_key($k)] = $dep;
            }
            if (!empty($f['suffix'])) $suffix[$this->get_field_key($k)] = (string) $f['suffix'];
        }
        $this->rendering_tabs = true;
        ob_start();
        ?>
        <div class="receivify-settings" data-receivify-settings
             data-errors="<?php echo esc_attr(wp_json_encode($errors)); ?>"
             data-show-if="<?php echo esc_attr(wp_json_encode((object) $show_if)); ?>"
             data-suffix="<?php echo esc_attr(wp_json_encode((object) $suffix)); ?>">
            <nav class="nav-tab-wrapper receivify-tabs" aria-label="<?php esc_attr_e('Receivify settings', 'receivify-payments'); ?>" data-receivify-tablist>
                <?php foreach ($tabs as $slug => $label) : ?>
                    <a href="#receivify-<?php echo esc_attr($slug); ?>" id="receivify-tab-<?php echo esc_attr($slug); ?>" class="nav-tab" data-receivify-tab="<?php echo esc_attr($slug); ?>" aria-controls="receivify-<?php echo esc_attr($slug); ?>">
                        <?php echo esc_html($label); ?>
                        <?php if (!empty($badges[$slug])) : ?><span class="receivify-tab-badge"><span class="screen-reader-text">(</span><?php echo esc_html($badges[$slug]); ?><span class="screen-reader-text">)</span></span><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <?php foreach ($tabs as $slug => $label) : ?>
                <?php list($main, $more) = Receivify_Settings::tab_fields($fields, $slug); ?>
                <div class="receivify-panel" id="receivify-<?php echo esc_attr($slug); ?>" data-receivify-panel="<?php echo esc_attr($slug); ?>" aria-labelledby="receivify-tab-<?php echo esc_attr($slug); ?>">
                    <?php if (!empty($summaries[$slug])) : ?>
                        <p class="receivify-summary"><strong><?php esc_html_e('Right now:', 'receivify-payments'); ?></strong> <?php echo esc_html($summaries[$slug]); ?></p>
                    <?php endif; ?>
                    <table class="form-table"><?php echo parent::generate_settings_html($main, false); // phpcs:ignore -- WooCommerce's escaped field HTML ?></table>
                    <?php if ($more) : ?>
                        <details class="receivify-more">
                            <summary><?php esc_html_e('More options', 'receivify-payments'); ?></summary>
                            <table class="form-table"><?php echo parent::generate_settings_html($more, false); // phpcs:ignore -- WooCommerce's escaped field HTML ?></table>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        $this->rendering_tabs = false;
        return ob_get_clean();
    }

    /** Short "needs attention" labels per tab, from the saved settings (no request). */
    private function tab_badges() {
        $out = array();
        if ((string) $this->get_option('api_key') === '') {
            $out['connection'] = __('Not connected', 'receivify-payments');
        } else {
            if ((string) $this->get_option('webhook_secret') === '') $out['connection'] = __('Needs webhook secret', 'receivify-payments');
            if (!$this->has_payout_ready_coin(false)) $out['coins'] = __('No payout-ready coins', 'receivify-payments');
        }
        $h = get_option(Receivify_Settings::HEALTH_OPTION, array());
        if (is_array($h) && isset($h['last_result']) && $h['last_result'] !== 'ok' && $h['last_result'] !== '') {
            $out['advanced'] = __('Updates failing', 'receivify-payments');
        }
        return $out;
    }

    /** One plain sentence per tab saying what the saved settings do right now. */
    private function tab_summaries() {
        $out = array();
        $on = __('on', 'receivify-payments');
        $off = __('off', 'receivify-payments');

        // Connection.
        if ((string) $this->get_option('api_key') === '') {
            $out['connection'] = __('Not connected yet. Paste your API key and webhook secret below, then click Save changes.', 'receivify-payments');
        } else {
            $host = wp_parse_url($this->api_url(), PHP_URL_HOST);
            $out['connection'] = $this->yes('enabled')
                /* translators: %s: Receivify host, e.g. receivify.io */
                ? sprintf(__('Connected to %s. Customers can pay with crypto.', 'receivify-payments'), $host ? $host : $this->api_url())
                /* translators: %s: Receivify host, e.g. receivify.io */
                : sprintf(__('Connected to %s, but crypto is switched off, so customers do not see it yet.', 'receivify-payments'), $host ? $host : $this->api_url());
        }

        // Coins.
        $fixed = $this->fixed_ticker();
        if ($fixed !== '') {
            /* translators: %s: coin name */
            $out['coins'] = sprintf(__('Every order is paid in %s.', 'receivify-payments'), Receivify_Coins::label($fixed));
        } else {
            $tickers = $this->configured_tickers();
            $ready = Receivify_Payouts::ready_symbols(false);
            /* translators: %d: number of coins */
            $out['coins'] = sprintf(_n('Customers choose from %d coin.', 'Customers choose from %d coins.', count($tickers), 'receivify-payments'), count($tickers));
            if ($ready !== null) {
                $n = 0;
                foreach ($tickers as $t) if (Receivify_Payouts::ticker_ready($t, $ready)) $n++;
                /* translators: %d: number of coins */
                $out['coins'] .= ' ' . sprintf(_n('%d of them has a payout address and is shown.', '%d of them have a payout address and are shown.', $n, 'receivify-payments'), $n);
            }
        }

        // Checkout.
        $back = $this->get_option('redirect_after_paid', 'thankyou') === 'custom' ? __('your own page', 'receivify-payments') : __('your thank-you page', 'receivify-payments');
        if ($this->display_mode() === 'onsite') {
            $designs = Receivify_Designs::all();
            $d = $this->current_design();
            /* translators: 1: design name, 2: "your thank-you page" or "your own page" */
            $out['checkout'] = sprintf(__('Customers pay on your store (design "%1$s"), then go to %2$s.', 'receivify-payments'), isset($designs[$d]) ? $designs[$d][0] : $d, $back);
        } else {
            $delay = self::clamp_delay($this->get_option('return_delay', '3'));
            $out['checkout'] = $delay === 0
                /* translators: %s: "your thank-you page" or "your own page" */
                ? sprintf(__('Customers pay on Receivify\'s page, then click "Back to store" to return to %s.', 'receivify-payments'), $back)
                /* translators: 1: "your thank-you page" or "your own page", 2: seconds */
                : sprintf(_n('Customers pay on Receivify\'s page and come back to %1$s %2$d second after paying.', 'Customers pay on Receivify\'s page and come back to %1$s %2$d seconds after paying.', $delay, 'receivify-payments'), $back, $delay);
        }

        // Appearance.
        $themes = array('light' => __('your theme\'s colours', 'receivify-payments'), 'dark' => __('dark colours', 'receivify-payments'), 'auto' => __('light or dark colours to match the device', 'receivify-payments'));
        $layouts = array('grid' => __('cards', 'receivify-payments'), 'list' => __('a list', 'receivify-payments'), 'compact' => __('a dropdown', 'receivify-payments'));
        $theme = (string) $this->get_option('theme', 'light');
        $layout = (string) $this->get_option('picker_layout', 'grid');
        /* translators: 1: payment method name, 2: colour description, 3: layout description */
        $out['appearance'] = sprintf(__('Shown as "%1$s" at checkout, in %2$s, with coins as %3$s.', 'receivify-payments'),
            $this->title, isset($themes[$theme]) ? $themes[$theme] : $themes['light'], isset($layouts[$layout]) ? $layouts[$layout] : $layouts['grid']);

        // Order handling.
        $paid = (string) $this->get_option('status_paid', '');
        $choices = Receivify_Settings::status_choices('paid');
        $paid_label = $paid === '' ? __('Processing (or Completed for downloads)', 'receivify-payments') : (isset($choices[$paid]) ? $choices[$paid] : $paid);
        $stock = $this->get_option('stock_reduction', 'order') === 'paid' ? __('when the payment arrives', 'receivify-payments') : __('when the order is placed', 'receivify-payments');
        $limited = $this->get_option('min_total') !== '' || $this->get_option('max_total') !== '' || $this->get_option('restrict_countries')
            || $this->get_option('restrict_currencies') || $this->get_option('restrict_shipping');
        /* translators: 1: order status, 2: "when the order is placed" or "when the payment arrives" */
        $out['orders'] = sprintf(__('Paid orders become %1$s. Items leave stock %2$s.', 'receivify-payments'), $paid_label, $stock) . ' '
            . ($limited ? __('Crypto is only offered for some orders (see "When to offer crypto").', 'receivify-payments') : __('Crypto is offered for every order.', 'receivify-payments'));

        // Advanced.
        /* translators: 1: on/off, 2: on/off */
        $out['advanced'] = sprintf(__('Debug log is %1$s. Test coins are %2$s.', 'receivify-payments'), $this->yes('debug') ? $on : $off, $this->yes('sandbox') ? $on : $off);
        return $out;
    }

    /**
     * Settings field type `receivify_choice`: 2–5 options as radio cards with a
     * small icon (a WordPress dashicon) and a one-line hint. Stores exactly what
     * the 1.5.0 select stored.
     */
    public function generate_receivify_choice_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $data = wp_parse_args($data, array('title' => '', 'description' => '', 'desc_tip' => false, 'options' => array(), 'hints' => array(), 'icons' => array(), 'default' => ''));
        $value = (string) $this->get_option($key, $data['default']);
        if (!array_key_exists($value, $data['options'])) $value = (string) $data['default'];
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>-label"><?php echo esc_html($data['title']); ?></span></th>
            <td class="forminp">
                <fieldset class="receivify-choice" id="<?php echo esc_attr($field_key); ?>" aria-labelledby="<?php echo esc_attr($field_key); ?>-label">
                    <?php foreach ($data['options'] as $opt => $label) : $opt = (string) $opt; ?>
                        <label class="receivify-choice__card">
                            <input type="radio" name="<?php echo esc_attr($field_key); ?>" value="<?php echo esc_attr($opt); ?>" <?php checked($value, $opt); ?>>
                            <?php if (!empty($data['icons'][$opt])) : ?><span class="dashicons dashicons-<?php echo esc_attr($data['icons'][$opt]); ?>" aria-hidden="true"></span><?php endif; ?>
                            <strong><?php echo esc_html($label); ?></strong>
                            <?php if (!empty($data['hints'][$opt])) : ?><span class="receivify-choice__hint"><?php echo esc_html($data['hints'][$opt]); ?></span><?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?php echo $this->get_description_html($data); // phpcs:ignore -- built by WooCommerce, already escaped ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Same rule as the select it replaces: only a real option, else the default. */
    public function validate_receivify_choice_field($key, $value) {
        return $this->validate_select_field($key, $value);
    }

    /** "Your Receivify account" (Connection tab). Nothing at all when the server does not offer it. */
    public function generate_receivify_account_html($key, $data) {
        if (!class_exists('Receivify_Admin') || !Receivify_Admin::is_settings_screen()) return '';
        $panel = Receivify_Account::panel(Receivify_Account::get());
        if ($panel === '') return '';
        return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html(isset($data['title']) ? $data['title'] : '') . '</th><td class="forminp">' . $panel . '</td></tr>';
    }

    public function validate_receivify_account_field($key, $value) {
        return '';
    }

    /**
     * After saving: plain-words problems, each tied to its field so the
     * settings screen opens the tab that holds it. The values are saved
     * anyway (as WooCommerce always does); these say what to fix.
     */
    private function check_settings() {
        if (!class_exists('WC_Admin_Settings')) return;
        $err = function ($key, $message) {
            self::$field_errors[] = $key;
            WC_Admin_Settings::add_error($message);
        };
        $key = (string) $this->get_option('api_key');
        $secret = (string) $this->get_option('webhook_secret');
        $enabled = $this->yes('enabled');
        $formats = class_exists('Receivify_Admin');
        if ($enabled && $key === '') {
            $err('api_key', __('Crypto is switched on, but there is no API key, so customers cannot pay. To fix it: paste your API key on the Connection tab and click Save changes.', 'receivify-payments'));
        } elseif ($key !== '' && $formats && !Receivify_Admin::key_format_ok($key)) {
            $err('api_key', __('The API key does not look right: it should start with rcv_live_. To fix it: copy it again from your Receivify dashboard (Settings → API keys) and paste it on the Connection tab.', 'receivify-payments'));
        }
        if ($secret !== '' && $formats && !Receivify_Admin::secret_format_ok($secret)) {
            $err('webhook_secret', __('The webhook secret does not look right: it should start with whsec_. To fix it: copy it again from your Receivify dashboard (Webhooks) and paste it on the Connection tab.', 'receivify-payments'));
        } elseif ($enabled && $secret === '') {
            $err('webhook_secret', __('There is no webhook secret, so paid orders will not update by themselves. To fix it: paste the webhook secret from your Receivify dashboard (Webhooks) on the Connection tab.', 'receivify-payments'));
        }
        if ($this->get_option('icon_mode') === 'custom' && (string) $this->get_option('icon_url') === '') {
            $err('icon_url', __('You chose "My own image" as the icon but gave no image address. To fix it: paste an https image address on the Appearance tab, or choose "No icon".', 'receivify-payments'));
        }
        if ($this->get_option('redirect_after_paid') === 'custom' && (string) $this->get_option('redirect_url') === '') {
            $err('redirect_url', __('You chose "A page you choose" after payment but gave no address, so customers go to your thank-you page. To fix it: paste the page\'s https address on the Checkout tab.', 'receivify-payments'));
        }
        $min = (string) $this->get_option('min_total');
        $max = (string) $this->get_option('max_total');
        if ($min !== '' && $max !== '' && is_numeric(wc_format_decimal($min)) && is_numeric(wc_format_decimal($max)) && (float) wc_format_decimal($min) > (float) wc_format_decimal($max)) {
            $err('max_total', __('"Largest order total" is smaller than "Smallest order total", so crypto is never offered. To fix it: make the largest total bigger, or empty it, on the Order handling tab.', 'receivify-payments'));
        }
        if ($enabled && $key !== '' && !$this->has_payout_ready_coin(false)) {
            $err('payouts', __('Crypto is switched on, but none of your accepted coins has a payout address, so it is hidden at checkout. To fix it: add a payout address for at least one coin in your Receivify dashboard, then click Refresh under Connection → "Where your money goes".', 'receivify-payments'));
        }
    }

    /* --------------------------------------------------------- place order */

    /**
     * Place the order. A fixed coin, or the coin picked at checkout, gets its
     * invoice now; a checkout that showed no picker goes to the order-pay
     * page, where the same picker is.
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return array('result' => 'failure');
        $ticker = $this->fixed_ticker();
        if ($ticker === '') {
            $posted = self::posted_coin();
            if ($posted !== '') {
                // Re-checked here as well as in validate_fields(): not every
                // checkout integration calls validate_fields().
                if (!isset($this->offered_coins()[$posted])) {
                    wc_add_notice(__('Please choose one of the listed coins to pay with.', 'receivify-payments'), 'error');
                    return array('result' => 'failure');
                }
                $ticker = $posted;
            }
        }

        $data = null;
        if ($ticker !== '') {
            $data = $this->ensure_invoice($order, $ticker);
            if (is_wp_error($data)) {
                wc_add_notice(self::error_message($data), 'error');
                return array('result' => 'failure');
            }
        }

        $note = __('Awaiting crypto payment via Receivify.', 'receivify-payments');
        // On hold because a payment is already confirming (the customer came
        // back through "Pay" in My Account): leave it, the live invoice shows.
        $state = $data ? $data : ($order->has_status('on-hold') ? $this->current_invoice($order) : null);
        $moving = $state && isset($state['status']) && in_array($state['status'], array('confirming', 'partial'), true);
        $keep_hold = $moving && $order->has_status('on-hold');
        if (!$keep_hold && !$order->has_status('pending')) {
            $order->update_status('pending', $note);
        } elseif (!$keep_hold) {
            $this->note($order, $note);
        }
        // "When the order is placed" (default): reduce now. "When paid": WooCommerce
        // reduces it when the order goes on-hold / processing / completed.
        if ($this->get_option('stock_reduction', 'order') !== 'paid') {
            wc_reduce_stock_levels($order_id);   // no-op if already reduced
        }
        if (WC()->cart) WC()->cart->empty_cart();

        if ($data && $this->display_mode() === 'redirect') {
            return array('result' => 'success', 'redirect' => $data['checkout_url']);
        }
        // The order-pay page in "receipt" mode (no pay_for_order param).
        return array('result' => 'success', 'redirect' => $order->get_checkout_payment_url(true));
    }

    /**
     * The invoice for this order's CURRENT attempt, creating one if needed.
     *
     * WHY ATTEMPTS. Receivify de-duplicates on `reference` (unique per
     * account) and on Idempotency-Key, and a replay returns the ORIGINAL
     * invoice even after it expired — that is what makes a double-click safe.
     * So retrying an order with the same reference used to hand the customer
     * the old, dead invoice (or a 409 when they picked another coin).
     *
     * Now: while the current invoice is still open it is reused. Once it is
     * dead (expired / cancelled / failed) — or the customer switches coin —
     * the attempt counter moves on and the reference becomes
     * `wc-<store>-<order>-a<n>`, so the next request mints a fresh invoice.
     * The Idempotency-Key is that reference plus a hash of the terms, so two
     * clicks on the same attempt still collapse into one invoice.
     *
     * @return array|WP_Error the invoice
     */
    private function ensure_invoice($order, $ticker) {
        $current_id = (string) $order->get_meta('_receivify_invoice_id');
        $current_ticker = (string) $order->get_meta('_receivify_ticker');
        $attempt = max(1, (int) $order->get_meta('_receivify_attempt'));

        if ($current_id !== '') {
            $state = $this->api('GET', '/api/v1/invoices/' . rawurlencode($current_id));
            if (!is_wp_error($state) && isset($state['status'])) {
                $open = self::is_live($state);
                $money_seen = isset($state['amount_received']) && (string) $state['amount_received'] !== '0';
                // 1.7.1: the order total changed since this invoice was made: never reuse its price.
                $covers = self::paid_problem($order, array('id' => $current_id) + $state) === '';
                if ($open && ((($current_ticker === $ticker || $current_ticker === '') && $covers) || $money_seen || $state['status'] !== 'pending')) {
                    Receivify_Order_Payment::record($order, $state);
                    return $state;   // still payable (or already being paid): reuse it
                }
                if ($open) {
                    // Pending, nothing received, and the customer chose another
                    // coin (or the order total changed): close the old one so only one address is live. A
                    // refusal means a payment just arrived — keep that invoice.
                    $cancel = $this->api('POST', '/api/v1/invoices/' . rawurlencode($current_id) . '/cancel');
                    if (is_wp_error($cancel)) return $state;
                }
                $attempt++;      // dead, or replaced: a new attempt
            }
            // A failed lookup keeps the same attempt: its request is
            // deterministic, so Receivify replays rather than duplicating.
        }

        $made_for = array((string) $order->get_total(), (string) $order->get_currency());
        $data = null;
        for ($try = 0; $try < 2; $try++) {
            $data = $this->create_invoice($order, $ticker, $attempt);
            if (!is_wp_error($data)) break;
            // The attempt's reference is taken by other terms (a lookup failed
            // earlier, then the coin changed): move to the next attempt once.
            if ($data->get_error_code() !== 'already_exists') return $data;
            $attempt++;
        }
        if (is_wp_error($data)) return $data;
        if (empty($data['id'])) return new WP_Error('bad_response', __('No invoice returned.', 'receivify-payments'));

        $order->update_meta_data('_receivify_invoice_id', $data['id']);
        $terms = $order->get_meta(self::TERMS_META);
        $terms = is_array($terms) ? $terms : array();
        // A replayed invoice keeps the total it was first made for.
        if (!isset($terms[$data['id']])) {
            $terms[$data['id']] = array($made_for[0], $made_for[1]);
            $order->update_meta_data(self::TERMS_META, array_slice($terms, -20, null, true));
        }
        $order->update_meta_data('_receivify_ticker', $ticker);
        $order->update_meta_data('_receivify_attempt', $attempt);
        $order->save();
        // The locked fiat price and the coin, on the order from the start (1.6.3).
        Receivify_Order_Payment::record($order, $data);
        if ($attempt > 1) {
            /* translators: 1: attempt number, 2: coin */
            $this->note($order, sprintf(__('Receivify: new payment attempt %1$d (%2$s).', 'receivify-payments'), $attempt, Receivify_Coins::label($ticker)));
        }
        Receivify_Logger::log('info', 'Invoice created.', array('order' => $order->get_id(), 'invoice' => $data['id'], 'ticker' => $ticker, 'attempt' => $attempt));
        $this->maybe_send_instructions($order, $data, $ticker);
        return $data;
    }

    /** Email the customer the payment instructions for a NEW invoice (setting "Payment instructions email"). */
    private function maybe_send_instructions($order, $invoice, $ticker) {
        if (!$this->yes('send_instructions_email') || empty($invoice['address'])) return;
        if ((string) $order->get_meta('_receivify_instructions_sent') === (string) $invoice['id']) return;
        $mailer = WC()->mailer();
        $emails = $mailer ? $mailer->get_emails() : array();
        if (empty($emails['WC_Receivify_Email_Instructions'])) return;
        $pay_url = $this->display_mode() === 'redirect' && !empty($invoice['checkout_url']) ? (string) $invoice['checkout_url'] : $order->get_checkout_payment_url(true);
        $emails['WC_Receivify_Email_Instructions']->trigger($order, $invoice, Receivify_Coins::label($ticker), $pay_url);
        $order->update_meta_data('_receivify_instructions_sent', (string) $invoice['id']);
        $order->save();
    }

    /**
     * Still payable, or already being paid. A `pending` invoice past its
     * expires_at is dead even if Receivify's worker has not flipped it yet;
     * `confirming` / `partial` stay live (money is on its way).
     */
    private static function is_live($inv) {
        if (!isset($inv['status']) || !in_array($inv['status'], self::OPEN_STATES, true)) return false;
        if ($inv['status'] !== 'pending' || empty($inv['expires_at'])) return true;
        $exp = strtotime((string) $inv['expires_at']);
        return $exp === false || $exp > time();
    }

    /** Where the customer goes once paid: the thank-you page, or the merchant's URL. */
    public function paid_url($order) {
        if ($this->get_option('redirect_after_paid', 'thankyou') === 'custom') {
            $url = (string) $this->get_option('redirect_url', '');
            if ($url !== '') {
                $url = Receivify_Appearance::fill($url, array('order' => rawurlencode((string) $order->get_order_number()), 'key' => rawurlencode($order->get_order_key())));
                $url = esc_url_raw($url, array('https', 'http'));
                if ($url !== '') return $url;
            }
        }
        return $this->get_return_url($order);
    }

    private function create_invoice($order, $ticker, $attempt) {
        $coin = Receivify_Coins::resolve($ticker);
        if (!$coin) return new WP_Error('bad_coin', __('That coin is not available.', 'receivify-payments'));
        $reference = self::order_reference($order->get_id(), $attempt);
        $total = (string) $order->get_total();
        $currency = $order->get_currency();

        $body = array(
            // A STRING, not a float: money never round-trips through a double.
            'amount_fiat' => $total,
            'currency' => $currency,
            'asset' => $coin[0],
            'reference' => $reference,
            'callback_url' => add_query_arg('wc-api', 'receivify_webhook', home_url('/')),
            'metadata' => array('order_id' => $order->get_id(), 'source' => 'woocommerce', 'attempt' => $attempt),
        );
        if ($coin[1]) $body['chain'] = $coin[1];
        // 1.7.0: per-invoice payment rules, only when set here (empty = the account's own setting).
        $tolerance = self::clamp_tolerance($this->get_option('underpay_tolerance_pct', ''));
        if ($tolerance !== '') $body['underpay_tolerance_pct'] = $tolerance;
        $expiry = (string) $this->get_option('expires_in_minutes', '');
        if ($expiry !== '' && is_numeric($expiry)) $body['expires_in_minutes'] = max(15, min(1440, (int) $expiry));
        // Back to the store after paying (hosted checkout only). https only —
        // Receivify refuses anything else, so a plain-http dev store omits them.
        $return = $this->paid_url($order);
        $cancel = $order->get_checkout_payment_url(true);
        if (strpos($return, 'https://') === 0) $body['return_url'] = $return;
        if (strpos($cancel, 'https://') === 0) $body['cancel_url'] = $cancel;
        // The hosted page's paid screen: seconds before it returns to return_url
        // (0 = a "Back to store" button only). A JSON integer, 0–30.
        if (isset($body['return_url']) && $this->display_mode() === 'redirect') {
            $body['return_redirect_seconds'] = (int) $this->return_redirect_seconds();
        }
        $body = apply_filters('receivify_invoice_request', $body, $order, $ticker);

        // Same attempt + same terms = same key, so a double-click dedupes.
        $idem = $reference . ':' . substr(hash('sha256', $total . '|' . $currency . '|' . $ticker), 0, 16);
        return $this->api('POST', '/api/v1/invoices', $body, $idem);
    }

    /** One API call. Returns the decoded body or a WP_Error carrying the API's error code. */
    private function api($method, $path, $body = null, $idem = null) {
        return Receivify_Api::request($this->api_url(), (string) $this->get_option('api_key', ''), $method, $path, $body, $idem);
    }

    /* --------------------------------------------------- order-pay page */

    /** Picker submit / "try again": create (or reuse) the invoice, then go on. */
    public function handle_select() {
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        $order = $order_id ? wc_get_order($order_id) : null;
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        if (!$order || !hash_equals($order->get_order_key(), (string) $key) || $order->get_payment_method() !== $this->id) {
            wp_die(esc_html__('Invalid order.', 'receivify-payments'), '', array('response' => 403));
        }
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'receivify_select_' . $order_id)) {
            wp_die(esc_html__('This link has expired. Go back and try again.', 'receivify-payments'), '', array('response' => 403));
        }
        $back = $order->get_checkout_payment_url(true);
        if (!$order->needs_payment()) { wp_safe_redirect($this->get_return_url($order)); exit; }

        $ticker = isset($_GET['coin']) ? sanitize_key(wp_unslash($_GET['coin'])) : '';
        $fixed = $this->fixed_ticker();
        if ($fixed !== '') $ticker = $fixed;
        if ($ticker === '') {
            // No coin given (an old "change coin" link, or a bare retry): show the picker.
            wp_safe_redirect($this->change_coin_url($order)); exit;
        }
        $allowed = $this->offered_coins();   // only coins the owner enabled
        if (!isset($allowed[$ticker])) {
            self::notice(__('Please choose one of the listed coins.', 'receivify-payments'));
            wp_safe_redirect($this->change_coin_url($order)); exit;
        }

        $data = $this->ensure_invoice($order, $ticker);
        if (!is_wp_error($data) && $order->has_status('cancelled') && $order->get_meta('_receivify_expired_unpaid') !== '') {
            // We cancelled it when the last invoice expired; the customer is
            // paying again, so it is a live order once more.
            $order->delete_meta_data('_receivify_expired_unpaid');
            $order->update_status('pending', __('Receivify: the customer started a new payment after the time to pay ran out.', 'receivify-payments'));
            if ($this->get_option('stock_reduction', 'order') !== 'paid') wc_reduce_stock_levels($order->get_id());
        }
        if (is_wp_error($data)) {
            self::notice(self::error_message($data));
            // No payout address for that coin: back to the picker to choose another.
            wp_safe_redirect($data->get_error_code() === 'payout_address_missing' ? $this->change_coin_url($order) : $back); exit;
        }
        if ($this->display_mode() === 'redirect' && !empty($data['checkout_url'])) {
            // Receivify's own host, not ours: wp_redirect, not wp_safe_redirect.
            wp_redirect($data['checkout_url']); exit; // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        }
        wp_safe_redirect($back); exit;
    }

    /** A notice for the next page view, when there is a session to carry it. */
    private static function notice($msg) {
        if (function_exists('WC') && WC()->session) wc_add_notice($msg, 'error');
    }

    private function select_url($order, $ticker = '') {
        $args = array('wc-api' => 'receivify_select', 'order_id' => $order->get_id(), 'key' => $order->get_order_key());
        if ($ticker !== '') $args['coin'] = $ticker;
        return wp_nonce_url(add_query_arg($args, home_url('/')), 'receivify_select_' . $order->get_id());
    }

    /** The order-pay page showing the coin picker, even while an invoice is open. */
    private function change_coin_url($order) {
        return add_query_arg('receivify_change', '1', $order->get_checkout_payment_url(true));
    }

    private function template_path() {
        return plugin_dir_path(RECEIVIFY_PAYMENTS_FILE) . 'templates/';
    }

    /** An address explorer URL for the invoice, or ''. */
    private static function explorer_url($invoice) {
        $address = isset($invoice['address']) ? (string) $invoice['address'] : '';
        if ($address === '') return '';
        $asset = isset($invoice['asset']) ? strtolower((string) $invoice['asset']) : '';
        $network = isset(self::UTXO_NETWORK[$asset]) ? self::UTXO_NETWORK[$asset] : (isset($invoice['chain']) ? strtolower((string) $invoice['chain']) : '');
        $url = isset(self::EXPLORERS[$network]) ? sprintf(self::EXPLORERS[$network], rawurlencode($address)) : '';
        return (string) apply_filters('receivify_explorer_url', $url, $invoice);
    }

    /**
     * The on-site payment page's template variables: the data contract every
     * design shares (templates/receivify/checkout.php documents it). The
     * amount, address and payment URIs are the API's own strings, never
     * recomputed here. Used for real invoices and, with dummy data, by the
     * admin preview (Receivify_Admin::preview_design()).
     *
     * @param WC_Order $order
     * @param array    $invoice GET /api/v1/invoices/{id}
     * @param string   $ticker
     * @param array    $extra   overrides (retry_url, change_coin_url, design, preview, qr_url, status_url, thankyou_url, summary…)
     */
    public function checkout_args($order, $invoice, $ticker, $extra = array()) {
        $coin_label = Receivify_Coins::label($ticker);
        $card = Receivify_Coins::card($ticker);
        $amount = isset($invoice['amount_decimal']) ? (string) $invoice['amount_decimal'] : '';
        $symbol = strtoupper(isset($invoice['asset']) ? (string) $invoice['asset'] : (string) $card['symbol']);
        $vars = array('coin' => $coin_label, 'symbol' => $symbol, 'amount' => $amount, 'order' => $order->get_order_number());
        $heading = trim((string) $this->get_option('heading_text', ''));
        $instructions = trim((string) $this->get_option('instructions_text', ''));
        $id = isset($invoice['id']) ? (string) $invoice['id'] : '';
        // Wallet links: ONLY the URIs the API returned (null or absent = no button).
        $uri = '';
        foreach (array('payment_uri', 'solana_pay_uri') as $k) {
            if ($uri === '' && !empty($invoice[$k]) && is_string($invoice[$k])) $uri = $invoice[$k];
        }
        $wallet_url = !empty($invoice['wallet_url']) && is_string($invoice['wallet_url']) ? esc_url_raw($invoice['wallet_url'], array('https', 'http')) : '';
        $parts = wp_parse_url($this->api_url());
        $api_origin = !empty($parts['scheme']) && !empty($parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . $parts['port'] : '') : '';

        $args = array(
            'order' => $order,
            'invoice' => $invoice,
            'coin_label' => $coin_label,
            'qr_url' => $this->api_url() . '/api/public/invoices/' . rawurlencode($id) . '/qr.png?size=480',
            'status_url' => $this->api_url() . '/api/public/invoices/' . rawurlencode($id),
            'thankyou_url' => $this->paid_url($order),
            'retry_url' => '',
            'change_coin_url' => '',
            'poll_ms' => (int) apply_filters('receivify_poll_interval_ms', 4000),
            /* translators: %s: coin, e.g. "Tether USDT — Tron (TRC-20)" */
            'heading' => $heading !== '' ? Receivify_Appearance::fill($heading, $vars) : sprintf(__('Pay with %s', 'receivify-payments'), $coin_label),
            'instructions' => $instructions !== '' ? Receivify_Appearance::fill($instructions, $vars) : __('Send exactly this amount. Network fees are on top.', 'receivify-payments'),
            'show' => array(
                'qr' => $this->yes('show_qr'),
                'copy' => $this->yes('show_copy'),
                'timer' => $this->yes('show_timer'),
                'status' => $this->yes('show_status'),
                'wallet' => $this->yes('show_wallet_link'),
                'explorer' => $this->yes('show_explorer_link'),
                'logos' => $this->get_option('show_logos', 'yes') !== 'no',
                'badges' => $this->get_option('show_badges', 'yes') !== 'no',
            ),
            'explorer_url' => $this->yes('show_explorer_link') ? self::explorer_url($invoice) : '',
            'expiry_display' => in_array($this->get_option('expiry_display', 'countdown'), array('countdown', 'clock', 'both'), true) ? $this->get_option('expiry_display', 'countdown') : 'countdown',
            // 1.5.0: shared by every design.
            'design' => $this->current_design(),
            'amount' => $amount,
            'symbol' => $symbol,
            'address' => isset($invoice['address']) ? (string) $invoice['address'] : '',
            'network' => (string) $card['network'],
            'coin' => $card,
            'wallet_uri' => $uri,
            'wallet_schemes' => Receivify_Designs::wallet_schemes(),
            'wallet_url' => $wallet_url,
            'api_origin' => $api_origin,
            'summary' => self::order_summary($order),
            'preview' => false,
        );
        return array_merge($args, $extra);
    }

    /** Order number, line items and totals as plain text, for the designs' order summary. */
    public static function order_summary($order) {
        $currency = $order->get_currency();
        $money = function ($amount) use ($currency) {
            return html_entity_decode(wp_strip_all_tags(wc_price($amount, array('currency' => $currency))), ENT_QUOTES, 'UTF-8');
        };
        $items = array();
        foreach ($order->get_items() as $item) {
            $items[] = array('name' => $item->get_name(), 'qty' => (int) $item->get_quantity(), 'total' => $money($item->get_total()));
        }
        return array(
            'number' => (string) $order->get_order_number(),
            'date' => $order->get_date_created() ? wc_format_datetime($order->get_date_created()) : '',
            'items' => $items,
            'shipping' => (float) $order->get_shipping_total() > 0 ? $money($order->get_shipping_total()) : '',
            'tax' => (float) $order->get_total_tax() > 0 ? $money($order->get_total_tax()) : '',
            'total' => $money($order->get_total()),
            'store' => get_bloginfo('name'),
        );
    }

    /** The "Payment page design" setting, validated. */
    public function current_design() {
        return Receivify_Designs::sanitize($this->get_option('checkout_design', Receivify_Designs::DEFAULT_SLUG));
    }

    /**
     * The order-pay page. Renders, in order of precedence:
     *   - the coin picker when the customer asked to change coin (`receivify_change`);
     *   - the on-site checkout for a live invoice (on-site mode);
     *   - a "continue to payment" button for a live invoice (redirect mode);
     *   - the coin picker (customer's choice), or a "try again" button.
     */
    public function receipt_page($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;
        $invoice = $this->current_invoice($order);
        $live = $invoice && self::is_live($invoice);
        $fixed = $this->fixed_ticker();
        // Money already on its way (confirming / partial): the coin is settled,
        // no picker, no second invoice — the live invoice is what shows.
        $moving = $live && $invoice['status'] !== 'pending';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only switches which form is shown; the form itself carries a nonce.
        $changing = $fixed === '' && !$moving && isset($_GET['receivify_change']);

        echo $this->scope_open(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in scope_open().

        // Paid (order_pay_redirect() normally got here first): a clear state, not the picker.
        if ($order->is_paid() || ($invoice && in_array($invoice['status'], self::PAID_STATES, true))) {
            echo '<div class="receivify-paid-notice woocommerce-message" role="status"><p>' . esc_html__('Payment confirmed ✓', 'receivify-payments')
                . ' <a class="button" href="' . esc_url($this->paid_url($order)) . '">' . esc_html__('View your order', 'receivify-payments') . '</a></p></div></div>';
            return;
        }

        if ($live && !$changing && $this->display_mode() === 'onsite') {
            $ticker = (string) $order->get_meta('_receivify_ticker');
            $args = apply_filters('receivify_checkout_template_args', $this->checkout_args($order, $invoice, $ticker, array(
                'retry_url' => $this->select_url($order, $fixed !== '' ? $fixed : $ticker),
                'change_coin_url' => $fixed === '' && !$moving ? $this->change_coin_url($order) : '',
            )), $order);
            $design = isset($args['design']) ? $args['design'] : Receivify_Designs::DEFAULT_SLUG;
            // receivify-checkout.js is a footer script, still unprinted while the body renders.
            wp_add_inline_script('receivify-checkout', $this->live_script($order), 'before');
            wc_get_template(Receivify_Designs::template($design), $args, '', $this->template_path());
            echo '</div>';
            return;
        }
        if ($live && !$changing && !empty($invoice['checkout_url'])) {
            wc_get_template('receivify/continue.php', array(
                'order' => $order,
                'checkout_url' => $invoice['checkout_url'],
                'change_coin_url' => $fixed === '' ? $this->change_coin_url($order) : '',
            ), '', $this->template_path());
            echo '</div>';
            return;
        }

        $coins = $this->shown_coins();
        $cards = $this->coin_cards();
        wc_get_template('receivify/coin-picker.php', array(
            'order' => $order,
            'coins' => $coins,
            'cards' => $cards,
            'action_url' => home_url('/'),
            'hidden' => array(
                'wc-api' => 'receivify_select',
                'order_id' => $order->get_id(),
                'key' => $order->get_order_key(),
                '_wpnonce' => wp_create_nonce('receivify_select_' . $order->get_id()),
            ),
            'expired' => $invoice !== null && !$live,   // a previous attempt exists and is no longer payable
            'changing' => $changing && $live,           // switching coin while an invoice is still open
            'picker' => $this->picker_args($cards, 'coin', ($changing && $live) ? '' : ($cards ? $cards[0]['id'] : ''), __('Choose how you want to pay', 'receivify-payments')),
        ), '', $this->template_path());
        echo '</div>';
    }

    /** The thank-you page message (setting "Thank-you page message"). */
    public function thankyou_message($order_id) {
        $msg = trim((string) $this->get_option('thankyou_message', ''));
        if ($msg === '') return;
        $order = wc_get_order($order_id);
        $msg = Receivify_Appearance::fill($msg, array('order' => $order ? $order->get_order_number() : ''));
        echo $this->scope_open(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in scope_open().
        echo '<div class="receivify-thankyou">' . wp_kses_post(wpautop($msg)) . '</div></div>';
    }

    /** True on the order-pay page of an order paid with this gateway. */
    private function is_own_order_pay() {
        $order_id = absint(get_query_var('order-pay'));
        if (!$order_id) return false;
        $order = wc_get_order($order_id);
        return $order && $order->get_payment_method() === $this->id;
    }

    public function enqueue_assets() {
        if (!function_exists('is_wc_endpoint_url')) return;
        $base = plugins_url('assets/', RECEIVIFY_PAYMENTS_FILE);
        $on_pay = is_wc_endpoint_url('order-pay');
        $on_checkout = function_exists('is_checkout') && is_checkout() && !$on_pay && !is_wc_endpoint_url('order-received');
        $on_thanks = is_wc_endpoint_url('order-received');
        if (!$on_pay && !$on_checkout && !$on_thanks) return;

        wp_enqueue_style('receivify-checkout', $base . 'css/receivify-checkout.css', array(), RECEIVIFY_PAYMENTS_VERSION);
        $css = Receivify_Appearance::inline_css($this->appearance());
        $handle = 'receivify-checkout';
        if ($on_pay && $this->display_mode() === 'onsite') {
            // The chosen design's own stylesheet (theme override first), printed
            // after receivify-checkout.css; the merchant's variables follow it.
            $design_css = Receivify_Designs::style_url($this->current_design());
            if ($design_css !== '') {
                wp_enqueue_style('receivify-design', $design_css, array('receivify-checkout'), RECEIVIFY_PAYMENTS_VERSION);
                $handle = 'receivify-design';
            }
        }
        if ($on_pay && $this->is_own_order_pay()) {
            // WooCommerce prints its own order overview (ul.order_details: order
            // number, date, total, payment method) as a bare bullet list above
            // the gateway's box. Our payment box already shows the order, so by
            // default it is hidden; "cards" restyles it. Only on orders paid
            // with Receivify — other gateways' pages are untouched.
            $summary = $this->get_option('wc_order_summary', 'hide') === 'cards' ? 'cards' : 'hide';
            $css .= $summary === 'hide'
                ? '.woocommerce-order-pay .woocommerce > ul.order_details,.woocommerce-order-pay ul.order_details.woocommerce-thankyou-order-details{display:none!important}'
                : '.woocommerce-order-pay ul.order_details{display:grid!important;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;list-style:none!important;margin:0 0 20px!important;padding:0!important}'
                . '.woocommerce-order-pay ul.order_details li{margin:0!important;padding:12px 14px!important;border:1px solid var(--receivify-border,rgba(127,127,127,.25))!important;border-radius:var(--receivify-radius,10px);float:none!important;font-size:.8em;text-transform:uppercase;letter-spacing:.04em;opacity:1;color:inherit;list-style:none!important}'
                . '.woocommerce-order-pay ul.order_details li strong{display:block;margin-top:4px;font-size:1.25em;text-transform:none;letter-spacing:0}'
                . '.woocommerce-order-pay ul.order_details li::before,.woocommerce-order-pay ul.order_details li::marker{content:none}';
        }
        if ($on_pay && $this->display_mode() === 'onsite') {
            wp_enqueue_style('receivify-live', $base . 'css/receivify-live.css', array('receivify-checkout'), RECEIVIFY_PAYMENTS_VERSION);
        }
        if ($css !== '') wp_add_inline_style($handle, $css);
        if ($on_thanks) return;

        // The picker's search box (classic checkout and order-pay page).
        wp_enqueue_script('receivify-picker', $base . 'js/receivify-picker.js', array(), RECEIVIFY_PAYMENTS_VERSION, true);
        if (!$on_pay) return;

        wp_enqueue_script('receivify-checkout', $base . 'js/receivify-checkout.js', array(), RECEIVIFY_PAYMENTS_VERSION, true);
        wp_localize_script('receivify-checkout', 'receivifyCheckoutL10n', apply_filters('receivify_checkout_strings', self::checkout_strings()));
    }

    /** The on-site checkout script's strings (also used by the admin preview). */
    public static function checkout_strings() {
        return array(
            'pending' => __('Waiting for your payment…', 'receivify-payments'),
            'confirming' => __('Payment detected — waiting for confirmations.', 'receivify-payments'),
            'partial' => __('Part of the amount has arrived. Send the rest to the same address.', 'receivify-payments'),
            'paid' => __('Payment received! Taking you to your order…', 'receivify-payments'),
            'swept' => __('Payment received! Taking you to your order…', 'receivify-payments'),
            'expired' => __('This payment window has closed.', 'receivify-payments'),
            'cancelled' => __('This payment was cancelled.', 'receivify-payments'),
            'copied' => __('Copied', 'receivify-payments'),
            /* translators: %d: number of confirmations */
            'confirmations' => __('%d confirmation(s)', 'receivify-payments'),
            /* translators: %s: a clock time, e.g. 14:32 */
            'expiresAt' => __('Expires at %s', 'receivify-payments'),
            'txSubmitted' => __('Payment sent, confirming…', 'receivify-payments'),
            // 1.6.0: "Live status"
            'txLabel' => __('Transaction', 'receivify-payments'),
            'copy' => __('Copy', 'receivify-payments'),
            'viewExplorer' => __('View on explorer', 'receivify-payments'),
            /* translators: 1: confirmations so far, 2: confirmations needed. Keep %1$d and %2$d. */
            'progressOf' => __('%1$d of %2$d confirmations', 'receivify-payments'),
            'finalising' => __('Waiting for the network to finalise', 'receivify-payments'),
        );
    }

    /**
     * The "Live status" settings for receivify-checkout.js (window.receivifyLive).
     * The developer events fire whatever these say; they need no configuration.
     */
    public function live_config($order) {
        $celebrate = (string) $this->get_option('live_celebrate', 'none');
        $messages = array();
        foreach (array('detected', 'confirming', 'paid', 'expired') as $k) {
            $messages[$k] = trim((string) $this->get_option('msg_' . $k, ''));
        }
        return array(
            'orderId' => $order ? (string) $order->get_id() : '',
            'txid' => $this->yes('live_txid'),
            'progress' => $this->yes('live_progress'),
            'celebrate' => in_array($celebrate, array('confetti', 'checkmark'), true) ? $celebrate : 'none',
            'messages' => $messages,
        );
    }

    /**
     * The inline script for the order-pay page: window.receivifyLive (settings,
     * order id). Encoded with JSON_HEX_* flags so nothing in it can end the
     * <script> element. Only added for the on-site checkout (receipt_page()).
     */
    private function live_script($order) {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $js = 'window.receivifyLive=' . wp_json_encode($this->live_config($order), $flags) . ';';
        return $js;
    }

    /* ------------------------------------------------------------- webhook */

    /** Record what the last webhook delivery looked like (Developer → Webhook health). */
    private static function record_health($result, $event = '') {
        $h = get_option(Receivify_Settings::HEALTH_OPTION, array());
        $h = is_array($h) ? $h : array();
        $h['last_received'] = time();
        $h['last_result'] = $result;
        $h['last_event'] = $event;
        if ($result === 'ok') $h['last_ok'] = time();
        else $h['last_failed'] = time();
        update_option(Receivify_Settings::HEALTH_OPTION, $h, false);
    }

    /** An order note, unless "Add an order note for each Receivify event" is off. */
    private function note($order, $message) {
        if ($this->get_option('event_notes', 'yes') !== 'no') $order->add_order_note($message);
    }

    /** The WooCommerce status chosen for an event ('' = leave it), validated against the allowed list. */
    private function status_for($event) {
        $value = (string) $this->get_option('status_' . $event, Receivify_Settings::STATUS_DEFAULTS[$event]);
        return array_key_exists($value, Receivify_Settings::status_choices($event)) ? $value : Receivify_Settings::STATUS_DEFAULTS[$event];
    }

    /**
     * A paid or shipped order is never moved back by a Receivify event:
     * WooCommerce's paid statuses (processing, completed, and any a plugin adds
     * through `woocommerce_order_is_paid_statuses`), refunded, and common
     * fulfilment statuses (filter `receivify_protected_statuses`).
     */
    private static function is_protected($order) {
        if ($order->is_paid()) return true;
        $statuses = array_merge(wc_get_is_paid_statuses(), array('completed', 'refunded'),
            (array) apply_filters('receivify_protected_statuses', array('shipped', 'delivered', 'partially-shipped', 'partial-shipped')));
        return $order->has_status($statuses);
    }

    /**
     * Move the order for a non-paid event, per the status mapping, without ever
     * downgrading a paid/shipped order. "Payment detected" and "Underpaid" only
     * move an order that is still Pending payment (1.3 behaviour).
     */
    private function apply_event_status($order, $event, $message) {
        $target = $this->status_for($event);
        $only_from_pending = in_array($event, array('confirming', 'partial'), true);
        if ($target === '' || self::is_protected($order) || $order->has_status($target) || ($only_from_pending && !$order->has_status('pending'))) {
            $this->note($order, $message);
            return;
        }
        $order->update_status($target, $message);
    }

    /**
     * Verify the signed webhook and advance the order.
     *
     * The envelope is { event, sequence, created_at, data } for EVERY family —
     * `data` is the resource. Delivery is at-least-once and can arrive out of
     * order, so we de-duplicate on (event, sequence) before touching anything.
     */
    public function handle_webhook() {
        // The RAW bytes. Never json_encode(json_decode(...)) — re-encoding
        // changes key order and escaping, and the HMAC will not match.
        $body = file_get_contents('php://input');
        $body = is_string($body) ? $body : '';
        $header = isset($_SERVER['HTTP_X_RECEIVIFY_SIGNATURE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_RECEIVIFY_SIGNATURE'])) : '';
        $header = (string) preg_replace('/[^A-Za-z0-9=,]/', '', $header);   // "t=<unix>,v1=<hex>" only
        if (!$this->verify_signature($body, $header)) {
            self::record_health('bad_signature');
            Receivify_Logger::log('warning', 'Webhook rejected: bad or missing signature.', array('bytes' => strlen($body), 'has_header' => $header !== ''));
            status_header(401);
            echo 'bad signature';
            exit;
        }

        // The raw body was only needed for the HMAC above; everything used from here on is sanitized.
        $event = Receivify_Api::sanitize_payload(json_decode($body, true));
        if (!is_array($event) || empty($event['event'])) {
            self::record_health('bad_envelope');
            status_header(400);
            echo 'bad envelope';
            exit;
        }

        $type = (string) preg_replace('/[^a-z0-9._\-]/', '', strtolower((string) $event['event']));
        if ($type === '') {
            self::record_health('bad_envelope');
            status_header(400);
            echo 'bad envelope';
            exit;
        }
        $sequence = isset($event['sequence']) ? (int) $event['sequence'] : 0;
        $data = (isset($event['data']) && is_array($event['data'])) ? $event['data'] : array();
        $order_id = isset($data['reference']) ? (int) self::order_id_from_reference((string) $data['reference']) : 0;
        $order = $order_id ? wc_get_order($order_id) : null;
        self::record_health('ok', $type);
        Receivify_Logger::log('info', 'Webhook received.', array('event' => $type, 'sequence' => $sequence, 'order' => $order_id, 'invoice' => isset($data['id']) ? (string) $data['id'] : ''));

        if ($order) {
            // Idempotency: the same (event, sequence) never applies twice.
            $seen = $order->get_meta('_receivify_seen_events');
            $seen = is_array($seen) ? $seen : array();
            $key = $type . ':' . $sequence;

            if (!in_array($key, $seen, true)) {
                $seen[] = $key;
                $order->update_meta_data('_receivify_seen_events', array_slice($seen, -50));
                $order->save();
                // 1.6.3: what was paid (locked fiat, coin, txids) onto the order first,
                // so each new transaction's note precedes the status note.
                if (strpos($type, 'invoice.') === 0 || $type === 'sweep.sent') $this->record_payment($order, $data);
                $this->apply_event($order, $type, $data);
                if (strpos($type, 'invoice.') === 0) {
                    $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : substr($type, 8);
                    // Paid, but not enough for this order (1.7.1): never announced as paid.
                    if (in_array($status, array('paid', 'swept'), true) && !$order->is_paid() && self::paid_problem($order, $data) !== '') $status = 'review';
                    /**
                     * A signed, de-duplicated webhook changed this order's payment status.
                     * Runs after the plugin has updated the order.
                     *
                     * @since 1.6.0
                     * @param WC_Order $order  The order (re-read: reflects the plugin's change).
                     * @param string   $status The invoice status: confirming, partial, paid, swept, review (paid, but not enough for this order), expired, cancelled, failed…
                     * @param array    $data   The webhook's `data` (the invoice), plus `event` (e.g. invoice.paid).
                     */
                    do_action('receivify_payment_status', wc_get_order($order->get_id()), $status, array_merge($data, array('event' => $type)));
                }
            } else {
                Receivify_Logger::log('debug', 'Duplicate webhook ignored.', array('event' => $type, 'sequence' => $sequence, 'order' => $order_id));
            }
        }

        status_header(200);   // any 2xx marks the delivery delivered
        echo 'ok';
        exit;
    }

    /**
     * Keep the payment details on the order (Receivify_Order_Payment). The
     * webhook carries them since Receivify added `payments` to it; an older
     * server's webhook does not, so read the public status once instead.
     * An event for an EARLIER attempt with no money in it never replaces the
     * current attempt's details.
     */
    private function record_payment($order, array $data) {
        $invoice_id = isset($data['id']) ? (string) $data['id'] : '';
        $current = (string) $order->get_meta('_receivify_invoice_id');
        $money = (isset($data['amount_received']) && (string) $data['amount_received'] !== '0') || !empty($data['payments']);
        if ($invoice_id === '' || ($current !== '' && $invoice_id !== $current && !$money)) return;
        $invoice = $data;
        if (!array_key_exists('payments', $data)) {
            $state = Receivify_Api::request($this->api_url(), '', 'GET', '/api/public/invoices/' . rawurlencode($invoice_id));
            if (!is_wp_error($state) && isset($state['status'])) $invoice = array_merge($data, $state);
        }
        Receivify_Order_Payment::record($order, $invoice, function ($o, $message) {
            $this->note($o, $message);
        });
    }

    /** The order total and currency an invoice was made for, by invoice id (1.7.1). */
    const TERMS_META = '_receivify_invoice_terms';

    /**
     * '' when a price in $currency covers the order's current total, else why not.
     * One cent of rounding is allowed.
     */
    private static function price_problem($order, $price, $currency) {
        $currency = strtoupper(trim((string) $currency));
        $total = $order->get_total();
        if ($currency === '' || !is_numeric($price) || !is_numeric($total)) return __('its price is unknown', 'receivify-payments');
        if ($currency !== strtoupper((string) $order->get_currency()) || round((float) $price * 100) + 1 < round((float) $total * 100)) {
            /* translators: 1: invoice price, 2: order total */
            return sprintf(__('invoice for %1$s, order total %2$s', 'receivify-payments'), $price . ' ' . $currency, $total . ' ' . $order->get_currency());
        }
        return '';
    }

    /**
     * Does this paid invoice cover the order as it is NOW? (1.7.1) The total can
     * change after an invoice was made, and the earlier link stays payable.
     * Covered: the invoice was made for this total (a store may lower the price
     * it sends with `receivify_invoice_request`), or its own locked price
     * reaches the total. Anything else, a missing price included, is not.
     */
    private static function paid_problem($order, array $invoice) {
        $id = isset($invoice['id']) ? (string) $invoice['id'] : '';
        $terms = $order->get_meta(self::TERMS_META);
        if ($id !== '' && is_array($terms) && isset($terms[$id][0], $terms[$id][1])
            && self::price_problem($order, $terms[$id][0], $terms[$id][1]) === '') return '';
        return self::price_problem($order, isset($invoice['amount_fiat']) ? $invoice['amount_fiat'] : '', isset($invoice['fiat_currency']) ? $invoice['fiat_currency'] : '');
    }

    /** A part payment: `partial_expired` status or a `partial_settlement` field. Never paid. (1.7.2) */
    private static function is_partial_payload(array $data) {
        return (isset($data['status']) && $data['status'] === 'partial_expired') || isset($data['partial_settlement']);
    }

    /**
     * Does the payload agree with a "paid" event name? (1.7.2) The same rule as
     * Receivify::isPaidEvent() in the PHP SDK: the status must be paid or swept;
     * without one, invoice.paid / invoice.swept count and sweep.sent does not.
     */
    private static function is_paid_payload($type, array $data) {
        if (self::is_partial_payload($data)) return false;
        $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : '';
        if ($status === '') return $type !== 'sweep.sent';
        return $status === 'paid' || $status === 'swept';
    }

    /** Apply one (new) webhook event to its order. */
    private function apply_event($order, $type, $data) {
        if (in_array($type, array('invoice.paid', 'invoice.swept', 'sweep.sent'), true) && !self::is_paid_payload($type, $data)) {
            if (!self::is_partial_payload($data)) return;
            $type = 'invoice.partial_expired';   // money was forwarded, but the invoice is underpaid
        }
        $invoice_id = isset($data['id']) ? (string) $data['id'] : '';
        // An event for an EARLIER attempt (its invoice expired, the
        // customer retried) must not cancel the order the new attempt is
        // paying. Money events still apply: a payment is a payment.
        $current = (string) $order->get_meta('_receivify_invoice_id');
        $superseded = $current !== '' && $invoice_id !== '' && $invoice_id !== $current;

        if (in_array($type, array('invoice.paid', 'invoice.swept', 'sweep.sent'), true)) {
            $problem = self::is_protected($order) ? '' : self::paid_problem($order, $data);
            if ($problem !== '') {
                // 1.7.1: the invoice does not cover the order as it is now. Real
                // money arrived, but it does not pay this order: a person decides.
                /* translators: 1: invoice id, 2: why it does not cover the order */
                $message = sprintf(__('Receivify: invoice %1$s was paid, but it does not cover this order (%2$s). Do not ship. Needs a human.', 'receivify-payments'), $invoice_id, $problem);
                if ($type === 'invoice.paid' && !$order->has_status('on-hold')) $order->update_status('on-hold', $message);
                else $this->note($order, $message);
            } elseif (!$order->is_paid()) {
                $order->payment_complete($invoice_id);
                /* translators: %s: event name */
                $this->note($order, sprintf(__('Receivify: payment confirmed on-chain (%s).', 'receivify-payments'), $type));
                $target = $this->status_for('paid');
                // Only ever forward: processing -> completed, never completed -> processing.
                if ($target !== '' && !$order->has_status(array($target, 'completed'))) {
                    $order->update_status($target, __('Receivify: status set by the plugin\'s status mapping.', 'receivify-payments'));
                }
            }
        } elseif ($type === 'invoice.confirming') {
            // NOT paid. Moving pending -> on-hold stops WooCommerce's
            // "hold stock" cron from auto-cancelling the order while
            // the chain confirms; payment_complete() works from on-hold.
            $this->apply_event_status($order, 'confirming', __('Receivify: payment detected, awaiting confirmations. Do not ship yet.', 'receivify-payments'));
        } elseif ($type === 'invoice.partial' || $type === 'invoice.partial_expired') {
            /* translators: 1: amount received, 2: amount expected (base units) */
            $note = sprintf(__('Receivify: underpaid — received %1$s of %2$s base units. Needs a human.', 'receivify-payments'),
                isset($data['amount_received']) ? (string) $data['amount_received'] : '?',
                isset($data['amount_expected']) ? (string) $data['amount_expected'] : '?');
            $this->apply_event_status($order, 'partial', $note);
        } elseif ($superseded) {
            /* translators: 1: invoice id, 2: what happened (expired, cancelled, failed) */
            $this->note($order, sprintf(__('Receivify: an earlier payment attempt (%1$s) %2$s — ignored, a newer attempt is active.', 'receivify-payments'), $invoice_id, substr($type, 8)));
        } elseif ($type === 'invoice.expired') {
            $this->apply_event_status($order, 'expired', __('Receivify: invoice expired unpaid.', 'receivify-payments'));
            // Cancelled by US because the current invoice expired: the order-pay
            // page may still offer "start a new payment" (payable_statuses()).
            if ($order->has_status('cancelled') && $invoice_id !== '') {
                $order->update_meta_data('_receivify_expired_unpaid', $invoice_id);
                $order->save();
            }
        } elseif ($type === 'invoice.cancelled') {
            $this->apply_event_status($order, 'cancelled', __('Receivify: invoice cancelled unpaid.', 'receivify-payments'));
        } elseif ($type === 'invoice.failed') {
            $this->apply_event_status($order, 'failed', __('Receivify: settlement failed — needs review.', 'receivify-payments'));
        }
        // `test`, `forward.*` and any event name added after this
        // plugin was written fall through untouched, by design.
    }

    /**
     * A random token for THIS install, created once and kept in an option.
     *
     * Invoice `reference` de-duplicates per Receivify account, not per shop.
     * A bare order id ("11") collides when two shops share one account, or
     * when a reinstalled shop restarts its order numbers: Receivify then
     * replays the other order's invoice or refuses with 409. Prefixing the
     * reference with this token keeps it unique to this shop.
     */
    private static function store_token() {
        $token = get_option('receivify_store_token');
        if (!is_string($token) || !preg_match('/^[a-f0-9]{10}$/', $token)) {
            $token = bin2hex(random_bytes(5));
            // add_option is a no-op if another request created it first; re-read to agree.
            add_option('receivify_store_token', $token, '', false);
            $token = get_option('receivify_store_token');
        }
        return (string) $token;
    }

    /**
     * `wc-<store token>-<order id>` for the first attempt (unchanged since
     * 1.1.0, so orders already in flight still match), then
     * `wc-<store token>-<order id>-a<n>` for attempt n.
     */
    private static function order_reference($order_id, $attempt = 1) {
        $ref = 'wc-' . self::store_token() . '-' . $order_id;
        return $attempt > 1 ? $ref . '-a' . (int) $attempt : $ref;
    }

    /**
     * The order id in a webhook's `reference`, or 0 when it belongs to another
     * shop. A bare numeric reference is an invoice created before 1.1.0.
     */
    private static function order_id_from_reference($reference) {
        if (preg_match('/^([a-z0-9]+)-([a-f0-9]{6,64})-(.+)$/', $reference, $m)) {
            if ($m[1] !== 'wc' || !hash_equals(self::store_token(), $m[2])) return 0;
            return preg_match('/^(\d+)(?:-a\d+)?$/', $m[3], $o) ? (int) $o[1] : 0;
        }
        return ctype_digit($reference) ? (int) $reference : 0;
    }

    /**
     * x-receivify-signature: t=<ts>,v1=<hmac-sha256(secret, "ts.body")>
     *
     * Tried against a LIST of secrets: a rotation keeps the previous secret
     * acceptable for a grace window, so during a rotation two are valid.
     */
    private function verify_signature($body, $header) {
        $secrets = array_filter(array(
            (string) $this->get_option('webhook_secret', ''),
            (string) $this->get_option('webhook_secret_previous', ''),
        ));
        if (!$secrets || $header === '') return false;

        $ts = '';
        $sigs = array();
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) continue;
            $k = strtolower(trim($kv[0]));
            $v = trim($kv[1]);
            if ($k === 't' && $ts === '') $ts = $v;
            if ($k === 'v1' && $v !== '') $sigs[] = strtolower($v);
        }
        if ($ts === '' || !$sigs || !ctype_digit($ts)) return false;

        // Replay window: reject a timestamp more than 5 minutes off.
        if (abs(time() - (int) $ts) > 300) return false;

        $ok = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $ts . '.' . $body, $secret);
            foreach ($sigs as $sig) {
                if (hash_equals($expected, $sig)) $ok = true;
            }
        }
        return $ok;
    }
}
