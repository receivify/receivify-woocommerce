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
    /**
     * @param string      $api_url base URL, no trailing slash needed
     * @param string      $api_key Bearer key ('' = public call)
     * @param string      $method  GET|POST
     * @param string      $path    e.g. /api/v1/invoices
     * @param array|null  $body    JSON body
     * @param string|null $idem    Idempotency-Key
     * @return array|WP_Error
     */
    public static function request($api_url, $api_key, $method, $path, $body = null, $idem = null) {
        $headers = array('Accept' => 'application/json');
        if ((string) $api_key !== '') $headers['Authorization'] = 'Bearer ' . $api_key;
        $args = array('method' => $method, 'timeout' => 30, 'headers' => $headers);
        if ($body !== null || $method === 'POST') {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body === null ? new stdClass() : $body);
        }
        if ($idem) $args['headers']['Idempotency-Key'] = $idem;

        $url = rtrim((string) $api_url, '/') . $path;
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            Receivify_Logger::log('error', 'API ' . $method . ' ' . $path . ' failed.', array('error' => $res->get_error_message()));
            return $res;
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $data = json_decode(wp_remote_retrieve_body($res), true);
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
