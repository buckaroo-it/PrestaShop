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

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Src\Refund\RefundableOrder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RefundTestSupport.php';

final class RefundableOrderTest extends TestCase
{
    public function testAnOrderPlacedWithTheModuleIsRefundable(): void
    {
        self::assertTrue(RefundableOrder::isBuckarooOrder($this->order('buckaroo3', [])));
    }

    public function testAnOrderPlacedWithAnotherModuleIsNotRefundable(): void
    {
        self::assertFalse(RefundableOrder::isBuckarooOrder($this->order('ps_wirepayment', [])));
    }

    public function testAnOrderThatDidNotLoadIsNotRefundable(): void
    {
        $order = $this->order('buckaroo3', []);
        $order->id = 0;

        self::assertFalse(RefundableOrder::isBuckarooOrder($order));
    }

    public function testAMissingOrderIsNotRefundable(): void
    {
        self::assertFalse(RefundableOrder::isBuckarooOrder(null));
    }

    public function testOnlyPaymentsWithATransactionAndAPositiveAmountAreRefundable(): void
    {
        $paid = $this->payment('4F1B2C', 20.00);
        $giftcard = $this->payment('9A8B7C', 8.80);
        $manual = $this->payment('', 5.00);
        $refund = $this->payment('D3E4F5', -3.00);

        $payments = RefundableOrder::payments($this->order('buckaroo3', [$paid, $manual, $giftcard, $refund]));

        self::assertSame([$paid, $giftcard], $payments);
    }

    public function testAnOrderOfAnotherModuleHasNoRefundablePayments(): void
    {
        $order = $this->order('ps_wirepayment', [$this->payment('4F1B2C', 20.00)]);

        self::assertSame([], RefundableOrder::payments($order));
    }

    /**
     * @param \OrderPayment[] $payments
     */
    private function order(string $module, array $payments): \Order
    {
        $order = new class($payments) extends \Order {
            /** @var \OrderPayment[] */
            private $payments;

            public function __construct(array $payments)
            {
                parent::__construct(326);
                $this->payments = $payments;
            }

            public function getOrderPayments()
            {
                return $this->payments;
            }
        };
        $order->module = $module;

        return $order;
    }

    private function payment(string $transactionId, float $amount): \OrderPayment
    {
        $payment = new \OrderPayment();
        $payment->transaction_id = $transactionId;
        $payment->amount = $amount;

        return $payment;
    }
}
