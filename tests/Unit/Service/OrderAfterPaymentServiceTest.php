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

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Service;

use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use Buckaroo\PrestaShop\Src\Service\OrderAfterPaymentService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/OrderAfterPaymentServiceTestSupport.php';

/**
 * A paid reply for an order that exists already is checked on its own amount against the
 * order total (BTI-1718): a later reply with the order total marks the order paid.
 */
final class OrderAfterPaymentServiceTest extends TestCase
{
    private const CART = 55;
    private const ORDER = 326;

    /** @var RawPaymentAttemptRepository */
    private $attempts;

    protected function setUp(): void
    {
        \Db::reset();
        \Db::$namedLocksFree = true;
        \Order::$byReference = [];
        \Order::$idByCart = self::ORDER;
        $this->attempts = new RawPaymentAttemptRepository();
    }

    protected function tearDown(): void
    {
        \Order::$idByCart = 0;
        \Order::$byReference = [];
    }

    public function testAShortPaidReplyDoesNotMatchTheOrderThenTheOrderTotalDoes(): void
    {
        $attempt = $this->attemptOfTheOrder(true);

        $short = $this->service()->createOrder($attempt, 4.40, 'KEY1');
        $full = $this->service()->createOrder($attempt, 28.80, 'KEY1');

        self::assertSame(['id_order' => self::ORDER, 'created' => false, 'amount_matches' => false, 'duplicate' => false], $short);
        self::assertSame(['id_order' => self::ORDER, 'created' => false, 'amount_matches' => true, 'duplicate' => false], $full);
    }

    public function testTheStoredDifferenceNoLongerDecidesForALaterReply(): void
    {
        // The reply that created the order paid less; this one carries the order total.
        $result = $this->service()->createOrder($this->attemptOfTheOrder(true), 28.80, 'KEY1');

        self::assertTrue($result['amount_matches']);
    }

    public function testAnOrderWithAPaymentFeeMatchesItsTotalIncludingTheFee(): void
    {
        $order = $this->order(self::ORDER, 31.30);
        \Order::$byReference = [$order];
        $attempt = $this->attemptOfTheOrder(false);

        self::assertTrue($this->service()->createOrder($attempt, 31.30, 'KEY1')['amount_matches']);
        self::assertFalse($this->service()->createOrder($attempt, 28.80, 'KEY1')['amount_matches'], 'without the fee');
    }

    public function testACartSplitOverCarriersMatchesTheTotalOfItsOrders(): void
    {
        \Order::$byReference = [$this->order(self::ORDER, 28.80), $this->order(327, 11.20)];
        $attempt = $this->attemptOfTheOrder(false);

        self::assertTrue($this->service()->createOrder($attempt, 40.00, 'KEY1')['amount_matches']);
        self::assertFalse($this->service()->createOrder($attempt, 28.80, 'KEY1')['amount_matches'], 'one order of the cart only');
    }

    public function testACartSplitOverCarriersWithAFeeMatchesTheOrderThatCarriesTheFee(): void
    {
        // addFeeToOrderTotals() put the cart total 40.00 plus the 2.50 fee on the last order.
        \Order::$byReference = [$this->order(self::ORDER, 28.80), $this->order(327, 42.50)];
        $attempt = $this->attemptOfTheOrder(false);
        $service = $this->service([327 => 2.50]);

        self::assertTrue($service->createOrder($attempt, 42.50, 'KEY1')['amount_matches']);
        self::assertFalse($service->createOrder($attempt, 71.30, 'KEY1')['amount_matches'], 'the orders added up');
        self::assertFalse($service->createOrder($attempt, 40.00, 'KEY1')['amount_matches'], 'without the fee');
    }

    public function testASingleOrderWithAFeeRowMatchesItsTotal(): void
    {
        \Order::$byReference = [$this->order(self::ORDER, 31.30)];
        $service = $this->service([self::ORDER => 2.50]);

        self::assertTrue($service->createOrder($this->attemptOfTheOrder(false), 31.30, 'KEY1')['amount_matches']);
    }

    public function testOrdersOfAnotherCartWithTheSameReferenceAreNotCounted(): void
    {
        $other = $this->order(400, 11.20);
        $other->id_cart = 99;
        \Order::$byReference = [$this->order(self::ORDER, 28.80), $other];

        self::assertTrue($this->service()->createOrder($this->attemptOfTheOrder(false), 28.80, 'KEY1')['amount_matches']);
    }

    /**
     * @return array<string, mixed>
     */
    private function attemptOfTheOrder(bool $amountMismatch): array
    {
        $attempt = $this->attempts->start(self::CART, 1, 'ideal', 'iDEAL', 'EUR');
        self::assertNotNull($attempt);
        $this->attempts->markPaid((int) $attempt['id_bk_payment_attempt'], self::ORDER, 'KEY1', $amountMismatch);

        $current = $this->attempts->findById((int) $attempt['id_bk_payment_attempt']);
        self::assertNotNull($current);

        return $current;
    }

    private function order(int $id, float $totalPaid): \Order
    {
        $order = new \Order($id);
        $order->id_cart = self::CART;
        $order->total_paid = $totalPaid;

        return $order;
    }

    /**
     * @param array<int, float> $feeByOrder payment fee (incl. tax) stored per order id
     */
    private function service(array $feeByOrder = []): OrderAfterPaymentService
    {
        $fees = new class($feeByOrder) extends RawBuckarooFeeRepository {
            /** @var array<int, float> */
            private $feeByOrder;

            /**
             * @param array<int, float> $feeByOrder
             */
            public function __construct(array $feeByOrder)
            {
                $this->feeByOrder = $feeByOrder;
            }

            public function getFeeByOrderId($orderId)
            {
                $fee = $this->feeByOrder[(int) $orderId] ?? 0.0;

                return $fee > 0 ? ['buckaroo_fee_tax_incl' => $fee, 'buckaroo_fee_tax_excl' => $fee] : false;
            }
        };

        return new OrderAfterPaymentService(new \PaymentModule(), new \Context(), $this->attempts, $fees);
    }
}
