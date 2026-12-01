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
 * CyberSource webhook signature check and notification log.
 *
 * Header:  v-c-signature: t=<timestamp>;keyId=<keyId>;sig=<base64 HMAC-SHA256>
 * Signed:  <timestamp> + "." + <raw body>
 * Key:     base64-decoded digital signature key (created with POST /kms/egress/v2/keys-sym)
 */
class Pbb06Webhook
{
    const TOLERANCE = 3600; // seconds

    /**
     * @param string $rawBody
     * @param string $header value of v-c-signature
     * @param string $expectedKeyId
     * @param string $keyB64
     * @param int|null $now
     * @return bool
     */
    public static function verifySignature($rawBody, $header, $expectedKeyId, $keyB64, $now = null)
    {
        if (!$header || !$keyB64) {
            return false;
        }
        $parts = array();
        foreach (preg_split('/[;\s]+/', trim($header)) as $piece) {
            $pos = strpos($piece, '=');
            if ($pos !== false) {
                $parts[strtolower(substr($piece, 0, $pos))] = substr($piece, $pos + 1);
            }
        }
        if (!isset($parts['t'], $parts['sig'])) {
            return false;
        }
        if ($expectedKeyId && (!isset($parts['keyid']) || $parts['keyid'] !== $expectedKeyId)) {
            return false;
        }
        $timestamp = (int)$parts['t'];
        // CyberSource timestamps may be in milliseconds
        if ($timestamp > 100000000000) {
            $timestamp = (int)floor($timestamp / 1000);
        }
        $now = $now === null ? time() : $now;
        if (abs($now - $timestamp) > self::TOLERANCE) {
            return false;
        }
        $key = base64_decode($keyB64, true);
        $sig = base64_decode($parts['sig'], true);
        if ($key === false || $sig === false) {
            return false;
        }
        $expected = hash_hmac('sha256', $parts['t'].'.'.$rawBody, $key, true);
        return hash_equals($expected, $sig);
    }

    public static function getTableName()
    {
        return _DB_PREFIX_.Pbb06Config::MODULE_NAME.'_webhook_log';
    }

    /**
     * Logs every notification (summary only, no card data).
     */
    public static function log(array $row)
    {
        $fields = array(
            'notification_id' => '', 'event_type' => '', 'reference' => '', 'transaction_id' => '',
            'status' => '', 'signature_valid' => 0, 'result' => '', 'payload_sha256' => '',
        );
        $row = array_merge($fields, array_intersect_key($row, $fields));
        $values = array();
        foreach ($row as $key => $value) {
            $values[$key] = $key === 'signature_valid' ? (int)$value : pSQL(Tools::substr((string)$value, 0, 255));
        }
        $values['date_add'] = date('Y-m-d H:i:s');
        Db::getInstance()->insert(Pbb06Config::MODULE_NAME.'_webhook_log', $values);
    }
}
