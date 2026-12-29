<?php
/**
 * One Receivify API call, over the WordPress HTTP API.
 *
 * Returns the decoded JSON body, or a WP_Error whose code is the API's own
 * error code (`asset_unavailable`, `already_exists`, `unauthorized`…) and whose
 * message is its `detail`. Logged (when debug logging is on) without the key.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Api {
    const DEFAULT_URL = 'https://receivify.io';

    /**
     * The only base URLs the plugin will talk to: HTTPS, a public host that
     * passes wp_http_validate_url() (no localhost / private / reserved IPs),
     * no credentials, query or fragment. Anything else falls back to Receivify.
     */
    public static function safe_base_url($url) {
        $url = trim((string) $url);
        if ($url === '') return self::DEFAULT_URL;
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || !isset($parts['scheme']) || strtolower($parts['scheme']) !== 'https') return self::DEFAULT_URL;
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return self::DEFAULT_URL;
        if (!wp_http_validate_url($url)) return self::DEFAULT_URL;
        $base = 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        if (!empty($parts['path'])) $base .= '/' . trim(preg_replace('#[^A-Za-z0-9/_\-.]#', '', $parts['path']), '/');
        return untrailingslashit(esc_url_raw($base, array('https')));
    }

    /**
     * @param string      $api_url base URL, no trailing slash needed
     * @param string      $api_key Bearer key ('' = public call)
     * @param string      $method  GET|POST
     * @param string      $path    e.g. /api/v1/invoices
     * @param array|null  $body    JSON body
     * @param string|null $idem    Idempotency-Key
     * @return array|WP_Error
     */
    /**
     * Sanitize decoded JSON (webhooks, API responses, imports) before use:
     * keys keep only [A-Za-z0-9_.-], strings are sanitized (URLs with
     * esc_url_raw, multi-line text with sanitize_textarea_field), numbers and
     * booleans are kept as they are, anything else is dropped.
     */
    public static function sanitize_payload($value, $multiline = false, $depth = 0) {
        if ($depth > 12) return null;
        if (is_array($value)) {
            $out = array();
            foreach ($value as $k => $v) {
                $key = is_int($k) ? $k : preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $k);
                if ($key === '') continue;
                if (is_string($v) && is_string($key) && preg_match('/(^|_)url$/i', $key) && preg_match('#^https?://#i', $v)) {
                    $out[$key] = esc_url_raw($v);
                } else {
                    $out[$key] = self::sanitize_payload($v, $multiline, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($value)) return $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) return $value;
        return null;
    }

    public static function request($api_url, $api_key, $method, $path, $body = null, $idem = null) {
        $headers = array('Accept' => 'application/json');
        if ((string) $api_key !== '') $headers['Authorization'] = 'Bearer ' . $api_key;
        $args = array('method' => $method, 'timeout' => 30, 'headers' => $headers);
        if ($body !== null || $method === 'POST') {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body === null ? new stdClass() : $body);
        }
        if ($idem) $args['headers']['Idempotency-Key'] = $idem;

        $url = self::safe_base_url($api_url) . $path;
        $res = wp_safe_remote_request($url, $args);
        if (is_wp_error($res)) {
            Receivify_Logger::log('error', 'API ' . $method . ' ' . $path . ' failed.', array('error' => $res->get_error_message()));
            return $res;
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $data = self::sanitize_payload(json_decode(wp_remote_retrieve_body($res), true));
        if ($code >= 400) {
            $err = is_array($data) && !empty($data['error']) ? (string) $data['error'] : 'http_' . $code;
            /* translators: %d: HTTP status code */
            $detail = is_array($data) && !empty($data['detail']) ? (string) $data['detail'] : sprintf(__('Receivify returned HTTP %d.', 'receivify-payments'), $code);
            Receivify_Logger::log('warning', 'API ' . $method . ' ' . $path . ' -> HTTP ' . $code, array('error' => $err, 'detail' => $detail));
            return new WP_Error($err, $detail, array('status' => $code));
        }
        Receivify_Logger::log('debug', 'API ' . $method . ' ' . $path . ' -> HTTP ' . $code);
        return is_array($data) ? $data : new WP_Error('bad_response', __('Unreadable response from Receivify.', 'receivify-payments'));
    }
}
