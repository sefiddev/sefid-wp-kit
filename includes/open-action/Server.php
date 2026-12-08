<?php
// Vendored from github.com/sefiddev/open-action-protocol php/src/Server.php, sha256 30c10f0ade3bd85f67629db734d14b7e494047f229eb0526302ff24bb017cbe7. Do not edit here.
/**
 * An Open Action business endpoint in PHP (spec §3 to §10 over MCP 2026-07-28), free of any framework: give it the
 * request (method, path, headers, body) and send back the [status, headers, body] it returns. WordPress, Laravel or
 * plain PHP glue it to a route. Same wire as the Go and TypeScript SDKs.
 */

namespace SefidDev\OpenAction;

final class Protocol
{
    const EXTENSION = 'io.github.sefiddev/open-action';
    const MCP_VERSION = '2026-07-28';
    const LEGACY_VERSIONS = array('2025-11-25', '2025-06-18', '2025-03-26');
    const META_IDENTITY = 'io.github.sefiddev/open-action-identity';
    const META_GUEST = 'io.github.sefiddev/open-action-guest';
    const META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';
    const META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
    const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';
    const SEALED_TYPE = 'application/oa-sealed';
    const MAX_BODY = 1048576;
    const MAX_IDENTITY_LIFE = 300;

    const E_PARSE = -32700;
    const E_INVALID_REQUEST = -32600;
    const E_NO_METHOD = -32601;
    const E_INVALID_PARAMS = -32602;
    const E_INTERNAL = -32603;
    const E_SESSION_NEEDED = -32010;
    const E_SESSION_UNKNOWN = -32011;
    const E_REFUSED = -32012;
    const E_HEADER_MISMATCH = -32020;
    const E_UNSUPPORTED_VERSION = -32022;

    // ---- the envelope (spec §6)

    public static function done($type, $data, $cache = null)
    {
        $e = array('oa' => '1', 'status' => 'done', 'data' => $data);
        if ($type) $e['type'] = $type;
        if ($cache) $e['cache'] = $cache;
        return $e;
    }

    public static function needs($code, $text, $data = null)
    {
        $e = array('oa' => '1', 'status' => 'needs', 'reason' => array('code' => $code, 'text' => $text));
        if ($data !== null) $e['data'] = $data;
        return $e;
    }

    public static function refused($code, $text, $data = null, array $extra = array())
    {
        $e = array('oa' => '1', 'status' => 'refused', 'reason' => array_merge(array('code' => $code, 'text' => $text), $extra));
        if ($data !== null) $e['data'] = $data;
        return $e;
    }

    /** The plain text MCP clients read: the reason in the business's words, then the data as JSON. */
    public static function text(array $e)
    {
        $parts = array();
        if (!empty($e['reason']['text'])) $parts[] = $e['reason']['text'];
        if (($e['status'] ?? '') === 'done' && array_key_exists('data', $e)) $parts[] = json_encode($e['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $parts ? implode("\n", $parts) : (string) ($e['status'] ?? '');
    }

    /** A tools/call result around an envelope. */
    public static function answer(array $e)
    {
        $r = array('resultType' => 'complete', 'content' => array(array('type' => 'text', 'text' => self::text($e))), 'structuredContent' => $e);
        if (($e['status'] ?? '') === 'refused') $r['isError'] = true;
        return $r;
    }

    /** Missing input (spec §6.3): a flat form of only the missing fields. */
    public static function needInput($key, $message, $schema)
    {
        return array('resultType' => 'input_required', 'inputRequests' => array($key => array('method' => 'elicitation/create', 'params' => array('mode' => 'form', 'message' => $message, 'requestedSchema' => $schema))));
    }

    // ---- discovery (spec §3) and identities (§4.7)

    public static function jsonText($v)
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Signs a discovery document (sig over its canonical form without sig) and gives the published text. */
    public static function signDocument(array $doc, Identity $id, $now = null)
    {
        unset($doc['sig']);
        $doc['openAction'] = '1';
        if (empty($doc['issued'])) $doc['issued'] = gmdate('Y-m-d\TH:i:s\Z', $now === null ? time() : $now);
        $doc['sig'] = $id->sign('discovery', Canon::text(self::jsonText($doc)));
        return self::jsonText($doc);
    }

    /** Reads a discovery document and checks its signature with its own first key, or the pinned one. */
    public static function verifyDocument($text, $pinned = null)
    {
        $d = json_decode($text, true);
        if (!is_array($d) || ($d['openAction'] ?? '') !== '1' || empty($d['keys']['sign'][0])) throw new OAError('open', 'bad discovery document');
        $k = $d['keys']['sign'][0];
        $key = $pinned ?: PublicIdentity::parse((string) $k['alg'], (string) $k['pub']);
        $key->verify('discovery', Canon::without($text, 'sig'), (string) ($d['sig'] ?? ''));
        if (!in_array($d['pq'] ?? '', array('required', 'preferred', 'none'), true)) throw new OAError('open', 'bad pq');
        return $d;
    }

    /** Whether a document lists hybrid keys for signing and sessions. */
    public static function hybridKeys(array $d)
    {
        $sign = false;
        foreach ($d['keys']['sign'] ?? array() as $k) $sign = $sign || ($k['alg'] ?? '') === Crypto::SIGN_HYBRID;
        $kems = $d['keys']['kem'] ?? array();
        $kem = !$kems;
        foreach ($kems as $k) $kem = $kem || ($k['alg'] ?? '') === Crypto::KEM_HYBRID;
        return $sign && $kem;
    }

    /** Checks the person an agent acts for, sent to this business host. $claimsJson is the claims object as JSON. */
    public static function verifyClaims($claimsJson, PublicIdentity $agent, $aud, $now = null)
    {
        $now = $now === null ? time() : $now;
        $c = json_decode($claimsJson, true);
        if (!is_array($c)) throw new OAError('bad-signature', 'identity refused');
        $agent->verify('identity', Canon::without($claimsJson, 'sig'), (string) ($c['sig'] ?? ''));
        $life = (int) ($c['exp'] ?? 0) - (int) ($c['iat'] ?? 0);
        if (($c['aud'] ?? '') !== $aud || $life <= 0 || $life > self::MAX_IDENTITY_LIFE || $now > (int) $c['exp'] || $now + Crypto::MAX_SKEW < (int) $c['iat']) throw new OAError('bad-signature', 'identity refused');
        if (empty($c['sub']) && empty($c['phone']) && empty($c['email'])) throw new OAError('bad-signature', 'identity names no one');
        return $c;
    }
}

final class Server
{
    private $o;
    private $tools = array();
    private $docText;
    private $pq;

    /**
     * Options: name, endpoint (public URL), host (aud of identities), pq, profiles, version, notices, identity
     * (Identity), signKid, kems (kid => KemKey), agents (callable url => ['sign' => PublicIdentity, 'pq', 'hybrid'] or
     * null), sessionGet (callable sid => ['st' => array, 'agent' => string] or null), sessionPut (callable st, agent),
     * seen (callable sid, nonce, ttl => bool), tools (list of ['name', 'meta', 'handle' => callable(array $call):
     * array result, 'description'?, 'inputSchema'?]), allowOrigins (list), log (callable level, message).
     */
    public function __construct(array $o)
    {
        $this->o = $o;
        $this->pq = $o['pq'] ?? 'preferred';
        foreach ($o['tools'] as $t) $this->tools[$t['name']] = $t;
    }

    /** The signed discovery document to serve at /.well-known/open-action.json (made once per request lifetime). */
    public function discovery()
    {
        if ($this->docText === null) {
            $kem = array();
            $kids = array_keys($this->o['kems']);
            sort($kids);
            foreach ($kids as $kid) $kem[] = array_merge(array('kid' => $kid), $this->o['kems'][$kid]->publicKey());
            $pub = $this->o['identity']->publicKey();
            $doc = array('name' => $this->o['name'], 'endpoint' => $this->o['endpoint'], 'mcp' => array(Protocol::MCP_VERSION), 'pq' => $this->pq,
                'keys' => array('sign' => array(array('kid' => $this->o['signKid'], 'alg' => $pub->alg, 'pub' => $pub->encode())), 'kem' => $kem));
            if (!empty($this->o['notices'])) $doc['notices'] = $this->o['notices'];
            if (!empty($this->o['profiles'])) $doc['profiles'] = $this->o['profiles'];
            $this->docText = Protocol::signDocument($doc, $this->o['identity']);
        }
        return $this->docText;
    }

    private function log($level, $msg)
    {
        if (isset($this->o['log'])) call_user_func($this->o['log'], $level, $msg);
    }

    private static function json($status, $v)
    {
        return array($status, array('Content-Type' => 'application/json', 'Cache-Control' => 'no-store'), Protocol::jsonText($v));
    }

    private static function err($id, $code, $message, $data = null)
    {
        $e = array('code' => $code, 'message' => $message);
        if ($data !== null) $e['data'] = $data;
        return array('jsonrpc' => '2.0', 'id' => $id, 'error' => $e);
    }

    private static function ok($id, $result)
    {
        return array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
    }

    /**
     * The endpoint. $headers keys are lower case. Returns [status, headers, body].
     * @return array{0:int,1:array,2:string}
     */
    public function handle($method, $path, array $headers, $body)
    {
        if ($method !== 'POST') return array(405, array('Allow' => 'POST'), 'POST only');
        if (strlen($body) > Protocol::MAX_BODY) return array(413, array(), 'too large');
        $origin = $headers['origin'] ?? '';
        if ($origin !== '' && !in_array($origin, $this->o['allowOrigins'] ?? array(), true)) return array(403, array(), 'origin not allowed');
        if (($headers['content-type'] ?? '') !== Protocol::SEALED_TYPE) {
            $probe = json_decode($body, true);
            if (is_array($probe) && !array_key_exists('id', $probe) && is_string($probe['method'] ?? null) && strpos($probe['method'], 'notifications/') === 0) {
                return array(202, array(), '');
            }
            $out = $this->dispatch($body, null, '', (string) ($headers['mcp-protocol-version'] ?? ''));
            $bad = isset($out['error']) && in_array($out['error']['code'], array(Protocol::E_PARSE, Protocol::E_INVALID_REQUEST, Protocol::E_INVALID_PARAMS, Protocol::E_HEADER_MISMATCH, Protocol::E_UNSUPPORTED_VERSION), true);
            return self::json($bad ? 400 : 200, $out);
        }
        $sid = (string) ($headers['oa-session'] ?? '');
        $got = preg_match('/^[A-Za-z0-9_-]{10,40}$/', $sid) ? call_user_func($this->o['sessionGet'], $sid) : null;
        try {
            if (!$got) throw new OAError('expired', 'unknown');
            $sess = Session::load($got['st']);
        } catch (\Throwable $e) {
            return self::json(200, self::err(null, Protocol::E_SESSION_UNKNOWN, 'session unknown or expired'));
        }
        try {
            $plain = $sess->open('POST', $path, array('session' => $sid, 'nonce' => (string) ($headers['oa-nonce'] ?? ''), 'time' => (int) ($headers['oa-time'] ?? 0), 'body' => $body), $this->o['seen'] ?? null);
        } catch (\Throwable $e) {
            $this->log('warning', 'open action: sealed message refused: ' . $e->getMessage());
            return self::json(200, self::err(null, Protocol::E_SESSION_UNKNOWN, 'message refused'));
        }
        $out = $this->dispatch($plain, $sess, (string) $got['agent'], '');
        $m = $sess->seal('POST', $path, Protocol::jsonText($out));
        return array(200, array('Content-Type' => Protocol::SEALED_TYPE, 'OA-Session' => $m['session'], 'OA-Nonce' => $m['nonce'], 'OA-Time' => (string) $m['time'], 'Cache-Control' => 'no-store'), $m['body']);
    }

    private static function checkMeta($id, array $p, $header)
    {
        $m = isset($p['_meta']) && is_array($p['_meta']) ? $p['_meta'] : array();
        $version = $m[Protocol::META_PROTOCOL_VERSION] ?? null;
        if (!is_string($version) || $version === '') {
            if ($header === '' || in_array($header, Protocol::LEGACY_VERSIONS, true)) return null; // an older MCP client
            return self::err($id, Protocol::E_INVALID_PARAMS, '_meta needs ' . Protocol::META_PROTOCOL_VERSION);
        }
        if (!isset($m[Protocol::META_CLIENT_CAPABILITIES]) || !is_array($m[Protocol::META_CLIENT_CAPABILITIES])) return self::err($id, Protocol::E_INVALID_PARAMS, '_meta needs ' . Protocol::META_CLIENT_CAPABILITIES);
        if ($header !== '' && $header !== $version) return self::err($id, Protocol::E_HEADER_MISMATCH, 'MCP-Protocol-Version differs from _meta');
        if ($version !== Protocol::MCP_VERSION) return self::err($id, Protocol::E_UNSUPPORTED_VERSION, 'unsupported protocol version', array('supported' => array(Protocol::MCP_VERSION), 'requested' => $version));
        return null;
    }

    private function capabilities()
    {
        return array('tools' => new \stdClass(), 'resources' => new \stdClass(), 'extensions' => array(Protocol::EXTENSION => array('version' => '1', 'profiles' => $this->o['profiles'] ?? array(), 'pq' => $this->pq, 'changes' => false)));
    }

    private function dispatch($text, $sess, $agent, $header)
    {
        $req = json_decode($text, true);
        if (!is_array($req)) return self::err(null, Protocol::E_PARSE, 'parse error');
        $id = $req['id'] ?? null;
        $method = $req['method'] ?? '';
        if (($req['jsonrpc'] ?? '') !== '2.0' || !is_string($method) || $method === '') return self::err($id, Protocol::E_INVALID_REQUEST, 'invalid request');
        $p = isset($req['params']) && is_array($req['params']) ? $req['params'] : array();
        if (in_array($method, array('server/discover', 'tools/list', 'tools/call', 'resources/list', 'resources/read'), true)) {
            $bad = self::checkMeta($id, $p, $header);
            if ($bad) return $bad;
        }
        try {
            switch ($method) {
                case 'ping':
                    return self::ok($id, new \stdClass());
                case 'initialize':
                    $asked = (string) ($p['protocolVersion'] ?? '');
                    $v = in_array($asked, Protocol::LEGACY_VERSIONS, true) || $asked === Protocol::MCP_VERSION ? $asked : Protocol::LEGACY_VERSIONS[0];
                    return self::ok($id, array('protocolVersion' => $v, 'capabilities' => $this->capabilities(), 'serverInfo' => array('name' => $this->o['name'], 'version' => $this->o['version'] ?? '1')));
                case 'server/discover':
                    return self::ok($id, array('resultType' => 'complete', 'supportedVersions' => array(Protocol::MCP_VERSION), 'capabilities' => $this->capabilities(),
                        '_meta' => array(Protocol::META_SERVER_INFO => array('name' => $this->o['name'], 'version' => $this->o['version'] ?? '1')), 'ttlMs' => 3600000, 'cacheScope' => 'public'));
                case 'oa/session.open':
                    return $this->sessionOpen($id, $text);
                case 'tools/list':
                    $list = array();
                    foreach ($this->tools as $t) {
                        $d = array('name' => $t['name'], 'inputSchema' => $t['inputSchema'] ?? array('type' => 'object'), '_meta' => array(Protocol::EXTENSION => $t['meta']));
                        if (!empty($t['description'])) $d['description'] = $t['description'];
                        $list[] = $d;
                    }
                    return self::ok($id, array('resultType' => 'complete', 'tools' => $list, 'ttlMs' => 3600000, 'cacheScope' => 'public'));
                case 'tools/call':
                    return $this->call($id, $p, $text, $sess !== null, $agent);
                case 'resources/list':
                    return self::ok($id, array('resultType' => 'complete', 'resources' => array()));
            }
            return self::err($id, Protocol::E_NO_METHOD, 'method not found');
        } catch (\Throwable $e) {
            $this->log('error', 'open action: handler failed: ' . $e->getMessage());
            return self::err($id, Protocol::E_INTERNAL, 'internal error');
        }
    }

    private function sessionOpen($id, $text)
    {
        // the params exactly as sent: the signature covers every field the agent sent
        $params = json_decode($text, false);
        $raw = isset($params->params) ? Protocol::jsonText($params->params) : '{}';
        $req = json_decode($raw, true);
        $kem = $this->o['kems'][(string) ($req['kid'] ?? '')] ?? null;
        if (!$kem) return self::err($id, Protocol::E_REFUSED, 'unknown kid');
        $a = call_user_func($this->o['agents'], (string) ($req['agent'] ?? ''));
        if (!$a) return self::err($id, Protocol::E_REFUSED, 'unknown agent');
        try {
            $must = Crypto::needHybrid($this->pq, $this->o['identity']->hybrid() && $kem->hybrid(), $a['pq'], $a['hybrid']);
            list($sess, $answer) = Crypto::acceptSession($this->o['identity'], $kem, $raw, $a['sign'], $must);
            call_user_func($this->o['sessionPut'], $sess->store(), (string) $req['agent']);
            return self::ok($id, $answer);
        } catch (\Throwable $e) {
            $this->log('warning', 'open action: session refused: ' . $e->getMessage());
            return self::err($id, Protocol::E_REFUSED, 'session refused');
        }
    }

    private function call($id, array $p, $text, $sealed, $agent)
    {
        $t = $this->tools[(string) ($p['name'] ?? '')] ?? null;
        if (!$t) return self::err($id, Protocol::E_INVALID_PARAMS, 'unknown tool');
        $meta = isset($p['_meta']) && is_array($p['_meta']) ? $p['_meta'] : array();
        if (!$sealed && empty($t['meta']['public'])) return self::err($id, Protocol::E_SESSION_NEEDED, 'this tool needs a sealed session');
        $call = array('name' => $t['name'], 'args' => isset($p['arguments']) && is_array($p['arguments']) ? $p['arguments'] : array(), 'inputs' => $p['inputResponses'] ?? null,
            'state' => $p['requestState'] ?? null, 'agent' => $agent, 'identity' => null, 'guest' => is_string($meta[Protocol::META_GUEST] ?? null) ? $meta[Protocol::META_GUEST] : null);
        if (isset($meta[Protocol::META_IDENTITY])) {
            if (!$sealed) return self::err($id, Protocol::E_SESSION_NEEDED, 'an identity travels only sealed');
            $a = call_user_func($this->o['agents'], $agent);
            if (!$a) return self::err($id, Protocol::E_REFUSED, 'unknown agent');
            // the claims exactly as sent
            $obj = json_decode($text, false);
            $claimsJson = Protocol::jsonText($obj->params->_meta->{Protocol::META_IDENTITY});
            try {
                $call['identity'] = Protocol::verifyClaims($claimsJson, $a['sign'], $this->o['host']);
            } catch (\Throwable $e) {
                return self::ok($id, Protocol::answer(Protocol::needs('signin', 'The sign-in is not valid any more; sign in again.')));
            }
        }
        if (($t['meta']['signin'] ?? '') === 'yes' && !$call['identity']) return self::ok($id, Protocol::answer(Protocol::needs('signin', 'Sign in first.')));
        try {
            $res = call_user_func($t['handle'], $call);
        } catch (\Throwable $e) {
            $this->log('error', 'open action: tool ' . $t['name'] . ' failed: ' . $e->getMessage());
            $res = Protocol::answer(Protocol::refused('busy', 'The shop did not answer; try again in a moment.', null, array('retryAfter' => 5)));
        }
        if (!isset($res['resultType'])) $res['resultType'] = 'complete';
        return self::ok($id, $res);
    }
}
