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
 * CyberSource REST "HTTP Signature" authentication.
 * See "Set Up an HTTP Signature Message" in the Getting Started with REST Developer Guide.
 *
 * Signed headers: host date (request-target) [digest] v-c-merchant-id
 * signature = base64( HMAC-SHA256( base64_decode(sharedSecret), signingString ) )
 */
class Pbb06HttpSignature
{
    /**
     * @param string $method GET|POST|...
     * @param string $host e.g. apitest.cybersource.com
     * @param string $path request target incl. query string, e.g. /uc/v1/sessions
     * @param string $body raw JSON body ('' for GET)
     * @param array $credentials merchant_id, key_id, secret
     * @param string|null $date RFC 7231 date, injectable for tests
     * @return array list of "Name: value" header lines
     */
    public static function buildHeaders($method, $host, $path, $body, array $credentials, $date = null)
    {
        $method = strtolower($method);
        if ($date === null) {
            $date = gmdate('D, d M Y H:i:s').' GMT';
        }

        $signed = array(
            'host' => $host,
            'date' => $date,
            '(request-target)' => $method.' '.$path,
        );
        if (in_array($method, array('post', 'put', 'patch'))) {
            $signed['digest'] = self::digest($body);
        }
        $signed['v-c-merchant-id'] = $credentials['merchant_id'];

        $lines = array();
        foreach ($signed as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $signature = base64_encode(
            hash_hmac('sha256', implode("\n", $lines), base64_decode($credentials['secret']), true)
        );

        $headers = array(
            'Host: '.$host,
            'Date: '.$date,
            'v-c-merchant-id: '.$credentials['merchant_id'],
            'Signature: keyid="'.$credentials['key_id'].'", algorithm="HmacSHA256", headers="'
                .implode(' ', array_keys($signed)).'", signature="'.$signature.'"',
        );
        if (isset($signed['digest'])) {
            $headers[] = 'Digest: '.$signed['digest'];
        }
        return $headers;
    }

    public static function digest($body)
    {
        return 'SHA-256='.base64_encode(hash('sha256', (string)$body, true));
    }
}
