{**
* 2015 pbb
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
*
*  @author pbb <contact@pbb.com>
*  @copyright  2015 pbb
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*}

{if $module == "pbb"}
    <script>
        $(document).ready(function() {
            $('#desc-order-standard_refund').css("display","none");
            var refundButton = {$refundButton|escape:'htmlall':'UTF-8'};
            if (refundButton) {
                var refund = '<a id="pbbRefund" class="btn btn-default"><i class="icon-exchange"></i> Refund</a>'
                $('#desc-order-partial_refund').after(refund);
                $('#pbbRefund').click(function(event){
                    event.preventDefault();
                    $("#pbbRefundOrder").click();
                });
            }
        });
    </script>

    {if !empty($warningMessage)}
        <div class="alert alert-warning">
            <button type="button" class="close" data-dismiss="alert">×</button>
            {if $warningMessage == "refund"}
                {if {l s='SUCCESS_GENERAL_REFUND_PAYMENT_PENDING' mod='pbb'} == "SUCCESS_GENERAL_REFUND_PAYMENT_PENDING"}Your attempt to refund the payment is pending.{else}{l s='SUCCESS_GENERAL_REFUND_PAYMENT_PENDING' mod='pbb'}{/if}
            {/if}
        </div>
    {/if}
    {if !empty($successMessage)}
        <div class="alert alert-success">
            <button type="button" class="close" data-dismiss="alert">×</button>
            {if $successMessage == "refund"}
                {if {l s='SUCCESS_GENERAL_REFUND_PAYMENT' mod='pbb'} == "SUCCESS_GENERAL_REFUND_PAYMENT"}Your attempt to refund the payment success.{else}{l s='SUCCESS_GENERAL_REFUND_PAYMENT' mod='pbb'}{/if}
            {elseif $successMessage == "updateOrder"}
                {if {l s='SUCCESS_GENERAL_UPDATE_PAYMENT' mod='pbb'} == "SUCCESS_GENERAL_UPDATE_PAYMENT"}The payment status has been successfully updated.{else}{l s='SUCCESS_GENERAL_UPDATE_PAYMENT' mod='pbb'}{/if}
            {/if}
        </div>
    {/if}
    {if !empty($errorMessage)}
        <div class="alert alert-danger">
            <button type="button" class="close" data-dismiss="alert">×</button>
            {if $errorMessage == "refund"}
                {if {l s='ERROR_GENERAL_REFUND_PAYMENT' mod='pbb'} == "ERROR_GENERAL_REFUND_PAYMENT"}Unfortunately, your attempt to refund the payment failed.{else}{l s='ERROR_GENERAL_REFUND_PAYMENT' mod='pbb'}{/if}
            {elseif $errorMessage == "updateOrder"}
                {if {l s='ERROR_UPDATE_BACKEND' mod='pbb'} == "ERROR_UPDATE_BACKEND"}Order status can not be updated. {else}{l s='ERROR_UPDATE_BACKEND' mod='pbb'}{/if}
            {/if}
        </div>
    {/if}
{/if}
