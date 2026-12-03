<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this file
 *
 *  @author    Buckaroo.nl <plugins@buckaroo.nl>
 *  @copyright Copyright (c) Buckaroo B.V.
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Buckaroo\PrestaShop\Src\Push;

use Buckaroo\PrestaShop\Src\Service\OrderAfterPayment;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Whether a paid reply (push, customer return or direct response) belongs to the
 * order it names: same currency and the amount the order expects (BTI-1718).
 */
final class PaidAmountCheck
{
    public const MATCH = 'match';
    public const AMOUNT_MISMATCH = 'amount';
    public const CURRENCY_MISMATCH = 'currency';

    /**
     * A payment of the whole order: one of the expected order totals, or what is left of it
     * after the giftcards of the same checkout (the amount the payment request asked for).
     *
     * @param float[] $expectedTotals the order total; for a cart PrestaShop split over several
     *                                carriers also the total of all orders of the reference
     */
    public static function payment(?string $replyCurrency, float $paid, string $orderCurrency, array $expectedTotals, float $paidByGiftcards): string
    {
        if (!self::currencyMatches($replyCurrency, $orderCurrency)) {
            return self::CURRENCY_MISMATCH;
        }

        foreach ($expectedTotals as $total) {
            if (OrderAfterPayment::amountMatches($paid, (float) $total)) {
                return self::MATCH;
            }

            // The rest of an order part paid with giftcards (group transaction).
            if ($paidByGiftcards > 0 && OrderAfterPayment::amountMatches($paid, (float) $total - $paidByGiftcards)) {
                return self::MATCH;
            }
        }

        return self::AMOUNT_MISMATCH;
    }

    /**
     * A part of a group transaction without a stored giftcard row (the rest paid with
     * another method): it may pay at most what is still open on the order.
     */
    public static function partialPayment(?string $replyCurrency, float $paid, string $orderCurrency, float $openAmount): string
    {
        if (!self::currencyMatches($replyCurrency, $orderCurrency)) {
            return self::CURRENCY_MISMATCH;
        }

        return self::paysAtMost($paid, $openAmount) ? self::MATCH : self::AMOUNT_MISMATCH;
    }

    /**
     * A giftcard part: the amount and currency stored when the giftcard was applied, and,
     * once the order exists, the order currency (the cart currency may have changed since).
     *
     * A giftcard that was still pending is stored with the requested amount; the card may
     * have covered less, so its confirmation may pay up to that amount.
     */
    public static function giftcardPart(?string $replyCurrency, float $paid, string $storedCurrency, float $storedAmount, ?string $orderCurrency = null, bool $storedIsPending = false): string
    {
        if (!self::currencyMatches($replyCurrency, $storedCurrency)
            || ($orderCurrency !== null && !self::currencyMatches($replyCurrency, $orderCurrency))
        ) {
            return self::CURRENCY_MISMATCH;
        }

        if ($storedIsPending) {
            return self::paysAtMost($paid, $storedAmount) ? self::MATCH : self::AMOUNT_MISMATCH;
        }

        return OrderAfterPayment::amountMatches($paid, $storedAmount) ? self::MATCH : self::AMOUNT_MISMATCH;
    }

    private static function paysAtMost(float $paid, float $limit): bool
    {
        $paidCents = (int) round($paid * 100);

        return $paidCents > 0 && $paidCents <= (int) round($limit * 100);
    }

    private static function currencyMatches(?string $replyCurrency, string $orderCurrency): bool
    {
        $reply = strtoupper(trim((string) $replyCurrency));

        return $reply !== '' && $reply === strtoupper(trim($orderCurrency));
    }
}
