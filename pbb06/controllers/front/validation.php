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
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
*  @author    pbb06 <contact@pbb06.com>
*  @copyright 2015 pbb06
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of pbb06
*/

/**
 * Legacy Secure Acceptance receipt (customer browser POST from secureacceptance.cybersource.com).
 *
 * REMOVE-AFTER-GO-LIVE together with the legacy toggle.
 *
 * Changes from the original:
 *  - the response signature is now verified (it was not before)
 *  - the cart is taken from the signed req_reference_number, not from the browser cookie
 *    (cross-site POSTs often arrive without the PrestaShop cookie)
 *  - order creation goes through Pbb06OrderService (no duplicate orders, amount check)
 */
class pbb06ValidationModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $post = $_POST;
        if (empty($post) || !Pbb06LegacySa::verifyResponse($post)) {
            Pbb06Logger::warning('Legacy SA response rejected: missing or invalid signature');
            Tools::redirect('index.php?controller=order&step=1');
        }

        $result = Pbb06LegacySa::normalizeResponse($post);
        try {
            $service = new Pbb06OrderService($this->module);
            $handled = $service->handleResult($result, 'legacy', 'legacy');
        } catch (Pbb06Exception $e) {
            Pbb06Logger::error('Legacy SA response not processed: '.$e->getMessage());
            Tools::redirect('index.php?controller=order&step=1');
        }

        if ($handled['id_order']) {
            $cart = new Cart((int)$handled['id_cart']);
            $customer = new Customer((int)$cart->id_customer);
            Tools::redirect('index.php?controller=order-confirmation&id_cart='.(int)$cart->id
                .'&id_module='.(int)$this->module->id.'&id_order='.(int)$handled['id_order'].'&key='.$customer->secure_key);
        }
        Tools::redirect('index.php?controller=order&step=1');
    }
}
