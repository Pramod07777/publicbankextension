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
 * Single place for every setting the module uses.
 *
 * COPYING TO pbb / pbb12 / pbb18: rename every "Pbb06" class prefix to the target module
 * (PHP classes are global, two modules cannot both declare Pbb06Config), then change
 * MODULE_NAME, PREFIX and PLAN_MONTHS below. Nothing else in classes/ is module specific.
 */
class Pbb06Config
{
    const MODULE_NAME = 'pbb06';
    const PREFIX = 'pbb06_';
    const PLAN_MONTHS = 6;

    const CURRENCY = 'MYR';
    const DEFAULT_MIN_AMOUNT = '500.00'; // MYR, PBB Dec 2026: minimum for instalment plans
    const HOST_TEST = 'apitest.cybersource.com';
    const HOST_LIVE = 'api.cybersource.com';
    const DEFAULT_SESSIONS_PATH = '/uc/v1/sessions';

    const PROCESSING_AUTO = 'auto';
    const PROCESSING_SERVER = 'server';

    // How the instalment plan reaches the bank
    const INSTALMENT_AUTO = 'auto';         // with the request of the active processing mode (default)
    const INSTALMENT_NONE = 'none';         // nothing sent: plan identified by the merchant ID only
    const INSTALMENT_SESSIONS = 'sessions'; // always in the Unified Checkout session request
    const INSTALMENT_PAYMENTS = 'payments'; // always in the server-side Payments API request

    /**
     * Default plan data sent to the bank. Placeholders are filled from Pbb06Instalment.
     * Field names follow the CyberSource REST installmentInformation object; the bank must
     * confirm which of them its processor uses (edit in the module settings).
     */
    const DEFAULT_INSTALMENT_JSON = '{"installmentInformation":{"totalCount":"{months}","amount":"{instalment_amount}","totalAmount":"{total_amount}"}}';

    /**
     * Configuration keys (without prefix) that this module owns.
     * Legacy Secure Acceptance keys are kept so the rollback toggle keeps working.
     * @return array
     */
    public static function getAllKeys()
    {
        return array(
            // Unified Checkout
            'UC_MERCHANT_ID', 'UC_KEY_ID', 'UC_SECRET', 'CERT_SIGN', 'CERT_MLE',
            'UC_SESSIONS_PATH', 'UC_CLIENT_VERSION', 'UC_PROCESSING', 'UC_CAPTURE',
            'UC_3DS', 'UC_DM', 'UC_INSTALMENT_MODE', 'UC_INSTALMENT_JSON', 'UC_MIN_AMOUNT', 'UC_DECLINE_ORDER',
            'WH_KEY_ID', 'WH_KEY', 'WH_MLE_KEY',
            'OS_PENDING', 'JWK_CACHE',
            // shared test/live switch (existing key, 'on' = test)
            'TEST',
            // legacy Secure Acceptance - REMOVE-AFTER-GO-LIVE
            'LEGACY_SA', 'KEY_NAME', 'ACCESS_KEY', 'SECRET_KEY', 'PROFILE_ID',
        );
    }

    public static function get($key, $default = null)
    {
        $value = Configuration::get(self::PREFIX.$key);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }
        return $value;
    }

    public static function set($key, $value)
    {
        return Configuration::updateValue(self::PREFIX.$key, $value);
    }

    public static function delete($key)
    {
        return Configuration::deleteByName(self::PREFIX.$key);
    }

    public static function isTest()
    {
        return self::get('TEST') == 'on';
    }

    public static function getEnvironment()
    {
        return self::isTest() ? 'test' : 'live';
    }

    public static function getApiHost()
    {
        return self::isTest() ? self::HOST_TEST : self::HOST_LIVE;
    }

    public static function getSessionsPath()
    {
        return self::get('UC_SESSIONS_PATH', self::DEFAULT_SESSIONS_PATH);
    }

    /**
     * REST credentials used for HTTP Signature authentication.
     * @return array merchant_id, key_id, secret (base64 shared secret)
     */
    public static function getCredentials()
    {
        return array(
            'merchant_id' => (string)self::get('UC_MERCHANT_ID', ''),
            'key_id' => (string)self::get('UC_KEY_ID', ''),
            'secret' => (string)self::get('UC_SECRET', ''),
        );
    }

    public static function hasUcCredentials()
    {
        $c = self::getCredentials();
        if ($c['merchant_id'] === '') {
            return false;
        }
        return Pbb06RestCertificate::isConfigured() || ($c['key_id'] !== '' && $c['secret'] !== '');
    }

    public static function isAutoProcessing()
    {
        return self::get('UC_PROCESSING', self::PROCESSING_AUTO) !== self::PROCESSING_SERVER;
    }

    /** true = sale (authorise + capture), false = authorise only */
    public static function isSale()
    {
        return self::get('UC_CAPTURE', 'sale') !== 'auth';
    }

    public static function use3ds()
    {
        return (bool)self::get('UC_3DS', 1);
    }

    public static function useDecisionManager()
    {
        return (bool)self::get('UC_DM', 0);
    }

    public static function getInstalmentMode()
    {
        return self::get('UC_INSTALMENT_MODE', self::INSTALMENT_AUTO);
    }

    /**
     * Which request carries the plan for the current settings.
     * @return string|null 'sessions', 'payments' or null (merchant ID only)
     */
    public static function getInstalmentTarget()
    {
        $mode = self::getInstalmentMode();
        if ($mode === self::INSTALMENT_NONE) {
            return null;
        }
        if ($mode === self::INSTALMENT_AUTO) {
            return self::isAutoProcessing() ? self::INSTALMENT_SESSIONS : self::INSTALMENT_PAYMENTS;
        }
        return $mode;
    }

    public static function getInstalmentJson()
    {
        return (string)self::get('UC_INSTALMENT_JSON', self::DEFAULT_INSTALMENT_JSON);
    }

    /**
     * Instalment JSON with placeholders replaced for this order total.
     * @param float $total
     * @return array empty if not configured or invalid
     */
    public static function getInstalmentFragment($total)
    {
        $json = self::getInstalmentJson();
        if ($json === '') {
            return array();
        }
        $replace = array();
        foreach (Pbb06Instalment::placeholders($total) as $placeholder => $value) {
            // values are digits/dots only; trim the quotes json_encode adds
            $replace[$placeholder] = trim(json_encode((string)$value), '"');
        }
        $data = json_decode(strtr($json, $replace), true);
        return is_array($data) ? $data : array();
    }

    /** Smallest order total (MYR) that may be paid by instalments; 0 = no minimum */
    public static function getMinimumAmount()
    {
        return (float)self::get('UC_MIN_AMOUNT', self::DEFAULT_MIN_AMOUNT);
    }

    /** Compared in cents, so that a total equal to the minimum always passes. */
    public static function meetsMinimum($total)
    {
        return (int)round((float)$total * 100) >= (int)round(self::getMinimumAmount() * 100);
    }

    public static function createOrderOnDecline()
    {
        return (bool)self::get('UC_DECLINE_ORDER', 1);
    }

    /**
     * Legacy Secure Acceptance fallback.
     * REMOVE-AFTER-GO-LIVE: delete this method, Pbb06LegacySa, controllers/front/payment.php,
     * the legacy branch in pbb06::hookPaymentOptions() and the legacy block of the admin form.
     */
    public static function isLegacyEnabled()
    {
        return (bool)self::get('LEGACY_SA', 0);
    }

    /**
     * RSA private key (PEM) for decrypting message-level encrypted webhooks.
     * Its certificate is registered with CyberSource via POST /kms/egress/v2/keys-asym.
     */
    public static function getMlePrivateKey()
    {
        return (string)self::get('WH_MLE_KEY', '');
    }

    public static function getPendingStateId()
    {
        return (int)self::get('OS_PENDING', 0);
    }
}
