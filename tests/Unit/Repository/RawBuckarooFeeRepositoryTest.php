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

namespace Buckaroo\PrestaShop\Tests\Unit\Repository;

use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use PHPUnit\Framework\TestCase;

final class RawBuckarooFeeRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        \Db::reset();
    }

    public function testFeesOfAnOrderAreListedNewestFirst(): void
    {
        $fees = new RawBuckarooFeeRepository();
        $fees->insertFee('ORDERONE', 55, 326, 2.07, 2.50, 'EUR');
        $fees->insertFee('ORDERTWO', 56, 327, 0.83, 1.00, 'EUR');
        $fees->insertFee('ORDERONE', 55, 326, 0, 0, 'EUR');

        $this->assertSame([0.0, 2.50], array_map(function ($row) {
            return (float) $row['buckaroo_fee_tax_incl'];
        }, $fees->getFeesByOrderId(326)));
        $this->assertSame([], $fees->getFeesByOrderId(328));
    }

    public function testTheFeeOfAnOrderIsTheNewestPaymentFee(): void
    {
        $fees = new RawBuckarooFeeRepository();
        $fees->insertFee('ORDERONE', 55, 326, 0, 0, 'EUR');
        $fees->insertFee('ORDERONE', 55, 326, 2.07, 2.50, 'EUR');
        $fees->insertFee('ORDERONE', 55, 326, 0.83, 1.00, 'EUR');
        $fees->insertFee('ORDERONE', 55, 326, 0, 0, 'EUR');

        $this->assertSame(1.00, (float) $fees->getFeeByOrderId(326)['buckaroo_fee_tax_incl']);
    }

    public function testAnOrderWithOnlyRequestsWithoutFeeHasNoFee(): void
    {
        $fees = new RawBuckarooFeeRepository();
        $fees->insertFee('ORDERONE', 55, 326, 0, 0, 'EUR');

        $this->assertFalse($fees->getFeeByOrderId(326));
        $this->assertFalse($fees->isFeeRefunded(326));
    }
}
