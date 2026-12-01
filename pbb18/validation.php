<?php
/*
* 2007-2016 PrestaShop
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
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author PrestaShop SA <contact@prestashop.com>
*  @copyright  2007-2016 PrestaShop SA
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

/**
 * @deprecated 1.5.0 This file is deprecated, use moduleFrontController instead
 */

include(dirname(__FILE__).'/../../config/config.inc.php');
include(dirname(__FILE__).'/../../header.php');
include(dirname(__FILE__).'/../../init.php');

$context = Context::getContext();
$cart = $context->cart;
$pbb18 = Module::getInstanceByName('pbb18');

// Check that this payment option is still available in case the customer changed his address just before the end of the checkout process
$authorized = false;
foreach (Module::getPaymentModules() as $module)
	if ($module['name'] == 'pbb18')
	{
		$authorized = true;
		break;
	}
if (!$authorized)
	die(Tools::displayError('This payment method is not available.'));
	
$customer = new Customer((int)$cart->id_customer);

$currency = new Currency($cookie->id_currency);
$total = (float)$cart->getOrderTotal(true, Cart::BOTH);

$order = new Order($pbb18->currentOrder);

if(isset($_POST)) {
	$response = $_POST['reason_code']; 
	
	$order_id =  (int)substr($_POST['req_transaction_uuid'],1);

	if (($response=='100') OR ($response=='110')) {		
		$pbb18->validateOrder((int)$cart->id, Configuration::get('PS_OS_PAYMENT'), $total, $pbb18->displayName, NULL, array(), (int)$currency->id, false, $customer->secure_key);
		Tools::redirectLink(__PS_BASE_URI__.'order-confirmation.php?id_cart='.$cart->id.'&id_module='.$pbb18->id.'&id_order='.$pbb18->currentOrder.'&key='.$customer->secure_key);
	} else {
		$pbb18->validateOrder((int)$cart->id, Configuration::get('PS_OS_ERROR'), $total, $pbb18->displayName, NULL, array(), (int)$currency->id, false, $customer->secure_key);
		Tools::redirectLink(__PS_BASE_URI__.'order-confirmation.php?id_cart='.$cart->id.'&id_module='.$pbb18->id.'&id_order='.$pbb18->currentOrder.'&key='.$customer->secure_key);
	}	
} else {
	Tools::redirectLink(__PS_BASE_URI__.'order.php?step=1');
}