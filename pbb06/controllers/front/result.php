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

/**
 * AJAX: receives what checkout.mount() resolved with.
 *  - autoProcessing: the payment result JWT -> signature verified (or confirmed via Transaction Details API)
 *  - server mode:    the transient token    -> POST /pts/v2/payments from the server
 * Then checks reference / amount / currency against the cart and creates the order once.
 */
class pbb06ResultModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    const MAX_RESULT_LENGTH = 65536;
    const TSS_ATTEMPTS = 3;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Tools::getValue('token') !== Tools::getToken(false)) {
            $this->respond(array('ok' => false, 'retry' => false, 'message' => $this->module->l('Your session has expired. Please reload the page.', 'result')), 403);
        }
        if (!$this->module->active || !Validate::isLoadedObject($cart)) {
            $this->respond(array('ok' => false, 'retry' => false, 'message' => $this->module->l('This payment method is not available.', 'result')), 400);
        }

        $expectedReference = Pbb06OrderService::reference($cart->id);
        $raw = (string)Tools::getValue('result');
        if ($raw === '' || Tools::strlen($raw) > self::MAX_RESULT_LENGTH) {
            $this->respond(array('ok' => false, 'retry' => true, 'message' => $this->module->l('No payment result was received. Please try again.', 'result')), 400);
        }

        // The webhook may already have created the order.
        $existingOrder = (int)Order::getOrderByCartId($cart->id);
        if ($existingOrder) {
            $this->respond(array('ok' => true, 'redirect' => $this->confirmationUrl($cart, $existingOrder)));
        }

        $mode = Pbb06Config::isAutoProcessing() ? Pbb06Config::PROCESSING_AUTO : Pbb06Config::PROCESSING_SERVER;
        try {
            $uc = new Pbb06UnifiedCheckout();
            $service = new Pbb06OrderService($this->module);
            if ($mode === Pbb06Config::PROCESSING_AUTO) {
                $result = $this->resultFromAutoProcessing($raw, $uc, $cart);
                if ($result['reference'] !== $expectedReference) {
                    throw new Pbb06Exception('Reference mismatch: got '.$result['reference'].' expected '.$expectedReference);
                }
                $handled = $service->handleResult($result, 'browser', $mode);
            } else {
                $token = Pbb06Jwt::looksLikeJwt($raw) ? trim($raw) : $this->findJwt(json_decode($raw, true));
                if (!$token) {
                    throw new Pbb06Exception('No transient token in browser result');
                }
                $payment = new Pbb06ServerPayment($uc, $service);
                if (Tools::getValue('step') === 'challenge_done') {
                    $handled = $payment->payAfterChallenge($token, $cart);
                } else {
                    $handled = $payment->pay($token, $cart, Pbb06Config::use3ds() ? $this->authFields() : array());
                }
            }
        } catch (Pbb06PaymentUnresolvedException $e) {
            Pbb06Logger::error('Payment not resolved: '.$e->getMessage(), $cart->id);
            $this->respond(array(
                'ok' => false,
                'retry' => true, // "retry" first checks the earlier payment, see session controller
                'message' => $this->module->l('We are still checking your payment with the bank. Please do not pay with another method. Wait a few minutes and press retry: you will not be charged twice.', 'result'),
            ), 409);
        } catch (Exception $e) {
            // Pbb06Exception (verification) or PrestaShopException (validateOrder)
            Pbb06Logger::error('Browser result rejected: '.get_class($e).' '.$e->getMessage(), $cart->id);
            $this->respond(array(
                'ok' => false,
                'retry' => true,
                'message' => $this->module->l('We could not confirm your payment. If you were charged, please contact us before trying again.', 'result'),
            ), 400);
        }

        if ($handled['id_order']) {
            $this->respond(array('ok' => true, 'redirect' => $this->confirmationUrl($cart, $handled['id_order'])));
        }

        if ($handled['outcome'] === Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED && !empty($handled['auth'])) {
            $this->respond(array('ok' => true, 'challenge' => array(
                'url' => $handled['auth']['step_up_url'],
                'jwt' => $handled['auth']['access_token'],
                'width' => $handled['auth']['width'],
                'height' => $handled['auth']['height'],
            )));
        }

        if ($handled['outcome'] === Pbb06UnifiedCheckout::OUTCOME_CANCELLED) {
            $message = $this->module->l('Payment was cancelled.', 'result');
        } elseif ($handled['outcome'] === Pbb06UnifiedCheckout::OUTCOME_DECLINED) {
            $message = $this->module->l('Your payment was declined. Please try another card or payment method.', 'result');
        } elseif (in_array($handled['outcome'], array(
            Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED,
            Pbb06UnifiedCheckout::OUTCOME_AUTH_FAILED,
        ))) {
            $message = $this->module->l('Your card bank could not verify you. You have not been charged. Please try again, or use another card or payment method.', 'result');
            if (!empty($handled['auth']['message'])) {
                $message .= ' '.$handled['auth']['message']; // card bank's own text, shown as plain text
            }
        } else {
            $message = $this->module->l('Your payment could not be completed. Please try again.', 'result');
        }
        $this->respond(array('ok' => false, 'retry' => true, 'message' => $message));
    }

    /** @throws Pbb06Exception */
    protected function authFields()
    {
        $browser = array();
        foreach (array('reference_id', 'window_size', 'language', 'color_depth', 'screen_height', 'screen_width', 'time_difference', 'java') as $key) {
            $browser[$key] = Tools::getValue($key);
        }
        return Pbb06PayerAuth::enrolFields($browser, array(
            'ip' => Tools::getRemoteAddr(),
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
            'accept' => isset($_SERVER['HTTP_ACCEPT']) ? $_SERVER['HTTP_ACCEPT'] : '',
        ));
    }

    /**
     * @return array normalised result
     * @throws Pbb06Exception
     */
    protected function resultFromAutoProcessing($raw, Pbb06UnifiedCheckout $uc, Cart $cart)
    {
        $decoded = Pbb06Jwt::looksLikeJwt($raw) ? null : json_decode($raw, true);
        $jwt = Pbb06Jwt::looksLikeJwt($raw) ? trim($raw) : $this->findJwt($decoded);

        $result = null;
        $idHint = null;
        if ($jwt) {
            try {
                $result = Pbb06UnifiedCheckout::normalize(Pbb06Jwt::verify($jwt));
            } catch (Pbb06Exception $e) {
                Pbb06Logger::warning('Result JWT not verifiable locally ('.$e->getMessage().'), using Transaction Details API', $cart->id);
                try {
                    $unverified = Pbb06Jwt::decode($jwt);
                    $idHint = Pbb06UnifiedCheckout::normalize($unverified['payload']);
                    $idHint = $idHint['id'];
                } catch (Pbb06Exception $e2) {
                    $idHint = null;
                }
            }
        } elseif (is_array($decoded)) {
            // Unsigned browser data: only used to find the transaction id to look up server-side.
            $hint = Pbb06UnifiedCheckout::normalize($decoded);
            $idHint = $hint['id'];
        }

        $needsLookup = !$result || $result['outcome'] === Pbb06UnifiedCheckout::OUTCOME_ERROR
            || $result['reference'] === null || $result['amount'] === null || $result['currency'] === null;
        $lookupId = $result && $result['id'] ? $result['id'] : $idHint;

        if ($needsLookup && $lookupId) {
            for ($i = 0; $i < self::TSS_ATTEMPTS; $i++) {
                $tss = $uc->getTransaction($lookupId);
                if ($tss && $tss['reference'] !== null) {
                    $result = $tss;
                    break;
                }
                sleep(2); // Transaction Details can lag a few seconds behind the payment
            }
        }

        if (!$result || ($needsLookup && !$lookupId)) {
            throw new Pbb06Exception('Payment result could not be verified');
        }
        return $result;
    }

    protected function findJwt($data)
    {
        if (!is_array($data)) {
            return null;
        }
        foreach ($data as $value) {
            if (Pbb06Jwt::looksLikeJwt($value)) {
                return trim($value);
            }
            if (is_array($value) && ($found = $this->findJwt($value))) {
                return $found;
            }
        }
        return null;
    }

    protected function confirmationUrl(Cart $cart, $idOrder)
    {
        $customer = new Customer((int)$cart->id_customer);
        return $this->context->link->getPageLink('order-confirmation', true, null, array(
            'id_cart' => (int)$cart->id,
            'id_module' => (int)$this->module->id,
            'id_order' => (int)$idOrder,
            'key' => $customer->secure_key,
        ));
    }

    protected function respond(array $data, $code = 200)
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        die(json_encode($data));
    }
}
