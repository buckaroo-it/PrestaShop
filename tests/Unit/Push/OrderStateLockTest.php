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

use Buckaroo\PrestaShop\Src\Push\OrderStateLock;
use PHPUnit\Framework\TestCase;

/**
 * MySQL named locks: GET_LOCK returns 1 when this connection gets the lock, 0 when
 * another connection keeps it for the whole wait.
 */
final class NamedLockDb extends \Db
{
    /** @var array<string, true> held by another connection */
    public $heldElsewhere = [];

    /** @var array<string, true> */
    public $held = [];

    /** @var string[] */
    public $queries = [];

    public function getValue($sql, $useCache = true)
    {
        $this->queries[] = $sql;
        if (preg_match("/^SELECT GET_LOCK\\('([^']+)', (\\d+)\\)$/", $sql, $m)) {
            if (isset($this->heldElsewhere[$m[1]])) {
                return '0';
            }
            $this->held[$m[1]] = true;

            return '1';
        }
        if (preg_match("/^SELECT RELEASE_LOCK\\('([^']+)'\\)$/", $sql, $m)) {
            unset($this->held[$m[1]]);

            return '1';
        }

        return false;
    }
}

final class OrderStateLockTest extends TestCase
{
    public function testLockIsTakenAndReleased(): void
    {
        $db = new NamedLockDb();
        $lock = new OrderStateLock($db);

        $this->assertTrue($lock->acquire(326));
        $this->assertCount(1, $db->held);

        $lock->release(326);
        $this->assertSame([], $db->held);
    }

    public function testOrderLockedByAnotherRequestIsNotTaken(): void
    {
        $db = new NamedLockDb();
        $lock = new OrderStateLock($db);
        $lock->acquire(326);
        $db->heldElsewhere = $db->held;
        $db->held = [];

        $this->assertFalse($lock->acquire(326));
        $this->assertTrue($lock->acquire(327));
    }

    public function testLockWaitsForTheOtherRequest(): void
    {
        $db = new NamedLockDb();

        (new OrderStateLock($db))->acquire(326);

        $this->assertMatchesRegularExpression('/^SELECT GET_LOCK\(\'[A-Za-z0-9_]{1,64}\', ' . OrderStateLock::WAIT_SECONDS . '\)$/', $db->queries[0]);
    }

    public function testNoOrderNoLock(): void
    {
        $db = new NamedLockDb();

        $this->assertFalse((new OrderStateLock($db))->acquire(0));
        $this->assertSame([], $db->queries);
    }
}
