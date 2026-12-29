<?php
/**
 * Only in the copy a shop downloads from its own Sefid panel; the WordPress.org copy does not have this file.
 *
 * That copy comes with the shop's keys already filled in, runs on the shop's own address, takes its updates from Sefid
 * and carries its Persian translation. A copy from WordPress.org has none of these: the owner pastes the keys, and
 * WordPress.org serves the updates and the translations.
 */

if (!defined('ABSPATH')) {
    exit;
}

// the keys Sefid's panel wrote for this shop
if (file_exists(dirname(__DIR__) . '/sefid-config.php')) {
    require_once dirname(__DIR__) . '/sefid-config.php';
}
if (!defined('SEFID_DEFAULT_PUBLIC_KEY'))  define('SEFID_DEFAULT_PUBLIC_KEY', '');
if (!defined('SEFID_DEFAULT_SECRET_KEY'))  define('SEFID_DEFAULT_SECRET_KEY', '');
if (!defined('SEFID_DEFAULT_WIDGET_ID'))   define('SEFID_DEFAULT_WIDGET_ID', '');
if (!defined('SEFID_DEFAULT_LOCK_DOMAIN')) define('SEFID_DEFAULT_LOCK_DOMAIN', '');

/** The panel's keys are this copy's defaults, and what its owner agreed with Sefid when they took the account. */
function sefid_panel_defaults($defaults) {
    return array_merge($defaults, array(
        'share_orders' => '1',
        'phone_signin' => '1',
        'public_key'  => SEFID_DEFAULT_PUBLIC_KEY,
        'secret_key'  => SEFID_DEFAULT_SECRET_KEY,
        'widget_id'   => SEFID_DEFAULT_WIDGET_ID,
        'lock_domain' => SEFID_DEFAULT_LOCK_DOMAIN,
    ));
}
add_filter('sefid_defaults', 'sefid_panel_defaults');
// this copy has always told a customer in the chat how their order stands
add_filter('sefid_order_notices', '__return_true');

/** Keep the panel's keys in the settings: an update replaces the plugin's folder, and the file with the keys goes with it. */
function sefid_persist_baked_config() {
    if (!SEFID_DEFAULT_PUBLIC_KEY || !SEFID_DEFAULT_SECRET_KEY) return;
    // the row itself, not sefid_opt(): that one already answers with the keys of the file
    $row = get_option(SEFID_OPT, array());
    if (is_array($row) && !empty($row['public_key'])) return;
    sefid_opt_set(array(
        'public_key'  => SEFID_DEFAULT_PUBLIC_KEY,
        'secret_key'  => SEFID_DEFAULT_SECRET_KEY,
        'widget_id'   => SEFID_DEFAULT_WIDGET_ID,
        'api_base'    => SEFID_DEFAULT_API_BASE,
        'lock_domain' => SEFID_DEFAULT_LOCK_DOMAIN,
    ));
}
add_action('admin_init', 'sefid_persist_baked_config');
register_activation_hook(dirname(__DIR__) . '/sefid-kit.php', 'sefid_persist_baked_config');

/** Whether this address is the one the copy was made for (its subdomains count). */
function sefid_domain_ok() {
    $lock = strtolower(trim((string) sefid_opt('lock_domain')));
    if ($lock === '') return true;
    $lock = preg_replace('/^www\./', '', $lock);
    $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    $host = preg_replace('/^www\./', '', $host);
    if ($host === '') return true;
    return ($host === $lock) || (strlen($host) > strlen($lock) && substr($host, -(strlen($lock) + 1)) === '.' . $lock);
}
// a copy of the shop on another address (a test site) must not write over the real shop's products in Sefid
add_filter('sefid_active', function ($on) { return $on && sefid_domain_ok(); });

function sefid_domain_notice() {
    if (!current_user_can('manage_options')) return;
    $lock = strtolower(trim((string) sefid_opt('lock_domain')));
    if ($lock === '' || sefid_domain_ok()) return;
    echo '<div class="notice notice-error"><p><strong>' . esc_html__('Sefid:', 'sefid-dcp-for-woocommerce') . '</strong> '
        . esc_html(sprintf(
            /* translators: %s: the site address this copy was made for */
            __('This copy was made for %s, so it stays off here. Download the one for this address from your Sefid panel.', 'sefid-dcp-for-woocommerce'),
            $lock
        )) . '</p></div>';
}
add_action('admin_notices', 'sefid_domain_notice');

require_once __DIR__ . '/updater.php';
require_once __DIR__ . '/languages.php';
