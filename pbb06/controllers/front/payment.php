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
*  @author PrestaShop SA <contact@prestashop.com>
*  @copyright  2007-2016 PrestaShop SA
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

/**
 * Legacy Secure Acceptance redirect page (rollback only).
 * REMOVE-AFTER-GO-LIVE together with Pbb06LegacySa.
 *
 * Signing now lives in Pbb06LegacySa (no duplicate copy here) and the secret key is no
 * longer assigned to Smarty.
 */
class pbb06PaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $display_column_left = false;

    public function initContent()
    {
        parent::initContent();

        if (!Pbb06Config::isLegacyEnabled()) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $cart = $this->context->cart;
        $this->context->smarty->assign(array_merge(
            Pbb06LegacySa::buildTemplateVars($cart),
            array(
                'nbProducts' => $cart->nbProducts(),
                'total' => $cart->getOrderTotal(true, Cart::BOTH),
                'this_path' => $this->module->getPathUri(),
            )
        ));
        $this->setTemplate('module:pbb06/views/templates/hook/pbb06_payment_execution.tpl');
    }
}
