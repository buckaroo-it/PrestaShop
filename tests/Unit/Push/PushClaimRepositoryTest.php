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

use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use PHPUnit\Framework\TestCase;

/**
 * Behaves like MySQL for the claim table: INSERT IGNORE skips a row whose unique
 * key exists, Affected_Rows() reports what the last statement changed. Each row
 * has an age in seconds and a completed flag.
 */
final class ClaimTableDb extends \Db
{
    /** @var array<string, array{age:int, completed:bool, owner:string}> */
    public $rows = [];

    /** @var bool */
    public $tableExists = true;

    /** @var bool */
    public $failCreate = false;

    /** @var string[] */
    public $statements = [];

    /** @var int */
    private $affected = 0;

    private const WHERE = "WHERE `transaction_key` = '([^']*)' AND `status_code` = (\\d+) AND `push_type` = '([^']*)'";

    private const OWNER = " AND `owner` = '([0-9a-f]{32})'";

    public function execute($sql)
    {
        $this->statements[] = $sql;
        $this->affected = 0;

        if (stripos($sql, 'CREATE TABLE IF NOT EXISTS') === 0) {
            if ($this->failCreate) {
                return false;
            }
            $this->tableExists = true;

            return true;
        }
        if (!$this->tableExists) {
            return false;
        }
        if (preg_match("/^INSERT IGNORE INTO `ps_bk_push_claim` .* VALUES \\('([^']*)', (\\d+), '([^']*)', '([0-9a-f]{32})'\\)$/s", $sql, $m)) {
            $key = $m[1] . '|' . $m[2] . '|' . $m[3];
            if (!isset($this->rows[$key])) {
                $this->rows[$key] = ['age' => 0, 'completed' => false, 'owner' => $m[4]];
                $this->affected = 1;
            }

            return true;
        }
        if (preg_match("/^UPDATE `ps_bk_push_claim` SET `created_at` = CURRENT_TIMESTAMP, `owner` = '([0-9a-f]{32})' " . self::WHERE
            . ' AND `completed_at` IS NULL AND `created_at` < DATE_SUB\(CURRENT_TIMESTAMP, INTERVAL (\d+) SECOND\)$/s', $sql, $m)) {
            $key = $m[2] . '|' . $m[3] . '|' . $m[4];
            if (isset($this->rows[$key]) && !$this->rows[$key]['completed'] && $this->rows[$key]['age'] > (int) $m[5]) {
                $this->rows[$key]['age'] = 0;
                $this->rows[$key]['owner'] = $m[1];
                $this->affected = 1;
            }

            return true;
        }
        if (preg_match('/^UPDATE `ps_bk_push_claim` SET `completed_at` = CURRENT_TIMESTAMP ' . self::WHERE . self::OWNER . '$/s', $sql, $m)) {
            $key = $m[1] . '|' . $m[2] . '|' . $m[3];
            if (isset($this->rows[$key]) && $this->rows[$key]['owner'] === $m[4]) {
                $this->rows[$key]['completed'] = true;
                $this->affected = 1;
            }

            return true;
        }
        if (preg_match('/^DELETE FROM `ps_bk_push_claim` WHERE `completed_at` < DATE_SUB\(CURRENT_TIMESTAMP, INTERVAL (\d+) DAY\) LIMIT (\d+)$/', $sql, $m)) {
            foreach ($this->rows as $key => $row) {
                if ($row['completed'] && $row['age'] > (int) $m[1] * 86400) {
                    unset($this->rows[$key]);
                }
            }

            return true;
        }
        if (preg_match('/^DELETE FROM `ps_bk_push_claim` ' . self::WHERE . self::OWNER . '$/s', $sql, $m)) {
            $key = $m[1] . '|' . $m[2] . '|' . $m[3];
            if (isset($this->rows[$key]) && $this->rows[$key]['owner'] === $m[4]) {
                unset($this->rows[$key]);
                $this->affected = 1;
            }

            return true;
        }

        return false;
    }

    public function getValue($sql, $useCache = true)
    {
        $this->statements[] = $sql;
        if (!preg_match('/^SELECT `completed_at` IS NOT NULL FROM `ps_bk_push_claim` ' . self::WHERE . '$/s', $sql, $m)) {
            return false;
        }
        $key = $m[1] . '|' . $m[2] . '|' . $m[3];

        return isset($this->rows[$key]) ? ($this->rows[$key]['completed'] ? '1' : '0') : false;
    }

    public function Affected_Rows()
    {
        return $this->affected;
    }

    public function age(string $key, int $seconds): void
    {
        $this->rows[$key]['age'] = $seconds;
    }
}

final class PushClaimRepositoryTest extends TestCase
{
    private const TRANSACTION = 'D3A2C1B0E9F8D3A2C1B0E9F8D3A2C1B0';

    private const ROW = self::TRANSACTION . '|190|payment';

    public function testFirstRequestClaimsThePush(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());

        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testPushBeingProcessedIsInProgress(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $this->assertSame(PushClaimRepository::IN_PROGRESS, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testCompletedPushIsProcessed(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);
        $claims->complete(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $this->assertSame(PushClaimRepository::PROCESSED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testClaimOfARequestThatDiedIsTakenOverAfterTheTimeout(): void
    {
        $db = new ClaimTableDb();
        $claims = new PushClaimRepository($db);
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $db->age(self::ROW, PushClaimRepository::STALE_AFTER_SECONDS - 1);
        $this->assertSame(PushClaimRepository::IN_PROGRESS, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));

        $db->age(self::ROW, PushClaimRepository::STALE_AFTER_SECONDS + 1);
        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
        $this->assertSame(PushClaimRepository::IN_PROGRESS, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testCompletedPushIsNeverTakenOver(): void
    {
        $db = new ClaimTableDb();
        $claims = new PushClaimRepository($db);
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);
        $claims->complete(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);
        $db->age(self::ROW, 86400);

        $this->assertSame(PushClaimRepository::PROCESSED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testRequestThatLostItsClaimLeavesTheNewOwnersClaimAlone(): void
    {
        $db = new ClaimTableDb();
        $slow = new PushClaimRepository($db);
        $retry = new PushClaimRepository($db);
        $slow->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND);
        $db->age(self::TRANSACTION . '|190|refund', PushClaimRepository::STALE_AFTER_SECONDS + 1);
        $this->assertSame(PushClaimRepository::CLAIMED, $retry->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND));

        $slow->release(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND);
        $slow->complete(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND);

        $third = new PushClaimRepository($db);
        $this->assertSame(PushClaimRepository::IN_PROGRESS, $third->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND));

        $retry->complete(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND);
        $this->assertSame(PushClaimRepository::PROCESSED, $third->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND));
    }

    public function testClaimNotTakenByThisRequestIsNotReleased(): void
    {
        $db = new ClaimTableDb();
        (new PushClaimRepository($db))->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        (new PushClaimRepository($db))->release(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $this->assertArrayHasKey(self::ROW, $db->rows);
    }

    public function testOtherStatusOrTypeIsAnotherClaim(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());

        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 490, PushClaimRepository::TYPE_PAYMENT));
        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_REFUND));
    }

    public function testReleasedClaimCanBeTakenAgain(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);
        $claims->release(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testOnlyBuckarooTransactionKeysAreClaimable(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());

        $this->assertTrue($claims->isClaimable(self::TRANSACTION, PushClaimRepository::TYPE_PAYMENT));
        $this->assertFalse($claims->isClaimable('', PushClaimRepository::TYPE_PAYMENT));
        $this->assertFalse($claims->isClaimable(str_repeat('A', 101), PushClaimRepository::TYPE_PAYMENT));
        $this->assertFalse($claims->isClaimable("ABC' OR '1", PushClaimRepository::TYPE_PAYMENT));
        $this->assertFalse($claims->isClaimable(self::TRANSACTION, 'other'));
    }

    public function testUnclaimableKeyIsRejectedWithoutQuery(): void
    {
        $db = new ClaimTableDb();

        try {
            (new PushClaimRepository($db))->claim('', 190, PushClaimRepository::TYPE_PAYMENT);
            $this->fail('An unclaimable key must be rejected');
        } catch (\InvalidArgumentException $e) {
        }

        $this->assertSame([], $db->statements);
    }

    public function testClaimThatCannotBeStoredThrows(): void
    {
        $db = new ClaimTableDb();
        $db->tableExists = false;
        $db->failCreate = true;

        $this->expectException(\RuntimeException::class);
        (new PushClaimRepository($db))->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);
    }

    public function testMissingTableIsCreatedOnFirstClaim(): void
    {
        $db = new ClaimTableDb();
        $db->tableExists = false;
        $claims = new PushClaimRepository($db);

        $this->assertSame(PushClaimRepository::CLAIMED, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
        $this->assertSame(PushClaimRepository::IN_PROGRESS, $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT));
    }

    public function testCompletingAClaimPrunesOldCompletedClaims(): void
    {
        $db = new ClaimTableDb();
        $claims = new PushClaimRepository($db);
        $claims->claim(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $claims->complete(self::TRANSACTION, 190, PushClaimRepository::TYPE_PAYMENT);

        $this->assertSame(
            'DELETE FROM `ps_bk_push_claim` WHERE `completed_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL '
            . PushClaimRepository::KEEP_COMPLETED_DAYS . ' DAY) LIMIT 100',
            end($db->statements)
        );
        $this->assertGreaterThanOrEqual(30, PushClaimRepository::KEEP_COMPLETED_DAYS);
    }

    public function testTableHasAUniqueKeyOnTheClaimColumns(): void
    {
        $sql = PushClaimRepository::createTableSql();

        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `ps_bk_push_claim`', $sql);
        $this->assertMatchesRegularExpression('/UNIQUE KEY `?\w+`? \(`transaction_key`, `status_code`, `push_type`\)/', $sql);
        $this->assertStringContainsString('`completed_at`', $sql);
        $this->assertStringContainsString('KEY `push_claim_completed` (`completed_at`)', $sql);
    }
}
