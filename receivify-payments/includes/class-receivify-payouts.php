<?php
/**
 * Payout addresses: READ-ONLY status, and the checkout gate that hangs on it.
 *
 * Receivify refuses to invoice a coin that has no active payout address
 * (409 `payout_address_missing`), so the plugin:
 *   - never offers such a coin at checkout (`payout_ready` per asset in the
 *     authenticated GET /api/v1/assets), next to the existing "live" filter;
 *   - hides the whole gateway when none of the ticked coins is ready;
 *   - shows the per-network status (GET /api/v1/payout-status) on the settings
 *     screen, with a link to change addresses in the Receivify dashboard.
 *
 * WHY THERE IS NO "EDIT" HERE. The API key lives on the store's server. If a
 * key could set payout addresses, anyone who got hold of the store's files or
 * database could quietly redirect every future payment to themselves. So
 * addresses can only be changed in the Receivify dashboard (with its own login
 * and approvals); the plugin only reads.
 *
 * CACHE. One option, `receivify_payout_state`: fresh for 5 minutes ("Refresh"
 * re-reads at once). When Receivify cannot be reached, the last known state is
 * kept for up to an hour; after that no coin counts as ready (fail safe). A
 * server that does not report `payout_ready` yet = no gating (as before).
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Payouts {
    const OPTION = 'receivify_payout_state';
    const FRESH = 300;
    const STALE_MAX = 3600;
    const HIDDEN_MAX = 900;   // Fee Guard: a hidden-pairs answer older than 15 minutes is ignored (fail open)

    /** The saved settings' API URL and key. */
    private static function credentials() {
        $s = get_option(Receivify_Settings::OPTION, array());
        $s = is_array($s) ? $s : array();
        $url = isset($s['api_url']) && $s['api_url'] !== '' ? rtrim((string) $s['api_url'], '/') : 'https://receivify.io';
        $key = isset($s['api_key']) ? (string) $s['api_key'] : '';
        return array($url, $key);
    }

    /** The stored state (possibly stale), or a "never fetched" one. */
    public static function stored() {
        $st = get_option(self::OPTION, array());
        $st = is_array($st) ? $st : array();
        return array_merge(array('fetched_at' => 0, 'checked_at' => 0, 'ready' => array(), 'hidden' => array(), 'networks' => array(), 'dashboard_url' => '', 'error' => '', 'api' => ''), $st);
    }

    /**
     * The state, re-read from Receivify when older than 5 minutes (or $force).
     * A different API URL / key than the cached state's starts afresh.
     */
    public static function state($force = false) {
        list($url, $key) = self::credentials();
        $fingerprint = md5($url . '|' . $key);
        $st = self::stored();
        if ($st['api'] !== $fingerprint) {
            $st = array_merge($st, array('fetched_at' => 0, 'checked_at' => 0, 'ready' => array(), 'networks' => array(), 'dashboard_url' => '', 'api' => $fingerprint));
            $force = true;
        }
        if (!$force && time() - (int) $st['checked_at'] < self::FRESH) return $st;
        if ($key === '') {
            $st['checked_at'] = time();
            $st['error'] = __('No API key saved.', 'receivify-payments');
            update_option(self::OPTION, $st, false);
            return $st;
        }

        $assets = Receivify_Api::request($url, $key, 'GET', '/api/v1/assets');
        if (is_wp_error($assets)) {
            $st['checked_at'] = time();
            $st['error'] = $assets->get_error_message();
            Receivify_Logger::log('warning', 'Could not read payout readiness.', array('error' => $st['error']));
            update_option(self::OPTION, $st, false);
            return $st;
        }
        $ready = null;   // null = this server does not report payout_ready
        foreach ((isset($assets['data']) && is_array($assets['data']) ? $assets['data'] : array()) as $a) {
            if (!is_array($a) || !array_key_exists('payout_ready', $a)) continue;
            if ($ready === null) $ready = array();
            if ($a['payout_ready'] === true && !empty($a['symbol'])) $ready[] = strtolower((string) $a['symbol']);
        }
        $st['ready'] = $ready;
        // Fee Guard (opt-in, server side): pair ids hidden from this merchant's customers right now.
        $hidden = array();
        if (isset($assets['fee_guard']['hidden']) && is_array($assets['fee_guard']['hidden'])) {
            foreach ($assets['fee_guard']['hidden'] as $id) {
                if (is_string($id) && $id !== '') $hidden[] = strtolower($id);
            }
        }
        $st['hidden'] = $hidden;
        $st['fetched_at'] = time();
        $st['checked_at'] = time();
        $st['error'] = '';

        $status = Receivify_Api::request($url, $key, 'GET', '/api/v1/payout-status');
        if (!is_wp_error($status)) {
            $st['networks'] = self::clean_networks(isset($status['data']) ? $status['data'] : array());
            $st['dashboard_url'] = isset($status['dashboard_url']) ? esc_url_raw((string) $status['dashboard_url'], array('https', 'http')) : '';
        } elseif ($status->get_error_code() !== 'not_found' && $status->get_error_code() !== 'http_404') {
            $st['error'] = $status->get_error_message();
        }
        update_option(self::OPTION, $st, false);
        return $st;
    }

    /** Only the fields the panel shows, as plain strings. */
    private static function clean_networks($rows) {
        $out = array();
        foreach ((array) $rows as $r) {
            if (!is_array($r)) continue;
            $status = isset($r['status']) ? (string) $r['status'] : '';
            $out[] = array(
                'network' => isset($r['network']) ? substr((string) $r['network'], 0, 60) : '',
                'assets' => isset($r['assets']) && is_array($r['assets']) ? array_slice(array_map('strval', array_filter($r['assets'], 'is_scalar')), 0, 60) : array(),
                'status' => in_array($status, array('set', 'missing', 'pending_change'), true) ? $status : 'missing',
                'address_masked' => isset($r['address_masked']) ? substr((string) $r['address_masked'], 0, 120) : '',
                'pending_activates_at' => isset($r['pending_activates_at']) ? (string) $r['pending_activates_at'] : '',
            );
        }
        return $out;
    }

    /**
     * Ready asset symbols, or null = not reported (no gating). [] when the
     * state was never read or is over an hour old (Receivify unreachable).
     *
     * @param bool $fetch false = never make a request (admin notices on unrelated screens)
     */
    public static function ready_symbols($fetch = true) {
        $st = $fetch ? self::state() : self::stored();
        $fetched = (int) $st['fetched_at'];
        if ($fetched === 0 || time() - $fetched > self::STALE_MAX) return array();
        return is_array($st['ready']) ? $st['ready'] : null;
    }

    /**
     * Fee Guard: tickers (pair ids) hidden from customers right now because their network fee is unusually
     * high. [] when none, when the server does not report it, or when the state is over 15 minutes old.
     * Never makes a request.
     */
    public static function hidden_pairs() {
        $st = self::stored();
        $fetched = (int) $st['fetched_at'];
        if ($fetched === 0 || time() - $fetched > self::HIDDEN_MAX) return array();
        return is_array($st['hidden']) ? array_values(array_map('strval', $st['hidden'])) : array();
    }

    /** Is this ticker's asset ready? Sandbox testnet pairs are not gated. */
    public static function ticker_ready($ticker, $ready) {
        if ($ready === null || Receivify_Coins::is_testnet($ticker)) return true;
        $coin = Receivify_Coins::resolve($ticker);
        return $coin !== null && in_array(strtolower((string) $coin[0]), $ready, true);
    }

    /** After a `payout_address_missing` refusal: re-read on the next check. */
    public static function invalidate() {
        $st = self::stored();
        $st['checked_at'] = 0;
        update_option(self::OPTION, $st, false);
    }
}
