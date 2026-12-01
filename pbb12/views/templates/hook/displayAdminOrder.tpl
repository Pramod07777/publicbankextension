{**
* 2015 pbb12
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
*
*  @author pbb12 <contact@pbb12.com>
*  @copyright  2015 pbb12
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*}

<div class="row">
    <div class="col-lg-12">
        <div class="panel">
            <div class="panel-heading">
                <i class="icon-credit-card"></i>
                {if {l s='BACKEND_GENERAL_INFORMATION' mod='pbb12'} == "BACKEND_GENERAL_INFORMATION"}PAYMENT INFORMATION{else}{l s='BACKEND_GENERAL_INFORMATION' mod='pbb12'}{/if}
                <span class="badge">{if {l s='BACKEND_TT_BY_SKRILL' mod='pbb12'} == "BACKEND_TT_BY_SKRILL"}by pbb12{else}{l s='BACKEND_TT_BY_SKRILL' mod='pbb12'}{/if}</span>
            </div>
            <div id="paymentinfos" class="well col-xs-12">
                <form method='POST' action="">
                    <div id="paymentinfo">
                        <div class="form-group">
                            <label class="col-lg-12">{$paymentInfo.name|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        <div class="form-group">
                            <label class="col-lg-3">{if {l s='SKRILL_BACKEND_ORDER_STATUS' mod='pbb12'} == "SKRILL_BACKEND_ORDER_STATUS"}Payment status{else}{l s='SKRILL_BACKEND_ORDER_STATUS' mod='pbb12'}{/if}</label>
                            <label class="control-label col-lg-9">{$paymentInfo.status|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        {if isset($paymentInfo.fraudPayment)}
                            <div class="form-group">
                                <label class="col-lg-3">&nbsp;</label>
                                <label class="control-label col-lg-9">{if {l s='BACKEND_TT_FRAUD' mod='pbb12'} == "BACKEND_TT_FRAUD"}was considered fraudulent{else}{l s='BACKEND_TT_FRAUD' mod='pbb12'}{/if}</label>
                            </div>
                        {/if}
                        <div class="form-group">
                            <label class="col-lg-3">{if {l s='SKRILL_BACKEND_ORDER_PM' mod='pbb12'} == "SKRILL_BACKEND_ORDER_PM"}Used payment method{else}{l s='SKRILL_BACKEND_ORDER_PM' mod='pbb12'}{/if}</label>
                            <label class="control-label col-lg-9">{$paymentInfo.method|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        {if isset($paymentInfo.order_origin)}
                            <div class="form-group">
                                <label class="col-lg-3">{if {l s='SKRILL_BACKEND_ORDER_ORIGIN' mod='pbb12'} == "SKRILL_BACKEND_ORDER_ORIGIN"}Order originated from{else}{l s='SKRILL_BACKEND_ORDER_ORIGIN' mod='pbb12'}{/if}</label>
                                <label class="control-label col-lg-9">{$paymentInfo.order_origin|escape:'htmlall':'UTF-8'}</label>
                            </div>
                        {/if}
                        {if isset($paymentInfo.order_country)}
                            <div class="form-group">
                                <label class="col-lg-3">{if {l s='SKRILL_BACKEND_ORDER_COUNTRY' mod='pbb12'} == "SKRILL_BACKEND_ORDER_COUNTRY"}Country (of the card-issuer){else}{l s='SKRILL_BACKEND_ORDER_COUNTRY' mod='pbb12'}{/if}</label>
                                <label class="control-label col-lg-9">{$paymentInfo.order_country|escape:'htmlall':'UTF-8'}</label>
                            </div>
                        {/if}
                        <div class="form-group">
                            <label class="col-lg-3">{if {l s='SKRILL_BACKEND_ORDER_CURRENCY' mod='pbb12'} == "SKRILL_BACKEND_ORDER_CURRENCY"}Currency{else}{l s='SKRILL_BACKEND_ORDER_CURRENCY' mod='pbb12'}{/if}</label>
                            <label class="control-label col-lg-9">{$paymentInfo.currency|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        <div class="form-group">&nbsp;</div>
                        <div class="form-group">
                            <label class="col-lg-3">{if {l s='BACKEND_TT_TRANSACTION_ID' mod='pbb12'} == "BACKEND_TT_TRANSACTION_ID"}Transaction ID{else}{l s='BACKEND_TT_TRANSACTION_ID' mod='pbb12'}{/if}</label>
                            <label class="control-label col-lg-9">{$paymentInfo.transaction_id|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        {if isset($paymentInfo.pbb12_account)}
                        <div class="form-group">
                            <label class="col-lg-3">{if {l s='SKRILL_BACKEND_EMAIL_ACCOUNT' mod='pbb12'} == "SKRILL_BACKEND_EMAIL_ACCOUNT"}Email address of pbb12 account{else}{l s='SKRILL_BACKEND_EMAIL_ACCOUNT' mod='pbb12'}{/if}</label>
                            <label class="control-label col-lg-9">{$paymentInfo.pbb12_account|escape:'htmlall':'UTF-8'}</label>
                        </div>
                        {/if}
                        {if $buttonUpdateOrder}
                            <input type="hidden" name='id_order' value="{$orderId|escape:'htmlall':'UTF-8'}">
                            <button type="submit" class="btn btn-primary pull-right" name="pbb12UpdateOrder">
                                {if {l s='BACKEND_BT_UPDATE_ORDER' mod='pbb12'} == "BACKEND_BT_UPDATE_ORDER"}Update Order{else}{l s='BACKEND_BT_UPDATE_ORDER' mod='pbb12'}{/if}
                            </button>
                        {/if}
                        {if $buttonRefundOrder}
                            <input type="hidden" name='id_order' value="{$orderId|escape:'htmlall':'UTF-8'}">
                            <button type="submit" style="display:none" name="pbb12RefundOrder" id="pbb12RefundOrder">Refund</button>
                        {/if}
                    </div>
                </form>
            </div>
            <div style="clear:both"></div>
        </div>
    </div>
</div>
