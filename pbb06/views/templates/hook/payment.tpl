{*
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
*}

<p class="payment_module">
	<span>
	{l s='Zero Surcharge & Zero Interest' mod='pbb06'}<br />
	Your monthly instalment amount is <span style="color:#2aadd4">{$currency.sign}{$pbb06_split.instalment_amount|escape:'htmlall':'UTF-8'}</span> for {$pbb06_split.months|intval} months.
	</span>
</p>
{* Same split as sent to the bank (Pbb06Instalment) *}
<table class="table table-sm pbb06-schedule" style="max-width:360px">
	<thead>
		<tr><th>{l s='Month' mod='pbb06'}</th><th style="text-align:right">{l s='Amount' mod='pbb06'}</th></tr>
	</thead>
	<tbody>
	{foreach from=$pbb06_split.schedule item=row}
		<tr><td>{$row.number|intval}</td><td style="text-align:right">{$currency.sign}{$row.amount|escape:'htmlall':'UTF-8'}</td></tr>
	{/foreach}
	</tbody>
	<tfoot>
		<tr><th>{l s='Total' mod='pbb06'}</th><th style="text-align:right">{$currency.sign}{$pbb06_split.total|escape:'htmlall':'UTF-8'}</th></tr>
	</tfoot>
</table>
{if $pbb06_split.has_rounding}
	<p class="small">{l s='The first instalment includes the rounding difference. Your bank statement shows the final schedule.' mod='pbb06'}</p>
{/if}
