<?php
/**
 * Buying over DCP (§9.3), from WooCommerce's own data: delivery options for the cart and an address, a quote signed by the shop that an order is placed by only while its terms
 * hold, totals as typed lines, and orders that say where the parcel is and what was refunded.
 *
 * Money in these fields is an integer in the currency's smallest unit (wc_get_price_decimals()), never a float.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** A WooCommerce amount as an integer in the currency's smallest unit. */
function sefid_dcp_int($v) {
    $d = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 0;
    return (int) round(((float) $v) * pow(10, $d));
}

/** total@1 lines: subtotal, the rest as given (zero ones left out), total last. */
function sefid_dcp_totals($subtotal, $total, $more = array()) {
    $out = array(array('type' => 'subtotal', 'amount' => sefid_dcp_int($subtotal)));
    foreach ($more as $type => $v) {
        $n = sefid_dcp_int($v);
        if ($n === 0) continue;
        $out[] = array('type' => $type, 'amount' => in_array($type, array('discount', 'items_discount', 'amount_refunded'), true) ? -abs($n) : $n);
    }
    $out[] = array('type' => 'total', 'amount' => sefid_dcp_int($total));
    return $out;
}

/** The customer's saved address by its id, or null. */
function sefid_dcp_address($uid, $id) {
    foreach (sefid_addresses($uid) as $a) if ((string) $a['id'] === (string) $id) return $a;
    return null;
}

/** A WooCommerce shipping package from the customer's cart and one of their addresses. */
function sefid_dcp_package($uid, $addr) {
    $contents = array();
    $cost = 0;
    foreach (sefid_cart_products(sefid_cart_read($uid)) as $key => list($prod, $qty, $line)) {
        $sum = (float) $prod->get_price() * $qty;
        $cost += $sum;
        if (!$prod->needs_shipping()) continue;
        $contents[$key] = array('data' => $prod, 'quantity' => $qty, 'line_total' => $sum, 'line_subtotal' => $sum, 'product_id' => (int) $line['product_id'], 'variation_id' => (int) $line['variation_id']);
    }
    $country = !empty($addr['country']) ? $addr['country'] : (WC()->countries ? WC()->countries->get_base_country() : '');
    return array('contents' => $contents, 'contents_cost' => $cost, 'applied_coupons' => array(), 'user' => array('ID' => $uid), 'cart_subtotal' => $cost,
        'destination' => array('country' => $country, 'state' => (string) ($addr['region'] ?? ''), 'postcode' => (string) ($addr['postcode'] ?? ''), 'city' => (string) ($addr['city'] ?? ''), 'address' => (string) ($addr['address'] ?? ''), 'address_2' => ''));
}

/**
 * The rates WooCommerce gives a package: id => WC_Shipping_Rate. Asked of the matching zone's methods directly:
 * WooCommerce's own calculate_shipping_for_package needs a browser session (WC()->session is null in a REST call, and
 * making one would write a session row on every request). The shop's own changes to its rates still count
 * (woocommerce_package_rates: «when delivery is free, show only that»), unless they too need the session.
 */
function sefid_dcp_rates($package) {
    if (!class_exists('WC_Shipping_Zones') || !$package['contents']) return array();
    $zone = WC_Shipping_Zones::get_zone_matching_package($package);
    $rates = array();
    foreach ($zone->get_shipping_methods(true) as $method) {
        foreach ((array) $method->get_rates_for_package($package) as $id => $rate) $rates[$id] = $rate;
    }
    try {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, given what WooCommerce gives it
        return (array) apply_filters('woocommerce_package_rates', $rates, $package);
    } catch (\Throwable $e) {
        return $rates;
    }
}

/** delivery.options (DCP §9.3, delivery-options@1): each rate WooCommerce has for this cart and address. */
function sefid_store_delivery_options($request) {
    if (!function_exists('wc_get_product')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $p = sefid_store_body($request);
    $addr = sefid_dcp_address($uid, $p['addressId'] ?? '');
    if (!$addr) return sefid_store_no('no_address');
    $out = array();
    try {
        foreach (sefid_dcp_rates(sefid_dcp_package($uid, $addr)) as $rate) {
            $method = sefid_rate_is_pickup($rate->get_method_id()) ? 'pickup' : 'shipping';
            $out[] = array('id' => (string) $rate->get_id(), 'method' => $method, 'title' => wp_strip_all_tags($rate->get_label()),
                'totals' => array(array('type' => 'delivery', 'amount' => sefid_dcp_int($rate->get_cost()))));
        }
    } catch (\Throwable $e) {
        wc_get_logger()->warning('delivery.options: ' . $e->getMessage(), array('source' => 'sefid'));
        return sefid_store_no('delivery_unavailable');
    }
    return sefid_store_ok(array('options' => $out, 'currency' => get_woocommerce_currency()));
}

/**
 * The terms of an order WooCommerce built (sefid_store_build_order): its lines, delivery, coupons and totals, taxes and
 * fees included, so a quote says exactly what the order will charge.
 */
function sefid_dcp_order_terms($order, $addr) {
    $lines = array();
    foreach ($order->get_items() as $item) {
        $qty = max(1, (int) $item->get_quantity());
        $sub = (float) $item->get_subtotal();
        $lines[] = array('productId' => (string) $item->get_product_id(), 'title' => $item->get_name(), 'quantity' => $qty, 'price' => sefid_dcp_int($sub / $qty), 'total' => sefid_dcp_int($sub));
    }
    $fees = 0;
    foreach ($order->get_fees() as $f) $fees += (float) $f->get_total();
    $terms = array('currency' => $order->get_currency(), 'lines' => $lines,
        'totals' => sefid_dcp_totals($order->get_subtotal(), $order->get_total(), array('discount' => $order->get_discount_total(), 'delivery' => $order->get_shipping_total(), 'fee' => $fees, 'tax' => $order->get_total_tax())),
        'address' => array('id' => (string) $addr['id'], 'city' => (string) $addr['city']));
    foreach ($order->get_items('shipping') as $s) {
        $rate = (string) $s->get_meta('_sefid_rate');
        $terms['delivery'] = array('id' => $rate !== '' ? $rate : $s->get_method_id() . ':' . $s->get_instance_id(), 'title' => wp_strip_all_tags($s->get_method_title()));
        break;
    }
    $codes = array_values((array) $order->get_coupon_codes());
    if ($codes) $terms['coupons'] = $codes;
    $policies = sefid_dcp_policies($order);
    if ($policies) $terms['policies'] = $policies;
    $purposes = sefid_dcp_consent_purposes();
    if ($purposes) $terms['consent'] = $purposes;
    $links = sefid_dcp_links();
    if ($links) $terms['links'] = $links;
    return $terms;
}

/** The shop's return, warranty or other policies as policy@1 (DCP §9.3), from its own filter; none by default. */
function sefid_dcp_policies($context = null) {
    $out = array();
    foreach ((array) apply_filters('sefid_dcp_policies', array(), $context) as $pol) {
        if (is_array($pol) && !empty($pol['type']) && !empty($pol['description'])) $out[] = $pol;
    }
    return array_slice($out, 0, 10);
}

/** The consent purposes the shop asks about at checkout ({purpose, text}), from its own filter; none by default. */
function sefid_dcp_consent_purposes() {
    $out = array();
    foreach ((array) apply_filters('sefid_dcp_consent_purposes', array()) as $c) {
        if (is_array($c) && !empty($c['purpose']) && !empty($c['text'])) $out[] = array('purpose' => (string) $c['purpose'], 'text' => (string) $c['text']);
    }
    return array_slice($out, 0, 10);
}

/** The shop's own policy pages (link@1 kinds of DCP §9.3), so an agent points to its words instead of summing them up. */
function sefid_dcp_links() {
    $out = array();
    $privacy = function_exists('get_privacy_policy_url') ? get_privacy_policy_url() : '';
    if ($privacy) $out[] = array('url' => $privacy, 'label' => get_the_title((int) get_option('wp_page_for_privacy_policy')), 'kind' => 'privacy_policy');
    foreach (array('woocommerce_terms_page_id' => 'terms_of_service', 'woocommerce_refund_returns_page_id' => 'refund_policy') as $opt => $kind) {
        $id = (int) get_option($opt);
        if ($id && get_post_status($id) === 'publish') $out[] = array('url' => get_permalink($id), 'label' => get_the_title($id), 'kind' => $kind);
    }
    return $out;
}

/** A customer's earlier quote drafts are dropped when they ask for a new one: at most one waits per customer. */
function sefid_dcp_drop_drafts($uid) {
    foreach ((array) wc_get_orders(array('customer_id' => $uid, 'status' => 'checkout-draft', 'created_via' => 'sefid', 'limit' => 5, 'return' => 'ids')) as $id) {
        $o = wc_get_order($id);
        if ($o) $o->delete(true);
    }
}

/**
 * checkout.quote (DCP §9.3): WooCommerce builds the order as a draft (taxes, coupons, fees, delivery, all its own) and
 * the shop signs its terms (a signature for the agent, a MAC for itself). The draft waits for the quote's yes; a new
 * quote replaces it, and WooCommerce clears drafts older than a day.
 */
function sefid_store_checkout_quote($request) {
    if (!function_exists('wc_create_order')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $p = sefid_store_body($request);
    $addr = sefid_dcp_address($uid, $p['addressId'] ?? '');
    if (!$addr) return sefid_store_no('no_address');
    sefid_dcp_drop_drafts($uid);
    $build = array('addressId' => $addr['id'], 'delivery' => isset($p['delivery']) ? sefid_word($p['delivery']) : '');
    if (isset($p['codes']) && is_array($p['codes'])) $build['codes'] = $p['codes'];
    $order = sefid_store_build_order($uid, $build, 'checkout-draft');
    if (is_string($order)) return sefid_store_no($order);
    $terms = sefid_dcp_order_terms($order, $addr);
    $terms['id'] = 'q-' . $order->get_id() . '-' . substr(str_replace('-', '', wp_generate_uuid4()), 0, 12);
    try {
        $q = sefid_oa_server()->sealQuote($terms);
    } catch (\Throwable $e) {
        $order->delete(true);
        wc_get_logger()->warning('checkout.quote: ' . $e->getMessage(), array('source' => 'sefid'));
        return sefid_store_no('quotes_unavailable');
    }
    $order->update_meta_data('_sefid_quote_id', $terms['id']);
    $order->save();
    return sefid_store_ok(array('quote' => $q));
}

/** The cart as product => quantity, to compare with a quote's draft. */
function sefid_dcp_cart_shape($uid) {
    $out = array();
    foreach (sefid_cart_products(sefid_cart_read($uid)) as list(, $qty, $line)) {
        $k = (int) $line['product_id'] . ':' . (int) ($line['variation_id'] ?? 0);
        $out[$k] = ($out[$k] ?? 0) + $qty;
    }
    ksort($out);
    return $out;
}

/**
 * checkout.start with a quote: the shop honours its own signed terms until they expire. The quote must be this shop's
 * (MAC) and in date, its draft waiting, the cart still the quote's lines, every product still on sale, and the draft's
 * terms still the quote's; then the draft becomes the order, on exactly those terms.
 */
function sefid_store_checkout_dcp($request) {
    $p = sefid_store_body($request);
    if (!isset($p['quote'])) return sefid_store_checkout($request);
    if (!function_exists('wc_get_order')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $changed = function () { return sefid_store_ok(array('ok' => false, 'error' => 'totals_changed')); };
    $q = sefid_oa_server()->openQuote(is_array($p['quote']) ? $p['quote'] : json_decode(wp_json_encode($p['quote']), true));
    if ($q === null || !preg_match('/^q-(\d+)-/', (string) ($q['id'] ?? ''), $m)) return $changed();
    $order = wc_get_order((int) $m[1]);
    if (!$order || (int) $order->get_customer_id() !== (int) $uid || (string) $order->get_meta('_sefid_quote_id') !== (string) $q['id']) return $changed();
    if ($order->get_status() !== 'checkout-draft') return sefid_store_no('quote_used');
    $want = array();
    foreach ($order->get_items() as $item) {
        $k = (int) $item->get_product_id() . ':' . (int) $item->get_variation_id();
        $want[$k] = ($want[$k] ?? 0) + (int) $item->get_quantity();
        $prod = $item->get_product();
        if (!sefid_product_public($prod) || !$prod->is_purchasable() || !$prod->is_in_stock() || ($prod->managing_stock() && !$prod->backorders_allowed() && (int) $prod->get_stock_quantity() < (int) $item->get_quantity())) return sefid_store_no('out_of_stock');
    }
    ksort($want);
    if ($want !== sefid_dcp_cart_shape($uid)) return $changed();
    $addr = sefid_dcp_address($uid, $q['address']['id'] ?? '');
    $now = $addr ? sefid_dcp_order_terms($order, $addr) : null;
    if (!$now || !sefid_dcp_same($now['lines'], $q['lines']) || !sefid_dcp_same($now['totals'], $q['totals'])) return $changed();
    if (!empty($p['options']) && is_array($p['options'])) {
        $note = array();
        foreach ($p['options'] as $k => $v) $note[] = sanitize_text_field($k) . ': ' . sanitize_text_field(is_scalar($v) ? (string) $v : wp_json_encode($v));
        if ($note) $order->set_customer_note(implode("\n", $note));
    }
    if (!empty($p['sefidConversation'])) $order->update_meta_data('_sefid_conversation', sanitize_text_field($p['sefidConversation']));
    $order->update_meta_data('_sefid_quote', wp_json_encode($q)); // the shop's signed terms, kept with the order
    sefid_dcp_order_marks($order, $p);
    $order->update_status('pending');
    $order->save();
    sefid_cart_ordered($uid);
    return sefid_store_ok(sefid_store_placed($order, $p));
}

/**
 * Consent and attribution on an order (DCP §9.3): consent only for the purposes the shop asked about, «buyer» only as
 * sent; attribution write-only, no personal data, the first claim kept. Both are the shop's to use (its own hook).
 */
function sefid_dcp_order_marks($order, $p) {
    if (!empty($p['consent']) && is_array($p['consent'])) {
        $asked = array();
        foreach (sefid_dcp_consent_purposes() as $c) $asked[$c['purpose']] = true;
        $kept = array();
        foreach ($p['consent'] as $purpose => $v) {
            if (!isset($asked[$purpose]) || !is_array($v) || !isset($v['granted'])) continue;
            $kept[$purpose] = array('granted' => (bool) $v['granted'], 'source' => (($v['source'] ?? '') === 'buyer') ? 'buyer' : 'business');
        }
        if ($kept) {
            $order->update_meta_data('_sefid_consent', wp_json_encode($kept));
            do_action('sefid_dcp_consent', $order, $kept);
        }
    }
    if (!empty($p['attribution']) && is_array($p['attribution']) && !$order->get_meta('_sefid_attribution')) {
        $a = array();
        foreach (array('provider', 'publisherId', 'campaign', 'token') as $k) {
            if (isset($p['attribution'][$k]) && is_scalar($p['attribution'][$k])) $a[$k] = substr(sanitize_text_field((string) $p['attribution'][$k]), 0, 200);
        }
        if (!empty($a['provider'])) $order->update_meta_data('_sefid_attribution', wp_json_encode($a));
    }
}

/* ── Coupons on the agent's cart (DCP §9.3 cart.coupons) ─────────────────────────────────────────────────────── */

function sefid_dcp_coupon_codes($uid) {
    $c = get_user_meta($uid, '_sefid_cart_coupons', true);
    return is_array($c) ? array_values($c) : array();
}

function sefid_dcp_coupons_clear($uid) {
    delete_user_meta($uid, '_sefid_cart_coupons');
}

/**
 * WooCommerce's own check of coupon codes against the cart (WC_Discounts over the cart's lines): the codes that apply
 * with their amounts, and a reason for each that does not. Individual-use coupons are not combined.
 */
function sefid_dcp_coupons($uid, $codes) {
    $out = array('codes' => array(), 'applied' => array(), 'refused' => array(), 'discount' => 0.0);
    if (!$codes) return $out;
    $items = array();
    foreach (sefid_cart_products(sefid_cart_read($uid)) as $key => list($prod, $qty, $line)) {
        $item = new stdClass();
        $item->key = $key;
        $item->object = $line;
        $item->product = $prod;
        $item->quantity = $qty;
        $item->price = wc_add_number_precision_deep((float) $prod->get_price() * $qty);
        $items[$key] = $item;
    }
    $d = new WC_Discounts();
    $d->set_items($items);
    $alone = false;
    foreach ($codes as $code) {
        $c = new WC_Coupon($code);
        if (!$c->get_id()) {
            $out['refused'][$code] = array('coupon_invalid', '');
            continue;
        }
        $exp = $c->get_date_expires();
        if ($exp && $exp->getTimestamp() < time()) {
            $out['refused'][$code] = array('coupon_expired', '');
            continue;
        }
        if ($alone || ($c->get_individual_use() && $out['codes'])) {
            $out['refused'][$code] = array('coupon_not_combinable', '');
            continue;
        }
        $ok = $d->apply_coupon($c);
        if (is_wp_error($ok)) {
            $out['refused'][$code] = array('coupon_not_eligible', wp_strip_all_tags($ok->get_error_message()));
            continue;
        }
        $out['codes'][] = $c->get_code();
        if ($c->get_individual_use()) $alone = true;
    }
    foreach ($d->get_discounts_by_coupon() as $code => $amount) {
        $c = new WC_Coupon($code);
        $out['applied'][] = array('code' => (string) $code, 'title' => $c->get_description() !== '' ? wp_strip_all_tags($c->get_description()) : (string) $code, 'amount' => -sefid_dcp_int($amount));
        $out['discount'] += (float) $amount;
    }
    return $out;
}

/** The cart view with its coupons: the applied ones and an estimate of the total after them; a refused one a warning. */
function sefid_dcp_cart_coupons($uid, $view, $subtotal) {
    $codes = sefid_dcp_coupon_codes($uid);
    if (!$codes || !class_exists('WC_Discounts')) return $view;
    $r = sefid_dcp_coupons($uid, $codes);
    $view['coupons'] = array('codes' => $r['codes'], 'applied' => $r['applied']);
    $view['totals'] = sefid_dcp_totals($subtotal, max(0, $subtotal - $r['discount']), array('discount' => $r['discount']));
    foreach ($r['refused'] as $code => $why) {
        $view['messages'][] = array('type' => 'warning', 'code' => $why[0], 'text' => $why[1] !== '' ? $why[1] : $why[0], 'path' => '$.coupons');
    }
    return $view;
}

/** Whether a customer may try $n more codes now: 20 an hour, on the cart, a quote and a checkout together, so codes cannot be guessed through an agent. */
function sefid_dcp_coupon_try($uid, $n) {
    $tries = 'sefid_dcp_coupon_tries_' . $uid;
    $had = (int) get_transient($tries);
    if ($had >= 20) return false;
    set_transient($tries, $had + $n, HOUR_IN_SECONDS);
    return true;
}

/** cart.coupons (DCP §9.3): the whole list of codes (a replacement; [] clears), checked by WooCommerce. */
function sefid_store_cart_coupons($request) {
    if (!class_exists('WC_Discounts')) return sefid_store_no('woocommerce_inactive');
    $uid = sefid_store_user();
    if (!$uid) return sefid_store_no('not_signed_in');
    $p = sefid_store_body($request);
    $codes = array();
    foreach ((isset($p['codes']) && is_array($p['codes'])) ? array_filter($p['codes'], 'is_scalar') : array() as $c) {
        $c = wc_format_coupon_code(sanitize_text_field((string) $c));
        if ($c !== '' && !in_array($c, $codes, true)) $codes[] = $c;
    }
    if (count($codes) > 10) return sefid_store_no('too_many_codes');
    if ($codes && !sefid_dcp_coupon_try($uid, count($codes))) return sefid_store_no('too_many_tries');
    $r = sefid_dcp_coupons($uid, $codes);
    if ($r['codes']) update_user_meta($uid, '_sefid_cart_coupons', $r['codes']);
    else sefid_dcp_coupons_clear($uid);
    $view = sefid_cart_view(sefid_cart_read($uid), 0);
    $sub = (float) $view['total'];
    $view['coupons'] = array('codes' => $r['codes'], 'applied' => $r['applied']);
    if ($view['lines']) $view['totals'] = sefid_dcp_totals($sub, max(0, $sub - $r['discount']), array('discount' => $r['discount']));
    foreach ($r['refused'] as $code => $why) {
        $view['messages'][] = array('type' => 'warning', 'code' => $why[0], 'text' => $why[1] !== '' ? $why[1] : $why[0], 'path' => '$.coupons');
    }
    return sefid_store_ok($view);
}

/** cart.clear's reason (ACP's intent traces): one counter per reason, no person, nothing else. */
function sefid_dcp_clear_reason($reason) {
    $known = array('price', 'delivery_cost', 'delivery_speed', 'fit', 'trust', 'returns', 'payment_options', 'comparing', 'later', 'other');
    if (!in_array($reason, $known, true)) return;
    $all = get_option('sefid_dcp_clear_reasons', array());
    if (!is_array($all)) $all = array();
    $all[$reason] = (int) ($all[$reason] ?? 0) + 1;
    update_option('sefid_dcp_clear_reasons', $all, false);
}

/**
 * products.related (DCP §9.3): goes_well_with from the product's cross-sells, similar from its upsells and
 * WooCommerce's related products, substitute the same but only what is in stock (for a product that is not).
 */
function sefid_store_products_related($request) {
    if (!function_exists('wc_get_product')) return sefid_store_no('woocommerce_inactive');
    $p = sefid_store_body($request);
    $prod = wc_get_product(absint(preg_replace('/^live:/', '', sefid_word($p['id'] ?? ''))));
    if (!sefid_product_public($prod)) return sefid_store_no('not_found');
    $rel = isset($p['relation']) ? sefid_word($p['relation']) : 'similar';
    $limit = min(10, max(1, isset($p['limit']) ? absint($p['limit']) : 5));
    if ($rel === 'goes_well_with') $ids = $prod->get_cross_sell_ids();
    elseif ($rel === 'similar' || $rel === 'substitute') $ids = array_merge($prod->get_upsell_ids(), wc_get_related_products($prod->get_id(), $limit * 3));
    else return sefid_store_no('unknown_relation');
    $out = array();
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        if ($id === $prod->get_id() || count($out) >= $limit) continue;
        $other = wc_get_product($id);
        if (!sefid_product_public($other) || ($rel === 'substitute' && !$other->is_in_stock())) continue;
        $out[] = sefid_store_product($other);
    }
    return sefid_store_ok(array('products' => $out, 'relation' => $rel));
}

/** Two JSON values the same, whatever their key order (the agent sends the quote back with its keys sorted). */
function sefid_dcp_same($a, $b) {
    $c = function ($v) { return \SefidDev\OpenAction\Canon::of(json_decode(wp_json_encode($v), false)); };
    return $c($a) === $c($b);
}

/** The order@1 additions of DCP §9.3, from a WooCommerce order: status, totals, page, parcels and refunds. */
function sefid_dcp_order_extras($o) {
    $status = array('pending' => 'created', 'on-hold' => 'manual_review', 'processing' => 'processing', 'completed' => 'completed', 'cancelled' => 'canceled', 'refunded' => 'canceled', 'failed' => 'canceled', 'checkout-draft' => 'created');
    $code = $status[$o->get_status()] ?? $o->get_status();
    $tracking = sefid_tracking_meta($o);
    if ($code === 'processing' && !empty($tracking)) $code = 'shipped';
    $extra = array(
        'statusCode' => $code,
        'permalink'  => $o->get_view_order_url(),
        'totals'     => sefid_dcp_totals($o->get_subtotal(), $o->get_total(), array('discount' => $o->get_discount_total(), 'delivery' => $o->get_shipping_total(), 'tax' => $o->get_total_tax(), 'amount_refunded' => $o->get_total_refunded())),
    );
    if (!empty($tracking)) {
        // the shop's tracking fields, whatever they are called: a link is the tracking page, the rest the number
        $f = array('id' => 'f-' . $o->get_id(), 'type' => 'shipping', 'status' => $code === 'completed' ? 'delivered' : 'shipped');
        foreach ((array) $tracking as $v) {
            $v = (string) $v;
            if (strpos($v, 'https://') === 0 && !isset($f['trackingUrl'])) $f['trackingUrl'] = $v;
            elseif (!isset($f['trackingNumber'])) $f['trackingNumber'] = $v;
        }
        $extra['fulfillments'] = array($f);
    }
    $adj = array();
    foreach ($o->get_refunds() as $r) {
        $at = $r->get_date_created();
        $adj[] = array('id' => 'r-' . $r->get_id(), 'type' => 'refund', 'status' => 'completed', 'at' => $at ? $at->date('c') : null, 'amount' => sefid_dcp_int($r->get_amount()), 'description' => (string) $r->get_reason());
    }
    if ($adj) $extra['adjustments'] = $adj;
    $links = sefid_dcp_links();
    if ($links) $extra['links'] = $links;
    return $extra;
}
