<?php
/**
 * Updates from Sefid itself, for the copy downloaded from a Sefid panel only (includes/panel-copy.php loads it); the
 * WordPress.org copy is updated by WordPress.org and does not have this file.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SEFID_UPDATE_T', 'sefid_update_info'); // the latest version, kept for some hours

/** Saved settings or a deactivation: the next check asks again. */
function sefid_update_forget() {
    if (empty($GLOBALS['sefid_own_write'])) delete_transient(SEFID_UPDATE_T);
}
add_action('update_option_' . SEFID_OPT, 'sefid_update_forget');
register_deactivation_hook(dirname(__DIR__) . '/sefid-kit.php', 'sefid_update_forget');

/** Latest version info, cached for hours; only fetched when WordPress checks. */
function sefid_update_info() {
    $cached = get_transient(SEFID_UPDATE_T);
    if ($cached !== false) return ($cached === 'none') ? null : $cached;
    $base = rtrim(sefid_opt('api_base'), '/');
    if (!$base) return null;
    $res = wp_remote_get($base . '/api/plugin/wp/info', array('timeout' => 5, 'sslverify' => true));
    if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
        set_transient(SEFID_UPDATE_T, 'none', 2 * HOUR_IN_SECONDS);
        return null;
    }
    $info = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($info) || empty($info['version'])) {
        set_transient(SEFID_UPDATE_T, 'none', 2 * HOUR_IN_SECONDS);
        return null;
    }
    set_transient(SEFID_UPDATE_T, $info, 6 * HOUR_IN_SECONDS);
    return $info;
}

/** Offer the new version on the Plugins screen. */
function sefid_check_update($transient) {
    if (!is_object($transient) || empty($transient->checked)) return $transient;
    $info = sefid_update_info();
    if (!$info) return $transient;
    $file = plugin_basename(dirname(__DIR__) . '/sefid-kit.php'); // WordPress knows a plugin by its main file
    $cur = isset($transient->checked[$file]) ? $transient->checked[$file] : SEFID_VERSION;
    if (version_compare($info['version'], $cur, '>')) {
        $transient->response[$file] = (object) array(
            'slug'         => 'sefid-kit',
            'plugin'       => $file,
            'new_version'  => $info['version'],
            'package'      => isset($info['download_url']) ? $info['download_url'] : '',
            'url'          => isset($info['homepage']) ? $info['homepage'] : 'https://sefid.dev',
            'tested'       => isset($info['tested']) ? $info['tested'] : '',
            'requires_php' => isset($info['requires_php']) ? $info['requires_php'] : '',
        );
    } else {
        $transient->no_update[$file] = (object) array(
            'slug' => 'sefid-kit', 'plugin' => $file, 'new_version' => $cur, 'package' => '', 'url' => 'https://sefid.dev',
        );
    }
    return $transient;
}
add_filter('pre_set_site_transient_update_plugins', 'sefid_check_update');

/** Details for the "View details" popup. */
function sefid_plugins_api($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'sefid-kit') return $result;
    $info = sefid_update_info();
    if (!$info) return $result;
    return (object) array(
        'name'          => isset($info['name']) ? $info['name'] : 'Sefid DCP for WooCommerce',
        'slug'          => 'sefid-kit',
        'version'       => $info['version'],
        'author'        => isset($info['author']) ? $info['author'] : 'sefid.dev',
        'homepage'      => isset($info['homepage']) ? $info['homepage'] : 'https://sefid.dev',
        'requires'      => isset($info['requires']) ? $info['requires'] : '',
        'tested'        => isset($info['tested']) ? $info['tested'] : '',
        'requires_php'  => isset($info['requires_php']) ? $info['requires_php'] : '',
        'download_link' => isset($info['download_url']) ? $info['download_url'] : '',
        'sections'      => array('description' => __('The Sefid AI assistant for WooCommerce — chat, product sync and order tracking.', 'sefid-dcp-for-woocommerce')),
    );
}
add_filter('plugins_api', 'sefid_plugins_api', 20, 3);
