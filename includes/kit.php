<?php
/**
 * The plugin itself: its settings, its calls to Sefid, the chat on the page, the product sync, the notices and the
 * settings screen. The main file loads it once, however many copies of the plugin are switched on.
 */

if (!defined('ABSPATH')) {
    exit;
}

// <panel>
// the copy a shop downloads from its own Sefid panel: its keys, its updates, its translation
if (file_exists(__DIR__ . '/panel-copy.php')) require_once __DIR__ . '/panel-copy.php';
// </panel>
if (!defined('SEFID_DEFAULT_API_BASE')) define('SEFID_DEFAULT_API_BASE', SEFID_API_IRAN);

// the shop's products, a customer's orders, cart, addresses and checkout
require_once __DIR__ . '/store.php';
// delivery choices, the signed quote, typed totals, coupons
require_once __DIR__ . '/dcp-commerce.php';
// DCP: how Sefid and other agents reach the functions of the two files above, and how the shop reaches Sefid
require_once __DIR__ . '/open-action.php';
// the shop's own tools, and WordPress's privacy tools
require_once __DIR__ . '/own-tools.php';
// a cart for somebody who is not signed in, ending at the shop's own checkout
require_once __DIR__ . '/guest-cart.php';
// The same functions as WordPress abilities (WordPress 6.9 and later; nothing happens before that). A site that does
// not want them writes define('SEFID_ABILITIES', false); in wp-config.php.
if (!defined('SEFID_ABILITIES') || SEFID_ABILITIES) {
    require_once __DIR__ . '/abilities.php';
}

// orders are read and written through WooCommerce's own functions only, so both of its newer ways are fine
add_action('before_woocommerce_init', function () {
    if (!class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) return;
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', SEFID_FILE, true);
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', SEFID_FILE, true);
});

/* ── Settings ─────────────────────────────────────────────────────────── */

function sefid_defaults() {
    return (array) apply_filters('sefid_defaults', array(
        'public_key'     => '',
        'secret_key'     => '',
        'widget_id'      => '',
        'api_base'       => SEFID_DEFAULT_API_BASE,
        'widget_enabled' => '1',
        'sync_enabled'   => '1',
        // 'sync' keeps the public product data in Sefid (recommended); 'live' lets Sefid ask this shop on each search
        'product_source' => 'sync',
        // two things the owner agrees to here, each off until then: orders sent as their status changes, and a customer
        // known by the mobile number they confirmed in the chat, without signing in to the store
        'share_orders'   => '0',
        'phone_signin'   => '0',
        // customer notices share a customer identifier and the notice text with Sefid: off until the owner turns them on
        'notify_enabled' => '0',
        'notify_notes'   => '0',
        'sync_page'      => 0,       // 0 = no catalogue sync in progress
        'initial_done'   => '0',
        'retry'          => array(), // product id => attempts, for what did not reach Sefid
    ));
}

/** The settings, read once per request. Never autoloaded: they hold the secret key. */
function sefid_opts() {
    if (isset($GLOBALS['sefid_opts_cache'])) return $GLOBALS['sefid_opts_cache'];
    $o = get_option(SEFID_OPT, null);
    if ($o === null) {
        // once, from the three options of the versions before 3.0
        $legacy = get_option(SEFID_OPT_LEGACY, array());
        $o = is_array($legacy) ? $legacy : array();
        if ($o) {
            $o['sync_page']    = (int) get_option('sefid_sync_page', 0);
            $o['initial_done'] = get_option('sefid_initial_synced') ? '1' : '0';
            $o = wp_parse_args($o, sefid_defaults());
            sefid_opts_write($o);
            delete_option(SEFID_OPT_LEGACY);
            delete_option('sefid_sync_page');
            delete_option('sefid_initial_synced');
        }
    }
    $GLOBALS['sefid_opts_cache'] = wp_parse_args(is_array($o) ? $o : array(), sefid_defaults());
    return $GLOBALS['sefid_opts_cache'];
}

function sefid_opts_forget() {
    unset($GLOBALS['sefid_opts_cache']);
}
add_action('update_option_' . SEFID_OPT, 'sefid_opts_forget');
add_action('add_option_' . SEFID_OPT, 'sefid_opts_forget');
add_action('switch_blog', 'sefid_opts_forget');

function sefid_opt($key) {
    $o = sefid_opts();
    return isset($o[$key]) ? $o[$key] : '';
}

/** The settings as they are in the database now: a sync runs for a while, and the owner may save the form meanwhile. */
function sefid_opts_fresh() {
    wp_cache_delete(SEFID_OPT, 'options');
    sefid_opts_forget();
    return sefid_opts();
}

/** Writes the settings as they are given: the plugin's own write, not the form's (sefid_sanitize_options knows it by the mark). */
function sefid_opts_write($o) {
    $GLOBALS['sefid_own_write'] = true;
    update_option(SEFID_OPT, $o, false);
    $GLOBALS['sefid_own_write'] = false;
    $GLOBALS['sefid_opts_cache'] = $o;
}

/** Changes a few settings and leaves the rest as the database has them. */
function sefid_opt_set($changes) {
    $o = array_merge(sefid_opts_fresh(), $changes);
    sefid_opts_write($o);
    return $o;
}

/**
 * Whether the plugin talks to Sefid at all: the keys are there. A site switches it off without losing its settings with
 * add_filter('sefid_active', '__return_false'), for example on a test copy of the shop.
 */
function sefid_is_configured() {
    return sefid_opt('api_base') && sefid_opt('public_key') && sefid_opt('secret_key') && apply_filters('sefid_active', true);
}

/* ── Signatures ───────────────────────────────────────────────────────── */

function sefid_b64url($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** The signed word on who the visitor is: base64url(json) . hmac_hex(secret, that). */
function sefid_build_identity_token($payload) {
    $secret = sefid_opt('secret_key');
    if (!$secret) return '';
    $body = sefid_b64url(wp_json_encode($payload));
    return $body . '.' . hash_hmac('sha256', $body, $secret);
}

/** The signature of one of Sefid's calls to this shop (sefid_verify_signed): METHOD\npath\nts\nnonce\nsha256_hex(body). */
function sefid_sign_request($method, $path, $timestamp, $nonce, $body) {
    $secret = sefid_opt('secret_key');
    $canonical = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    return hash_hmac('sha256', $canonical, $secret);
}

/* ── Calls to Sefid ───────────────────────────────────────────────────── */

/**
 * One call to Sefid over DCP (includes/open-action.php): signed with this shop's own key, over HTTPS. It waits for the
 * answer, so it runs only where nobody waits for a page: in the jobs of sefid_later, on cron and on the settings screen.
 * When Sefid cannot be reached no call is made for five minutes; $force asks all the same (the settings screen).
 *
 * @return array|WP_Error|false false when it was not made.
 */
function sefid_send($method, $path, $body = null, $force = false) {
    if (!sefid_is_configured()) return false;
    if (!$force && get_transient(SEFID_OFFLINE_T)) return false;
    $res = sefid_oa_tell($method, $path, $body);
    if (is_wp_error($res)) set_transient(SEFID_OFFLINE_T, 1, 5 * MINUTE_IN_SECONDS);
    elseif ($force) delete_transient(SEFID_OFFLINE_T);
    return $res;
}

/**
 * Something Sefid should hear, kept until the page has been served (sefid_run_later): 'products' and 'orders' take an
 * id, and an id counts once however often it changed; 'send' takes array(path, body).
 */
function sefid_later($job, $what) {
    if (did_action('shutdown')) {
        wp_schedule_single_event(time(), SEFID_LATER_HOOK, array($job, array($what)));
        return;
    }
    if (empty($GLOBALS['sefid_later'])) {
        $GLOBALS['sefid_later'] = array();
        if (!has_action('shutdown', 'sefid_run_later')) add_action('shutdown', 'sefid_run_later', 50);
    }
    $GLOBALS['sefid_later'][$job][is_array($what) ? md5((string) wp_json_encode($what)) : (int) $what] = $what;
}

/** Ends the page for the visitor where the server can do that; false where whatever runs now would keep them waiting. */
function sefid_page_served() {
    if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) return true;
    $end = function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : '');
    if ($end === '') return false;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    call_user_func($end);
    return true;
}

/** After the page: the jobs run here, or a moment later on cron where the server cannot let the visitor go first. */
function sefid_run_later() {
    $jobs = isset($GLOBALS['sefid_later']) ? $GLOBALS['sefid_later'] : array();
    $GLOBALS['sefid_later'] = array();
    if (!$jobs) return;
    $now = sefid_page_served();
    foreach ($jobs as $job => $list) {
        if ($now) sefid_do_job($job, array_values($list));
        else wp_schedule_single_event(time(), SEFID_LATER_HOOK, array($job, array_values($list)));
    }
}

/** One kind of job. Products that do not arrive wait in their own queue; the rest is tried again twice, ten minutes apart. */
function sefid_do_job($job, $list, $tried = 0) {
    if (!sefid_is_configured() || !is_array($list)) return;
    sefid_opts_fresh();
    if ($job === 'products') {
        if (sefid_opt('sync_enabled') !== '1' || !function_exists('wc_get_product')) return;
        $now = array_slice($list, 0, SEFID_ROUND);
        $left = array_merge(sefid_send_products($now), array_slice($list, SEFID_ROUND));
        if ($left) sefid_retry_add($left);
        return;
    }
    $again = array();
    foreach ($list as $what) {
        $res = $job === 'orders' ? sefid_tell_order($what) : sefid_send('POST', $what[0], $what[1]);
        if (sefid_send_refused($res)) $again[] = $what;
    }
    if ($again && $tried < 2) wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, SEFID_LATER_HOOK, array($job, $again, $tried + 1));
}
add_action(SEFID_LATER_HOOK, 'sefid_do_job', 10, 3);

/**
 * Which of Sefid's two services knows this shop, asked of the one set now first. Sefid knows a shop by its address and
 * the key of its DCP document. Returns the service's address, or '' when neither answered yes.
 */
function sefid_find_region($first) {
    static $found = array(); // WordPress cleans a new option twice on its first save
    $first = rtrim((string) $first, '/');
    if (isset($found[$first])) return $found[$first];
    $found[$first] = '';
    foreach (array_values(array_unique(array_filter(array($first, SEFID_API_IRAN, SEFID_API_EU)))) as $base) {
        try {
            $r = sefid_oa_client()->call(sefid_oa_sefid_doc($base), 'verify', array('from' => 'wp-kit'));
            if (isset($r['structuredContent']['status']) && $r['structuredContent']['status'] === 'done') {
                $found[$first] = $base;
                break;
            }
        } catch (Throwable $e) {
            continue;
        }
    }
    return $found[$first];
}

/** A service's name for the settings screen. */
function sefid_region_name($base) {
    return (rtrim((string) $base, '/') === SEFID_API_EU) ? __('Sefid Europe', 'sefid-dcp-for-woocommerce') : __('Sefid Iran', 'sefid-dcp-for-woocommerce');
}

/** True when the call did not reach Sefid, or was not made. */
function sefid_send_failed($res) {
    return ($res === false) || is_wp_error($res);
}

/**
 * True when it should be tried again: it never reached Sefid, or Sefid refused it for a reason that clears up, such as
 * a shop that is not switched on yet (401, 403), too many requests (429) or an error of its own (5xx).
 */
function sefid_send_refused($res) {
    if (sefid_send_failed($res)) return true;
    $code = (int) wp_remote_retrieve_response_code($res);
    return $code === 401 || $code === 403 || $code === 429 || $code >= 500;
}

/* ── Chat widget ──────────────────────────────────────────────────────── */

/** Signed-in customer's mobile number, normalised. */
function sefid_current_user_phone($user) {
    $phone = get_user_meta($user->ID, 'billing_phone', true);
    if (!$phone) $phone = get_user_meta($user->ID, 'phone', true);
    if (!$phone) return '';
    $p = preg_replace('/[^0-9+]/', '', $phone);
    $p = preg_replace('/^(\+?98|0098)/', '0', $p);
    if (strlen($p) === 10 && substr($p, 0, 1) === '9') $p = '0' . $p;
    return $p;
}

/**
 * The signed-in visitor's proof for the chat, valid 10 minutes. The widget asks for a fresh one before every message
 * (sefid_rest_identity), so signing out of the shop signs out of the chat too.
 */
define('SEFID_IDENTITY_TTL', 10 * 60);
function sefid_identity_for($user) {
    $now = time();
    return sefid_build_identity_token(array(
        'loggedIn'   => true,
        'externalId' => (string) $user->ID,
        'name'       => $user->display_name,
        'phone'      => sefid_current_user_phone($user),
        'email'      => $user->user_email,
        'iat'        => $now,
        'exp'        => $now + SEFID_IDENTITY_TTL,
    ));
}

/**
 * The chat: one async script in the footer, served by Sefid like the chat itself. Nothing about the visitor is printed
 * in the page; before the script stands only the address, on this site, where the widget asks who is signed in when the
 * visitor sends a message.
 */
function sefid_inject_widget() {
    if (sefid_opt('widget_enabled') !== '1' || !sefid_is_configured()) return;
    $base = rtrim(sefid_opt('api_base'), '/');
    $args = version_compare(get_bloginfo('version'), '6.3', '>=') ? array('in_footer' => true, 'strategy' => 'async') : true;
    // no version of ours on it: the file is the service's, and its own cache headers say when it changes
    wp_enqueue_script('sefid-widget', esc_url_raw($base . '/api/widget/loader.js'), array(), null, $args); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion

    // the address answers only on this site, with WordPress's own cookie and REST nonce
    $js = 'window.__SEFID_IDENTITY_URL__=' . wp_json_encode(esc_url_raw(rest_url('sefid/v1/identity')))
        . ';window.__SEFID_IDENTITY_NONCE__=' . wp_json_encode(wp_create_nonce('wp_rest'))
        . ';window.__SEFID_LOGIN_URL__=' . wp_json_encode(esc_url_raw(function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : wp_login_url())) . ';';
    wp_add_inline_script('sefid-widget', $js, 'before');
}
add_action('wp_enqueue_scripts', 'sefid_inject_widget');

/** The widget's script tag carries which agent it is (data-sefid-id), as the loader reads it. */
function sefid_widget_tag($tag, $handle) {
    if ($handle !== 'sefid-widget') return $tag;
    $embed_id = sefid_opt('widget_id');
    if (!$embed_id) $embed_id = sefid_opt('public_key');
    return str_replace(' src=', ' data-sefid-id="' . esc_attr($embed_id) . '" src=', $tag);
}
add_filter('script_loader_tag', 'sefid_widget_tag', 10, 2);

/* ── Notices shown inside the widget ──────────────────────────────────── */

/**
 * Hands a notice to the chat on this page. The widget's script takes it at once, or finds it in the queue when it
 * loads later.
 */
function sefid_notify_js($notice) {
    $json = wp_json_encode($notice);
    if (!$json) return;
    // a script of its own, in the footer: tied to the chat's, it would take the async from it, and a block theme draws
    // the order's page before the chat's script is known
    if (!wp_script_is('sefid-notices', 'registered')) wp_register_script('sefid-notices', false, array(), SEFID_VERSION, true);
    wp_enqueue_script('sefid-notices');
    wp_add_inline_script('sefid-notices', '(function(n){'
        . 'if(window.SefidNotify){window.SefidNotify(n);}'
        . 'else{window.SefidNotifyQueue=window.SefidNotifyQueue||[];window.SefidNotifyQueue.push(n);}'
        . '})(' . $json . ');');
}

/** Whether news of an order is shown in the chat: with the owner's notices, which are off until they turn them on. */
function sefid_order_notices() {
    return sefid_opt('widget_enabled') === '1' && sefid_is_configured() && apply_filters('sefid_order_notices', sefid_opt('notify_enabled') === '1');
}

/** Thank-you page: tell the customer where the order stands, inside the chat. */
function sefid_notify_thankyou($order_id) {
    if (!sefid_order_notices()) return;
    if (!$order_id || !function_exists('wc_get_order')) return;
    $order = wc_get_order($order_id);
    if (!$order) return;
    $no = $order->get_order_number();
    $status = $order->get_status();

    // The notice id carries the order number, so a page refresh cannot repeat it.
    if ($order->is_paid() || in_array($status, array('processing', 'completed'), true)) {
        sefid_notify_js(array(
            'id'        => 'payment-succeeded:' . $no,
            'kind'      => 'payment-succeeded',
            /* translators: %s: order number */
            'text'      => sprintf(__('Payment for order %s went through. Your order is being prepared; ask me anything here.', 'sefid-dcp-for-woocommerce'), $no),
            'important' => true,
        ));
        return;
    }
    if (in_array($status, array('failed', 'cancelled'), true)) {
        sefid_notify_js(array(
            'id'        => 'payment-failed:' . $no,
            'kind'      => 'payment-failed',
            /* translators: %s: order number */
            'text'      => sprintf(__('Payment for order %s did not go through. Shall I help you try again?', 'sefid-dcp-for-woocommerce'), $no),
            'important' => true,
        ));
        return;
    }
    sefid_notify_js(array(
        'id'        => 'order-placed:' . $no,
        'kind'      => 'order-placed',
        /* translators: %s: order number */
        'text'      => sprintf(__('Order %s is placed and waiting for payment. If you get stuck, just ask here.', 'sefid-dcp-for-woocommerce'), $no),
        'important' => true,
    ));
}
add_action('woocommerce_thankyou', 'sefid_notify_thankyou', 20, 1);

/** Status change while the customer is on the site — shown only to that customer. */
function sefid_notify_order_status($order_id, $from, $to, $order = null) {
    if (!sefid_order_notices()) return;
    if (!is_user_logged_in() || !$order) return;
    if ((int) $order->get_customer_id() !== get_current_user_id()) return;

    $no = $order->get_order_number();
    $map = array(
        /* translators: %s: order number */
        'processing' => __('Order %s is paid and being prepared.', 'sefid-dcp-for-woocommerce'),
        /* translators: %s: order number */
        'completed'  => __('Order %s is complete and on its way to you.', 'sefid-dcp-for-woocommerce'),
        /* translators: %s: order number */
        'failed'     => __('Payment for order %s did not go through.', 'sefid-dcp-for-woocommerce'),
        /* translators: %s: order number */
        'cancelled'  => __('Order %s was cancelled.', 'sefid-dcp-for-woocommerce'),
        /* translators: %s: order number */
        'refunded'   => __('Order %s has been refunded.', 'sefid-dcp-for-woocommerce'),
    );
    if (!isset($map[$to])) return;
    sefid_notify_js(array(
        'id'        => 'order-status:' . $no . ':' . $to,
        'kind'      => $to === 'failed' ? 'payment-failed' : 'order-placed',
        'text'      => sprintf($map[$to], $no),
        'important' => true,
    ));
}
add_action('woocommerce_order_status_changed', 'sefid_notify_order_status', 25, 4);

/* ── Turning a WooCommerce product into a Sefid record ─────────────────── */

/**
 * A product as it is sent: what the shop shows on its page, and up to 30 public custom fields. Protected fields (a
 * leading underscore) and any whose name looks like a secret or a buying price stay here.
 */
function sefid_collect_raw_product($product) {
    if (!$product || !is_a($product, 'WC_Product')) return null;
    $id = $product->get_id();

    $rec = array(
        'product_id'        => (string) $id,
        'name'              => $product->get_name(),
        'regular_price'     => $product->get_regular_price(),
        // only while it runs: a sale planned for later was told as today's price
        'sale_price'        => $product->is_on_sale() ? $product->get_sale_price() : '',
        'sku'               => $product->get_sku(),
        'stock_status'      => $product->get_stock_status(),
        'stock_qty'         => $product->get_stock_quantity(),
        'short_description' => wp_strip_all_tags($product->get_short_description()),
        'description'       => wp_strip_all_tags($product->get_description()),
        'weight'            => $product->get_weight(),
        'product_url'       => get_permalink($id),
        'shippable'         => (!($product->is_virtual() || $product->is_downloadable())) ? '1' : '0',
        'currency_code'     => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
    );

    $img_id = $product->get_image_id();
    if ($img_id) {
        $url = wp_get_attachment_image_url($img_id, 'medium');
        if ($url) $rec['image_url'] = $url;
    }

    $cats = array();
    foreach (wp_get_post_terms($id, 'product_cat') as $t) {
        if (is_object($t)) $cats[] = $t->name;
    }
    if ($cats) $rec['categories'] = implode(', ', $cats);

    foreach ($product->get_attributes() as $attr) {
        if (!is_object($attr)) continue;
        $name = $attr->get_name();
        $label = function_exists('wc_attribute_label') ? wc_attribute_label($name) : $name;
        $opts = array();
        if (method_exists($attr, 'is_taxonomy') && $attr->is_taxonomy()) {
            foreach (wp_get_post_terms($id, $name) as $t) if (is_object($t)) $opts[] = $t->name;
        } else {
            $opts = $attr->get_options();
        }
        if ($label && $opts) {
            $rec['attr_' . sanitize_key($label)] = implode(', ', array_map('strval', (array) $opts));
        }
    }

    // Public custom meta, capped and filtered. Sensitive-looking keys are skipped outright.
    $metas = get_post_meta($id);
    if (is_array($metas)) {
        $n = 0;
        foreach ($metas as $key => $vals) {
            if ($n >= 30) break;
            if (strpos($key, '_') === 0) continue;
            if (isset($rec[$key])) continue;
            if (!is_array($vals) || !isset($vals[0]) || !is_scalar($vals[0])) continue;
            $v = (string) $vals[0];
            if ($v === '' || strlen($v) > 500) continue;
            if (preg_match('/(pass|secret|token|api[_-]?key|hash|cvv|iban|card|account|cost|buy|purchase|wholesale|profit|margin)/i', $key)) continue;
            $rec[$key] = $v;
            $n++;
        }
    }

    if ($product->is_type('variable')) {
        $variations = array();
        foreach ($product->get_children() as $vid) {
            $v = wc_get_product($vid);
            if (!sefid_product_public($v)) continue; // a switched-off size or colour is not the shop's to show
            $attrs = array();
            foreach ($v->get_variation_attributes() as $k => $val) {
                $attrs[str_replace('attribute_', '', $k)] = $val;
            }
            $variations[] = array(
                'attributes' => $attrs,
                'price'      => $v->get_price() !== '' ? (float) $v->get_price() : null,
                'inStock'    => $v->is_in_stock(),
                'stockQty'   => $v->get_stock_quantity(),
                'sku'        => $v->get_sku(),
                'externalId' => (string) $vid,
            );
        }
        if ($variations) $rec['variations'] = $variations;
    }

    return $rec;
}

/* ── Product sync ─────────────────────────────────────────────────────── */

/**
 * What did not reach Sefid waits here, product id => attempts, and is sent again on cron, so the products Sefid has
 * catch up with the shop's by themselves. When more wait than the queue takes, the whole catalogue is sent again.
 */
define('SEFID_RETRY_MAX', 1000);
define('SEFID_RETRY_ATTEMPTS', 5);
define('SEFID_ROUND', 40); // products sent in one go

/** Sends these products as they are now: what a visitor can see is sent, the rest is taken out. Returns the ids that did not arrive. */
function sefid_send_products($ids) {
    $records = array();
    $left = array();
    foreach ($ids as $id) {
        $p = wc_get_product((int) $id);
        $rec = sefid_product_public($p) ? sefid_collect_raw_product($p) : null;
        if ($rec) $records[(int) $id] = $rec;
        elseif (sefid_send_refused(sefid_send('DELETE', '/api/ingest/products/' . rawurlencode((string) (int) $id)))) $left[] = (int) $id;
    }
    foreach (array_chunk($records, 20, true) as $batch) {
        $res = sefid_send('POST', '/api/ingest/products/raw', array('entity' => 'product', 'products' => array_values($batch)));
        if (sefid_send_refused($res)) $left = array_merge($left, array_keys($batch));
    }
    return $left;
}

function sefid_retry_add($ids) {
    $o = sefid_opts_fresh();
    $retry = is_array($o['retry']) ? $o['retry'] : array();
    $full = false;
    foreach ($ids as $id) {
        $id = (int) $id;
        if (isset($retry[$id])) continue;
        if (count($retry) >= SEFID_RETRY_MAX) {
            $full = true;
            break;
        }
        $retry[$id] = 0;
    }
    sefid_opt_set(array('retry' => $retry));
    sefid_retry_schedule();
    if ($full) sefid_start_initial_sync();
}

/** The wait grows with the attempts: 2, 4, 8, 16, 32 minutes. */
function sefid_retry_schedule($attempts = 0) {
    if (wp_next_scheduled(SEFID_RETRY_HOOK)) return;
    wp_schedule_single_event(time() + min(32, pow(2, max(1, (int) $attempts + 1))) * MINUTE_IN_SECONDS, SEFID_RETRY_HOOK);
}

/** The next of the waiting products, on cron. */
function sefid_run_retry() {
    if (sefid_opt('sync_enabled') !== '1' || !sefid_is_configured() || !function_exists('wc_get_product')) return;
    $retry = sefid_opt('retry');
    if (!is_array($retry) || !$retry) return;
    $round = array_slice(array_keys($retry), 0, SEFID_ROUND);
    $left  = sefid_send_products($round);
    $o     = sefid_opts_fresh(); // others may have joined the queue meanwhile
    $retry = is_array($o['retry']) ? $o['retry'] : array();
    $down  = count($left) === count($round); // nothing arrives: Sefid is away, and no product is given up for that
    $worst = 0;
    foreach ($round as $id) {
        if (!isset($retry[$id])) continue;
        $n = (int) $retry[$id] + 1;
        if (!in_array($id, $left, true) || ($n >= SEFID_RETRY_ATTEMPTS && !$down)) {
            unset($retry[$id]);
            continue;
        }
        $retry[$id] = min($n, SEFID_RETRY_ATTEMPTS - 1);
        $worst = max($worst, $retry[$id]);
    }
    sefid_opt_set(array('retry' => $retry));
    if ($retry) sefid_retry_schedule($down ? $worst : 0);
}
add_action(SEFID_RETRY_HOOK, 'sefid_run_retry');

/** A product changed: Sefid hears of it after the page. One that visitors can no longer see is taken out there. */
function sefid_push_product($product_id) {
    if (sefid_opt('sync_enabled') !== '1' || !sefid_is_configured()) return;
    if (wp_is_post_revision($product_id) || wp_is_post_autosave($product_id)) return;
    sefid_later('products', (int) $product_id);
}
add_action('woocommerce_update_product', 'sefid_push_product', 20, 1);
add_action('woocommerce_new_product', 'sefid_push_product', 20, 1);

/** Deleted or in the trash: the same, and by the time the page is served the product is gone. */
function sefid_delete_product($post_id) {
    $post = get_post($post_id);
    if (!$post) return;
    if ($post->post_type === 'product') sefid_push_product($post->ID);
    elseif ($post->post_type === 'product_variation' && $post->post_parent) sefid_push_product($post->post_parent);
}
add_action('before_delete_post', 'sefid_delete_product', 20, 1);
add_action('wp_trash_post', 'sefid_delete_product', 20, 1);

/* ── First catalogue sync (background, wp-cron) ───────────────────────── */

function sefid_start_initial_sync() {
    sefid_opt_set(array('sync_page' => 1));
    if (!wp_next_scheduled(SEFID_SYNC_HOOK)) {
        wp_schedule_single_event(time() + 5, SEFID_SYNC_HOOK);
    }
}

/** The first sync starts by itself once the keys are in and WooCommerce is there. */
function sefid_maybe_autosync() {
    if (sefid_opt('sync_enabled') !== '1' || !sefid_is_configured() || !function_exists('wc_get_product')) return;
    if (sefid_opt('initial_done') === '1') return;
    sefid_opt_set(array('initial_done' => '1'));
    sefid_start_initial_sync();
}
add_action('admin_init', 'sefid_maybe_autosync');
register_activation_hook(SEFID_FILE, 'sefid_maybe_autosync');

/** One page of the catalogue a run, on cron. A page that did not arrive is sent again: a delay is better than a gap. */
function sefid_run_sync_batch() {
    $page = (int) sefid_opt('sync_page');
    if ($page < 1) return;
    if (sefid_opt('sync_enabled') !== '1' || !sefid_is_configured() || !function_exists('wc_get_product')) {
        sefid_opt_set(array('sync_page' => 0, 'initial_done' => '0')); // it starts over when all three are back
        return;
    }

    $q = new WP_Query(array(
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'has_password'   => false,
        'posts_per_page' => 20,
        'paged'          => $page,
        'orderby'        => 'ID', // products made meanwhile join at the end, so no page shifts
        'order'          => 'ASC',
        'fields'         => 'ids',
        'no_found_rows'  => true,
    ));
    if (empty($q->posts)) {
        sefid_opt_set(array('sync_page' => 0));
        return;
    }

    $batch = array();
    foreach ($q->posts as $pid) {
        $p = wc_get_product($pid);
        $r = sefid_product_public($p) ? sefid_collect_raw_product($p) : null;
        if ($r) $batch[] = $r;
    }
    if ($batch) {
        $res = sefid_send('POST', '/api/ingest/products/raw', array('entity' => 'product', 'products' => $batch));
        if (sefid_send_refused($res)) {
            wp_schedule_single_event(time() + 5 * MINUTE_IN_SECONDS, SEFID_SYNC_HOOK);
            return;
        }
    }
    sefid_opt_set(array('sync_page' => $page + 1));
    wp_schedule_single_event(time() + 10, SEFID_SYNC_HOOK);
}
add_action(SEFID_SYNC_HOOK, 'sefid_run_sync_batch');

/* ── Order status: the owner's own switch, and the Sefid account's ───── */

/** An order's status changed: Sefid hears of it after the page, so a checkout never waits. */
function sefid_push_order_status($order_id) {
    if (sefid_is_configured() && sefid_opt('share_orders') === '1') sefid_later('orders', (int) $order_id);
}
add_action('woocommerce_order_status_changed', 'sefid_push_order_status', 20, 1);

/** The order as it stands now. True when there was nothing to tell, false when Sefid could not be asked. */
function sefid_tell_order($order_id) {
    if (sefid_opt('share_orders') !== '1' || !function_exists('wc_get_order')) return true;
    if (!is_array(sefid_check_connection())) return false;
    if (!sefid_feature_on('orderTracking')) return true;
    $order = wc_get_order($order_id);
    if (!is_a($order, 'WC_Order')) return true;
    $status = $order->get_status();
    $items = array();
    foreach ($order->get_items() as $item) {
        $items[] = array(
            'title'     => $item->get_name(),
            'qty'       => (int) $item->get_quantity(),
            'unitPrice' => (int) round((float) $order->get_item_total($item, false, false)),
        );
    }
    $phone = $order->get_billing_phone();
    $phone = $phone ? preg_replace('/[^0-9]/', '', preg_replace('/^(\+?98|0098)/', '0', $phone)) : '';
    return sefid_send('POST', '/api/ingest/order-status', array(
        'externalOrderId' => (string) $order_id,
        'phone'           => $phone,
        'status'          => $status,
        'trackingCode'    => $order->get_meta('_tracking_code') ?: null,
        'total'           => (int) round((float) $order->get_total()),
        'items'           => $items,
        // WooCommerce's own answer (wc_get_is_paid_statuses), so a store's custom "sent" status still reads paid in Sefid
        'paid'            => $order->is_paid() || in_array($status, array('processing', 'completed'), true),
    ));
}

/* ── Store-to-customer notices ────────────────────────────────────────── */

/**
 * Sends one notice to a customer, shown in the on-page chat.
 *
 * @param mixed  $who   user id, WP_User, or a phone/email directly.
 * @param string $title the text the customer sees.
 * @param string $link  optional follow-up link.
 */
function sefid_notify_customer($who, $title, $link = '') {
    if (sefid_opt('notify_enabled') !== '1' || !sefid_is_configured()) return false;
    $title = trim(wp_strip_all_tags((string) $title));
    if ($title === '') return false;

    $phone = '';
    $email = '';
    if (is_numeric($who) || $who instanceof WP_User) {
        $user = $who instanceof WP_User ? $who : get_user_by('id', (int) $who);
        if (!$user) return false;
        $phone = sefid_current_user_phone($user);
        $email = $user->user_email;
    } elseif (is_string($who) && strpos($who, '@') !== false) {
        $email = $who;
    } elseif (is_string($who)) {
        $phone = preg_replace('/[^0-9]/', '', preg_replace('/^(\+?98|0098)/', '0', $who));
    }
    if (!$phone && !$email) return false;

    $body = array('title' => mb_substr($title, 0, 200));
    if ($phone) $body['phone'] = $phone;
    if ($email) $body['email'] = $email;
    if ($link)  $body['link']  = esc_url_raw($link);
    sefid_later('send', array('/api/ingest/notify', $body));
    return true;
}

/** Public hook for themes and other plugins. */
add_action('sefid_notify', 'sefid_notify_customer', 10, 3);

/** A WooCommerce "note to customer" is the store deliberately talking to one person. */
function sefid_notify_on_customer_note($args) {
    if (sefid_opt('notify_notes') !== '1') return;
    $order = isset($args['order']) ? $args['order'] : null;
    $note  = isset($args['customer_note']) ? trim(wp_strip_all_tags($args['customer_note'])) : '';
    if (!$order || $note === '') return;
    sefid_notify_customer(
        $order->get_billing_phone() ?: $order->get_billing_email(),
        sprintf(
            /* translators: 1: order number, 2: the note text */
            __('About order %1$s: %2$s', 'sefid-dcp-for-woocommerce'),
            $order->get_order_number(),
            $note
        )
    );
}
add_action('woocommerce_new_customer_note', 'sefid_notify_on_customer_note', 20, 1);

/* ── Shipping rates, straight from WooCommerce ─────────────────────────
 * Sefid sends a signed request; we run the store's own shipping engine (zones,
 * methods, carrier plugins) for that cart and destination. Nothing is re-implemented:
 * these are WooCommerce's own rates. */

/** Normalise Persian text so a province name can be matched to its WooCommerce code. */
function sefid_norm_fa($s) {
    $s = (string) $s;
    $s = str_replace(array("\xd9\x8a", "\xd9\x83", "\xe2\x80\x8c"), array("\xdb\x8c", "\xda\xa9", " "), $s); // Arabic ya/kaf and ZWNJ
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/**
 * One signed call from Sefid: the public key where the route needs it, the time (at most 5 minutes old and 60 seconds
 * ahead), the signature over the path and the body, and only then the nonce, taken once. The nonce is kept 11 minutes,
 * longer than any request can stay valid, so a repeat is always refused; a caller without the secret writes nothing.
 */
function sefid_verify_signed($request, $path, $key_required = true) {
    $secret = sefid_opt('secret_key');
    $public = sefid_opt('public_key');
    if (!$secret || !sefid_is_configured()) return false;
    $key = (string) $request->get_header('x-sefid-key');
    if ($key_required && (!$public || !$key || !hash_equals($public, $key))) return false;
    if (!$key_required && $public && $key && !hash_equals($public, $key)) return false; // if present, it must match
    $ts    = (string) $request->get_header('x-sefid-timestamp');
    $nonce = (string) $request->get_header('x-sefid-nonce');
    $sig   = (string) $request->get_header('x-sefid-signature');
    if (!$ts || !$nonce || !$sig) return false;
    $skew = round(microtime(true) * 1000) - intval($ts);
    if ($skew > 5 * 60 * 1000 || $skew < -60 * 1000) return false;
    $body = $request->get_body();
    if (!hash_equals(sefid_sign_request('POST', $path, $ts, $nonce, $body === null ? '' : $body), $sig)) return false;
    // one row in the database takes it, so of two copies that arrive together one is refused
    return !sefid_oa_seen('rest', $nonce, 11 * MINUTE_IN_SECONDS);
}

/** Only Sefid, with the shop's secret: the permission of /shipping/quote. */
function sefid_rest_verify_sig($request) {
    return sefid_verify_signed($request, '/wp-json/sefid/v1/shipping/quote', true);
}

/**
 * Whether a WooCommerce shipping rate is collecting in person: the classic "Local pickup" method or the block
 * checkout's pickup locations. No street address is needed for such an order.
 */
function sefid_rate_is_pickup($method_id) {
    return in_array((string) $method_id, array('local_pickup', 'pickup_location'), true);
}

/** Quote shipping for the given cart and destination. */
function sefid_rest_shipping_quote($request) {
    if (!function_exists('WC') || !WC()->shipping()) {
        return new WP_REST_Response(array('ok' => false, 'reason' => 'woocommerce_inactive'), 200);
    }
    $p     = json_decode($request->get_body(), true);
    $items = (isset($p['items']) && is_array($p['items'])) ? $p['items'] : array();
    $dest  = (isset($p['destination']) && is_array($p['destination'])) ? $p['destination'] : array();

    // the province's name to WooCommerce's state code, in the store's own country
    $country = WC()->countries ? WC()->countries->get_base_country() : 'IR';
    $state = '';
    $prov  = isset($dest['province']) ? $dest['province'] : '';
    if ($prov && WC()->countries) {
        $states = WC()->countries->get_states($country);
        if (is_array($states)) {
            $target = sefid_norm_fa($prov);
            foreach ($states as $code => $label) {
                if (sefid_norm_fa($label) === $target) { $state = $code; break; }
            }
        }
    }

    // Build a WooCommerce package from the cart lines.
    $contents = array();
    $cost     = 0;
    foreach ($items as $it) {
        $pid = isset($it['externalId']) ? intval($it['externalId']) : 0;
        $qty = isset($it['qty']) ? max(1, intval($it['qty'])) : 1;
        if (!$pid) continue;
        $product = wc_get_product($pid);
        if (!sefid_product_public($product) || !$product->needs_shipping()) continue;
        $line = floatval($product->get_price()) * $qty;
        $cost += $line;
        $contents[$pid . '_' . $qty] = array(
            'data'          => $product,
            'quantity'      => $qty,
            'line_total'    => $line,
            'line_subtotal' => $line,
        );
    }

    $package = array(
        'contents'        => $contents,
        'contents_cost'   => $cost,
        'applied_coupons' => array(),
        'user'            => array('ID' => 0),
        'destination'     => array(
            'country'   => $country,
            'state'     => $state,
            'postcode'  => isset($dest['postcode']) ? (string) $dest['postcode'] : '',
            'city'      => isset($dest['city']) ? (string) $dest['city'] : '',
            'address'   => '',
            'address_2' => '',
        ),
        'cart_subtotal'   => $cost,
    );

    $options = array();
    try {
        foreach (sefid_dcp_rates($package) as $rate) {
            $c = floatval($rate->get_cost());
            $options[] = array(
                'method' => wp_strip_all_tags($rate->get_label()),
                'cost'   => (int) round($c),
                'free'   => $c <= 0,
                'pickup' => sefid_rate_is_pickup($rate->get_method_id()),
            );
        }
    } catch (\Throwable $e) {
        return new WP_REST_Response(array('ok' => false, 'reason' => 'calc_error'), 200);
    }

    return new WP_REST_Response(array(
        'ok'       => true,
        'currency' => get_woocommerce_currency(),
        'options'  => $options,
    ), 200);
}

add_action('rest_api_init', function () {
    register_rest_route('sefid/v1', '/shipping/quote', array(
        'methods'             => 'POST',
        'callback'            => 'sefid_rest_shipping_quote',
        'permission_callback' => 'sefid_rest_verify_sig',
    ));
});

/* ── Creating a real WooCommerce order from the chat ───────────────────
 * The assistant sends a cart; this builds an ordinary WooCommerce order (lines,
 * address, a real shipping rate, coupons via WooCommerce itself) and returns the
 * store's own payment URL. Coupon errors come back in WooCommerce's own words. */

/** Only Sefid, with the shop's secret: the permission of /orders/create. */
function sefid_rest_verify_sig_orders($request) {
    return sefid_verify_signed($request, '/wp-json/sefid/v1/orders/create', false);
}

/** Create the order and return its official payment link. */
function sefid_rest_orders_create($request) {
    if (!function_exists('WC') || !function_exists('wc_create_order')) {
        return new WP_REST_Response(array('ok' => false, 'reason' => 'woocommerce_inactive'), 200);
    }
    $p     = json_decode($request->get_body(), true);
    $items = (isset($p['items']) && is_array($p['items'])) ? $p['items'] : array();
    $dest  = (isset($p['destination']) && is_array($p['destination'])) ? $p['destination'] : array();
    $cust  = (isset($p['customer']) && is_array($p['customer'])) ? $p['customer'] : array();
    if (!count($items)) return new WP_REST_Response(array('ok' => false, 'reason' => 'product_not_found'), 200);

    // externalId is the WooCommerce product ID we sent during sync.
    $rows = array();
    foreach ($items as $it) {
        $pid = isset($it['externalId']) ? intval($it['externalId']) : 0;
        $qty = isset($it['qty']) ? max(1, intval($it['qty'])) : 1;
        $product = $pid ? wc_get_product($pid) : false;
        if (!sefid_product_public($product)) {
            return new WP_REST_Response(array('ok' => false, 'reason' => 'product_not_found'), 200);
        }
        $rows[] = array('product' => $product, 'qty' => $qty);
    }

    $order = null;
    try {
        $order = wc_create_order(array('created_via' => 'sefid-chatbot'));
        if (is_wp_error($order)) return new WP_REST_Response(array('ok' => false, 'reason' => 'create_failed'), 200);

        $needs_shipping = false;
        foreach ($rows as $row) {
            $order->add_product($row['product'], $row['qty']);
            if ($row['product']->needs_shipping()) $needs_shipping = true;
        }

        // Recipient address; province name resolved against the store's base country.
        $country = (WC()->countries) ? WC()->countries->get_base_country() : 'IR';
        $state   = '';
        $prov    = isset($dest['province']) ? $dest['province'] : '';
        if ($prov && WC()->countries) {
            $states = WC()->countries->get_states($country);
            if (is_array($states)) {
                $target = sefid_norm_fa($prov);
                foreach ($states as $code => $label) {
                    if (sefid_norm_fa($label) === $target) { $state = $code; break; }
                }
            }
        }
        $name = (isset($dest['receiver']) && $dest['receiver']) ? $dest['receiver'] : (isset($cust['name']) ? $cust['name'] : '');
        $addr = array(
            'first_name' => sanitize_text_field($name),
            'phone'      => isset($cust['phone']) ? sanitize_text_field($cust['phone']) : '',
            'email'      => isset($cust['email']) ? sanitize_email($cust['email']) : '',
            'address_1'  => isset($dest['address']) ? sanitize_text_field($dest['address']) : '',
            'city'       => isset($dest['city']) ? sanitize_text_field($dest['city']) : '',
            'state'      => $state,
            'postcode'   => isset($dest['postcode']) ? sanitize_text_field($dest['postcode']) : '',
            'country'    => $country,
        );
        $order->set_address($addr, 'billing');
        $order->set_address($addr, 'shipping');

        // Coupons go through WooCommerce; a rejected code deletes the half-built order.
        $coupon = isset($p['coupon']) ? trim((string) $p['coupon']) : '';
        if ($coupon !== '') {
            $applied = $order->apply_coupon(function_exists('wc_format_coupon_code') ? wc_format_coupon_code($coupon) : $coupon);
            if (is_wp_error($applied)) {
                $msg = wp_strip_all_tags($applied->get_error_message());
                $order->delete(true);
                return new WP_REST_Response(array('ok' => false, 'reason' => 'coupon_invalid', 'message' => $msg), 200);
            }
        }

        // Real rates for this cart; the customer's choice, or the cheapest.
        if ($needs_shipping && WC()->shipping()) {
            $contents = array();
            $cost     = 0;
            foreach ($rows as $row) {
                if (!$row['product']->needs_shipping()) continue;
                $line = floatval($row['product']->get_price()) * $row['qty'];
                $cost += $line;
                $contents[$row['product']->get_id() . '_' . $row['qty']] = array(
                    'data'          => $row['product'],
                    'quantity'      => $row['qty'],
                    'line_total'    => $line,
                    'line_subtotal' => $line,
                );
            }
            $package = array(
                'contents'        => $contents,
                'contents_cost'   => $cost,
                'applied_coupons' => array(),
                'user'            => array('ID' => 0),
                'destination'     => array(
                    'country'   => $country,
                    'state'     => $state,
                    'postcode'  => $addr['postcode'],
                    'city'      => $addr['city'],
                    'address'   => $addr['address_1'],
                    'address_2' => '',
                ),
                'cart_subtotal'   => $cost,
            );
            $chosen = null;
            $want   = sefid_norm_fa(isset($p['shippingMethod']) ? (string) $p['shippingMethod'] : '');
            try {
                $rates = sefid_dcp_rates($package);
                if ($want) {
                    foreach ($rates as $rate) {
                        if (sefid_norm_fa($rate->get_label()) === $want) { $chosen = $rate; break; }
                    }
                }
                if (!$chosen) {
                    foreach ($rates as $rate) {
                        if (!$chosen || floatval($rate->get_cost()) < floatval($chosen->get_cost())) $chosen = $rate;
                    }
                }
            } catch (\Throwable $e) {
                $chosen = null; // carry on without a shipping line; the seller can add one
            }
            if ($chosen && class_exists('WC_Order_Item_Shipping')) {
                $ship = new WC_Order_Item_Shipping();
                $ship->set_method_title(wp_strip_all_tags($chosen->get_label()));
                $ship->set_method_id($chosen->get_method_id());
                $ship->set_total(floatval($chosen->get_cost()));
                $order->add_item($ship);
            }
        }

        $note = isset($p['note']) ? sanitize_text_field((string) $p['note']) : '';
        if ($note) $order->set_customer_note($note);

        $order->calculate_totals();

        return new WP_REST_Response(array(
            'ok'       => true,
            'orderId'  => (string) $order->get_id(),
            'total'    => (int) round(floatval($order->get_total())),
            'discount' => (int) round(floatval($order->get_discount_total())),
            'currency' => get_woocommerce_currency(),
            'payUrl'   => $order->get_checkout_payment_url(),
        ), 200);
    } catch (\Throwable $e) {
        if ($order && !is_wp_error($order)) { try { $order->delete(true); } catch (\Throwable $e2) { /* ignore */ } }
        return new WP_REST_Response(array('ok' => false, 'reason' => 'create_failed'), 200);
    }
}

add_action('rest_api_init', function () {
    register_rest_route('sefid/v1', '/orders/create', array(
        'methods'             => 'POST',
        'callback'            => 'sefid_rest_orders_create',
        'permission_callback' => 'sefid_rest_verify_sig_orders',
    ));
});


/* ── Who is signed in, and their orders ───────────────────────────────── */

/**
 * The visitor's own fresh proof: a 10-minute token when they are signed in, else loggedIn false. WordPress signs a
 * visitor in to its REST API only with its own cookie and nonce, so another site gets loggedIn false. Never cached.
 */
function sefid_rest_identity($request) {
    nocache_headers();
    if (!is_user_logged_in()) return new WP_REST_Response(array('loggedIn' => false), 200);
    $token = sefid_identity_for(wp_get_current_user());
    return new WP_REST_Response($token ? array('loggedIn' => true, 'token' => $token) : array('loggedIn' => false), 200);
}

/** Only Sefid, with the shop's secret: the permission of /orders/mine. */
function sefid_rest_verify_sig_mine($request) {
    return sefid_verify_signed($request, '/wp-json/sefid/v1/orders/mine', false);
}

/** Tracking fields shipping and tracking plugins add to an order: read only, never the owner's notes. */
function sefid_tracking_meta($order) {
    $out = array();
    foreach ($order->get_meta_data() as $m) {
        $d = $m->get_data();
        $key = (string) $d['key'];
        if (!preg_match('/track|tracking|barcode|consignment|post_code|shipment|پیگیری|رهگیری/i', $key)) continue;
        $v = $d['value'];
        if (is_array($v) || is_object($v)) $v = wp_json_encode($v);
        $v = trim(wp_strip_all_tags((string) $v));
        if ($v === '' || strlen($v) > 400) continue;
        $out[ltrim($key, '_')] = $v;
        if (count($out) >= 6) break;
    }
    return $out;
}

/**
 * A signed-in customer's own orders, newest first, read only (Sefid calls this for the chat, signed with the site
 * secret): number, dates, status, total, items, shipping, tracking. Never another customer's, never a write.
 */
function sefid_rest_orders_mine($request) {
    if (!function_exists('wc_get_orders')) return new WP_REST_Response(array('ok' => false, 'reason' => 'woocommerce_inactive'), 200);
    $p = json_decode((string) $request->get_body(), true);
    $uid = isset($p['userId']) ? absint($p['userId']) : 0;
    if (!$uid) return new WP_REST_Response(array('ok' => false, 'reason' => 'no_user'), 200);
    $args = array('customer_id' => $uid, 'limit' => min(20, max(1, isset($p['limit']) ? absint($p['limit']) : 10)), 'orderby' => 'date', 'order' => 'DESC');
    if (!empty($p['before'])) $args['date_created'] = '<' . strtotime((string) $p['before']);
    $out = array();
    foreach (wc_get_orders($args) as $o) {
        if (!is_a($o, 'WC_Order') || (int) $o->get_customer_id() !== $uid) continue;
        $items = array();
        foreach ($o->get_items() as $it) $items[] = array('name' => $it->get_name(), 'qty' => $it->get_quantity(), 'total' => (float) $it->get_total());
        $created = $o->get_date_created();
        $done = $o->get_date_completed();
        $out[] = array(
            'number'   => (string) $o->get_order_number(),
            'date'     => $created ? $created->date('c') : null,
            'status'   => wc_get_order_status_name($o->get_status()),
            'total'    => (float) $o->get_total(),
            'currency' => $o->get_currency(),
            'items'    => $items,
            'shipping' => $o->get_shipping_method(),
            'paid'     => $o->is_paid(),
            'completed'=> $done ? $done->date('c') : null,
            'tracking' => sefid_tracking_meta($o),
            'note'     => (string) $o->get_customer_note(),
        );
        // the status as an open word, typed totals, the order's page, its parcel and its refunds
        if (function_exists('sefid_dcp_order_extras')) $out[count($out) - 1] += sefid_dcp_order_extras($o);
    }
    return new WP_REST_Response(array('ok' => true, 'orders' => $out), 200);
}

add_action('rest_api_init', function () {
    // open to everyone on purpose: it says only whether this very visitor is signed in, and to nobody else
    register_rest_route('sefid/v1', '/identity', array(
        'methods'             => 'GET',
        'callback'            => 'sefid_rest_identity',
        'permission_callback' => '__return_true',
    ));
    register_rest_route('sefid/v1', '/orders/mine', array(
        'methods'             => 'POST',
        'callback'            => 'sefid_rest_orders_mine',
        'permission_callback' => 'sefid_rest_verify_sig_mine',
    ));
});


/* ── Connection check ─────────────────────────────────────────────────── */

/**
 * Whether Sefid answers and knows this shop, with the shop's name and features; kept a minute or two. Not reached and
 * not known are told apart, for they lead the owner to different places. $asked is the settings screen, where the owner
 * waits for the answer: it asks even in the five minutes the plugin leaves Sefid alone.
 */
function sefid_check_connection($asked = false) {
    if (!sefid_is_configured()) return false;
    $cached = get_transient(SEFID_CONN_T);
    if ($cached !== false) {
        return ($cached === 'down') ? false : $cached;
    }
    $res = sefid_send('POST', '/api/ingest/verify', array('from' => 'wp-kit'), $asked);
    if ($res === false) return false;
    if (is_wp_error($res)) {
        $codes = array('sefid_refused' => 'http:403', 'sefid_busy' => 'http:503');
        $why = $res->get_error_code();
        set_transient(SEFID_CONN_ERR_T, isset($codes[$why]) ? $codes[$why] : 'network:' . $res->get_error_message(), 60);
        set_transient(SEFID_CONN_T, 'down', 60);
        return false;
    }
    $code = (int) wp_remote_retrieve_response_code($res);
    if ($code < 200 || $code >= 300) {
        set_transient(SEFID_CONN_ERR_T, 'http:' . $code, 60);
        set_transient(SEFID_CONN_T, 'down', 60);
        return false;
    }
    delete_transient(SEFID_CONN_ERR_T);
    $data = json_decode(wp_remote_retrieve_body($res), true);
    $ok = (is_array($data) && !empty($data['ok'])) ? $data : false;
    set_transient(SEFID_CONN_T, $ok ? $ok : 'down', $ok ? 120 : 60);
    return $ok;
}

/** Sefid's mark, as the admin menu icon. */
function sefid_menu_icon() {
    $svg = '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">'
        . '<path fill="#a7aaad" d="m2.394 13.742 4.743 3.62 7.616-8.704-1.506-1.316-6.384 7.296-3.257-2.486z"/>'
        . '<path fill="#a7aaad" opacity="0.4" d="M21.753 8.658l-1.506-1.316-6.369 7.279-.753-.602-1.25 1.562 2.247 1.798z"/>'
        . '</svg>';
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/* ── Settings screen ──────────────────────────────────────────────────── */

function sefid_admin_menu() {
    add_menu_page('Sefid', __('Sefid', 'sefid-dcp-for-woocommerce'), 'manage_options', 'sefid-kit', 'sefid_settings_page', sefid_menu_icon(), 58);
}
add_action('admin_menu', 'sefid_admin_menu');

/** The settings screen's look, on that screen only. */
function sefid_admin_assets($hook) {
    if ($hook !== 'toplevel_page_sefid-kit') return;
    wp_enqueue_style('sefid-dcp-admin', plugins_url('assets/admin.css', SEFID_FILE), array(), SEFID_VERSION);
}
add_action('admin_enqueue_scripts', 'sefid_admin_assets');

function sefid_register_settings() {
    // Non-autoloaded: the row holds the secret and must not sit in alloptions.
    register_setting('sefid_kit_group', SEFID_OPT, array(
        'sanitize_callback' => 'sefid_sanitize_options',
        'autoload'          => false,
    ));
    if (function_exists('wp_set_option_autoload')) {
        wp_set_option_autoload(SEFID_OPT, false);
    }
}
add_action('admin_init', 'sefid_register_settings');

/** A key as Sefid makes them: letters, digits, dot, dash and underscore, whatever else was pasted around it left out. */
function sefid_clean_key($v) {
    return is_string($v) ? substr(preg_replace('/[^A-Za-z0-9_.-]/', '', sanitize_text_field($v)), 0, 200) : '';
}

/**
 * Cleans the settings form. Only the form's own fields are read; the state of the sync, in the same option, stays.
 */
function sefid_sanitize_options($input) {
    if (!empty($GLOBALS['sefid_own_write'])) return $input; // the plugin's own write (sefid_opts_write), not the form
    $out = sefid_opts();
    if (!is_array($input)) return $out;
    $before = isset($out['product_source']) ? $out['product_source'] : 'sync';
    $old_keys = $out['public_key'] . '|' . $out['secret_key'];
    $public = isset($input['public_key']) ? sefid_clean_key($input['public_key']) : '';
    $secret = isset($input['secret_key']) ? sefid_clean_key($input['secret_key']) : '';
    // the form never shows the stored secret, so a field left empty keeps it; no public key means no keys at all
    $out['public_key'] = $public;
    if ($public === '') $out['secret_key'] = '';
    elseif ($secret !== '') $out['secret_key'] = $secret;
    if (empty($out['api_base'])) $out['api_base'] = SEFID_DEFAULT_API_BASE;
    // new keys: find the service that knows this shop, so the owner never picks one
    if ($out['public_key'] && $out['secret_key'] && $old_keys !== $out['public_key'] . '|' . $out['secret_key']) {
        $found = sefid_find_region($out['api_base']);
        if ($found) $out['api_base'] = $found;
    }
    foreach (array('widget_enabled', 'notify_enabled', 'notify_notes', 'share_orders', 'phone_signin') as $flag) {
        $out[$flag] = (isset($input[$flag]) && $input[$flag] === '1') ? '1' : '0';
    }
    // where products come from: kept in Sefid (sync) or asked live
    $out['product_source'] = (isset($input['product_source']) && $input['product_source'] === 'live') ? 'live' : 'sync';
    $out['sync_enabled'] = $out['product_source'] === 'sync' ? '1' : '0';
    if ($out['product_source'] !== $before) {
        sefid_later('send', array('/api/ingest/product-source', array('source' => strtoupper($out['product_source']))));
        if ($out['product_source'] === 'sync') $out['initial_done'] = '0';
    }
    // what was found out with the old settings no longer counts
    delete_transient(SEFID_CONN_T);
    delete_transient(SEFID_CONN_ERR_T);
    delete_transient(SEFID_OFFLINE_T);
    return $out;
}

/** Why there is no connection, in words for the owner. */
function sefid_connection_problem() {
    $err = get_transient(SEFID_CONN_ERR_T);
    if (is_string($err) && strpos($err, 'network:') === 0) {
        return __('Your server could not reach Sefid. This is not about your keys; it usually means your host blocks outgoing connections. Ask your host to allow outbound HTTPS to sefid.dev and eu.sefid.dev.', 'sefid-dcp-for-woocommerce');
    }
    if (is_string($err) && (strpos($err, 'http:401') === 0 || strpos($err, 'http:403') === 0)) {
        return __('Sefid does not know this site yet. In your Sefid panel, check that the address of the site is the address of this one, and copy both keys again from there.', 'sefid-dcp-for-woocommerce');
    }
    if (is_string($err) && strpos($err, 'http:') === 0) {
        return __('Sefid replied unexpectedly. Try again shortly; if it keeps happening, contact the Sefid team.', 'sefid-dcp-for-woocommerce');
    }
    return __('Could not reach Sefid. Try again shortly.', 'sefid-dcp-for-woocommerce');
}

/** The features the Sefid team turned on for this shop, from the last connection check (cached two minutes). */
function sefid_feature_on($key) {
    $conn = sefid_check_connection();
    return is_array($conn) && isset($conn['features']) && is_array($conn['features']) && !empty($conn['features'][$key]);
}

/** Where products come from: two choices, the recommended one first, the live one with its cost said plainly. */
function sefid_source_rows($o) {
    $cur = isset($o['product_source']) && $o['product_source'] === 'live' ? 'live' : 'sync';
    $name = SEFID_OPT . '[product_source]';
    ?>
    <fieldset class="sefid-row sefid-source">
        <legend><strong><?php echo esc_html__('Where the assistant reads your products from', 'sefid-dcp-for-woocommerce'); ?></strong></legend>
        <label class="sefid-choice">
            <input type="radio" name="<?php echo esc_attr($name); ?>" value="sync" <?php checked($cur, 'sync'); ?> />
            <span class="sefid-row-text">
                <strong><?php echo esc_html__('Synced with Sefid (recommended)', 'sefid-dcp-for-woocommerce'); ?></strong>
                <em><?php echo esc_html__('What your product pages show (name, description, price, stock, photo, categories, attributes and public custom fields) is kept in Sefid, and every change you make here reaches Sefid by itself. Chat answers are fast.', 'sefid-dcp-for-woocommerce'); ?></em>
            </span>
        </label>
        <label class="sefid-choice">
            <input type="radio" name="<?php echo esc_attr($name); ?>" value="live" <?php checked($cur, 'live'); ?> />
            <span class="sefid-row-text">
                <strong><?php echo esc_html__('Asked live from this site', 'sefid-dcp-for-woocommerce'); ?></strong>
                <em><?php echo esc_html__('No product is kept in Sefid; each time a customer looks for one, Sefid asks this site. Chat answers then depend on how fast your site responds, and may take 5 to 10 seconds longer.', 'sefid-dcp-for-woocommerce'); ?></em>
            </span>
        </label>
    </fieldset>
    <?php
}

/** A row in the settings list: one switch, one plain sentence about what it does. */
function sefid_toggle_row($key, $label, $help, $value) {
    ?>
    <div class="sefid-row">
        <label class="sefid-switch">
            <input type="checkbox" name="<?php echo esc_attr(SEFID_OPT); ?>[<?php echo esc_attr($key); ?>]" value="1" <?php checked($value, '1'); ?> />
            <span class="sefid-switch-track" aria-hidden="true"><span class="sefid-switch-dot"></span></span>
            <span class="sefid-row-text">
                <strong><?php echo esc_html($label); ?></strong>
                <em><?php echo esc_html($help); ?></em>
            </span>
        </label>
    </div>
    <?php
}

function sefid_settings_page() {
    if (!current_user_can('manage_options')) return;
    $o    = sefid_opts();
    $conn = sefid_check_connection(true);
    $retry_count = is_array($o['retry']) ? count($o['retry']) : 0;
    $syncing = ((int) $o['sync_page']) > 0;
    ?>
    <div class="wrap sefid-wrap">
        <h1 class="sefid-title"><?php echo esc_html__('Sefid', 'sefid-dcp-for-woocommerce'); ?></h1>
        <p class="sefid-sub"><?php echo esc_html__('Your AI assistant on this site: it answers visitors, finds your products, and follows up on orders.', 'sefid-dcp-for-woocommerce'); ?></p>
        <?php settings_errors(); // «Settings saved.», which WordPress shows by itself only on its own settings screens ?>

        <?php if ($conn) : ?>
            <div class="sefid-card sefid-ok">
                <div class="sefid-status">
                    <span class="sefid-dot sefid-dot-ok" aria-hidden="true"></span>
                    <strong><?php echo esc_html__('Connected', 'sefid-dcp-for-woocommerce'); ?></strong>
                    <?php /* the region found from the keys (Iran or Europe), so the owner sees where the chat is answered */ ?>
                    <span class="sefid-muted"><?php echo esc_html(sefid_region_name(sefid_opt('api_base'))); ?></span>
                    <?php if (!empty($conn['site']['name'])) : ?>
                        <span class="sefid-muted"><?php echo esc_html($conn['site']['name']); ?></span>
                    <?php endif; ?>
                </div>
                <p class="sefid-muted">
                    <?php
                    $pc = isset($conn['site']['productCount']) ? (int) $conn['site']['productCount'] : 0;
                    if ($syncing) {
                        echo esc_html__('The first catalogue sync is running in the background. You can leave this page.', 'sefid-dcp-for-woocommerce');
                    } elseif ($pc > 0) {
                        /* translators: %s: number of products */
                        echo esc_html(sprintf(__('%s products are ready for the assistant to search.', 'sefid-dcp-for-woocommerce'), number_format_i18n($pc)));
                    } else {
                        echo esc_html__('Everything is set up. Your products will appear here once they sync.', 'sefid-dcp-for-woocommerce');
                    }
                    if ($retry_count > 0) {
                        echo ' <span class="sefid-warn">' . esc_html(sprintf(
                            /* translators: %s: number of products waiting */
                            _n('%s product is waiting to be re-sent and will retry on its own.', '%s products are waiting to be re-sent and will retry on their own.', $retry_count, 'sefid-dcp-for-woocommerce'),
                            number_format_i18n($retry_count)
                        )) . '</span>';
                    }
                    ?>
                </p>
            </div>
        <?php elseif (sefid_is_configured()) : ?>
            <div class="sefid-card sefid-bad">
                <div class="sefid-status">
                    <span class="sefid-dot sefid-dot-bad" aria-hidden="true"></span>
                    <strong><?php echo esc_html__('Not connected', 'sefid-dcp-for-woocommerce'); ?></strong>
                </div>
                <p class="sefid-muted"><?php echo esc_html(sefid_connection_problem()); ?></p>
            </div>
        <?php else : ?>
            <div class="sefid-card sefid-todo">
                <div class="sefid-status">
                    <span class="sefid-dot sefid-dot-todo" aria-hidden="true"></span>
                    <strong><?php echo esc_html__('One step left', 'sefid-dcp-for-woocommerce'); ?></strong>
                </div>
                <p class="sefid-muted"><?php echo esc_html__('Paste the two keys from your Sefid panel below and press Save. That is all.', 'sefid-dcp-for-woocommerce'); ?></p>
                <p class="sefid-muted">
                    <?php echo esc_html__('No account yet?', 'sefid-dcp-for-woocommerce'); ?>
                    <a href="<?php echo esc_url(strpos(get_user_locale(), 'fa') === 0 ? 'https://sefid.dev/add/' : 'https://eu.sefid.dev/add/'); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Make one at Sefid', 'sefid-dcp-for-woocommerce'); ?></a>
                </p>
            </div>
        <?php endif; ?>

        <form method="post" action="options.php" class="sefid-form">
            <?php settings_fields('sefid_kit_group'); ?>

            <div class="sefid-card">
                <h2><?php echo esc_html__('Connection', 'sefid-dcp-for-woocommerce'); ?></h2>
                <p class="sefid-help"><?php echo esc_html__('Both keys are in your Sefid panel, under Install.', 'sefid-dcp-for-woocommerce'); ?></p>

                <label class="sefid-field">
                    <span><?php echo esc_html__('Public key', 'sefid-dcp-for-woocommerce'); ?></span>
                    <input type="text" dir="ltr" name="<?php echo esc_attr(SEFID_OPT); ?>[public_key]"
                           value="<?php echo esc_attr($o['public_key']); ?>" autocomplete="off" spellcheck="false" />
                </label>

                <label class="sefid-field">
                    <span><?php echo esc_html__('Secret key', 'sefid-dcp-for-woocommerce'); ?></span>
                    <input type="password" dir="ltr" name="<?php echo esc_attr(SEFID_OPT); ?>[secret_key]"
                           value="" autocomplete="new-password" spellcheck="false" />
                    <em><?php echo $o['secret_key'] !== '' ? esc_html__('Saved. Leave it empty to keep it; it stays on your server and is never shown again.', 'sefid-dcp-for-woocommerce') : esc_html__('This one stays on your server and is never shown again.', 'sefid-dcp-for-woocommerce'); ?></em>
                </label>
            </div>

            <div class="sefid-card">
                <h2><?php echo esc_html__('What the assistant does here', 'sefid-dcp-for-woocommerce'); ?></h2>

                <?php
                sefid_toggle_row('widget_enabled', __('Show the chat on my site', 'sefid-dcp-for-woocommerce'),
                    __('A small chat button in the corner of every page.', 'sefid-dcp-for-woocommerce'), $o['widget_enabled']);

                sefid_source_rows($o);

                sefid_toggle_row('notify_enabled', __('Let my store message customers in the chat', 'sefid-dcp-for-woocommerce'),
                    __('For a customer who is signed in and on the site: news of their order, and the messages your store sends. Sefid gets the message and the customer\'s phone number and e-mail address.', 'sefid-dcp-for-woocommerce'), $o['notify_enabled']);

                sefid_toggle_row('notify_notes', __('Send order notes to the customer as well', 'sefid-dcp-for-woocommerce'),
                    __('Your "note to customer" on an order also appears in their chat, so its text goes to Sefid.', 'sefid-dcp-for-woocommerce'), $o['notify_notes']);

                sefid_toggle_row('share_orders', __('Keep the status of orders in Sefid', 'sefid-dcp-for-woocommerce'),
                    __('Each time an order changes its status, Sefid gets its number, status, total, tracking code, items and the billing phone number, so the chat can say where it is.', 'sefid-dcp-for-woocommerce')
                    . ($conn && !sefid_feature_on('orderTracking') ? ' ' . __('Your Sefid account does not have this yet, so nothing is sent: ask the Sefid team for it.', 'sefid-dcp-for-woocommerce') : ''), $o['share_orders']);

                sefid_toggle_row('phone_signin', __('Know a customer by the mobile number they confirm in the chat', 'sefid-dcp-for-woocommerce'),
                    __('Sefid sends that number a code. The one account of your store with it as its billing phone is then theirs in the chat: its orders, cart and addresses. Off, a customer signs in to your store first.', 'sefid-dcp-for-woocommerce'), $o['phone_signin']);
                ?>
            </div>

            <?php submit_button(__('Save', 'sefid-dcp-for-woocommerce'), 'primary sefid-save'); ?>
        </form>

        <details class="sefid-card sefid-details">
            <summary><?php echo esc_html__('For developers', 'sefid-dcp-for-woocommerce'); ?></summary>
            <p class="sefid-help"><?php echo esc_html__('Send a notice to a customer from your own theme or plugin:', 'sefid-dcp-for-woocommerce'); ?></p>
            <code class="sefid-code" dir="ltr">do_action('sefid_notify', $user_id, 'Your message', 'https://example.com/link');</code>
            <p class="sefid-help"><?php echo esc_html__('In place of the user id you may pass a phone number or an email address. The notice is only visible to that customer while they are signed in.', 'sefid-dcp-for-woocommerce'); ?></p>
        </details>
    </div>

    <?php
}

/** Switched off: no work waits any more. The settings stay until the plugin is deleted (uninstall.php). */
register_deactivation_hook(SEFID_FILE, function () {
    foreach (array(SEFID_SYNC_HOOK, SEFID_RETRY_HOOK, SEFID_LATER_HOOK, 'sefid_stock_back', 'sefid_guest_tell') as $hook) wp_unschedule_hook($hook);
    delete_transient(SEFID_CONN_T);
    delete_transient(SEFID_CONN_ERR_T);
    delete_transient(SEFID_OFFLINE_T);
    // switched on again, the catalogue goes once more from its start: a send may have stopped halfway, and what changed meanwhile was not seen
    if (sefid_is_configured()) sefid_opt_set(array('initial_done' => '0', 'sync_page' => 0));
});
