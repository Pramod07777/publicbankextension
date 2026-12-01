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
 * The instalment split for this module's plan (Pbb06Config::PLAN_MONTHS).
 * Single source for checkout display, the data sent to the bank and the admin order view.
 *
 * Amounts are split in cents so the instalments always add up exactly to the total;
 * the rounding remainder is added to the first instalment
 * (e.g. RM100.00 / 6 = 16.70 + 5 x 16.66).
 */
class Pbb06Instalment
{
    /**
     * @param float $total order total in MYR
     * @param int|null $months defaults to the module plan
     * @return array months, total, instalment_amount (regular), first_instalment_amount, schedule[]
     */
    public static function split($total, $months = null)
    {
        $months = $months ? (int)$months : (int)Pbb06Config::PLAN_MONTHS;
        $totalCents = (int)round((float)$total * 100);
        $regularCents = (int)floor($totalCents / $months);
        $firstCents = $totalCents - $regularCents * ($months - 1);

        $schedule = array();
        for ($i = 1; $i <= $months; $i++) {
            $schedule[] = array(
                'number' => $i,
                'amount' => self::fmt($i === 1 ? $firstCents : $regularCents),
            );
        }

        return array(
            'months' => $months,
            'total' => self::fmt($totalCents),
            'instalment_amount' => self::fmt($regularCents),
            'first_instalment_amount' => self::fmt($firstCents),
            'has_rounding' => $firstCents !== $regularCents,
            'schedule' => $schedule,
        );
    }

    /**
     * Placeholders available in the "Instalment JSON" setting.
     * @return array placeholder => value
     */
    public static function placeholders($total)
    {
        $split = self::split($total);
        return array(
            '{months}' => (string)$split['months'],
            '{instalment_amount}' => $split['instalment_amount'],
            '{first_instalment_amount}' => $split['first_instalment_amount'],
            '{total_amount}' => $split['total'],
        );
    }

    protected static function fmt($cents)
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
