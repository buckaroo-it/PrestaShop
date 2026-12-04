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

namespace Buckaroo\PrestaShop\Tests\Unit\Service;

use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use PHPUnit\Framework\TestCase;

/**
 * Giftcards count towards a cart only in the cart's currency (BTI-1718).
 */
final class BuckarooGroupTransactionCurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        \Db::reset();
        $this->giftcard('GIFTCARDEUR', 20.00, 'EUR');
        $this->giftcard('GIFTCARDGBP', 5.00, 'GBP');
        $this->giftcard('GIFTCARDOLD', 3.00, '');
    }

    public function testOnlyGiftcardsInTheCartCurrencyAreCounted(): void
    {
        $service = $this->service('EUR');

        $this->assertSame(['GIFTCARDEUR', 'GIFTCARDOLD'], array_column($service->getGroupTransactionItems(55), 'transaction_key'));
        $this->assertSame(23.00, $service->getAlreadyPaid(55));
        $this->assertSame(27.00, $service->getRemainingAmount(55, 50.00));
        $this->assertSame(['GIFTCARDEUR', 'GIFTCARDOLD'], array_column($service->getDisplayItems(55), 'transaction_key'));
    }

    public function testConfirmingAPendingGiftcardStoresTheConfirmedAmount(): void
    {
        \Db::getInstance()->insert('bk_group_transaction', [
            'cart_id' => 55,
            'transaction_key' => 'GIFTCARDPENDING',
            'amount' => 50.00,
            'currency' => 'EUR',
            'status' => 791,
        ]);
        $service = $this->service('EUR');

        $service->confirmPendingAmount('GIFTCARDPENDING', 30.00);

        $this->assertSame(30.00, (float) $service->findByTransactionKey('GIFTCARDPENDING')['amount']);
    }

    public function testConfirmedGiftcardKeepsItsAmount(): void
    {
        $service = $this->service('EUR');

        $service->confirmPendingAmount('GIFTCARDEUR', 5.00);

        $this->assertSame(20.00, (float) $service->findByTransactionKey('GIFTCARDEUR')['amount']);
    }

    public function testCurrencyIsComparedWithoutCase(): void
    {
        $this->assertSame(8.00, $this->service('gbp')->getAlreadyPaid(55));
    }

    public function testGiftcardChargedInAnotherCurrencyIsReported(): void
    {
        $this->assertSame('GBP', $this->service('EUR')->getOtherGiftcardCurrency(55));
        $this->assertSame('EUR', $this->service('GBP')->getOtherGiftcardCurrency(55));
    }

    public function testCartWithGiftcardsOnlyInItsCurrencyReportsNone(): void
    {
        \Db::reset();
        $this->giftcard('GIFTCARDEUR', 20.00, 'EUR');
        $this->giftcard('GIFTCARDOLD', 3.00, '');

        $this->assertNull($this->service('EUR')->getOtherGiftcardCurrency(55));
        $this->assertNull($this->service('EUR')->getOtherGiftcardCurrency(56));
    }

    public function testCheckoutShowsNoGiftcardAmountsWhileAGiftcardIsInAnotherCurrency(): void
    {
        // The session still holds the amounts of the giftcard paid in GBP.
        $this->assertSame(
            ['already_paid' => 0.0, 'remaining' => 0.0, 'other_currency' => 'GBP'],
            $this->service('EUR')->checkoutAmounts(55, 100.00, 5.00, 95.00)
        );
    }

    public function testCheckoutShowsTheStoredGiftcardAmounts(): void
    {
        \Db::reset();
        $this->giftcard('GIFTCARDEUR', 20.00, 'EUR');

        $this->assertSame(
            ['already_paid' => 20.0, 'remaining' => 80.0, 'other_currency' => null],
            $this->service('EUR')->checkoutAmounts(55, 100.00, 0.0, 0.0)
        );
    }

    public function testCheckoutUsesTheSessionAmountsUntilTheGiftcardIsStored(): void
    {
        \Db::reset();
        $giftcards = \Db::$giftcards;
        \Db::$giftcards = [];

        try {
            $this->assertSame(
                ['already_paid' => 20.0, 'remaining' => 30.0, 'other_currency' => null],
                $this->service('EUR')->checkoutAmounts(55, 50.00, 20.00, 30.00)
            );
        } finally {
            \Db::$giftcards = $giftcards;
        }
    }

    private function service(string $cartCurrency): BuckarooGroupTransactionService
    {
        return new BuckarooGroupTransactionService(function (int $cartId) use ($cartCurrency): string {
            return $cartCurrency;
        });
    }

    private function giftcard(string $transactionKey, float $amount, string $currency): void
    {
        \Db::getInstance()->insert('bk_group_transaction', [
            'cart_id' => 55,
            'transaction_key' => $transactionKey,
            'amount' => $amount,
            'refunded_amount' => 0,
            'currency' => $currency,
            'card_code' => '',
            'status' => 190,
        ]);
    }
}
