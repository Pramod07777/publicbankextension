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
 * Server processing mode: takes a payment at most once per cart.
 *
 * Every payment request is recorded BEFORE it is sent. If the answer is lost (timeout, 5xx,
 * PHP stopped), the attempt stays open and no new payment is sent for the cart until the bank
 * has been asked what happened to it.
 */
class Pbb06ServerPayment
{
    const STATE_STARTED = 'started';     // request sent, no answer recorded yet
    const STATE_UNKNOWN = 'unknown';     // answer lost
    const STATE_ANSWERED = 'answered';   // result known
    const STATE_NOT_FOUND = 'not_found'; // the bank has no record of it

    /** A payment the bank cannot find is only given up after this time (search can lag). */
    const HOLD_SECONDS = 900;

    /** A transient token lives 15 minutes, so a challenge cannot be finished later than this. */
    const CHALLENGE_SECONDS = 900;

    /** @var Pbb06UnifiedCheckout */
    protected $uc;
    /** @var Pbb06OrderService */
    protected $orders;

    public function __construct(Pbb06UnifiedCheckout $uc, Pbb06OrderService $orders)
    {
        $this->uc = $uc;
        $this->orders = $orders;
    }

    public static function getTableName()
    {
        return _DB_PREFIX_.Pbb06Config::MODULE_NAME.'_attempt';
    }

    /**
     * First step: pay, or with 3DS "authenticate, then pay".
     * @param array $authFields Pbb06PayerAuth::enrolFields(); required when 3DS is on
     * @return array id_order, outcome, id_cart (handleResult() shape), auth (3DS data of the answer)
     * @throws Pbb06PaymentUnresolvedException the result is unknown: the customer must not pay again
     * @throws Pbb06Exception
     */
    public function pay($transientToken, Cart $cart, array $authFields = array())
    {
        if (Pbb06Config::use3ds() && !$authFields) {
            throw new Pbb06Exception('3DS is required');
        }
        return $this->send($transientToken, $cart, $authFields, false);
    }

    /**
     * Second step, after the customer finished the challenge: check it with the bank and pay.
     * The challenge data comes from our own database, never from the browser.
     */
    public function payAfterChallenge($transientToken, Cart $cart)
    {
        return $this->send($transientToken, $cart, array(), true);
    }

    protected function send($transientToken, Cart $cart, array $authFields, $afterChallenge)
    {
        ignore_user_abort(true); // a closed browser must not stop us between payment and order
        if (!$this->orders->lock($cart->id)) {
            throw new Pbb06PaymentUnresolvedException('Another payment for this cart is in progress');
        }
        try {
            $previous = $this->checkPrevious($cart);
            if ($previous) {
                return $previous;
            }
            if (!Pbb06Config::meetsMinimum($cart->getOrderTotal(true, Cart::BOTH))) {
                throw new Pbb06Exception('Cart total is below the instalment minimum, payment not sent');
            }
            if ($afterChallenge) {
                $authFields = Pbb06PayerAuth::validateFields($this->takeChallenge($transientToken, $cart));
            }
            $attemptId = $this->start($cart);
            $auth = null;
            try {
                $result = $this->uc->payWithTransientToken($transientToken, $cart, $authFields);
                $auth = $result['auth'];
                if ($result['outcome'] === Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED
                    && ($afterChallenge || !$auth['transaction_id'] || !$auth['step_up_url'] || !$auth['access_token'])
                ) {
                    $result['outcome'] = Pbb06UnifiedCheckout::OUTCOME_AUTH_FAILED; // cannot be challenged (again)
                }
            } catch (Pbb06PaymentUnresolvedException $e) {
                $this->close($attemptId, self::STATE_UNKNOWN);
                Pbb06Logger::error('Payment result unknown: '.$e->getMessage(), $cart->id);
                $result = $this->resolve($this->getAttempt($attemptId));
                if (!$result) {
                    throw $e;
                }
            } catch (Pbb06Exception $e) {
                // Rejected before any payment was made (bad token, bad settings, 4xx)
                $this->close($attemptId, self::STATE_ANSWERED);
                throw $e;
            }
            $this->close($attemptId, self::STATE_ANSWERED, $result);
            if ($result['outcome'] === Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED) {
                $this->saveChallenge($attemptId, $auth['transaction_id'], $transientToken, $cart);
            }
            $handled = $this->orders->handleResult($result, 'browser', Pbb06Config::PROCESSING_SERVER);
            $handled['auth'] = $auth;
            return $handled;
        } finally {
            $this->orders->unlock($cart->id);
        }
    }

    /**
     * Must be called before the customer is offered a (new) payment.
     * @return array|null handleResult() of an earlier payment that did succeed; null = safe to pay
     * @throws Pbb06PaymentUnresolvedException
     */
    public function checkPrevious(Cart $cart)
    {
        $idOrder = (int)Order::getOrderByCartId($cart->id);
        if ($idOrder) {
            return array('id_order' => $idOrder, 'outcome' => '', 'id_cart' => (int)$cart->id);
        }
        $rows = $this->query('SELECT * FROM `'.self::getTableName().'` WHERE `id_cart` = '.(int)$cart->id
            .' ORDER BY `id_pbb06_attempt`');
        foreach ($rows as $row) {
            $result = null;
            if ($row['state'] === self::STATE_ANSWERED) {
                // Paid, but the order could not be created at the time
                $result = $row['outcome'] !== '' ? self::resultFromRow($row) : null;
            } elseif ($row['state'] !== self::STATE_NOT_FOUND) {
                $result = $this->resolve($row);
                if ($result) {
                    $this->close($row['id_pbb06_attempt'], self::STATE_ANSWERED, $result);
                } else {
                    $now = $this->getAttempt($row['id_pbb06_attempt']);
                    if ($now['state'] !== self::STATE_NOT_FOUND) {
                        throw new Pbb06PaymentUnresolvedException('Earlier payment attempt '.$row['id_pbb06_attempt'].' is not resolved yet');
                    }
                }
            }
            if ($result && in_array($result['outcome'], array(
                Pbb06UnifiedCheckout::OUTCOME_APPROVED,
                Pbb06UnifiedCheckout::OUTCOME_PENDING,
            ))) {
                Pbb06Logger::warning('Earlier payment '.$result['id'].' found, no new payment taken', $cart->id);
                return $this->orders->handleResult($result, 'recovery', Pbb06Config::PROCESSING_SERVER);
            }
        }
        return null;
    }

    /**
     * Same for Unified Checkout processing, where the payment never passes through our server:
     * the bank is asked whether this cart was paid already.
     * @return array|null handleResult() of an earlier payment that did succeed; null = safe to pay
     * @throws Pbb06PaymentUnresolvedException
     */
    public function checkPreviousAuto(Cart $cart)
    {
        $previous = $this->checkPrevious($cart); // attempts made before the mode was changed
        if ($previous) {
            return $previous;
        }
        try {
            $result = $this->uc->findPayment(Pbb06OrderService::reference($cart->id));
        } catch (Pbb06Exception $e) {
            throw new Pbb06PaymentUnresolvedException('Transaction search failed: '.$e->getMessage());
        }
        if (!$result || !in_array($result['outcome'], array(
            Pbb06UnifiedCheckout::OUTCOME_APPROVED,
            Pbb06UnifiedCheckout::OUTCOME_PENDING,
        ))) {
            return null;
        }
        Pbb06Logger::warning('Earlier payment '.$result['id'].' found, no new payment offered', $cart->id);
        return $this->orders->handleResult($result, 'recovery', Pbb06Config::PROCESSING_AUTO);
    }

    /**
     * Asks the bank about an attempt whose answer was lost.
     * @return array|null normalised result, null when there is none (yet)
     */
    protected function resolve(array $row)
    {
        // Payments of this cart whose answer we did receive are not the lost one.
        $known = array();
        $others = $this->query('SELECT `transaction_id` FROM `'.self::getTableName().'` WHERE `id_cart` = '.(int)$row['id_cart']
            .' AND `transaction_id` <> \'\' AND `id_pbb06_attempt` <> '.(int)$row['id_pbb06_attempt']);
        foreach ($others as $other) {
            $known[] = $other['transaction_id'];
        }
        try {
            $result = $this->uc->findPayment($row['reference'], $known);
        } catch (Pbb06Exception $e) {
            Pbb06Logger::error('Transaction search failed: '.$e->getMessage(), $row['id_cart']);
            return null; // cannot tell: stay blocked
        }
        if ($result) {
            return $result;
        }
        if (time() - strtotime($row['date_add']) >= self::HOLD_SECONDS) {
            $this->close($row['id_pbb06_attempt'], self::STATE_NOT_FOUND);
            Pbb06Logger::warning('Payment attempt '.$row['id_pbb06_attempt'].' unknown to the bank, released', $row['id_cart']);
        }
        return null;
    }

    protected function saveChallenge($attemptId, $authTransactionId, $transientToken, Cart $cart)
    {
        $ok = Db::getInstance()->update(Pbb06Config::MODULE_NAME.'_attempt', array(
            'auth_transaction_id' => pSQL($authTransactionId),
            'token_hash' => pSQL(hash('sha256', Pbb06PayerAuth::tokenId($transientToken))),
            'request_amount' => pSQL(Pbb06OrderService::formatAmount($cart->getOrderTotal(true, Cart::BOTH))),
        ), '`id_pbb06_attempt` = '.(int)$attemptId);
        if (!$ok) {
            throw new Pbb06Exception('3DS challenge could not be recorded');
        }
    }

    /**
     * The open challenge of this cart. Only valid for the same card, the same amount, once.
     * @return string authentication transaction id
     * @throws Pbb06Exception
     */
    protected function takeChallenge($transientToken, Cart $cart)
    {
        $rows = $this->query('SELECT * FROM `'.self::getTableName().'` WHERE `id_cart` = '.(int)$cart->id
            .' ORDER BY `id_pbb06_attempt` DESC LIMIT 1');
        $row = $rows ? $rows[0] : null;
        if (!$row || $row['outcome'] !== Pbb06UnifiedCheckout::OUTCOME_AUTH_REQUIRED || $row['auth_transaction_id'] === '') {
            throw new Pbb06Exception('No open 3DS challenge');
        }
        // Used up whatever happens next
        if (!Db::getInstance()->update(Pbb06Config::MODULE_NAME.'_attempt', array('auth_transaction_id' => ''),
            '`id_pbb06_attempt` = '.(int)$row['id_pbb06_attempt'])) {
            throw new Pbb06Exception('3DS challenge could not be closed');
        }
        if (time() - strtotime($row['date_add']) > self::CHALLENGE_SECONDS) {
            throw new Pbb06Exception('3DS challenge is too old');
        }
        if (!hash_equals($row['token_hash'], hash('sha256', Pbb06PayerAuth::tokenId($transientToken)))) {
            throw new Pbb06Exception('3DS challenge belongs to another card');
        }
        if ($row['request_amount'] !== Pbb06OrderService::formatAmount($cart->getOrderTotal(true, Cart::BOTH))) {
            throw new Pbb06Exception('Cart total changed during 3DS');
        }
        return $row['auth_transaction_id'];
    }

    protected function start(Cart $cart)
    {
        $now = date('Y-m-d H:i:s');
        $ok = Db::getInstance()->insert(Pbb06Config::MODULE_NAME.'_attempt', array(
            'id_cart' => (int)$cart->id,
            'reference' => pSQL(Pbb06OrderService::reference($cart->id)),
            'state' => self::STATE_STARTED,
            'date_add' => $now,
            'date_upd' => $now,
        ));
        if (!$ok) {
            throw new Pbb06Exception('Payment attempt could not be recorded, payment not sent');
        }
        return (int)Db::getInstance()->Insert_ID();
    }

    protected function close($attemptId, $state, array $result = null)
    {
        $data = array('state' => pSQL($state), 'date_upd' => date('Y-m-d H:i:s'));
        if ($result) {
            $data['transaction_id'] = pSQL((string)$result['id']);
            $data['status'] = pSQL(Tools::substr((string)$result['raw_status'], 0, 40));
            $data['outcome'] = pSQL($result['outcome']);
            $data['amount'] = $result['amount'] === null ? '' : pSQL((string)$result['amount']);
            $data['currency'] = pSQL((string)$result['currency']);
        }
        Db::getInstance()->update(Pbb06Config::MODULE_NAME.'_attempt', $data, '`id_pbb06_attempt` = '.(int)$attemptId);
    }

    protected function getAttempt($attemptId)
    {
        $rows = $this->query('SELECT * FROM `'.self::getTableName().'` WHERE `id_pbb06_attempt` = '.(int)$attemptId);
        if (!$rows) {
            throw new Pbb06PaymentUnresolvedException('Payment attempt could not be read');
        }
        return $rows[0];
    }

    /** Uncached read. A failed read blocks the payment instead of looking like "no attempts". */
    protected function query($sql)
    {
        $rows = Db::getInstance()->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new Pbb06PaymentUnresolvedException('Payment attempts could not be read');
        }
        return $rows;
    }

    protected static function resultFromRow(array $row)
    {
        return array(
            'outcome' => $row['outcome'],
            'raw_status' => $row['status'],
            'id' => $row['transaction_id'] !== '' ? $row['transaction_id'] : null,
            'reference' => $row['reference'],
            'amount' => $row['amount'] === '' ? null : (float)$row['amount'],
            'currency' => $row['currency'] !== '' ? $row['currency'] : null,
            'reason' => '',
        );
    }
}
