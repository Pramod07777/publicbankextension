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
*}
<div class="panel card" id="pbb06-admin-order">
    <div class="panel-heading card-header">
        <i class="icon-credit-card"></i>
        {l s='Public Bank instalment payment' mod='pbb06'}
    </div>
    <div class="card-body">
        <table class="table">
            <tr><th>{l s='Instalment plan' mod='pbb06'}</th><td><strong>{$pbb06_txn.plan_months|intval} {l s='months' mod='pbb06'}</strong></td></tr>
            <tr><th>{l s='Monthly instalment' mod='pbb06'}</th><td>
                {$pbb06_txn.instalment_amount|string_format:"%.2f"} {$pbb06_txn.currency|escape:'htmlall':'UTF-8'}
                {if $pbb06_txn.first_instalment_amount != $pbb06_txn.instalment_amount}
                    ({l s='first instalment' mod='pbb06'} {$pbb06_txn.first_instalment_amount|string_format:"%.2f"})
                {/if}
            </td></tr>
            <tr><th>{l s='Plan sent to bank in' mod='pbb06'}</th><td>
                {if $pbb06_txn.plan_sent_in == 'sessions'}{l s='Unified Checkout session request' mod='pbb06'}
                {elseif $pbb06_txn.plan_sent_in == 'payments'}{l s='Payments API request' mod='pbb06'}
                {elseif $pbb06_txn.plan_sent_in == 'sa-profile'}{l s='Secure Acceptance profile (legacy)' mod='pbb06'}
                {else}{l s='Merchant ID only (no plan fields sent)' mod='pbb06'}{/if}
            </td></tr>
            <tr><th>{l s='Order reference sent to bank' mod='pbb06'}</th><td>{$pbb06_txn.reference|escape:'htmlall':'UTF-8'}</td></tr>
            <tr><th>{l s='Transaction ID' mod='pbb06'}</th><td>{$pbb06_txn.transaction_id|escape:'htmlall':'UTF-8'}</td></tr>
            <tr><th>{l s='Gateway status' mod='pbb06'}</th><td>{$pbb06_txn.status|escape:'htmlall':'UTF-8'} ({$pbb06_txn.outcome|escape:'htmlall':'UTF-8'})</td></tr>
            <tr><th>{l s='Amount' mod='pbb06'}</th><td>{$pbb06_txn.amount|string_format:"%.2f"} {$pbb06_txn.currency|escape:'htmlall':'UTF-8'}</td></tr>
            <tr><th>{l s='Confirmed by' mod='pbb06'}</th><td>{$pbb06_txn.source|escape:'htmlall':'UTF-8'} / {$pbb06_txn.mode|escape:'htmlall':'UTF-8'} / {$pbb06_txn.environment|escape:'htmlall':'UTF-8'}</td></tr>
            <tr><th>{l s='Last update' mod='pbb06'}</th><td>{$pbb06_txn.date_upd|escape:'htmlall':'UTF-8'}</td></tr>
        </table>
    </div>
</div>
