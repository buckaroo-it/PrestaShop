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

use Buckaroo\PrestaShop\Src\Push\PushStorageException;
use Buckaroo\PrestaShop\Src\Repository\RawRefundRequestRepository;
use PHPUnit\Framework\TestCase;

/**
 * Behaves like MySQL for the refund table: INSERT IGNORE skips a row whose
 * refund_key exists (NULL keys never collide).
 */
final class RefundTableDb extends \Db
{
    /** @var array<int, string> */
    public $statements = [];

    /** @var array<string, true> */
    public $keys = [];

    /** @var int */
    private $affected = 0;

    public function execute($sql)
    {
        $this->statements[] = $sql;
        $this->affected = 0;
        if (strpos($sql, 'UPDATE ') === 0) {
            return true;
        }
        if (!preg_match("/^INSERT IGNORE INTO `ps_bk_refund_request` .* VALUES \\((\\d+), [0-9.]+, '[^']*', (NULL|'([^']*)'),/s", $sql, $m)) {
            return false;
        }
        if ($m[2] !== 'NULL' && isset($this->keys[$m[3]])) {
            return true;
        }
        if ($m[2] !== 'NULL') {
            $this->keys[$m[3]] = true;
        }
        $this->affected = 1;

        return true;
    }

    public function Affected_Rows()
    {
        return $this->affected;
    }
}

final class RawRefundRequestRepositoryTest extends TestCase
{
    private function record(RawRefundRequestRepository $records, string $key): bool
    {
        return $records->insertIfNew(326, 28.8, 'success', $key, 'ORIGKEY', ['amountCredit' => 28.8], ['response' => []]);
    }

    public function testRefundIsRecordedOnce(): void
    {
        $records = new RawRefundRequestRepository(new RefundTableDb());

        $this->assertTrue($this->record($records, 'REFUNDTX'));
        $this->assertFalse($this->record($records, 'REFUNDTX'));
    }

    public function testRefundsWithoutKeyAreAllRecorded(): void
    {
        $db = new RefundTableDb();
        $records = new RawRefundRequestRepository($db);

        $this->assertTrue($this->record($records, ''));
        $this->assertTrue($this->record($records, ''));
        $this->assertStringContainsString("'success', NULL, 'ORIGKEY'", $db->statements[0]);
    }

    public function testRecordHoldsTheRequestAndResponseAsJson(): void
    {
        $db = new RefundTableDb();

        $this->record(new RawRefundRequestRepository($db), 'REFUNDTX');

        $this->assertStringContainsString('{\\"amountCredit\\":28.8}', $db->statements[0]);
        $this->assertStringContainsString('{\\"response\\":[]}', $db->statements[0]);
    }

    public function testRecordThePushCreatedGetsTheRequestBodyAndStatus(): void
    {
        $db = new RefundTableDb();

        (new RawRefundRequestRepository($db))->completeExisting('REFUNDTX', ['amountCredit' => 28.8], 'success');

        $sql = end($db->statements);
        $this->assertStringContainsString("WHERE `refund_key` = 'REFUNDTX'", $sql);
        // An empty payload gets the request body; a stored one stays.
        $this->assertStringContainsString("`payload` = CASE WHEN `payload` IN ('', '[]', '{}') THEN '{\\\"amountCredit\\\":28.8}' ELSE `payload` END", $sql);
        // A stored success is never downgraded.
        $this->assertStringContainsString("`status` = CASE WHEN `status` = 'success' THEN `status` ELSE 'success' END", $sql);
    }

    public function testFailedUpdateOfTheExistingRecordThrows(): void
    {
        $db = new class extends \Db {
            public function execute($sql)
            {
                return false;
            }
        };

        $this->expectException(PushStorageException::class);
        (new RawRefundRequestRepository($db))->completeExisting('REFUNDTX', ['amountCredit' => 28.8], 'success');
    }

    public function testFailedInsertThrows(): void
    {
        $db = new class extends \Db {
            public function execute($sql)
            {
                return false;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->record(new RawRefundRequestRepository($db), 'REFUNDTX');
    }
}
