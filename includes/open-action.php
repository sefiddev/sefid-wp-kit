<?php
/**
 * Open Action (actions over MCP; github.com/sefiddev/open-action-protocol): how Sefid talks to this shop from 3.5.0.
 * Every live-store op (products, the customer's cart, addresses, orders, checkout) is an Open Action tool on the same
 * callbacks as before (includes/store.php), at one address: /wp-json/sefid/v1/open-action, with its signed discovery
 * document at /wp-json/sefid/v1/open-action/discovery and /.well-known/open-action.json.
 *
 * Security is post-quantum first: Ed25519 + ML-DSA-65 signatures and X25519 + ML-KEM-768 sessions sealed with
 * AES-256-GCM, on PHP 8.1 or later (paragonie/pqcrypto_compat, in includes/open-action/pq). On PHP 7.4 to 8.0 the shop
 * publishes classic keys only (Ed25519, X25519), which the protocol accepts. Sefid's own key is read from its signed
 * document and pinned on first contact; a customer is known only from the identity Sefid signs for this host.
 * The shop's keys are made once and kept in wp_options (never autoloaded, never shown).
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/open-action/Canon.php';
require_once __DIR__ . '/open-action/Crypto.php';
require_once __DIR__ . '/open-action/Server.php';

// the post-quantum library, only where it can run, and only if no other plugin loaded it first
if (PHP_VERSION_ID >= 80100 && PHP_INT_SIZE === 8) {
    spl_autoload_register(function ($class) {
        $prefix = 'ParagonIE\\PQCrypto\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
        $file = __DIR__ . '/open-action/pq/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) require $file;
    });
}

use SefidDev\OpenAction\Crypto as SefidOaCrypto;
use SefidDev\OpenAction\Identity as SefidOaIdentity;
use SefidDev\OpenAction\KemKey as SefidOaKemKey;
use SefidDev\OpenAction\Protocol as SefidOaProtocol;
use SefidDev\OpenAction\PublicIdentity as SefidOaPublicIdentity;
use SefidDev\OpenAction\Server as SefidOaServer;

/** Sefid's discovery document; a site may add another agent it trusts with the sefid_oa_agents filter. */
function sefid_oa_agents() {
    return (array) apply_filters('sefid_oa_agents', array(sefid_oa_sefid_doc()));
}

/** This shop's keys, made once (hybrid when this PHP can). */
function sefid_oa_keys() {
    $k = get_option('sefid_oa_keys');
    if (is_array($k) && !empty($k['id']) && !empty($k['kem'])) {
        // a shop that moved to a PHP that can do post-quantum gets hybrid keys once (the old classic ones end)
        if (SefidOaCrypto::pqAvailable() && strlen(hex2bin($k['id'])) === 32) $k = null;
        else return $k;
    }
    $k = array(
        'id' => bin2hex(SefidOaIdentity::generate(true)->seed()),
        'kem' => bin2hex(SefidOaKemKey::generate(true)->seed()),
        'kid' => 'wp-' . gmdate('Y-m'),
    );
    update_option('sefid_oa_keys', $k, false);
    return $k;
}

/** An agent this shop trusts: its key pinned on first contact, its document re-read at most hourly. */
function sefid_oa_agent($url) {
    if (!in_array($url, sefid_oa_agents(), true)) return null;
    $cache = get_transient('sefid_oa_agent_' . md5($url));
    if (is_array($cache)) return sefid_oa_agent_info($cache);
    $r = wp_remote_get($url, array('timeout' => 8));
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) return null;
    $text = wp_remote_retrieve_body($r);
    $pins = (array) get_option('sefid_oa_pins', array());
    try {
        $pinned = isset($pins[$url]) ? SefidOaPublicIdentity::parse($pins[$url]['alg'], $pins[$url]['pub']) : null;
        $doc = SefidOaProtocol::verifyDocument($text, $pinned);
    } catch (Throwable $e) {
        return null; // a changed key not signed by the pinned one is not taken
    }
    $k = $doc['keys']['sign'][0];
    if (!isset($pins[$url])) {
        $pins[$url] = array('alg' => $k['alg'], 'pub' => $k['pub']);
        update_option('sefid_oa_pins', $pins, false);
    }
    $info = array('alg' => $k['alg'], 'pub' => $k['pub'], 'pq' => $doc['pq'], 'hybrid' => SefidOaProtocol::hybridKeys($doc));
    set_transient('sefid_oa_agent_' . md5($url), $info, HOUR_IN_SECONDS);
    return sefid_oa_agent_info($info);
}

function sefid_oa_agent_info($i) {
    try {
        return array('sign' => SefidOaPublicIdentity::parse($i['alg'], $i['pub']), 'pq' => $i['pq'], 'hybrid' => !empty($i['hybrid']));
    } catch (Throwable $e) {
        return null;
    }
}

/** The old {ok, …} body of a store callback as an Open Action envelope; the data is the body itself (profile sefid-store). */
function sefid_oa_envelope($body) {
    $ok = !empty($body['ok']);
    unset($body['ok']);
    if ($ok) {
        $e = SefidOaProtocol::done('', (object) $body);
        unset($e['type']);
        if (!empty($body['limited'])) $e['reason'] = array('code' => 'limited', 'text' => 'Part was added; more needs an inquiry.');
        return $e;
    }
    $error = isset($body['error']) ? (string) $body['error'] : 'refused';
    if (in_array($error, array('not_signed_in', 'login_required'), true)) return SefidOaProtocol::needs('signin', 'Sign in first.', (object) $body);
    $map = array('not_available' => 'unavailable', 'out_of_stock' => 'unavailable', 'not_found' => 'unavailable', 'woocommerce_inactive' => 'busy', 'order_failed' => 'busy');
    $code = isset($map[$error]) ? $map[$error] : (preg_match('/^(no_|address_incomplete|cart_empty|coupon_refused)/', $error) ? 'invalid' : 'refused');
    return SefidOaProtocol::refused($code, isset($body['message']) ? (string) $body['message'] : $error, (object) $body);
}

/** A request object the store callbacks read (route, body, headers), built from a tool call. */
class Sefid_OA_Request {
    private $route;
    private $body;
    public function __construct($route, $body) { $this->route = $route; $this->body = $body; }
    public function get_route() { return $this->route; }
    public function get_body() { return $this->body; }
    public function get_header($k) { return null; }
}

/** The WordPress user a signed identity names: the account id Sefid knows, or the verified phone. */
function sefid_oa_user($identity) {
    if (!$identity) return 0;
    $uid = !empty($identity['sub']) && ctype_digit((string) $identity['sub']) ? absint($identity['sub']) : 0;
    if (!$uid && !empty($identity['phone'])) {
        $phone = sanitize_text_field(preg_replace('/^\+98/', '0', (string) $identity['phone']));
        $users = get_users(array('meta_key' => 'billing_phone', 'meta_value' => $phone, 'number' => 1, 'fields' => 'ID'));
        $uid = $users ? absint($users[0]) : 0;
    }
    return ($uid && get_userdata($uid)) ? $uid : 0;
}

/** The tools: each live-store op, with the meta Sefid's agent reads. */
function sefid_oa_tools() {
    $read = array('read' => true);
    $in = array('signin' => 'yes');
    $defs = array(
        'products.search'  => array('store/products/search', 'sefid_store_products_search', array('public' => true, 'read' => true, 'when' => 'Search the shop\'s products.')),
        'products.get'     => array('store/products/get', 'sefid_store_products_get', array('public' => true, 'read' => true, 'when' => 'One product with its details, by id or page url.')),
        'orders.mine'      => array('store/orders/mine', 'sefid_store_orders_mine', array_merge($in, $read, array('when' => 'The customer\'s orders.'))),
        'cart.get'         => array('store/cart/get', 'sefid_store_cart', array_merge($in, $read, array('when' => 'The customer\'s cart.'))),
        'cart.add'         => array('store/cart/add', 'sefid_store_cart', array_merge($in, array('confirm' => 'none', 'when' => 'Add a product to the cart.'))),
        'cart.remove'      => array('store/cart/remove', 'sefid_store_cart', array_merge($in, array('confirm' => 'none', 'when' => 'Remove one cart line.'))),
        'cart.clear'       => array('store/cart/clear', 'sefid_store_cart', array_merge($in, array('confirm' => 'none', 'when' => 'Empty the cart.'))),
        'addresses.form'   => array('store/addresses/form', 'sefid_store_address_form', array('public' => true, 'read' => true, 'when' => 'The shop\'s address form: the countries it ships to, its fields and its states, to choose from.')),
        'addresses.list'   => array('store/addresses/list', 'sefid_store_addresses', array_merge($in, $read, array('when' => 'The customer\'s saved addresses.'))),
        'addresses.add'    => array('store/addresses/add', 'sefid_store_addresses', array_merge($in, array('confirm' => 'none', 'when' => 'Save a new address.'))),
        'checkout.start'   => array('store/checkout/start', 'sefid_store_checkout', array_merge($in, array('confirm' => 'yes', 'when' => 'Turn the cart into an order and give the payment link.'))),
    );
    $tools = array();
    foreach ($defs as $name => $d) {
        list($route, $cb, $meta) = $d;
        $tools[] = array('name' => $name, 'meta' => $meta, 'handle' => function ($call) use ($route, $cb) {
            $uid = sefid_oa_user($call['identity']);
            sefid_ability_user($uid);
            try {
                $res = call_user_func($cb, new Sefid_OA_Request('/sefid/v1/' . $route, wp_json_encode((object) $call['args'])));
            } finally {
                sefid_ability_user(0);
            }
            $body = $res instanceof WP_REST_Response ? $res->get_data() : (array) $res;
            return SefidOaProtocol::answer(sefid_oa_envelope(is_array($body) ? $body : array('ok' => false, 'error' => 'refused')));
        });
    }
    return $tools;
}

function sefid_oa_endpoint() {
    return rest_url('sefid/v1/open-action');
}

/**
 * The replay guard (3.8.0, DCP lightness, 2026-12-12): each sealed message's nonce is one 20-byte row of its own table,
 * written with one INSERT IGNORE (atomic: the second sight of a nonce inserts nothing) and swept once its replay window
 * has passed. Before, each message wrote a transient and its timeout into wp_options, two rows that stayed until
 * WordPress's daily clean-up: about two million rows a day at a million sealed requests, on the table every page reads.
 * Without the table (tests, a host that refused CREATE TABLE) it falls back to the transient as before.
 */
function sefid_oa_seen($sid, $nonce, $ttl) {
    global $wpdb;
    if (isset($wpdb) && is_object($wpdb) && sefid_oa_seen_table()) {
        $t = $wpdb->prefix . 'sefid_oa_seen';
        $now = time();
        $n = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t} (k, expires) VALUES (UNHEX(%s), %d)", md5($sid . '|' . $nonce), $now + (int) $ttl)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is ours
        if (mt_rand(1, 100) === 1) $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE expires < %d LIMIT 2000", $now)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($n !== false) return $n === 0;
    }
    $key = 'sefid_oa_n_' . md5($sid . '|' . $nonce);
    if (get_transient($key)) return true;
    set_transient($key, 1, $ttl);
    return false;
}

/** The replay guard's table, made once (its version kept in an autoloaded option, so checking costs no query). */
function sefid_oa_seen_table() {
    static $ok = null;
    if ($ok !== null) return $ok;
    if ((int) get_option('sefid_oa_seen_v', 0) === 1) return $ok = true;
    global $wpdb;
    $t = $wpdb->prefix . 'sefid_oa_seen';
    $made = $wpdb->query("CREATE TABLE IF NOT EXISTS {$t} (k BINARY(16) NOT NULL PRIMARY KEY, expires INT UNSIGNED NOT NULL, KEY expires (expires)) " . $wpdb->get_charset_collate()); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- our own table, made once
    if ($made === false) return $ok = false;
    update_option('sefid_oa_seen_v', 1, true);
    // the nonce rows the transient guard left behind go now, not at WordPress's next daily clean-up
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_sefid\\_oa\\_n\\_%' OR option_name LIKE '\\_transient\\_timeout\\_sefid\\_oa\\_n\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    return $ok = true;
}

function sefid_oa_server() {
    static $srv = null;
    if ($srv) return $srv;
    $k = sefid_oa_keys();
    $endpoint = sefid_oa_endpoint();
    $u = wp_parse_url($endpoint);
    $host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    $srv = new SefidOaServer(array(
        'name' => get_bloginfo('name'),
        'endpoint' => $endpoint,
        'host' => $host,
        'pq' => 'preferred',
        'profiles' => array('io.github.sefiddev/sefid-store'),
        'version' => defined('SEFID_VERSION') ? SEFID_VERSION : '3',
        'identity' => new SefidOaIdentity(hex2bin($k['id'])),
        'signKid' => $k['kid'],
        'kems' => array($k['kid'] => new SefidOaKemKey(hex2bin($k['kem']))),
        'agents' => 'sefid_oa_agent',
        'sessionGet' => function ($sid) { $v = get_transient('sefid_oa_s_' . $sid); return is_array($v) ? $v : null; },
        'sessionPut' => function ($st, $agent) { set_transient('sefid_oa_s_' . $st['id'], array('st' => $st, 'agent' => $agent), max(60, $st['expires'] - time())); },
        'seen' => 'sefid_oa_seen',
        'tools' => sefid_oa_tools(),
        // 3.6.0 (Sefid decision 0251): DCP 1.0's fast path; a keyed call runs once and a retry gets the first answer,
        // kept a day (the answer of an order holds no secret: an order number and a pay link)
        // 3.8.0 (§4.7.1): a verified identity held by its reference until it expires (at most five minutes), so a
        // buyer's hybrid signature is verified once, not on every call
        'ids' => function ($key, $value = null, $ttl = 0) {
            $k = 'sefid_oa_i_' . md5($key);
            if ($value === null) { $v = get_transient($k); return is_array($v) ? $v : null; }
            set_transient($k, $value, max(1, (int) $ttl));
            return null;
        },
        'kept' => function ($key, $value = null, $ttl = 0) {
            $k = 'sefid_oa_k_' . md5($key);
            if ($value === null) { $v = get_transient($k); return is_array($v) ? $v : null; }
            set_transient($k, $value, max(60, (int) $ttl));
            return null;
        },
        // 3.6.0 (Sefid decision 0251): the document is signed once a day, not on every request, so its ETag stays the
        // same and an agent that has it gets 304 (0.3 kB in place of 9 kB; a post-quantum signature saved per request)
        'docCache' => function ($key, $make) {
            $t = get_transient('sefid_' . $key);
            if (is_string($t) && $t !== '') return $t;
            $t = (string) $make();
            set_transient('sefid_' . $key, $t, DAY_IN_SECONDS);
            return $t;
        },
    ));
    return $srv;
}

/** Sends the SDK's [status, headers, body] as the HTTP answer and stops (the sealed body is binary, not JSON). */
function sefid_oa_send($out) {
    list($status, $headers, $body) = $out;
    status_header($status);
    foreach ($headers as $name => $v) header($name . ': ' . $v);
    echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON or a sealed binary body, never HTML
    exit;
}

function sefid_oa_serve_discovery() {
    // 3.6.0: with its ETag, and 304 when the agent names it (If-None-Match)
    $inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string) wp_unslash($_SERVER['HTTP_IF_NONE_MATCH']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with our own tag, never stored or shown
    list($status, $headers, $body) = sefid_oa_server()->discoveryResponse($inm);
    $headers['Access-Control-Allow-Origin'] = '*';
    sefid_oa_send(array($status, $headers, $body));
}

add_action('rest_api_init', function () {
    register_rest_route('sefid/v1', '/open-action', array(
        'methods' => 'POST',
        // every message is checked inside: the handshake by signatures, each sealed message by its session key, and a
        // plain call reaches only the public product tools
        'permission_callback' => '__return_true',
        'callback' => function ($request) {
            $headers = array();
            foreach ($request->get_headers() as $k => $v) $headers[str_replace('_', '-', strtolower($k))] = is_array($v) ? (string) reset($v) : (string) $v;
            $path = (string) wp_parse_url(sefid_oa_endpoint(), PHP_URL_PATH);
            sefid_oa_send(sefid_oa_server()->handle('POST', $path, $headers, (string) $request->get_body()));
        },
    ));
    register_rest_route('sefid/v1', '/open-action/discovery', array(
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => 'sefid_oa_serve_discovery',
    ));
});

// the standard address, when WordPress sits at the site's root
add_action('parse_request', function () {
    $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
    if ($path === '/.well-known/open-action.json') sefid_oa_serve_discovery();
}, 0);

/* ── Two ways (3.5.0; Sefid decision 0237, Soroush: «پروتکل رو ۲ طرف کن»): this shop tells Sefid things over Open
   Action too, as an agent with the same keys, to Sefid's own endpoint. ───────────────────────────────────────────── */

require_once __DIR__ . '/open-action/Client.php';

use SefidDev\OpenAction\Client as SefidOaClient;

/** Sefid's own Open Action document (its key and endpoint), by the region this shop is connected to. */
function sefid_oa_sefid_doc() {
    $base = rtrim((string) sefid_opt('api_base'), '/');
    $doc = $base === rtrim(SEFID_API_EU, '/') ? 'https://eu.sefid.dev/api/v2/open-action/agent.json' : 'https://sefid.dev/api/v2/open-action/agent.json';
    return (string) apply_filters('sefid_oa_sefid_doc', $doc);
}

/** This shop's own discovery document, the address Sefid knows it by. */
function sefid_oa_self_doc() {
    return rest_url('sefid/v1/open-action/discovery');
}

/** A route of Sefid's shop-to-Sefid API as its Open Action tool (Sefid's core, internal/openaction/inbound.go). */
function sefid_oa_tool_of($method, $path, $body) {
    $p = preg_replace('#^/api/ingest/#', '', (string) $path);
    if (strtoupper($method) === 'DELETE') return array('products.delete', array('externalId' => rawurldecode(preg_replace('#^products/#', '', $p))));
    $named = array('products' => 'products.upsert', 'products/bulk' => 'products.bulk', 'products/raw' => 'products.raw', 'order-status' => 'order.status',
        'payment-result' => 'payment.result', 'product-source' => 'product.source', 'status-event' => 'status.event', 'status-config/get' => 'status.config.get', 'status-config' => 'status.config.set');
    return array(isset($named[$p]) ? $named[$p] : str_replace('/', '.', $p), is_array($body) ? $body : array());
}

function sefid_oa_client() {
    static $c = null;
    if ($c) return $c;
    $k = sefid_oa_keys();
    $c = new SefidOaClient(array(
        'identity' => new SefidOaIdentity(hex2bin($k['id'])),
        'agentURL' => sefid_oa_self_doc(),
        'clientName' => 'sefid-wp-kit',
        'http' => function ($method, $url, $headers, $body) {
            $res = wp_remote_request($url, array('method' => $method, 'timeout' => 8, 'redirection' => 0, 'headers' => $headers, 'body' => $body));
            if (is_wp_error($res)) throw new RuntimeException($res->get_error_message());
            $h = array();
            // a case-insensitive dictionary object in WordPress, not an array: iterate it, never cast it
            $hs = wp_remote_retrieve_headers($res);
            if (is_object($hs) && method_exists($hs, 'getAll')) $hs = $hs->getAll();
            foreach ((array) $hs as $name => $v) $h[strtolower((string) $name)] = is_array($v) ? (string) reset($v) : (string) $v;
            return array((int) wp_remote_retrieve_response_code($res), $h, (string) wp_remote_retrieve_body($res));
        },
        'pinGet' => function ($url) { $p = (array) get_option('sefid_oa_pins', array()); return isset($p[$url]) ? $p[$url] : null; },
        'pinSet' => function ($url, $key) { $p = (array) get_option('sefid_oa_pins', array()); if (!isset($p[$url])) { $p[$url] = $key; update_option('sefid_oa_pins', $p, false); } },
        'sessionGet' => function ($url) { $v = get_transient('sefid_oa_out_' . md5($url)); return is_array($v) ? $v : null; },
        'sessionPut' => function ($url, $st) { set_transient('sefid_oa_out_' . md5($url), $st, max(60, $st['expires'] - time())); },
    ));
    return $c;
}

/**
 * One call to Sefid over Open Action, answered in the shape the rest of the plugin reads from wp_remote_request
 * (response code and JSON body), or a WP_Error when Sefid could not be reached.
 */
function sefid_oa_tell($method, $path, $array_body = null) {
    list($tool, $args) = sefid_oa_tool_of($method, $path, $array_body);
    try {
        $r = sefid_oa_client()->call(sefid_oa_sefid_doc(), $tool, $args);
    } catch (Throwable $e) {
        return new WP_Error('sefid_oa', $e->getMessage());
    }
    $env = isset($r['structuredContent']) ? $r['structuredContent'] : array();
    $status = (isset($env['status']) && $env['status'] === 'done') ? 200 : ((isset($env['reason']['code']) && $env['reason']['code'] === 'invalid') ? 400 : ((isset($env['reason']['code']) && $env['reason']['code'] === 'busy') ? 503 : 403));
    $data = isset($env['data']) ? $env['data'] : array();
    return array('response' => array('code' => $status, 'message' => ''), 'headers' => array(), 'body' => wp_json_encode($data));
}
