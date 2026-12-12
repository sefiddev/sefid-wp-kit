<?php
/**
 * Remove every trace of the plugin on uninstall.
 *
 * Deactivating leaves data alone; uninstalling must not. Legacy names from before the
 * options were consolidated are cleaned up too, so an old install ends up just as tidy.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function sefid_uninstall_cleanup() {
    $options = array(
        'sefid_kit',              // current: one row for settings and sync state
        'sefid_wp_kit_options',   // legacy
        'sefid_initial_synced',   // legacy
        'sefid_sync_page',        // legacy
        // 3.10.0: the shop's DCP keys (its private identity and session keys), the previous key of a rotation and the
        // agents' pinned keys were left behind on uninstall until now
        'sefid_oa_keys',
        'sefid_oa_keys_prev',
        'sefid_oa_pins',
        'sefid_dcp_clear_reasons', // 3.10.0: the count of each reason carts were emptied for (no person in it)
    );
    foreach ($options as $name) {
        delete_option($name);
    }

    $transients = array('sefid_conn_cache', 'sefid_conn_err', 'sefid_offline', 'sefid_update_info');
    foreach ($transients as $name) {
        delete_transient($name);
    }

    foreach (array('sefid_kit_sync_batch', 'sefid_kit_sync_retry', 'sefid_wp_kit_sync_batch') as $hook) {
        wp_clear_scheduled_hook($hook);
    }

    // 3.8.0: the replay guard's own table (nonces kept a few minutes) and its version
    global $wpdb;
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sefid_oa_seen"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table
    delete_option('sefid_oa_seen_v');
    // 3.10.0: a customer's coupon codes on Sefid's cart and the agents they cut off (orders keep their own quote,
    // consent and attribution: those are the shop's records of its sales)
    if (function_exists('delete_metadata')) {
        delete_metadata('user', 0, '_sefid_cart_coupons', '', true);
        delete_metadata('user', 0, '_sefid_oa_revoked', '', true);
    }
    // 3.10.0: the hourly ticket keys (one option an hour, at most two days of them)
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sefid\\_oa\\_tk\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own option names
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $blog_id) {
        switch_to_blog($blog_id);
        sefid_uninstall_cleanup();
        restore_current_blog();
    }
} else {
    sefid_uninstall_cleanup();
}
