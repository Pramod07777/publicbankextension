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
 * AJAX: 3-D Secure step 1. Prepares device data collection for the entered card.
 */
class pbb06AuthsetupModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Tools::getValue('token') !== Tools::getToken(false)) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('Your session has expired. Please reload the page.', 'authsetup')), 403);
        }
        if (!$this->module->active || Pbb06Config::isLegacyEnabled() || !Pbb06Config::hasUcCredentials()
            || Pbb06Config::isAutoProcessing() || !Pbb06Config::use3ds()
            || !Validate::isLoadedObject($cart) || !$cart->nbProducts()
        ) {
            $this->respond(array('ok' => false, 'message' => $this->module->l('This payment method is not available.', 'authsetup')), 400);
        }

        if (!Pbb06Config::meetsMinimum($cart->getOrderTotal(true, Cart::BOTH))) {
            $this->respond(array('ok' => false, 'message' => $this->module->belowMinimumMessage()), 400);
        }

        try {
            $auth = new Pbb06PayerAuth();
            $setup = $auth->setup(Pbb06Jwt::find((string)Tools::getValue('result')), $cart);
        } catch (Pbb06Exception $e) {
            Pbb06Logger::error('3DS setup failed: '.$e->getMessage(), $cart->id);
            $this->respond(array(
                'ok' => false,
                'message' => $this->module->l('Card verification could not be started. You have not been charged. Please try again.', 'authsetup'),
            ), 502);
        }

        $this->respond(array(
            'ok' => true,
            'url' => $setup['deviceDataCollectionUrl'],
            'jwt' => $setup['accessToken'],
            'referenceId' => $setup['referenceId'],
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
