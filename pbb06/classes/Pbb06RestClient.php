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

class Pbb06Exception extends Exception
{
}

/** A payment request may have been processed but its answer is not known. */
class Pbb06PaymentUnresolvedException extends Pbb06Exception
{
}

/** No usable answer from the gateway (timeout, connection lost). */
class Pbb06TransportException extends Pbb06Exception
{
}

/**
 * Minimal cURL client for the CyberSource REST API (no Composer dependency).
 */
class Pbb06RestClient
{
    const TIMEOUT = 30;

    // /risk/ refuses application/json (404) and /tss/ refuses hal+json (406); both take this
    const ACCEPT = '*/*';

    /** @var string */
    protected $host;
    /** @var array */
    protected $credentials;

    public function __construct($host = null, array $credentials = null)
    {
        $this->host = $host ? $host : Pbb06Config::getApiHost();
        $this->credentials = $credentials ? $credentials : Pbb06Config::getCredentials();
    }

    /**
     * Signed request.
     * @param string $method
     * @param string $path
     * @param array|null $payload encoded as JSON
     * @param string $accept
     * @return array status, body, json, correlation_id
     * @throws Pbb06Exception on transport errors
     */
    public function request($method, $path, $payload = null, $accept = self::ACCEPT)
    {
        $body = $payload === null ? '' : json_encode($payload);
        $useCertificate = Pbb06RestCertificate::isConfigured();
        if ($useCertificate) {
            // Transaction Search refuses encrypted requests (its responses may be encrypted)
            if ($body !== '' && strpos($path, '/tss/') !== 0) {
                $body = Pbb06RestCertificate::encryptBody($body);
            }
            $headers = Pbb06RestCertificate::buildHeaders($method, $this->host, $path, $body, $this->credentials['merchant_id']);
        } else {
            $headers = Pbb06HttpSignature::buildHeaders($method, $this->host, $path, $body, $this->credentials);
        }
        $headers[] = 'Accept: '.$accept;
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json;charset=utf-8';
        }
        return $this->send($method, $path, $body, $headers, $useCertificate);
    }

    /**
     * Unsigned GET (public endpoints such as /flex/v2/public-keys/{kid}).
     */
    public function getPublic($path)
    {
        return $this->send('GET', $path, '', array('Accept: application/json'));
    }

    protected function send($method, $path, $body, array $headers, $decrypt = false)
    {
        if (!function_exists('curl_init')) {
            throw new Pbb06Exception('cURL extension is not available');
        }
        $correlationId = '';
        $ch = curl_init('https://'.$this->host.$path);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, Tools::strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $line) use (&$correlationId) {
            if (stripos($line, 'v-c-correlation-id:') === 0) {
                $correlationId = trim(substr($line, 19));
            }
            return strlen($line); // must be the byte count
        });
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            Pbb06Logger::error('HTTP '.$method.' '.$path.' transport error: '.$error);
            throw new Pbb06TransportException('Could not reach the payment gateway');
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($decrypt) {
            try {
                $response = Pbb06RestCertificate::decryptBody($response);
            } catch (Pbb06Exception $e) {
                // The gateway did answer: callers must not treat this as "not processed"
                Pbb06Logger::error('HTTP '.$method.' '.$path.' answer '.$status.' could not be decrypted: '.$e->getMessage());
                throw new Pbb06TransportException('The gateway answer could not be decrypted');
            }
        }
        $json = json_decode($response, true);
        $result = array(
            'status' => $status,
            'body' => $response,
            'json' => is_array($json) ? $json : null,
            'correlation_id' => $correlationId,
        );

        if ($status >= 400) {
            Pbb06Logger::error(
                'HTTP '.$method.' '.$path.' returned '.$status
                .' correlation='.$correlationId.' '.self::describeError($result['json'])
            );
        }
        return $result;
    }

    /**
     * Short, secret-free description of a CyberSource error body.
     */
    public static function describeError($json)
    {
        if (!is_array($json)) {
            return '';
        }
        $parts = array();
        foreach (array('status', 'reason', 'message') as $key) {
            if (isset($json[$key]) && is_scalar($json[$key])) {
                $parts[] = $key.'='.$json[$key];
            }
        }
        if (isset($json['errorInformation']) && is_array($json['errorInformation'])) {
            foreach (array('reason', 'message') as $key) {
                if (isset($json['errorInformation'][$key]) && is_scalar($json['errorInformation'][$key])) {
                    $parts[] = 'error.'.$key.'='.$json['errorInformation'][$key];
                }
            }
        }
        if (isset($json['details']) && is_array($json['details'])) {
            foreach ($json['details'] as $detail) {
                if (is_array($detail) && isset($detail['field'])) {
                    $parts[] = 'field='.$detail['field'].(isset($detail['reason']) ? ':'.$detail['reason'] : '');
                }
            }
        }
        return implode(' ', $parts);
    }
}
