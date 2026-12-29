<?php
/**
 * The coins a WooCommerce customer can pay in, as Receivify tickers.
 *
 * A ticker is Receivify's name for an (asset, chain) pair — the same strings
 * GET /api/v1/tickers lists: `btc`, `usdt_tron`, `usdc_base`, `eth_arbitrum`.
 * A bare multi-network symbol (`usdt`, `usdc`, `eth`) is its Ethereum edition.
 *
 * THE LIST IS GENERATED. includes/coins.php is written by the Receivify repo's
 * scripts/build-plugin-assets.mjs from the platform's real ticker list, filtered
 * to the pairs POST /api/v1/invoices accepts, and the logos it names are bundled
 * in assets/coins/ and assets/chains/ — the store never loads an image from
 * Receivify (no third-party request at checkout, works offline).
 *
 * Each entry carries a primary `category` (stablecoins, payments, native, defi,
 * wrapped, meme) and a curated `popular` flag. A popular coin is shown in the
 * "Popular" group INSTEAD of its own group, so no coin appears twice.
 *
 * The merchant ticks the coins they accept (setting `assets_enabled`); anything
 * their Receivify account cannot settle right now is hidden from customers (live
 * list from GET /api/v1/assets, cached ten minutes). Extend or trim the
 * catalogue with the `receivify_coin_catalogue` filter.
 *
 * SANDBOX. With "Sandbox / testnet coins" on, a few EVM testnet pairs are added
 * (group "Testnet"). Receivify only accepts them for test merchants on its
 * allowlist, and the plugin only shows them to logged-in shop managers.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Coins {
    /** Enabled on a fresh install, and the fallback when nothing is ticked. */
    const DEFAULTS = array('btc', 'ltc', 'eth', 'usdt_tron', 'usdt', 'usdc_base', 'sol');

    /**
     * The 1.2.0 curated list. "Coins offered" left EMPTY in 1.2.0 meant "all of
     * these", so the settings migration turns an empty selection into exactly
     * this set: nobody's checkout changes on upgrade.
     */
    const LEGACY_ALL = array('btc', 'eth', 'usdt_tron', 'usdt', 'usdt_bsc', 'usdt_polygon', 'usdt_solana', 'usdt_arbitrum', 'usdt_base',
        'usdc', 'usdc_base', 'usdc_solana', 'usdc_polygon', 'usdc_arbitrum', 'usdc_bsc', 'sol', 'trx', 'bnb', 'pol', 'eth_base', 'eth_arbitrum',
        'ltc', 'doge', 'bch', 'xmr', 'dai');

    /** Group order. `popular` and `testnet` are display groups, not categories of a coin. */
    const GROUP_ORDER = array('popular', 'stablecoins', 'payments', 'native', 'defi', 'wrapped', 'meme', 'testnet');

    /**
     * EVM testnet pairs Receivify accepts for allowlisted test merchants
     * (lib/providers/evm-wallet.js: each testnet's native coin plus Circle's
     * test USDC). ticker => [asset, chain, label, network label, logo, chain logo].
     */
    const TESTNETS = array(
        'test_eth_sepolia' => array('eth', 'sepolia', 'Sepolia ETH (testnet)', 'Sepolia testnet', 'coins/eth.svg', 'chains/ethereum.svg'),
        'test_usdc_sepolia' => array('usdc', 'sepolia', 'Sepolia USDC (testnet)', 'Sepolia testnet', 'coins/usdc.svg', 'chains/ethereum.svg'),
        'test_eth_base_sepolia' => array('eth', 'base-sepolia', 'Base Sepolia ETH (testnet)', 'Base Sepolia testnet', 'coins/eth.svg', 'chains/base.svg'),
        'test_usdc_base_sepolia' => array('usdc', 'base-sepolia', 'Base Sepolia USDC (testnet)', 'Base Sepolia testnet', 'coins/usdc.svg', 'chains/base.svg'),
        'test_pol_amoy' => array('pol', 'polygon-amoy', 'Polygon Amoy POL (testnet)', 'Polygon Amoy testnet', 'coins/pol.svg', 'chains/polygon.svg'),
        'test_usdc_amoy' => array('usdc', 'polygon-amoy', 'Polygon Amoy USDC (testnet)', 'Polygon Amoy testnet', 'coins/usdc.svg', 'chains/polygon.svg'),
    );

    private static $entries = null;

    /** Display group id => translated label. */
    public static function groups() {
        return array(
            'popular' => __('Popular', 'receivify-payments'),
            'stablecoins' => __('Stablecoins', 'receivify-payments'),
            'payments' => __('Bitcoin & payments coins', 'receivify-payments'),
            'native' => __('Ethereum & L2 native', 'receivify-payments'),
            'defi' => __('DeFi & other tokens', 'receivify-payments'),
            'wrapped' => __('Wrapped & bridged', 'receivify-payments'),
            'meme' => __('Meme', 'receivify-payments'),
            'testnet' => __('Testnet (sandbox)', 'receivify-payments'),
        );
    }

    /** Is the gateway's sandbox (testnet coins) setting on? */
    public static function sandbox_enabled() {
        $settings = get_option('woocommerce_receivify_settings', array());
        return is_array($settings) && isset($settings['sandbox']) && $settings['sandbox'] === 'yes';
    }

    /**
     * ticker => full entry: asset, chain|null, symbol, name, network,
     * network_label, label, logo, chain_logo (paths under assets/), default,
     * category, popular, testnet.
     */
    public static function entries() {
        if (self::$entries === null) {
            $all = require __DIR__ . '/coins.php';
            self::$entries = is_array($all) ? $all : array();
            if (self::sandbox_enabled()) {
                foreach (self::TESTNETS as $ticker => $t) {
                    self::$entries[$ticker] = array(
                        'id' => $ticker, 'asset' => $t[0], 'chain' => $t[1], 'symbol' => strtoupper($t[0]),
                        'name' => $t[2], 'network' => $t[3], 'network_label' => $t[3], 'label' => $t[2],
                        'logo' => $t[4], 'chain_logo' => $t[5], 'default' => false,
                        'category' => 'testnet', 'popular' => false, 'testnet' => true,
                    );
                }
            }
        }
        return self::$entries;
    }

    /** Forget the cached list (after the sandbox setting changes). */
    public static function reset() {
        self::$entries = null;
    }

    /** Is this ticker one of the sandbox testnet pairs? */
    public static function is_testnet($ticker) {
        return isset(self::TESTNETS[(string) $ticker]);
    }

    /**
     * ticker => [asset, chain|null, label] — the 1.2.0 shape, kept for anything
     * hooked on `receivify_coin_catalogue`. A filter may add a ticker here; it
     * then shows with its label and no logo.
     */
    public static function catalogue() {
        $coins = array();
        foreach (self::entries() as $ticker => $c) $coins[$ticker] = array($c['asset'], $c['chain'], $c['label']);
        return apply_filters('receivify_coin_catalogue', $coins);
    }

    /** ticker => label, for a settings <select>. */
    public static function options() {
        $out = array();
        foreach (self::catalogue() as $ticker => $c) $out[$ticker] = $c[2];
        return $out;
    }

    /** [asset, chain|null] for a ticker, or null when it is not in the catalogue. */
    public static function resolve($ticker) {
        $all = self::catalogue();
        return isset($all[$ticker]) ? array($all[$ticker][0], $all[$ticker][1]) : null;
    }

    public static function label($ticker) {
        $all = self::catalogue();
        return isset($all[$ticker]) ? $all[$ticker][2] : strtoupper((string) $ticker);
    }

    /** A bundled logo's URL, or '' for none. */
    public static function asset_url($rel) {
        return $rel ? plugins_url('assets/' . ltrim($rel, '/'), RECEIVIFY_PAYMENTS_FILE) : '';
    }

    /** The display group of an entry: popular first, then its category. */
    private static function group_of($entry) {
        if (!empty($entry['testnet'])) return 'testnet';
        if (!empty($entry['popular'])) return 'popular';
        $cat = isset($entry['category']) ? (string) $entry['category'] : '';
        return in_array($cat, self::GROUP_ORDER, true) ? $cat : 'defi';
    }

    /**
     * Everything a picker card needs, for one ticker: label, symbol, full name,
     * network line, the two logo URLs, its display group and the lowercase words
     * the search box matches. Works for filter-added tickers too.
     */
    public static function card($ticker) {
        $e = self::entries();
        $cat = self::catalogue();
        if (isset($e[$ticker])) {
            $c = $e[$ticker];
            $card = array(
                'id' => $ticker,
                'label' => isset($cat[$ticker]) ? $cat[$ticker][2] : $c['label'],
                'symbol' => $c['symbol'],
                'name' => $c['name'],
                'network' => $c['network_label'],
                'logo' => self::asset_url($c['logo']),
                'chain_logo' => self::asset_url($c['chain_logo']),
                'group' => self::group_of($c),
            );
        } else {
            $label = self::label($ticker);
            $card = array('id' => $ticker, 'label' => $label, 'symbol' => strtoupper((string) strtok((string) $ticker, '_')), 'name' => $label,
                'network' => '', 'logo' => '', 'chain_logo' => '', 'group' => 'defi');
        }
        $card['search'] = strtolower(implode(' ', array($card['symbol'], $card['name'], $card['network'], $card['label'], str_replace('_', ' ', (string) $ticker))));
        return $card;
    }

    /**
     * Cards grouped for display, in GROUP_ORDER, empty groups left out.
     *
     * @param array $cards from card()
     * @return array list of array('id' => group id, 'label' => label, 'cards' => cards)
     */
    public static function grouped($cards) {
        $labels = self::groups();
        $buckets = array();
        foreach ($cards as $card) {
            $g = isset($card['group']) ? $card['group'] : 'defi';
            $buckets[$g][] = $card;
        }
        $out = array();
        foreach (self::GROUP_ORDER as $g) {
            if (empty($buckets[$g])) continue;
            $out[] = array('id' => $g, 'label' => $labels[$g], 'cards' => $buckets[$g]);
        }
        return $out;
    }

    /** Keep only known tickers, de-duplicated, in catalogue order. */
    public static function sanitize_list($list) {
        $list = is_array($list) ? array_map('strval', $list) : array();
        $out = array();
        foreach (array_keys(self::catalogue()) as $ticker) {
            if (in_array((string) $ticker, $list, true)) $out[] = (string) $ticker;
        }
        return $out;
    }

    /**
     * Symbols the Receivify account can settle right now, from the public
     * GET /api/v1/assets (`live: true`). Cached 10 minutes. null when the list
     * could not be fetched — the caller then offers everything configured and
     * lets the invoice create report an unavailable coin.
     */
    public static function live_symbols($api_url) {
        $key = 'receivify_live_assets_' . md5($api_url);
        $cached = get_transient($key);
        if (is_array($cached)) return $cached;
        $res = wp_safe_remote_get(Receivify_Api::safe_base_url($api_url) . '/api/v1/assets', array('timeout' => 8));
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            Receivify_Logger::log('warning', 'Could not fetch the live asset list.', array('error' => is_wp_error($res) ? $res->get_error_message() : wp_remote_retrieve_response_code($res)));
            return null;
        }
        $body = Receivify_Api::sanitize_payload(json_decode(wp_remote_retrieve_body($res), true));
        if (!is_array($body) || !isset($body['data']) || !is_array($body['data'])) return null;
        $live = array();
        foreach ($body['data'] as $a) {
            if (!empty($a['symbol']) && !empty($a['live'])) $live[] = strtolower((string) $a['symbol']);
        }
        set_transient($key, $live, 10 * MINUTE_IN_SECONDS);
        return $live;
    }

    /**
     * The coins to show a customer: the merchant's ticked coins (nothing ticked
     * = the defaults), minus anything the account cannot settle right now.
     * Sandbox testnet coins are shown to shop managers only.
     *
     * @return array ticker => label
     */
    public static function offered($api_url, $selected) {
        $selected = self::sanitize_list($selected);
        if (!$selected) $selected = self::sanitize_list(self::DEFAULTS);
        $live = self::live_symbols($api_url);
        $can_test = function_exists('current_user_can') && current_user_can('manage_woocommerce');
        $out = array();
        foreach (self::catalogue() as $ticker => $c) {
            if (!in_array((string) $ticker, $selected, true)) continue;
            if (self::is_testnet($ticker)) {
                if ($can_test) $out[$ticker] = $c[2];
                continue;
            }
            if (is_array($live) && !in_array($c[0], $live, true)) continue;
            $out[$ticker] = $c[2];
        }
        return apply_filters('receivify_checkout_coins', $out);
    }

    /**
     * One-time settings migration to 1.3.0. Before 1.3.0:
     *   - `asset` = a ticker  -> one fixed coin   => coin_mode "fixed" (kept);
     *   - `asset` = ''        -> customer chooses from `assets_offered`
     *                            (empty = all 26 curated coins)
     *                                             => coin_mode "choose" with
     *                                                assets_enabled = that set.
     * A 1.0/1.1 install whose only setting was `asset` (default btc) lands on
     * "fixed: btc" — exactly what it did before. Run by Receivify_Settings::migrate().
     */
    public static function migrate_settings() {
        $settings = get_option('woocommerce_receivify_settings', null);
        if (!is_array($settings) || isset($settings['coin_mode'])) return;
        $asset = isset($settings['asset']) ? (string) $settings['asset'] : 'btc';
        if ($asset !== '' && self::resolve($asset)) {
            $settings['coin_mode'] = 'fixed';
            $settings['asset'] = $asset;
            $settings['assets_enabled'] = self::sanitize_list(array_merge(array($asset), self::DEFAULTS));
        } else {
            $settings['coin_mode'] = 'choose';
            $settings['asset'] = '';
            $offered = isset($settings['assets_offered']) ? self::sanitize_list($settings['assets_offered']) : array();
            $settings['assets_enabled'] = $offered ? $offered : self::sanitize_list(self::LEGACY_ALL);
        }
        update_option('woocommerce_receivify_settings', $settings);
    }
}
