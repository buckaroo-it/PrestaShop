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

use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Push\PushStorageException;
use Buckaroo\PrestaShop\Src\Push\RetryablePushFailure;
use PHPUnit\Framework\TestCase;

/**
 * Which push failures Buckaroo should retry (503) and which are final (logged, 200).
 */
final class RetryablePushFailureTest extends TestCase
{
    public function testBusyOrUnstoredPushIsRetried(): void
    {
        $this->assertTrue(RetryablePushFailure::matches(new PushInProgressException('busy')));
        $this->assertTrue(RetryablePushFailure::matches(new PushStorageException('not stored')));
    }

    public function testDatabaseErrorIsRetried(): void
    {
        $this->assertTrue(RetryablePushFailure::matches(new \PDOException('gone away')));
    }

    public function testRetryableCauseInsideAWrapperIsRetried(): void
    {
        $wrapped = new \Exception('Cannot update order with refund', 0, new PushStorageException('not stored'));

        $this->assertTrue(RetryablePushFailure::matches($wrapped));
    }

    public function testInvalidPushIsFinal(): void
    {
        $this->assertFalse(RetryablePushFailure::matches(new \Exception('Invalid refund amount')));
        $this->assertFalse(RetryablePushFailure::matches(new \Exception('Cannot determine order')));
        $this->assertFalse(RetryablePushFailure::matches(new \TypeError('bad value')));
    }
}
