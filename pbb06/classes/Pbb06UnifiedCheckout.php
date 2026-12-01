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
 * CyberSource Unified Checkout: sessions (capture context), server-side payment,
 * transaction lookup and result normalisation.
 */
class Pbb06UnifiedCheckout
{
    const OUTCOME_APPROVED = 'approved';
    const OUTCOME_PENDING = 'pending';
    const OUTCOME_DECLINED = 'declined';
    const OUTCOME_CANCELLED = 'cancelled';
    const OUTCOME_ERROR = 'error';

    /** @var Pbb06RestClient */
    protected $client;

    public function __construct(Pbb06RestClient $client = null)
    {
        $this->client = $client ? $client : new Pbb06RestClient();
    }

    /**
     * Creates a Unified Checkout session for the cart and verifies the returned JWT.
     * @return array captureContext, clientLibrary, clientLibraryIntegrity, autoProcessing
     * @throws Pbb06Exception
     */
    public function createSession(Cart $cart)
    {
        $reference = Pbb06OrderService::reference($cart->id);
        $amount = Pbb06OrderService::formatAmount($cart->getOrderTotal(true, Cart::BOTH));

        $body = array(
            'targetOrigins' => array(self::getShopOrigin()),
            'allowedCardNetworks' => array('VISA', 'MASTERCARD'),
            'allowedPaymentTypes' => array('PANENTRY'),
            'country' => 'MY',
            'locale' => 'en_GB', // en_MY is not a supported UC locale (only ms_MY for Malaysia)
            'captureMandate' => array(
                'billingType' => 'NONE',
                'requestEmail' => false,
                'requestPhone' => false,
                'requestShipping' => false,
                'showAcceptedNetworkIcons' => true,
            ),
            'data' => array(
                'clientReferenceInformation' => array('code' => $reference),
                'orderInformation' => array(
                    'amountDetails' => array(
                        'totalAmount' => $amount,
                        'currency' => Pbb06Config::CURRENCY,
                    ),
                    'billTo' => self::buildBillTo($cart),
                ),
            ),
        );

        $clientVersion = Pbb06Config::get('UC_CLIENT_VERSION', '');
        if ($clientVersion !== '') {
            $body['clientVersion'] = $clientVersion;
        }

        if (Pbb06Config::isAutoProcessing()) {
            $body['completeMandate'] = array(
                'type' => Pbb06Config::isSale() ? 'CAPTURE' : 'AUTH',
                'decisionManager' => Pbb06Config::useDecisionManager(),
                'consumerAuthentication' => Pbb06Config::use3ds() ? '3DS' : 'NONE',
            );
        }

        // Instalment plan (months + split) in the session request
        if (Pbb06Config::getInstalmentTarget() === Pbb06Config::INSTALMENT_SESSIONS) {
            $body['data'] = array_replace_recursive($body['data'], self::requireInstalmentFragment($amount));
        }

        $response = $this->client->request('POST', Pbb06Config::getSessionsPath(), $body, 'application/jwt, application/json');
        if ($response['status'] < 200 || $response['status'] > 299) {
            throw new Pbb06Exception('Session request failed with HTTP '.$response['status']);
        }

        $jwt = trim($response['body']);
        if (!Pbb06Jwt::looksLikeJwt($jwt)) {
            $jwt = is_array($response['json']) ? self::findJwtString($response['json']) : null;
        }
        if (!$jwt) {
            throw new Pbb06Exception('Session response did not contain a capture context');
        }

        $payload = Pbb06Jwt::verify($jwt);
        $clientLibrary = self::findValue($payload, 'clientLibrary');
        $integrity = self::findValue($payload, 'clientLibraryIntegrity');
        if (!is_string($clientLibrary) || !self::isTrustedLibraryUrl($clientLibrary)) {
            throw new Pbb06Exception('Capture context has no trusted clientLibrary URL');
        }

        Pbb06Logger::info(
            'Session created for '.$reference.' amount='.$amount.' plan='.Pbb06Config::PLAN_MONTHS.'m'
            .' plan_sent_in='.(Pbb06Config::getInstalmentTarget() ?: 'merchant-id').' correlation='.$response['correlation_id'],
            $cart->id
        );

        return array(
            'captureContext' => $jwt,
            'clientLibrary' => $clientLibrary,
            'clientLibraryIntegrity' => is_string($integrity) ? $integrity : '',
            'autoProcessing' => Pbb06Config::isAutoProcessing(),
        );
    }

    /**
     * Server-side processing mode: authorise (and capture) with the transient token
     * returned by checkout.mount() when autoProcessing is false.
     * The token itself is validated by CyberSource; the decision is taken on the
     * signed server-to-server response, never on browser data.
     * @return array normalised result
     * @throws Pbb06Exception
     */
    public function payWithTransientToken($transientToken, Cart $cart)
    {
        $token = Pbb06Jwt::decode($transientToken); // structure + expiry sanity check only
        if (isset($token['payload']['exp']) && (int)$token['payload']['exp'] + Pbb06Jwt::LEEWAY < time()) {
            throw new Pbb06Exception('Transient token has expired');
        }

        $reference = Pbb06OrderService::reference($cart->id);
        $amount = Pbb06OrderService::formatAmount($cart->getOrderTotal(true, Cart::BOTH));
        $body = array(
            'clientReferenceInformation' => array('code' => $reference),
            'processingInformation' => array(
                'capture' => Pbb06Config::isSale(),
            ),
            'tokenInformation' => array('transientTokenJwt' => trim($transientToken)),
            'orderInformation' => array(
                'amountDetails' => array(
                    'totalAmount' => $amount,
                    'currency' => Pbb06Config::CURRENCY,
                ),
                'billTo' => self::buildBillTo($cart),
            ),
        );
        if (!Pbb06Config::useDecisionManager()) {
            $body['processingInformation']['actionList'] = array('DECISION_SKIP');
        }
        // Instalment plan (months + split) in the payment request
        if (Pbb06Config::getInstalmentTarget() === Pbb06Config::INSTALMENT_PAYMENTS) {
            $body = array_replace_recursive($body, self::requireInstalmentFragment($amount));
        }

        $response = $this->client->request('POST', '/pts/v2/payments', $body);
        if (!is_array($response['json'])) {
            throw new Pbb06Exception('Payment response was not JSON (HTTP '.$response['status'].')');
        }
        $result = self::normalize($response['json']);
        Pbb06Logger::info(
            'Payment '.$reference.' HTTP '.$response['status'].' status='.$result['raw_status']
            .' id='.$result['id'].' correlation='.$response['correlation_id'],
            $cart->id
        );
        return $result;
    }

    /**
     * Fail closed: when the plan must be sent but cannot be built, no payment is attempted,
     * so the customer is never charged the full amount as a one-off sale by mistake.
     * @throws Pbb06Exception
     */
    protected static function requireInstalmentFragment($amount)
    {
        $fragment = Pbb06Config::getInstalmentFragment($amount);
        if (!$fragment) {
            throw new Pbb06Exception('Instalment plan must be sent to the bank but the Instalment JSON setting is empty or invalid');
        }
        return $fragment;
    }

    /**
     * Authoritative lookup via the Transaction Details API.
     * @return array|null normalised result
     */
    public function getTransaction($transactionId)
    {
        if (!preg_match('/^[A-Za-z0-9]{6,40}$/', (string)$transactionId)) {
            return null;
        }
        try {
            $response = $this->client->request('GET', '/tss/v2/transactions/'.$transactionId);
        } catch (Pbb06Exception $e) {
            return null;
        }
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            return null;
        }
        return self::normalize($response['json']);
    }

    /**
     * Reduces any CyberSource result shape (payment response, Unified Checkout result,
     * webhook payload, transaction details) to the fields the order logic needs.
     * Only call this on data that is already trusted (verified JWT, signed webhook, REST response).
     * @return array outcome, raw_status, id, reference, amount, currency, reason
     */
    public static function normalize(array $data)
    {
        $data = self::expand($data);

        $status = self::firstScalar($data, array(
            'transactionResult.status', 'completeResponse.status', 'details.status', 'status', 'outcome',
        ), 'status');
        $reasonCode = null;
        $application = self::findValue($data, 'applicationInformation');
        if (is_array($application) && isset($application['reasonCode'])) {
            $reasonCode = (string)$application['reasonCode'];
        }

        $id = self::firstScalar($data, array(
            'transactionResult.id', 'completeResponse.id', 'details.id', 'id',
        ), null);
        if ($id !== null && !preg_match('/^[A-Za-z0-9]{6,40}$/', $id)) {
            $id = null;
        }
        if ($id === null) {
            // Notifications may nest the id deeper (e.g. payload.data.id): accept numeric
            // CyberSource transaction ids only, so webhook/notification UUIDs are never picked.
            $id = self::findTransactionId($data);
        }

        $reference = null;
        $clientRef = self::findValue($data, 'clientReferenceInformation');
        if (is_array($clientRef) && isset($clientRef['code'])) {
            $reference = (string)$clientRef['code'];
        }

        $amount = null;
        $currency = null;
        $amountDetails = self::findValue($data, 'amountDetails');
        if (is_array($amountDetails)) {
            foreach (array('totalAmount', 'authorizedAmount') as $key) {
                if (isset($amountDetails[$key]) && is_numeric($amountDetails[$key])) {
                    $amount = (float)$amountDetails[$key];
                    break;
                }
            }
            if (isset($amountDetails['currency'])) {
                $currency = Tools::strtoupper((string)$amountDetails['currency']);
            }
        }

        $reason = '';
        $errorInformation = self::findValue($data, 'errorInformation');
        if (is_array($errorInformation) && isset($errorInformation['reason'])) {
            $reason = (string)$errorInformation['reason'];
        } elseif (is_array($application) && isset($application['rMessage'])) {
            $reason = (string)$application['rMessage'];
        }

        return array(
            'outcome' => self::mapOutcome($status, $reasonCode),
            'raw_status' => $status !== null ? $status : ($reasonCode !== null ? 'reasonCode '.$reasonCode : ''),
            'id' => $id,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $currency,
            'reason' => $reason,
        );
    }

    public static function mapOutcome($status, $reasonCode = null)
    {
        $status = Tools::strtoupper((string)$status);
        if (in_array($status, array('AUTHORIZED', 'TRANSMITTED', 'COMPLETED', 'CAPTURED', 'SETTLED', 'ACCEPT'))) {
            return self::OUTCOME_APPROVED;
        }
        if (in_array($status, array('AUTHORIZED_PENDING_REVIEW', 'PENDING_REVIEW', 'PENDING', 'PENDING_AUTHENTICATION', 'REVIEW'))) {
            return self::OUTCOME_PENDING;
        }
        if (in_array($status, array('DECLINED', 'AUTHORIZED_RISK_DECLINED', 'REJECTED', 'FAILED', 'DECLINE'))) {
            return self::OUTCOME_DECLINED;
        }
        if (in_array($status, array('CANCEL', 'CANCELED', 'CANCELLED'))) {
            return self::OUTCOME_CANCELLED;
        }
        if ($status === '' && $reasonCode !== null) {
            if (in_array($reasonCode, array('100', '110'))) {
                return self::OUTCOME_APPROVED;
            }
            if ($reasonCode === '480') {
                return self::OUTCOME_PENDING;
            }
            return self::OUTCOME_DECLINED;
        }
        return self::OUTCOME_ERROR;
    }

    /**
     * Shop origin for targetOrigins (scheme + host, no path). Must be https.
     */
    public static function getShopOrigin()
    {
        return rtrim(Tools::getShopDomainSsl(true), '/');
    }

    protected static function isTrustedLibraryUrl($url)
    {
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host']) || $parts['scheme'] !== 'https') {
            return false;
        }
        $host = Tools::strtolower($parts['host']);
        return $host === 'cybersource.com' || Tools::substr($host, -16) === '.cybersource.com'
            || $host === 'visaacceptance.com' || Tools::substr($host, -19) === '.visaacceptance.com';
    }

    protected static function buildBillTo(Cart $cart)
    {
        $customer = new Customer((int)$cart->id_customer);
        $address = new Address((int)$cart->id_address_invoice);
        $billTo = array(
            'firstName' => Tools::substr((string)$customer->firstname, 0, 60),
            'lastName' => Tools::substr((string)$customer->lastname, 0, 60),
            'email' => Tools::substr((string)$customer->email, 0, 255),
        );
        if (Validate::isLoadedObject($address)) {
            $billTo['address1'] = Tools::substr((string)$address->address1, 0, 60);
            if (!empty($address->address2)) {
                $billTo['address2'] = Tools::substr((string)$address->address2, 0, 60);
            }
            $billTo['locality'] = Tools::substr((string)$address->city, 0, 50);
            $billTo['postalCode'] = Tools::substr((string)$address->postcode, 0, 10);
            $billTo['country'] = Country::getIsoById((int)$address->id_country);
            $phone = $address->phone_mobile ? $address->phone_mobile : $address->phone;
            if ($phone) {
                $billTo['phoneNumber'] = Tools::substr(preg_replace('/[^0-9+]/', '', $phone), 0, 15);
            }
        }
        return $billTo;
    }

    /**
     * Turns JSON strings and nested JWT strings into arrays (payload only; the
     * container they come from must already be verified).
     */
    protected static function expand($data, $depth = 0)
    {
        if ($depth > 6 || !is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                    $decoded = json_decode($trimmed, true);
                    if (is_array($decoded)) {
                        $data[$key] = self::expand($decoded, $depth + 1);
                    }
                } elseif (Pbb06Jwt::looksLikeJwt($trimmed)) {
                    try {
                        $token = Pbb06Jwt::decode($trimmed);
                        $data[$key] = self::expand($token['payload'], $depth + 1);
                    } catch (Pbb06Exception $e) {
                        // leave as is
                    }
                }
            } elseif (is_array($value)) {
                $data[$key] = self::expand($value, $depth + 1);
            }
        }
        return $data;
    }

    protected static function getPath(array $data, $path)
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }
        return $data;
    }

    /**
     * First scalar found at one of the explicit paths, else (optionally) the shallowest
     * occurrence of $fallbackKey anywhere.
     */
    protected static function firstScalar(array $data, array $paths, $fallbackKey)
    {
        foreach ($paths as $path) {
            $value = self::getPath($data, $path);
            if (is_scalar($value) && $value !== '') {
                return (string)$value;
            }
        }
        if ($fallbackKey !== null) {
            $value = self::findValue($data, $fallbackKey);
            if (is_scalar($value) && $value !== '') {
                return (string)$value;
            }
        }
        return null;
    }

    /**
     * Breadth-first search for a key; returns the shallowest match.
     */
    public static function findValue(array $data, $key)
    {
        $queue = array($data);
        while ($queue) {
            $node = array_shift($queue);
            if (array_key_exists($key, $node)) {
                return $node[$key];
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $queue[] = $value;
                }
            }
        }
        return null;
    }

    protected static function findTransactionId(array $data)
    {
        $queue = array($data);
        while ($queue) {
            $node = array_shift($queue);
            if (isset($node['id']) && is_scalar($node['id']) && preg_match('/^\d{15,26}$/', (string)$node['id'])) {
                return (string)$node['id'];
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $queue[] = $value;
                }
            }
        }
        return null;
    }

    protected static function findJwtString(array $data)
    {
        foreach ($data as $value) {
            if (Pbb06Jwt::looksLikeJwt($value)) {
                return trim($value);
            }
            if (is_array($value)) {
                $found = self::findJwtString($value);
                if ($found) {
                    return $found;
                }
            }
        }
        return null;
    }
}
