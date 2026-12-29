<?php
// The Persian translation of the copy from a Sefid panel (includes/panel-copy.php loads this file); WordPress.org serves
// its own copy's translations by itself.
if (!defined('ABSPATH')) exit;

function sefid_load_textdomain() {
    load_plugin_textdomain('sefid-dcp-for-woocommerce', false, dirname(plugin_basename(dirname(__DIR__) . '/sefid-kit.php')) . '/languages');
}
add_action('init', 'sefid_load_textdomain');
