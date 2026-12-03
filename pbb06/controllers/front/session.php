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
 * AJAX: creates a Unified Checkout session (capture context) for the current cart.
 * Returns only the signed capture context and the client library URL - never credentials.
 */
class pbb06SessionModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Tools::getValue('token') !== Tools::getToken(false)) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('Your session has expired. Please reload the page.', 'session')), 403);
        }
        if (!$this->module->active || Pbb06Config::isLegacyEnabled() || !Pbb06Config::hasUcCredentials()) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('This payment method is not available.', 'session')), 400);
        }
        if (!Validate::isLoadedObject($cart) || !$cart->nbProducts() || !$this->module->isCartEligible($cart)) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('This payment method is not available for your cart.', 'session')), 400);
        }
        if (Order::getOrderByCartId($cart->id)) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('This cart has already been ordered. Please reload the page.', 'session')), 409);
        }

        try {
            $uc = new Pbb06UnifiedCheckout();
            // Never offer a new payment while an earlier one may have succeeded
            $payment = new Pbb06ServerPayment($uc, new Pbb06OrderService($this->module));
            $previous = Pbb06Config::isAutoProcessing() ? $payment->checkPreviousAuto($cart) : $payment->checkPrevious($cart);
            if ($previous && $previous['id_order']) {
                $this->respond(array('ok' => true, 'redirect' => $this->confirmationUrl($cart, $previous['id_order'])));
            }
            // After the check above: a cart that is already paid must always get its order
            if (!Pbb06Config::meetsMinimum($cart->getOrderTotal(true, Cart::BOTH))) {
                $this->respond(array('ok' => false, 'message' => $this->module->belowMinimumMessage()), 400);
            }
            $session = $uc->createSession($cart);
        } catch (Pbb06PaymentUnresolvedException $e) {
            Pbb06Logger::warning('Payment blocked: '.$e->getMessage(), $cart->id);
            $this->respond(array(
                'ok' => false,
                'message' => $this->module->l('We are still checking your earlier payment with the bank. Please do not pay with another method. Wait a few minutes and press retry: you will not be charged twice.', 'session'),
            ), 409);
        } catch (Exception $e) {
            // Pbb06Exception, or PrestaShopException from order creation
            Pbb06Logger::error('Session creation failed: '.$e->getMessage(), $cart->id);
            $this->respond(array(
                'ok' => false,
                'message' => $this->module->l('The secure payment form could not be loaded. Please try again.', 'session'),
            ), 502);
        }

        $this->respond(array(
            'ok' => true,
            'captureContext' => $session['captureContext'],
            'clientLibrary' => $session['clientLibrary'],
            'clientLibraryIntegrity' => $session['clientLibraryIntegrity'],
            'autoProcessing' => (bool)$session['autoProcessing'],
            'threeDS' => (bool)$session['threeDS'],
        ));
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
