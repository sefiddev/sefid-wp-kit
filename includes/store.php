<?php
/**
 * The shop's own functions, each once: its published products, and a signed-in customer's orders, cart, saved addresses
 * and checkout. Two callers use them, and each says first who the customer is: DCP (includes/open-action.php), from the
 * identity a known agent signed, and WordPress abilities (includes/abilities.php), from WordPress's own signed-in user.
 * The cart is the customer's real WooCommerce cart, the one they see when they next open the shop; Sefid keeps no copy.
 * The payment of a checkout that began in a chat is told back to that chat.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The customer a function below runs for, set for the length of one call and cleared after it. It is a PHP value, never
 * read from a request, so nothing a caller sends can set it.
 */
function sefid_ability_user($set = null) {
    static $uid = 0;
    if ($set !== null) $uid = absint($set);
    return $uid;
}

/** The customer of this call, or 0. */
function sefid_store_user() {
    $uid = sefid_ability_user();
    return $uid && get_userdata($uid) ? $uid : 0;
}

/** The one account with this billing phone, or 0: a phone that stands on two accounts names neither of them. */
function sefid_user_of_phone($phone) {
    $phone = sanitize_text_field((string) $phone);
    if ($phone === '') return 0;
    $users = get_users(array('meta_key' => 'billing_phone', 'meta_value' => $phone, 'number' => 2, 'fields' => 'ID')); // phpcs:ignore WordPress.DB.SlowDBQuery
    return count($users) === 1 ? absint($users[0]) : 0;
}

function sefid_store_body($request) {
    $p = json_decode((string) $request->get_body(), true);
    return is_array($p) ? $p : array();
}

/** An answer without the number of pieces left, wherever it stands in it. */
function sefid_store_no_counts($v) {
    if (!is_array($v)) return $v;
    unset($v['stockQty']);
    return array_map('sefid_store_no_counts', $v);
}

/** A caller's word as text: a list or an object where a word belongs is no word. */
function sefid_word($v) {
    return is_scalar($v) ? (string) $v : '';
}

function sefid_store_ok($data) {
    return new WP_REST_Response(array_merge(array('ok' => true), $data), 200);
}

function sefid_store_no($reason) {
    return new WP_REST_Response(array('ok' => false, 'error' => $reason), 200);
}

/**
 * A product is the shop's to show only when it, and for a variation its parent too, is published and has no password:
 * drafts, private, pending and password-protected products never leave the shop.
 */
function sefid_product_public($p) {
    if (!$p || !is_a($p, 'WC_Product')) return false;
    $post = $p->get_parent_id() ? $p->get_parent_id() : $p->get_id();
    return $p->get_status() === 'publish' && get_post_status($post) === 'publish' && get_post_field('post_password', $post) === '';
}

/** One product as an agent reads it: what its page shows. */
function sefid_store_product($p) {
    if (!sefid_product_public($p)) return null;
    $img = wp_get_attachment_image_url($p->get_image_id(), 'medium');
    $cats = array();
    foreach (wc_get_product_terms($p->get_id(), 'product_cat', array('fields' => 'names')) as $c) $cats[] = $c;
    $vars = array();
    if ($p->is_type('variable')) {
        foreach (array_slice($p->get_children(), 0, 30) as $vid) {
            $v = wc_get_product($vid);
            if (!sefid_product_public($v)) continue; // a switched-off size or colour
            $vars[] = array('id' => (string) $vid, 'attributes' => $v->get_attributes(), 'price' => (float) $v->get_price(), 'inStock' => $v->is_in_stock());
        }
    }
    return array(
        'id'          => (string) $p->get_id(),
        'title'       => $p->get_name(),
        'price'       => $p->get_regular_price() !== '' ? (float) $p->get_regular_price() : (float) $p->get_price(),
        // a sale planned for later, or over, keeps its price in the product: only WooCommerce knows whether it runs now
        'salePrice'   => $p->is_on_sale() && $p->get_sale_price() !== '' ? (float) $p->get_sale_price() : null,
        'inStock'     => $p->is_in_stock(),
        'stockQty'    => $p->get_stock_quantity(),
        'url'         => get_permalink($p->get_id()),
        'image'       => $img ? $img : null,
        'categories'  => $cats,
        'description' => wp_trim_words(wp_strip_all_tags($p->get_short_description() ? $p->get_short_description() : $p->get_description()), 60),
        'variations'  => $vars,
        // a product sold by size or colour is not bought by its own id; the buyer picks one of its variations
        'needsVariant' => (bool) $vars,
        'media'       => sefid_store_media($p),
    );
}

/** A product's images as media@1 (DCP §9.3): the main one first, then the gallery; at most 8, https only. */
function sefid_store_media($p) {
    $ids = array_merge(array($p->get_image_id()), (array) $p->get_gallery_image_ids());
    $out = array();
    foreach (array_slice(array_values(array_unique(array_filter($ids))), 0, 8) as $id) {
        $url = wp_get_attachment_image_url($id, 'large');
        if (!$url || strpos($url, 'https://') !== 0) continue;
        $alt = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
        $out[] = array_filter(array('type' => 'image', 'url' => $url, 'alt' => $alt), 'strlen');
    }
    return $out;
}

function sefid_store_products_search($request) {
    if (!function_exists('wc_get_products')) return sefid_store_no('woocommerce_inactive');
    $p = sefid_store_body($request);
    $q = isset($p['q']) ? sanitize_text_field($p['q']) : '';
    if ($q === '') return sefid_store_ok(array('products' => array()));
    $found = wc_get_products(array('status' => 'publish', 'limit' => min(20, max(1, isset($p['limit']) ? absint($p['limit']) : 10)), 's' => $q));
    $out = array();
    foreach ($found as $prod) {
        $row = sefid_store_product($prod);
        if ($row) $out[] = $row;
    }
    // the prices above are plain numbers, so the answer says of what
    return sefid_store_ok(array('products' => $out, 'currency' => get_woocommerce_currency()));
}

function sefid_store_products_get($request) {
    if (!function_exists('wc_get_product')) return sefid_store_no('woocommerce_inactive');
    $p = sefid_store_body($request);
    // DCP §9.3: up to 20 at once; duplicates dropped, what was not found named in notFound
    if (isset($p['ids']) && is_array($p['ids'])) {
        $ids = array_values(array_unique(array_map('strval', array_filter($p['ids'], 'is_scalar'))));
        if (count($ids) > 20) return sefid_store_no('too_many_ids');
        $out = array();
        $missing = array();
        foreach ($ids as $id) {
            $row = sefid_store_product(wc_get_product(absint(preg_replace('/^live:/', '', $id))));
            if ($row) $out[] = $row;
            else $missing[] = $id;
        }
        return sefid_store_ok(array('products' => $out, 'notFound' => $missing, 'currency' => get_woocommerce_currency()));
    }
    $row = sefid_store_product(wc_get_product(isset($p['id']) && is_scalar($p['id']) ? absint(preg_replace('/^live:/', '', (string) $p['id'])) : 0));
    return $row ? sefid_store_ok(array('products' => array($row), 'currency' => get_woocommerce_currency())) : sefid_store_no('not_found');
}

/** The customer's own orders, by the same reader as /orders/mine. */
function sefid_store_orders_mine($request) {
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $fake = new WP_REST_Request('POST', '/sefid/v1/orders/mine');
    $p = sefid_store_body($request);
    $fake->set_body(wp_json_encode(array('userId' => $uid, 'limit' => isset($p['limit']) ? absint($p['limit']) : 10)));
    return sefid_rest_orders_mine($fake);
}

/* ── The customer's real cart (WooCommerce's persistent cart) ─────────── */

function sefid_cart_key() {
    return '_woocommerce_persistent_cart_' . get_current_blog_id();
}

function sefid_cart_read($uid) {
    $raw = get_user_meta($uid, sefid_cart_key(), true);
    return (is_array($raw) && isset($raw['cart']) && is_array($raw['cart'])) ? $raw['cart'] : array();
}

function sefid_cart_write($uid, $cart) {
    update_user_meta($uid, sefid_cart_key(), array('cart' => $cart));
}

/** The cart's version (DCP cart@1 «rev»): the same lines give the same number, any change another. */
function sefid_cart_rev($cart) {
    $lines = array();
    foreach ($cart as $key => $line) $lines[] = $key . ':' . max(1, intval($line['quantity']));
    sort($lines);
    return $lines ? 1 + (crc32(implode('|', $lines)) & 0x3fffffff) : 0;
}

/** The lines the shop still shows, key => array(product, quantity, line): what was taken out of the shop since is neither named nor sold. */
function sefid_cart_products($cart) {
    $out = array();
    foreach ($cart as $key => $line) {
        $prod = wc_get_product(!empty($line['variation_id']) ? absint($line['variation_id']) : absint($line['product_id']));
        if (sefid_product_public($prod)) $out[$key] = array($prod, max(1, intval($line['quantity'])), $line);
    }
    return $out;
}

/** After an order: the lines it was made of leave the cart. */
function sefid_cart_ordered($uid) {
    $cart = sefid_cart_read($uid);
    sefid_cart_write($uid, array_diff_key($cart, sefid_cart_products($cart)));
    if (function_exists('sefid_dcp_coupons_clear')) sefid_dcp_coupons_clear($uid);
}

function sefid_cart_view($cart, $uid = 0) {
    $lines = array();
    $total = 0;
    foreach (sefid_cart_products($cart) as $key => list($prod, $qty, $line)) {
        $price = (float) $prod->get_price();
        $total += $price * $qty;
        $row = array('lineId' => (string) $key, 'productId' => (string) $line['product_id'], 'name' => $prod->get_name(), 'quantity' => $qty, 'price' => $price, 'total' => $price * $qty);
        // which size or colour it is, so an agent that sends the cart back sends the same one
        if (!empty($line['variation_id'])) $row['variationId'] = (string) absint($line['variation_id']);
        $lines[] = $row;
    }
    $view = array('lines' => $lines, 'total' => $total, 'currency' => get_woocommerce_currency());
    // DCP §9.3: typed totals; a cart's are estimates (delivery and tax come with the address)
    if (function_exists('sefid_dcp_totals')) $view['totals'] = sefid_dcp_totals($total, $total);
    if ($uid && $lines && function_exists('sefid_dcp_cart_coupons')) $view = sefid_dcp_cart_coupons($uid, $view, $total);
    return $view;
}

function sefid_store_cart($request) {
    if (!function_exists('wc_get_product')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    // DCP §9.1: nobody signed in, but the agent brought a guest's handle: the lines wait under it (guest-cart.php)
    $guest = !$uid && function_exists('sefid_guest') ? sefid_guest() : null;
    if (!$uid && !$guest) return sefid_store_no('not_signed_in');
    $op = basename($request->get_route());
    $p = sefid_store_body($request);
    $cart = $uid ? sefid_cart_read($uid) : sefid_guest_cart($guest);
    // DCP §9.2 (compare-and-set): a write made for a cart that has changed since changes nothing
    if ($op !== 'get' && isset($p['ifRev']) && (int) $p['ifRev'] !== sefid_cart_rev($cart)) return sefid_store_no('stale');
    if ($op === 'add') {
        $pid = isset($p['productId']) ? absint(preg_replace('/^live:/', '', sefid_word($p['productId']))) : 0;
        $vid = isset($p['variationId']) ? absint($p['variationId']) : 0;
        $qty = max(1, min(99, isset($p['quantity']) ? intval($p['quantity']) : 1));
        $prod = wc_get_product($vid ? $vid : $pid);
        if (!sefid_product_public($prod) || !$prod->is_purchasable() || !$prod->is_in_stock()) return sefid_store_no('not_available');
        if ($prod->is_type('variable')) return sefid_store_no('no_variant_chosen');
        if ($prod->get_parent_id()) { // a size or colour stands in the cart under its own product, whatever the caller said
            $vid = $prod->get_id();
            $pid = $prod->get_parent_id();
        }
        $key = md5($pid . '|' . $vid);
        if (isset($cart[$key])) {
            $cart[$key]['quantity'] = intval($cart[$key]['quantity']) + $qty;
        } else {
            $cart[$key] = array('key' => $key, 'product_id' => $pid, 'variation_id' => $vid, 'variation' => array(), 'quantity' => $qty, 'data_hash' => '');
        }
    } elseif ($op === 'remove') {
        $line = isset($p['lineId']) ? sanitize_text_field($p['lineId']) : '';
        if (!isset($cart[$line])) return sefid_store_no('no_such_line');
        $less = isset($p['removeQuantity']) ? max(1, intval($p['removeQuantity'])) : 0; // some of the line, not all of it
        if ($less && $less < intval($cart[$line]['quantity'])) $cart[$line]['quantity'] = intval($cart[$line]['quantity']) - $less;
        else unset($cart[$line]);
    } elseif ($op === 'clear') {
        $cart = array();
        if ($uid && function_exists('sefid_dcp_coupons_clear')) sefid_dcp_coupons_clear($uid);
        if (!empty($p['reason']) && function_exists('sefid_dcp_clear_reason')) sefid_dcp_clear_reason(sefid_word($p['reason']));
    }
    if ($op !== 'get') $uid ? sefid_cart_write($uid, $cart) : sefid_guest_write($guest, $cart);
    $view = sefid_cart_view($cart, $uid);
    if ($guest) {
        $view['rev'] = sefid_cart_rev($cart);
        $go = $cart ? sefid_guest_continue($guest) : '';
        if ($go !== '') $view['continue'] = $go;
    }
    return sefid_store_ok($view);
}

/* ── Saved addresses: WooCommerce's own billing and shipping, plus extra ones ─ */

/**
 * The shop's address form (DCP §9, address-form@1): the countries it ships to, and for one of them WooCommerce's own fields (labels in
 * the shop's language, required as its checkout requires them) and its states, so an agent shows lists, not boxes.
 */
function sefid_store_address_form($request) {
    if (!function_exists('WC') || !WC()->countries) return sefid_store_no('woocommerce_inactive');
    $wc = WC()->countries;
    $p = sefid_store_body($request);
    $ships = (array) $wc->get_shipping_countries();
    $base = (string) $wc->get_base_country();
    if (!$ships) $ships = array($base => $base);
    $country = strtoupper(isset($p['country']) ? sanitize_text_field($p['country']) : '');
    if (!isset($ships[$country])) $country = isset($ships[$base]) ? $base : (string) key($ships);
    $wcf = (array) $wc->get_address_fields($country, 'shipping_');
    $label = function ($k, $d) use ($wcf) { return isset($wcf[$k]['label']) && $wcf[$k]['label'] !== '' ? wp_strip_all_tags($wcf[$k]['label']) : $d; };
    $need = function ($k, $d) use ($wcf) { return isset($wcf[$k]['required']) ? (bool) $wcf[$k]['required'] : $d; };
    $hidden = function ($k) use ($wcf) { return !isset($wcf[$k]) || !empty($wcf[$k]['hidden']); };
    $states = (array) $wc->get_states($country);
    $fields = array();
    if (!$hidden('shipping_state')) {
        $fields[] = array('key' => 'region', 'label' => $label('shipping_state', 'State'), 'required' => $need('shipping_state', false), 'choose' => (bool) $states);
    }
    $fields[] = array('key' => 'city', 'label' => $label('shipping_city', 'City'), 'required' => true);
    $fields[] = array('key' => 'line', 'label' => $label('shipping_address_1', 'Address'), 'required' => true);
    if (!$hidden('shipping_postcode')) {
        $fields[] = array('key' => 'postcode', 'label' => $label('shipping_postcode', 'Postcode'), 'required' => $need('shipping_postcode', false));
    }
    $fields[] = array('key' => 'recipient', 'label' => $label('shipping_first_name', 'Name'), 'required' => true);
    $places = array();
    foreach ($states as $code => $name) $places[] = array('name' => html_entity_decode(wp_strip_all_tags($name)), 'id' => (string) $code);
    $countries = array();
    foreach ($ships as $code => $name) $countries[] = array('code' => (string) $code, 'name' => html_entity_decode(wp_strip_all_tags($name)));
    $out = array('country' => $country, 'fields' => $fields);
    if (count($countries) > 1) $out['countries'] = $countries;
    if ($places) $out['places'] = $places;
    return sefid_store_ok($out);
}

function sefid_addresses($uid) {
    $c = new WC_Customer($uid);
    $out = array();
    // with the state and the country, which an order made from them needs
    if ($c->get_shipping_address_1()) $out[] = array_filter(array('id' => 'shipping', 'label' => __('Shipping address', 'sefid-dcp-for-woocommerce'), 'city' => $c->get_shipping_city(), 'address' => $c->get_shipping_address_1() . ' ' . $c->get_shipping_address_2(), 'postcode' => $c->get_shipping_postcode(), 'region' => $c->get_shipping_state(), 'country' => $c->get_shipping_country(), 'recipient' => trim($c->get_shipping_first_name() . ' ' . $c->get_shipping_last_name())), 'strlen');
    if ($c->get_billing_address_1()) $out[] = array_filter(array('id' => 'billing', 'label' => __('Billing address', 'sefid-dcp-for-woocommerce'), 'city' => $c->get_billing_city(), 'address' => $c->get_billing_address_1() . ' ' . $c->get_billing_address_2(), 'postcode' => $c->get_billing_postcode(), 'region' => $c->get_billing_state(), 'country' => $c->get_billing_country(), 'recipient' => trim($c->get_billing_first_name() . ' ' . $c->get_billing_last_name())), 'strlen');
    $extra = get_user_meta($uid, '_sefid_addresses', true);
    foreach (is_array($extra) ? $extra : array() as $a) $out[] = $a;
    return $out;
}

function sefid_store_addresses($request) {
    if (!class_exists('WC_Customer')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    if (basename($request->get_route()) === 'add') {
        $p = sefid_store_body($request);
        $f = isset($p['fields']) && is_array($p['fields']) ? $p['fields'] : array();
        $a = array(
            'id'        => 'a' . substr(md5(wp_json_encode($f) . microtime()), 0, 8),
            'label'     => sanitize_text_field(isset($f['label']) ? $f['label'] : __('Address from the chat', 'sefid-dcp-for-woocommerce')),
            'city'      => sanitize_text_field(isset($f['city']) ? $f['city'] : ''),
            'address'   => sanitize_text_field(isset($f['address']) ? $f['address'] : ''),
            'postcode'  => sanitize_text_field(isset($f['postcode']) ? $f['postcode'] : ''),
            'region'    => sanitize_text_field(isset($f['region']) ? $f['region'] : ''),
            'country'   => strtoupper(sanitize_text_field(isset($f['country']) ? $f['country'] : '')),
            'recipient' => sanitize_text_field(isset($f['recipient']) ? $f['recipient'] : ''),
            'phone'     => sanitize_text_field(isset($f['phone']) ? $f['phone'] : ''),
        );
        if ($a['address'] === '' || $a['city'] === '') return sefid_store_no('address_incomplete');
        $extra = get_user_meta($uid, '_sefid_addresses', true);
        $extra = is_array($extra) ? $extra : array();
        $extra[] = $a;
        update_user_meta($uid, '_sefid_addresses', array_slice($extra, -10));
    }
    return sefid_store_ok(array('addresses' => sefid_addresses($uid)));
}

/* ── Checkout: an order from the cart, its pay page, and the result back to the chat ─ */

/**
 * An order from the customer's cart, built by WooCommerce itself (lines, address, the chosen delivery, coupons, taxes,
 * fees from other plugins): one builder for a placed order and for a quote's draft (DCP §9.3), so a quote is
 * exactly what the order will be. Returns the order, or the reason it could not be built (a half-built one is removed).
 */
function sefid_store_build_order($uid, $p, $status = '') {
    $cart = sefid_cart_read($uid);
    if (!$cart) return 'cart_empty';
    $addr = null;
    foreach (sefid_addresses($uid) as $a) if ((string) $a['id'] === sefid_word(isset($p['addressId']) ? $p['addressId'] : '')) $addr = $a;
    if (!$addr) return 'no_address';
    $lines = sefid_cart_products($cart);
    if (!$lines) return 'cart_empty';
    foreach ($lines as list($prod, $qty)) {
        if (!$prod->is_purchasable() || !$prod->is_in_stock() || !$prod->has_enough_stock($qty)) return 'out_of_stock';
    }
    // the codes given now, else the cart's own, which were counted when they were put there
    $codes = !empty($p['coupon']) && is_scalar($p['coupon']) ? array($p['coupon']) : ((isset($p['codes']) && is_array($p['codes'])) ? array_filter($p['codes'], 'is_scalar') : null);
    if ($codes && !sefid_dcp_coupon_try($uid, count($codes))) return 'too_many_tries';
    if ($codes === null) $codes = sefid_dcp_coupon_codes($uid);
    $args = array('customer_id' => $uid, 'created_via' => 'sefid');
    if ($status !== '') $args['status'] = $status;
    $order = wc_create_order($args);
    if (is_wp_error($order)) return 'order_failed';
    foreach ($lines as list($prod, $qty)) $order->add_product($prod, $qty);
    $names = explode(' ', (string) $addr['recipient'], 2);
    $where = array('first_name' => $names[0], 'last_name' => isset($names[1]) ? $names[1] : '', 'address_1' => $addr['address'], 'city' => $addr['city'], 'postcode' => $addr['postcode']);
    if (!empty($addr['region'])) $where['state'] = $addr['region'];   // the state's code, as addresses.form gave it
    if (!empty($addr['country'])) $where['country'] = $addr['country'];
    $order->set_address($where, 'shipping');
    $order->set_address($where, 'billing');
    foreach (array_slice($codes, 0, 10) as $code) {
        $applied = $order->apply_coupon(sanitize_text_field((string) $code));
        if (is_wp_error($applied)) {
            $order->delete(true);
            return 'coupon_refused';
        }
    }
    if (!empty($p['options']) && is_array($p['options'])) {
        $note = array();
        foreach ($p['options'] as $k => $v) $note[] = sanitize_text_field($k) . ': ' . sanitize_text_field(is_scalar($v) ? (string) $v : wp_json_encode($v));
        if ($note) $order->set_customer_note(implode("\n", $note));
    }
    if (!empty($p['sefidConversation'])) $order->update_meta_data('_sefid_conversation', sanitize_text_field($p['sefidConversation']));
    // DCP §9.3: the delivery the customer chose (delivery.options) becomes the order's shipping line
    if (!empty($p['delivery']) && function_exists('sefid_dcp_rates')) {
        $chosen = null;
        foreach (sefid_dcp_rates(sefid_dcp_package($uid, $addr)) as $rate) if ((string) $rate->get_id() === sefid_word($p['delivery'])) $chosen = $rate;
        if (!$chosen) {
            $order->delete(true);
            return 'delivery_unavailable';
        }
        $ship = new WC_Order_Item_Shipping();
        $ship->set_method_title($chosen->get_label());
        $ship->set_method_id($chosen->get_method_id());
        $ship->set_instance_id($chosen->get_instance_id());
        $ship->set_total($chosen->get_cost());
        $ship->add_meta_data('_sefid_rate', (string) $chosen->get_id(), true);
        $order->add_item($ship);
    }
    $order->calculate_totals();
    $order->save();
    return $order;
}

/** The answer for a placed order: number, total, payment link, typed totals. */
function sefid_store_placed($order, $p) {
    $out = array('orderId' => (string) $order->get_order_number(), 'total' => (float) $order->get_total(), 'currency' => $order->get_currency(), 'payUrl' => $order->get_checkout_payment_url());
    if (function_exists('sefid_dcp_totals')) $out['totals'] = sefid_dcp_totals($order->get_subtotal(), $order->get_total(), array('discount' => $order->get_discount_total(), 'delivery' => $order->get_shipping_total(), 'tax' => $order->get_total_tax()));
    return $out;
}

function sefid_store_checkout($request) {
    if (!function_exists('wc_create_order')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $p = sefid_store_body($request);
    $order = sefid_store_build_order($uid, $p);
    if (is_string($order)) return sefid_store_no($order);
    if (function_exists('sefid_dcp_order_marks')) sefid_dcp_order_marks($order, $p);
    $order->update_status('pending');
    $order->save();
    sefid_cart_ordered($uid);
    return sefid_store_ok(sefid_store_placed($order, $p));
}

/** A checkout that began in a chat was paid or failed: that chat hears of it, after the page. */
function sefid_store_payment_result($order_id, $from, $to, $order = null) {
    $order = $order ? $order : wc_get_order($order_id);
    if (!$order) return;
    $conv = (string) $order->get_meta('_sefid_conversation');
    if ($conv === '') return;
    if (in_array($to, array('processing', 'completed'), true) && !$order->get_meta('_sefid_paid_told')) {
        $order->update_meta_data('_sefid_paid_told', '1');
        $order->save_meta_data();
        sefid_later('send', array('/api/ingest/payment-result', array('orderId' => (string) $order->get_order_number(), 'status' => 'paid', 'sefidConversation' => $conv)));
    } elseif ($to === 'failed') {
        sefid_later('send', array('/api/ingest/payment-result', array('orderId' => (string) $order->get_order_number(), 'status' => 'failed', 'sefidConversation' => $conv, 'link' => $order->get_checkout_payment_url())));
    }
}
add_action('woocommerce_order_status_changed', 'sefid_store_payment_result', 30, 4);

/** Every function above by its name. The names are not web addresses: DCP and the abilities look the function up here. */
function sefid_store_routes() {
    return array(
        '/store/products/search' => 'sefid_store_products_search',
        '/store/products/get'    => 'sefid_store_products_get',
        '/store/orders/mine'     => 'sefid_store_orders_mine',
        '/store/cart/get'        => 'sefid_store_cart',
        '/store/cart/add'        => 'sefid_store_cart',
        '/store/cart/remove'     => 'sefid_store_cart',
        '/store/cart/clear'      => 'sefid_store_cart',
        '/store/addresses/list'  => 'sefid_store_addresses',
        '/store/addresses/add'   => 'sefid_store_addresses',
        '/store/checkout/start'  => 'sefid_store_checkout',
    );
}

/* ── A stock change, or a change of one size or colour, counts as a change of its product ─ */

function sefid_push_stock($product) {
    $id = is_object($product) ? $product->get_id() : absint($product);
    $prod = wc_get_product($id);
    if ($prod && $prod->get_parent_id()) $id = $prod->get_parent_id();
    sefid_push_product($id);
}
add_action('woocommerce_product_set_stock', 'sefid_push_stock', 20, 1);
add_action('woocommerce_variation_set_stock', 'sefid_push_stock', 20, 1);
add_action('woocommerce_product_set_stock_status', 'sefid_push_stock', 20, 1);
add_action('woocommerce_update_product_variation', 'sefid_push_stock', 20, 1);
