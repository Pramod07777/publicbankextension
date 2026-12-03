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
 * Shared by pbb06::install() and upgrade/upgrade-2.0.0.php.
 */
class Pbb06Installer
{
    public static function getHooks()
    {
        return array('paymentOptions', 'paymentReturn', 'displayAdminOrder', 'actionFrontControllerSetMedia');
    }

    public static function install(Module $module)
    {
        return self::createTables()
            && self::registerHooks($module)
            && self::createPendingState($module)
            && self::setDefaults();
    }

    public static function registerHooks(Module $module)
    {
        foreach (self::getHooks() as $hook) {
            if (!$module->isRegisteredInHook($hook) && !$module->registerHook($hook)) {
                return false;
            }
        }
        return true;
    }

    public static function createTables()
    {
        $engine = _MYSQL_ENGINE_;
        $db = Db::getInstance();
        $ok = $db->execute('CREATE TABLE IF NOT EXISTS `'.Pbb06OrderService::getTableName().'` (
            `id_pbb06_transaction` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_cart` INT(10) UNSIGNED NOT NULL,
            `id_order` INT(10) UNSIGNED NOT NULL DEFAULT 0,
            `reference` VARCHAR(32) NOT NULL DEFAULT \'\',
            `plan_months` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
            `instalment_amount` DECIMAL(20,2) NOT NULL DEFAULT 0,
            `first_instalment_amount` DECIMAL(20,2) NOT NULL DEFAULT 0,
            `plan_sent_in` VARCHAR(16) NOT NULL DEFAULT \'\',
            `transaction_id` VARCHAR(64) NOT NULL DEFAULT \'\',
            `status` VARCHAR(40) NOT NULL DEFAULT \'\',
            `outcome` VARCHAR(16) NOT NULL DEFAULT \'\',
            `amount` DECIMAL(20,6) NOT NULL DEFAULT 0,
            `currency` VARCHAR(3) NOT NULL DEFAULT \'\',
            `source` VARCHAR(16) NOT NULL DEFAULT \'\',
            `mode` VARCHAR(16) NOT NULL DEFAULT \'\',
            `environment` VARCHAR(8) NOT NULL DEFAULT \'\',
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            PRIMARY KEY (`id_pbb06_transaction`),
            UNIQUE KEY `id_cart` (`id_cart`),
            KEY `id_order` (`id_order`),
            KEY `transaction_id` (`transaction_id`)
        ) ENGINE='.$engine.' DEFAULT CHARSET=utf8');

        $ok = $ok && $db->execute('CREATE TABLE IF NOT EXISTS `'.Pbb06Webhook::getTableName().'` (
            `id_pbb06_webhook_log` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `notification_id` VARCHAR(255) NOT NULL DEFAULT \'\',
            `event_type` VARCHAR(255) NOT NULL DEFAULT \'\',
            `reference` VARCHAR(255) NOT NULL DEFAULT \'\',
            `transaction_id` VARCHAR(255) NOT NULL DEFAULT \'\',
            `status` VARCHAR(255) NOT NULL DEFAULT \'\',
            `signature_valid` TINYINT(1) NOT NULL DEFAULT 0,
            `result` VARCHAR(255) NOT NULL DEFAULT \'\',
            `payload_sha256` VARCHAR(255) NOT NULL DEFAULT \'\',
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_pbb06_webhook_log`),
            KEY `notification_id` (`notification_id`(64)),
            KEY `reference` (`reference`(32))
        ) ENGINE='.$engine.' DEFAULT CHARSET=utf8');

        $ok = $ok && $db->execute('CREATE TABLE IF NOT EXISTS `'.Pbb06ServerPayment::getTableName().'` (
            `id_pbb06_attempt` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_cart` INT(10) UNSIGNED NOT NULL,
            `reference` VARCHAR(32) NOT NULL DEFAULT \'\',
            `state` VARCHAR(16) NOT NULL DEFAULT \'\',
            `transaction_id` VARCHAR(64) NOT NULL DEFAULT \'\',
            `status` VARCHAR(40) NOT NULL DEFAULT \'\',
            `outcome` VARCHAR(16) NOT NULL DEFAULT \'\',
            `amount` VARCHAR(20) NOT NULL DEFAULT \'\',
            `currency` VARCHAR(3) NOT NULL DEFAULT \'\',
            `auth_transaction_id` VARCHAR(64) NOT NULL DEFAULT \'\',
            `token_hash` VARCHAR(64) NOT NULL DEFAULT \'\',
            `request_amount` VARCHAR(20) NOT NULL DEFAULT \'\',
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            PRIMARY KEY (`id_pbb06_attempt`),
            KEY `id_cart` (`id_cart`)
        ) ENGINE='.$engine.' DEFAULT CHARSET=utf8');

        return $ok && self::addMissingColumns();
    }

    /**
     * Adds columns introduced after the table was first created (safe to run repeatedly).
     */
    public static function addMissingColumns()
    {
        $db = Db::getInstance();
        $table = Pbb06OrderService::getTableName();
        $columns = array(
            'instalment_amount' => 'DECIMAL(20,2) NOT NULL DEFAULT 0 AFTER `plan_months`',
            'first_instalment_amount' => 'DECIMAL(20,2) NOT NULL DEFAULT 0 AFTER `instalment_amount`',
            'plan_sent_in' => 'VARCHAR(16) NOT NULL DEFAULT \'\' AFTER `first_instalment_amount`',
        );
        foreach ($columns as $name => $definition) {
            $exists = $db->executeS('SHOW COLUMNS FROM `'.$table.'` LIKE \''.pSQL($name).'\'');
            if (!$exists && !$db->execute('ALTER TABLE `'.$table.'` ADD `'.$name.'` '.$definition)) {
                return false;
            }
        }
        return true;
    }

    /**
     * "Awaiting Public Bank payment review" - used when CyberSource returns a review/pending
     * decision (e.g. Decision Manager). The webhook later moves it to accepted or error.
     */
    public static function createPendingState(Module $module)
    {
        $existing = Pbb06Config::getPendingStateId();
        if ($existing) {
            $state = new OrderState($existing);
            if (Validate::isLoadedObject($state) && !$state->deleted) {
                return true;
            }
        }
        $state = new OrderState();
        $state->name = array();
        foreach (Language::getLanguages(false) as $language) {
            $state->name[$language['id_lang']] = 'Awaiting Public Bank payment review';
        }
        $state->module_name = $module->name;
        $state->color = '#4169E1';
        $state->send_email = false;
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;
        $state->invoice = false;
        $state->paid = false;
        $state->unremovable = true;
        if (!$state->add()) {
            return false;
        }
        return Pbb06Config::set('OS_PENDING', (int)$state->id);
    }

    public static function setDefaults()
    {
        $defaults = array(
            'UC_SESSIONS_PATH' => Pbb06Config::DEFAULT_SESSIONS_PATH,
            'UC_PROCESSING' => Pbb06Config::PROCESSING_AUTO, // Visa, Dec 2026: allowed for instalments, the merchant ID selects the plan
            'UC_CAPTURE' => 'sale',
            'UC_3DS' => 1,
            'UC_DM' => 0,
            'UC_INSTALMENT_MODE' => Pbb06Config::INSTALMENT_NONE, // PBB: the merchant ID identifies the plan
            'UC_INSTALMENT_JSON' => Pbb06Config::DEFAULT_INSTALMENT_JSON,
            'UC_MIN_AMOUNT' => Pbb06Config::DEFAULT_MIN_AMOUNT,
            'UC_DECLINE_ORDER' => 1,
        );
        foreach ($defaults as $key => $value) {
            if (Configuration::get(Pbb06Config::PREFIX.$key) === false) {
                Pbb06Config::set($key, $value);
            }
        }
        return true;
    }
}
