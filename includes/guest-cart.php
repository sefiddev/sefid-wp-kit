<?php
/**
 * A cart for somebody who is not signed in at the shop (DCP §9.1, a guest's cart). An agent that shops for a
 * person carries a handle of its own; the lines wait here under it for a day, and nothing of the person is kept, only
 * products and quantities. The cart comes with `continue`: a link to this shop that puts the same lines into the
 * visitor's own WooCommerce cart and opens the shop's checkout, where they give their address and pay as always.
 *
 * When that visit ends in an order, Sefid is told which cart it came from: the order's number, its sum and whether it is
 * paid, never who bought. That is how the shop's owner sees that an agent brought a sale.
 */

if (!defined('ABSPATH')) {
    exit;
}

const SEFID_GUEST_PARAM = 'sefid-cart';

/** The guest a tool call is for, set for the length of one call like sefid_ability_user: its place in the store, and the agent's own handle. */
function sefid_guest($set = null) {
    static $g = null;
    if ($set !== null) $g = $set ? $set : null;
    return $g;
}

/** A handle as DCP writes it: 32 characters an agent made for this shop alone. The place it opens cannot be worked out from it outside this shop. */
function sefid_guest_of($agent, $handle) {
    if (!is_string($handle) || !preg_match('/^[A-Za-z0-9_-]{32}$/', $handle)) return null;
    return array('key' => substr(hash_hmac('sha256', 'guest cart|' . $agent . '|' . $handle, wp_salt('auth')), 0, 40), 'handle' => $handle, 'agent' => (string) $agent);
}

function sefid_guest_read($key) {
    $v = preg_match('/^[0-9a-f]{40}$/', (string) $key) ? get_transient('sefid_gc_' . $key) : false;
    return is_array($v) && isset($v['cart']) && is_array($v['cart']) ? $v : null;
}

function sefid_guest_cart($g) {
    $v = sefid_guest_read($g['key']);
    return $v ? $v['cart'] : array();
}

function sefid_guest_write($g, $cart) {
    if (!$cart) {
        delete_transient('sefid_gc_' . $g['key']);
        return;
    }
    // a guest's cart is a wish, not a warehouse: at most 50 kinds of things
    set_transient('sefid_gc_' . $g['key'], array('cart' => array_slice($cart, 0, 50, true), 'handle' => $g['handle'], 'agent' => $g['agent']), DAY_IN_SECONDS);
}

/** The link that finishes it: the shop's own checkout page, which no page cache keeps. */
function sefid_guest_continue($g) {
    $url = function_exists('wc_get_checkout_url') ? (string) wc_get_checkout_url() : '';
    return strpos($url, 'https://') === 0 ? add_query_arg(SEFID_GUEST_PARAM, $g['key'], $url) : '';
}

/** cart.merge (DCP §9.1): the guest's lines join the cart of the customer who signed in; what they already had stays as it was. */
function sefid_store_cart_merge($request) {
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $p = sefid_store_body($request);
    $was = sefid_guest();
    $g = sefid_guest_of($was ? $was['agent'] : '', isset($p['guest']) ? $p['guest'] : null);
    $cart = sefid_cart_read($uid);
    if ($g) {
        foreach (sefid_guest_cart($g) as $key => $line) if (!isset($cart[$key])) $cart[$key] = $line;
        sefid_guest_write($g, array());
        sefid_cart_write($uid, $cart);
    }
    return sefid_store_ok(sefid_cart_view($cart, $uid));
}

/** The buyer opens the link: their own cart gets the lines (once, however often they press), and the checkout opens clean. */
function sefid_guest_arrive() {
    if (empty($_GET[SEFID_GUEST_PARAM]) || !is_string($_GET[SEFID_GUEST_PARAM]) || !function_exists('WC') || !WC()->cart || is_admin()) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- an unguessable key, and all it does is put public products into the visitor's own cart
    $key = sanitize_text_field(wp_unslash($_GET[SEFID_GUEST_PARAM])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $v = sefid_guest_read($key);
    $in = 0;
    foreach ($v ? $v['cart'] : array() as $line) {
        $pid = absint($line['product_id']);
        $vid = absint($line['variation_id']);
        $prod = wc_get_product($vid ? $vid : $pid);
        if (!sefid_product_public($prod) || !$prod->is_purchasable()) continue;
        $attrs = $vid && method_exists($prod, 'get_variation_attributes') ? $prod->get_variation_attributes() : array();
        $qty = max(1, intval($line['quantity']));
        $id = WC()->cart->generate_cart_id($pid, $vid, $attrs);
        $have = WC()->cart->find_product_in_cart($id);
        if ($have) {
            $now = WC()->cart->get_cart_item($have);
            if (intval($now['quantity']) < $qty) WC()->cart->set_quantity($have, $qty);
            $in++;
        } elseif (WC()->cart->add_to_cart($pid, $qty, $vid, $attrs)) {
            $in++;
        }
    }
    if ($in && WC()->session) WC()->session->set('sefid_from', array('handle' => $v['handle'], 'agent' => $v['agent']));
    if (!$in && function_exists('wc_add_notice')) wc_add_notice(__('This cart is over. Please choose the products again.', 'sefid-dcp-for-woocommerce'), 'notice');
    nocache_headers();
    wp_safe_redirect($in ? wc_get_checkout_url() : wc_get_cart_url(), 303);
    exit;
}
add_action('wp_loaded', 'sefid_guest_arrive', 21);

/** The order keeps which agent's cart it came from. */
function sefid_guest_ordered($order) {
    if (!is_a($order, 'WC_Order') || !function_exists('WC') || !WC()->session) return;
    $from = WC()->session->get('sefid_from');
    if (!is_array($from) || empty($from['handle'])) return;
    $order->update_meta_data('_sefid_from', $from);
    $order->save();
    WC()->session->set('sefid_from', null);
    sefid_guest_tell_later($order);
}
add_action('woocommerce_checkout_order_processed', function ($id, $posted = null, $order = null) { sefid_guest_ordered($order ? $order : wc_get_order($id)); }, 20, 3);
add_action('woocommerce_store_api_checkout_order_processed', 'sefid_guest_ordered', 20, 1);

/** By WooCommerce's own queue, or on WordPress's cron: the buyer never waits for Sefid. */
function sefid_guest_tell_later($order) {
    if (!is_array($order->get_meta('_sefid_from'))) return;
    if (function_exists('as_enqueue_async_action')) as_enqueue_async_action('sefid_guest_tell', array($order->get_id()), 'sefid', true);
    else wp_schedule_single_event(time(), 'sefid_guest_tell', array($order->get_id()));
}
add_action('sefid_guest_tell', 'sefid_guest_tell');

/** Sefid hears of it twice at most: when the order is made, and when it is paid. No name, address, phone or email goes. */
function sefid_guest_tell($order) {
    $order = is_object($order) ? $order : wc_get_order(absint($order));
    if (!$order) return;
    $from = $order->get_meta('_sefid_from');
    if (!is_array($from) || empty($from['handle']) || !function_exists('sefid_send')) return;
    $paid = $order->is_paid();
    if ($order->get_meta('_sefid_from_told') === ($paid ? 'paid' : 'made')) return;
    $order->update_meta_data('_sefid_from_told', $paid ? 'paid' : 'made');
    $order->save();
    sefid_send('POST', '/api/ingest/agent-order', array('guest' => (string) $from['handle'], 'orderId' => (string) $order->get_order_number(),
        'total' => sefid_dcp_int((float) $order->get_total()), 'currency' => (string) $order->get_currency(), 'paid' => $paid));
}
add_action('woocommerce_order_status_changed', function ($id, $was, $now, $order = null) {
    $order = $order ? $order : wc_get_order($id);
    if ($order && $order->is_paid()) sefid_guest_tell_later($order);
}, 35, 4);
