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
 * Decrypts CyberSource message-level encrypted (MLE) webhook bodies.
 *
 * CyberSource encrypts Unified Checkout webhooks as JSON Web Encryption (JWE) with
 * RSA-OAEP (2048-bit key we generate and register via /kms/egress/v2/keys-asym)
 * + AES-256-GCM. The docs do not state the exact wire shape, so this class accepts:
 *  - a compact JWE as the whole body, or
 *  - a JSON body with the compact JWE in any string field (e.g. encryptedPayload).
 * Supported alg: RSA-OAEP-256 (SHA-256) and RSA-OAEP (SHA-1). Supported enc: A128GCM / A192GCM / A256GCM.
 *
 * No external libraries: PHP 7.2's openssl has no OAEP-SHA256 padding, so the
 * OAEP decoding (RFC 8017 7.1.2) is done here on top of a raw RSA decryption.
 */
class Pbb06Jwe
{
    /** Field names checked first when the JWE sits inside a JSON wrapper */
    protected static $wrapperFields = array('encryptedPayload', 'encryptedResponse', 'encryptedRequest', 'payload', 'data');

    public static function isCompact($value)
    {
        return is_string($value)
            && preg_match('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', trim($value));
    }

    /**
     * Finds a compact JWE in a raw webhook body.
     * @param string $raw
     * @return string|null
     */
    public static function find($raw)
    {
        $raw = trim((string)$raw);
        if (self::isCompact($raw)) {
            return $raw;
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return null;
        }
        foreach (self::$wrapperFields as $field) {
            if (isset($json[$field]) && self::isCompact($json[$field])) {
                return trim($json[$field]);
            }
        }
        return self::findNested($json, 0);
    }

    protected static function findNested(array $data, $depth)
    {
        if ($depth > 4) {
            return null;
        }
        foreach ($data as $value) {
            if (self::isCompact($value)) {
                return trim($value);
            }
            if (is_array($value) && ($found = self::findNested($value, $depth + 1))) {
                return $found;
            }
        }
        return null;
    }

    /**
     * @param string $certificatePem receiver's certificate
     * @param string $keyId receiver's key id
     * @return string compact serialization (RSA-OAEP, A256GCM)
     * @throws Pbb06Exception
     */
    public static function encrypt($plaintext, $certificatePem, $keyId)
    {
        $header = Pbb06Jwt::b64urlEncode(json_encode(array(
            'alg' => 'RSA-OAEP',
            'enc' => 'A256GCM',
            'cty' => 'JWT',
            'kid' => $keyId,
            'iat' => time(),
        )));
        $cek = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';
        $encryptedKey = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $cek, OPENSSL_RAW_DATA, $iv, $tag, $header, 16);
        if ($ciphertext === false || !openssl_public_encrypt($cek, $encryptedKey, $certificatePem, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new Pbb06Exception('Request could not be encrypted');
        }
        return implode('.', array_merge(
            array($header),
            array_map(array('Pbb06Jwt', 'b64urlEncode'), array($encryptedKey, $iv, $ciphertext, $tag))
        ));
    }

    /**
     * @param string $jwe compact serialization
     * @param string $privateKeyPem PEM RSA private key (unencrypted)
     * @return array plaintext, header
     * @throws Pbb06Exception
     */
    public static function decrypt($jwe, $privateKeyPem)
    {
        $parts = explode('.', trim((string)$jwe));
        if (count($parts) !== 5) {
            throw new Pbb06Exception('Malformed JWE');
        }
        list($headerB64, $keyB64, $ivB64, $ctB64, $tagB64) = $parts;
        $header = json_decode(Pbb06Jwt::b64urlDecode($headerB64), true);
        if (!is_array($header) || empty($header['alg']) || empty($header['enc'])) {
            throw new Pbb06Exception('Malformed JWE header');
        }
        $cipher = self::gcmCipher($header['enc']);
        if (!empty($header['zip'])) {
            throw new Pbb06Exception('Compressed JWE is not supported');
        }

        $key = openssl_pkey_get_private((string)$privateKeyPem);
        if ($key === false) {
            throw new Pbb06Exception('MLE private key is missing or invalid');
        }
        $encryptedKey = Pbb06Jwt::b64urlDecode($keyB64);
        switch ($header['alg']) {
            case 'RSA-OAEP-256':
                $cek = self::rsaOaepDecrypt($encryptedKey, $key, 'sha256');
                break;
            case 'RSA-OAEP':
                $cek = self::rsaOaepDecrypt($encryptedKey, $key, 'sha1');
                break;
            default:
                throw new Pbb06Exception('Unsupported JWE alg '.$header['alg']);
        }
        if (strlen($cek) !== $cipher['keyBytes']) {
            throw new Pbb06Exception('JWE content key has the wrong length');
        }

        $iv = Pbb06Jwt::b64urlDecode($ivB64);
        $tag = Pbb06Jwt::b64urlDecode($tagB64);
        $ciphertext = Pbb06Jwt::b64urlDecode($ctB64);
        // RFC 7516: the additional authenticated data is the ASCII of the protected header
        $plaintext = openssl_decrypt($ciphertext, $cipher['name'], $cek, OPENSSL_RAW_DATA, $iv, $tag, $headerB64);
        if ($plaintext === false) {
            throw new Pbb06Exception('JWE authentication failed (wrong key or tampered body)');
        }
        return array('plaintext' => $plaintext, 'header' => $header);
    }

    protected static function gcmCipher($enc)
    {
        $map = array(
            'A128GCM' => array('name' => 'aes-128-gcm', 'keyBytes' => 16),
            'A192GCM' => array('name' => 'aes-192-gcm', 'keyBytes' => 24),
            'A256GCM' => array('name' => 'aes-256-gcm', 'keyBytes' => 32),
        );
        if (!isset($map[$enc])) {
            throw new Pbb06Exception('Unsupported JWE enc '.$enc);
        }
        return $map[$enc];
    }

    /**
     * RSAES-OAEP decryption with MGF1 using $hash for both label hash and MGF1.
     * @throws Pbb06Exception
     */
    public static function rsaOaepDecrypt($ciphertext, $key, $hash)
    {
        $details = openssl_pkey_get_details($key);
        if (!$details || $details['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw new Pbb06Exception('MLE private key is not an RSA key');
        }
        $k = (int)ceil($details['bits'] / 8);
        $hLen = strlen(hash($hash, '', true));
        if (strlen($ciphertext) !== $k || $k < 2 * $hLen + 2) {
            throw new Pbb06Exception('RSA decryption failed');
        }
        if (!openssl_private_decrypt($ciphertext, $em, $key, OPENSSL_NO_PADDING)) {
            throw new Pbb06Exception('RSA decryption failed');
        }
        $em = str_pad($em, $k, "\x00", STR_PAD_LEFT);

        $y = ord($em[0]);
        $maskedSeed = substr($em, 1, $hLen);
        $maskedDb = substr($em, 1 + $hLen);
        $seed = $maskedSeed ^ self::mgf1($maskedDb, $hLen, $hash);
        $db = $maskedDb ^ self::mgf1($seed, $k - $hLen - 1, $hash);

        // Constant-time style checks; one generic error for every failure (no padding oracle)
        $lHash = hash($hash, '', true);
        $bad = $y;
        $bad |= hash_equals($lHash, substr($db, 0, $hLen)) ? 0 : 1;
        $rest = substr($db, $hLen);
        $sep = strpos($rest, "\x01");
        if ($sep === false || ltrim(substr($rest, 0, $sep), "\x00") !== '') {
            $bad |= 1;
        }
        if ($bad) {
            throw new Pbb06Exception('RSA decryption failed');
        }
        return substr($rest, $sep + 1);
    }

    protected static function mgf1($seed, $length, $hash)
    {
        $out = '';
        for ($counter = 0; strlen($out) < $length; $counter++) {
            $out .= hash($hash, $seed.pack('N', $counter), true);
        }
        return substr($out, 0, $length);
    }

    /**
     * Checks that a PEM is a usable RSA private key of at least 2048 bits.
     * @return bool
     */
    public static function isValidPrivateKey($pem)
    {
        $key = @openssl_pkey_get_private((string)$pem);
        if ($key === false) {
            return false;
        }
        $details = openssl_pkey_get_details($key);
        return $details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048;
    }
}
