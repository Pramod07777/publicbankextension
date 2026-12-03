<?php
/**
* 2015 pbb06
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
*
*  @author    HDI365 Sdn Bhd
*  @copyright 2015 pbb06
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*/

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * RS256 JWT verification without external libraries.
 * Public keys are fetched by "kid" from GET /flex/v2/public-keys/{kid} (JWK: n, e) and cached.
 */
class Pbb06Jwt
{
    const LEEWAY = 120;
    const CACHE_TTL = 604800; // 7 days
    const CACHE_MAX = 20;

    /**
     * Splits and decodes a JWT without verifying it.
     * @param string $jwt
     * @return array header, payload, signed, signature
     * @throws Pbb06Exception
     */
    public static function decode($jwt)
    {
        $jwt = trim((string)$jwt);
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new Pbb06Exception('Malformed JWT');
        }
        $header = json_decode(self::b64urlDecode($parts[0]), true);
        $payload = json_decode(self::b64urlDecode($parts[1]), true);
        $signature = self::b64urlDecode($parts[2]);
        if (!is_array($header) || !is_array($payload) || $signature === '') {
            throw new Pbb06Exception('Malformed JWT');
        }
        return array(
            'header' => $header,
            'payload' => $payload,
            'signed' => $parts[0].'.'.$parts[1],
            'signature' => $signature,
        );
    }

    /**
     * The JWT in a browser result: the string itself, or the first one inside its JSON.
     * @return string
     * @throws Pbb06Exception
     */
    public static function find($raw)
    {
        if (self::looksLikeJwt($raw)) {
            return trim($raw);
        }
        $queue = array(Tools::strlen($raw) > 65536 ? null : json_decode($raw, true));
        while ($queue) {
            $node = array_shift($queue);
            if (self::looksLikeJwt($node)) {
                return trim($node);
            }
            if (is_array($node)) {
                $queue = array_merge($queue, array_values($node));
            }
        }
        throw new Pbb06Exception('No transient token in browser result');
    }

    public static function looksLikeJwt($value)
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', trim($value));
    }

    /**
     * Verifies an RS256 JWT and its exp/nbf claims.
     * @param string $jwt
     * @param array|null $jwk use this key instead of fetching by kid
     * @return array verified payload
     * @throws Pbb06Exception
     */
    public static function verify($jwt, array $jwk = null)
    {
        $token = self::decode($jwt);
        if (!isset($token['header']['alg']) || $token['header']['alg'] !== 'RS256') {
            throw new Pbb06Exception('Unexpected JWT algorithm');
        }
        if ($jwk) {
            $pem = self::jwkToPem($jwk);
        } else {
            if (empty($token['header']['kid'])) {
                throw new Pbb06Exception('JWT has no kid');
            }
            $pem = self::getPublicKeyPem($token['header']['kid']);
        }

        $ok = openssl_verify($token['signed'], $token['signature'], $pem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new Pbb06Exception('JWT signature is invalid');
        }

        $now = time();
        $payload = $token['payload'];
        if (isset($payload['exp']) && (int)$payload['exp'] + self::LEEWAY < $now) {
            throw new Pbb06Exception('JWT has expired');
        }
        if (isset($payload['nbf']) && (int)$payload['nbf'] - self::LEEWAY > $now) {
            throw new Pbb06Exception('JWT is not valid yet');
        }
        return $payload;
    }

    /**
     * @param string $kid
     * @return string PEM
     * @throws Pbb06Exception
     */
    public static function getPublicKeyPem($kid)
    {
        if (!preg_match('/^[A-Za-z0-9_\-\.]{1,128}$/', $kid)) {
            throw new Pbb06Exception('Invalid kid');
        }
        $cache = json_decode((string)Pbb06Config::get('JWK_CACHE', '{}'), true);
        if (!is_array($cache)) {
            $cache = array();
        }
        $env = Pbb06Config::getEnvironment();
        $cacheKey = $env.':'.$kid;
        if (isset($cache[$cacheKey]['pem'], $cache[$cacheKey]['t']) && $cache[$cacheKey]['t'] + self::CACHE_TTL > time()) {
            return $cache[$cacheKey]['pem'];
        }

        $client = new Pbb06RestClient();
        $response = $client->getPublic('/flex/v2/public-keys/'.rawurlencode($kid));
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            throw new Pbb06Exception('Could not fetch public key '.$kid);
        }
        $jwk = $response['json'];
        if (isset($jwk['jwk']) && is_array($jwk['jwk'])) {
            $jwk = $jwk['jwk'];
        } elseif (isset($jwk['keys'][0]) && is_array($jwk['keys'][0])) {
            $jwk = $jwk['keys'][0];
        }
        $pem = self::jwkToPem($jwk);

        $cache[$cacheKey] = array('pem' => $pem, 't' => time());
        if (count($cache) > self::CACHE_MAX) {
            uasort($cache, function ($a, $b) {
                return $b['t'] - $a['t'];
            });
            $cache = array_slice($cache, 0, self::CACHE_MAX, true);
        }
        Pbb06Config::set('JWK_CACHE', json_encode($cache));
        return $pem;
    }

    /**
     * Finds an RSA JWK (optionally with a given kid) anywhere inside a decoded payload,
     * e.g. the key the capture context carries for its transient tokens.
     * @return array|null
     */
    public static function findJwk(array $data, $kid = null)
    {
        if (isset($data['kty'], $data['n'], $data['e']) && $data['kty'] === 'RSA'
            && ($kid === null || (isset($data['kid']) && $data['kid'] === $kid))
        ) {
            return $data;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $found = self::findJwk($value, $kid);
                if ($found) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Converts an RSA JWK (n, e) to a PEM SubjectPublicKeyInfo.
     * @throws Pbb06Exception
     */
    public static function jwkToPem(array $jwk)
    {
        if (!isset($jwk['kty'], $jwk['n'], $jwk['e']) || $jwk['kty'] !== 'RSA') {
            throw new Pbb06Exception('Unsupported public key');
        }
        $n = self::b64urlDecode($jwk['n']);
        $e = self::b64urlDecode($jwk['e']);
        if ($n === '' || $e === '') {
            throw new Pbb06Exception('Unsupported public key');
        }

        $rsa = self::derInteger($n).self::derInteger($e);
        $rsa = "\x30".self::derLength(strlen($rsa)).$rsa;
        // AlgorithmIdentifier: rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03".self::derLength(strlen($rsa) + 1)."\x00".$rsa;
        $spki = $algorithm.$bitString;
        $spki = "\x30".self::derLength(strlen($spki)).$spki;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public static function b64urlEncode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function b64urlDecode($value)
    {
        $value = strtr((string)$value, '-_', '+/');
        $pad = strlen($value) % 4;
        if ($pad) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($value, true);
        return $decoded === false ? '' : $decoded;
    }

    protected static function derLength($length)
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xff).$bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)).$bytes;
    }

    protected static function derInteger($bytes)
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) > 0x7f) {
            $bytes = "\x00".$bytes;
        }
        return "\x02".self::derLength(strlen($bytes)).$bytes;
    }
}
