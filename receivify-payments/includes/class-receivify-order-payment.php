<?php
/**
 * "Receivify payment" on the order (1.6.3).
 *
 * What was paid, kept ON THE ORDER (meta `_receivify_payment`) so the order
 * screens never call the API to show it:
 *   - the order total in the order currency, LOCKED when the invoice was
 *     created (the invoice's own fiat amount, never a live conversion);
 *   - the crypto amount, symbol and network ("25.123 USDC on Base");
 *   - every incoming transaction (partial payments and top-ups add more), each
 *     shortened with a Copy button and linked to the explorer URL Receivify
 *     returns for that chain (http/https only);
 *   - confirmations, status, paid time, and an honest under/overpaid line.
 *
 * Written from the signed webhook (WC_Gateway_Receivify::apply_event()), from
 * the invoice when it is created, and refreshed from the public status
 * endpoint at most once a minute while a payment is still open (the on-site
 * checkout and the thank-you page). Merging is idempotent: a repeated webhook
 * changes nothing and adds no note; each NEW transaction gets exactly one note.
 *
 * Shown in: the admin order screen (meta box, HPOS and legacy), the customer's
 * thank-you page and My account → Orders → View (after the order table).
 * Template-free on purpose: everything is escaped here, in one place.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Order_Payment {
    /** The stored details (array, see normalize()). */
    const META = '_receivify_payment';

    /** Txids that already have an order note (idempotency across webhooks and polls). */
    const NOTED_META = '_receivify_noted_txids';

    /** The last read of the public status: { invoice, at, status } (the refresh throttle). */
    const REFRESHED_META = '_receivify_payment_refreshed';

    /** Seconds between two refreshes from the API while a payment is open. */
    const REFRESH_AFTER = 60;

    const PAID_STATUSES = array('paid', 'swept');
    const FINAL_STATUSES = array('paid', 'swept', 'expired', 'cancelled', 'failed');

    /** Display names for chain ids and single-network coins. */
    const NETWORK_NAMES = array(
        'ethereum' => 'Ethereum', 'base' => 'Base', 'bsc' => 'BNB Chain', 'polygon' => 'Polygon',
        'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism', 'avalanche' => 'Avalanche', 'linea' => 'Linea',
        'berachain' => 'Berachain', 'solana' => 'Solana', 'tron' => 'Tron',
        'sepolia' => 'Sepolia testnet', 'base-sepolia' => 'Base Sepolia testnet', 'polygon-amoy' => 'Polygon Amoy testnet',
        'bsc-testnet' => 'BNB Chain testnet', 'arbitrum-sepolia' => 'Arbitrum Sepolia testnet',
        'optimism-sepolia' => 'Optimism Sepolia testnet', 'avalanche-fuji' => 'Avalanche Fuji testnet',
        'linea-sepolia' => 'Linea Sepolia testnet', 'berachain-bepolia' => 'Berachain Bepolia testnet',
        'btc' => 'Bitcoin', 'ltc' => 'Litecoin', 'doge' => 'Dogecoin', 'bch' => 'Bitcoin Cash',
        'zec' => 'Zcash', 'xmr' => 'Monero',
    );

    public static function init() {
        add_action('add_meta_boxes', array(__CLASS__, 'add_meta_box'), 10, 2);
        add_action('woocommerce_order_details_after_order_table', array(__CLASS__, 'customer_panel'), 20);
    }

    /* ------------------------------------------------------------ storage */

    /** The stored details, or null. */
    public static function get($order) {
        $d = $order ? $order->get_meta(self::META) : null;
        return is_array($d) && isset($d['v']) ? $d : null;
    }

    /**
     * Merge an invoice payload (webhook `data`, public status or the v1
     * invoice) into the order, save when something changed, and add one order
     * note per transaction not noted before.
     *
     * @param WC_Order      $order
     * @param array         $invoice
     * @param callable|null $note    function ($order, $message): how to add a note (the gateway honours "Order notes")
     * @return array the stored details
     */
    public static function record($order, array $invoice, $note = null) {
        $before = self::get($order);
        $after = self::normalize($invoice, $before);
        if (self::changed($before, $after)) {
            $order->update_meta_data(self::META, $after);
            $order->save();
        }
        self::note_new_payments($order, $after, $note);
        return $after;
    }

    /**
     * Refresh from GET /api/public/invoices/{id} when the payment is still
     * open and the stored copy is older than a minute (or missing). Never on a
     * finished payment, so a paid order's pages cost no API call.
     */
    public static function maybe_refresh($order, $note = null) {
        if (!$order || $order->get_payment_method() !== 'receivify') return self::get($order);
        $d = self::get($order);
        $id = (string) $order->get_meta('_receivify_invoice_id');
        if ($id === '' && $d) $id = (string) $d['invoice_id'];
        if ($id === '') return $d;
        $last = $order->get_meta(self::REFRESHED_META);
        $last = is_array($last) && isset($last['invoice'], $last['at'], $last['status']) && $last['invoice'] === $id ? $last : null;
        // Finished: a final status, every confirmation in, and the txids known
        // (or a read after it finished found none — an account-chain balance credit).
        $final = $d && $d['invoice_id'] === $id && in_array($d['status'], self::FINAL_STATUSES, true)
            && (!in_array($d['status'], self::PAID_STATUSES, true) || self::all_confirmed($d))
            && (!empty($d['payments']) || ($last && in_array($last['status'], self::FINAL_STATUSES, true)));
        if ($final) return $d;
        if ($last && (time() - (int) $last['at']) < self::REFRESH_AFTER) return $d;
        $state = Receivify_Api::request(self::api_url(), '', 'GET', '/api/public/invoices/' . rawurlencode($id));
        $order->update_meta_data(self::REFRESHED_META, array(
            'invoice' => $id,
            'at' => time(),
            'status' => (!is_wp_error($state) && isset($state['status'])) ? (string) $state['status'] : '',
        ));
        $order->save();
        if (is_wp_error($state) || !isset($state['status'])) return $d;
        return self::record($order, $state, $note);
    }

    private static function api_url() {
        $settings = get_option('woocommerce_receivify_settings', array());
        return Receivify_Api::safe_base_url(is_array($settings) && !empty($settings['api_url']) ? (string) $settings['api_url'] : '');
    }

    /** Every payment has the confirmations it needs (or the chain settles by finality). */
    private static function all_confirmed($d) {
        $req = isset($d['confirmations_required']) && is_int($d['confirmations_required']) ? $d['confirmations_required'] : null;
        if ($req === null) return true;
        foreach ($d['payments'] as $p) {
            if ($p['confirmations'] === null || $p['confirmations'] < $req) return false;
        }
        return true;
    }

    private static function changed($before, $after) {
        if (!is_array($before)) return true;
        unset($before['updated_at'], $after['updated_at']);
        return $before != $after;
    }

    /** One note per new txid, ever: the noted list lives on the order. */
    private static function note_new_payments($order, array $d, $note) {
        if (empty($d['payments'])) return;
        $noted = $order->get_meta(self::NOTED_META);
        $noted = is_array($noted) ? $noted : array();
        $fresh = array();
        foreach ($d['payments'] as $p) {
            if (!in_array($p['txid'], $noted, true)) $fresh[] = $p;
        }
        if (!$fresh) return;
        foreach ($fresh as $p) $noted[] = $p['txid'];
        // Claim first, so a concurrent request cannot note the same txid twice.
        $order->update_meta_data(self::NOTED_META, array_slice($noted, -50));
        $order->save();
        foreach ($fresh as $p) {
            $amount = self::amount_text($d, $p);
            $message = sprintf(
                /* translators: 1: transaction id, 2: amount and coin, e.g. "25.123 USDC", 3: network, e.g. "Base" */
                __('Receivify: payment transaction %1$s (%2$s on %3$s).', 'receivify-payments'),
                $p['txid'],
                $amount !== '' ? $amount : $d['symbol'],
                $d['network'] !== '' ? $d['network'] : $d['symbol']
            );
            if ($p['explorer_url'] !== '') {
                $message .= ' <a href="' . esc_url($p['explorer_url'], array('http', 'https')) . '" target="_blank" rel="noopener noreferrer">'
                    . esc_html__('View on the block explorer', 'receivify-payments') . '</a>';
            }
            if (is_callable($note)) call_user_func($note, $order, $message);
            else $order->add_order_note($message);
        }
    }

    /* ---------------------------------------------------------- normalise */

    /**
     * Invoice payload + what was stored before -> the stored details. Same
     * rules as the PHP SDK's Receivify::orderPayment(): txids accumulate,
     * confirmations only grow, a paid invoice never reads unpaid after a late
     * event, and a newer payment attempt replaces the old one only when it
     * carries money or the old one had none. Amounts are compared as exact
     * base-unit strings, never floats.
     */
    public static function normalize(array $invoice, $previous = null) {
        $prev = (is_array($previous) && isset($previous['v'])) ? $previous : null;
        $str = function ($key) use ($invoice) {
            return isset($invoice[$key]) && is_scalar($invoice[$key]) ? trim((string) $invoice[$key]) : '';
        };
        $id = $str('id');
        if ($prev !== null && $id !== '' && $prev['invoice_id'] !== '' && $prev['invoice_id'] !== $id) {
            $new_money = self::cmp(self::digits($str('amount_received')), '0') > 0 || !empty($invoice['payments']);
            $old_money = self::cmp((string) $prev['amount_received'], '0') > 0;
            if (!$new_money && $old_money) return $prev;
            $prev = null;
        }
        $old = function ($key, $default = '') use ($prev) {
            return ($prev !== null && array_key_exists($key, $prev)) ? $prev[$key] : $default;
        };

        $asset = strtolower($str('asset') !== '' ? $str('asset') : (string) $old('asset'));
        $chain = array_key_exists('chain', $invoice) ? strtolower($str('chain')) : (string) $old('chain');
        $decimals = isset($invoice['decimals']) && is_numeric($invoice['decimals']) ? (int) $invoice['decimals']
            : (is_int($old('decimals', null)) ? $old('decimals', null) : null);

        $status = strtolower($str('status'));
        $prev_status = (string) $old('status');
        if ($status === '' || (in_array($prev_status, self::PAID_STATUSES, true) && !in_array($status, self::PAID_STATUSES, true))) {
            $status = $prev_status;
        }

        $expected = self::digits($str('amount_expected'));
        if ($expected === '') $expected = (string) $old('amount_expected');
        $received = self::digits($str('amount_received'));
        $prev_received = (string) $old('amount_received');
        $stale = $prev_received !== '' && ($received === '' || self::cmp($prev_received, $received) > 0);
        if ($stale) $received = $prev_received;

        $fv = isset($invoice['fiat_value']) && is_array($invoice['fiat_value']) ? $invoice['fiat_value'] : array();
        $fv_str = function ($key) use ($fv) {
            return isset($fv[$key]) && is_scalar($fv[$key]) ? trim((string) $fv[$key]) : '';
        };
        $fiat = self::decimal($str('amount_fiat'));
        if ($fiat === '') $fiat = self::decimal($fv_str('expected'));
        $currency = strtoupper($str('fiat_currency') !== '' ? $str('fiat_currency') : $fv_str('currency'));
        if ($fiat === '' || !preg_match('/^[A-Z]{3}$/', $currency)) {
            $fiat = (string) $old('fiat_amount');
            $currency = (string) $old('fiat_currency');
        }
        $fiat_received = $stale ? '' : self::decimal($fv_str('received'));
        if ($fiat_received === '') $fiat_received = (string) $old('fiat_received');

        $required = array_key_exists('confirmations_required', $invoice)
            ? (is_numeric($invoice['confirmations_required']) ? (int) $invoice['confirmations_required'] : null)
            : $old('confirmations_required', null);

        $by_txid = array();
        $incoming = isset($invoice['payments']) && is_array($invoice['payments']) ? $invoice['payments'] : array();
        foreach (array_merge((array) $old('payments', array()), $incoming) as $p) {
            if (!is_array($p) || !isset($p['txid']) || !is_string($p['txid'])) continue;
            $txid = trim($p['txid']);
            if (!preg_match('/^(0x)?[0-9A-Za-z]{16,128}$/', $txid)) continue;
            $url = self::safe_url(isset($p['explorer_url']) ? $p['explorer_url'] : '');
            $conf = isset($p['confirmations']) && is_numeric($p['confirmations']) ? max(0, (int) $p['confirmations']) : null;
            $amount = isset($p['amount']) && is_scalar($p['amount']) ? self::digits((string) $p['amount']) : '';
            $seen = isset($p['seen_at']) && is_string($p['seen_at']) && strtotime($p['seen_at']) !== false ? $p['seen_at'] : '';
            if (!isset($by_txid[$txid])) {
                $by_txid[$txid] = array('txid' => $txid, 'explorer_url' => $url, 'confirmations' => $conf, 'amount' => $amount, 'seen_at' => $seen);
                continue;
            }
            if ($url !== '') $by_txid[$txid]['explorer_url'] = $url;
            if ($conf !== null && ($by_txid[$txid]['confirmations'] === null || $conf > $by_txid[$txid]['confirmations'])) $by_txid[$txid]['confirmations'] = $conf;
            if ($amount !== '') $by_txid[$txid]['amount'] = $amount;
            if ($by_txid[$txid]['seen_at'] === '' && $seen !== '') $by_txid[$txid]['seen_at'] = $seen;
        }
        $payments = array();
        foreach (array_slice(array_values($by_txid), 0, 20) as $p) {
            $p['amount_decimal'] = ($p['amount'] !== '' && $decimals !== null) ? self::from_base($p['amount'], $decimals) : '';
            $payments[] = $p;
        }

        // 1.7.0: the forward to the merchant's wallet (`sweep.sent` carries payout.txid). Kept once known.
        $forward = isset($invoice['payout']['txid']) && is_string($invoice['payout']['txid']) ? trim($invoice['payout']['txid']) : '';
        if (!preg_match('/^(0x)?[0-9A-Za-z]{16,128}$/', $forward)) $forward = (string) $old('forward_txid');

        $paid_at = (string) $old('paid_at');
        if ($paid_at === '' && $str('paid_at') !== '' && strtotime($str('paid_at')) !== false) $paid_at = $str('paid_at');

        $crypto_expected = ($expected !== '' && $decimals !== null) ? self::from_base($expected, $decimals) : self::decimal($str('amount_decimal'));
        if ($crypto_expected === '') $crypto_expected = (string) $old('crypto_expected');

        $out = array(
            'v' => 1,
            'invoice_id' => $id !== '' ? $id : (string) $old('invoice_id'),
            'status' => $status,
            'asset' => $asset,
            'symbol' => strtoupper($asset),
            'chain' => $chain,
            'network' => self::network_name($chain, $asset),
            'decimals' => $decimals,
            'amount_expected' => $expected,
            'amount_received' => $received,
            'crypto_expected' => $crypto_expected,
            'crypto_received' => ($received !== '' && $decimals !== null) ? self::from_base($received, $decimals) : '',
            'fiat_amount' => $fiat,
            'fiat_currency' => $fiat !== '' ? $currency : '',
            'fiat_received' => $fiat_received,
            'payments' => $payments,
            'confirmations_required' => $required,
            'paid_at' => $paid_at,
            'forward_txid' => $forward,
            'balance' => 'none',
            'difference' => '',
            'fiat_difference' => '',
            'updated_at' => time(),
        );
        if ($received !== '' && $expected !== '' && self::cmp($received, '0') > 0) {
            $c = self::cmp($received, $expected);
            $out['balance'] = $c < 0 ? 'under' : ($c > 0 ? 'over' : 'exact');
            if ($c !== 0 && $decimals !== null) {
                $out['difference'] = self::from_base($c < 0 ? self::sub($expected, $received) : self::sub($received, $expected), $decimals);
                if ($fiat !== '' && $fiat_received !== '') {
                    $out['fiat_difference'] = $c < 0 ? self::dec_sub($fiat, $fiat_received) : self::dec_sub($fiat_received, $fiat);
                }
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------ display */

    public static function add_meta_box($post_type, $post_or_order = null) {
        $screens = array('shop_order');
        if (function_exists('wc_get_page_screen_id')) $screens[] = wc_get_page_screen_id('shop-order');
        $order = self::order_from($post_or_order);
        if (!$order || ($order->get_payment_method() !== 'receivify' && !self::get($order))) return;
        foreach (array_unique($screens) as $screen) {
            add_meta_box('receivify-payment', __('Receivify payment', 'receivify-payments'), array(__CLASS__, 'render_meta_box'), $screen, 'side', 'high');
        }
    }

    /** The order behind a meta-box callback argument (WP_Post on legacy storage, WC_Order on HPOS). */
    private static function order_from($post_or_order) {
        if ($post_or_order instanceof WC_Order) return $post_or_order;
        if (is_object($post_or_order) && isset($post_or_order->ID)) return wc_get_order($post_or_order->ID);
        return null;
    }

    public static function render_meta_box($post_or_order) {
        $order = self::order_from($post_or_order);
        if (!$order) return;
        // Same throttle as the customer view: orders paid before 1.6.3 fill in once.
        $d = self::maybe_refresh($order);
        if (!$d) {
            echo '<p>' . esc_html__('No payment recorded yet. Details appear here when Receivify reports the payment.', 'receivify-payments') . '</p>';
            return;
        }
        echo self::panel_html($order, $d, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in panel_html().
    }

    /** Thank-you page and My account → View order. */
    public static function customer_panel($order) {
        if (!$order instanceof WC_Order || $order->get_payment_method() !== 'receivify') return;
        // Throttled (once a minute) and skipped once the payment is finished, so
        // a customer back from paying sees it without an API call on every view.
        $d = self::maybe_refresh($order);
        if (!$d || (empty($d['payments']) && !in_array($d['status'], array('confirming', 'partial', 'paid', 'swept'), true))) return;
        echo self::panel_html($order, $d, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in panel_html().
    }

    /**
     * The panel. Every value goes through esc_html / esc_attr / esc_url
     * (http and https only).
     */
    public static function panel_html($order, array $d, $customer) {
        $currency = $d['fiat_currency'];
        $money = function ($amount) use ($currency) {
            return html_entity_decode(wp_strip_all_tags(wc_price($amount, array('currency' => $currency))), ENT_QUOTES, 'UTF-8');
        };
        $rows = array();
        if ($d['fiat_amount'] !== '' && $currency !== '') {
            $rows[] = array(__('Order total (locked)', 'receivify-payments'), $money($d['fiat_amount']));
        }
        $amount = self::amount_text($d);
        if ($amount !== '') {
            /* translators: 1: amount and coin, e.g. "25.123 USDC", 2: network, e.g. "Base" */
            $rows[] = array(__('Crypto amount', 'receivify-payments'), $d['network'] !== '' ? sprintf(__('%1$s on %2$s', 'receivify-payments'), $amount, $d['network']) : $amount);
        }
        if ($d['crypto_received'] !== '' && self::cmp($d['amount_received'], '0') > 0) {
            $text = trim($d['crypto_received'] . ' ' . $d['symbol']);
            if ($d['fiat_received'] !== '' && $currency !== '') $text .= ' (' . $money($d['fiat_received']) . ')';
            $rows[] = array(__('Received', 'receivify-payments'), $text);
        }
        if ($d['status'] !== '') $rows[] = array(__('Status', 'receivify-payments'), self::status_label($d['status']));
        if ($d['paid_at'] !== '' && strtotime($d['paid_at']) !== false) {
            $when = new WC_DateTime('@' . strtotime($d['paid_at']));
            if (function_exists('wc_timezone_string')) $when->setTimezone(new DateTimeZone(wc_timezone_string()));
            $rows[] = array(__('Paid at', 'receivify-payments'), wc_format_datetime($when) . ' ' . $when->date_i18n(get_option('time_format')));
        }

        $html = '<section class="receivify-payment-panel' . ($customer ? ' woocommerce-receivify-payment' : '') . '">';
        if ($customer) $html .= '<h2 class="woocommerce-column__title">' . esc_html__('Receivify payment', 'receivify-payments') . '</h2>';
        $html .= '<table class="' . ($customer ? 'woocommerce-table shop_table' : 'widefat striped') . ' receivify-payment-table"><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><th scope="row">' . esc_html($row[0]) . '</th><td>' . esc_html($row[1]) . '</td></tr>';
        }
        $html .= '<tr><th scope="row">' . esc_html__('Transactions', 'receivify-payments') . '</th><td>' . self::tx_list_html($d) . '</td></tr>';
        $html .= '</tbody></table>';
        $forward = self::forward_html($d);
        if ($forward !== '') $html .= '<tr><th scope="row">' . esc_html__('Forwarded to the store', 'receivify-payments') . '</th><td>' . $forward . '</td></tr>';
        // 1.7.0: why the deposit address is not the store's own wallet, before anyone has to ask.
        $html .= '<p class="receivify-payment-howto"><small>' . esc_html($customer
            ? __('Each order gets its own deposit address, so every payment can be matched to its order. Receivify then forwards the payment to the store\'s wallet automatically; the forward transaction is shown here once it is sent.', 'receivify-payments')
            : __('Each order gets its own deposit address, so every payment is matched to its order. Receivify forwards it to your wallet automatically; the forward transaction appears here once it is sent.', 'receivify-payments')) . '</small></p>';
        $balance = self::balance_text($d, $money);
        if ($balance !== '') {
            $html .= '<p class="receivify-payment-balance receivify-payment-' . esc_attr($d['balance']) . '"><strong>' . esc_html($balance) . '</strong></p>';
        }
        return $html . '</section>';
    }

    private static function tx_list_html(array $d) {
        if (empty($d['payments'])) return '<span class="receivify-payment-none">' . esc_html__('No transaction seen yet.', 'receivify-payments') . '</span>';
        $html = '<ul class="receivify-payment-txs" style="list-style:none;margin:0;padding:0">';
        foreach ($d['payments'] as $p) {
            $short = self::short_txid($p['txid']);
            $html .= '<li class="receivify-payment-tx" style="margin:0 0 6px">';
            $html .= $p['explorer_url'] !== ''
                ? '<a href="' . esc_url($p['explorer_url'], array('http', 'https')) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr(__('View on the block explorer', 'receivify-payments') . ': ' . $p['txid']) . '"><code>' . esc_html($short) . '</code></a>'
                : '<code title="' . esc_attr($p['txid']) . '">' . esc_html($short) . '</code>';
            // No quotes in the handler: the txid travels in a data attribute.
            $html .= ' <button type="button" class="button button-small receivify-copy" data-copy="' . esc_attr($p['txid']) . '" data-done="' . esc_attr__('Copied', 'receivify-payments') . '"'
                . ' onclick="if(navigator.clipboard){navigator.clipboard.writeText(this.dataset.copy);this.textContent=this.dataset.done}">'
                . esc_html__('Copy', 'receivify-payments') . '</button>';
            $bits = array();
            $amount = self::amount_text($d, $p);
            if ($amount !== '') $bits[] = $amount;
            $conf = self::confirmations_text($d, $p);
            if ($conf !== '') $bits[] = $conf;
            if ($bits) $html .= '<br><small class="receivify-payment-meta">' . esc_html(implode(' · ', $bits)) . '</small>';
            $html .= '</li>';
        }
        return $html . '</ul>';
    }

    /**
     * The forward transaction (deposit address -> the store's wallet), linked
     * on the same explorer as the payment: the payment's own explorer link with
     * its txid swapped for the forward's. '' when not forwarded yet.
     */
    private static function forward_html(array $d) {
        $txid = isset($d['forward_txid']) ? (string) $d['forward_txid'] : '';
        if ($txid === '') return '';
        $url = '';
        foreach ($d['payments'] as $p) {
            if ($p['explorer_url'] !== '' && strpos($p['explorer_url'], $p['txid']) !== false) {
                $url = self::safe_url(str_replace($p['txid'], $txid, $p['explorer_url']));
                break;
            }
        }
        $short = self::short_txid($txid);
        return $url !== ''
            ? '<a href="' . esc_url($url, array('http', 'https')) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr(__('View on the block explorer', 'receivify-payments') . ': ' . $txid) . '"><code>' . esc_html($short) . '</code></a>'
            : '<code title="' . esc_attr($txid) . '">' . esc_html($short) . '</code>';
    }

    public static function status_label($status) {
        $labels = array(
            'pending' => __('Awaiting payment', 'receivify-payments'),
            'confirming' => __('Payment detected, confirming', 'receivify-payments'),
            'partial' => __('Underpaid', 'receivify-payments'),
            'paid' => __('Paid', 'receivify-payments'),
            'swept' => __('Paid', 'receivify-payments'),
            'expired' => __('Expired', 'receivify-payments'),
            'cancelled' => __('Cancelled', 'receivify-payments'),
            'failed' => __('Failed', 'receivify-payments'),
        );
        return isset($labels[$status]) ? $labels[$status] : ucfirst((string) $status);
    }

    public static function confirmations_text(array $d, array $p) {
        $req = isset($d['confirmations_required']) && is_int($d['confirmations_required']) ? $d['confirmations_required'] : null;
        $conf = isset($p['confirmations']) && is_int($p['confirmations']) ? $p['confirmations'] : null;
        if ($conf !== null && $req !== null && $req > 0) {
            /* translators: 1: confirmations so far, 2: confirmations needed */
            return $conf >= $req ? __('Confirmed', 'receivify-payments') : sprintf(__('%1$d of %2$d confirmations', 'receivify-payments'), $conf, $req);
        }
        return in_array($d['status'], self::PAID_STATUSES, true) ? __('Confirmed', 'receivify-payments') : '';
    }

    private static function balance_text(array $d, $money) {
        if (($d['balance'] !== 'under' && $d['balance'] !== 'over') || $d['difference'] === '') return '';
        $text = trim($d['difference'] . ' ' . $d['symbol']);
        if ($d['fiat_difference'] !== '' && $d['fiat_currency'] !== '') $text .= ' (' . call_user_func($money, $d['fiat_difference']) . ')';
        /* translators: %s: the missing amount, e.g. "0.5 USDC ($0.50)" */
        return $d['balance'] === 'under' ? sprintf(__('Underpaid: %s short.', 'receivify-payments'), $text)
            /* translators: %s: the extra amount, e.g. "0.5 USDC ($0.50)" */
            : sprintf(__('Overpaid: %s extra.', 'receivify-payments'), $text);
    }

    /** "25.123 USDC" for one payment, or the invoice amount; '' when unknown. */
    public static function amount_text(array $d, $p = null) {
        $amount = $p !== null ? (string) $p['amount_decimal'] : (string) $d['crypto_expected'];
        return $amount === '' ? '' : trim($amount . ' ' . $d['symbol']);
    }

    /* ------------------------------------------------------------ helpers */

    public static function short_txid($txid) {
        $txid = (string) $txid;
        return strlen($txid) > 20 ? substr($txid, 0, 10) . "\u{2026}" . substr($txid, -8) : $txid;
    }

    public static function network_name($chain, $asset = '') {
        $key = strtolower(trim((string) $chain));
        if ($key === '') $key = strtolower(trim((string) $asset));
        if ($key === '') return '';
        return isset(self::NETWORK_NAMES[$key]) ? self::NETWORK_NAMES[$key] : ucfirst($key);
    }

    /** An explorer link only if it is plain http(s) with no spaces or quotes; else ''. */
    public static function safe_url($url) {
        if (!is_string($url)) return '';
        $url = trim($url);
        if (strlen($url) > 500 || !preg_match('#^https?://[^\s"\'<>\\\\]+$#i', $url)) return '';
        return $url;
    }

    private static function digits($v) {
        $v = trim((string) $v);
        if (!preg_match('/^[0-9]+$/', $v)) return '';
        $v = ltrim($v, '0');
        return $v === '' ? '0' : $v;
    }

    private static function decimal($v) {
        $v = trim((string) $v);
        return preg_match('/^[0-9]+(\.[0-9]+)?$/', $v) ? $v : '';
    }

    private static function cmp($a, $b) {
        $a = ltrim((string) $a, '0');
        $b = ltrim((string) $b, '0');
        if (strlen($a) !== strlen($b)) return strlen($a) < strlen($b) ? -1 : 1;
        $c = strcmp($a, $b);
        return $c < 0 ? -1 : ($c > 0 ? 1 : 0);
    }

    private static function sub($a, $b) {
        $a = ltrim((string) $a, '0');
        $b = str_pad(ltrim((string) $b, '0'), strlen($a), '0', STR_PAD_LEFT);
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = (string) ($d + ($borrow ? 10 : 0)) . $out;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    private static function dec_sub($a, $b) {
        $fa = strpos($a, '.') !== false ? strlen($a) - strpos($a, '.') - 1 : 0;
        $fb = strpos($b, '.') !== false ? strlen($b) - strpos($b, '.') - 1 : 0;
        $dp = max($fa, $fb);
        $ia = str_replace('.', '', $a) . str_repeat('0', $dp - $fa);
        $ib = str_replace('.', '', $b) . str_repeat('0', $dp - $fb);
        if (self::cmp($ia, $ib) < 0) return '';
        $diff = self::sub($ia, $ib);
        if ($dp === 0) return $diff;
        $diff = str_pad($diff, $dp + 1, '0', STR_PAD_LEFT);
        return substr($diff, 0, -$dp) . '.' . substr($diff, -$dp);
    }

    /** Exact base units -> "25.123" (trailing zeros trimmed), never via a float. */
    public static function from_base($base, $decimals) {
        $digits = self::digits($base);
        if ($digits === '') return '';
        if ($decimals <= 0) return $digits;
        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = ltrim(substr($digits, 0, -$decimals), '0');
        $frac = rtrim(substr($digits, -$decimals), '0');
        return ($whole === '' ? '0' : $whole) . ($frac !== '' ? '.' . $frac : '');
    }
}
