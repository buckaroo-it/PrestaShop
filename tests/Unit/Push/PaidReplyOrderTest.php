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

use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ReplyCheckTestSupport.php';

/**
 * A paid reply only completes an order for the order's currency and amount (BTI-1718).
 */
final class PaidReplyOrderTest extends TestCase
{
    private const AWAITING = 1;
    private const PAID = 2;
    private const CANCELLED = 6;

    /** @var array<int, array<string, string>> */
    private $giftcardCodes = [];

    protected function setUp(): void
    {
        \CustomerThread::reset();
        \OrderPayment::$saved = 0;
        \OrderPayment::$byReference = [];
        \Order::$byReference = [];
        \Order::$loadedState = null;
        \Currency::$isoById = [1 => 'EUR'];
        \Configuration::$values = [
            'BUCKAROO_ORDER_STATE_DEFAULT' => self::AWAITING,
            'BUCKAROO_ORDER_STATE_SUCCESS' => self::PAID,
            'PS_OS_CANCELED' => self::CANCELLED,
        ];
        \Db::reset();
        \Db::$namedLocksFree = true;
        \Db::$heldLocks = 0;
        \OrderHistory::$changes = [];
        $this->giftcardCodes = \Db::$giftcards;
        \Db::$giftcards = [];
    }

    protected function tearDown(): void
    {
        \Configuration::$values = [];
        \Db::$giftcards = $this->giftcardCodes;
    }

    public function testPaidPushWithALowerAmountMayNotChangeTheOrder(): void
    {
        $order = $this->awaitingOrder();

        $this->assertFalse($this->controller()->pushMayChange($order, self::PAID, $this->paidReply('10.00', 'EUR')));
        $this->assertStringContainsString('its amount does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testPaidPushInAnotherCurrencyMayNotChangeTheOrder(): void
    {
        $order = $this->awaitingOrder();

        $this->assertFalse($this->controller()->pushMayChange($order, self::PAID, $this->paidReply('28.80', 'USD')));
        $this->assertStringContainsString('its currency does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testPaidPushOfTheOrderMayMarkItPaid(): void
    {
        $this->assertTrue($this->controller()->pushMayChange($this->awaitingOrder(), self::PAID, $this->paidReply('28.80', 'EUR')));
        $this->assertSame([], \CustomerMessage::$added);
    }

    public function testUnpaidPushIsNotCheckedForItsAmount(): void
    {
        $cancel = $this->paidReply('0.00', 'EUR', false);

        $this->assertTrue($this->controller()->pushMayChange($this->awaitingOrder(), self::CANCELLED, $cancel));
        $this->assertSame([], \CustomerMessage::$added);
    }

    public function testGiftcardPartWithAnotherAmountThanAppliedIsRejected(): void
    {
        $this->storeGiftcard('D3A1C0FFEE0000000000000000000001', 20.00, 'EUR');

        $this->assertFalse($this->controller()->partialMatches(326, $this->paidReply('25.00', 'EUR')));
        $this->assertCount(1, \CustomerMessage::$added);
    }

    public function testGiftcardPartInAnotherCurrencyThanTheOrderIsRejected(): void
    {
        // Charged in USD; the customer then switched the cart, and so the order, to EUR.
        $this->storeGiftcard('D3A1C0FFEE0000000000000000000001', 20.00, 'USD');

        $this->assertFalse($this->controller()->partialMatches(326, $this->paidReply('20.00', 'USD')));
        $this->assertStringContainsString('its currency does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testGiftcardPartAsAppliedIsAccepted(): void
    {
        $this->storeGiftcard('D3A1C0FFEE0000000000000000000001', 20.00, 'EUR');

        $this->assertTrue($this->controller()->partialMatches(326, $this->paidReply('20.00', 'EUR')));
    }

    public function testConfirmationOfAPendingGiftcardMayPayLessThanRequested(): void
    {
        $this->storeGiftcard('D3A1C0FFEE0000000000000000000001', 50.00, 'EUR');

        $this->assertTrue($this->controller()->partialMatches(326, $this->paidReply('30.00', 'EUR')));
        $this->assertSame([], \CustomerMessage::$added);
    }

    public function testConfirmedGiftcardMustMatchItsAmount(): void
    {
        $this->storeGiftcard('D3A1C0FFEE0000000000000000000001', 20.00, 'EUR', 190);

        $this->assertFalse($this->controller()->partialMatches(326, $this->paidReply('15.00', 'EUR')));
        $this->assertStringContainsString('its amount does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testOtherPartMayPayAtMostWhatIsOpen(): void
    {
        $giftcard = new \OrderPayment();
        $giftcard->transaction_id = 'GIFTCARD000000000000000000000001';
        $giftcard->amount = 20.00;
        \OrderPayment::$byReference = [$giftcard];

        $this->assertTrue($this->controller()->partialMatches(326, $this->paidReply('8.80', 'EUR')));
        $this->assertFalse($this->controller()->partialMatches(326, $this->paidReply('28.80', 'EUR')));
    }

    public function testCustomerReturnLeavesTheOrderToThePushWhileItIsLocked(): void
    {
        \Db::$namedLocksFree = false;

        $this->assertFalse($this->controller()->markPaid(326, $this->paidReply('10.00', 'EUR')));
        $this->assertSame([], \CustomerMessage::$added);
    }

    public function testPaidReplyWithALowerAmountDoesNotCompleteTheOrder(): void
    {
        $controller = $this->controller();

        $this->assertFalse($controller->markPaid(326, $this->paidReply('10.00', 'EUR')));

        $this->assertSame(0, \OrderPayment::$saved, 'no payment booked');
        $this->assertCount(1, \CustomerMessage::$added);
        $this->assertTrue((bool) \CustomerMessage::$added[0]->private);
        $this->assertStringContainsString('its amount does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testPaidReplyInAnotherCurrencyDoesNotCompleteTheOrder(): void
    {
        $controller = $this->controller();

        $this->assertFalse($controller->markPaid(326, $this->paidReply('28.80', 'USD')));

        $this->assertSame(0, \OrderPayment::$saved, 'no payment booked');
        $this->assertCount(1, \CustomerMessage::$added);
        $this->assertStringContainsString('its currency does not match the order', \CustomerMessage::$added[0]->message);
    }

    public function testTheSameRejectedReplyIsNotedOnce(): void
    {
        $controller = $this->controller();
        $reply = $this->paidReply('10.00', 'EUR');

        $controller->markPaid(326, $reply);
        $controller->markPaid(326, $reply);

        $this->assertCount(1, \CustomerMessage::$added);
    }

    public function testPaidReplyOfTheOrderTotalInTheOrderCurrencyMatches(): void
    {
        $this->assertTrue($this->controller()->matches(new \Order(326), $this->paidReply('28.80', 'EUR')));
        $this->assertSame([], \CustomerMessage::$added);
    }

    public function testPaidReplyOfACartSplitOverCarriersMatchesTheTotalOfItsOrders(): void
    {
        $first = new \Order(326);
        $second = new \Order(327);
        $second->total_paid = 11.20;
        \Order::$byReference = [$first, $second];

        $this->assertTrue($this->controller()->matches($first, $this->paidReply('40.00', 'EUR')));
        $this->assertFalse($this->controller()->matches($first, $this->paidReply('28.80', 'EUR')), 'one order of the cart only');
    }

    public function testPaidReplyOfACartSplitOverCarriersWithoutFeeMatchesTheTotalOfItsOrders(): void
    {
        $first = new \Order(326);
        $second = new \Order(327);
        $second->total_paid = 11.20;
        \Order::$byReference = [$first, $second];
        $this->storeFee(0.0);

        $this->assertTrue($this->controller()->matches($first, $this->paidReply('40.00', 'EUR')));
        $this->assertFalse($this->controller()->matches($first, $this->paidReply('28.80', 'EUR')), 'one order of the cart only');
    }

    public function testFirstRequestWithoutFeeMayStillBePaidAfterARequestWithFee(): void
    {
        $order = new \Order(326);
        $order->total_paid = 31.30;
        $this->storeFee(0.0);
        $this->storeFee(2.50);

        $this->assertTrue($this->controller()->matches($order, $this->paidReply('28.80', 'EUR')));
        $this->assertTrue($this->controller()->matches($order, $this->paidReply('31.30', 'EUR')));
    }

    public function testPaidReplyWithThePaymentFeeMatchesTheOrderTotal(): void
    {
        $order = new \Order(326);
        $order->total_paid = 31.30;
        $this->storeFee(2.50);

        $this->assertTrue($this->controller()->matches($order, $this->paidReply('31.30', 'EUR')));
        $this->assertFalse($this->controller()->matches($order, $this->paidReply('28.80', 'EUR')), 'without the fee requested');
    }

    public function testAfterARetryWithoutFeeBothRequestsMayBePaid(): void
    {
        // The first request added a 2.50 fee to the order; the retry without a fee left it.
        $order = new \Order(326);
        $order->total_paid = 31.30;
        $this->storeFee(2.50);
        $this->storeFee(0.0);

        $this->assertTrue($this->controller()->matches($order, $this->paidReply('28.80', 'EUR')));
        $this->assertTrue($this->controller()->matches($order, $this->paidReply('31.30', 'EUR')));
        $this->assertFalse($this->controller()->matches($order, $this->paidReply('30.00', 'EUR')));
    }

    public function testThePaidOrderClearsTheAmountDifferenceOfItsAttempt(): void
    {
        $attempt = $this->attemptWithDifference(326);

        $this->controller()->clearMismatch($attempt, 326);

        $this->assertFalse(RawPaymentAttemptRepository::hasAmountMismatch(
            (new RawPaymentAttemptRepository())->findById((int) $attempt['id_bk_payment_attempt'])
        ));
    }

    public function testAnotherOrderLeavesTheAmountDifferenceOfTheAttempt(): void
    {
        $attempt = $this->attemptWithDifference(326);

        $this->controller()->clearMismatch($attempt, 327);
        $this->controller()->clearMismatch(null, 326);

        $this->assertTrue(RawPaymentAttemptRepository::hasAmountMismatch(
            (new RawPaymentAttemptRepository())->findById((int) $attempt['id_bk_payment_attempt'])
        ));
    }

    public function testThePaidChangeClearsTheAmountDifferenceInItsOrderLock(): void
    {
        \Order::$loadedState = self::AWAITING;
        $attempt = $this->attemptWithDifference(326);
        $controller = $this->controller();

        $this->assertTrue($controller->updatePending(326, self::PAID, $attempt));

        $this->assertSame([self::PAID], \OrderHistory::$changes);
        $this->assertSame([1], $controller->locksHeldAtClear, 'cleared before the order lock was released');
        $this->assertFalse(RawPaymentAttemptRepository::hasAmountMismatch(
            (new RawPaymentAttemptRepository())->findById((int) $attempt['id_bk_payment_attempt'])
        ));
    }

    public function testAnOrderThatIsNotChangedKeepsTheAmountDifference(): void
    {
        // Paid already (by the push): the return changes nothing and clears nothing.
        \Order::$loadedState = self::PAID;
        $attempt = $this->attemptWithDifference(326);
        $controller = $this->controller();

        $this->assertFalse($controller->updatePending(326, self::PAID, $attempt));

        $this->assertSame([], $controller->locksHeldAtClear);
        $this->assertTrue(RawPaymentAttemptRepository::hasAmountMismatch(
            (new RawPaymentAttemptRepository())->findById((int) $attempt['id_bk_payment_attempt'])
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function attemptWithDifference(int $orderId): array
    {
        $attempts = new RawPaymentAttemptRepository();
        $attempt = $attempts->start(55, 1, 'ideal', 'iDEAL', 'EUR');
        $this->assertNotNull($attempt);
        $attempts->markPaid((int) $attempt['id_bk_payment_attempt'], $orderId, 'D3A1C0FFEE0000000000000000000001', true);

        return $attempt;
    }

    private function awaitingOrder(): \Order
    {
        $order = new \Order(326);
        $order->current_state = self::AWAITING;

        return $order;
    }

    private function storeFee(float $feeInclTax): void
    {
        (new \Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository())->insertFee('GGADEYTRM', 55, 326, $feeInclTax, $feeInclTax, 'EUR');
    }

    private function storeGiftcard(string $transactionKey, float $amount, string $currency, int $status = 791): void
    {
        \Db::getInstance()->insert('bk_group_transaction', [
            'cart_id' => 55,
            'transaction_key' => $transactionKey,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
        ]);
    }

    private function paidReply(string $amount, string $currency, bool $paid = true): object
    {
        return new class($amount, $currency, $paid) {
            public $transactions = 'D3A1C0FFEE0000000000000000000001';
            public $amount;
            public $currency;
            private $paid;

            public function __construct(string $amount, string $currency, bool $paid)
            {
                $this->amount = $amount;
                $this->currency = $currency;
                $this->paid = $paid;
            }

            public function isPaid(): bool
            {
                return $this->paid;
            }
        };
    }

    private function controller(): object
    {
        return new class extends \BuckarooCommonController {
            public function markPaid(int $orderId, $response): bool
            {
                return $this->markOrderPaidAfterSuccessfulReturn($orderId, $response);
            }

            public function pushMayChange(\Order $order, int $newStatus, $response): bool
            {
                return $this->pushMayChangeOrder($order, $newStatus, $response);
            }

            public function partialMatches(int $orderId, $response): bool
            {
                return $this->partialPaymentMatches($response, $orderId);
            }

            /** @var int[] Named locks held each time the amount difference was cleared. */
            public $locksHeldAtClear = [];

            public function clearMismatch(?array $attempt, int $orderId): void
            {
                $this->clearAttemptAmountMismatch($attempt, $orderId);
            }

            public function updatePending(int $orderId, int $newStatus, ?array $attempt): bool
            {
                return $this->updatePendingOrderStatus($orderId, $newStatus, false, OrderStateTransition::CHANNEL_RETURN, null, true, true, $attempt);
            }

            protected function clearAttemptAmountMismatch(?array $attempt, int $orderId): void
            {
                if ($attempt !== null) {
                    $this->locksHeldAtClear[] = \Db::$heldLocks;
                }
                parent::clearAttemptAmountMismatch($attempt, $orderId);
            }

            public function matches(\Order $order, $response): bool
            {
                return $this->replyMatchesOrder($response, $order);
            }
        };
    }
}
