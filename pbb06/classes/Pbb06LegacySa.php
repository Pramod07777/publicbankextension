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
 * Legacy CyberSource Secure Acceptance (hosted page) - rollback only.
 *
 * REMOVE-AFTER-GO-LIVE: once Unified Checkout is live and stable, delete this file,
 * controllers/front/payment.php, views/templates/hook/pbb06_payment_execution.tpl,
 * the legacy branch of pbb06::hookPaymentOptions(), the legacy block of the admin form
 * and Pbb06Config::isLegacyEnabled(). controllers/front/validation.php can then be deleted too.
 */
class Pbb06LegacySa
{
    const SIGNED_FIELDS = 'access_key,profile_id,transaction_uuid,signed_field_names,unsigned_field_names,signed_date_time,locale,transaction_type,reference_number,amount,currency';
    const UNSIGNED_FIELDS = 'bill_to_address_line1,bill_to_address_city,bill_to_address_country,bill_to_email,bill_to_surname,bill_to_forename';

    public static function getUrl()
    {
        return Pbb06Config::isTest()
            ? 'https://testsecureacceptance.cybersource.com/pay'
            : 'https://secureacceptance.cybersource.com/pay';
    }

    /**
     * Template variables for pbb06_payment_execution.tpl (no secret key).
     */
    public static function buildTemplateVars(Cart $cart)
    {
        $referenceNo = Pbb06OrderService::reference($cart->id);
        $amount = $cart->getOrderTotal(true, Cart::BOTH);
        $amount = str_pad($amount, 12, '0', STR_PAD_LEFT);
        $date = gmdate("Y-m-d\TH:i:s\Z");

        $params = array(
            'access_key' => Pbb06Config::get('ACCESS_KEY', ''),
            'profile_id' => Pbb06Config::get('PROFILE_ID', ''),
            'transaction_uuid' => $referenceNo,
            'signed_field_names' => self::SIGNED_FIELDS,
            'unsigned_field_names' => self::UNSIGNED_FIELDS,
            'signed_date_time' => $date,
            'locale' => 'en',
            'transaction_type' => 'sale',
            'reference_number' => $referenceNo,
            'amount' => $amount,
            'currency' => 'MYR',
        );

        $customer = new Customer((int)$cart->id_customer);
        $address = new Address((int)$cart->id_address_invoice);

        return array(
            'action' => self::getUrl(),
            'amount' => $amount,
            'pbb06_access_key' => $params['access_key'],
            'pbb06_profile_id' => $params['profile_id'],
            'reference_no' => $referenceNo,
            'date' => $date,
            'bill_address1' => Tools::substr((string)$address->address1, 0, 50),
            'bill_city' => Tools::substr((string)$address->city, 0, 20),
            'bill_country' => $address->country,
            'customer_email' => $customer->email,
            'customer_lastname' => $customer->lastname,
            'customer_firstname' => $customer->firstname,
            'signature' => self::sign($params),
            'transaction_type' => $params['transaction_type'],
            'locale' => $params['locale'],
            'unsigned_field_names' => $params['unsigned_field_names'],
            'signed_field_names' => $params['signed_field_names'],
        );
    }

    public static function sign(array $params)
    {
        $dataToSign = array();
        foreach (explode(',', $params['signed_field_names']) as $field) {
            $dataToSign[] = $field.'='.(isset($params[$field]) ? $params[$field] : '');
        }
        return base64_encode(hash_hmac('sha256', implode(',', $dataToSign), (string)Pbb06Config::get('SECRET_KEY', ''), true));
    }

    /**
     * Verifies the signature Secure Acceptance puts on its response POST.
     * (The old validation controller did not do this.)
     */
    public static function verifyResponse(array $post)
    {
        if (empty($post['signed_field_names']) || empty($post['signature']) || !Pbb06Config::get('SECRET_KEY')) {
            return false;
        }
        $expected = self::sign($post);
        return hash_equals($expected, (string)$post['signature']);
    }

    /**
     * Maps a verified SA response to the normalised result format.
     */
    public static function normalizeResponse(array $post)
    {
        $reasonCode = isset($post['reason_code']) ? (string)$post['reason_code'] : '';
        $decision = isset($post['decision']) ? Tools::strtoupper((string)$post['decision']) : '';
        if (in_array($reasonCode, array('100', '110'))) {
            $outcome = Pbb06UnifiedCheckout::OUTCOME_APPROVED;
        } elseif ($decision === 'REVIEW' || $reasonCode === '480') {
            $outcome = Pbb06UnifiedCheckout::OUTCOME_PENDING;
        } elseif ($decision === 'CANCEL') {
            $outcome = Pbb06UnifiedCheckout::OUTCOME_CANCELLED;
        } else {
            $outcome = Pbb06UnifiedCheckout::OUTCOME_DECLINED;
        }
        $amount = isset($post['req_amount']) ? (float)$post['req_amount'] : null;
        if (isset($post['auth_amount']) && is_numeric($post['auth_amount'])) {
            $amount = (float)$post['auth_amount'];
        }
        return array(
            'outcome' => $outcome,
            'raw_status' => trim($decision.' '.$reasonCode),
            'id' => isset($post['transaction_id']) && preg_match('/^[A-Za-z0-9]{6,40}$/', $post['transaction_id']) ? $post['transaction_id'] : null,
            'reference' => isset($post['req_reference_number']) ? (string)$post['req_reference_number'] : null,
            'amount' => $amount,
            'currency' => isset($post['req_currency']) ? Tools::strtoupper((string)$post['req_currency']) : null,
            'reason' => isset($post['message']) ? (string)$post['message'] : '',
        );
    }
}
