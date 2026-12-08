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

namespace Buckaroo\PrestaShop\Tests\Unit\Push;

use Buckaroo\PrestaShop\Src\Push\PaidAmountCheck;
use PHPUnit\Framework\TestCase;

final class PaidAmountCheckTest extends TestCase
{
    public function testPaymentOfTheOrderTotalInTheOrderCurrencyMatches(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 49.95, 'EUR', [49.95], 0.0));
    }

    public function testLowerAmountDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::payment('EUR', 10.00, 'EUR', [49.95], 0.0));
    }

    public function testOtherCurrencyDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::payment('USD', 49.95, 'EUR', [49.95], 0.0));
    }

    public function testMissingCurrencyDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::payment(null, 49.95, 'EUR', [49.95], 0.0));
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::payment('', 49.95, 'EUR', [49.95], 0.0));
    }

    public function testCurrencyIsComparedWithoutCaseOrSpaces(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment(' eur ', 49.95, 'EUR', [49.95], 0.0));
    }

    public function testRemainderAfterGiftcardsMatches(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 30.00, 'EUR', [50.00], 20.00));
    }

    public function testRemainderWithoutGiftcardsDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::payment('EUR', 30.00, 'EUR', [50.00], 0.0));
    }

    public function testFullAmountStillMatchesWhenGiftcardsWerePaid(): void
    {
        // The group transaction that closes a giftcard checkout carries the order total.
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 50.00, 'EUR', [50.00], 20.00));
    }

    public function testAmountIsComparedToTheCent(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 49.949, 'EUR', [49.95], 0.0));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::payment('EUR', 49.94, 'EUR', [49.95], 0.0));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::payment('EUR', 49.96, 'EUR', [49.95], 0.0));
    }

    public function testPaymentMatchesAnyOfTheExpectedTotals(): void
    {
        // Each request made for the order: here one without and one with a payment fee.
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 50.00, 'EUR', [50.00, 52.50], 0.0));
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::payment('EUR', 52.50, 'EUR', [50.00, 52.50], 0.0));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::payment('EUR', 51.00, 'EUR', [50.00, 52.50], 0.0));
    }

    public function testPartialPaymentUpToTheOpenAmountMatches(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::partialPayment('EUR', 30.00, 'EUR', 30.00));
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::partialPayment('EUR', 10.00, 'EUR', 30.00));
    }

    public function testPartialPaymentAboveTheOpenAmountOrWithoutAmountDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::partialPayment('EUR', 30.01, 'EUR', 30.00));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::partialPayment('EUR', 0.0, 'EUR', 30.00));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::partialPayment('EUR', 10.00, 'EUR', 0.0));
    }

    public function testPartialPaymentInOtherCurrencyDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::partialPayment('GBP', 20.00, 'EUR', 50.00));
    }

    public function testGiftcardPartMatchesTheAmountAndCurrencyStoredWhenItWasApplied(): void
    {
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::giftcardPart('EUR', 20.00, 'EUR', 20.00));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::giftcardPart('EUR', 25.00, 'EUR', 20.00));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::giftcardPart('EUR', 15.00, 'EUR', 20.00));
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::giftcardPart('USD', 20.00, 'EUR', 20.00));
    }

    public function testGiftcardPartInAnotherCurrencyThanTheOrderDoesNotMatch(): void
    {
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::giftcardPart('EUR', 20.00, 'EUR', 20.00, 'USD'));
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::giftcardPart('EUR', 20.00, 'EUR', 20.00, 'eur'));
    }

    public function testConfirmationOfAPendingGiftcardMayPayUpToTheRequestedAmount(): void
    {
        // A pending giftcard is stored with the requested amount; the card may cover less.
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::giftcardPart('EUR', 30.00, 'EUR', 50.00, 'EUR', true));
        $this->assertSame(PaidAmountCheck::MATCH, PaidAmountCheck::giftcardPart('EUR', 50.00, 'EUR', 50.00, null, true));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::giftcardPart('EUR', 50.01, 'EUR', 50.00, null, true));
        $this->assertSame(PaidAmountCheck::AMOUNT_MISMATCH, PaidAmountCheck::giftcardPart('EUR', 0.00, 'EUR', 50.00, null, true));
        $this->assertSame(PaidAmountCheck::CURRENCY_MISMATCH, PaidAmountCheck::giftcardPart('USD', 30.00, 'EUR', 50.00, null, true));
    }
}
