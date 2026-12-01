{**
* 2015 pbb18
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
*
*  @author pbb18 <contact@pbb18.com>
*  @copyright  2015 pbb18
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*}

{extends file='page.tpl'}

{block name="content"}
<section id="content-payment-return" class="card definition-list">
    <div class="card-block">
      <div class="row">
        <div class="col-md-12">
            <p>
                {if {l s='FRONTEND_MESSAGE_YOUR_ORDER' mod='pbb18'} == "FRONTEND_MESSAGE_YOUR_ORDER"}Your order on{else}{l s='FRONTEND_MESSAGE_YOUR_ORDER' mod='pbb18'}{/if} {$shop_name|escape:'htmlall':'UTF-8'} {if {l s='FRONTEND_MESSAGE_INPROCESS' mod='pbb18'} == "FRONTEND_MESSAGE_INPROCESS"}is in the process.{else}{l s='FRONTEND_MESSAGE_INPROCESS' mod='pbb18'}{/if}<br/>
                {if {l s='FRONTEND_MESSAGE_PLEASE_BACK_AGAIN' mod='pbb18'} == "FRONTEND_MESSAGE_PLEASE_BACK_AGAIN"}Please back again after a minutes and check your order histoy{else}{l s='FRONTEND_MESSAGE_PLEASE_BACK_AGAIN' mod='pbb18'}{/if}
            </p>
        </div>
      </div>
    </div>
</section>
{/block}
