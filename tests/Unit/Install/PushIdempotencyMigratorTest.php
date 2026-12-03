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

namespace Buckaroo\PrestaShop\Tests\Unit\Install;

use Buckaroo\PrestaShop\Src\Install\PushIdempotencyMigrator;
use PHPUnit\Framework\TestCase;

final class SchemaRecordingDb extends \Db
{
    /** @var string[] */
    public $statements = [];

    /** @var bool */
    public $refundTableExists = true;

    /** @var bool */
    public $uniqueKeyExists = false;

    /** @var bool */
    public $oldIndexExists = true;

    /** @var string|null statement fragment that fails */
    public $failOn;

    public function execute($sql)
    {
        $this->statements[] = preg_replace('/\s+/', ' ', trim($sql));

        return $this->failOn === null || strpos($sql, $this->failOn) === false;
    }

    public function executeS($sql)
    {
        if (stripos($sql, 'SHOW TABLES') === 0) {
            return $this->refundTableExists ? [['table' => 'ps_bk_refund_request']] : [];
        }
        if (strpos($sql, "'refund_key_unique'") !== false) {
            return $this->uniqueKeyExists ? [['Key_name' => 'refund_key_unique']] : [];
        }
        if (strpos($sql, "'key_index'") !== false) {
            return $this->oldIndexExists ? [['Key_name' => 'key_index']] : [];
        }

        return [];
    }
}

/**
 * The upgrade adds the push claim table, and makes the refund key unique only
 * after merging existing duplicate refund records.
 */
final class PushIdempotencyMigratorTest extends TestCase
{
    private function indexOf(SchemaRecordingDb $db, string $fragment): int
    {
        foreach ($db->statements as $i => $sql) {
            if (strpos($sql, $fragment) !== false) {
                return $i;
            }
        }

        $this->fail('No statement contains ' . $fragment);
    }

    public function testDuplicatesAreMergedBeforeTheUniqueKeyIsAdded(): void
    {
        $db = new SchemaRecordingDb();

        $this->assertTrue((new PushIdempotencyMigrator($db))->migrate());

        $claimTable = $this->indexOf($db, 'CREATE TABLE IF NOT EXISTS `ps_bk_push_claim`');
        $nullable = $this->indexOf($db, 'MODIFY `refund_key` VARCHAR(255) NULL');
        $emptyKeys = $this->indexOf($db, "SET `refund_key` = NULL WHERE `refund_key` = ''");
        $merge = $this->indexOf($db, 'UPDATE `ps_bk_refund_request` keep');
        $delete = $this->indexOf($db, 'DELETE extra FROM `ps_bk_refund_request` extra');
        $dropOld = $this->indexOf($db, 'DROP INDEX `key_index`');
        $unique = $this->indexOf($db, 'ADD UNIQUE KEY `refund_key_unique` (`refund_key`(191))');

        $this->assertLessThan($nullable, $claimTable);
        $this->assertLessThan($emptyKeys, $nullable);
        $this->assertLessThan($merge, $emptyKeys);
        $this->assertLessThan($delete, $merge);
        $this->assertLessThan($unique, $delete);
        $this->assertLessThan($unique, $dropOld);
    }

    public function testDeleteKeepsTheFirstRecordOfEachRefund(): void
    {
        $db = new SchemaRecordingDb();

        (new PushIdempotencyMigrator($db))->migrate();

        $delete = $db->statements[$this->indexOf($db, 'DELETE extra')];
        $this->assertStringContainsString('MIN(`id`) AS keep_id', $delete);
        $this->assertStringContainsString('extra.`id` > dup.keep_id', $delete);
        $this->assertStringContainsString('HAVING COUNT(*) > 1', $delete);
    }

    public function testMergeKeepsSuccessPushDataAndRequestBody(): void
    {
        $db = new SchemaRecordingDb();

        (new PushIdempotencyMigrator($db))->migrate();

        $merge = $db->statements[$this->indexOf($db, 'UPDATE `ps_bk_refund_request` keep')];
        // A refund one of the duplicates recorded as successful stays successful.
        $this->assertStringContainsString("MAX(`status` = 'success') AS any_success", $merge);
        $this->assertStringContainsString("keep.`status` = IF(dup.any_success = 1, 'success', latest.`status`)", $merge);
        // The push data and the request body survive, whichever row held them.
        $this->assertStringContainsString('keep.`data` = COALESCE(pushed.`data`, latest.`data`)', $merge);
        $this->assertStringContainsString('keep.`payload` = COALESCE(body.`payload`, keep.`payload`)', $merge);
    }

    public function testSecondRunChangesNothing(): void
    {
        $db = new SchemaRecordingDb();
        $db->uniqueKeyExists = true;

        $this->assertTrue((new PushIdempotencyMigrator($db))->migrate());

        $this->assertCount(1, $db->statements);
        $this->assertStringContainsString('ps_bk_push_claim', $db->statements[0]);
    }

    public function testMissingRefundTableOnlyCreatesTheClaimTable(): void
    {
        $db = new SchemaRecordingDb();
        $db->refundTableExists = false;

        $this->assertTrue((new PushIdempotencyMigrator($db))->migrate());
        $this->assertCount(1, $db->statements);
    }

    public function testOldIndexIsOnlyDroppedWhenPresent(): void
    {
        $db = new SchemaRecordingDb();
        $db->oldIndexExists = false;

        $this->assertTrue((new PushIdempotencyMigrator($db))->migrate());

        foreach ($db->statements as $sql) {
            $this->assertStringNotContainsString('DROP INDEX', $sql);
        }
    }

    public function testFailedStepStopsAndReportsFailure(): void
    {
        $db = new SchemaRecordingDb();
        $db->failOn = 'DELETE extra';

        $this->assertFalse((new PushIdempotencyMigrator($db))->migrate());

        foreach ($db->statements as $sql) {
            $this->assertStringNotContainsString('ADD UNIQUE KEY', $sql);
        }
    }
}
