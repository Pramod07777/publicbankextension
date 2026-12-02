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

/*
 * 3-D Secure: the card bank sends the customer here, inside the challenge iframe.
 * Only tells our checkout page that the challenge is over. The posted data is not used:
 * the result is always checked server to server.
 *
 * PrestaShop is NOT loaded on purpose. This is a cross-site POST, so the browser may leave
 * out the customer's cookie, and PrestaShop would then replace it and empty the checkout.
 */
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?><!doctype html>
<html><head><meta charset="utf-8"><title>3-D Secure</title></head>
<body><script>
(function () {
    var w = window;
    while (w !== w.parent) {
        w = w.parent;
        w.postMessage('pbb06-challenge-done', window.location.origin);
    }
}());
</script></body></html>
