<?php
/**
 * Deactivating the plugin leaves its data alone; deleting it removes all of it. An order keeps what belongs to the
 * sale: the terms the customer said yes to, their consent, and where the order came from.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/** Another copy of this plugin (from a Sefid panel, or from WordPress.org) is switched on here and uses the same settings. */
function sefid_uninstall_other_copy() {
    $on = (array) get_option('active_plugins', array());
    if (is_multisite()) $on = array_merge($on, array_keys((array) get_site_option('active_sitewide_plugins', array())));
    return (bool) preg_grep('#/sefid-(kit|dcp-for-woocommerce)\.php$#', $on);
}

function sefid_uninstall_cleanup() {
    global $wpdb;

    if (sefid_uninstall_other_copy()) return;

    $options = array(
        'sefid_kit',               // the settings and the state of the product sync
        'sefid_oa_keys',           // the shop's own DCP keys
        'sefid_oa_keys_prev',      // the keys before a change of them
        'sefid_oa_pins',           // the keys of the agents it knows
        'sefid_oa_seen_v',         // the version of the table below
        'sefid_dcp_clear_reasons', // how often carts were emptied for each reason
        'sefid_wp_kit_options',    // the three rows of the versions before 3.0
        'sefid_initial_synced',
        'sefid_sync_page',
    );
    foreach ($options as $name) delete_option($name);

    // the hourly ticket keys, and every cached value: checks of the connection, counters, guests' carts, nonces
    foreach (array('sefid_oa_tk_', '_transient_sefid_', '_transient_timeout_sefid_') as $start) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($start) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    // the nonces already used
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sefid_oa_seen"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    // customers: addresses added from a chat, codes on their cart, agents they cut off; products: who waits for them
    foreach (array('_sefid_addresses', '_sefid_cart_coupons', '_sefid_oa_revoked') as $key) delete_metadata('user', 0, $key, '', true);
    delete_metadata('post', 0, '_sefid_stock_notify', '', true);

    foreach (array('sefid_kit_sync_batch', 'sefid_kit_sync_retry', 'sefid_later', 'sefid_stock_back', 'sefid_guest_tell', 'sefid_wp_kit_sync_batch') as $hook) {
        wp_unschedule_hook($hook);
    }
    if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions('sefid_guest_tell');
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $sefid_blog) {
        switch_to_blog($sefid_blog);
        sefid_uninstall_cleanup();
        restore_current_blog();
    }
} else {
    sefid_uninstall_cleanup();
}
