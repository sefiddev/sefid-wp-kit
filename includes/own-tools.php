<?php
/**
 * A shop's own tools over DCP (DCP §5.1 and Appendix A), and WordPress's privacy tools.
 *
 * Three built in, under DCP's common names: stock.notify (e-mail the customer when a product is back), refund.request
 * (a note on the customer's own order for the shop's people) and request.open (an e-mail to the shop's address). Any
 * other plugin adds its own with the `sefid_dcp_tools` filter:
 *
 *   add_filter('sefid_dcp_tools', function ($tools) {
 *       $tools[] = array('name' => 'booking.slots', 'when' => 'When the customer wants free times.', 'writes' => false,
 *           'inputSchema' => array('type' => 'object', 'properties' => array('service' => array('type' => 'string'))),
 *           'handle' => function ($args, $user_id) { return array('ok' => true, 'slots' => array()); });
 *       return $tools;
 *   });
 *
 * A handler returns array('ok' => true, ...data) or array('ok' => false, 'error' => 'code'). A tool that writes is
 * marked confirm yes, so the agent asks the customer first, and takes calls only from the agents this shop knows; one
 * that only reads and needs no sign-in is open to everybody. Limits: 30 tools, `when` under 400 characters, a schema
 * under 4 KB; a tool past them is left out, never half-offered.
 */

if (!defined('ABSPATH')) exit;

/** The built-in own tools and the ones other plugins add, checked. */
function sefid_own_tools() {
    $tools = array(
        array('name' => 'stock.notify', 'writes' => true, 'signin' => true, 'when' => 'When the customer wants an e-mail once an out-of-stock product is back.',
            'inputSchema' => array('type' => 'object', 'properties' => array('product' => array('type' => 'string')), 'required' => array('product')), 'handle' => 'sefid_own_stock_notify'),
        array('name' => 'refund.request', 'writes' => true, 'signin' => true, 'when' => 'When the customer asks for their money back on one of their orders.',
            'inputSchema' => array('type' => 'object', 'properties' => array('order' => array('type' => 'string'), 'reason' => array('type' => 'string', 'maxLength' => 500)), 'required' => array('order', 'reason')), 'handle' => 'sefid_own_refund_request'),
        array('name' => 'request.open', 'writes' => true, 'signin' => false, 'when' => 'When the customer wants to leave a message for the shop\'s people.',
            'inputSchema' => array('type' => 'object', 'properties' => array('subject' => array('type' => 'string', 'maxLength' => 200), 'text' => array('type' => 'string', 'maxLength' => 2000), 'email' => array('type' => 'string', 'format' => 'email')), 'required' => array('subject', 'text')), 'handle' => 'sefid_own_request_open'),
    );
    $tools = apply_filters('sefid_dcp_tools', $tools);
    $out = array();
    $seen = array();
    foreach ((array) $tools as $t) {
        if (count($out) >= 30) break;
        if (!is_array($t)) continue;
        $name = isset($t['name']) ? (string) $t['name'] : '';
        $when = isset($t['when']) ? (string) $t['when'] : '';
        $schema = isset($t['inputSchema']) ? $t['inputSchema'] : array('type' => 'object');
        if ($name === '' || isset($seen[$name]) || !preg_match('/^[a-z][a-z0-9_.-]{0,63}$/', $name)) continue;
        if ($when === '' || mb_strlen($when, 'UTF-8') > 400 || strlen((string) wp_json_encode($schema)) > 4096) continue;
        if (!isset($t['handle']) || !is_callable($t['handle'])) continue;
        $seen[$name] = true;
        $out[] = array('name' => $name, 'when' => $when, 'inputSchema' => $schema, 'writes' => !empty($t['writes']), 'signin' => !empty($t['signin']), 'handle' => $t['handle']);
    }
    return $out;
}

/** stock.notify: the customer is e-mailed once when the product is in stock again (sefid_own_stock_back). */
function sefid_own_stock_notify($args, $uid) {
    if (!$uid) return array('ok' => false, 'error' => 'not_signed_in');
    $prod = function_exists('wc_get_product') ? wc_get_product(absint(preg_replace('/^live:/', '', sefid_word($args['product'] ?? '')))) : null;
    if (!function_exists('sefid_product_public') || !sefid_product_public($prod)) return array('ok' => false, 'error' => 'not_found');
    if ($prod->is_in_stock()) return array('ok' => false, 'error' => 'in_stock');
    $list = get_post_meta($prod->get_id(), '_sefid_stock_notify', true);
    $list = is_array($list) ? $list : array();
    if (!in_array((int) $uid, $list, true)) {
        if (count($list) >= 1000) return array('ok' => false, 'error' => 'limited');
        $list[] = (int) $uid;
        update_post_meta($prod->get_id(), '_sefid_stock_notify', $list);
    }
    return array('ok' => true, 'product' => (string) $prod->get_id(), 'notify' => 'email');
}

/** A product came back in stock: the e-mails go out on cron, so whoever changed the stock does not wait for them. */
function sefid_own_stock_back($product_id, $status) {
    if ($status !== 'instock' || !get_post_meta($product_id, '_sefid_stock_notify', true)) return;
    if (!wp_next_scheduled('sefid_stock_back', array((int) $product_id))) wp_schedule_single_event(time(), 'sefid_stock_back', array((int) $product_id));
}
add_action('woocommerce_product_set_stock_status', 'sefid_own_stock_back', 20, 2);
add_action('woocommerce_variation_set_stock_status', 'sefid_own_stock_back', 20, 2);

/** Each customer who asked is e-mailed once, 50 in a run, and leaves the list before their e-mail goes. */
function sefid_own_stock_mail($product_id) {
    $prod = function_exists('wc_get_product') ? wc_get_product((int) $product_id) : null;
    $list = get_post_meta((int) $product_id, '_sefid_stock_notify', true);
    if (!is_array($list) || !$list || !sefid_product_public($prod) || !$prod->is_in_stock()) return;
    $now = array_splice($list, 0, 50);
    if ($list) {
        update_post_meta((int) $product_id, '_sefid_stock_notify', $list);
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'sefid_stock_back', array((int) $product_id));
    } else {
        delete_post_meta((int) $product_id, '_sefid_stock_notify');
    }
    $title = wp_strip_all_tags($prod->get_name());
    foreach ($now as $uid) {
        $u = get_userdata((int) $uid);
        if (!$u || !is_email($u->user_email)) continue;
        /* translators: %s: product name */
        wp_mail($u->user_email, sprintf(__('%s is back in stock', 'sefid-dcp-for-woocommerce'), $title), $title . "\n" . $prod->get_permalink());
    }
}
add_action('sefid_stock_back', 'sefid_own_stock_mail');

/** refund.request: a note on the customer's own order for the shop's people; the shop decides, nothing is refunded here. */
function sefid_own_refund_request($args, $uid) {
    if (!$uid) return array('ok' => false, 'error' => 'not_signed_in');
    $order = function_exists('wc_get_order') ? wc_get_order(absint(preg_replace('/[^0-9]/', '', sefid_word($args['order'] ?? '')))) : null;
    if (!$order || (int) $order->get_customer_id() !== (int) $uid) return array('ok' => false, 'error' => 'not_found');
    if ($order->get_meta('_sefid_refund_requested')) return array('ok' => true, 'order' => (string) $order->get_id(), 'already' => true);
    $reason = sanitize_textarea_field(mb_substr(sefid_word($args['reason'] ?? ''), 0, 500, 'UTF-8'));
    $order->update_meta_data('_sefid_refund_requested', time());
    $order->save();
    /* translators: %s: the customer's reason */
    $order->add_order_note(sprintf(__('The customer asked for a refund through an AI agent: %s', 'sefid-dcp-for-woocommerce'), $reason), 0, false);
    do_action('sefid_refund_requested', $order->get_id(), $reason);
    return array('ok' => true, 'order' => (string) $order->get_id());
}

/** request.open: an e-mail to the shop's address with the customer's message, at most 5 an hour from one customer and 30 in all. */
function sefid_own_request_open($args, $uid) {
    $subject = sanitize_text_field(mb_substr(sefid_word($args['subject'] ?? ''), 0, 200, 'UTF-8'));
    $text = sanitize_textarea_field(mb_substr(sefid_word($args['text'] ?? ''), 0, 2000, 'UTF-8'));
    if ($subject === '' || $text === '') return array('ok' => false, 'error' => 'missing');
    foreach ($uid ? array('sefid_requests' => 30, 'sefid_requests_' . (int) $uid => 5) : array('sefid_requests' => 30) as $key => $most) {
        $n = (int) get_transient($key);
        if ($n >= $most) return array('ok' => false, 'error' => 'limited');
        set_transient($key, $n + 1, HOUR_IN_SECONDS);
    }
    $from = '';
    if ($uid && ($u = get_userdata((int) $uid))) $from = $u->user_email;
    elseif (isset($args['email']) && is_string($args['email']) && is_email($args['email'])) $from = sanitize_email($args['email']);
    $headers = $from ? array('Reply-To: ' . $from) : array();
    /* translators: %s: the subject the customer gave */
    $sent = wp_mail(get_option('admin_email'), sprintf(__('A request through an AI agent: %s', 'sefid-dcp-for-woocommerce'), $subject), $text, $headers);
    return $sent ? array('ok' => true) : array('ok' => false, 'error' => 'not_sent');
}

/* ── WordPress's privacy tools ───────────────────────────────────────── */

/** A suggested paragraph for the site's privacy policy: what readme.txt says under «External services», in short. */
function sefid_privacy_policy_text() {
    if (!function_exists('wp_add_privacy_policy_content')) return;
    $t = '<p>' . esc_html__('This store uses Sefid, an AI assistant service. The chat is loaded from Sefid, so, as with any file on the web, Sefid sees the IP address and the browser of a visitor whose page shows it. When a visitor writes in the chat, Sefid receives their messages and, if they are signed in, their user ID, name, mobile number and e-mail, so it can answer about their own orders. If the store uses order tracking in the chat, the number, status, items, total and phone number of an order are sent to Sefid when its status changes. An AI agent the customer uses can see their orders, cart and saved addresses here only after they signed in to it, and places an order only after they said yes.', 'sefid-dcp-for-woocommerce') . '</p>';
    wp_add_privacy_policy_content('Sefid DCP for WooCommerce', wp_kses_post($t));
}
add_action('admin_init', 'sefid_privacy_policy_text');

/** The customer behind an e-mail address, and the products they asked to hear about (stock.notify). */
function sefid_privacy_products_of($email) {
    $u = get_user_by('email', $email);
    if (!$u) return array(0, array());
    global $wpdb;
    $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", '_sefid_stock_notify')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $mine = array();
    foreach ($ids as $id) {
        $list = get_post_meta((int) $id, '_sefid_stock_notify', true);
        if (is_array($list) && in_array((int) $u->ID, $list, true)) $mine[] = (int) $id;
    }
    return array((int) $u->ID, $mine);
}

/** What the plugin keeps about a customer of its own: addresses added from a chat, codes on their cart, agents they cut off, back-in-stock e-mails. */
function sefid_privacy_export($email, $page = 1) {
    list($uid, $mine) = sefid_privacy_products_of($email);
    $data = array();
    $add = function ($group, $label, $id, $fields) use (&$data) {
        $rows = array();
        foreach ($fields as $name => $value) $rows[] = array('name' => $name, 'value' => $value);
        $data[] = array('group_id' => $group, 'group_label' => $label, 'item_id' => $group . '-' . $id, 'data' => $rows);
    };
    foreach ($mine as $id) $add('sefid-stock-notify', __('Back-in-stock e-mails', 'sefid-dcp-for-woocommerce'), $id, array(__('Product', 'sefid-dcp-for-woocommerce') => get_the_title($id)));
    if ($uid) {
        $addresses = get_user_meta($uid, '_sefid_addresses', true);
        foreach (is_array($addresses) ? $addresses : array() as $i => $a) {
            if (is_array($a)) $add('sefid-addresses', __('Addresses added in the chat', 'sefid-dcp-for-woocommerce'), $i, array_filter(array_diff_key($a, array('id' => 1)), 'is_scalar'));
        }
        $codes = get_user_meta($uid, '_sefid_cart_coupons', true);
        if (is_array($codes) && $codes) $add('sefid-coupons', __('Coupon codes on the cart', 'sefid-dcp-for-woocommerce'), $uid, array(__('Codes', 'sefid-dcp-for-woocommerce') => implode(', ', $codes)));
        $cut = get_user_meta($uid, '_sefid_oa_revoked', true);
        if (is_array($cut) && $cut) $add('sefid-agents', __('AI agents the customer cut off', 'sefid-dcp-for-woocommerce'), $uid, array(__('Dates', 'sefid-dcp-for-woocommerce') => implode(', ', array_map(function ($t) { return gmdate('Y-m-d', (int) $t); }, $cut))));
    }
    return array('data' => $data, 'done' => true);
}

function sefid_privacy_erase($email, $page = 1) {
    list($uid, $mine) = sefid_privacy_products_of($email);
    $removed = count($mine) > 0;
    foreach ($mine as $id) {
        $list = array_values(array_diff((array) get_post_meta($id, '_sefid_stock_notify', true), array($uid)));
        if ($list) update_post_meta($id, '_sefid_stock_notify', $list);
        else delete_post_meta($id, '_sefid_stock_notify');
    }
    foreach ($uid ? array('_sefid_addresses', '_sefid_cart_coupons') : array() as $key) {
        if (delete_user_meta($uid, $key)) $removed = true;
    }
    // which agents they cut off stays while the account does: erasing it would let those agents in again
    $kept = $uid && get_user_meta($uid, '_sefid_oa_revoked', true);
    return array('items_removed' => $removed, 'items_retained' => (bool) $kept,
        'messages' => $kept ? array(__('The list of AI agents this customer cut off is kept with the account, so they stay cut off.', 'sefid-dcp-for-woocommerce')) : array(), 'done' => true);
}

// on an order the plugin adds the chat it came from and the terms the customer said yes to; both leave with WooCommerce's own erasing
add_filter('woocommerce_privacy_remove_order_personal_data_meta', function ($meta) {
    return array_merge((array) $meta, array('_sefid_conversation' => 'text', '_sefid_quote' => 'text'));
});

add_filter('wp_privacy_personal_data_exporters', function ($e) {
    $e['sefid-dcp'] = array('exporter_friendly_name' => 'Sefid DCP for WooCommerce', 'callback' => 'sefid_privacy_export');
    return $e;
});
add_filter('wp_privacy_personal_data_erasers', function ($e) {
    $e['sefid-dcp'] = array('eraser_friendly_name' => 'Sefid DCP for WooCommerce', 'callback' => 'sefid_privacy_erase');
    return $e;
});
