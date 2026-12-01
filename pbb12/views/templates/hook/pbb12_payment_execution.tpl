{*
* 2007-2012 PrestaShop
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
*  @copyright  2007-2012 PrestaShop SA
*  @version  Release: $Revision: 14011 $
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*}

	<form action="{$action}" method="post" onload="submit()">
		<input type="hidden" name="access_key" value="{$pbb12_access_key}">
		<input type="hidden" name="profile_id" value="{$pbb12_profile_id}">
		<input type="hidden" name="transaction_uuid" value="{$reference_no}">
		<input type="hidden" name="signed_field_names" value="{$signed_field_names}">
		<input type="hidden" name="signed_date_time" value="{$date}">
		<input type="hidden" name="locale" value="{$locale}">
		<input type="hidden" name="transaction_type" size="25" value="{$transaction_type}">
		<input type="hidden" name="reference_number" size="25" value="{$reference_no}">
		<input type="hidden" name="amount" size="25" value="{$amount}">
		<input type="hidden" name="currency" size="25" value="MYR">	
		
		<input type="hidden" name="unsigned_field_names" value="{$unsigned_field_names}">
		<input type="hidden" name="bill_to_address_line1" size="" value="{$bill_address1}">
		<input type="hidden" name="bill_to_address_city" size="" value="{$bill_city}">
		<input type="hidden" name="bill_to_address_country" size="" value="MY">
		<input type="hidden" name="bill_to_email" size="" value="{$customer_email}">
		<input type="hidden" name="bill_to_forename" size="" value="{$customer_firstname}"> 
		<input type="hidden" name="bill_to_surname" size="" value="{$customer_lastname}"> 
				
		<input type="hidden" name="signature" size="" value="{$signature}">
			
	
	</form>