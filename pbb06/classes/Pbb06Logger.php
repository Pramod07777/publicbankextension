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
 * Writes to PrestaShop logs (Advanced Parameters > Logs).
 * Never pass secrets in; as a second line of defence card numbers and JWTs are masked.
 */
class Pbb06Logger
{
    const INFO = 1;
    const WARNING = 2;
    const ERROR = 3;

    public static function info($message, $idCart = null)
    {
        self::log($message, self::INFO, $idCart);
    }

    public static function warning($message, $idCart = null)
    {
        self::log($message, self::WARNING, $idCart);
    }

    public static function error($message, $idCart = null)
    {
        self::log($message, self::ERROR, $idCart);
    }

    public static function log($message, $severity, $idCart = null)
    {
        $message = '['.Pbb06Config::MODULE_NAME.'] '.self::mask((string)$message);
        // PrestaShopLogger validates with Validate::isMessage(), which rejects < > { }
        $message = str_replace(array('<', '>', '{', '}'), array('(', ')', '(', ')'), $message);
        if (Tools::strlen($message) > 1000) {
            $message = Tools::substr($message, 0, 1000).'...';
        }
        try {
            PrestaShopLogger::addLog($message, (int)$severity, null, 'Cart', $idCart ? (int)$idCart : null, true);
        } catch (Exception $e) {
            // logging must never break checkout
        }
    }

    /**
     * Masks PAN-like digit runs (keeps last 4) and JWT-like strings.
     * @param string $text
     * @return string
     */
    public static function mask($text)
    {
        $text = preg_replace_callback('/\b\d{12,19}\b/', function ($m) {
            return str_repeat('X', Tools::strlen($m[0]) - 4).Tools::substr($m[0], -4);
        }, $text);
        $text = preg_replace('/eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+/', '(jwt)', $text);
        return $text;
    }
}
