<?php
/**
* 2015 pbb18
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
*  @author    pbb18 <contact@pbb18.com>
*  @copyright 2015 pbb18
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of pbb18
*/


class pbb18ValidationModuleFrontController extends ModuleFrontController
{
    protected $orderConfirmationUrl = 'index.php?controller=order-confirmation';

    /**
     * this function run when we access the controller.
     */
    public function postProcess()
    {
         $cart = $this->context->cart;

       
        // Check that this payment option is still available in case the customer changed his address just before the end of the checkout process
        $authorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == 'pbb18') {
                $authorized = true;
                break;
            }
        }

        if (!$authorized) {
			echo 'Payment module:';
			print_r(Module::getPaymentModules);
			print_r($cart);
			print_r($_POST);
            die($this->trans('This payment method is not available.', array(), 'Modules.pbb18.Shop'));
        }

        $customer = new Customer($cart->id_customer);

        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $currency = $this->context->currency;
        $total = (float)$cart->getOrderTotal(true, Cart::BOTH);
        
		if(isset($_POST)) {
			$response = $_POST['reason_code']; 
			
			$order_id =  (int)substr($_POST['req_transaction_uuid'],1);

			if (($response=='100') OR ($response=='110')) {     
				$this->module->validateOrder((int)$cart->id, Configuration::get('PS_OS_PAYMENT'), $total, $this->module->displayName, null, array(), (int)$currency->id, false, $customer->secure_key);
				Tools::redirect('index.php?controller=order-confirmation&id_cart='.(int)$cart->id.'&id_module='.(int)$this->module->id.'&id_order='.$this->module->currentOrder.'&key='.$customer->secure_key);
			} else {
				$this->module->validateOrder((int)$cart->id, Configuration::get('PS_OS_ERROR'), $total, $this->module->displayName, null, array(), (int)$currency->id, false, $customer->secure_key);
				Tools::redirect('index.php?controller=order-confirmation&id_cart='.(int)$cart->id.'&id_module='.(int)$this->module->id.'&id_order='.$this->module->currentOrder.'&key='.$customer->secure_key); 
			}
		} else {
			Tools::redirectLink(__PS_BASE_URI__.'order.php?step=1');
		}
    }
}
