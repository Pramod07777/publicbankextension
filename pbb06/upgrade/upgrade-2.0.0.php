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
 * 1.x (Secure Acceptance) -> 2.0.0 (Unified Checkout).
 *
 * Existing shops keep taking payments through Secure Acceptance after the upgrade:
 * the legacy toggle is switched ON when SA credentials exist. Switch it off in the module
 * settings once the Unified Checkout credentials are entered and tested.
 */
function upgrade_module_2_0_0($module)
{
    if (!Pbb06Installer::install($module)) {
        return false;
    }
    if (Configuration::get(Pbb06Config::PREFIX.'LEGACY_SA') === false
        && Configuration::get('pbb06_ACCESS_KEY') && Configuration::get('pbb06_PROFILE_ID')
    ) {
        Pbb06Config::set('LEGACY_SA', 1);
    }
    return true;
}
