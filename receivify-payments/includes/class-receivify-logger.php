<?php
/**
 * Debug logging through WC_Logger (WooCommerce → Status → Logs, source
 * "receivify"). Off by default: nothing is written unless the merchant ticks
 * "Debug log" in the gateway settings.
 *
 * NEVER LOGS SECRETS. Context arrays are redacted by key name (anything that
 * looks like a key, secret, token, signature, password or authorization
 * header), and long strings are cut. Messages are written by this plugin's own
 * code and never include the API key, webhook secrets or signature header.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Logger {
    const SOURCE = 'receivify';

    /** Is "Debug log" on? Read from the saved settings so it works before the gateway exists. */
    public static function enabled() {
        $settings = get_option('woocommerce_receivify_settings', array());
        return is_array($settings) && isset($settings['debug']) && $settings['debug'] === 'yes';
    }

    /**
     * @param string $level   emergency|alert|critical|error|warning|notice|info|debug
     * @param string $message
     * @param array  $context redacted before writing
     */
    public static function log($level, $message, $context = array()) {
        if (!self::enabled() || !function_exists('wc_get_logger')) return;
        $line = (string) $message;
        if (is_array($context) && $context) {
            $line .= ' ' . wp_json_encode(self::redact($context));
        }
        wc_get_logger()->log($level, $line, array('source' => self::SOURCE));
    }

    /** Replace secret-looking values, recursively; cut long strings. */
    public static function redact($data) {
        if (!is_array($data)) return $data;
        $out = array();
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match('/key|secret|token|signature|password|authorization|whsec|bearer/i', $k)) {
                $out[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $out[$k] = self::redact($v);
            } elseif (is_string($v)) {
                // A value that is itself a credential, whatever its key.
                $out[$k] = preg_match('/^(rcv_(live|test)_|whsec_|Bearer\s)/i', $v) ? '[redacted]' : (strlen($v) > 500 ? substr($v, 0, 500) . '…' : $v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
