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

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ReplyCheckTestSupport.php';

/**
 * The push and the customer return of one payment book it on the order once (BTI-2268):
 * both book under the order lock, and a transaction key is booked on one payment only.
 */
final class ReplyPaymentBookingTest extends TestCase
{
    private const KEY = 'D3A1C0FFEE0000000000000000000001';

    /** @var array<int, array<string, string>> */
    private $giftcardCodes = [];

    protected function setUp(): void
    {
        \OrderPayment::$saved = 0;
        \OrderPayment::$savedUnderLock = 0;
        \OrderPayment::$keepSaved = true;
        \OrderPayment::$byReference = [];
        \Order::$loadedState = null;
        \Db::reset();
        \Db::$namedLocksFree = true;
        \Db::$heldLocks = 0;
        $this->giftcardCodes = \Db::$giftcards;
        \Db::$giftcards = [];
    }

    protected function tearDown(): void
    {
        \OrderPayment::$keepSaved = false;
        \OrderPayment::$byReference = [];
        \Db::$giftcards = $this->giftcardCodes;
    }

    public function testReturnBooksThePaymentWhileHoldingTheOrderLock(): void
    {
        $this->assertTrue($this->controller()->recordReply(326, $this->paidReply('28.80')));

        $this->assertSame(1, \OrderPayment::$saved);
        $this->assertSame(1, \OrderPayment::$savedUnderLock);
        $this->assertSame(0, \Db::$heldLocks, 'lock released');
    }

    public function testPreparingThePaidStateBooksThePaymentWhileHoldingTheOrderLock(): void
    {
        $this->controller()->prepare(326, $this->paidReply('28.80'));

        $this->assertSame(1, \OrderPayment::$saved);
        $this->assertSame(1, \OrderPayment::$savedUnderLock);
        $this->assertSame(0, \Db::$heldLocks, 'lock released');
    }

    public function testDirectResponseBooksThePaymentWhileHoldingTheOrderLock(): void
    {
        $this->assertTrue($this->controller()->recordDirect(326, self::KEY, 28.80, 'applepay'));

        $this->assertSame(1, \OrderPayment::$savedUnderLock);
        $this->assertSame(0, \Db::$heldLocks, 'lock released');
    }

    public function testNothingIsBookedWhileAnotherRequestHoldsTheOrder(): void
    {
        \Db::$namedLocksFree = false;

        $this->assertFalse($this->controller()->recordReply(326, $this->paidReply('28.80')));
        $this->assertFalse($this->controller()->recordDirect(326, self::KEY, 28.80, 'ideal'));
        $this->controller()->prepare(326, $this->paidReply('28.80'));

        $this->assertSame(0, \OrderPayment::$saved);
    }

    public function testTransactionKeyIsBookedOnceByReturnAndDirectResponse(): void
    {
        $controller = $this->controller();

        $this->assertTrue($controller->recordReply(326, $this->paidReply('28.80')));
        $this->assertFalse($controller->recordDirect(326, self::KEY, 28.80, 'ideal'));
        $controller->prepare(326, $this->paidReply('28.80'));

        $this->assertSame(1, \OrderPayment::$saved);
        $this->assertCount(1, $this->paymentsWithKey());
    }

    public function testPushFirstThenReturn(): void
    {
        // The push marked the order paid: PrestaShop booked the open amount without a key.
        \OrderPayment::$byReference = [$this->payment('', 28.80)];
        $this->controller()->assignKey(new \Order(326), $this->paidReply('28.80'), false);

        // The customer return of the same payment arrives next.
        $this->assertFalse($this->controller()->recordReply(326, $this->paidReply('28.80')));

        $this->assertSame(0, \OrderPayment::$saved, 'the return books no second payment');
        $this->assertCount(1, \OrderPayment::$byReference);
        $this->assertCount(1, $this->paymentsWithKey());
    }

    public function testReturnFirstThenPush(): void
    {
        // The return booked the payment and marked the order paid.
        $this->assertTrue($this->controller()->recordReply(326, $this->paidReply('28.80')));
        // A payment without a key of the same amount (e.g. booked by PrestaShop).
        \OrderPayment::$byReference[] = $this->payment('', 28.80);

        $this->controller()->assignKey(new \Order(326), $this->paidReply('28.80'), false);

        $this->assertCount(1, $this->paymentsWithKey(), 'the key stays on one payment');
    }

    public function testPushGivesTheKeyToOnePaymentOnly(): void
    {
        $first = $this->payment('', 28.80);
        $second = $this->payment('', 28.80);
        \OrderPayment::$byReference = [$first, $second];

        $this->controller()->assignKey(new \Order(326), $this->paidReply('28.80'), false);

        $this->assertSame(self::KEY, $first->transaction_id);
        $this->assertSame('', $second->transaction_id);
    }

    public function testPushWithPaymentFeeSetsTheOpenPayment(): void
    {
        $open = $this->payment('', 31.30);
        \OrderPayment::$byReference = [$open];

        $this->controller()->assignKey(new \Order(326), $this->paidReply('28.80'), true);

        $this->assertSame(self::KEY, $open->transaction_id);
        $this->assertSame('28.80', (string) $open->amount);
    }

    public function testPushWithPaymentFeeLeavesTheOpenPaymentWhenTheKeyIsBooked(): void
    {
        $booked = $this->payment(self::KEY, 28.80);
        $open = $this->payment('', 31.30);
        \OrderPayment::$byReference = [$booked, $open];

        $this->controller()->assignKey(new \Order(326), $this->paidReply('28.80'), true);

        $this->assertSame('', $open->transaction_id);
        $this->assertSame(31.30, $open->amount);
    }

    /**
     * @return \OrderPayment[]
     */
    private function paymentsWithKey(): array
    {
        return array_values(array_filter(\OrderPayment::$byReference, function ($payment) {
            return (string) $payment->transaction_id === self::KEY;
        }));
    }

    private function payment(string $transactionId, float $amount): \OrderPayment
    {
        $payment = new \OrderPayment();
        $payment->transaction_id = $transactionId;
        $payment->amount = $amount;
        $payment->payment_method = 'ideal';

        return $payment;
    }

    private function paidReply(string $amount): object
    {
        return new class(self::KEY, $amount) {
            public $transactions;
            public $amount;
            public $payment_method = 'ideal';

            public function __construct(string $transactions, string $amount)
            {
                $this->transactions = $transactions;
                $this->amount = $amount;
            }

            public function isPaid(): bool
            {
                return true;
            }
        };
    }

    private function controller(): object
    {
        return new class extends \BuckarooCommonController {
            public function recordReply(int $orderId, $response): bool
            {
                return $this->recordPushPayment($orderId, $response);
            }

            public function recordDirect(int $orderId, string $key, float $amount, string $method): bool
            {
                return $this->recordDirectPayment($orderId, $key, $amount, $method);
            }

            public function prepare(int $orderId, $response): void
            {
                $this->prepareOrderPaymentsBeforePaidStatus($orderId, $response);
            }

            public function assignKey(\Order $order, $response, bool $hasPaymentFee): void
            {
                $this->assignTransactionKeyToPayments($order, $response, $hasPaymentFee);
            }
        };
    }
}
