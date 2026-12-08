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
use Buckaroo\PrestaShop\Src\Push\RefundPushFallback;
use PHPUnit\Framework\TestCase;

/**
 * Refund push handling when the refund service is not in the front container.
 */
final class RefundPushFallbackTest extends TestCase
{
    private const AWAITING = 1;
    private const PAID = 2;
    private const CANCELLED = 6;
    private const REFUNDED = 7;
    private const PARTIALLY_REFUNDED = 31;

    private function fallback(): RefundPushFallback
    {
        return new RefundPushFallback(
            new OrderStateTransition([self::AWAITING], [self::CANCELLED], [self::PAID]),
            self::REFUNDED,
            self::PARTIALLY_REFUNDED
        );
    }

    public function testSuccessfulFullRefundMarksThePaidOrderRefunded(): void
    {
        $plan = $this->fallback()->plan(true, 28.80, 28.80, self::PAID, true);

        $this->assertSame(self::REFUNDED, $plan['state']);
        $this->assertTrue($plan['book_payment']);
    }

    public function testSuccessfulPartialRefundMarksThePaidOrderPartiallyRefunded(): void
    {
        $plan = $this->fallback()->plan(true, 10.00, 28.80, self::PAID, false);

        $this->assertSame(self::PARTIALLY_REFUNDED, $plan['state']);
        $this->assertFalse($plan['book_payment']);
    }

    public function testFailedRefundChangesNothing(): void
    {
        $plan = $this->fallback()->plan(false, 28.80, 28.80, self::PAID, true);

        $this->assertSame(0, $plan['state']);
        $this->assertFalse($plan['book_payment']);
    }

    public function testRefundForACancelledOrderLeavesItsState(): void
    {
        $plan = $this->fallback()->plan(true, 28.80, 28.80, self::CANCELLED, true);

        $this->assertSame(0, $plan['state']);
        $this->assertTrue($plan['book_payment']);
    }

    public function testOrderInTheTargetStateIsLeftAlone(): void
    {
        $plan = $this->fallback()->plan(true, 28.80, 28.80, self::REFUNDED, false);

        $this->assertSame(0, $plan['state']);
    }

    public function testRefundWithoutAmountChangesNothing(): void
    {
        $plan = $this->fallback()->plan(true, 0.0, 28.80, self::PAID, true);

        $this->assertSame(0, $plan['state']);
        $this->assertFalse($plan['book_payment']);
    }

    public function testFullRefundWithoutRefundedStateUsesPartialState(): void
    {
        $fallback = new RefundPushFallback(
            new OrderStateTransition([self::AWAITING], [self::CANCELLED], [self::PAID]),
            0,
            self::PARTIALLY_REFUNDED
        );

        $this->assertSame(self::PARTIALLY_REFUNDED, $fallback->plan(true, 28.80, 28.80, self::PAID, false)['state']);
    }
}
