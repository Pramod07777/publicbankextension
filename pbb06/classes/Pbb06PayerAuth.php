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
 * 3-D Secure (CyberSource Payer Authentication, direct API) for server processing.
 *
 *   1. setup()            POST /risk/v1/authentication-setups
 *   2. browser            device data collection iframe
 *   3. enrolFields()      POST /pts/v2/payments + CONSUMER_AUTHENTICATION
 *                         -> paid, failed, or PENDING_AUTHENTICATION (challenge)
 *   4. browser            challenge (OTP) iframe -> challenge_return.php
 *   5. validateFields()   POST /pts/v2/payments + VALIDATE_CONSUMER_AUTHENTICATION
 */
class Pbb06PayerAuth
{
    /** Challenge window sizes of EMV 3-D Secure: code => width, height (05 = full screen) */
    public static $windowSizes = array(
        '01' => array(250, 400),
        '02' => array(390, 400),
        '03' => array(500, 600),
        '04' => array(600, 400),
        '05' => array(0, 0),
    );

    /** @var Pbb06RestClient */
    protected $client;

    public function __construct(Pbb06RestClient $client = null)
    {
        $this->client = $client ? $client : new Pbb06RestClient();
    }

    /**
     * @return array accessToken, deviceDataCollectionUrl, referenceId
     * @throws Pbb06Exception
     */
    public function setup($transientToken, Cart $cart)
    {
        $response = $this->client->request('POST', '/risk/v1/authentication-setups', array(
            'clientReferenceInformation' => array('code' => Pbb06OrderService::reference($cart->id)),
            'tokenInformation' => array('transientToken' => self::tokenId($transientToken)),
        ));
        $info = isset($response['json']['consumerAuthenticationInformation'])
            ? $response['json']['consumerAuthenticationInformation'] : array();
        $result = array();
        foreach (array('accessToken', 'deviceDataCollectionUrl', 'referenceId') as $key) {
            if (empty($info[$key]) || !is_string($info[$key])) {
                throw new Pbb06Exception('3DS setup failed: HTTP '.$response['status'].', no '.$key);
            }
            $result[$key] = $info[$key];
        }
        if (!self::isTrustedUrl($result['deviceDataCollectionUrl'])) {
            throw new Pbb06Exception('3DS setup returned an untrusted URL');
        }
        return $result;
    }

    /**
     * Unique id (jti) of the transient token: stands for one entered card.
     * @throws Pbb06Exception
     */
    public static function tokenId($transientToken)
    {
        $token = Pbb06Jwt::decode($transientToken);
        $jti = isset($token['payload']['jti']) ? $token['payload']['jti'] : null;
        if (!is_string($jti) || !preg_match('/^[A-Za-z0-9\-]{16,128}$/', $jti)) {
            throw new Pbb06Exception('Transient token has no id');
        }
        return $jti;
    }

    /**
     * Request fields for "authenticate, then pay".
     * @param array $browser values posted by the checkout page
     * @param array $server ip, user_agent, accept
     * @throws Pbb06Exception
     */
    public static function enrolFields(array $browser, array $server)
    {
        $get = function ($key, $pattern) use ($browser) {
            return isset($browser[$key]) && is_string($browser[$key]) && preg_match($pattern, $browser[$key])
                ? $browser[$key] : null;
        };
        $referenceId = $get('reference_id', '/^[A-Za-z0-9\-]{8,64}$/');
        if ($referenceId === null) {
            throw new Pbb06Exception('3DS reference id is missing');
        }
        $size = $get('window_size', '/^0[1-5]$/');
        $depth = $get('color_depth', '/^\d{1,2}$/');
        if ($depth !== null && !in_array((int)$depth, array(1, 4, 8, 15, 16, 24, 32, 48))) {
            $depth = (int)$depth > 24 ? '24' : null; // EMV only knows the values above (e.g. 30 -> 24)
        }
        $java = $get('java', '/^[01]$/');

        // "If you do not have data for a field, do not send dummy data" (CyberSource guide)
        $device = array_filter(array(
            'ipAddress' => $server['ip'],
            'userAgentBrowserValue' => Tools::substr((string)$server['user_agent'], 0, 255),
            'httpAcceptContent' => Tools::substr((string)$server['accept'], 0, 255),
            'httpBrowserLanguage' => $get('language', '/^[A-Za-z0-9\-]{2,8}$/'),
            'httpBrowserColorDepth' => $depth,
            'httpBrowserScreenHeight' => $get('screen_height', '/^\d{1,6}$/'),
            'httpBrowserScreenWidth' => $get('screen_width', '/^\d{1,6}$/'),
            'httpBrowserTimeDifference' => $get('time_difference', '/^-?\d{1,4}$/'),
        ), function ($value) {
            return $value !== null && $value !== '' && $value !== false;
        });
        $device['httpBrowserJavaEnabled'] = $java === '1';
        $device['httpBrowserJavaScriptEnabled'] = true; // the checkout does not work without it

        return array(
            'processingInformation' => array('actionList' => array('CONSUMER_AUTHENTICATION')),
            'consumerAuthenticationInformation' => array(
                'referenceId' => $referenceId,
                'returnUrl' => self::returnUrl(),
                'deviceChannel' => 'BROWSER',
                'acsWindowSize' => $size !== null ? $size : '02',
            ),
            'deviceInformation' => $device,
        );
    }

    /** Request fields for "check the finished challenge, then pay". */
    public static function validateFields($authenticationTransactionId)
    {
        return array(
            'processingInformation' => array('actionList' => array('VALIDATE_CONSUMER_AUTHENTICATION')),
            'consumerAuthenticationInformation' => array(
                'authenticationTransactionId' => $authenticationTransactionId,
            ),
        );
    }

    /**
     * 3DS part of a payment answer.
     * @return array transaction_id, step_up_url, access_token, width, height, message, summary
     */
    public static function readResponse(array $json)
    {
        $info = isset($json['consumerAuthenticationInformation']) && is_array($json['consumerAuthenticationInformation'])
            ? $json['consumerAuthenticationInformation'] : array();
        $get = function ($key) use ($info) {
            return isset($info[$key]) && is_scalar($info[$key]) ? (string)$info[$key] : '';
        };
        $size = '02';
        $pareq = json_decode((string)base64_decode(strtr($get('pareq'), '-_', '+/')), true);
        if (is_array($pareq) && isset($pareq['challengeWindowSize']) && is_string($pareq['challengeWindowSize'])
            && isset(self::$windowSizes[$pareq['challengeWindowSize']])
        ) {
            $size = $pareq['challengeWindowSize'];
        }
        return array(
            'transaction_id' => preg_match('/^[A-Za-z0-9\-]{8,64}$/', $get('authenticationTransactionId')) ? $get('authenticationTransactionId') : '',
            'step_up_url' => self::isTrustedUrl($get('stepUpUrl')) ? $get('stepUpUrl') : '',
            'access_token' => Pbb06Jwt::looksLikeJwt($get('accessToken')) ? $get('accessToken') : '',
            'width' => self::$windowSizes[$size][0],
            'height' => self::$windowSizes[$size][1],
            'message' => Tools::substr($get('cardholderMessage'), 0, 255),
            'summary' => 'enrolled='.$get('veresEnrolled').' pares='.$get('paresStatus').' eci='.($get('eci') !== '' ? $get('eci') : $get('eciRaw')),
        );
    }

    /** Must be on the same host as the checkout page. */
    public static function returnUrl()
    {
        return Pbb06UnifiedCheckout::getShopOrigin().__PS_BASE_URI__.'modules/'.Pbb06Config::MODULE_NAME.'/challenge_return.php';
    }

    /** The browser is only ever sent to Visa / CyberSource / Cardinal hosts. */
    public static function isTrustedUrl($url)
    {
        $parts = parse_url((string)$url);
        if (!$parts || !isset($parts['scheme'], $parts['host']) || $parts['scheme'] !== 'https') {
            return false;
        }
        return (bool)preg_match('/(^|\.)(cardinalcommerce\.com|cybersource\.com|visaacceptance\.com)$/', Tools::strtolower($parts['host']));
    }
}
