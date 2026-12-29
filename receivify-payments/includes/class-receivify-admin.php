<?php
/**
 * Admin-only pieces: the settings-screen assets, the "Test connection" /
 * "Send test webhook" / import AJAX actions, the settings export download,
 * the WooCommerce → Status section and the requirements notice.
 *
 * EVERY ACTION checks a nonce (`receivify_admin`) and the `manage_woocommerce`
 * capability before doing anything, and answers with JSON built from escaped
 * strings. Secrets are never sent back to the browser.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Admin {
    const NONCE = 'receivify_admin';

    public static function init() {
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('wp_ajax_receivify_test_connection', array(__CLASS__, 'ajax_test_connection'));
        add_action('wp_ajax_receivify_test_webhook', array(__CLASS__, 'ajax_test_webhook'));
        add_action('wp_ajax_receivify_connect_start', array(__CLASS__, 'ajax_connect_start'));
        add_action('wp_ajax_receivify_connect_verify', array(__CLASS__, 'ajax_connect_verify'));
        add_action('wp_ajax_receivify_import_settings', array(__CLASS__, 'ajax_import'));
        add_action('admin_post_receivify_export_settings', array(__CLASS__, 'export'));
        add_action('wp_ajax_receivify_refresh_payouts', array(__CLASS__, 'ajax_refresh_payouts'));
        add_action('wp_ajax_receivify_refresh_account', array(__CLASS__, 'ajax_refresh_account'));
        add_action('admin_post_receivify_preview_design', array(__CLASS__, 'preview_design'));
        add_action('admin_notices', array(__CLASS__, 'payout_notice'));
        add_action('woocommerce_system_status_report', array(__CLASS__, 'status_report'));
        add_filter('plugin_action_links_' . plugin_basename(RECEIVIFY_PAYMENTS_FILE), array(__CLASS__, 'action_links'));
    }

    /** Are we on the Receivify gateway settings screen? */
    public static function is_settings_screen() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable
        return $page === 'wc-settings' && $tab === 'checkout' && $section === 'receivify';
    }

    public static function settings_url() {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=receivify');
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::settings_url()) . '">' . esc_html__('Settings', 'receivify-payments') . '</a>');
        return $links;
    }

    public static function enqueue() {
        if (!self::is_settings_screen()) return;
        $base = plugins_url('assets/', RECEIVIFY_PAYMENTS_FILE);
        wp_enqueue_style('receivify-admin', $base . 'css/receivify-admin.css', array(), RECEIVIFY_PAYMENTS_VERSION);
        wp_enqueue_script('receivify-admin', $base . 'js/receivify-admin.js', array('jquery'), RECEIVIFY_PAYMENTS_VERSION, true);
        wp_localize_script('receivify-admin', 'receivifyAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'i18n' => array(
                /* translators: %d: number of coins selected */
                'selected' => __('%d selected', 'receivify-payments'),
                'testing' => __('Testing…', 'receivify-payments'),
                'sending' => __('Sending…', 'receivify-payments'),
                'importing' => __('Importing…', 'receivify-payments'),
                'failed' => __('Request failed. Check your connection and try again.', 'receivify-payments'),
                'confirmImport' => __('Replace the current non-secret settings with the imported ones?', 'receivify-payments'),
                'sections' => __('Sections', 'receivify-payments'),
                'storageKey' => 'receivify-settings-tab',
                'noMatch' => __('No coin matches.', 'receivify-payments'),
                'refreshing' => __('Refreshing…', 'receivify-payments'),
                'connecting' => __('Connecting…', 'receivify-payments'),
            ),
        ));
    }

    /** Nonce + capability, or a JSON error and exit. */
    private static function guard() {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('Your session expired. Reload the page and try again.', 'receivify-payments')), 403);
        }
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('You are not allowed to do this.', 'receivify-payments')), 403);
        }
    }

    /** The saved settings (what checkout actually uses — not unsaved form edits). */
    private static function saved() {
        $s = get_option(Receivify_Settings::OPTION, array());
        return is_array($s) ? $s : array();
    }

    private static function api_url($s) {
        return Receivify_Api::safe_base_url(isset($s['api_url']) ? (string) $s['api_url'] : '');
    }

    /** whsec_ followed by base64url (Receivify issues 32 characters). */
    public static function secret_format_ok($secret) {
        return (bool) preg_match('/^whsec_[A-Za-z0-9_-]{20,}$/', (string) $secret);
    }

    public static function key_format_ok($key) {
        return (bool) preg_match('/^rcv_(live|test)_[A-Za-z0-9_-]{20,}$/', (string) $key);
    }

    /** The URL Receivify must POST webhooks to. */
    public static function webhook_url() {
        return add_query_arg('wc-api', 'receivify_webhook', home_url('/'));
    }

    /**
     * "Test connection": GET /api/v1/settings with the saved key (account),
     * GET /api/v1/assets (what can settle now), and the secret's format.
     */
    public static function ajax_test_connection() {
        self::guard();
        $s = self::saved();
        $url = self::api_url($s);
        $key = isset($s['api_key']) ? (string) $s['api_key'] : '';
        $lines = array();
        $ok = true;

        if ($key === '') {
            wp_send_json_error(array('message' => __('Save an API key first.', 'receivify-payments')));
        }
        if (!self::key_format_ok($key)) {
            $lines[] = array('warn', __('The API key does not look like rcv_live_… — check it was pasted whole.', 'receivify-payments'));
        }

        $account = Receivify_Api::request($url, $key, 'GET', '/api/v1/settings');
        if (is_wp_error($account)) {
            $ok = false;
            /* translators: %s: error message from Receivify */
            $lines[] = array('error', sprintf(__('Account: %s', 'receivify-payments'), $account->get_error_message()));
        } else {
            $email = isset($account['email']) ? (string) $account['email'] : '?';
            $currency = isset($account['display_currency']) ? (string) $account['display_currency'] : '?';
            $fee = isset($account['fee_bps']) ? ((int) $account['fee_bps'] / 100) . '%' : '?';
            /* translators: 1: account email, 2: currency code, 3: fee percentage */
            $lines[] = array('ok', sprintf(__('Connected to %1$s (display currency %2$s, fee %3$s).', 'receivify-payments'), $email, $currency, $fee));
        }

        delete_transient('receivify_live_assets_' . md5($url));
        $live = Receivify_Coins::live_symbols($url);
        $enabled = Receivify_Coins::sanitize_list(isset($s['assets_enabled']) ? $s['assets_enabled'] : Receivify_Coins::DEFAULTS);
        if ($live === null) {
            $ok = false;
            $lines[] = array('error', __('Could not read the live coin list (GET /api/v1/assets).', 'receivify-payments'));
        } else {
            $offered = array();
            $hidden = array();
            foreach ($enabled as $ticker) {
                $coin = Receivify_Coins::resolve($ticker);
                if (!$coin) continue;
                if (Receivify_Coins::is_testnet($ticker) || in_array($coin[0], $live, true)) $offered[] = Receivify_Coins::label($ticker);
                else $hidden[] = Receivify_Coins::label($ticker);
            }
            /* translators: 1: number of coins, 2: comma-separated coin names */
            $lines[] = array($offered ? 'ok' : 'warn', sprintf(__('%1$d accepted coin(s) can settle now: %2$s', 'receivify-payments'), count($offered), $offered ? implode(', ', $offered) : '—'));
            if ($hidden) {
                /* translators: %s: comma-separated coin names */
                $lines[] = array('warn', sprintf(__('Hidden from customers (your account cannot settle them right now): %s', 'receivify-payments'), implode(', ', $hidden)));
            }
        }

        $secret = isset($s['webhook_secret']) ? (string) $s['webhook_secret'] : '';
        if ($secret === '') {
            $ok = false;
            $lines[] = array('error', __('No webhook secret saved: orders will never be marked paid.', 'receivify-payments'));
        } elseif (!self::secret_format_ok($secret)) {
            $ok = false;
            $lines[] = array('error', __('The webhook secret does not look like whsec_… (32 characters after the prefix).', 'receivify-payments'));
        } else {
            $lines[] = array('ok', __('Webhook secret format looks right.', 'receivify-payments'));
        }
        $prev = isset($s['webhook_secret_previous']) ? (string) $s['webhook_secret_previous'] : '';
        if ($prev !== '' && !self::secret_format_ok($prev)) {
            $lines[] = array('warn', __('The previous webhook secret does not look like whsec_….', 'receivify-payments'));
        }
        /* translators: %s: webhook URL */
        $lines[] = array('info', sprintf(__('Webhook URL to register in Receivify: %s', 'receivify-payments'), self::webhook_url()));

        Receivify_Logger::log('info', 'Test connection run.', array('ok' => $ok));
        wp_send_json_success(array('ok' => $ok, 'lines' => self::escape_lines($lines)));
    }

    /**
     * "Send test webhook": POST /api/v1/webhooks/test for this store's webhook
     * URL. Receivify only sends to an endpoint registered on the account, so
     * the URL must be added under Receivify → Webhooks first.
     */
    public static function ajax_test_webhook() {
        self::guard();
        $s = self::saved();
        $key = isset($s['api_key']) ? (string) $s['api_key'] : '';
        if ($key === '') wp_send_json_error(array('message' => __('Save an API key first.', 'receivify-payments')));

        $res = Receivify_Api::request(self::api_url($s), $key, 'POST', '/api/v1/webhooks/test', array('url' => self::webhook_url()));
        $lines = array();
        if (is_wp_error($res)) {
            $lines[] = array('error', $res->get_error_code() === 'no_target'
                /* translators: %s: webhook URL */
                ? sprintf(__('Register %s as a webhook endpoint in Receivify first, then try again.', 'receivify-payments'), self::webhook_url())
                : $res->get_error_message());
            wp_send_json_success(array('ok' => false, 'lines' => self::escape_lines($lines)));
        }
        $results = isset($res['results']) && is_array($res['results']) ? $res['results'] : array();
        $delivered = false;
        foreach ($results as $r) {
            $status = isset($r['status']) && $r['status'] !== null ? (int) $r['status'] : 0;
            if (!empty($r['ok'])) {
                $delivered = true;
                /* translators: %d: HTTP status */
                $lines[] = array('ok', sprintf(__('Delivered: your store answered HTTP %d.', 'receivify-payments'), $status));
            } elseif ($status === 401) {
                $lines[] = array('error', __('Your store answered 401 (bad signature): the saved webhook secret does not match the account\'s, or the server clock is more than 5 minutes off.', 'receivify-payments'));
            } else {
                $why = $status ? 'HTTP ' . $status : (isset($r['error']) ? (string) $r['error'] : '?');
                /* translators: %s: HTTP status or error */
                $lines[] = array('error', sprintf(__('Not delivered: %s.', 'receivify-payments'), $why));
            }
        }
        if (!$results) $lines[] = array('warn', __('Receivify sent nothing.', 'receivify-payments'));
        wp_send_json_success(array('ok' => $delivered, 'lines' => self::escape_lines($lines)));
    }

    /** The transient holding this admin's Connect attempt (email + challenge, never a secret). */
    private static function connect_slot() {
        return 'receivify_connect_' . get_current_user_id();
    }

    /** Receivify's address for Connect: https only, because the answer carries the secrets. '' when not https. */
    private static function connect_url($s) {
        $url = self::api_url($s);
        return strpos($url, 'https://') === 0 ? $url : '';
    }

    /**
     * "Connect" step 1 (1.7.0): Receivify emails a one-time code to the
     * address. The same answer for any address; nothing secret comes back.
     */
    public static function ajax_connect_start() {
        self::guard();
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        if ($email === '' || !is_email($email)) wp_send_json_error(array('message' => __('Enter the email address of your Receivify account.', 'receivify-payments')));
        $url = self::connect_url(self::saved());
        if ($url === '') wp_send_json_error(array('message' => __('Connect needs an https Receivify address (More options → Receivify address).', 'receivify-payments')));

        $res = Receivify_Api::request($url, '', 'POST', '/api/v1/plugin-connect', array(
            'action' => 'start',
            'email' => $email,
            'store_url' => home_url('/'),
            'platform' => 'woocommerce',
            'locale' => strtolower(substr((string) get_user_locale(), 0, 2)),
        ));
        if (is_wp_error($res) || empty($res['challenge'])) {
            wp_send_json_error(array('message' => esc_html(is_wp_error($res) ? $res->get_error_message() : __('Unreadable response from Receivify.', 'receivify-payments'))));
        }
        set_transient(self::connect_slot(), array('email' => $email, 'challenge' => (string) $res['challenge']), 15 * MINUTE_IN_SECONDS);
        wp_send_json_success(array('lines' => self::escape_lines(array(array('info',
            /* translators: %s: email address */
            sprintf(__('If %s has a Receivify account, a 6-digit code is on its way. Enter it below (it expires in 10 minutes).', 'receivify-payments'), $email))))));
    }

    /**
     * "Connect" step 2: the code (and a two-factor code when the account has
     * 2FA). On success Receivify answers ONCE with a new API key for this store
     * and the account's webhook secret; both are saved straight into the
     * gateway settings and never sent to the browser.
     */
    public static function ajax_connect_verify() {
        self::guard();
        $slot = get_transient(self::connect_slot());
        if (!is_array($slot) || empty($slot['email']) || empty($slot['challenge'])) {
            wp_send_json_error(array('message' => __('That attempt expired. Click Connect again.', 'receivify-payments')));
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $code = isset($_POST['code']) ? preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_POST['code']))) : '';
        $totp = isset($_POST['totp']) ? preg_replace('/[^0-9A-Za-z-]/', '', sanitize_text_field(wp_unslash($_POST['totp']))) : '';
        // phpcs:enable
        if (strlen($code) !== 6) wp_send_json_error(array('message' => __('Enter the 6-digit code from the email.', 'receivify-payments')));
        $s = self::saved();
        $url = self::connect_url($s);
        if ($url === '') wp_send_json_error(array('message' => __('Connect needs an https Receivify address (More options → Receivify address).', 'receivify-payments')));

        $body = array('action' => 'verify', 'email' => $slot['email'], 'challenge' => $slot['challenge'], 'code' => $code, 'store_url' => home_url('/'), 'platform' => 'woocommerce');
        if ($totp !== '') $body[strlen($totp) > 8 ? 'recovery_code' : 'totp'] = $totp;
        $res = Receivify_Api::request($url, '', 'POST', '/api/v1/plugin-connect', $body);
        if (is_wp_error($res)) {
            if ($res->get_error_code() === 'totp_required') {
                wp_send_json_success(array('totp' => true, 'lines' => self::escape_lines(array(array('warn', __('This account uses two-factor sign-in: also enter a code from your authenticator app.', 'receivify-payments'))))));
            }
            wp_send_json_error(array('message' => esc_html($res->get_error_message())));
        }
        $key = isset($res['api_key']) ? (string) $res['api_key'] : '';
        $secret = isset($res['webhook_secret']) ? (string) $res['webhook_secret'] : '';
        if (!self::key_format_ok($key) || !self::secret_format_ok($secret)) {
            wp_send_json_error(array('message' => __('Unreadable response from Receivify.', 'receivify-payments')));
        }

        $old_secret = isset($s['webhook_secret']) ? (string) $s['webhook_secret'] : '';
        $s['api_key'] = $key;
        $s['webhook_secret'] = $secret;
        // A different secret was in use: keep it as the previous one so updates already under way still verify.
        if ($old_secret !== '' && $old_secret !== $secret) $s['webhook_secret_previous'] = $old_secret;
        update_option(Receivify_Settings::OPTION, $s);
        delete_transient(self::connect_slot());
        Receivify_Coins::reset();
        Receivify_Payouts::state(true);
        Receivify_Logger::log('info', 'Connected with email code.', array('key_prefix' => isset($res['key_prefix']) ? (string) $res['key_prefix'] : ''));

        $email = isset($res['email']) ? (string) $res['email'] : (string) $slot['email'];
        wp_send_json_success(array('done' => true, 'lines' => self::escape_lines(array(
            /* translators: %s: account email */
            array('ok', sprintf(__('Connected to %s. The API key and webhook secret are saved. Reloading…', 'receivify-payments'), $email)),
        ))));
    }

    /** "Refresh" on the Payout addresses panel: re-read now (the page then reloads). */
    public static function ajax_refresh_payouts() {
        self::guard();
        $st = Receivify_Payouts::state(true);
        wp_send_json_success(array('ok' => $st['error'] === '', 'message' => esc_html($st['error'])));
    }

    /** "Refresh" on the account panel: re-read GET /api/v1/account now (the screen then reloads). */
    public static function ajax_refresh_account() {
        self::guard();
        Receivify_Account::get(true);
        wp_send_json_success();
    }

    /**
     * Admin notice: Receivify is enabled but none of the accepted coins has a
     * payout address, so the gateway is hidden at checkout. Shown to shop
     * managers on the dashboard, the plugins screen and WooCommerce screens;
     * reads the stored state only (no request) except on the settings screen.
     */
    public static function payout_notice() {
        if (!current_user_can('manage_woocommerce')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = $screen ? (string) $screen->id : '';
        // Only on the plugin's own settings page and the Plugins screen: never the main dashboard or other admin pages.
        if (!self::is_settings_screen() && $id !== 'plugins') return;
        $s = self::saved();
        if (!isset($s['enabled']) || $s['enabled'] !== 'yes' || empty($s['api_key'])) return;
        $gateway = self::gateway();
        if (!$gateway || $gateway->has_payout_ready_coin(self::is_settings_screen())) return;
        $st = Receivify_Payouts::stored();
        echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__('Receivify is hidden at checkout.', 'receivify-payments') . '</strong> ';
        echo esc_html__('Customers cannot pay because none of your accepted coins has a payout address. To fix it: add a payout address for at least one coin in your Receivify dashboard (for safety it cannot be changed from the store), then click Refresh in Receivify settings → Connection → "Where your money goes".', 'receivify-payments');
        echo '</p><p>';
        if ($st['dashboard_url'] !== '') {
            echo '<a class="button button-primary" href="' . esc_url($st['dashboard_url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open the Receivify dashboard', 'receivify-payments') . '</a> ';
        }
        echo '<a class="button" href="' . esc_url(self::settings_url() . '#woocommerce_receivify_payouts') . '">' . esc_html__('Open Receivify settings', 'receivify-payments') . '</a></p></div>';
    }

    /**
     * "Preview" for a payment page design: the real template, rendered with the
     * SAVED appearance settings and DUMMY invoice data, in a bare page. Admin
     * only (manage_woocommerce + nonce); it never calls the Receivify API (the
     * status URL is empty, so the script does not poll; the QR is a bundled
     * sample image). A toolbar switches the shown state.
     */
    public static function preview_design() {
        if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You are not allowed to do this.', 'receivify-payments'), '', array('response' => 403));
        check_admin_referer('receivify_preview_design');
        $gateway = self::gateway();
        if (!$gateway) wp_die(esc_html__('The Receivify gateway is not loaded.', 'receivify-payments'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
        $slug = Receivify_Designs::sanitize(isset($_GET['design']) ? sanitize_key(wp_unslash($_GET['design'])) : '');

        $ticker = 'usdt_tron';
        $invoice = array(
            'id' => '00000000-0000-4000-8000-000000000000',
            'status' => 'pending',
            'asset' => 'usdt',
            'chain' => 'tron',
            'amount_decimal' => '49.900000',
            'decimals' => 6,
            'address' => 'TXYZsampleAddressDoNotPay1234567890',
            'payment_uri' => null,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 29 * 60 + 41),
        );
        $order = new WC_Order();
        $order->set_currency(get_woocommerce_currency());
        $money = function ($n) {
            return html_entity_decode(wp_strip_all_tags(wc_price($n)), ENT_QUOTES, 'UTF-8');
        };
        $args = $gateway->checkout_args($order, $invoice, $ticker, array(
            'design' => $slug,
            'preview' => true,
            'status_url' => '',
            'thankyou_url' => '',
            'qr_url' => plugins_url('assets/designs/sample-qr.svg', RECEIVIFY_PAYMENTS_FILE),
            'retry_url' => '#',
            'change_coin_url' => '#',
            'wallet_url' => '',
            'explorer_url' => '#',
            'summary' => array(
                'number' => '1042',
                'date' => wc_format_datetime(new WC_DateTime()),
                'items' => array(
                    array('name' => __('Sample product', 'receivify-payments'), 'qty' => 1, 'total' => $money(39.90)),
                    array('name' => __('Another sample', 'receivify-payments'), 'qty' => 2, 'total' => $money(10.00)),
                ),
                'shipping' => '',
                'tax' => '',
                'total' => $money(49.90),
                'store' => get_bloginfo('name'),
            ),
        ));
        $look = $gateway->appearance();
        $base = plugins_url('assets/', RECEIVIFY_PAYMENTS_FILE);
        $designs = Receivify_Designs::all();
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex');
        ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php
/* translators: %s: design name */
echo esc_html(sprintf(__('Preview: %s', 'receivify-payments'), $designs[$slug][0]));
?></title>
<?php
wp_register_style('receivify-preview-checkout', $base . 'css/receivify-checkout.css', array(), RECEIVIFY_PAYMENTS_VERSION);
$receivify_style_deps = array('receivify-preview-checkout');
if (Receivify_Designs::style_url($slug) !== '') {
    wp_register_style('receivify-preview-design', Receivify_Designs::style_url($slug), array('receivify-preview-checkout'), RECEIVIFY_PAYMENTS_VERSION);
    $receivify_style_deps[] = 'receivify-preview-design';
}
wp_register_style('receivify-preview-live', $base . 'css/receivify-live.css', $receivify_style_deps, RECEIVIFY_PAYMENTS_VERSION);
wp_print_styles('receivify-preview-live');
?>
<style>
body { margin: 0; background: #f4f4f5; color: #18181b; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
.rp-bar { position: sticky; top: 0; z-index: 10; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; padding: 10px 16px; background: #fff; border-bottom: 1px solid #e4e4e7; font-size: 13px; }
.rp-bar strong { font-weight: 600; }
.rp-bar button, .rp-bar a { font: inherit; padding: 4px 10px; border: 1px solid #e4e4e7; border-radius: 6px; background: #fff; color: inherit; text-decoration: none; cursor: pointer; }
.rp-bar [aria-current="page"], .rp-bar button[aria-pressed="true"] { background: #18181b; border-color: #18181b; color: #fff; }
.rp-bar .rp-note { color: #71717a; }
.rp-bar .rp-label { flex-basis: 100%; }
.rp-page { max-width: 760px; margin: 32px auto; padding: 0 16px; }
<?php echo Receivify_Appearance::inline_css($look); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validated and scoped CSS. ?>
</style>
</head>
<body>
<div class="rp-bar" role="toolbar" aria-label="<?php esc_attr_e('Preview controls', 'receivify-payments'); ?>">
    <strong class="rp-label"><?php esc_html_e('Preview (your theme\'s header and footer will surround this on the real page)', 'receivify-payments'); ?></strong>
    <strong><?php esc_html_e('Design', 'receivify-payments'); ?></strong>
    <?php foreach ($designs as $s => $info) : ?>
        <a href="<?php echo esc_url(Receivify_Designs::preview_url($s)); ?>"<?php echo $s === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html($info[0]); ?></a>
    <?php endforeach; ?>
    <strong><?php esc_html_e('State', 'receivify-payments'); ?></strong>
    <?php foreach (array('pending' => __('Waiting', 'receivify-payments'), 'submitted' => __('Wallet sent', 'receivify-payments'), 'confirming' => __('Confirming', 'receivify-payments'), 'paid' => __('Paid', 'receivify-payments'), 'expired' => __('Expired', 'receivify-payments')) as $state => $label) : ?>
        <button type="button" data-rp-state="<?php echo esc_attr($state); ?>"><?php echo esc_html($label); ?></button>
    <?php endforeach; ?>
    <span class="rp-note"><?php esc_html_e('Sample data only. Nothing is sent to Receivify; do not pay the sample address.', 'receivify-payments'); ?></span>
</div>
<main class="rp-page">
    <div class="<?php echo esc_attr(Receivify_Appearance::scope_classes($look)); ?>">
        <?php wc_get_template(Receivify_Designs::template($slug), $args, '', plugin_dir_path(RECEIVIFY_PAYMENTS_FILE) . 'templates/'); ?>
    </div>
</main>
<?php
wp_register_script('receivify-preview-checkout', $base . 'js/receivify-checkout.js', array(), RECEIVIFY_PAYMENTS_VERSION, true);
wp_add_inline_script('receivify-preview-checkout', 'window.receivifyCheckoutL10n = ' . wp_json_encode(WC_Gateway_Receivify::checkout_strings()) . ';' . "\n"
    // The "Live status" options, so the preview shows them. Never the merchant's custom JavaScript.
    . 'window.receivifyLive = ' . wp_json_encode($gateway->live_config(null), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
wp_add_inline_script('receivify-preview-checkout', <<<'RECEIVIFYJS'
(function () {
  var root = document.querySelector('[data-receivify-root]');
  var btns = document.querySelectorAll('[data-rp-state]');
  function reset() {
    root.removeAttribute('data-wallet');
    var pay = root.querySelector('[data-receivify-pay]'), exp = root.querySelector('[data-receivify-expired]'), paid = root.querySelector('[data-receivify-paid]');
    if (pay) pay.hidden = false; if (exp) exp.hidden = true; if (paid) paid.hidden = true;
  }
  for (var i = 0; i < btns.length; i++) {
    btns[i].addEventListener('click', function (e) {
      var s = e.currentTarget.getAttribute('data-rp-state');
      for (var j = 0; j < btns.length; j++) btns[j].setAttribute('aria-pressed', btns[j] === e.currentTarget ? 'true' : 'false');
      if (!root || !root.receivifySetStatus) return;
      reset();
      root.receivifySetStatus(s);
    });
  }
})();
RECEIVIFYJS
);
wp_print_scripts('receivify-preview-checkout');
?>
</body>
</html>
        <?php
        exit;
    }

    /** [[level, text]] -> escaped, for the browser. */
    private static function escape_lines($lines) {
        $out = array();
        foreach ($lines as $l) $out[] = array('level' => sanitize_key($l[0]), 'text' => esc_html($l[1]));
        return $out;
    }

    /** Download the non-secret settings as JSON (admin-post.php, nonce + capability). */
    public static function export() {
        if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You are not allowed to do this.', 'receivify-payments'), '', array('response' => 403));
        check_admin_referer(self::NONCE);
        $json = wp_json_encode(Receivify_Settings::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="receivify-settings-' . gmdate('Y-m-d') . '.json"');
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, not HTML.
        exit;
    }

    /**
     * Import settings from an export. Every value goes through the gateway's own
     * field validation (exactly as if typed into the form); unknown keys and the
     * secrets are ignored, and the saved secrets are kept.
     */
    public static function ajax_import() {
        self::guard();
        $raw = isset($_POST['json']) ? wp_unslash($_POST['json']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); decoded and validated per field below.
        $doc = Receivify_Api::sanitize_payload(json_decode((string) $raw, true), true);
        if (!is_array($doc)) wp_send_json_error(array('message' => __('That is not valid JSON.', 'receivify-payments')));
        $incoming = isset($doc['settings']) && is_array($doc['settings']) ? $doc['settings'] : $doc;
        // A 1.5.0 export: "Show a Back to store button only" is now a delay of 0 seconds.
        if (isset($incoming['return_mode']) && $incoming['return_mode'] === 'button') $incoming['return_delay'] = '0';

        $gateway = self::gateway();
        if (!$gateway) wp_send_json_error(array('message' => __('The Receivify gateway is not loaded.', 'receivify-payments')));

        $current = self::saved();
        $post = array();
        $fields = $gateway->get_form_fields();
        foreach ($fields as $key => $field) {
            $type = isset($field['type']) ? $field['type'] : 'text';
            if (in_array($type, Receivify_Settings::NO_VALUE_TYPES, true) || in_array($key, Receivify_Settings::SECRET_KEYS, true)) continue;
            if (!array_key_exists($key, $incoming)) continue;
            $value = $incoming[$key];
            if ($type === 'checkbox') {
                if ($value === 'yes' || $value === true) $post[$gateway->get_field_key($key)] = '1';
            } elseif (is_array($value)) {
                $post[$gateway->get_field_key($key)] = array_map('strval', array_filter($value, 'is_scalar'));
            } elseif (is_scalar($value)) {
                $post[$gateway->get_field_key($key)] = (string) $value;
            }
        }
        $count = 0;
        foreach ($fields as $key => $field) {
            $type = isset($field['type']) ? $field['type'] : 'text';
            if (in_array($type, Receivify_Settings::NO_VALUE_TYPES, true) || in_array($key, Receivify_Settings::SECRET_KEYS, true)) continue;
            if (!array_key_exists($key, $incoming)) continue;
            // get_field_value() runs validate_{type}_field(), the same as the form.
            $current[$key] = $gateway->get_field_value($key, $field, $post);
            $count++;
        }
        Receivify_Settings::sync_return_mode($current);
        update_option(Receivify_Settings::OPTION, $current);
        Receivify_Coins::reset();
        Receivify_Logger::log('info', 'Settings imported.', array('fields' => $count));
        /* translators: %d: number of settings */
        wp_send_json_success(array('message' => esc_html(sprintf(__('%d settings imported. Reloading…', 'receivify-payments'), $count))));
    }

    /** The gateway instance, or null. */
    public static function gateway() {
        if (!function_exists('WC') || !WC()->payment_gateways()) return null;
        $all = WC()->payment_gateways()->payment_gateways();
        return isset($all['receivify']) ? $all['receivify'] : null;
    }

    /** "N of M accepted coins" from the stored payout state (no request). */
    private static function payout_summary() {
        $gateway = self::gateway();
        if (!$gateway) return '—';
        $ready = Receivify_Payouts::ready_symbols(false);
        if ($ready === null) return __('Not reported by this Receivify version', 'receivify-payments');
        $tickers = $gateway->configured_tickers();
        $n = 0;
        foreach ($tickers as $t) if (Receivify_Payouts::ticker_ready($t, $ready)) $n++;
        return $n . ' / ' . count($tickers);
    }

    /** WooCommerce → Status → System status: a "Receivify" table. */
    public static function status_report() {
        $s = self::saved();
        $health = get_option(Receivify_Settings::HEALTH_OPTION, array());
        $health = is_array($health) ? $health : array();
        $yes = __('Yes', 'receivify-payments');
        $no = __('No', 'receivify-payments');
        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $secret = isset($s['webhook_secret']) ? (string) $s['webhook_secret'] : '';
        $rows = array(
            __('Plugin version', 'receivify-payments') => RECEIVIFY_PAYMENTS_VERSION,
            __('Settings version', 'receivify-payments') => (string) get_option(Receivify_Settings::VERSION_OPTION, '—'),
            __('Enabled', 'receivify-payments') => isset($s['enabled']) && $s['enabled'] === 'yes' ? $yes : $no,
            __('API URL', 'receivify-payments') => self::api_url($s),
            __('API key saved', 'receivify-payments') => !empty($s['api_key']) ? $yes : $no,
            __('Webhook secret', 'receivify-payments') => $secret === '' ? $no : (self::secret_format_ok($secret) ? __('Saved, format OK', 'receivify-payments') : __('Saved, format WRONG', 'receivify-payments')),
            __('Webhook URL', 'receivify-payments') => self::webhook_url(),
            __('Last webhook received', 'receivify-payments') => !empty($health['last_received']) ? gmdate('Y-m-d H:i:s', (int) $health['last_received']) . ' UTC' : __('Never', 'receivify-payments'),
            __('Last webhook result', 'receivify-payments') => !empty($health['last_result']) ? (string) $health['last_result'] : '—',
            __('Checkout display', 'receivify-payments') => isset($s['display_mode']) ? (string) $s['display_mode'] : 'redirect',
            __('Payment page design', 'receivify-payments') => Receivify_Designs::sanitize(isset($s['checkout_design']) ? $s['checkout_design'] : ''),
            __('Return after payment', 'receivify-payments') => isset($s['return_mode']) && $s['return_mode'] === 'button' ? __('Button only', 'receivify-payments') : sprintf('%ds', WC_Gateway_Receivify::clamp_delay(isset($s['return_delay']) ? $s['return_delay'] : '3')),
            __('Payout-ready coins', 'receivify-payments') => self::payout_summary(),
            __('Accepted coins', 'receivify-payments') => (string) count(Receivify_Coins::sanitize_list(isset($s['assets_enabled']) ? $s['assets_enabled'] : Receivify_Coins::DEFAULTS)),
            __('Sandbox (testnet coins)', 'receivify-payments') => isset($s['sandbox']) && $s['sandbox'] === 'yes' ? $yes : $no,
            __('Debug log', 'receivify-payments') => isset($s['debug']) && $s['debug'] === 'yes' ? $yes : $no,
            __('HPOS (custom order tables) in use', 'receivify-payments') => $hpos ? $yes : $no,
            __('Store token', 'receivify-payments') => get_option('receivify_store_token') ? $yes : $no,
        );
        ?>
        <table class="wc_status_table widefat" cellspacing="0">
            <thead><tr><th colspan="3" data-export-label="Receivify"><h2><?php esc_html_e('Receivify', 'receivify-payments'); ?></h2></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $label => $value) : ?>
                <tr>
                    <td data-export-label="<?php echo esc_attr($label); ?>"><?php echo esc_html($label); ?>:</td>
                    <td class="help">&nbsp;</td>
                    <td><?php echo esc_html($value); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
