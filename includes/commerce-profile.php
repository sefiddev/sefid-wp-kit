<?php
/**
 * DCP's public commerce profile (spec §9, io.github.sefiddev/open-action-commerce) from the store callbacks this plugin
 * already has. Sefid reads the store's own bodies (profile io.github.sefiddev/sefid-store) and goes on reading them
 * unchanged; an agent that is not Sefid, and any plain MCP client, gets the shapes the public spec promises: money as a
 * whole number in the currency's smallest unit, product@1, cart@1, address-list@1, quote@1, order@1.
 *
 * Declared only where it is true: the shop's currency is an ISO 4217 one and WooCommerce counts its decimals the way
 * ISO 4217 does. A shop that shows euros without cents, or sells in toman, declares sefid-store alone.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Whether this shop's money fits money@1. */
function sefid_commerce_ready() {
    if (!function_exists('get_woocommerce_currency') || !function_exists('wc_get_price_decimals') || !function_exists('sefid_dcp_int')) return false;
    $cur = (string) get_woocommerce_currency();
    if (!preg_match('/^[A-Z]{3}$/', $cur) || in_array($cur, array('IRT', 'BTC'), true)) return false; // toman is no ISO 4217 code
    $none = array('BIF', 'CLP', 'DJF', 'GNF', 'IRR', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF');
    $three = array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND');
    $want = in_array($cur, $none, true) ? 0 : (in_array($cur, $three, true) ? 3 : 2);
    return (int) wc_get_price_decimals() === $want;
}

/** Whether the caller is Sefid's own agent. */
function sefid_is_sefid($agent) {
    return in_array((string) $agent, array('https://sefid.dev/api/v2/open-action/agent.json', 'https://eu.sefid.dev/api/v2/open-action/agent.json', sefid_oa_sefid_doc()), true);
}

/** Whether this caller gets the public shapes: everyone but Sefid's own agent, in a shop that declares them. */
function sefid_commerce_for($agent) {
    return !sefid_is_sefid($agent) && sefid_commerce_ready();
}

function sefid_commerce_money($v, $currency = '') {
    return array('amount' => sefid_dcp_int($v), 'currency' => $currency !== '' ? $currency : (string) get_woocommerce_currency());
}

/** The public profile's arguments as the store callbacks take them; the store's own names still work. */
function sefid_commerce_args($tool, array $a) {
    if ($tool === 'products.get' && !isset($a['id']) && !isset($a['ids']) && !empty($a['url']) && function_exists('url_to_postid')) $a['id'] = (string) url_to_postid((string) $a['url']);
    if ($tool === 'cart.add' && isset($a['variantId']) && !isset($a['variationId'])) $a['variationId'] = $a['variantId'];
    if ($tool === 'cart.remove' && isset($a['quantity'])) $a['removeQuantity'] = $a['quantity'];
    if (in_array($tool, array('cart.add', 'cart.remove', 'cart.clear'), true) && isset($a['rev'])) $a['ifRev'] = $a['rev'];
    if ($tool === 'addresses.add' && !isset($a['fields'])) {
        $f = array();
        foreach (array('label', 'city', 'postcode', 'region', 'country', 'recipient', 'phone') as $k) if (isset($a[$k]) && is_scalar($a[$k])) $f[$k] = (string) $a[$k];
        if (isset($a['line']) && is_scalar($a['line'])) $f['address'] = (string) $a['line'];
        $a['fields'] = $f;
    }
    return $a;
}

function sefid_commerce_product($p) {
    $p = (array) $p;
    $out = array('id' => (string) $p['id'], 'title' => (string) $p['title'], 'price' => sefid_commerce_money($p['price']), 'inStock' => (bool) $p['inStock']);
    if (isset($p['salePrice']) && $p['salePrice'] !== null) $out['salePrice'] = sefid_commerce_money($p['salePrice']);
    foreach (array('url', 'image', 'media', 'categories', 'description') as $k) if (!empty($p[$k])) $out[$k] = $p[$k];
    $vars = array();
    foreach ((array) ($p['variations'] ?? array()) as $v) {
        $v = (array) $v;
        $vars[] = array('id' => (string) $v['id'], 'attributes' => (object) $v['attributes'], 'price' => sefid_commerce_money($v['price']), 'inStock' => (bool) $v['inStock']);
    }
    if ($vars) $out['variants'] = $vars;
    return $out;
}

function sefid_commerce_cart(array $d, $uid) {
    $lines = array();
    $cur = (string) ($d['currency'] ?? '');
    foreach ((array) ($d['lines'] ?? array()) as $l) {
        $l = (array) $l;
        $lines[] = array('lineId' => (string) $l['lineId'], 'productId' => (string) $l['productId'], 'title' => (string) $l['name'], 'quantity' => (int) $l['quantity'],
            'price' => sefid_commerce_money($l['price'], $cur), 'total' => sefid_commerce_money($l['total'], $cur)) + (empty($l['variationId']) ? array() : array('variantId' => (string) $l['variationId']));
    }
    $out = array('rev' => isset($d['rev']) ? (int) $d['rev'] : sefid_cart_rev(sefid_cart_read($uid)), 'lines' => $lines, 'total' => sefid_commerce_money($d['total'] ?? 0, $cur));
    foreach (array('totals', 'messages', 'continue') as $k) if (!empty($d[$k])) $out[$k] = $d[$k];
    // cart@1 says one total: with coupons it is the one after them
    foreach ((array) ($d['totals'] ?? array()) as $t) if (($t['type'] ?? '') === 'total') $out['total']['amount'] = (int) $t['amount'];
    if (!empty($d['coupons'])) {
        $out['coupons'] = $d['coupons'];
        foreach ((array) ($out['coupons']['applied'] ?? array()) as $i => $c) $out['coupons']['applied'][$i]['amount'] = abs((int) $c['amount']); // what it takes off, positive (bug 1268)
    }
    return $out;
}

function sefid_commerce_address($a) {
    $a = (array) $a;
    $out = array('id' => (string) ($a['id'] ?? ''), 'city' => (string) ($a['city'] ?? ''), 'line' => trim((string) ($a['address'] ?? '')));
    foreach (array('label', 'postcode', 'region', 'country', 'recipient', 'phone') as $k) if (isset($a[$k]) && (string) $a[$k] !== '') $out[$k] = (string) $a[$k];
    return $out;
}

/** A store callback's envelope in the public shape of its tool. A «no» keeps its reason; only its data was the store's. */
function sefid_commerce_envelope($tool, $e, array $asked, $uid) {
    $d = json_decode(wp_json_encode($e['data'] ?? new stdClass()), true);
    $d = is_array($d) ? $d : array();
    if (($d['error'] ?? '') === 'stale') {
        // the write changed nothing; the cart as it now is comes with the no (§9.2)
        $e['reason']['code'] = 'stale';
        $e['type'] = 'cart@1';
        $g = $uid ? null : sefid_guest();
        $now = $g ? sefid_guest_cart($g) : sefid_cart_read($uid);
        $e['data'] = sefid_commerce_cart(array('rev' => sefid_cart_rev($now)) + sefid_cart_view($now, $uid), $uid);
        return $e;
    }
    if (($e['status'] ?? '') !== 'done') return $e;
    switch ($tool) {
        case 'products.search':
        case 'products.related':
        case 'products.get':
            $list = array_map('sefid_commerce_product', (array) ($d['products'] ?? array()));
            if ($tool === 'products.get' && !isset($asked['ids'])) {
                $e['type'] = 'product@1';
                $e['data'] = $list[0];
            } else {
                $e['type'] = 'product-list@1';
                $e['data'] = array('products' => $list) + (isset($d['notFound']) ? array('notFound' => $d['notFound']) : array());
            }
            break;
        case 'cart.get':
        case 'cart.add':
        case 'cart.remove':
        case 'cart.clear':
        case 'cart.coupons':
        case 'cart.merge':
            $e['type'] = 'cart@1';
            $e['data'] = sefid_commerce_cart($d, $uid);
            break;
        case 'addresses.form':
            $e['type'] = 'address-form@1';
            break;
        case 'addresses.list':
        case 'addresses.add':
            $list = array_map('sefid_commerce_address', (array) ($d['addresses'] ?? array()));
            $e['type'] = 'address-list@1';
            $e['data'] = array('addresses' => $list);
            if ($tool === 'addresses.add' && $list) $e['data']['added'] = $list[count($list) - 1]['id'];
            break;
        case 'delivery.options':
            $e['type'] = 'delivery-options@1';
            break;
        case 'checkout.quote':
            $e['type'] = 'quote@1';
            $e['data'] = $e['data']->quote; // as it was signed, not read and written again
            break;
        case 'checkout.start':
            $cur = (string) ($d['currency'] ?? '');
            $e['type'] = 'order@1';
            $e['data'] = array('id' => (string) $d['orderId'], 'number' => (string) $d['orderId'], 'status' => 'created', 'date' => gmdate('c'), 'total' => sefid_commerce_money($d['total'], $cur),
                'links' => array(array('url' => (string) $d['payUrl'], 'label' => __('Pay', 'sefid-dcp-for-woocommerce'), 'kind' => 'pay')));
            if (!empty($d['totals'])) $e['data']['totals'] = $d['totals'];
            break;
    }
    return $e;
}
