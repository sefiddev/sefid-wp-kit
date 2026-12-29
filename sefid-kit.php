<?php
/**
 * Plugin Name: Sefid DCP for WooCommerce
 * Plugin URI: https://github.com/sefiddev/sefid-wp-kit
 * Description: Connect your WooCommerce store to Sefid and to AI agents over DCP: an on-page chat, product search, orders and your own custom actions.
 * Version: 3.14.0
 * Requires at least: 5.8
 * Requires PHP: 8.1
 * Author: sefid.dev
 * Author URI: https://sefid.dev
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sefid-dcp-for-woocommerce
 * Domain Path: /languages
 *
 * What the plugin keeps to:
 *  - The secret key stays on the server: no page of the site and no browser ever gets it.
 *  - Nobody waits for Sefid: what the shop has to tell it goes out after the page has been served.
 *  - Whatever it writes to the database is named in uninstall.php and leaves with the plugin.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Two copies of this plugin may be switched on together, the one from a Sefid panel and the one from WordPress.org. They
// share their settings, so only one runs: the panel's, whichever of the two WordPress loads first.
if (defined('SEFID_VERSION')) return;
if (basename(__FILE__, '.php') !== 'sefid-kit') {
    $sefid_on = array_merge((array) get_option('active_plugins', array()), is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', array())) : array());
    foreach (preg_grep('#/sefid-kit\.php$#', $sefid_on) as $sefid_other) {
        if (!file_exists(WP_PLUGIN_DIR . '/' . $sefid_other)) continue;
        add_action('admin_notices', function () {
            if (!current_user_can('activate_plugins')) return;
            echo '<div class="notice notice-warning"><p>' . esc_html__('The copy of this plugin from your Sefid panel is switched on too, and that one is running. Keep one of them and switch the other off.', 'sefid-dcp-for-woocommerce') . '</p></div>';
        });
        return;
    }
}

define('SEFID_VERSION', '3.14.0');
define('SEFID_FILE', __FILE__);

// the settings and the state of the product sync, in one option
define('SEFID_OPT', 'sefid_kit');
define('SEFID_OPT_LEGACY', 'sefid_wp_kit_options');

define('SEFID_SYNC_HOOK', 'sefid_kit_sync_batch');
define('SEFID_RETRY_HOOK', 'sefid_kit_sync_retry');
define('SEFID_LATER_HOOK', 'sefid_later');

// caches, each with an end
define('SEFID_OFFLINE_T', 'sefid_offline');    // Sefid did not answer: no call for five minutes
define('SEFID_CONN_T', 'sefid_conn_cache');    // the last connection check
define('SEFID_CONN_ERR_T', 'sefid_conn_err');  // why it failed

// Sefid's two services. A shop is known to one of them; the owner pastes the keys and sefid_find_region finds which.
define('SEFID_API_IRAN', 'https://api.sefid.dev');
define('SEFID_API_EU', 'https://eu.sefid.dev');

require_once __DIR__ . '/includes/kit.php';
