<?php
/**
* 2015 pbb06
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
*  @author    pbb06 <contact@pbb06.com>
*  @copyright 2015 pbb06
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of pbb06
*/


use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_')) {
    exit;
}

// Unified Checkout core (shared by the module, its front controllers and the upgrade script)
require_once dirname(__FILE__).'/classes/Pbb06Config.php';
require_once dirname(__FILE__).'/classes/Pbb06Logger.php';
require_once dirname(__FILE__).'/classes/Pbb06Instalment.php';
require_once dirname(__FILE__).'/classes/Pbb06HttpSignature.php';
require_once dirname(__FILE__).'/classes/Pbb06RestClient.php';
require_once dirname(__FILE__).'/classes/Pbb06Jwt.php';
require_once dirname(__FILE__).'/classes/Pbb06Jwe.php';
require_once dirname(__FILE__).'/classes/Pbb06UnifiedCheckout.php';
require_once dirname(__FILE__).'/classes/Pbb06OrderService.php';
require_once dirname(__FILE__).'/classes/Pbb06RestCertificate.php';
require_once dirname(__FILE__).'/classes/Pbb06PayerAuth.php';
require_once dirname(__FILE__).'/classes/Pbb06ServerPayment.php';
require_once dirname(__FILE__).'/classes/Pbb06Webhook.php';
require_once dirname(__FILE__).'/classes/Pbb06Installer.php';
require_once dirname(__FILE__).'/classes/Pbb06LegacySa.php'; // REMOVE-AFTER-GO-LIVE

class pbb06 extends PaymentModule
{
   private $_html = '';
	private $_postErrors = array();
    protected $html = '';
    protected $selectedTab = false;

    public function __construct() {
        $this->name = 'pbb06';
        $this->tab = 'payments_gateways';
        $this->version = '2.0.1';
        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
        $this->author = 'HDI365 Sdn Bhd';
        $this->module_key = '6f71ca0e0e3465122dfdfeb5d3a43a19';
        $this->paymentMethodShowTitleLogo = array( 'ADB', 'AOB', 'ACI' );
        $this->bootstrap = true;
        parent::__construct();

		$this->displayName = 'Public Bank - 6 months 0% instalment';
		$this->description = 'Accepts payments by Public Bank - 6 months 0% instalment';
		
        if ($this->l('BACKEND_TT_DELETE_DETAILS') == "BACKEND_TT_DELETE_DETAILS") {
            $this->confirmUninstall =  "Are you sure you want to delete your details ?";
        } else {
            $this->confirmUninstall = $this->l('BACKEND_TT_DELETE_DETAILS');
        }
    }

    public function install() {
        if (!parent::install() || !Pbb06Installer::install($this))
			return false;
		return true;

    }

    /**
     * Removes settings (incl. secrets). The transaction/webhook log tables and the
     * "awaiting review" order state are kept on purpose: orders still reference them.
     */
    public function uninstall() {
        foreach (Pbb06Config::getAllKeys() as $key) {
            if ($key !== 'OS_PENDING') {
                Pbb06Config::delete($key);
            }
        }
        return parent::uninstall();
    }

    public function addOrderStatus($configKey, $statusName, $stateConfig) {
        if (!Configuration::get($configKey)) {
            $orderState = new OrderState();
            $orderState->name = array();
            $orderState->module_name = $this->name;
            $orderState->send_email = true;
            $orderState->color = $stateConfig['color'];
            $orderState->hidden = false;
            $orderState->delivery = false;
            $orderState->logable = true;
            $orderState->invoice = false;
            $orderState->paid = false;
            foreach (Language::getLanguages() as $language) {
                $orderState->template[$language['id_lang']] = 'payment';
                $orderState->name[$language['id_lang']] = $statusName;
            }

            if ($orderState->add()) {
                $pbb06Icon = dirname(__FILE__).'/logo.gif';
                $newStateIcon = dirname(__FILE__).'/../../img/os/'.(int)$orderState->id.'.gif';
                copy($pbb06Icon, $newStateIcon);
            }

            Configuration::updateValue($configKey, (int)$orderState->id);
        }
    }

    public function addpbb06OrderStatus() {
        $stateConfig = array();
        try {
            $stateConfig['color'] = 'blue';
            $this->addOrderStatus(
                'SKRILL_PAYMENT_STATUS_PENDING',
                'Pending',
                $stateConfig
            );
            $stateConfig['color'] = 'red';
            $this->addOrderStatus(
                'SKRILL_PAYMENT_STATUS_FAILED',
                'Failed',
                $stateConfig
            );
            $stateConfig['color'] = 'red';
            $this->addOrderStatus(
                'SKRILL_PAYMENT_STATUS_INVALID',
                'Invalid credential',
                $stateConfig
            );
            $stateConfig['color'] = 'red';
            $this->addOrderStatus(
                'SKRILL_PAYMENT_STATUS_FRAUD',
                'Suspected Fraud',
                $stateConfig
            );
            return true;
        } catch (Exception $exception) {
            return false;
        }
    }

    public function getpbb06Credentials() {
        $credentials = array();
        $credentials['email'] = Configuration::get('SKRILL_GENERAL_MERCHANTACCOUNT');
        $credentials['password'] = Configuration::get('SKRILL_GENERAL_APIPASS');

        return $credentials;
    }

    /**
    * Hook action order slip add
    * @param $params array
    * @return void
    */
    public function hookactionOrderSlipAdd($params)
    {
        if (Tools::isSubmit('partialRefundProduct')
            && ($refunds = Tools::getValue('partialRefundProduct'))
            && is_array($refunds)
        ) {
            $amount = 0;
            foreach ($params['productList'] as $product) {
                $amount += $product['amount'];
            }
            if (Tools::getValue('partialRefundShippingCost')) {
                $amount += Tools::getValue('partialRefundShippingCost');
            }

            $refId = '';
            $refundParams = array(
                        'id_order' => $params['order']->id,
                        'amount' => $amount
                    );
            $refundStatus = $this->refundOrder(
                $refundParams,
                $refId,
                false,
                true
            );

            $messageLog = 'pbb06 - productList' . json_encode($params['productList']);
            PrestaShopLogger::addLog($messageLog, 3, null, 'Order', $params['id_order'], true);
            
            if ($refundStatus->status == 'error' || isset($refundStatus->error)) {
                foreach ($params['productList'] as $orderDetailLists) {
                    $productQtyRefunded = 0;

                    $idOrderDetail = $orderDetailLists['id_order_detail'];

                    $countOfOrderSlipDetail = Db::getInstance()->getRow('SELECT COUNT(id_order_slip) as '
                        . 'count_of_order_slip_detail from `'
                        . _DB_PREFIX_ . 'order_slip_detail` where id_order_detail = '
                        . (int) $idOrderDetail);

                    if ((int) $countOfOrderSlipDetail['count_of_order_slip_detail'] !== 1) {
                        $idOrderSlipDetail = Db::getInstance()->getRow('SELECT max(id_order_slip) as '
                        . ' id_order_slip from `'
                        . _DB_PREFIX_ . 'order_slip_detail` where id_order_detail = '
                        . (int) $idOrderDetail);
                    } else {
                        $idOrderSlipDetail['id_order_slip'] = 0;
                    }

                    Db::getInstance()->execute('DELETE from `'
                        . _DB_PREFIX_ . 'order_slip_detail` where id_order_slip = '
                        . (int) $idOrderSlipDetail['id_order_slip']);
                    Db::getInstance()->execute('DELETE from `' . _DB_PREFIX_ . 'order_slip` where id_order_slip = '
                        . (int) $idOrderSlipDetail['id_order_slip']);

                    $orderDetail = Db::getInstance()->getRow('SELECT * from `'
                        . _DB_PREFIX_ . 'order_detail` where id_order_detail = '
                        . (int) $idOrderDetail);
                    
                    $productQtyRefunded = (int) $orderDetail['product_quantity_refunded'] -
                    (int) $orderDetailLists['quantity'];
                    
                    $messageLog = 'pbb06 - product qty refunded (' . $idOrderDetail .  ') : ' . $productQtyRefunded;
                    PrestaShopLogger::addLog($messageLog, 3, null, 'Order', $params['id_order'], true);
                    
                    Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'order_detail` '
                        . ' set product_quantity_refunded = '
                        . (int) $productQtyRefunded . ' where id_order_detail = '
                        . (int) $idOrderDetail);
                }
                $this->context->cookie->pbb06_status_refund = 'failed';
                $messageLog = 'pbb06 - order has not been successfully partial refunded';
                PrestaShopLogger::addLog($messageLog, 3, null, 'Order', $params['id_order'], true);
                $this->redirectOrderDetail($params['order']->id);
            }
        }
    }

    /**
     * Shows the instalment plan and gateway result on the order page (admin).
     * Replaces the old Skrill block, which read a pbb06_order_ref table that was never created.
     */
    public function hookdisplayAdminOrder($params) {
        $orderId = isset($params['id_order']) ? (int)$params['id_order'] : (int)Tools::getValue('id_order');
        $service = new Pbb06OrderService($this);
        $row = $service->getTransactionByOrder($orderId);
        if (!$row) {
            return '';
        }
        $this->context->smarty->assign('pbb06_txn', $row);
        return $this->display(__FILE__, 'views/templates/hook/pbb06_admin_order.tpl');
    }

    public function updatePaymentStatus($orderId, $orderStatus) {
        $orderStatusId = false;
        if ($orderStatus == $this->processedStatus) {
            $orderStatusId = Configuration::get('PS_OS_PAYMENT');
            $status = 'CONFIRMED';
            $template = 'order_confirmed';
        } elseif ($orderStatus == $this->pendingStatus) {
            $orderStatusId = Configuration::get('SKRILL_PAYMENT_STATUS_PENDING');
        } elseif ($orderStatus == $this->failedStatus) {
            $orderStatusId = Configuration::get('SKRILL_PAYMENT_STATUS_FAILED');
        } elseif ($orderStatus == $this->refundedStatus) {
            $orderStatusId = Configuration::get('PS_OS_REFUND');
            $status = 'REFUND';
            $template = 'order_refund';
        }

        $messageLog = 'pbb06 - update payment status : ' . $orderStatusId;
        PrestaShopLogger::addLog($messageLog, 1, null, 'Order', $orderId, true);

        if ($orderStatusId) {
            $order = new Order($orderId);
            $history = new OrderHistory();
            $history->id_order = (int)$orderId;
            $history->id_employee = isset($this->context->employee->id) ? (int)$this->context->employee->id : 0;

            $useExistingsPayment = false;
            if (!$order->hasInvoice()) {
                $useExistingsPayment = true;
            }
            $history->changeIdOrderState((int)($orderStatusId), $order, $useExistingsPayment);
            $history->addWithemail();
            $this->mailAlert($order, $order->payment, $status, $template);

            PrestaShopLogger::addLog('pbb06 - payment status succefully updates', 1, null, 'Order', $orderId, true);
        }
    }

    private function getCountryIdByIso($countryIso) {
        if (Tools::strlen($countryIso) == 3) {
            $countryIso = pbb06PaymentCore::getCountryIso2ByIso3($countryIso);
        }

        $sql = "SELECT `id_country` FROM `"._DB_PREFIX_."country` WHERE `iso_code` = '".pSQL($countryIso)."'";
        $result = Db::getInstance()->getRow($sql);
        return (int)$result['id_country'];
    }

    protected function getTransactionLogByOrderId($orderId) {
        $sql = "SELECT * FROM pbb06_order_ref WHERE id_order ='".(int)$orderId."'";
        return Db::getInstance()->getRow($sql);
    }

    protected function getRefundedNotificationMessage() {
        $notificationMessage = array();
        if ($this->context->cookie->pbb06_status_refund == 'pending') {
            $notificationMessage['warning'] = "refund";
        } elseif ($this->context->cookie->pbb06_status_refund == 'success') {
            $notificationMessage['success'] = "refund";
        } else {
            $notificationMessage['error'] = "refund";
        }
        unset($this->context->cookie->pbb06_status_refund);

        return $notificationMessage;
    }

    protected function getUpdatedOrderNotificationMessage() {
        $notificationMessage = array();
        if ($this->context->cookie->pbb06_status_update) {
            $notificationMessage['success'] = "updateOrder";
        } else {
            $notificationMessage['error'] = "updateOrder";
        }
        unset($this->context->cookie->pbb06_status_update);

        return $notificationMessage;
    }

    protected function processUpdatedOrder($orderId, $trasanctionLog, $redirect = true) {
        PrestaShopLogger::addLog('pbb06 - start update order process', 1, null, 'Order', $orderId, true);

        PrestaShopLogger::addLog('pbb06 - get update order parameters', 1, null, 'Order', $orderId, true);
        $fieldParams = $this->getpbb06Credentials();
        $fieldParams['type'] = 'trn_id';
        $fieldParams['id'] = $trasanctionLog['transaction_id'];
        $logsParams = $fieldParams;
        $logsParams['password'] = '******';
        $messageLog = 'pbb06 - update order parameters : '. print_r($logsParams, true);
        PrestaShopLogger::addLog($messageLog, 1, null, 'Order', $orderId, true);

        PrestaShopLogger::addLog('pbb06 - get updated order response', 1, null, 'Order', $orderId, true);
        $paymentResponse = pbb06PaymentCore::isPaymentAccepted($fieldParams);
        $messageLog = 'pbb06 - update order response : '. print_r($paymentResponse, true);
        PrestaShopLogger::addLog($messageLog, 1, null, 'Order', $orderId, true);

        if ($paymentResponse) {
            $this->updateTransactionLogStatus($trasanctionLog['ref_id'], $paymentResponse['status'], $orderId);
            if ($trasanctionLog['order_status'] != $this->processedStatus) {
                $this->updatePaymentStatus($orderId, $paymentResponse['status']);
            }
            $trasanctionLog = $this->getTransactionLogByOrderId($orderId);

            PrestaShopLogger::addLog('pbb06 - order has been successfully updated', 1, null, 'Order', $orderId, true);
            $this->context->cookie->pbb06_status_update = true;
        } else {
            $messageLog = 'pbb06 - order has not been successfully updated';
            PrestaShopLogger::addLog($messageLog, 3, null, 'Order', $orderId, true);
            $this->context->cookie->pbb06_status_update = false;
        }

        if ($redirect) {
            $this->redirectOrderDetail($orderId);
        } else {
            return $paymentResponse;
        }
    }

    protected function processRefundOrder($order, $orderId)
    {
        $order->setCurrentState(Configuration::get('PS_OS_REFUND'));
        $order->save();
        $this->redirectOrderDetail($orderId);
    }

    protected function redirectOrderDetail($orderId)
    {
        $getAdminLink = $this->context->link->getAdminLink('AdminOrders');
        $getViewOrder = $getAdminLink.'&vieworder&id_order='.$orderId;
        Tools::redirectAdmin($getViewOrder);
    }

    public function hookdisplayInvoice()
    {
        $orderId = Tools::getValue('id_order');
        $order = new Order((int)$orderId);
        $tplVars = array();
        $tplVars['refundButton'] = '0';
        $tplVars['successMessage'] = '';
        $tplVars['errorMessage'] = '';

        if (isset($this->context->cookie->pbb06_status_refund)) {
            $notificationMessage = $this->getRefundedNotificationMessage();
        } elseif (isset($this->context->cookie->pbb06_status_update)) {
            $notificationMessage = $this->getUpdatedOrderNotificationMessage();
        }

        $trasanctionLog = $this->getTransactionLogByOrderId($orderId);
        if ($trasanctionLog) {
            if (Tools::isSubmit('pbb06UpdateOrder')
                && $trasanctionLog['order_status'] != $this->failedStatus
                && $trasanctionLog['order_status'] != $this->refundPendingStatus
                && $trasanctionLog['order_status'] != $this->refundedStatus) {
                $notificationMessage = $this->processUpdatedOrder($orderId, $trasanctionLog);
            } elseif (Tools::isSubmit('pbb06RefundOrder') && (
                $trasanctionLog['order_status'] == $this->processedStatus
                || $trasanctionLog['order_status'] == $this->refundFailedStatus)) {
                $this->processRefundOrder($order, $orderId);
            }

            if ($trasanctionLog['order_status'] == $this->processedStatus
                || $trasanctionLog['order_status'] == $this->refundFailedStatus) {
                $tplVars['refundButton'] = true;
            }
        }

        $tplVars['module'] = $order->module;

        if (isset($notificationMessage['warning'])) {
            $tplVars['warningMessage'] = $notificationMessage['warning'];
        }
        if (isset($notificationMessage['success'])) {
            $tplVars['successMessage'] = $notificationMessage['success'];
        }
        if (isset($notificationMessage['error'])) {
            $tplVars['errorMessage'] = $notificationMessage['error'];
        }

        $this->context->smarty->assign($tplVars);

        return $this->display(__FILE__, 'views/templates/hook/displayStatusOrder.tpl');
    }

    private function getEnabledPayments()
    {
        $address = new Address((int)$this->context->cart->id_address_delivery);
        $country = new Country($address->id_country);
        $countryCode = $country->iso_code;
        $countryCode3Digit = pbb06PaymentCore::getCountryIso3ByIso2($countryCode);
        $supportedPayments = pbb06PaymentCore::getSupportedPaymentsByCountryCode($countryCode);

        $paymentSort = 1000;
        $paymentsConfig = array();
        $paymentMethods = pbb06PaymentCore::getPaymentMethods();

        foreach ($supportedPayments as $paymentType) {
            $isActive = Configuration::get('SKRILL_'.$paymentType.'_ACTIVE');

            if ($paymentType == 'VSA' || $paymentType == 'MSC') {
                if (Configuration::get('SKRILL_ACC_MODE') == 1 || Configuration::get('SKRILL_ACC_ACTIVE') == 0) {
                    $isShowSeparately = 1;
                } else {
                    $isShowSeparately = 0;
                }
            } else {
                $isShowSeparately = 1;
            }
            
            if ($isActive && $isShowSeparately) {
                $paymentsConfig[$paymentSort] = array(
                   'name' => Tools::strtolower($paymentType)
                );
                
                if (isset($paymentMethods[$paymentType]['allowedCountries'][$countryCode3Digit])) {
                    $bankOfCountries = $paymentMethods[$paymentType]['allowedCountries'][$countryCode3Digit];
                    foreach ($bankOfCountries as $bankLogo) {
                        $paymentsConfig[$paymentSort]['logos'][] = $bankLogo;
                    }
                }
            }
            $paymentSort++;
        }
        ksort($paymentsConfig);

        return $paymentsConfig;
    }

    public function checkCurrency($cart)
    {
        $currencyOrder = new Currency($cart->id_currency);
        $currencyModules = $this->getCurrency($cart->id_currency);

        if (is_array($currencyModules)) {
            foreach ($currencyModules as $currencyModule) {
                if ($currencyOrder->id == $currencyModule['id_currency']) {
                    return true;
                }
            }
        }
        return false;
    }

    public function hookHeader($parameters)
    {
        $this->context->controller->addCSS(($this->_path).'views/css/payment_options.css', 'all');
    }

    public function hookPaymentOptions($parameters)
    {
        if (!$this->active) {
            return;
        }
		$cart = $this->context->cart;

		$this->smarty->assign(array(
            'this_path' => $this->_path,
            'pbb06_months' => Pbb06Config::PLAN_MONTHS,
            // same split that is sent to the bank (Pbb06Instalment)
            'pbb06_split' => Pbb06Instalment::split($cart->getOrderTotal(true, Cart::BOTH)),
        ));

        $newOption = new PaymentOption();
        $newOption->setModuleName($this->name)
            ->setCallToActionText($this->trans('Pay with Public Bank Visa / Mastercard 6 month credit card instalment', array(), 'Modules.pbb06.Shop'))
            ->setLogo(_MODULE_DIR_.'pbb06/pbb06.jpeg')
            ->setAdditionalInformation($this->fetch('module:pbb06/views/templates/hook/payment.tpl'));

        // Legacy Secure Acceptance hosted page. REMOVE-AFTER-GO-LIVE (this whole if-block).
        if (Pbb06Config::isLegacyEnabled()) {
            $this->smarty->assign(Pbb06LegacySa::buildTemplateVars($cart));
            $newOption->setForm($this->fetch('module:pbb06/views/templates/hook/pbb06_payment_execution.tpl'))
                ->setAction($this->context->link->getModuleLink($this->name, 'payment', array(), true));
            return array($newOption);
        }

        // Unified Checkout: the session is created by AJAX when the customer clicks "Place order",
        // so the amount is always the final cart total and nothing secret is rendered here.
        if (!Pbb06Config::hasUcCredentials() || !$this->isCartEligible($cart)
            || !Pbb06Config::meetsMinimum($cart->getOrderTotal(true, Cart::BOTH))
        ) {
            return array();
        }
        $this->smarty->assign(array(
            'pbb06_session_url' => $this->context->link->getModuleLink($this->name, 'session', array(), true),
            'pbb06_authsetup_url' => $this->context->link->getModuleLink($this->name, 'authsetup', array(), true),
            'pbb06_result_url' => $this->context->link->getModuleLink($this->name, 'result', array(), true),
            'pbb06_token' => Tools::getToken(false),
        ));
        $newOption->setForm($this->fetch('module:pbb06/views/templates/hook/pbb06_uc_option.tpl'));
        return array($newOption);
    }

    /**
     * Unified Checkout charges in MYR only, so the option is offered for MYR carts only.
     */
    public function isCartEligible($cart)
    {
        if (!Validate::isLoadedObject($cart)) {
            return false;
        }
        $currency = new Currency((int)$cart->id_currency);
        return Validate::isLoadedObject($currency) && Tools::strtoupper($currency->iso_code) === Pbb06Config::CURRENCY;
    }

    public function belowMinimumMessage()
    {
        return sprintf(
            $this->l('This instalment plan needs an order of at least RM%s. Please choose another payment method.'),
            number_format(Pbb06Config::getMinimumAmount(), 2, '.', '')
        );
    }

    /**
     * Loads the Unified Checkout JS/CSS on the checkout page only.
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        $controller = $this->context->controller;
        if (!isset($controller->php_self) || $controller->php_self !== 'order' || Pbb06Config::isLegacyEnabled()) {
            return;
        }
        $controller->registerStylesheet('module-pbb06-uc', 'modules/'.$this->name.'/views/css/pbb06_uc.css', array('media' => 'all', 'priority' => 150));
        $controller->registerJavascript('module-pbb06-uc', 'modules/'.$this->name.'/views/js/pbb06_uc.js', array('position' => 'bottom', 'priority' => 150));
    }

    public function hookPaymentReturn($params)
    {
       if (!$this->active) {
            return;
        }

        $state = $params['order']->getCurrentState();
        if (in_array($state, array(Configuration::get('PS_OS_PAYMENT'), Configuration::get('PS_OS_OUTOFSTOCK'), Configuration::get('PS_OS_OUTOFSTOCK_UNPAID')))) {
            $this->smarty->assign(array(
                'status' => 'ok',
                'id_order' => $params['order']->id
            ));
            if (isset($params['order']->reference) && !empty($params['order']->reference)) {
                $this->smarty->assign('reference', $params['order']->reference);
            }
        } else {
            $this->smarty->assign('status', 'failed');
        }
        return $this->fetch('module:pbb06/views/templates/hook/payment_return.tpl');
    }

    public function refundOrder($params, &$refId, $isFraud = false, $isPartial = false)
    {
        $fieldParams = $this->getpbb06Credentials();
        if (!$isFraud) {
            $sql = "SELECT * FROM pbb06_order_ref WHERE id_order ='".(int)$params['id_order']."'";
            $row = Db::getInstance()->getRow($sql);

            $fieldParams['refund_status_url'] = $this->context->link->getModuleLink(
                'pbb06',
                'refundStatus',
                array('transactionId' => $row['transaction_id']),
                true
            );
            $objectType = 'Order';
            $objectId = $params['id_order'];
             PrestaShopLogger::addLog('pbb06 - start refund process', 1, null, $objectType, $objectId, true);
        } else {
            $objectType = 'Cart';
            $objectId = $this->context->cart->id;
        }

        $amount = isset($row['amount']) ? $row['amount'] : $params['amount'];
        $refId = isset($row['ref_id']) ? $row['ref_id'] : $params['mb_transaction_id'];
        if ($isPartial) {
            $amount = self::setNumberFormat($params['amount']);
            $refId = $row['ref_id'];
        }

        PrestaShopLogger::addLog('pbb06 - get refund parameters', 1, null, $objectType, $objectId, true);
        $fieldParams['mb_transaction_id'] = $refId;
        $fieldParams['amount'] = $amount;
        $logsParams = $fieldParams;
        $logsParams['password'] = '******';
        $messageLog = 'pbb06 - update order parameters : '. print_r($logsParams, true);
        PrestaShopLogger::addLog($messageLog, 1, null, $objectType, $objectId, true);

        PrestaShopLogger::addLog('pbb06 - get refund response', 1, null, $objectType, $objectId, true);
        $refundResult = pbb06PaymentCore::doRefund('prepare', $fieldParams);
        $sid = (string) $refundResult->sid;

        $refundResult = pbb06PaymentCore::doRefund('refund', $sid);
        $messageLog = 'pbb06 - refund response : '. print_r($refundResult, true);
        PrestaShopLogger::addLog($messageLog, 1, null, $objectType, $objectId, true);

        if (!$refundResult) {
            $refundResult['status'] = "error";
        }

        return $refundResult;
    }

    public function hookUpdateOrderStatus($params)
    {
        $order = new Order((int)($params['id_order']));
        $trasanctionLog = $this->getTransactionLogByOrderId($params['id_order']);

        if ($order->module == "pbb06"
            && $order->current_state == Configuration::get('PS_OS_PAYMENT')
            && $params['newOrderStatus']->id == Configuration::get('PS_OS_REFUND')
        ) {
            if ($trasanctionLog['order_status'] == $this->processedStatus
                || $trasanctionLog['order_status'] == $this->refundFailedStatus
            ) {
                $refId = '';
                $refundResult = $this->refundOrder($params, $refId);
                $refundStatus = (string) $refundResult->status;

                if ($refundStatus == $this->processedStatus) {
                    $status = 'REFUND';
                    $template = 'order_refund';
                    $this->updateTransactionLogStatus($refId, $this->refundedStatus, $params['id_order']);
                    foreach ($order->getProductsDetail() as $product) {
                        StockAvailable::updateQuantity(
                            $product['product_id'],
                            $product['product_attribute_id'],
                            (int) $product['product_quantity'],
                            $order->id_shop
                        );
                    }
                    $this->mailAlert($order, $order->payment, $status, $template);
                    $this->context->cookie->pbb06_status_refund = 'success';
                    $messageLog = 'pbb06 - order has been successfully refunded';
                    PrestaShopLogger::addLog($messageLog, 1, null, 'Order', $params['id_order'], true);
                } elseif ($refundStatus == $this->pendingStatus) {
                    $this->updateTransactionLogStatus($refId, $this->refundPendingStatus, $params['id_order']);
                    $this->context->cookie->pbb06_status_refund = 'pending';
                    $messageLog = 'pbb06 - order has been successfully refunded';
                    PrestaShopLogger::addLog($messageLog, 1, null, 'Order', $params['id_order'], true);
                    $this->redirectOrderDetail($params['id_order']);
                } else {
                    $this->updateTransactionLogStatus($refId, $this->refundFailedStatus, $params['id_order']);
                    $this->context->cookie->pbb06_status_refund = 'failed';
                    $messageLog = 'pbb06 - order has not been successfully refunded';
                    PrestaShopLogger::addLog($messageLog, 3, null, 'Order', $params['id_order'], true);
                    $this->redirectOrderDetail($params['id_order']);
                }
            }
        } elseif ($order->module == "pbb06"
            && $order->current_state == Configuration::get('SKRILL_PAYMENT_STATUS_PENDING')
            && $params['newOrderStatus']->id == Configuration::get('PS_OS_PAYMENT')
        ) {
            if (Tools::isSubmit('submitState')) {
                $redirect = false;
                $updatedOrder = $this->processUpdatedOrder($params['id_order'], $trasanctionLog, $redirect);
                if (isset($updatedOrder['status']) && $updatedOrder['status'] == $this->processedStatus) {
                    $status = 'CONFIRMED';
                    $template = 'order_confirmed';
                    $this->mailAlert($order, $order->payment, $status, $template);
                } else {
                    $this->redirectOrderDetail($params['id_order']);
                }
            }
        }
    }

    public function updateTransactionLogStatus($refId, $orderStatus, $orderId = false)
    {
        $sql = "UPDATE pbb06_order_ref SET order_status = '".pSQL($orderStatus)."' where ref_id = '".pSQL($refId)."'";

        if ($orderId) {
            $objectType = 'Order';
            $objectId = $orderId;
        } else {
            $objectType = 'Cart';
            $objectId = $this->context->cart->id;
        }

        $messageLog = 'pbb06 - update transaction log status : '. $sql;
        PrestaShopLogger::addLog($messageLog, 1, null, $objectType, $objectId, true);

        if (!Db::getInstance()->execute($sql)) {
            $messageLog = 'pbb06 - failed when updating transaction log status';
            PrestaShopLogger::addLog($messageLog, 3, null, $objectType, $objectId, true);
            die('Erreur etc.');
        }
        $messageLog = 'pbb06 - transaction log status succefully saved';
        PrestaShopLogger::addLog($messageLog, 1, null, $objectType, $objectId, true);
    }

    public function setNumberFormat($number)
    {
        $number = (float) str_replace(',', '.', $number);
        return number_format($number, 2, '.', '');
    }

    public function isPaymentSignatureEqualsGeneratedSignature($paymentSignature, $generatedSignature)
    {
        return ($paymentSignature == $generatedSignature);
    }

    public function isFraud($generatedAntiFraudHash, $antiFraudHash)
    {
        return !($generatedAntiFraudHash == $antiFraudHash);
    }

    public function generateAntiFraudHash($cartId, $paymentMethod, $cartDate)
    {
        return md5($cartId . $paymentMethod . $cartDate);
    }

    /**
    * Check that this payment option is still available in case the customer
    * changed his address just before the end of the checkout process
    * @return boolean
    */
    public function isAuthorized()
    {
        $isAuthorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == 'pbb06') {
                $isAuthorized = true;
                break;
            }
        }

        return $isAuthorized;
    }

    public function generateMd5sig($paymentResponse)
    {
        $merchantId = Configuration::get('SKRILL_GENERAL_MERCHANTID');
        $secretWord = Tools::strtoupper(Configuration::get('SKRILL_GENERAL_SECRETWORD'));
        $transactionId = $paymentResponse['transaction_id'];
        $mbAmount = $paymentResponse['mb_amount'];
        $mbCurrency = $paymentResponse['mb_currency'];
        $status = $paymentResponse['status'];
        $string = $merchantId.$transactionId.$secretWord.$mbAmount.$mbCurrency.$status;

        return Tools::strtoupper(md5($string));
    }

    public function processFraudPayment($paymentResponse)
    {
        $cartId = $this->context->cart->id;
        $refId = '';
        PrestaShopLogger::addLog('pbb06 - process refund (fraud payment)', 3, null, 'Cart', $cartId, true);

        $refundResult = $this->refundOrder($paymentResponse, $refId);

        $refundStatus = (string) $refundResult->status;
        if ($refundStatus == $this->processedStatus) {
            PrestaShopLogger::addLog('pbb06 - payment is fraud and refunded', 3, null, 'Cart', $cartId, true);
        } else {
            PrestaShopLogger::addLog('pbb06 - payment is fraud but not refunded', 3, null, 'Cart', $cartId, true);
        }

        return $refundStatus;
    }

    public function getOrderByTransactionId($transactionId)
    {
        $sql = "SELECT * FROM pbb06_order_ref WHERE transaction_id ='".pSQL($transactionId)."'";
        $order = Db::getInstance()->getRow($sql);

        return $order;
    }

    private function getFrontendPaymentLocale($paymentMethod)
    {
        switch ($paymentMethod) {
            case 'SKRILL_FRONTEND_PM_FLEXIBLE':
                if ($this->l('SKRILL_FRONTEND_PM_FLEXIBLE') == "SKRILL_FRONTEND_PM_FLEXIBLE") {
                    $paymentLocale = "Pay By pbb06";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_FLEXIBLE');
                }
                break;
            case 'SKRILL_FRONTEND_PM_WLT':
                if ($this->l('SKRILL_FRONTEND_PM_WLT') == "SKRILL_FRONTEND_PM_WLT") {
                    $paymentLocale = "pbb06 Wallet";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_WLT');
                }
                break;
            case 'SKRILL_FRONTEND_PM_PSC':
                if ($this->l('SKRILL_FRONTEND_PM_PSC') == "SKRILL_FRONTEND_PM_PSC") {
                    $paymentLocale = "Paysafecard";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_PSC');
                }
                break;
            case 'SKRILL_FRONTEND_PM_PCH':
                if ($this->l('SKRILL_FRONTEND_PM_PCH') == "SKRILL_FRONTEND_PM_PCH") {
                    $paymentLocale = "Paysafecash";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_PCH');
                }
                break;
            case 'SKRILL_FRONTEND_PM_ACC':
                if ($this->l('SKRILL_FRONTEND_PM_ACC') == "SKRILL_FRONTEND_PM_ACC") {
                    $paymentLocale = "Credit Card / Visa, Mastercard";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_ACC');
                }
                break;
            case 'SKRILL_FRONTEND_PM_VSA':
                if ($this->l('SKRILL_FRONTEND_PM_VSA') == "SKRILL_FRONTEND_PM_VSA") {
                    $paymentLocale = "Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_VSA');
                }
                break;
            case 'SKRILL_FRONTEND_PM_MSC':
                if ($this->l('SKRILL_FRONTEND_PM_MSC') == "SKRILL_FRONTEND_PM_MSC") {
                    $paymentLocale = "MasterCard";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_MSC');
                }
                break;
            case 'SKRILL_FRONTEND_PM_MAE':
                if ($this->l('SKRILL_FRONTEND_PM_MAE') == "SKRILL_FRONTEND_PM_MAE") {
                    $paymentLocale = "Maestro";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_MAE');
                }
                break;
            case 'SKRILL_FRONTEND_PM_GCB':
                if ($this->l('SKRILL_FRONTEND_PM_GCB') == "SKRILL_FRONTEND_PM_GCB") {
                    $paymentLocale = "Carte Bleue by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_GCB');
                }
                break;
            case 'SKRILL_FRONTEND_PM_DNK':
                if ($this->l('SKRILL_FRONTEND_PM_DNK') == "SKRILL_FRONTEND_PM_DNK") {
                    $paymentLocale = "Dankort by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_DNK');
                }
                break;
            case 'SKRILL_FRONTEND_PM_PSP':
                if ($this->l('SKRILL_FRONTEND_PM_PSP') == "SKRILL_FRONTEND_PM_PSP") {
                    $paymentLocale = "PostePay by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_PSP');
                }
                break;
            case 'SKRILL_FRONTEND_PM_CSI':
                if ($this->l('SKRILL_FRONTEND_PM_CSI') == "SKRILL_FRONTEND_PM_CSI") {
                    $paymentLocale = "CartaSi by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_CSI');
                }
                break;
            case 'SKRILL_FRONTEND_PM_OBT':
                if ($this->l('SKRILL_FRONTEND_PM_OBT') == "SKRILL_FRONTEND_PM_OBT") {
                    $paymentLocale = "Rapid Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_OBT');
                }
                break;
            case 'SKRILL_FRONTEND_PM_GIR':
                if ($this->l('SKRILL_FRONTEND_PM_GIR') == "SKRILL_FRONTEND_PM_GIR") {
                    $paymentLocale = "Giropay";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_GIR');
                }
                break;
            case 'SKRILL_FRONTEND_PM_DID':
                if ($this->l('SKRILL_FRONTEND_PM_DID') == "SKRILL_FRONTEND_PM_DID") {
                    $paymentLocale = "Direct Debit / ELV";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_DID');
                }
                break;
            case 'SKRILL_FRONTEND_PM_SFT':
                if ($this->l('SKRILL_FRONTEND_PM_SFT') == "SKRILL_FRONTEND_PM_SFT") {
                    $paymentLocale = "Klarna";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_SFT');
                }
                break;
            case 'SKRILL_FRONTEND_PM_EBT':
                if ($this->l('SKRILL_FRONTEND_PM_EBT') == "SKRILL_FRONTEND_PM_EBT") {
                    $paymentLocale = "Nordea Solo";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_EBT');
                }
                break;
            case 'SKRILL_FRONTEND_PM_IDL':
                if ($this->l('SKRILL_FRONTEND_PM_IDL') == "SKRILL_FRONTEND_PM_IDL") {
                    $paymentLocale = "iDEAL";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_IDL');
                }
                break;
            case 'SKRILL_FRONTEND_PM_NPY':
                if ($this->l('SKRILL_FRONTEND_PM_NPY') == "SKRILL_FRONTEND_PM_NPY") {
                    $paymentLocale = "EPS (Netpay)";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_NPY');
                }
                break;
            case 'SKRILL_FRONTEND_PM_PLI':
                if ($this->l('SKRILL_FRONTEND_PM_PLI') == "SKRILL_FRONTEND_PM_PLI") {
                    $paymentLocale = "POLi";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_PLI');
                }
                break;
            case 'SKRILL_FRONTEND_PM_PWY':
                if ($this->l('SKRILL_FRONTEND_PM_PWY') == "SKRILL_FRONTEND_PM_PWY") {
                    $paymentLocale = "Przelewy24";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_PWY');
                }
                break;
            case 'SKRILL_FRONTEND_PM_EPY':
                if ($this->l('SKRILL_FRONTEND_PM_EPY') == "SKRILL_FRONTEND_PM_EPY") {
                    $paymentLocale = "ePay.bg";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_EPY');
                }
                break;
            case 'SKRILL_FRONTEND_PM_GLU':
                if ($this->l('SKRILL_FRONTEND_PM_GLU') == "SKRILL_FRONTEND_PM_GLU") {
                    $paymentLocale = "Trustly";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_GLU');
                }
                break;
            case 'SKRILL_FRONTEND_PM_ALI':
                if ($this->l('SKRILL_FRONTEND_PM_ALI') == "SKRILL_FRONTEND_PM_ALI") {
                    $paymentLocale = "Alipay";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_ALI');
                }
                break;
            case 'SKRILL_FRONTEND_PM_NTL':
                if ($this->l('SKRILL_FRONTEND_PM_NTL') == "SKRILL_FRONTEND_PM_NTL") {
                    $paymentLocale = "Neteller";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_NTL');
                }
                break;
            case 'SKRILL_FRONTEND_PM_ADB':
                if ($this->l('SKRILL_FRONTEND_PM_ADB') == "SKRILL_FRONTEND_PM_ADB") {
                    $paymentLocale = "Direct Bank Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_ADB');
                }
                break;
            case 'SKRILL_FRONTEND_PM_AOB':
                if ($this->l('SKRILL_FRONTEND_PM_AOB') == "SKRILL_FRONTEND_PM_AOB") {
                    $paymentLocale = "Manual Bank Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_AOB');
                }
                break;
            case 'SKRILL_FRONTEND_PM_ACI':
                if ($this->l('SKRILL_FRONTEND_PM_ACI') == "SKRILL_FRONTEND_PM_ACI") {
                    $paymentLocale = "Cash / Invoice";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_ACI');
                }
                break;
            case 'SKRILL_FRONTEND_PM_AUP':
                if ($this->l('SKRILL_FRONTEND_PM_AUP') == "SKRILL_FRONTEND_PM_AUP") {
                    $paymentLocale = "Unionpay";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_AUP');
                }
                break;
            case 'SKRILL_FRONTEND_PM_BTC':
                if ($this->l('SKRILL_FRONTEND_PM_BTC') == "SKRILL_FRONTEND_PM_BTC") {
                    $paymentLocale = "Bitcoin";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_BTC');
                }
                break;
            default:
                if ($this->l('SKRILL_FRONTEND_PM_FLEXIBLE') == "SKRILL_FRONTEND_PM_FLEXIBLE") {
                    $paymentLocale = "All Cards and Alternative Payment Methods";
                } else {
                    $paymentLocale = $this->l('SKRILL_FRONTEND_PM_FLEXIBLE');
                }
                break;
        }

        return $paymentLocale;
    }

    private function getBackendPaymentLocale($paymentMethod)
    {
        switch ($paymentMethod) {
            case 'SKRILL_BACKEND_PM_FLEXIBLE':
                if ($this->l('SKRILL_BACKEND_PM_FLEXIBLE') == "SKRILL_BACKEND_PM_FLEXIBLE") {
                    $paymentLocale = "All Cards and Alternative Payment Methods";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_FLEXIBLE');
                }
                break;
            case 'SKRILL_BACKEND_PM_WLT':
                if ($this->l('SKRILL_BACKEND_PM_WLT') == "SKRILL_BACKEND_PM_WLT") {
                    $paymentLocale = "pbb06 Wallet";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_WLT');
                }
                break;
            case 'SKRILL_BACKEND_PM_PSC':
                if ($this->l('SKRILL_BACKEND_PM_PSC') == "SKRILL_BACKEND_PM_PSC") {
                    $paymentLocale = "Paysafecard";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_PSC');
                }
                break;
            case 'SKRILL_BACKEND_PM_PCH':
                if ($this->l('SKRILL_BACKEND_PM_PCH') == "SKRILL_BACKEND_PM_PCH") {
                    $paymentLocale = "Paysafecash";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_PCH');
                }
                break;
            case 'SKRILL_BACKEND_PM_ACC':
                if ($this->l('SKRILL_BACKEND_PM_ACC') == "SKRILL_BACKEND_PM_ACC") {
                    $paymentLocale = "Credit Card / Visa, Mastercard";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_ACC');
                }
                break;
            case 'SKRILL_BACKEND_PM_VSA':
                if ($this->l('SKRILL_BACKEND_PM_VSA') == "SKRILL_BACKEND_PM_VSA") {
                    $paymentLocale = "Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_VSA');
                }
                break;
            case 'SKRILL_BACKEND_PM_MSC':
                if ($this->l('SKRILL_BACKEND_PM_MSC') == "SKRILL_BACKEND_PM_MSC") {
                    $paymentLocale = "MasterCard";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_MSC');
                }
                break;
            case 'SKRILL_BACKEND_PM_AMX':
                if ($this->l('SKRILL_BACKEND_PM_AMX') == "SKRILL_BACKEND_PM_AMX") {
                    $paymentLocale = "American Express";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_AMX');
                }
                break;
            case 'SKRILL_BACKEND_PM_GCB':
                if ($this->l('SKRILL_BACKEND_PM_GCB') == "SKRILL_BACKEND_PM_GCB") {
                    $paymentLocale = "Carte Bleue by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_GCB');
                }
                break;
            case 'SKRILL_BACKEND_PM_DNK':
                if ($this->l('SKRILL_BACKEND_PM_DNK') == "SKRILL_BACKEND_PM_DNK") {
                    $paymentLocale = "Dankort by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_DNK');
                }
                break;
            case 'SKRILL_BACKEND_PM_PSP':
                if ($this->l('SKRILL_BACKEND_PM_PSP') == "SKRILL_BACKEND_PM_PSP") {
                    $paymentLocale = "PostePay by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_PSP');
                }
                break;
            case 'SKRILL_BACKEND_PM_CSI':
                if ($this->l('SKRILL_BACKEND_PM_CSI') == "SKRILL_BACKEND_PM_CSI") {
                    $paymentLocale = "CartaSi by Visa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_CSI');
                }
                break;
            case 'SKRILL_BACKEND_PM_OBT':
                if ($this->l('SKRILL_BACKEND_PM_OBT') == "SKRILL_BACKEND_PM_OBT") {
                    $paymentLocale = "Rapid Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_OBT');
                }
                break;
            case 'SKRILL_BACKEND_PM_GIR':
                if ($this->l('SKRILL_BACKEND_PM_GIR') == "SKRILL_BACKEND_PM_GIR") {
                    $paymentLocale = "Giropay";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_GIR');
                }
                break;
            case 'SKRILL_BACKEND_PM_DID':
                if ($this->l('SKRILL_BACKEND_PM_DID') == "SKRILL_BACKEND_PM_DID") {
                    $paymentLocale = "Direct Debit / ELV";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_DID');
                }
                break;
            case 'SKRILL_BACKEND_PM_SFT':
                if ($this->l('SKRILL_BACKEND_PM_SFT') == "SKRILL_BACKEND_PM_SFT") {
                    $paymentLocale = "Klarna";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_SFT');
                }
                break;
            case 'SKRILL_BACKEND_PM_EBT':
                if ($this->l('SKRILL_BACKEND_PM_EBT') == "SKRILL_BACKEND_PM_EBT") {
                    $paymentLocale = "Nordea Solo";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_EBT');
                }
                break;
            case 'SKRILL_BACKEND_PM_IDL':
                if ($this->l('SKRILL_BACKEND_PM_IDL') == "SKRILL_BACKEND_PM_IDL") {
                    $paymentLocale = "iDEAL";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_IDL');
                }
                break;
            case 'SKRILL_BACKEND_PM_NPY':
                if ($this->l('SKRILL_BACKEND_PM_NPY') == "SKRILL_BACKEND_PM_NPY") {
                    $paymentLocale = "EPS (Netpay)";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_NPY');
                }
                break;
            case 'SKRILL_BACKEND_PM_PLI':
                if ($this->l('SKRILL_BACKEND_PM_PLI') == "SKRILL_BACKEND_PM_PLI") {
                    $paymentLocale = "POLi";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_PLI');
                }
                break;
            case 'SKRILL_BACKEND_PM_PWY':
                if ($this->l('SKRILL_BACKEND_PM_PWY') == "SKRILL_BACKEND_PM_PWY") {
                    $paymentLocale = "Przelewy24";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_PWY');
                }
                break;
            case 'SKRILL_BACKEND_PM_EPY':
                if ($this->l('SKRILL_BACKEND_PM_EPY') == "SKRILL_BACKEND_PM_EPY") {
                    $paymentLocale = "ePay.bg";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_EPY');
                }
                break;
            case 'SKRILL_BACKEND_PM_GLU':
                if ($this->l('SKRILL_BACKEND_PM_GLU') == "SKRILL_BACKEND_PM_GLU") {
                    $paymentLocale = "Trustly";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_GLU');
                }
                break;
            case 'SKRILL_BACKEND_PM_ALI':
                if ($this->l('SKRILL_BACKEND_PM_ALI') == "SKRILL_BACKEND_PM_ALI") {
                    $paymentLocale = "Alipay";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_ALI');
                }
                break;
            case 'SKRILL_BACKEND_PM_NTL':
                if ($this->l('SKRILL_BACKEND_PM_NTL') == "SKRILL_BACKEND_PM_NTL") {
                    $paymentLocale = "Neteller";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_NTL');
                }
                break;
            case 'SKRILL_BACKEND_PM_ADB':
                if ($this->l('SKRILL_BACKEND_PM_ADB') == "SKRILL_BACKEND_PM_ADB") {
                    $paymentLocale = "Direct Bank Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_ADB');
                }
                break;
            case 'SKRILL_BACKEND_PM_AOB':
                if ($this->l('SKRILL_BACKEND_PM_AOB') == "SKRILL_BACKEND_PM_AOB") {
                    $paymentLocale = "Manual Bank Transfer";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_AOB');
                }
                break;
            case 'SKRILL_BACKEND_PM_ACI':
                if ($this->l('SKRILL_BACKEND_PM_ACI') == "SKRILL_BACKEND_PM_ACI") {
                    $paymentLocale = "Cash / Invoice";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_ACI');
                }
                break;
            case 'SKRILL_BACKEND_PM_AUP':
                if ($this->l('SKRILL_BACKEND_PM_AUP') == "SKRILL_BACKEND_PM_AUP") {
                    $paymentLocale = "Unionpay";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_AUP');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_REDLINK':
                if ($this->l('SKRILL_BACKEND_AB_ACI_REDLINK') == "SKRILL_BACKEND_AB_ACI_REDLINK") {
                    $paymentLocale = "RedLink";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_REDLINK');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_PAGOFACIL':
                if ($this->l('SKRILL_BACKEND_AB_ACI_PAGOFACIL') == "SKRILL_BACKEND_AB_ACI_PAGOFACIL") {
                    $paymentLocale = "Pago Fácil";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_PAGOFACIL');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_BOLETOBANCARIO':
                if ($this->l('SKRILL_BACKEND_AB_ACI_BOLETOBANCARIO') == "SKRILL_BACKEND_AB_ACI_BOLETOBANCARIO") {
                    $paymentLocale = "Boleto Bancário";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_BOLETOBANCARIO');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_SERVIPAG':
                if ($this->l('SKRILL_BACKEND_AB_ACI_SERVIPAG') == "SKRILL_BACKEND_AB_ACI_SERVIPAG") {
                    $paymentLocale = "Servi Pag";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_SERVIPAG');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_EFECTY':
                if ($this->l('SKRILL_BACKEND_AB_ACI_EFECTY') == "SKRILL_BACKEND_AB_ACI_EFECTY") {
                    $paymentLocale = "Efecty";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_EFECTY');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_DAVIVIENDA':
                if ($this->l('SKRILL_BACKEND_AB_ACI_DAVIVIENDA') == "SKRILL_BACKEND_AB_ACI_DAVIVIENDA") {
                    $paymentLocale = "Davivienda";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_DAVIVIENDA');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_EXITO':
                if ($this->l('SKRILL_BACKEND_AB_ACI_EXITO') == "SKRILL_BACKEND_AB_ACI_EXITO") {
                    $paymentLocale = "Éxito";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_EXITO');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_BANCODEOCCIDENTE':
                if ($this->l('SKRILL_BACKEND_AB_ACI_BANCODEOCCIDENTE') == "SKRILL_BACKEND_AB_ACI_BANCODEOCCIDENTE") {
                    $paymentLocale = "Banco de Occidente";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_BANCODEOCCIDENTE');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_CARULLA':
                if ($this->l('SKRILL_BACKEND_AB_ACI_CARULLA') == "SKRILL_BACKEND_AB_ACI_CARULLA") {
                    $paymentLocale = "Carulla";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_CARULLA');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_EDEQ':
                if ($this->l('SKRILL_BACKEND_AB_ACI_EDEQ') == "SKRILL_BACKEND_AB_ACI_EDEQ") {
                    $paymentLocale = "EDEQ";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_EDEQ');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_SURTIMAX':
                if ($this->l('SKRILL_BACKEND_AB_ACI_SURTIMAX') == "SKRILL_BACKEND_AB_ACI_SURTIMAX") {
                    $paymentLocale = "SurtiMax";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_SURTIMAX');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_BBVABANCOMER':
                if ($this->l('SKRILL_BACKEND_AB_ACI_BBVABANCOMER') == "SKRILL_BACKEND_AB_ACI_BBVABANCOMER") {
                    $paymentLocale = "BBVA Bancomer";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_BBVABANCOMER');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_OXXO':
                if ($this->l('SKRILL_BACKEND_AB_ACI_OXXO') == "SKRILL_BACKEND_AB_ACI_OXXO") {
                    $paymentLocale = "OXXO";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_OXXO');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_BANAMEX':
                if ($this->l('SKRILL_BACKEND_AB_ACI_BANAMEX') == "SKRILL_BACKEND_AB_ACI_BANAMEX") {
                    $paymentLocale = "Banamex";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_BANAMEX');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_BANCOSANTANDER':
                if ($this->l('SKRILL_BACKEND_AB_ACI_BANCOSANTANDER') == "SKRILL_BACKEND_AB_ACI_BANCOSANTANDER") {
                    $paymentLocale = "Banco Santander";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_BANCOSANTANDER');
                }
                break;
            case 'SKRILL_BACKEND_AB_ACI_REDPAGOS':
                if ($this->l('SKRILL_BACKEND_AB_ACI_REDPAGOS') == "SKRILL_BACKEND_AB_ACI_REDPAGOS") {
                    $paymentLocale = "Redpagos";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ACI_REDPAGOS');
                }
                break;
            case 'SKRILL_BACKEND_AB_ADB_BANCOSANTANDERRIO':
                if ($this->l('SKRILL_BACKEND_AB_ADB_BANCOSANTANDERRIO') =="SKRILL_BACKEND_AB_ADB_BANCOSANTANDERRIO") {
                    $paymentLocale = "Banco Santander Río";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ADB_BANCOSANTANDERRIO');
                }
                break;
            case 'SKRILL_BACKEND_AB_ADB_BANCOITAU':
                if ($this->l('SKRILL_BACKEND_AB_ADB_BANCOITAU') == "SKRILL_BACKEND_AB_ADB_BANCOITAU") {
                    $paymentLocale = "Banco Itaú";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ADB_BANCOITAU');
                }
                break;
            case 'SKRILL_BACKEND_AB_ADB_BANCODOBRASIL':
                if ($this->l('SKRILL_BACKEND_AB_ADB_BANCODOBRASIL') == "SKRILL_BACKEND_AB_ADB_BANCODOBRASIL") {
                    $paymentLocale = "Banco do Brasil";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ADB_BANCODOBRASIL');
                }
                break;
            case 'SKRILL_BACKEND_AB_ADB_BANCOBRADESCO':
                if ($this->l('SKRILL_BACKEND_AB_ADB_BANCOBRADESCO') == "SKRILL_BACKEND_AB_ADB_BANCOBRADESCO") {
                    $paymentLocale = "Banco Bradesco";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_ADB_BANCOBRADESCO');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_HSBC':
                if ($this->l('SKRILL_BACKEND_AB_AOB_HSBC') == "SKRILL_BACKEND_AB_AOB_HSBC") {
                    $paymentLocale = "HSBC";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_HSBC');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_CAIXA':
                if ($this->l('SKRILL_BACKEND_AB_AOB_CAIXA') == "SKRILL_BACKEND_AB_AOB_CAIXA") {
                    $paymentLocale = "Caixa";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_CAIXA');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_SANTANDER':
                if ($this->l('SKRILL_BACKEND_AB_AOB_SANTANDER') == "SKRILL_BACKEND_AB_AOB_SANTANDER") {
                    $paymentLocale = "Santander";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_SANTANDER');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_PSEI':
                if ($this->l('SKRILL_BACKEND_AB_AOB_PSEI') == "SKRILL_BACKEND_AB_AOB_PSEI") {
                    $paymentLocale = "PSEi";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_PSEI');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_WEBPAY':
                if ($this->l('SKRILL_BACKEND_AB_AOB_WEBPAY') == "SKRILL_BACKEND_AB_AOB_WEBPAY") {
                    $paymentLocale = "WebPay";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_WEBPAY');
                }
                break;
            case 'SKRILL_BACKEND_AB_AOB_BANCOLOMBIA':
                if ($this->l('SKRILL_BACKEND_AB_AOB_BANCOLOMBIA') == "SKRILL_BACKEND_AB_AOB_BANCOLOMBIA") {
                    $paymentLocale = "Bancolombia";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_AB_AOB_BANCOLOMBIA');
                }
                break;
            case 'SKRILL_BACKEND_PM_BTC':
                if ($this->l('SKRILL_BACKEND_PM_BTC') == "SKRILL_BACKEND_PM_BTC") {
                    $paymentLocale = "Bitcoin";
                } else {
                    $paymentLocale = $this->l('SKRILL_BACKEND_PM_BTC');
                }
                break;
            default:
                    $paymentLocale = "UNDEFINED";

                break;
        }

        return $paymentLocale;
    }

    private function getTrnStatusLocale($status)
    {
        switch ($status) {
            case 'BACKEND_TT_PROCESSED':
                if ($this->l('BACKEND_TT_PROCESSED') == "BACKEND_TT_PROCESSED") {
                    $trnStatus = "Processed";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_PROCESSED');
                }
                break;
            case 'BACKEND_TT_PENDING':
                if ($this->l('BACKEND_TT_PENDING') == "BACKEND_TT_PENDING") {
                    $trnStatus = "Pending";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_PENDING');
                }
                break;
            case 'BACKEND_TT_CANCELLED':
                if ($this->l('BACKEND_TT_CANCELLED') == "BACKEND_TT_CANCELLED") {
                    $trnStatus = "Cancelled";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_CANCELLED');
                }
                break;
            case 'BACKEND_TT_FAILED':
                if ($this->l('BACKEND_TT_FAILED') == "BACKEND_TT_FAILED") {
                    $trnStatus = "Failed";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_FAILED');
                }
                break;
            case 'BACKEND_TT_CHARGEBACK':
                if ($this->l('BACKEND_TT_CHARGEBACK') == "BACKEND_TT_CHARGEBACK") {
                    $trnStatus = "Chargeback";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_CHARGEBACK');
                }
                break;
            case 'BACKEND_TT_REFUNDED':
                if ($this->l('BACKEND_TT_REFUNDED') == "BACKEND_TT_REFUNDED") {
                    $trnStatus = "Refund successfull";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_REFUNDED');
                }
                break;
            case 'BACKEND_TT_REFUNDED_PENDING':
                if ($this->l('BACKEND_TT_REFUNDED_PENDING') == "BACKEND_TT_REFUNDED_PENDING") {
                    $trnStatus = "Refund pending";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_REFUNDED_PENDING');
                }
                break;
            case 'BACKEND_TT_REFUNDED_FAILED':
                if ($this->l('BACKEND_TT_REFUNDED_FAILED') == "BACKEND_TT_REFUNDED_FAILED") {
                    $trnStatus = "Refund failed";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_REFUNDED_FAILED');
                }
                break;
            case 'BACKEND_TT_FRAUD':
                if ($this->l('BACKEND_TT_FRAUD') == "BACKEND_TT_FRAUD") {
                    $trnStatus = "was considered fraudulent";
                } else {
                    $trnStatus = $this->l('BACKEND_TT_FRAUD');
                }
                break;
            case 'ERROR_GENERAL_ABANDONED_BYUSER':
                if ($this->l('ERROR_GENERAL_ABANDONED_BYUSER') == "ERROR_GENERAL_ABANDONED_BYUSER") {
                    $trnStatus = "Abandoned by user";
                } else {
                    $trnStatus = $this->l('ERROR_GENERAL_ABANDONED_BYUSER');
                }
                break;
            default:
                if ($this->l('ERROR_GENERAL_ABANDONED_BYUSER') == "ERROR_GENERAL_ABANDONED_BYUSER") {
                    $trnStatus = "Abandoned by user";
                } else {
                    $trnStatus = $this->l('ERROR_GENERAL_ABANDONED_BYUSER');
                }
                break;
        }

        return $trnStatus;
    }

    public function getLocaleErrorMapping($errorIdentifier)
    {
        switch ($errorIdentifier) {
            case 'ERROR_GENERAL_NORESPONSE':
                if ($this->l('ERROR_GENERAL_NORESPONSE') == "ERROR_GENERAL_NORESPONSE") {
                    $returnMessage = "Unfortunately, the confirmation of your payment failed.
                    Please contact your merchant for clarification.";
                } else {
                    $returnMessage = $this->l('ERROR_GENERAL_NORESPONSE');
                }
                break;
            case 'ERROR_GENERAL_FRAUD_DETECTION':
                if ($this->l('ERROR_GENERAL_FRAUD_DETECTION') == "ERROR_GENERAL_FRAUD_DETECTION") {
                    $returnMessage = "Unfortunately, there was an error while processing your order.
                    In case a payment has been made, it will be automatically refunded.";
                } else {
                    $returnMessage = $this->l('ERROR_GENERAL_FRAUD_DETECTION');
                }
                break;
            case 'SKRILL_ERROR_01':
                if ($this->l('SKRILL_ERROR_01') == "SKRILL_ERROR_01") {
                    $returnMessage = "Referred by card issuer";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_01');
                }
                break;
            case 'SKRILL_ERROR_02':
                if ($this->l('SKRILL_ERROR_02') == "SKRILL_ERROR_02") {
                    $returnMessage = "Invalid Merchant";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_02');
                }
                break;
            case 'SKRILL_ERROR_03':
                if ($this->l('SKRILL_ERROR_03') == "SKRILL_ERROR_03") {
                    $returnMessage = "Stolen card";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_03');
                }
                break;
            case 'SKRILL_ERROR_04':
                if ($this->l('SKRILL_ERROR_04') == "SKRILL_ERROR_04") {
                    $returnMessage = "Declined by customer's Card Issuer";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_04');
                }
                break;
            case 'SKRILL_ERROR_05':
                if ($this->l('SKRILL_ERROR_05') == "SKRILL_ERROR_05") {
                    $returnMessage = "Insufficient funds";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_05');
                }
                break;
            case 'SKRILL_ERROR_08':
                if ($this->l('SKRILL_ERROR_08') == "SKRILL_ERROR_08") {
                    $returnMessage = "PIN tries exceeded - card blocked";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_08');
                }
                break;
            case 'SKRILL_ERROR_09':
                if ($this->l('SKRILL_ERROR_09') == "SKRILL_ERROR_09") {
                    $returnMessage = "Invalid Transaction";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_09');
                }
                break;
            case 'SKRILL_ERROR_10':
                if ($this->l('SKRILL_ERROR_10') == "SKRILL_ERROR_10") {
                    $returnMessage = "Transaction frequency limit exceeded";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_10');
                }
                break;
            case 'SKRILL_ERROR_12':
                if ($this->l('SKRILL_ERROR_12') == "SKRILL_ERROR_12") {
                    $returnMessage = "Invalid credit card or bank account";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_12');
                }
                break;
            case 'SKRILL_ERROR_15':
                if ($this->l('SKRILL_ERROR_15') == "SKRILL_ERROR_15") {
                    $returnMessage = "Duplicate transaction";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_15');
                }
                break;
            case 'SKRILL_ERROR_19':
                if ($this->l('SKRILL_ERROR_19') == "SKRILL_ERROR_19") {
                    $returnMessage = "Unknown failure reason. Try again";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_19');
                }
                break;
            case 'SKRILL_ERROR_24':
                if ($this->l('SKRILL_ERROR_24') == "SKRILL_ERROR_24") {
                    $returnMessage = "Card expired";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_24');
                }
                break;
            case 'SKRILL_ERROR_28':
                if ($this->l('SKRILL_ERROR_28') == "SKRILL_ERROR_28") {
                    $returnMessage = "Lost/Stolen card";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_28');
                }
                break;
            case 'SKRILL_ERROR_32':
                if ($this->l('SKRILL_ERROR_32') == "SKRILL_ERROR_32") {
                    $returnMessage = "Card Security Code check failed";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_32');
                }
                break;
            case 'SKRILL_ERROR_37':
                if ($this->l('SKRILL_ERROR_37') == "SKRILL_ERROR_37") {
                    $returnMessage = "Card restricted by card issuer";
                } else {
                    $returnMessage = $this->l('SKRILL_ERROR_37');
                }
                break;
            case 'SKRILL_ERROR_38':
                if ($this->l('SKRILL_ERROR_38') == "SKRILL_ERROR_38") {
                    $returnMessage = "Security violation";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_38');
                }
                break;
            case 'SKRILL_ERROR_42':
                if ($this->l('SKRILL_ERROR_42') == "SKRILL_ERROR_42") {
                    $returnMessage = "Card blocked by card issuer";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_42');
                }
                break;
            case 'SKRILL_ERROR_44':
                if ($this->l('SKRILL_ERROR_44') == "SKRILL_ERROR_44") {
                    $returnMessage = "Customer's issuing bank not available";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_44');
                }
                break;
            case 'SKRILL_ERROR_51':
                if ($this->l('SKRILL_ERROR_51') == "SKRILL_ERROR_51") {
                    $returnMessage = "Processing system error";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_51');
                }
                break;
            case 'SKRILL_ERROR_63':
                if ($this->l('SKRILL_ERROR_63') == "SKRILL_ERROR_63") {
                    $returnMessage = "Transaction not permitted to cardholder ";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_63');
                }
                break;
            case 'SKRILL_ERROR_70':
                if ($this->l('SKRILL_ERROR_70') == "SKRILL_ERROR_70") {
                    $returnMessage = "Customer failed to complete 3DS";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_70');
                }
                break;
            case 'SKRILL_ERROR_71':
                if ($this->l('SKRILL_ERROR_71') == "SKRILL_ERROR_71") {
                    $returnMessage = "Customer failed SMS verification";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_71');
                }
                break;
            case 'SKRILL_ERROR_80':
                if ($this->l('SKRILL_ERROR_80') == "SKRILL_ERROR_80") {
                    $returnMessage = "Fraud engine declined";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_80');
                }
                break;
            case 'SKRILL_ERROR_98':
                if ($this->l('SKRILL_ERROR_98') == "SKRILL_ERROR_98") {
                    $returnMessage = "Error in communication with provider";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_98');
                }
                break;
            case 'SKRILL_ERROR_99_GENERAL':
                if ($this->l('SKRILL_ERROR_99_GENERAL') == "SKRILL_ERROR_99_GENERAL") {
                    $returnMessage = "Failure reason not specified";
                } else {
                    $returnMessage =  $this->l('SKRILL_ERROR_99_GENERAL');
                }
                break;
            default:
                if ($this->l('ERROR_GENERAL_REDIRECT') == "ERROR_GENERAL_REDIRECT") {
                    $returnMessage = "Error before redirect";
                } else {
                    $returnMessage =  $this->l('ERROR_GENERAL_REDIRECT');
                }
                break;
        }

        return $returnMessage;
    }

    

    public function getContent()
    {
        $shopDomainSsl = Tools::getShopDomainSsl(true, true);
        $backOfficeJsUrl = $shopDomainSsl.__PS_BASE_URI__.'modules/'.$this->name.'/views/js/backoffice.js';
        $backOfficeCssUrl = $shopDomainSsl.__PS_BASE_URI__.'modules/'.$this->name.'/views/css/backoffice.css';

        $tplVars = array(
            'tabs' => $this->getConfigurationTabs(),
            'selectedTab' => $this->getSelectedTab(),
            'backOfficeJsUrl' => $backOfficeJsUrl,
            'backOfficeCssUrl' => $backOfficeCssUrl
        );

        if (isset($this->context->cookie->pbb06ConfigMessage)) {
            $tplVars['message']['success'] = $this->context->cookie->pbb06MessageSuccess;
            $tplVars['message']['text'] = $this->context->cookie->pbb06ConfigMessage;
            unset($this->context->cookie->pbb06ConfigMessage);
        } else {
            $tplVars['message'] = false;
        }

        $this->context->smarty->assign($tplVars);

        return $this->display(__FILE__, 'views/templates/admin/tabs.tpl');
    }

    protected function getAdminModuleLink()
    {
        $adminLink = $this->context->link->getAdminLink('AdminModules', false);
        $module = '&configure='.$this->name.'&tab_module='.$this->tab.'&module_name='.$this->name;
        $adminToken = Tools::getAdminTokenLite('AdminModules');

        return $adminLink.$module.'&token='.$adminToken;
    }

    protected function getConfigurationTabs()
    {
        $tabsLocale = $this->getTabsLocale();
        $tabs = array();

 
        $tabs[] = array(
            'id' => 'general_setting',
            'title' => $tabsLocale['pbb06Setting'],
            'content' => $this->getGeneralSettingTemplate()
        );

       

        return $tabs;
    }

    protected function getSelectedTab()
    {
        if ($this->selectedTab) {
            return $this->selectedTab;
        }

        if (Tools::getValue('selected_tab')) {
            return Tools::getValue('selected_tab');
        }

        return 'presentation';
    }

    /**
     * get pbb06 sign up url depend on language iso code
     * @return string
     */
    protected function getSignUpUrl()
    {
        $languageIsoCode = $this->context->language->iso_code;

        if (in_array($languageIsoCode, $this->supportedLanguages)) {
            return str_replace('lang=EN', 'lang=' . Tools::strtoupper($languageIsoCode), $this->pbb06SignUpUrl);
        }

        return $this->pbb06SignUpUrl;
    }


    protected function getGeneralSettingTemplate()
    {
        if (Tools::isSubmit('btnSubmit')) {
            $this->validateGeneralSetting();
            $this->selectedTab = 'general_setting';
        }

        $this->html .= $this->renderGeneralSettingForm();

        return $this->html;
    }

 
    protected function renderGeneralSettingForm()
	{
		$s = $this->getGeneralSetting();
		$webhookUrl = $this->context->link->getModuleLink($this->name, 'webhook', array(), true);

		$t =
		'<form action="'.Tools::htmlentitiesUTF8($_SERVER['REQUEST_URI']).'" method="post" autocomplete="off" enctype="multipart/form-data">
			<fieldset>
				<table border="0" width="760" cellpadding="0" cellspacing="0" id="form">
					<tr><td colspan="2"><h3>'.$this->l('Unified Checkout (CyberSource REST)').'</h3></td></tr>
					'.$this->settingRow($this->l('Test Mode'), $this->checkbox('pbb06_test', $s['test'])
						.' <small>'.$this->l('Test host').': '.Pbb06Config::HOST_TEST.' / '.$this->l('Live host').': '.Pbb06Config::HOST_LIVE.'</small>').'
					'.$this->settingRow($this->l('Merchant ID'), $this->textInput('pbb06_uc_merchant_id', $s['merchant_id'])).'
					'.$this->settingRow($this->l('REST certificate (.p12)'), '<input type="file" name="pbb06_cert_sign" accept=".p12" /><br /><small>'.$this->esc($s['cert_sign']).'</small>').'
					'.$this->settingRow($this->l('API Response MLE key (.p12)'), '<input type="file" name="pbb06_cert_mle" accept=".p12" /><br /><small>'.$this->esc($s['cert_mle']).'</small>').'
					'.$this->settingRow($this->l('Password of the .p12 files'), '<input type="password" name="pbb06_cert_password" value="" autocomplete="new-password" style="width: 300px;" /><br /><small>'
						.$this->esc($this->l('Only needed when uploading. It is not stored. When both files are saved, they are used instead of the shared secret below.')).'</small>').'
					'.$this->settingRow($this->l('REST Key ID'), $this->textInput('pbb06_uc_key_id', $s['key_id'])).'
					'.$this->settingRow($this->l('REST Shared Secret'), $this->secretInput('pbb06_uc_secret', $s['has_secret'])).'
					'.$this->settingRow($this->l('Sessions endpoint path'), $this->textInput('pbb06_uc_sessions_path', $s['sessions_path'])
						.'<br /><small>'.$this->l('Default').' '.Pbb06Config::DEFAULT_SESSIONS_PATH.' ('.$this->l('older integrations').': /up/v1/capture-contexts)</small>').'
					'.$this->settingRow($this->l('Client version (optional)'), $this->textInput('pbb06_uc_client_version', $s['client_version'])
						.'<br /><small>'.$this->l('Leave empty unless the bank asks for a specific version.').'</small>').'
					'.$this->settingRow($this->l('Payment processing'), $this->select('pbb06_uc_processing', $s['processing'], array(
						Pbb06Config::PROCESSING_AUTO => $this->l('Unified Checkout processes the payment and the OTP (recommended)'),
						Pbb06Config::PROCESSING_SERVER => $this->l('Shop server processes the payment and the OTP (only if the bank asks for it)'),
					))).'
					'.$this->settingRow($this->l('Transaction type'), $this->select('pbb06_uc_capture', $s['capture'], array(
						'sale' => $this->l('Sale (authorise and capture)'),
						'auth' => $this->l('Authorise only'),
					))).'
					'.$this->settingRow($this->l('3-D Secure'), $this->checkbox('pbb06_uc_3ds', $s['3ds'])
						.' <small>'.$this->l('Verifies the cardholder (OTP) before payment, in both processing modes.').'</small>').'
					'.$this->settingRow($this->l('Decision Manager'), $this->checkbox('pbb06_uc_dm', $s['dm'])).'
					'.$this->settingRow($this->l('Send instalment plan to bank'), $this->select('pbb06_uc_instalment_mode', $s['instalment_mode'], array(
						Pbb06Config::INSTALMENT_AUTO => $this->l('Yes - with the request of the selected processing mode'),
						Pbb06Config::INSTALMENT_SESSIONS => $this->l('Yes - always in the Unified Checkout session request (autoProcessing)'),
						Pbb06Config::INSTALMENT_PAYMENTS => $this->l('Yes - always in the Payments API request (server processing)'),
						Pbb06Config::INSTALMENT_NONE => $this->l('No - the bank identifies the plan by the merchant ID only (recommended)'),
					))).'
					'.$this->settingRow($this->l('Instalment JSON'), '<textarea name="pbb06_uc_instalment_json" style="width:460px; height:80px">'
						.$this->esc($s['instalment_json']).'</textarea><br /><small>'
						.$this->esc($this->l('Placeholders').': {months} = '.Pbb06Config::PLAN_MONTHS.', {instalment_amount}, {first_instalment_amount}, {total_amount}. '
							.$this->l('Use exactly the fields the bank confirms. Leave empty to restore the default.'))
						.'<br />'.$this->esc($this->l('Example for RM100.00').': '.$s['instalment_example'])
						.'</small>').'
					'.$this->settingRow($this->l('Minimum order amount (RM)'), $this->textInput('pbb06_uc_min_amount', $s['min_amount'])
						.'<br /><small>'.$this->l('The plan is hidden below this order total. 0 = no minimum. Leave empty to restore the default (500.00). Not used by legacy Secure Acceptance.').'</small>').'
					'.$this->settingRow($this->l('Declined payments'), $this->checkbox('pbb06_uc_decline_order', $s['decline_order'])
						.' '.$this->l('Create an order in "Payment error" status (previous behaviour)')).'

					<tr><td colspan="2"><h3>'.$this->l('Webhook').'</h3></td></tr>
					'.$this->settingRow($this->l('Webhook URL to register'), '<input type="text" readonly="readonly" value="'.$this->esc($webhookUrl).'" style="width:460px;" onclick="this.select()" />').'
					'.$this->settingRow($this->l('Digital signature Key ID'), $this->textInput('pbb06_wh_key_id', $s['wh_key_id'])).'
					'.$this->settingRow($this->l('Digital signature Key'), $this->secretInput('pbb06_wh_key', $s['has_wh_key'])).'
					'.$this->settingRow($this->l('MLE private key (PEM)'), '<textarea name="pbb06_wh_mle_key" autocomplete="off" spellcheck="false" style="width:460px; height:80px; font-family:monospace;" placeholder="'
						.$this->esc($s['has_mle_key'] ? $this->l('Saved - leave empty to keep') : '-----BEGIN PRIVATE KEY-----').'"></textarea><br /><small>'
						.$this->esc($this->l('Unified Checkout webhooks are encrypted (message-level encryption). Paste the RSA 2048 private key whose certificate is registered with CyberSource (POST /kms/egress/v2/keys-asym).'))
						.'</small>').'

					<tr><td colspan="2"><h3>'.$this->l('Legacy Secure Acceptance (rollback until go-live)').'</h3></td></tr>
					'.$this->settingRow($this->l('Use legacy Secure Acceptance'), $this->checkbox('pbb06_legacy_sa', $s['legacy'])
						.' <small>'.$this->l('Rollback switch. Remove after Unified Checkout go-live.').'</small>').'
					'.$this->settingRow($this->l('Key Name'), $this->textInput('pbb06_key_name', $s['key_name'])).'
					'.$this->settingRow($this->l('Access key'), $this->textInput('pbb06_access_key', $s['access_key'])).'
					'.$this->settingRow($this->l('Secret key'), $this->secretInput('pbb06_secret_key', $s['has_legacy_secret'])).'
					'.$this->settingRow($this->l('Profile ID'), $this->textInput('pbb06_profile_id', $s['profile_id'])).'

					<tr><td colspan="2" align="center"><input class="button" name="btnSubmit" value="'.$this->l('Update settings').'" type="submit" /></td></tr>
				</table>
			</fieldset>
		</form>';
		return $t;
	}

    protected function esc($value)
    {
        return htmlentities((string)$value, ENT_QUOTES, 'UTF-8');
    }

    protected function settingRow($label, $field)
    {
        return '<tr><td width="200" style="vertical-align: top; padding-top:6px;">'.$this->esc($label).'</td>'
            .'<td style="padding-bottom:15px;">'.$field.'</td></tr>';
    }

    protected function textInput($name, $value)
    {
        return '<input type="text" name="'.$name.'" value="'.$this->esc(Tools::getValue($name, $value)).'" style="width: 300px;" />';
    }

    /** Secrets are write-only: never echoed back into the page. */
    protected function secretInput($name, $isSaved)
    {
        $placeholder = $isSaved ? $this->l('Saved - leave empty to keep') : $this->l('Not set');
        return '<input type="password" name="'.$name.'" value="" autocomplete="new-password" placeholder="'.$this->esc($placeholder).'" style="width: 300px;" />';
    }

    protected function checkbox($name, $checked)
    {
        return '<input type="checkbox" name="'.$name.'"'.($checked ? ' checked="checked"' : '').' />';
    }

    protected function select($name, $value, array $options)
    {
        $html = '<select name="'.$name.'" style="width: 460px;">';
        foreach ($options as $key => $label) {
            $html .= '<option value="'.$this->esc($key).'"'.((string)$key === (string)$value ? ' selected="selected"' : '').'>'.$this->esc($label).'</option>';
        }
        return $html.'</select>';
    }

    protected function renderGeneralSettingForm2()
    {
	
        $locale = $this->getGeneralSettingLocale();

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $lang = new Language((int)Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        if (Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG')) {
            $helper->allow_employee_form_lang =  Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        } else {
            $helper->allow_employee_form_lang =  0;
        }
        $this->fields_form = array();
        $this->fields_form = $this->getGeneralSettingForm($locale);
        $helper->id = (int)Tools::getValue('id_carrier');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'btnSubmit';
        $helper->currentIndex = $this->getAdminModuleLink();
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = array(
            'fields_value' => $this->getGeneralSetting(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id
        );

        return $helper->generateForm($this->fields_form);
    }

    protected function getGeneralSettingForm($locale)
    {
        $getDisplayList = $this->getDisplayList($locale['display']);
        $generalForm = array();
        $generalForm[] = array(
            'form' => array(
                'input' => array(
                    $this->getTextForm('GENERAL_MERCHANTID', $locale['mid'], true),
                    $this->getTextForm('GENERAL_MERCHANTACCOUNT', $locale['merchant'], true),
                    $this->getTextForm('GENERAL_RECIPENT', $locale['recepient'], true),
                    $this->getTextForm('GENERAL_LOGOURL', $locale['logourl'], true),
                    $this->getTextForm('GENERAL_SHOPURL', $locale['shopurl']),
                    $this->getPasswordForm('GENERAL_APIPASS', $locale['apipass'], true),
                    $this->getPasswordForm('GENERAL_SECRETWORD', $locale['secretword'], true),
                    $this->getSelectForm('GENERAL_DISPLAY', $locale['display'], $getDisplayList),
                    $this->getTextForm('GENERAL_MERCHANTEMAIL', $locale['email']),
                ),
                'submit' => array(
                    'title' => $locale['save']
                )
            )
        );

        return $generalForm;
    }

    /**
     * Current values for the settings form. Secrets are reported only as "is set".
     */
    protected function getGeneralSetting()
    {
        return array(
            'test' => Pbb06Config::isTest(),
            'merchant_id' => Pbb06Config::get('UC_MERCHANT_ID', ''),
            'key_id' => Pbb06Config::get('UC_KEY_ID', ''),
            'has_secret' => Pbb06Config::get('UC_SECRET', '') !== '',
            'cert_sign' => $this->describeCertificate('CERT_SIGN'),
            'cert_mle' => $this->describeCertificate('CERT_MLE'),
            'sessions_path' => Pbb06Config::getSessionsPath(),
            'client_version' => Pbb06Config::get('UC_CLIENT_VERSION', ''),
            'processing' => Pbb06Config::get('UC_PROCESSING', Pbb06Config::PROCESSING_AUTO),
            'capture' => Pbb06Config::get('UC_CAPTURE', 'sale'),
            '3ds' => Pbb06Config::use3ds(),
            'dm' => Pbb06Config::useDecisionManager(),
            'instalment_mode' => Pbb06Config::getInstalmentMode(),
            'instalment_json' => Pbb06Config::getInstalmentJson(),
            'instalment_example' => json_encode(Pbb06Config::getInstalmentFragment(100)),
            'min_amount' => number_format(Pbb06Config::getMinimumAmount(), 2, '.', ''),
            'decline_order' => Pbb06Config::createOrderOnDecline(),
            'wh_key_id' => Pbb06Config::get('WH_KEY_ID', ''),
            'has_wh_key' => Pbb06Config::get('WH_KEY', '') !== '',
            'has_mle_key' => Pbb06Config::getMlePrivateKey() !== '',
            // legacy Secure Acceptance - REMOVE-AFTER-GO-LIVE
            'legacy' => Pbb06Config::isLegacyEnabled(),
            'key_name' => Pbb06Config::get('KEY_NAME', ''),
            'access_key' => Pbb06Config::get('ACCESS_KEY', ''),
            'has_legacy_secret' => Pbb06Config::get('SECRET_KEY', '') !== '',
            'profile_id' => Pbb06Config::get('PROFILE_ID', ''),
        );
    }

    /**
     * Validates everything first; saves nothing if any field is invalid.
     */
    protected function validateGeneralSetting()
    {
        $errors = array();
        $v = array();
        foreach (array('pbb06_uc_merchant_id', 'pbb06_uc_key_id', 'pbb06_uc_secret', 'pbb06_uc_sessions_path',
            'pbb06_uc_client_version', 'pbb06_uc_processing', 'pbb06_uc_capture', 'pbb06_uc_instalment_mode',
            'pbb06_uc_instalment_json', 'pbb06_uc_min_amount', 'pbb06_wh_key_id', 'pbb06_wh_key', 'pbb06_wh_mle_key', 'pbb06_key_name', 'pbb06_access_key',
            'pbb06_secret_key', 'pbb06_profile_id') as $field) {
            $v[$field] = trim((string)Tools::getValue($field, ''));
        }
        $legacy = Tools::getValue('pbb06_legacy_sa') ? 1 : 0;

        if ($v['pbb06_uc_merchant_id'] !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,60}$/', $v['pbb06_uc_merchant_id'])) {
            $errors[] = $this->l('Merchant ID may contain only letters, digits, - and _ (max 60).');
        }
        if ($v['pbb06_uc_key_id'] !== '' && !preg_match('/^[A-Za-z0-9\-]{8,64}$/', $v['pbb06_uc_key_id'])) {
            $errors[] = $this->l('REST Key ID looks invalid (expected the key serial number, e.g. a UUID).');
        }
        if ($v['pbb06_uc_secret'] !== '' && !$this->isBase64Key($v['pbb06_uc_secret'])) {
            $errors[] = $this->l('REST Shared Secret must be the base64 shared secret key from Business Center.');
        }
        $certificates = array();
        foreach (array('CERT_SIGN' => 'pbb06_cert_sign', 'CERT_MLE' => 'pbb06_cert_mle') as $configKey => $field) {
            if (empty($_FILES[$field]['tmp_name'])) {
                continue;
            }
            try {
                if ((int)$_FILES[$field]['size'] > 65536) {
                    throw new Pbb06Exception('The .p12 file is too large');
                }
                $certificates[$configKey] = Pbb06RestCertificate::readP12(
                    Tools::file_get_contents($_FILES[$field]['tmp_name']),
                    isset($_POST['pbb06_cert_password']) ? (string)$_POST['pbb06_cert_password'] : ''
                );
                if ($certificates[$configKey]['expires'] < time()) {
                    throw new Pbb06Exception('The certificate in the .p12 file has expired');
                }
            } catch (Pbb06Exception $e) {
                $errors[] = $e->getMessage().' ('.$_FILES[$field]['name'].')';
            }
        }
        $hasCertificates = (isset($certificates['CERT_SIGN']) || Pbb06RestCertificate::get('CERT_SIGN'))
            && (isset($certificates['CERT_MLE']) || Pbb06RestCertificate::get('CERT_MLE'));
        $hasSecret = $v['pbb06_uc_secret'] !== '' || Pbb06Config::get('UC_SECRET', '') !== '';
        if (!$legacy && ($v['pbb06_uc_merchant_id'] === '' || (!$hasCertificates && ($v['pbb06_uc_key_id'] === '' || !$hasSecret)))) {
            $errors[] = $this->l('Merchant ID, and either both .p12 files or REST Key ID and REST Shared Secret, are required unless legacy Secure Acceptance is switched on.');
        }
        if ($v['pbb06_uc_sessions_path'] === '') {
            $v['pbb06_uc_sessions_path'] = Pbb06Config::DEFAULT_SESSIONS_PATH;
        }
        if (!preg_match('#^/[A-Za-z0-9/_\-\.]{1,200}$#', $v['pbb06_uc_sessions_path']) || strpos($v['pbb06_uc_sessions_path'], '..') !== false) {
            $errors[] = $this->l('Sessions endpoint path must start with / and contain only URL path characters.');
        }
        if ($v['pbb06_uc_client_version'] !== '' && !preg_match('/^\d{1,2}(\.\d{1,2})?$/', $v['pbb06_uc_client_version'])) {
            $errors[] = $this->l('Client version must look like 1 or 1.0.');
        }
        if (!in_array($v['pbb06_uc_processing'], array(Pbb06Config::PROCESSING_AUTO, Pbb06Config::PROCESSING_SERVER))) {
            $errors[] = $this->l('Invalid payment processing option.');
        }
        if (!in_array($v['pbb06_uc_capture'], array('sale', 'auth'))) {
            $errors[] = $this->l('Invalid transaction type.');
        }
        if ($v['pbb06_uc_instalment_json'] === '') {
            $v['pbb06_uc_instalment_json'] = Pbb06Config::DEFAULT_INSTALMENT_JSON;
        }
        $modes = array(Pbb06Config::INSTALMENT_AUTO, Pbb06Config::INSTALMENT_NONE, Pbb06Config::INSTALMENT_SESSIONS, Pbb06Config::INSTALMENT_PAYMENTS);
        if (!in_array($v['pbb06_uc_instalment_mode'], $modes)) {
            $errors[] = $this->l('Invalid instalment plan delivery option.');
        } elseif ($v['pbb06_uc_instalment_mode'] !== Pbb06Config::INSTALMENT_NONE) {
            $decoded = json_decode(strtr($v['pbb06_uc_instalment_json'], Pbb06Instalment::placeholders(100)), true);
            if (!is_array($decoded) || !$decoded) {
                $errors[] = $this->l('Instalment JSON must be a valid, non-empty JSON object (placeholders inside quotes).');
            }
            if ($v['pbb06_uc_instalment_mode'] === Pbb06Config::INSTALMENT_PAYMENTS && $v['pbb06_uc_processing'] !== Pbb06Config::PROCESSING_SERVER) {
                $errors[] = $this->l('Sending the instalment JSON to the Payments API requires server processing.');
            }
            if ($v['pbb06_uc_instalment_mode'] === Pbb06Config::INSTALMENT_SESSIONS && $v['pbb06_uc_processing'] !== Pbb06Config::PROCESSING_AUTO) {
                $errors[] = $this->l('Sending the instalment JSON in the session request requires autoProcessing.');
            }
        }
        if ($v['pbb06_uc_min_amount'] === '') {
            $v['pbb06_uc_min_amount'] = Pbb06Config::DEFAULT_MIN_AMOUNT;
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $v['pbb06_uc_min_amount'])) {
            $errors[] = $this->l('Minimum order amount must be a number such as 500 or 500.00 (no comma).');
        }
        if ($v['pbb06_wh_key_id'] !== '' && !preg_match('/^[A-Za-z0-9_\-]{4,64}$/', $v['pbb06_wh_key_id'])) {
            $errors[] = $this->l('Webhook Key ID looks invalid.');
        }
        if ($v['pbb06_wh_key'] !== '' && !$this->isBase64Key($v['pbb06_wh_key'])) {
            $errors[] = $this->l('Webhook digital signature key must be the base64 key returned when the key was created.');
        }
        if ($v['pbb06_wh_mle_key'] !== '' && !Pbb06Jwe::isValidPrivateKey($v['pbb06_wh_mle_key'])) {
            $errors[] = $this->l('MLE private key must be an unencrypted RSA private key (PEM, 2048 bits or more).');
        }
        // legacy Secure Acceptance - REMOVE-AFTER-GO-LIVE
        $hasLegacySecret = $v['pbb06_secret_key'] !== '' || Pbb06Config::get('SECRET_KEY', '') !== '';
        if ($legacy && ($v['pbb06_access_key'] === '' || $v['pbb06_profile_id'] === '' || !$hasLegacySecret)) {
            $errors[] = $this->l('Access key, Secret key and Profile ID are required for legacy Secure Acceptance.');
        }
        foreach (array('pbb06_key_name', 'pbb06_access_key', 'pbb06_profile_id', 'pbb06_secret_key') as $field) {
            if (Tools::strlen($v[$field]) > 512 || preg_match('/\s/', $v[$field])) {
                $errors[] = $this->l('Legacy fields must not contain spaces.');
                break;
            }
        }

        if ($errors) {
            $this->context->cookie->pbb06MessageSuccess = false;
            $this->context->cookie->pbb06ConfigMessage = str_replace(array('|', '¤'), '', implode(' / ', $errors)); // characters the cookie refuses
            return;
        }

        Pbb06Config::set('TEST', Tools::getValue('pbb06_test') ? 'on' : '');
        Pbb06Config::set('UC_MERCHANT_ID', $v['pbb06_uc_merchant_id']);
        Pbb06Config::set('UC_KEY_ID', $v['pbb06_uc_key_id']);
        foreach ($certificates as $configKey => $certificate) {
            Pbb06RestCertificate::save($configKey, $certificate);
        }
        if ($v['pbb06_uc_secret'] !== '') {
            Pbb06Config::set('UC_SECRET', $v['pbb06_uc_secret']);
        }
        Pbb06Config::set('UC_SESSIONS_PATH', $v['pbb06_uc_sessions_path']);
        Pbb06Config::set('UC_CLIENT_VERSION', $v['pbb06_uc_client_version']);
        Pbb06Config::set('UC_PROCESSING', $v['pbb06_uc_processing']);
        Pbb06Config::set('UC_CAPTURE', $v['pbb06_uc_capture']);
        Pbb06Config::set('UC_3DS', Tools::getValue('pbb06_uc_3ds') ? 1 : 0);
        Pbb06Config::set('UC_DM', Tools::getValue('pbb06_uc_dm') ? 1 : 0);
        Pbb06Config::set('UC_INSTALMENT_MODE', $v['pbb06_uc_instalment_mode']);
        Pbb06Config::set('UC_INSTALMENT_JSON', $v['pbb06_uc_instalment_json']);
        Pbb06Config::set('UC_MIN_AMOUNT', number_format((float)$v['pbb06_uc_min_amount'], 2, '.', ''));
        Pbb06Config::set('UC_DECLINE_ORDER', Tools::getValue('pbb06_uc_decline_order') ? 1 : 0);
        Pbb06Config::set('WH_KEY_ID', $v['pbb06_wh_key_id']);
        if ($v['pbb06_wh_key'] !== '') {
            Pbb06Config::set('WH_KEY', $v['pbb06_wh_key']);
        }
        if ($v['pbb06_wh_mle_key'] !== '') {
            Pbb06Config::set('WH_MLE_KEY', str_replace("\r\n", "\n", $v['pbb06_wh_mle_key']));
        }
        Pbb06Config::set('LEGACY_SA', $legacy);
        Pbb06Config::set('KEY_NAME', $v['pbb06_key_name']);
        Pbb06Config::set('ACCESS_KEY', $v['pbb06_access_key']);
        Pbb06Config::set('PROFILE_ID', $v['pbb06_profile_id']);
        if ($v['pbb06_secret_key'] !== '') {
            Pbb06Config::set('SECRET_KEY', $v['pbb06_secret_key']);
        }

        $this->context->cookie->pbb06MessageSuccess = true;
        $this->context->cookie->pbb06ConfigMessage = 'Settings updated';
    }

    protected function describeCertificate($configKey)
    {
        $certificate = Pbb06RestCertificate::get($configKey);
        if (!$certificate) {
            return $this->l('Not set');
        }
        return $this->l('Saved').': '.$certificate['mid'].', '.$this->l('key').' '.$certificate['key_id']
            .', '.$this->l('valid until').' '.date('Y-m-d', $certificate['expires']);
    }

    protected function isBase64Key($value)
    {
        if (!preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $value)) {
            return false;
        }
        $decoded = base64_decode($value, true);
        return $decoded !== false && strlen($decoded) >= 16;
    }

    protected function getPaymentConfiguration()
    {
        $saveConfig = array();
        foreach (array_keys(pbb06PaymentCore::getPaymentMethods()) as $paymentType) {
            $getActive = Configuration::get('SKRILL_'.$paymentType.'_ACTIVE');
            $saveConfig['SKRILL_'.$paymentType.'_ACTIVE'] =
                Tools::getValue('SKRILL_'.$paymentType.'_ACTIVE', $getActive);
        }

        return $saveConfig;
    }

    protected function updatePaymentConfig()
    {
        if (Tools::isSubmit('btnSubmitPaymentConfig')) {
            foreach (array_keys(pbb06PaymentCore::getPaymentMethods()) as $paymentType) {
                $active = Tools::getValue('SKRILL_'.$paymentType.'_ACTIVE');
                Configuration::updateValue('SKRILL_'.$paymentType.'_ACTIVE', $active);
                if ($paymentType == 'ACC') {
                    $mode = Tools::getValue('SKRILL_'.$paymentType.'_MODE');
                    Configuration::updateValue('SKRILL_'.$paymentType.'_MODE', $mode);
                }
            }

            if ($this->l('SUCCESS_GENERAL_PAYMENTCONFIG') == "SUCCESS_GENERAL_PAYMENTCONFIG") {
                $successMessage = "Congratulations, your payments configuration were successfully updated.";
            } else {
                $successMessage = $this->l('SUCCESS_GENERAL_PAYMENTCONFIG');
            }

            $this->context->cookie->pbb06MessageSuccess = true;
            $this->context->cookie->pbb06ConfigMessage = $successMessage;
        }
    }

    protected function getTabsLocale()
    {
        $locale = array();
      
        if ($this->l('BACKEND_CH_GENERAL') == "BACKEND_CH_GENERAL") {
            $locale['generalSetting'] = "General Setting";
        } else {
            $locale['generalSetting'] = $this->l('BACKEND_CH_GENERAL');
        }
        if ($this->l('BACKEND_GENERAL_PAYMENT_CONFIG') == "BACKEND_GENERAL_PAYMENT_CONFIG") {
            $locale['paymentsConfig'] = "Payment Configuration";
        } else {
            $locale['paymentsConfig'] = $this->l('BACKEND_GENERAL_PAYMENT_CONFIG');
        }
        if ($this->l('SKRILL_BACKEND_PM_SETTINGS') == "SKRILL_BACKEND_PM_SETTINGS") {
            $locale['pbb06Setting'] = "pbb06 Settings";
        } else {
            $locale['pbb06Setting'] = $this->l('SKRILL_BACKEND_PM_SETTINGS');
        }

        return $locale;
    }

    protected function getGeneralSettingLocale()
    {
        $locale = array();
        if ($this->l('SKRILL_BACKEND_PM_SETTINGS') == "SKRILL_BACKEND_PM_SETTINGS") {
            $locale['setting']['label'] = "pbb06 Settings";
        } else {
            $locale['setting']['label'] = $this->l('SKRILL_BACKEND_PM_SETTINGS');
        }
        if ($this->l('SKRILL_BACKEND_MID') == "SKRILL_BACKEND_MID") {
            $locale['mid']['label'] = "Merchant ID";
        } else {
            $locale['mid']['label'] = $this->l('SKRILL_BACKEND_MID');
        }
        if ($this->l('SKRILL_BACKEND_MERCHANT') == "SKRILL_BACKEND_MERCHANT") {
            $locale['merchant']['label'] = "Merchant Account (email)";
        } else {
            $locale['merchant']['label'] = $this->l('SKRILL_BACKEND_MERCHANT');
        }
        if ($this->l('SKRILL_BACKEND_RECIPIENT') == "SKRILL_BACKEND_RECIPIENT") {
            $locale['recepient']['label'] = "Recipient";
        } else {
            $locale['recepient']['label'] = $this->l('SKRILL_BACKEND_RECIPIENT');
        }
        if ($this->l('SKRILL_BACKEND_LOGO') == "SKRILL_BACKEND_LOGO") {
            $locale['logourl']['label'] = "Logo Url";
        } else {
            $locale['logourl']['label'] = $this->l('SKRILL_BACKEND_LOGO');
        }
        if ($this->l('SKRILL_BACKEND_SHOPURL') == "SKRILL_BACKEND_SHOPURL") {
            $locale['shopurl']['label'] = "Shop Url";
        } else {
            $locale['shopurl']['label'] = $this->l('SKRILL_BACKEND_SHOPURL');
        }
        if ($this->l('SKRILL_BACKEND_SECRETWORD') == "SKRILL_BACKEND_SECRETWORD") {
            $locale['secretword']['label'] = "Secret word";
        } else {
            $locale['secretword']['label'] = $this->l('SKRILL_BACKEND_SECRETWORD');
        }
        if ($this->l('SKRILL_BACKEND_APIPASS') == "SKRILL_BACKEND_APIPASS") {
            $locale['apipass']['label'] = "API Password";
        } else {
            $locale['apipass']['label'] = $this->l('SKRILL_BACKEND_APIPASS');
        }
        if ($this->l('SKRILL_BACKEND_DISPLAY') == "SKRILL_BACKEND_DISPLAY") {
            $locale['display']['label'] = "Display";
        } else {
            $locale['display']['label'] = $this->l('SKRILL_BACKEND_DISPLAY');
        }
        if ($this->l('SKRILL_BACKEND_IFRAME') == "SKRILL_BACKEND_IFRAME") {
            $locale['display']['iframe'] = "iFrame";
        } else {
            $locale['display']['iframe'] = $this->l('SKRILL_BACKEND_IFRAME');
        }
        if ($this->l('SKRILL_BACKEND_REDIRECT') == "SKRILL_BACKEND_REDIRECT") {
            $locale['display']['redirect'] = "Redirect";
        } else {
            $locale['display']['redirect'] = $this->l('SKRILL_BACKEND_REDIRECT');
        }
        if ($this->l('SKRILL_BACKEND_MERCHANTEMAIL') == "SKRILL_BACKEND_MERCHANTEMAIL") {
            $locale['email']['label'] = "Merchant Email";
        } else {
            $locale['email']['label'] = $this->l('SKRILL_BACKEND_MERCHANTEMAIL');
        }
        if ($this->l('SKRILL_BACKEND_TT_MID') == "SKRILL_BACKEND_TT_MID") {
            $locale['mid']['desc'] = "Your pbb06 customer ID.
                    It is displayed in the upper-right corner of your pbb06 account.";
        } else {
            $locale['mid']['desc'] = $this->l('SKRILL_BACKEND_TT_MID');
        }
        if ($this->l('SKRILL_BACKEND_TT_MEMAIL') == "SKRILL_BACKEND_TT_MEMAIL") {
            $locale['merchant']['desc'] = "Your pbb06 account email address.";
        } else {
            $locale['merchant']['desc'] = $this->l('SKRILL_BACKEND_TT_MEMAIL');
        }
        if ($this->l('SKRILL_BACKEND_TT_RECIPIENT') == "SKRILL_BACKEND_TT_RECIPIENT") {
            $locale['recepient']['desc'] = "A description to be shown on Quick Checkout.
                    This can be your company name (max 30 characters).";
        } else {
            $locale['recepient']['desc'] = $this->l('SKRILL_BACKEND_TT_RECIPIENT');
        }
        if ($this->l('SKRILL_BACKEND_TT_LOGO') == "SKRILL_BACKEND_TT_LOGO") {
            $locale['logourl']['desc'] =
                    "The URL of the logo which you would like to appear at the top right of the pbb06 page.
                    The logo must be accessible via HTTPS or it will not be shown.
                    For best results use logos with dimensions up to 200px in width and 50px in height.";
        } else {
            $locale['logourl']['desc'] = $this->l('SKRILL_BACKEND_TT_LOGO');
        }
        if ($this->l('SKRILL_BACKEND_TT_APIPW') == "SKRILL_BACKEND_TT_APIPW") {
            $locale['apipass']['desc'] =
                    "When enabled, this feature allows you to issue refunds and check transaction statuses.
                    To set it up, you need to login to your pbb06 account and go to Settings -> then,
                    Developer Settings.";
        } else {
            $locale['apipass']['desc'] = $this->l('SKRILL_BACKEND_TT_APIPW');
        }
        if ($this->l('SKRILL_BACKEND_TT_SECRET') == "SKRILL_BACKEND_TT_SECRET") {
            $locale['secretword']['desc'] =
                    "This feature is mandatory and ensures the integrity of the data posted back to your servers.
                    To set it up, you need to login to your pbb06 account and go to Settings -> then,
                    Developer Settings.";
        } else {
            $locale['secretword']['desc'] = $this->l('SKRILL_BACKEND_TT_SECRET');
        }
        if ($this->l('SKRILL_BACKEND_TT_DISPLAY') == "SKRILL_BACKEND_TT_DISPLAY") {
            $locale['display']['desc'] =
                    "iFrame – when this option is enabled the Quick
                    Checkout payment form  is embedded on your website,
                    Redirect – when this option is enabled the customer is redirected
                    to the Quick Checkout payment form .
                    This option is recommended for payment options which redirect the user to an external website.";
        } else {
            $locale['display']['desc'] = $this->l('SKRILL_BACKEND_TT_DISPLAY');
        }
        if ($this->l('SKRILL_BACKEND_TT_MERCHANTEMAIL') == "SKRILL_BACKEND_TT_MERCHANTEMAIL") {
            $locale['email']['desc'] = "Your email address to receive payment notification.";
        } else {
            $locale['email']['desc'] = $this->l('SKRILL_BACKEND_TT_MERCHANTEMAIL');
        }
        $locale['save'] = $this->l('BACKEND_CH_SAVE') == "BACKEND_CH_SAVE" ? "Save" : $this->l('BACKEND_CH_SAVE');

        return $locale;
    }

    protected function getPaymentConfigurationLocale()
    {
        $locale = array();

        foreach (array_keys(pbb06PaymentCore::getPaymentMethods()) as $paymentType) {
            $paymentTypeLower = Tools::strtolower($paymentType);
            $locale[$paymentTypeLower]['title'] = $this->getBackendPaymentLocale('SKRILL_BACKEND_PM_'.$paymentType);
        }

        if ($this->l('BACKEND_CH_ACTIVE') == "BACKEND_CH_ACTIVE") {
            $locale['label']['active'] = "Enabled";
        } else {
            $locale['label']['active'] = $this->l('BACKEND_CH_ACTIVE');
        }
        if ($this->l('SKRILL_BACKEND_PM_MODE') == "SKRILL_BACKEND_PM_MODE") {
            $locale['label']['mode'] = "Show Separately";
        } else {
            $locale['label']['mode'] = $this->l('SKRILL_BACKEND_PM_MODE');
        }
        if ($this->l('BACKEND_GENERAL_PAYMENT_CONFIG') == "BACKEND_GENERAL_PAYMENT_CONFIG") {
            $locale['paymentsConfig'] = "Payment Configuration";
        } else {
            $locale['paymentsConfig'] = $this->l('BACKEND_GENERAL_PAYMENT_CONFIG');
        }
        
        $locale['psc']['tooltips'] = 'American Samoa, Austria, Belgium, Canada,
            Croatia, Cyprus, Czech Republic, Denmark,
            Finland, France, Germany, Guam, Hungary, Iceland,
            Ireland, Italy, Latvia, Luxembourg, Malta,
            Mexico, Netherlands, Northern Mariana Islands,
            Norway, Paraguay, Poland, Portugal, Puerto Rico,
            Romania, Slovakia, Slovenia, Spain, Sweden,
            Switzerland, Turkey, United Kingdom, United
            States Of America and US Virgin Islands';
        $locale['pch']['tooltips'] = 'Austria, Belgium, Canada, Croatia, Cyprus, Czech Republic,
            Denmark, France, Greece, Hungary, Ireland, Italy,
            Lithuania, Luxembourg, Malta, Netherlands, Poland, 
            Portugal, Romania, Slovakia, Slovenia, Spain, Sweden, Switzerland, United Kingdom';
        $locale['wlt']['tooltips'] = 'All Countries';
        $locale['acc']['tooltips'] = 'All Countries';
        $locale['vsa']['tooltips'] = 'All Countries';
        $locale['msc']['tooltips'] = 'All Countries';
        $locale['mae']['tooltips'] = 'United Kingdom, Spain, Ireland and Austria';
        $locale['gcb']['tooltips'] = 'France';
        $locale['dnk']['tooltips'] = 'Denmark';
        $locale['psp']['tooltips'] = 'Italy';
        $locale['csi']['tooltips'] = 'Italy';
        $locale['obt']['tooltips'] = 'Austria, Belgium, Bulgaria, Denmark,
            Estonia, Finland, France, Germany, Greece, Hungary, Italy, Latvia,
            Netherlands, Norway, Poland, Portugal, Spain, Sweden,
            United Kingdom, United State Of America';
        $locale['gir']['tooltips'] = 'Germany';
        $locale['did']['tooltips'] = 'Germany';
        $locale['sft']['tooltips'] = ' Germany, Austria, Belgium, Netherlands, Italy,
            France, Poland, Hungary, Slovakia, Czech
            Republic and United Kingdom';
        $locale['ebt']['tooltips'] = 'Sweden';
        $locale['idl']['tooltips'] = 'Netherlands';
        $locale['npy']['tooltips'] = 'Austria';
        $locale['pli']['tooltips'] = 'Australia';
        $locale['pwy']['tooltips'] = 'Poland';
        $locale['epy']['tooltips'] = 'Bulgaria';
        $locale['glu']['tooltips'] = 'Austria, Belgium, Bulgaria, Czech Republic,
            Denmark, Estonia, Finland, Germany, Hungary,
            Ireland, Latvia, Lithuania, Netherlands, Poland,
            Romania, Slovakia, Slovenia, Spain, Sweden.';

        if ($this->l('SKRILL_BACKEND_TT_ALI') == "SKRILL_BACKEND_TT_ALI") {
            $locale['ali']['tooltips'] = 'Consumer location: China only.
                Merchant location: This is available for merchants in all countries except China.';
        } else {
            $locale['ali']['tooltips'] = $this->l('SKRILL_BACKEND_TT_ALI');
        }

        $locale['ntl']['tooltips'] = "All except for
            Afghanistan, Armenia, Bhutan, Bouvet Island,
            Myanmar, China, (Keeling) Islands, Democratic
            Republic of Congo, Cook Islands, Cuba, Eritrea,
            South Georgia and the South Sandwich Islands,
            Guam, Guinea, Territory of Heard Island and
            McDonald Islands, Iran, Iraq, Cote d'Ivoire,
            Kazakhstan, North Korea, Kyrgyzstan, Liberia,
            Libya, Mongolia, Northern Mariana Islands,
            Federated States of Micronesia, Marshall
            Islands, Palau, Pakistan, East Timor, Puerto Rico,
            Sierra Leone, Somalia, Zimbabwe, Sudan, Syria,
            Tajikistan, Turkmenistan, Uganda, United
            States, US Virgin Islands, Uzbekistan, and Yemen";
        $locale['adb']['tooltips'] = "Argentina, Brazil";
        $locale['aob']['tooltips'] = "Brazil, Chile, China, Columbia";
        $locale['aci']['tooltips'] = "Argentina, Brazil, Chile, China, Columbia,
            Mexico, Peru, Uruguay";
        $locale['aup']['tooltips'] = "China";
        $locale['btc']['tooltips'] = "All except for Cuba, Sudan, Syria, North Korea, Iran,
            Kyrgyzstan, Bolivia, Ecuador, Bangladesh,
            Canada, United States Of America and Turkey";

        $locale['button']['save'] =
            $this->l('BACKEND_CH_SAVE') == "BACKEND_CH_SAVE" ? "Save" : $this->l('BACKEND_CH_SAVE');
        $locale['button']['yes'] = $this->l('BACKEND_BT_YES') == "BACKEND_BT_YES" ? "Yes" : $this->l('BACKEND_BT_YES');
        $locale['button']['no'] = $this->l('BACKEND_BT_NO') == "BACKEND_BT_NO" ? "No" : $this->l('BACKEND_BT_NO');

        return $locale;
    }

    private function getTextForm($pm, $locale, $requirement = false)
    {
        $textForm =
            array(
               'type' => 'text',
               'label' => @$locale['label'],
               'name' => 'SKRILL_'.$pm,
               'required' => $requirement,
               'desc' => @$locale['desc']
            );

        return $textForm;
    }

    private function getPasswordForm($pm, $locale, $requirement = false)
    {
        $passwordForm =
            array(
               'type' => 'password',
               'label' => $locale['label'],
               'name' => 'SKRILL_'.$pm,
               'required' => $requirement,
               'desc' => $locale['desc']
            );

        return $passwordForm;
    }

    private function getSelectForm($pm, $locale, $selectList)
    {
        $selectForm = array(
            'type'      => 'select',
            'label'     => $locale['label'],
            'name'      => 'SKRILL_'.$pm,
            'desc'      => $locale['desc'],
            'options'   => array(
               'query' => $selectList,
               'id' => 'id',
               'name'   => 'name'
            )
        );
        return $selectForm;
    }

    private function getDisplayList($display)
    {
        $displayList = array (
            array(
               'id' => 'IFRAME',
               'name'   => $display['iframe']
            ),
            array(
               'id'     => "REDIRECT",
               'name'   => $display['redirect']
            )
        );

        return $displayList;
    }

    public function mailAlert($order, $paymentBrand, $status, $template)
    {
        if (!Module::isInstalled('mailalerts')) {
            $languageId = (int)Context::getContext()->language->id;
            $customer = $this->context->customer;

            $delivery = new Address((int)$order->id_address_delivery);
            $invoice = new Address((int)$order->id_address_invoice);
            $orderDateText = Tools::displayDate($order->date_add, (int)$languageId);
            $carrier = new Carrier((int)$order->id_carrier);
            $products = $order->getProducts();
            $customizedDatas = Product::getAllCustomizedDatas((int)$this->context->cart->id);
            $currency = $this->context->currency;
            $emails = array();
            $message = $order->getFirstMessage();
            if (!$message || empty($message)) {
                if ($this->l('ERROR_GENERAL_NOMESSAGE') == "ERROR_GENERAL_NOMESSAGE") {
                    $message =  "Without Message";
                } else {
                    $message =  $this->l('ERROR_GENERAL_NOMESSAGE');
                }
            }

            $itemsTable = '';
            $sql = 'SELECT * FROM '._DB_PREFIX_.'employee where id_profile = 1 and active = 1';
            $results = Db::getInstance()->ExecuteS($sql);
            if ($results) {
                foreach ($results as $row) {
                    array_push($emails, $row['email']);
                }
            }

            foreach ($products as $key => $product) {
                $unitPrice = $product['product_price_wt'];

                $customizationText = '';
                $customizedDatas = $customizedDatas[$product['product_id']][$product['product_attribute_id']];
                if (isset($customizedDatas)) {
                    foreach ($customizedDatas as $customization) {
                        if (isset($customization['datas'][_CUSTOMIZE_TEXTFIELD_])) {
                            foreach ($customization['datas'][_CUSTOMIZE_TEXTFIELD_] as $text) {
                                $customizationText .= $text['name'].': '.$text['value'].'<br />';
                            }
                        }

                        $customizeFile = $customization['datas'][_CUSTOMIZE_FILE_];

                        if (isset($customizeFile)) {
                            if (count($customizeFile).' '.$this->l('BACKEND_TEXT_IMAGE') == "BACKEND_TEXT_IMAGE") {
                                $customizationText .= "image(s)" ;
                            } else {
                                $customizationText .=  $this->l('BACKEND_TEXT_IMAGE').'<br />';
                            }
                        }

                        $customizationText .= '---<br />';
                    }

                    $customizationText = rtrim($customizationText, '---<br />');
                }
                if (isset($product['attributes_small'])) {
                    $attributesSmall = ' '.$product['attributes_small'];
                } else {
                    $attributesSmall = '';
                }
                if (!empty($customizationText)) {
                    $custom_Text = '<br />'.$customizationText;
                } else {
                    $custom_Text = '';
                }
                $itemsTable .=
                    '<tr style="background-color:'.($key % 2 ? '#DDE2E6' : '#EBECEE').';">
                        <td style="padding:0.6em 0.4em;">
                            '.$product['product_reference'].'
                        </td>
                        <td style="padding:0.6em 0.4em;">
                            <strong>'
                                .$product['product_name'].$attributesSmall.$custom_Text.
                            '</strong>
                        </td>
                        <td style="padding:0.6em 0.4em; text-align:right;">
                            '.Tools::displayPrice($unitPrice, $currency, false).'
                        </td>
                        <td style="padding:0.6em 0.4em; text-align:center;">
                            '.(int)$product['product_quantity'].'
                        </td>
                        <td style="padding:0.6em 0.4em; text-align:right;">
                            '.Tools::displayPrice(($unitPrice * $product['product_quantity']), $currency, false).'
                        </td>
                    </tr>';
            }
            foreach ($order->getCartRules() as $discount) {
                if ($this->l('BACKEND_TEXT_VOUCHER_CODE') == "BACKEND_TEXT_VOUCHER_CODE") {
                    $voucherCode = "Voucher code :";
                } else {
                    $voucherCode = $this->l('BACKEND_TEXT_VOUCHER_CODE').' '.$discount['name'];
                }

                $itemsTable .=
                '<tr style="background-color:#EBECEE;">
                        <td colspan="4" style="padding:0.6em 0.4em; text-align:right;">
                        '.$voucherCode.'
                        </td>
                        <td style="padding:0.6em 0.4em; text-align:right;">-
                           '.Tools::displayPrice($discount['value'], $currency, false).'
                        </td>
                </tr>';
            }

            if ($delivery->id_state) {
                $deliveryState = new State((int)$delivery->id_state);
            }
            if ($invoice->id_state) {
                $invoiceState = new State((int)$invoice->id_state);
            }

            $templateVars = array(
                '{firstname}' => $customer->firstname,
                '{lastname}' => $customer->lastname,
                '{email}' => $customer->email,
                '{delivery_block_txt}' => pbb06CustomMailAlert::getFormatedAddress($delivery, "\n"),
                '{invoice_block_txt}' => pbb06CustomMailAlert::getFormatedAddress($invoice, "\n"),
                '{delivery_block_html}' => pbb06CustomMailAlert::getFormatedAddress($delivery, '<br />', array(
                'firstname' => '<span style="color:blue; font-weight:bold;">%s</span>',
                'lastname' => '<span style="color:blue; font-weight:bold;">%s</span>')),
                '{invoice_block_html}' => pbb06CustomMailAlert::getFormatedAddress($invoice, '<br />', array(
                'firstname' => '<span style="color:blue; font-weight:bold;">%s</span>',
                'lastname' => '<span style="color:blue; font-weight:bold;">%s</span>')),
                '{delivery_company}' => $delivery->company,
                '{delivery_firstname}' => $delivery->firstname,
                '{delivery_lastname}' => $delivery->lastname,
                '{delivery_address1}' => $delivery->address1,
                '{delivery_address2}' => $delivery->address2,
                '{delivery_city}' => $delivery->city,
                '{delivery_postal_code}' => $delivery->postcode,
                '{delivery_country}' => $delivery->country,
                '{delivery_state}' => $delivery->id_state ? $deliveryState->name : '',
                '{delivery_phone}' => $delivery->phone ? $delivery->phone : $delivery->phone_mobile,
                '{delivery_other}' => $delivery->other,
                '{invoice_company}' => $invoice->company,
                '{invoice_firstname}' => $invoice->firstname,
                '{invoice_lastname}' => $invoice->lastname,
                '{invoice_address2}' => $invoice->address2,
                '{invoice_address1}' => $invoice->address1,
                '{invoice_city}' => $invoice->city,
                '{invoice_postal_code}' => $invoice->postcode,
                '{invoice_country}' => $invoice->country,
                '{invoice_state}' => $invoice->id_state ? $invoiceState->name : '',
                '{invoice_phone}' => $invoice->phone ? $invoice->phone : $invoice->phone_mobile,
                '{invoice_other}' => $invoice->other,
                '{order_name}' => sprintf('%06d', $order->id),
                '{shop_name}' => Configuration::get('PS_SHOP_NAME'),
                '{date}' => $orderDateText,
                '{carrier}' => (($carrier->name == '0') ? Configuration::get('PS_SHOP_NAME') : $carrier->name),
                '{payment}' => $order->payment,
                '{items}' => $itemsTable,
                '{total_paid}' => Tools::displayPrice($order->total_paid, $currency),
                '{total_products}' => Tools::displayPrice($order->getTotalProductsWithTaxes(), $currency),
                '{total_discounts}' => Tools::displayPrice($order->total_discounts, $currency),
                '{total_shipping}' => Tools::displayPrice($order->total_shipping, $currency),
                '{total_wrapping}' => Tools::displayPrice($order->total_wrapping, $currency),
                '{currency}' => $currency->sign,
                '{message}' => $message
            );

            $mailOrder = Mail::l('Order #%06d - '.$this->displayName.' ('.$paymentBrand.' - '.$status.')', $languageId);

            Mail::Send(
                $languageId,
                $template,
                sprintf($mailOrder, $order->id),
                $templateVars,
                $emails,
                null,
                Configuration::get('PS_SHOP_EMAIL'),
                Configuration::get('PS_SHOP_NAME'),
                null,
                null,
                dirname(__FILE__).'/mails/'
            );
        }
    }
}
