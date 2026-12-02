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
*
*  @author    HDI365 Sdn Bhd
*  @copyright 2015 pbb06
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*/

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Turns a trusted payment result into a PrestaShop order, exactly once per cart.
 * Used by the browser result controller, the webhook and the legacy SA return.
 */
class Pbb06OrderService
{
    const LOCK_TIMEOUT = 20;

    /** @var PaymentModule */
    protected $module;

    public function __construct(PaymentModule $module)
    {
        $this->module = $module;
    }

    /** Order reference sent to the bank: 'S' + cart id zero-padded to 19 digits (unchanged format). */
    public static function reference($cartId)
    {
        return 'S'.sprintf("%'.019d", (int)$cartId);
    }

    public static function cartIdFromReference($reference)
    {
        if (!is_string($reference) || !preg_match('/^S(\d{19})$/', $reference, $m)) {
            return 0;
        }
        return (int)ltrim($m[1], '0');
    }

    public static function formatAmount($amount)
    {
        return number_format((float)$amount, 2, '.', '');
    }

    public static function getTableName()
    {
        return _DB_PREFIX_.Pbb06Config::MODULE_NAME.'_transaction';
    }

    /**
     * @param array $result output of Pbb06UnifiedCheckout::normalize()
     * @param string $source browser|webhook|legacy
     * @param string $mode auto|server|legacy
     * @return array id_order, outcome, id_cart
     * @throws Pbb06Exception when the result cannot be matched to a cart
     */
    public function handleResult(array $result, $source, $mode)
    {
        $cartId = self::cartIdFromReference($result['reference']);
        if (!$cartId) {
            throw new Pbb06Exception('Result has no valid order reference');
        }
        $cart = new Cart($cartId);
        if (!Validate::isLoadedObject($cart)) {
            throw new Pbb06Exception('Cart '.$cartId.' not found');
        }

        if (!$this->lock($cartId)) {
            throw new Pbb06Exception('Could not lock cart '.$cartId);
        }
        try {
            return $this->handleLocked($cart, $result, $source, $mode);
        } finally {
            $this->unlock($cartId);
        }
    }

    protected function handleLocked(Cart $cart, array $result, $source, $mode)
    {
        $outcome = $result['outcome'];
        $existing = $this->getTransaction($cart->id);
        $idOrder = (int)Order::getOrderByCartId($cart->id);

        // 3DS not finished or failed: nothing is paid, so no order and no change to an existing one.
        if (in_array($outcome, array(Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED, Pbb06UnifiedCheckout::OUTCOME_AUTH_FAILED))) {
            Pbb06Logger::info('3DS '.$outcome.' for '.$result['reference'].' source='.$source, $cart->id);
            return array('id_order' => $idOrder, 'outcome' => $outcome, 'id_cart' => (int)$cart->id);
        }

        // Same notification/result seen again: nothing to do.
        if ($idOrder && $existing && $existing['transaction_id'] === (string)$result['id']
            && $existing['outcome'] === $outcome
        ) {
            Pbb06Logger::info('Duplicate '.$source.' result for '.$result['reference'].' ignored', $cart->id);
            return array('id_order' => $idOrder, 'outcome' => $outcome, 'id_cart' => (int)$cart->id);
        }

        if ($idOrder) {
            $this->updateExistingOrder($idOrder, $result, $source);
            $this->saveTransaction($cart, $idOrder, $result, $source, $mode);
            return array('id_order' => $idOrder, 'outcome' => $outcome, 'id_cart' => (int)$cart->id);
        }

        $createOrder = in_array($outcome, array(
            Pbb06UnifiedCheckout::OUTCOME_APPROVED,
            Pbb06UnifiedCheckout::OUTCOME_PENDING,
        )) || ($outcome === Pbb06UnifiedCheckout::OUTCOME_DECLINED && Pbb06Config::createOrderOnDecline());

        if (!$createOrder) {
            $this->saveTransaction($cart, 0, $result, $source, $mode);
            Pbb06Logger::info('No order created for '.$result['reference'].' outcome='.$outcome.' source='.$source, $cart->id);
            return array('id_order' => 0, 'outcome' => $outcome, 'id_cart' => (int)$cart->id);
        }

        $cartTotal = (float)$cart->getOrderTotal(true, Cart::BOTH);
        $note = '';
        $stateId = $this->stateFor($outcome);
        $amountPaid = $cartTotal;

        if ($outcome !== Pbb06UnifiedCheckout::OUTCOME_DECLINED) {
            $mismatch = array();
            if ($result['currency'] !== Pbb06Config::CURRENCY) {
                $mismatch[] = 'currency '.($result['currency'] ? $result['currency'] : 'missing');
            }
            if ($result['amount'] === null) {
                $mismatch[] = 'amount missing';
            } elseif (abs($result['amount'] - $cartTotal) >= 0.01) {
                $mismatch[] = 'amount '.self::formatAmount($result['amount']).' vs cart '.self::formatAmount($cartTotal);
                $amountPaid = (float)$result['amount'];
            }
            if ($mismatch) {
                // Money may have been taken: create the order in error so the merchant reviews it.
                $stateId = (int)Configuration::get('PS_OS_ERROR');
                $note = 'Public Bank payment needs review: '.implode(', ', $mismatch).'. Transaction '.$result['id'];
                Pbb06Logger::warning('Mismatch for '.$result['reference'].': '.implode(', ', $mismatch), $cart->id);
            }
        }

        $idOrder = $this->createOrder($cart, $stateId, $amountPaid, $result, $note);
        $this->saveTransaction($cart, $idOrder, $result, $source, $mode);
        Pbb06Logger::info(
            'Order '.$idOrder.' created for '.$result['reference'].' outcome='.$outcome.' source='.$source.' txn='.$result['id'],
            $cart->id
        );
        return array('id_order' => $idOrder, 'outcome' => $outcome, 'id_cart' => (int)$cart->id);
    }

    protected function stateFor($outcome)
    {
        if ($outcome === Pbb06UnifiedCheckout::OUTCOME_APPROVED) {
            return (int)Configuration::get('PS_OS_PAYMENT');
        }
        if ($outcome === Pbb06UnifiedCheckout::OUTCOME_PENDING && Pbb06Config::getPendingStateId()) {
            return Pbb06Config::getPendingStateId();
        }
        return (int)Configuration::get('PS_OS_ERROR');
    }

    /**
     * A later result for a cart that already has an order (e.g. webhook after browser,
     * pending review resolved). Only moves forward to "payment accepted"; never downgrades a paid order.
     */
    protected function updateExistingOrder($idOrder, array $result, $source)
    {
        $order = new Order((int)$idOrder);
        if (!Validate::isLoadedObject($order)) {
            return;
        }
        $paidState = (int)Configuration::get('PS_OS_PAYMENT');
        $current = (int)$order->getCurrentState();
        $upgradable = array((int)Configuration::get('PS_OS_ERROR'), Pbb06Config::getPendingStateId());

        if ($result['outcome'] === Pbb06UnifiedCheckout::OUTCOME_APPROVED && $current !== $paidState
            && in_array($current, $upgradable)
        ) {
            if ($result['amount'] === null || abs($result['amount'] - (float)$order->total_paid_tax_incl) >= 0.01
                || $result['currency'] !== Pbb06Config::CURRENCY
            ) {
                Pbb06Logger::warning('Approved '.$source.' result for order '.$idOrder.' not applied: amount/currency mismatch', $order->id_cart);
                return;
            }
            $history = new OrderHistory();
            $history->id_order = (int)$order->id;
            $history->changeIdOrderState($paidState, $order, true);
            $history->addWithemail(true);
            Pbb06Logger::info('Order '.$idOrder.' moved to payment accepted by '.$source, $order->id_cart);
        } elseif ($result['outcome'] === Pbb06UnifiedCheckout::OUTCOME_DECLINED && $current === Pbb06Config::getPendingStateId()) {
            $history = new OrderHistory();
            $history->id_order = (int)$order->id;
            $history->changeIdOrderState((int)Configuration::get('PS_OS_ERROR'), $order, true);
            $history->addWithemail(true);
            Pbb06Logger::info('Order '.$idOrder.' moved from review to payment error by '.$source, $order->id_cart);
        } else {
            Pbb06Logger::info(
                'Order '.$idOrder.' already exists (state '.$current.'), '.$source.' outcome '.$result['outcome'].' recorded only',
                $order->id_cart
            );
        }
    }

    protected function createOrder(Cart $cart, $stateId, $amountPaid, array $result, $note)
    {
        $context = Context::getContext();
        $customer = new Customer((int)$cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            throw new Pbb06Exception('Customer for cart '.$cart->id.' not found');
        }
        // The webhook runs without the customer's session: build the context validateOrder() expects.
        $context->cart = $cart;
        $context->customer = $customer;
        $context->currency = new Currency((int)$cart->id_currency);
        $context->language = new Language((int)$cart->id_lang);
        if (!isset($context->shop) || (int)$context->shop->id !== (int)$cart->id_shop) {
            $context->shop = new Shop((int)$cart->id_shop);
        }

        $extraVars = array();
        if ($result['id']) {
            $extraVars['transaction_id'] = $result['id'];
        }

        $this->module->validateOrder(
            (int)$cart->id,
            (int)$stateId,
            (float)$amountPaid,
            $this->module->displayName,
            $note !== '' ? $note : null,
            $extraVars,
            (int)$cart->id_currency,
            false,
            $customer->secure_key,
            $context->shop
        );
        return (int)$this->module->currentOrder;
    }

    public function getTransaction($cartId)
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `'.self::getTableName().'` WHERE `id_cart` = '.(int)$cartId
        );
        return $row ? $row : null;
    }

    public function getTransactionByOrder($orderId)
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `'.self::getTableName().'` WHERE `id_order` = '.(int)$orderId
        );
        return $row ? $row : null;
    }

    protected function saveTransaction(Cart $cart, $idOrder, array $result, $source, $mode)
    {
        $now = date('Y-m-d H:i:s');
        $amount = $result['amount'] !== null ? (float)$result['amount'] : 0;
        $split = Pbb06Instalment::split($amount > 0 ? $amount : $cart->getOrderTotal(true, Cart::BOTH));
        if ($mode === 'legacy') {
            $planSentIn = 'sa-profile';
        } else {
            $target = Pbb06Config::getInstalmentTarget();
            $planSentIn = $target ? $target : 'merchant-id';
        }
        $sql = 'INSERT INTO `'.self::getTableName().'`
            (`id_cart`, `id_order`, `reference`, `plan_months`, `instalment_amount`, `first_instalment_amount`,
             `plan_sent_in`, `transaction_id`, `status`, `outcome`,
             `amount`, `currency`, `source`, `mode`, `environment`, `date_add`, `date_upd`)
            VALUES ('.(int)$cart->id.', '.(int)$idOrder.', \''.pSQL((string)$result['reference']).'\', '
            .(int)Pbb06Config::PLAN_MONTHS.', '.(float)$split['instalment_amount'].', '
            .(float)$split['first_instalment_amount'].', \''.pSQL($planSentIn).'\', \''.pSQL((string)$result['id']).'\', \''
            .pSQL(Tools::substr((string)$result['raw_status'], 0, 40)).'\', \''.pSQL($result['outcome']).'\', '
            .(float)$amount.', \''.pSQL((string)$result['currency']).'\', \''.pSQL($source).'\', \''
            .pSQL($mode).'\', \''.pSQL(Pbb06Config::getEnvironment()).'\', \''.pSQL($now).'\', \''.pSQL($now).'\')
            ON DUPLICATE KEY UPDATE
                `id_order` = IF(VALUES(`id_order`) > 0, VALUES(`id_order`), `id_order`),
                `transaction_id` = IF(VALUES(`transaction_id`) <> \'\', VALUES(`transaction_id`), `transaction_id`),
                `status` = VALUES(`status`), `outcome` = VALUES(`outcome`),
                `amount` = IF(VALUES(`amount`) > 0, VALUES(`amount`), `amount`),
                `instalment_amount` = VALUES(`instalment_amount`),
                `first_instalment_amount` = VALUES(`first_instalment_amount`),
                `plan_sent_in` = VALUES(`plan_sent_in`),
                `currency` = IF(VALUES(`currency`) <> \'\', VALUES(`currency`), `currency`),
                `source` = VALUES(`source`), `mode` = VALUES(`mode`),
                `environment` = VALUES(`environment`), `date_upd` = VALUES(`date_upd`)';
        Db::getInstance()->execute($sql);
    }

    protected function lockName($cartId)
    {
        // MySQL lock names are server-wide: make them unique per shop database.
        return Pbb06Config::MODULE_NAME.'_'.md5(_DB_NAME_._DB_PREFIX_).'_'.(int)$cartId;
    }

    public function lock($cartId)
    {
        return (int)Db::getInstance()->getValue(
            'SELECT GET_LOCK(\''.pSQL($this->lockName($cartId)).'\', '.(int)self::LOCK_TIMEOUT.')'
        ) === 1;
    }

    public function unlock($cartId)
    {
        Db::getInstance()->getValue('SELECT RELEASE_LOCK(\''.pSQL($this->lockName($cartId)).'\')');
    }
}
