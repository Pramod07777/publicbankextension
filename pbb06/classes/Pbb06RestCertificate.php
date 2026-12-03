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
 * CyberSource REST authentication with a certificate (JWT, "v-c-jwt-version 2") and
 * message-level encryption (MLE) of requests and responses.
 * CyberSource retires HTTP Signature (shared secret) in March 2027.
 *
 * Two .p12 files from Business Center (Key Management):
 *  - "REST - Certificate": signs the requests; also holds CyberSource's own certificate
 *    (CyberSource_SJC_US), which encrypts them
 *  - "REST - API Response MLE": decrypts the responses
 */
class Pbb06RestCertificate
{
    const TOKEN_SECONDS = 110; // the gateway accepts two minutes at most

    /**
     * Reads a .p12 file.
     * @return array mid, key_id, key (PEM), sjc (PEM), sjc_id, expires (timestamp)
     * @throws Pbb06Exception
     */
    public static function readP12($content, $password)
    {
        $store = array();
        if (!openssl_pkcs12_read((string)$content, $store, (string)$password)) {
            throw new Pbb06Exception('The .p12 file could not be opened (wrong file or password)');
        }
        $certificate = openssl_x509_parse($store['cert']);
        $keyId = isset($certificate['subject']['serialNumber']) ? $certificate['subject']['serialNumber'] : '';
        $mid = isset($certificate['subject']['CN']) ? $certificate['subject']['CN'] : '';
        if (!is_string($keyId) || !is_string($mid) || !preg_match('/^\d{10,40}$/', $keyId) || $mid === '' || !Pbb06Jwe::isValidPrivateKey($store['pkey'])) {
            throw new Pbb06Exception('The .p12 file is not a CyberSource REST key');
        }
        $result = array(
            'mid' => $mid,
            'key_id' => $keyId,
            'key' => $store['pkey'],
            'expires' => (int)$certificate['validTo_time_t'],
            'sjc' => '',
            'sjc_id' => '',
        );
        foreach (isset($store['extracerts']) ? $store['extracerts'] : array() as $pem) {
            $extra = openssl_x509_parse($pem);
            if (isset($extra['subject']['CN'], $extra['subject']['serialNumber']) && $extra['subject']['CN'] === 'CyberSource_SJC_US') {
                $result['sjc'] = $pem;
                $result['sjc_id'] = $extra['subject']['serialNumber'];
            }
        }
        if ($result['sjc'] === '') {
            throw new Pbb06Exception('The .p12 file does not contain the CyberSource_SJC_US certificate');
        }
        return $result;
    }

    /** Both keys are stored (encrypted connections need both). */
    public static function isConfigured()
    {
        return self::get('CERT_SIGN') && self::get('CERT_MLE');
    }

    /** @return array|null as returned by readP12() */
    public static function get($configKey)
    {
        $data = json_decode((string)base64_decode((string)Pbb06Config::get($configKey, '')), true);
        return is_array($data) && !empty($data['key']) ? $data : null;
    }

    public static function save($configKey, array $data)
    {
        return Pbb06Config::set($configKey, base64_encode(json_encode($data)));
    }

    /** Request body as sent: {"encryptedRequest": JWE} */
    public static function encryptBody($body)
    {
        $sign = self::get('CERT_SIGN');
        return json_encode(array('encryptedRequest' => Pbb06Jwe::encrypt($body, $sign['sjc'], $sign['sjc_id'])));
    }

    /**
     * @return string plain response; unencrypted ones (e.g. authentication errors) are returned as they are
     * @throws Pbb06Exception
     */
    public static function decryptBody($body)
    {
        $json = json_decode((string)$body, true);
        if (!is_array($json) || !isset($json['encryptedResponse'])) {
            return $body;
        }
        $mle = self::get('CERT_MLE');
        $decrypted = Pbb06Jwe::decrypt($json['encryptedResponse'], $mle['key']);
        return $decrypted['plaintext'];
    }

    /**
     * @param string $body exactly as sent
     * @return array list of "Name: value" header lines
     * @throws Pbb06Exception
     */
    public static function buildHeaders($method, $host, $path, $body, $merchantId, $now = null)
    {
        $sign = self::get('CERT_SIGN');
        $mle = self::get('CERT_MLE');
        $now = $now === null ? time() : $now;
        $claims = array(
            'iat' => $now,
            'exp' => $now + self::TOKEN_SECONDS,
            'iss' => $sign['mid'],
            'jti' => self::uuid(),
            'request-host' => $host,
            'request-method' => strtolower($method),
            'request-resource-path' => $path,
            'v-c-jwt-version' => '2',
            'v-c-merchant-id' => $merchantId,
            'v-c-response-mle-kid' => $mle['key_id'],
            'v-c-response-mle-algo' => 'rsa-oaep-256',
        );
        if ($body !== '') {
            $claims['digest'] = base64_encode(hash('sha256', $body, true));
            $claims['digestAlgorithm'] = 'SHA-256';
        }
        $signed = Pbb06Jwt::b64urlEncode(json_encode(array('alg' => 'RS256', 'typ' => 'JWT', 'kid' => $sign['key_id'])))
            .'.'.Pbb06Jwt::b64urlEncode(json_encode($claims));
        $signature = '';
        if (!openssl_sign($signed, $signature, $sign['key'], OPENSSL_ALGO_SHA256)) {
            throw new Pbb06Exception('Request could not be signed');
        }
        return array('Authorization: Bearer '.$signed.'.'.Pbb06Jwt::b64urlEncode($signature));
    }

    protected static function uuid()
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
