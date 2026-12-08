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
use PHPUnit\Framework\TestCase;

final class OrderStateTransitionTest extends TestCase
{
    private const AWAITING = 1;
    private const PAID = 2;
    private const SHIPPED = 4;
    private const CANCELLED = 6;
    private const REFUNDED = 7;
    private const ERROR = 8;
    private const BACKORDER_PAID = 9;
    private const BACKORDER_UNPAID = 12;

    private function transition(): OrderStateTransition
    {
        return new OrderStateTransition(
            [self::AWAITING, self::BACKORDER_UNPAID],
            [self::CANCELLED, self::ERROR],
            [self::PAID, self::BACKORDER_PAID]
        );
    }

    public function testPushMovesAnAwaitingOrderToAnyState(): void
    {
        $transition = $this->transition();

        $this->assertTrue($transition->allowsPaymentUpdate(self::AWAITING, self::PAID, true, OrderStateTransition::CHANNEL_PUSH));
        $this->assertTrue($transition->allowsPaymentUpdate(self::AWAITING, self::CANCELLED, false, OrderStateTransition::CHANNEL_PUSH));
        $this->assertTrue($transition->allowsPaymentUpdate(self::BACKORDER_UNPAID, self::BACKORDER_PAID, true, OrderStateTransition::CHANNEL_PUSH));
    }

    public function testPaidPushReopensACancelledOrderAsPaid(): void
    {
        $transition = $this->transition();

        $this->assertTrue($transition->allowsPaymentUpdate(self::CANCELLED, self::PAID, true, OrderStateTransition::CHANNEL_PUSH));
        $this->assertTrue($transition->allowsPaymentUpdate(self::ERROR, self::PAID, true, OrderStateTransition::CHANNEL_PUSH));
    }

    public function testCancelledOrderOnlyLeavesForPaidOnAPaidPush(): void
    {
        $transition = $this->transition();

        $this->assertFalse($transition->allowsPaymentUpdate(self::CANCELLED, self::AWAITING, false, OrderStateTransition::CHANNEL_PUSH));
        $this->assertFalse($transition->allowsPaymentUpdate(self::CANCELLED, self::ERROR, false, OrderStateTransition::CHANNEL_PUSH));
        $this->assertFalse($transition->allowsPaymentUpdate(self::CANCELLED, self::PAID, false, OrderStateTransition::CHANNEL_PUSH));
        $this->assertFalse($transition->allowsPaymentUpdate(self::CANCELLED, self::SHIPPED, true, OrderStateTransition::CHANNEL_PUSH));
    }

    public function testReturnMarksAnAwaitingOrderPaidOrFailed(): void
    {
        $transition = $this->transition();

        $this->assertTrue($transition->allowsPaymentUpdate(self::AWAITING, self::PAID, true, OrderStateTransition::CHANNEL_RETURN));
        $this->assertTrue($transition->allowsPaymentUpdate(self::AWAITING, self::CANCELLED, false, OrderStateTransition::CHANNEL_RETURN));
        $this->assertFalse($transition->allowsPaymentUpdate(self::AWAITING, self::PAID, false, OrderStateTransition::CHANNEL_RETURN));
        $this->assertFalse($transition->allowsPaymentUpdate(self::AWAITING, self::CANCELLED, true, OrderStateTransition::CHANNEL_RETURN));
        $this->assertFalse($transition->allowsPaymentUpdate(self::AWAITING, self::BACKORDER_UNPAID, false, OrderStateTransition::CHANNEL_RETURN));
    }

    public function testReturnNeverLeavesACancelledOrder(): void
    {
        $transition = $this->transition();

        $this->assertFalse($transition->allowsPaymentUpdate(self::CANCELLED, self::PAID, true, OrderStateTransition::CHANNEL_RETURN));
        $this->assertFalse($transition->allowsPaymentUpdate(self::ERROR, self::PAID, true, OrderStateTransition::CHANNEL_RETURN));
    }

    public function testPaymentRepliesNeverLeavePaidOrRefundedOrders(): void
    {
        $transition = $this->transition();

        foreach ([self::PAID, self::REFUNDED, self::SHIPPED] as $current) {
            $this->assertFalse($transition->allowsPaymentUpdate($current, self::CANCELLED, false, OrderStateTransition::CHANNEL_PUSH));
            $this->assertFalse($transition->allowsPaymentUpdate($current, self::BACKORDER_PAID, true, OrderStateTransition::CHANNEL_PUSH));
        }
    }

    public function testSameStateIsNoTransition(): void
    {
        $this->assertFalse($this->transition()->allowsPaymentUpdate(self::AWAITING, self::AWAITING, false, OrderStateTransition::CHANNEL_PUSH));
    }

    public function testUnknownChannelChangesNothing(): void
    {
        $this->assertFalse($this->transition()->allowsPaymentUpdate(self::AWAITING, self::PAID, true, 'browser'));
    }

    public function testRefundOnlyChangesAnOrderThatWasPaid(): void
    {
        $transition = $this->transition();

        $this->assertTrue($transition->allowsRefundUpdate(self::PAID));
        $this->assertTrue($transition->allowsRefundUpdate(self::SHIPPED));
        $this->assertTrue($transition->allowsRefundUpdate(self::REFUNDED));
        $this->assertFalse($transition->allowsRefundUpdate(self::CANCELLED));
        $this->assertFalse($transition->allowsRefundUpdate(self::ERROR));
        $this->assertFalse($transition->allowsRefundUpdate(self::AWAITING));
        $this->assertFalse($transition->allowsRefundUpdate(self::BACKORDER_UNPAID));
        $this->assertFalse($transition->allowsRefundUpdate(0));
    }

    public function testUnsetStatesNeverMatch(): void
    {
        $transition = new OrderStateTransition([0, self::AWAITING], [false, self::CANCELLED], ['', self::PAID]);

        $this->assertFalse($transition->allowsPaymentUpdate(0, self::PAID, true, OrderStateTransition::CHANNEL_PUSH));
        $this->assertFalse($transition->allowsRefundUpdate(0));
    }

    public function testStatesComeFromTheShopConfiguration(): void
    {
        \Configuration::$values = [
            'BUCKAROO_ORDER_STATE_DEFAULT' => '1',
            'PS_OS_OUTOFSTOCK_UNPAID' => '12',
            'BUCKAROO_ORDER_STATE_FAILED' => '6',
            'PS_OS_ERROR' => '8',
            'PS_OS_CANCELED' => '16',
            'BUCKAROO_ORDER_STATE_SUCCESS' => '2',
            'PS_OS_PAYMENT' => '2',
            'PS_OS_OUTOFSTOCK_PAID' => '9',
        ];

        try {
            $transition = OrderStateTransition::fromConfiguration();

            $this->assertTrue($transition->allowsPaymentUpdate(12, 9, true, OrderStateTransition::CHANNEL_PUSH));
            $this->assertTrue($transition->allowsPaymentUpdate(6, 2, true, OrderStateTransition::CHANNEL_PUSH));
            $this->assertFalse($transition->allowsPaymentUpdate(6, 2, true, OrderStateTransition::CHANNEL_RETURN));
            $this->assertFalse($transition->allowsRefundUpdate(8));
            $this->assertFalse($transition->allowsRefundUpdate(16));
            $this->assertTrue($transition->allowsPaymentUpdate(16, 2, true, OrderStateTransition::CHANNEL_PUSH));
            $this->assertFalse($transition->allowsPaymentUpdate(16, 1, false, OrderStateTransition::CHANNEL_PUSH));
        } finally {
            \Configuration::$values = [];
        }
    }
}
