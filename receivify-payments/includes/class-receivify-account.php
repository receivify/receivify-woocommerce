<?php
/**
 * "Your Receivify account" on the Connection tab: plan and fee, features
 * (unlocked / locked and how to unlock them), payout readiness, held payments,
 * webhook health, 30-day activity and links, from GET /api/v1/account.
 *
 * READ-ONLY and FAIL-SOFT. Cached for 5 minutes (Refresh re-reads it). If the
 * endpoint is missing (an older Receivify server), errors, or there is no API
 * key, get() returns null and the panel is simply not shown. Every number and
 * every "how to unlock" text comes from the response; nothing is hardcoded.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Account {
    const OPTION = 'receivify_account_cache';
    const TTL = 300;

    /** The account document, or null (no key, older server, error). */
    public static function get($force = false) {
        $s = get_option(Receivify_Settings::OPTION, array());
        $s = is_array($s) ? $s : array();
        $url = isset($s['api_url']) && $s['api_url'] !== '' ? rtrim((string) $s['api_url'], '/') : 'https://receivify.io';
        $key = isset($s['api_key']) ? (string) $s['api_key'] : '';
        if ($key === '') return null;
        $fingerprint = md5($url . '|' . $key);
        $cache = get_option(self::OPTION, array());
        $cache = is_array($cache) ? $cache : array();
        if (!$force && isset($cache['api'], $cache['at']) && $cache['api'] === $fingerprint && time() - (int) $cache['at'] < self::TTL) {
            return isset($cache['data']) && is_array($cache['data']) ? $cache['data'] : null;
        }
        $res = Receivify_Api::request($url, $key, 'GET', '/api/v1/account');
        // Errors are cached too (as null), so an older server is not asked on every page view.
        $data = (!is_wp_error($res) && is_array($res) && (isset($res['plan']) || isset($res['fees']) || isset($res['features']))) ? $res : null;
        update_option(self::OPTION, array('api' => $fingerprint, 'at' => time(), 'data' => $data), false);
        return $data;
    }

    /** Is a feature unlocked? null = the server did not say (treat as unknown, never as locked). */
    public static function feature_unlocked($account, $feature) {
        if (!is_array($account) || empty($account['features'][$feature]) || !is_array($account['features'][$feature])) return null;
        return !empty($account['features'][$feature]['unlocked']);
    }

    /* ------------------------------------------------------------ helpers */

    private static function arr($a, $k) {
        return is_array($a) && isset($a[$k]) && is_array($a[$k]) ? $a[$k] : array();
    }

    private static function str($a, $k) {
        return is_array($a) && isset($a[$k]) && is_scalar($a[$k]) ? (string) $a[$k] : '';
    }

    private static function num($a, $k) {
        return is_array($a) && isset($a[$k]) && is_numeric($a[$k]) ? (float) $a[$k] : null;
    }

    /** 100 bps -> "1%", 65 -> "0.65%". */
    public static function percent($bps) {
        return rtrim(rtrim(number_format_i18n((float) $bps / 100, 2), '0'), '.,') . '%';
    }

    public static function usd($n) {
        return '$' . number_format_i18n((float) $n, (float) $n < 100 && floor((float) $n) != (float) $n ? 2 : 0);
    }

    private static function when($iso) {
        $t = $iso !== '' ? strtotime($iso) : false;
        return $t ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $t) : '';
    }

    private static function link($url, $text) {
        $url = esc_url((string) $url, array('https', 'http'));
        return $url === '' ? '' : '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . esc_html($text) . '</a>';
    }

    /** A readable name for a feature key: the server's own label when it sends one. */
    private static function feature_label($key, $f) {
        if (self::str($f, 'label') !== '') return self::str($f, 'label');
        $known = array(
            'customer_emails' => __('Payment emails to your customers', 'receivify-payments'),
            'white_label' => __('Your branding instead of Receivify\'s', 'receivify-payments'),
            'own_email_domain' => __('Emails from your own domain', 'receivify-payments'),
        );
        return isset($known[$key]) ? $known[$key] : ucfirst(str_replace('_', ' ', (string) $key));
    }

    /* ------------------------------------------------------------ the panel */

    /** The panel's HTML (escaped), or '' when there is nothing to show. */
    public static function panel($account) {
        if (!is_array($account)) return '';
        $plan = self::arr($account, 'plan');
        $fees = self::arr($account, 'fees');
        $links = self::arr($account, 'links');
        ob_start();
        echo '<div class="receivify-account">';

        // Plan and fee, with the progress to the next fee tier.
        $line = array();
        if (self::num($fees, 'fee_bps') !== null) {
            /* translators: %s: fee, e.g. "1%" */
            $line[] = sprintf(__('%s fee', 'receivify-payments'), self::percent(self::num($fees, 'fee_bps')));
        }
        $tier = self::str($fees, 'tier_name') !== '' ? self::str($fees, 'tier_name') : self::str($plan, 'name');
        if ($tier !== '') $line[] = $tier;
        if ($line) {
            echo '<p class="receivify-account__plan"><strong>' . esc_html(implode(' · ', $line)) . '</strong>';
            $next = self::arr($fees, 'next_tier');
            $remaining = self::num($next, 'remaining_usd');
            $threshold = self::num($next, 'threshold_usd');
            if ($next && $remaining !== null && self::num($next, 'fee_bps') !== null) {
                /* translators: 1: amount in dollars, 2: lower fee, e.g. "0.65%" */
                echo ' ' . esc_html(sprintf(__('%1$s more this month for %2$s.', 'receivify-payments'), self::usd($remaining), self::percent(self::num($next, 'fee_bps'))));
                if ($threshold !== null && $threshold > 0) {
                    $done = max(0, min($threshold, $threshold - $remaining));
                    echo '<br><progress class="receivify-account__bar" max="' . esc_attr($threshold) . '" value="' . esc_attr($done) . '" aria-label="' . esc_attr__('Progress to the next fee level', 'receivify-payments') . '"></progress>';
                }
            }
            if (self::num($plan, 'credits_remaining') !== null) {
                /* translators: %s: number of credits */
                echo '<br>' . esc_html(sprintf(__('Credits left: %s', 'receivify-payments'), number_format_i18n(self::num($plan, 'credits_remaining'))));
            }
            echo '</p>';
        }

        // Features.
        $features = self::arr($account, 'features');
        if ($features) {
            echo '<table class="widefat striped receivify-account__features"><tbody>';
            foreach ($features as $key => $f) {
                if (!is_array($f)) continue;
                $on = !empty($f['unlocked']);
                echo '<tr><td>' . esc_html(self::feature_label($key, $f)) . '</td><td class="receivify-account__state is-' . ($on ? 'on' : 'off') . '">';
                echo $on ? '<span aria-hidden="true">&#9989;</span> ' . esc_html__('Unlocked', 'receivify-payments') : '<span aria-hidden="true">&#128274;</span> ' . esc_html__('Locked', 'receivify-payments');
                echo '</td><td>';
                if (!$on && self::str($f, 'how_to_unlock') !== '') echo esc_html(self::str($f, 'how_to_unlock')) . ' ';
                $p = self::num($f, 'progress');
                if (!$on && $p !== null && $p >= 0) {
                    $pct = $p <= 1 ? $p * 100 : min(100, $p);
                    echo '<progress max="100" value="' . esc_attr(round($pct)) . '" aria-label="' . esc_attr__('Progress', 'receivify-payments') . '"></progress> ';
                }
                $href = isset($links[$key]) ? $links[$key] : (isset($links['billing']) ? $links['billing'] : '');
                if (is_string($href)) echo self::link($href, $on ? __('Settings', 'receivify-payments') : __('How to unlock', 'receivify-payments')); // phpcs:ignore -- escaped in link()
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        // Payouts, webhooks, activity.
        $rows = array();
        $payouts = self::arr($account, 'payouts');
        if ($payouts) {
            $ready = array_filter(self::arr($payouts, 'ready_networks'), 'is_scalar');
            $missing = array_filter(self::arr($payouts, 'missing_networks'), 'is_scalar');
            $held = self::arr($payouts, 'held');
            /* translators: 1: number of networks ready, 2: number of networks without an address */
            $text = sprintf(__('%1$d networks ready, %2$d without an address', 'receivify-payments'), count($ready), count($missing));
            if ($missing) $text .= ' (' . implode(', ', array_map('strval', $missing)) . ')';
            /* translators: %d: number of held payments */
            if ($held) $text .= '. ' . sprintf(_n('%d payment is held until you confirm a payout address.', '%d payments are held until you confirm a payout address.', count($held), 'receivify-payments'), count($held));
            $rows[__('Payouts', 'receivify-payments')] = array($text, ($missing || $held) ? 'warn' : 'ok', isset($links['payouts']) ? $links['payouts'] : '');
        }
        $hooks = self::arr($account, 'webhooks');
        if ($hooks) {
            $last = self::when(self::str($hooks, 'last_delivery_at'));
            $failing = !empty($hooks['failing']);
            /* translators: %s: date and time */
            $text = $last !== '' ? sprintf(__('Last update sent %s', 'receivify-payments'), $last) : __('No update sent yet', 'receivify-payments');
            if (self::str($hooks, 'last_status') !== '') $text .= ' (' . self::str($hooks, 'last_status') . ')';
            if ($failing) {
                /* translators: %d: failed deliveries in the last 24 hours */
                $text .= '. ' . sprintf(__('Failing: %d failed in the last 24 hours. Check the webhook secret on this page and the webhook address in your dashboard.', 'receivify-payments'), (int) self::num($hooks, 'failures_24h'));
            }
            $rows[__('Payment updates', 'receivify-payments')] = array($text, $failing ? 'error' : 'ok', isset($links['webhooks']) ? $links['webhooks'] : '');
        }
        $act = self::arr($account, 'activity');
        if ($act) {
            /* translators: 1: number of payments, 2: volume in dollars */
            $text = sprintf(__('%1$s payments, %2$s in the last 30 days', 'receivify-payments'), number_format_i18n((float) self::num($act, 'payments_30d')), self::usd((float) self::num($act, 'volume_30d_usd')));
            $last = self::when(self::str($act, 'last_payment_at'));
            /* translators: %s: date and time */
            if ($last !== '') $text .= '. ' . sprintf(__('Last payment %s', 'receivify-payments'), $last);
            $rows[__('Activity', 'receivify-payments')] = array($text, 'info', '');
        }
        if ($rows) {
            echo '<ul class="receivify-account__rows">';
            foreach ($rows as $label => $r) {
                echo '<li class="is-' . esc_attr($r[1]) . '"><strong>' . esc_html($label) . ':</strong> ' . esc_html($r[0]);
                if (is_string($r[2]) && $r[2] !== '') echo ' ' . self::link($r[2], __('Open', 'receivify-payments')); // phpcs:ignore -- escaped in link()
                echo '</li>';
            }
            echo '</ul>';
        }

        // Quick links.
        $quick = array(
            'dashboard' => __('Dashboard', 'receivify-payments'),
            'payouts' => __('Payout addresses', 'receivify-payments'),
            'billing' => __('Plan and billing', 'receivify-payments'),
            'webhooks' => __('Webhooks', 'receivify-payments'),
            'customer_emails' => __('Customer emails', 'receivify-payments'),
        );
        $out = array();
        foreach ($quick as $k => $label) if (isset($links[$k]) && is_string($links[$k])) $out[] = self::link($links[$k], $label);
        $out = array_filter($out);
        echo '<p class="receivify-account__links">' . implode(' · ', $out) . ' '; // phpcs:ignore -- escaped in link()
        echo '<button type="button" class="button-link" data-receivify-account-refresh>' . esc_html__('Refresh', 'receivify-payments') . '</button></p>';
        echo '</div>';
        return ob_get_clean();
    }
}
