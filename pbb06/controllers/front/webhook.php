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

/**
 * CyberSource webhook (JSON). Register this URL with the bank / in Business Center:
 *   https://<shop>/index.php?fc=module&module=pbb06&controller=webhook
 *
 * Verifies v-c-signature, logs every notification and creates/updates the order
 * idempotently (covers customers who close the tab before the browser result arrives).
 */
class pbb06WebhookModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;
    public $auth = false;
    public $guestAllowed = true;

    public function postProcess()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            // endpoint health check during subscription setup
            $this->respond(200, 'OK');
        }

        $raw = (string)file_get_contents('php://input');
        $header = isset($_SERVER['HTTP_V_C_SIGNATURE']) ? (string)$_SERVER['HTTP_V_C_SIGNATURE'] : '';
        $json = json_decode($raw, true);

        $log = array(
            'payload_sha256' => hash('sha256', $raw),
            'notification_id' => is_array($json) && isset($json['notificationId']) ? $json['notificationId'] : '',
            'event_type' => is_array($json) && isset($json['eventType']) ? $json['eventType'] : '',
        );

        $valid = Pbb06Webhook::verifySignature(
            $raw,
            $header,
            (string)Pbb06Config::get('WH_KEY_ID', ''),
            (string)Pbb06Config::get('WH_KEY', '')
        );
        $log['signature_valid'] = $valid ? 1 : 0;

        if (!$valid) {
            $log['result'] = 'rejected: invalid signature';
            Pbb06Webhook::log($log);
            Pbb06Logger::warning('Webhook rejected: invalid signature, event='.$log['event_type']);
            $this->respond(401, 'invalid signature');
        }
        if (!is_array($json)) {
            $log['result'] = 'ignored: body is not JSON';
            Pbb06Webhook::log($log);
            $this->respond(200, 'ignored');
        }

        $result = Pbb06UnifiedCheckout::normalize($json);
        if ($result['reference'] === null && $result['id']) {
            // Some notifications only carry the transaction id: look it up.
            $uc = new Pbb06UnifiedCheckout();
            $tss = $uc->getTransaction($result['id']);
            if ($tss) {
                $result = $tss;
            }
        }
        $log['reference'] = (string)$result['reference'];
        $log['transaction_id'] = (string)$result['id'];
        $log['status'] = (string)$result['raw_status'];

        if (!Pbb06OrderService::cartIdFromReference($result['reference'])) {
            $log['result'] = 'ignored: no '.Pbb06Config::MODULE_NAME.' reference';
            Pbb06Webhook::log($log);
            $this->respond(200, 'ignored');
        }
        if (in_array($result['outcome'], array(Pbb06UnifiedCheckout::OUTCOME_ERROR, Pbb06UnifiedCheckout::OUTCOME_CANCELLED))) {
            $log['result'] = 'recorded: outcome '.$result['outcome'];
            Pbb06Webhook::log($log);
            $this->respond(200, 'recorded');
        }

        try {
            $service = new Pbb06OrderService($this->module);
            $handled = $service->handleResult($result, 'webhook', Pbb06Config::isAutoProcessing() ? 'auto' : 'server');
            $log['result'] = 'ok: outcome '.$handled['outcome'].' order '.(int)$handled['id_order'];
            Pbb06Webhook::log($log);
            $this->respond(200, 'ok');
        } catch (Pbb06Exception $e) {
            $log['result'] = 'error: '.$e->getMessage();
            Pbb06Webhook::log($log);
            Pbb06Logger::error('Webhook processing failed: '.$e->getMessage());
            // 500 makes CyberSource retry later (e.g. lock timeout)
            $this->respond(500, 'error');
        } catch (Exception $e) {
            $log['result'] = 'error: '.get_class($e);
            Pbb06Webhook::log($log);
            Pbb06Logger::error('Webhook processing failed: '.get_class($e).' '.$e->getMessage());
            $this->respond(500, 'error');
        }
    }

    protected function respond($code, $text)
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        die($text);
    }
}
