<?php
/**
 * Runs when the plugin is DELETED (not merely deactivated) from WP admin.
 *
 * Settings are removed only if the merchant ticked "Delete all Receivify
 * settings when the plugin is deleted" (Developer section). Orders and their
 * Receivify meta are never touched: they are the shop's payment records.
 *
 * The store token (`receivify_store_token`) is removed with the settings. A
 * reinstall then gets a new token, so webhooks for invoices created before the
 * uninstall no longer match an order — that is why this is opt-in.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) exit;

/** Delete this site's Receivify options and transients, if the merchant opted in. */
function receivify_payments_uninstall_site() {
    $settings = get_option('woocommerce_receivify_settings', array());
    if (!is_array($settings) || !isset($settings['delete_data']) || $settings['delete_data'] !== 'yes') return;

    delete_option('woocommerce_receivify_settings');
    delete_option('receivify_settings_version');
    delete_option('receivify_webhook_health');
    delete_option('receivify_store_token');
    delete_option('receivify_payout_state');

    global $wpdb;
    // The live-coin cache (receivify_live_assets_<md5>): transients have no
    // wildcard API, so remove them by name prefix.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall; transients have no wildcard API.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_receivify_live_assets_') . '%',
        $wpdb->esc_like('_transient_timeout_receivify_live_assets_') . '%'
    ));
}

if (is_multisite()) {
    $receivify_site_ids = get_sites(array('fields' => 'ids', 'number' => 0));
    foreach ($receivify_site_ids as $receivify_site_id) {
        switch_to_blog($receivify_site_id);
        receivify_payments_uninstall_site();
        restore_current_blog();
    }
} else {
    receivify_payments_uninstall_site();
}
