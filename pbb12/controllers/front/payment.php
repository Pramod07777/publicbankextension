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
 * @since 1.5.0
 */
require_once(dirname(__FILE__).'/../../core/core.php');
class pbb12PaymentModuleFrontController extends ModuleFrontController

{
	public $ssl = true;
	public $display_column_left = false;
	public $config;

	 public function postProcess()
   
	{
		parent::initContent();

		$cart = $this->context->cart;
        
		$config = Configuration::getMultiple(array('pbb12_KEY_NAME', 'pbb12_SECRET_KEY', 'pbb12_PROFILE_ID', 'pbb12_ACCESS_KEY', 'pbb12_TEST'));
		
	
		if ($config['pbb12_TEST'] =='on') {
			$url= 'https://testsecureacceptance.cybersource.com/pay';
		} else { 
			$url= 'https://secureacceptance.cybersource.com/pay';
		}
		$reference_no = 'S'.sprintf("%'.019d",$cart->id );
		$amount = $cart->getOrderTotal(true, Cart::BOTH); 
		$amount = str_pad($amount,12, '0', STR_PAD_LEFT);
		$nd = gmdate("Y-m-d\TH:i:s\Z");
		
		$nickparams = array();
		$nickparams['access_key'] = $config['pbb12_ACCESS_KEY'] ;
		$nickparams['profile_id'] = $config['pbb12_PROFILE_ID'];
		$nickparams['transaction_uuid'] = $reference_no;
		$nickparams['signed_field_names'] = 'access_key,profile_id,transaction_uuid,signed_field_names,unsigned_field_names,signed_date_time,locale,transaction_type,reference_number,amount,currency';
		$nickparams['unsigned_field_names'] = 'bill_to_address_line1,bill_to_address_city,bill_to_address_country,bill_to_email,bill_to_surname,bill_to_forename';
		$nickparams['signed_date_time'] = $nd;
		$nickparams['locale'] = 'en';
		$nickparams['transaction_type'] = 'sale';
		$nickparams['reference_number'] = $reference_no;
		$nickparams['amount'] = $amount;
		$nickparams['currency'] = 'MYR';
		$signature = $this->sign($nickparams); 
		
	$customer = new Customer((int)$cart->id_customer);
	$address = new Address((int)$cart->id_address_invoice);
	$address->address1 = substr($address->address1, 0, 50);
	if (isset($address->address2) && !empty($address->address2))
		$address->address2 = substr($address->address2, 0, 50);
	$address->city = substr($address->city, 0, 20);
	
		$this->context->smarty->assign(array(
			'nbProducts' => $cart->nbProducts(),
			'cust_currency' => $cart->id_currency,
			'currencies' => $cart->id_currency,
			'total' => $cart->getOrderTotal(true, Cart::BOTH),
			'this_path' => $this->module->getPathUri(),
			'this_path_ssl' => Tools::getShopDomainSsl(true, true).__PS_BASE_URI__.'modules/'.$this->module->name.'/',
			'action'	=> $url,
			'amount' => $amount,
			'pbb12_key_name' =>$config['pbb12_KEY_NAME'],
			'pbb12_secret_key' =>$config['pbb12_SECRET_KEY'],
			'pbb12_access_key' =>$config['pbb12_ACCESS_KEY'],
			'pbb12_profile_id' =>$config['pbb12_PROFILE_ID'],
			'return_url'	=> Tools::getShopDomainSsl(true, true).__PS_BASE_URI__.'modules/'.$this->module->name.'/validation.php',
			'reference_no' => $reference_no,
			'date'	=> $nd,
			'bill_address1'	=> $address->address1,
			'bill_city'	=> $address->city,
			'bill_country'	=> $address->country,
			'customer_email'	=> $customer->email,
			'customer_lastname'	=> $customer->lastname,
			'customer_firstname'	=> $customer->firstname,
			'signature'	=> $signature,
			'transaction_type'	=> $nickparams['transaction_type'],
			'locale'	=> $nickparams['locale'],
			'unsigned_field_names'	=> $nickparams['unsigned_field_names'],
			'signed_field_names'	=> $nickparams['signed_field_names'],
			
		));
	    $this->setTemplate('module:pbb12/views/templates/hook/pbb12_payment_execution.tpl');
        
	//	return $this->display(__FILE__, 'views/templates/hook/pbb12_payment_execution.tpl');
		
	//	$this->setTemplate('pbb12_payment_execution.tpl');
	
	}
	
	function sign($params) {
		$config = Configuration::getMultiple(array('pbb12_KEY_NAME', 'pbb12_SECRET_KEY', 'pbb12_PROFILE_ID', 'pbb12_ACCESS_KEY', 'pbb12_TEST'));
	   	return $this->signData($this->buildDataToSign($params), $config['pbb12_SECRET_KEY']);
	}
	
	function signData($data, $secretKey) {
		return base64_encode(hash_hmac('sha256', $data, $secretKey, true));
	}
	
	function buildDataToSign($params) {
			$signedFieldNames = explode(",",$params["signed_field_names"]);
			foreach ($signedFieldNames as $field) {
			   $dataToSign[] = $field . "=" . $params[$field];
			}
			return $this->commaSeparate($dataToSign);
	}
	
	function commaSeparate ($dataToSign) {
		return implode(",",$dataToSign);
	}
	
}
