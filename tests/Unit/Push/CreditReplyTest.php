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

use Buckaroo\PrestaShop\Src\Push\CreditReply;
use PHPUnit\Framework\TestCase;

final class CreditReplyTest extends TestCase
{
    public function testRefundReplyIsACredit(): void
    {
        $this->assertTrue(CreditReply::matches('5340604668D74435AA344E1428ED1292', '28.80'));
        $this->assertTrue(CreditReply::matches('5340604668D74435AA344E1428ED1292', null));
    }

    public function testCreditAmountWithoutRelatedPaymentIsACredit(): void
    {
        $this->assertTrue(CreditReply::matches(null, '10.00'));
    }

    public function testPaymentReplyIsNoCredit(): void
    {
        $this->assertFalse(CreditReply::matches(null, null));
        $this->assertFalse(CreditReply::matches('', ''));
        $this->assertFalse(CreditReply::matches('  ', '0'));
        $this->assertFalse(CreditReply::matches(false, '0.00'));
    }
}
