{**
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
*
* Unified Checkout container. Contains no credentials: the capture context is fetched
* by views/js/pbb06_uc.js only when the customer clicks "Place order".
*}
<form id="pbb06-uc-form" class="pbb06-uc" method="post" action="javascript:void(0);" onsubmit="return false;"
      data-session-url="{$pbb06_session_url|escape:'htmlall':'UTF-8'}"
      data-authsetup-url="{$pbb06_authsetup_url|escape:'htmlall':'UTF-8'}"
      data-result-url="{$pbb06_result_url|escape:'htmlall':'UTF-8'}"
      data-token="{$pbb06_token|escape:'htmlall':'UTF-8'}"
      data-msg-intro="{l s='Click “Place order” to enter your Public Bank Visa / Mastercard credit card details securely.' mod='pbb06'}"
      data-msg-loading="{l s='Loading secure payment form...' mod='pbb06'}"
      data-msg-choose="{l s='Choose how to pay below to complete your instalment payment.' mod='pbb06'}"
      data-msg-processing="{l s='Confirming your payment, please do not close this page...' mod='pbb06'}"
      data-msg-unconfirmed="{l s='We could not reach the shop to confirm your payment. Please press retry: you will not be charged twice.' mod='pbb06'}"
      data-msg-verifying="{l s='Contacting your card bank, please do not close this page...' mod='pbb06'}"
      data-msg-challenge="{l s='Please complete the verification of your card bank.' mod='pbb06'}"
      data-msg-cancel="{l s='Cancel' mod='pbb06'}"
      data-msg-cancelled="{l s='Payment was cancelled. You can try again.' mod='pbb06'}"
      data-msg-error="{l s='Something went wrong while loading the payment form. Please try again.' mod='pbb06'}">
    <div class="pbb06-uc-status alert alert-info" role="status" aria-live="polite"></div>
    <div id="pbb06-uc-buttons" class="pbb06-uc-buttons"></div>
    <button type="button" class="btn btn-secondary pbb06-uc-retry" style="display:none">
        {l s='Try again' mod='pbb06'}
    </button>
</form>
