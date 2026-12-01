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
*
*  @author PrestaShop SA <contact@prestashop.com>
*  @copyright  2007-2016 PrestaShop SA
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

/**
 * @deprecated PS 1.5 entry point. Kept only in case a Secure Acceptance profile still uses
 * modules/pbb06/validation2.php as its receipt URL. HTTP 307 keeps the POST body, so the
 * signed response reaches the front controller, which verifies it.
 * REMOVE-AFTER-GO-LIVE together with the legacy toggle.
 */
include(dirname(__FILE__).'/../../config/config.inc.php');

$url = Context::getContext()->link->getModuleLink('pbb06', 'validation', array(), true);
header('Location: '.$url, true, 307);
exit;
