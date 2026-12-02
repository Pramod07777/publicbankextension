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
    const OUTCOME_AUTH_REQUIRED = 'auth_required'; // 3DS challenge still to be done, no payment made
    const OUTCOME_AUTH_FAILED = 'auth_failed'; // 3DS failed, no payment made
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
            'threeDS' => !Pbb06Config::isAutoProcessing() && Pbb06Config::use3ds(),
        );
    }

    /**
     * Server-side processing mode: authorise (and capture) with the transient token
     * returned by checkout.mount() when autoProcessing is false.
     * The token itself is validated by CyberSource; the decision is taken on the
     * signed server-to-server response, never on browser data.
     * Call through Pbb06ServerPayment, which prevents double payments.
     * @param array $authFields Pbb06PayerAuth::enrolFields() or validateFields(); empty = no 3DS
     * @return array normalised result, plus 'auth' (Pbb06PayerAuth::readResponse())
     * @throws Pbb06PaymentUnresolvedException when the payment may have been made
     * @throws Pbb06Exception when no payment was made
     */
    public function payWithTransientToken($transientToken, Cart $cart, array $authFields = array())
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
        if ($authFields) {
            if (isset($body['processingInformation']['actionList'])) {
                $authFields['processingInformation']['actionList'] = array_merge(
                    $body['processingInformation']['actionList'],
                    $authFields['processingInformation']['actionList']
                );
            }
            $body = array_replace_recursive($body, $authFields);
        }
        // Instalment plan (months + split) in the payment request
        if (Pbb06Config::getInstalmentTarget() === Pbb06Config::INSTALMENT_PAYMENTS) {
            $body = array_replace_recursive($body, self::requireInstalmentFragment($amount));
        }

        try {
            $response = $this->client->request('POST', '/pts/v2/payments', $body);
        } catch (Pbb06TransportException $e) {
            throw new Pbb06PaymentUnresolvedException($e->getMessage());
        }
        if ($response['status'] >= 400 && $response['status'] < 500 && $response['status'] !== 408) {
            throw new Pbb06Exception('Payment request rejected with HTTP '.$response['status']);
        }
        if ($response['status'] < 200 || $response['status'] > 299 || !is_array($response['json'])) {
            throw new Pbb06PaymentUnresolvedException('Payment answer not usable (HTTP '.$response['status'].')');
        }
        $result = self::normalize($response['json']);
        if ($result['reference'] === null) {
            $result['reference'] = $reference; // direct answer to our own request
        }
        $result['auth'] = Pbb06PayerAuth::readResponse($response['json']);
        if ($result['outcome'] === self::OUTCOME_ERROR || $result['reference'] !== $reference) {
            throw new Pbb06PaymentUnresolvedException(
                'Unexpected payment answer: status='.$result['raw_status'].' reference='.$result['reference']
            );
        }
        Pbb06Logger::info(
            'Payment '.$reference.' HTTP '.$response['status'].' status='.$result['raw_status']
            .' id='.$result['id'].($authFields ? ' 3DS '.$result['auth']['summary'] : '')
            .' correlation='.$response['correlation_id'],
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
        $result = self::normalize($response['json']);
        if (is_array(self::getPath($response['json'], 'applicationInformation.applications'))) {
            // The status here is about settlement ("PENDING" for a paid sale): use the authorisation.
            $outcome = self::searchOutcome($response['json']);
            $result['outcome'] = $outcome === null ? self::OUTCOME_ERROR : $outcome;
        }
        return $result;
    }

    /**
     * Finds a card payment by our order reference (Transaction Search API).
     * @param string $reference
     * @param array $ignoreIds transaction ids that are already accounted for
     * @return array|null normalised result; null when the bank has no such payment
     * @throws Pbb06Exception when the bank could not be asked or the answer is unclear
     */
    public function findPayment($reference, array $ignoreIds = array())
    {
        $response = $this->client->request('POST', '/tss/v2/searches', array(
            'save' => false,
            'query' => 'clientReferenceInformation.code:'.$reference,
            'offset' => 0,
            'limit' => 100,
            'sort' => 'submitTimeUtc:desc',
        ));
        $json = $response['json'];
        if ($response['status'] < 200 || $response['status'] > 299 || !is_array($json)) {
            throw new Pbb06Exception('Search returned HTTP '.$response['status']);
        }
        if (!isset($json['_embedded']['transactionSummaries'])) {
            if (isset($json['totalCount']) && (int)$json['totalCount'] === 0) {
                return null;
            }
            throw new Pbb06Exception('Search answer has no transaction list');
        }

        $best = null;
        $rank = array(self::OUTCOME_AUTH_FAILED => 0, self::OUTCOME_DECLINED => 1, self::OUTCOME_ERROR => 2, self::OUTCOME_PENDING => 3, self::OUTCOME_APPROVED => 4);
        foreach ($json['_embedded']['transactionSummaries'] as $summary) {
            $id = isset($summary['id']) ? (string)$summary['id'] : '';
            $code = self::getPath($summary, 'clientReferenceInformation.code');
            $outcome = self::searchOutcome($summary);
            if ($code !== $reference || $outcome === null || in_array($id, $ignoreIds, true)) {
                continue;
            }
            if ($best && $rank[$best['outcome']] >= $rank[$outcome]) {
                continue;
            }
            $amount = self::getPath($summary, 'orderInformation.amountDetails.totalAmount');
            $currency = self::getPath($summary, 'orderInformation.amountDetails.currency');
            $best = array(
                'outcome' => $outcome,
                'raw_status' => 'search reasonCode '.self::getPath($summary, 'applicationInformation.reasonCode'),
                'id' => $id,
                'reference' => $reference,
                'amount' => is_numeric($amount) ? (float)$amount : null,
                'currency' => $currency ? Tools::strtoupper((string)$currency) : null,
                'reason' => '',
            );
        }
        if ($best && $best['outcome'] === self::OUTCOME_ERROR) {
            throw new Pbb06Exception('Transaction '.$best['id'].' has no clear result');
        }
        return $best;
    }

    /**
     * Outcome of a search hit, from its card authorisation (ics_auth).
     * Documented values: rCode 1 = success, 0 = declined, -1 = error.
     * @return string|null null when it is not a card payment (3DS check, settlement, refund...)
     */
    protected static function searchOutcome(array $summary)
    {
        $applications = self::getPath($summary, 'applicationInformation.applications');
        if (!is_array($applications)) {
            return self::OUTCOME_ERROR;
        }
        $overall = self::getPath($summary, 'applicationInformation.reasonCode');
        $isAuthentication = false;
        foreach ($applications as $application) {
            if (isset($application['name']) && strpos((string)$application['name'], 'ics_pa_') === 0) {
                $isAuthentication = true;
            }
        }
        foreach ($applications as $application) {
            if (!isset($application['name']) || $application['name'] !== 'ics_auth') {
                continue;
            }
            $rCode = isset($application['rCode']) ? (string)$application['rCode'] : '';
            $reason = isset($application['reasonCode']) ? (string)$application['reasonCode'] : '';
            if ($reason === '100' || ($reason === '' && $rCode === '1')) {
                // Money is held. Anything else wrong with the request (e.g. fraud screen): manual review.
                return $overall === null || (string)$overall === '100' ? self::OUTCOME_APPROVED : self::OUTCOME_PENDING;
            }
            if (in_array($reason, array('110', '480')) || $rCode === '1') {
                return self::OUTCOME_PENDING; // partial approval / review
            }
            if ($isAuthentication && in_array((string)$overall, array('475', '476'))) {
                break; // stopped by 3DS before the authorisation
            }
            return $rCode === '0' ? self::OUTCOME_DECLINED : self::OUTCOME_ERROR;
        }
        // 475 = challenge needed, 476 = authentication failed: nothing was paid
        return $isAuthentication && in_array((string)$overall, array('475', '476')) ? self::OUTCOME_AUTH_FAILED : null;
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

        $outcome = self::mapOutcome($status, $reasonCode);
        if ($outcome === self::OUTCOME_DECLINED && $reason === 'CONSUMER_AUTHENTICATION_FAILED') {
            $outcome = self::OUTCOME_AUTH_FAILED;
        }

        return array(
            'outcome' => $outcome,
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
        if (in_array($status, array('AUTHORIZED_PENDING_REVIEW', 'PENDING_REVIEW', 'PENDING', 'REVIEW'))) {
            return self::OUTCOME_PENDING;
        }
        if ($status === 'PENDING_AUTHENTICATION') {
            return self::OUTCOME_AUTH_REQUIRED;
        }
        if ($status === 'AUTHENTICATION_FAILED') {
            return self::OUTCOME_AUTH_FAILED;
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
