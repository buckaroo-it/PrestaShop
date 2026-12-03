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

namespace Buckaroo\PrestaShop\Src\Push;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * One-time processing of a Buckaroo reply (BTI-1720).
 *
 * The unique key on (transaction key, status code, type) makes the claim atomic:
 * of two requests carrying the same reply (a repeated push, or a push and the
 * customer return at the same time) only the first one gets it and changes the order.
 *
 * - complete() once the order is changed: later copies of the reply are PROCESSED.
 * - release() when the request fails before the change, so a retry can claim it.
 * - A claim neither completed nor released (the request died) is IN_PROGRESS until it is
 *   STALE_AFTER_SECONDS old; then the next copy of the reply takes it over.
 *
 * Each claim carries the owner token of the instance that took it; complete() and
 * release() only change a claim this instance still owns, so a slow request whose claim
 * was taken over never completes or deletes the new owner's claim. Use one instance
 * for the claim, complete and release of a reply.
 */
final class PushClaimRepository
{
    public const TABLE = 'bk_push_claim';

    public const TYPE_PAYMENT = 'payment';
    public const TYPE_PARTIAL_PAYMENT = 'partialpayment';
    public const TYPE_REFUND = 'refund';
    public const TYPE_RESERVATION = 'reservation';
    public const TYPE_REFUND_PAYMENT = 'refundpayment';

    /** This request holds the claim and processes the reply. */
    public const CLAIMED = 'claimed';

    /** An earlier request processed the reply. */
    public const PROCESSED = 'processed';

    /** Another request is processing the reply; ask Buckaroo to send it again later. */
    public const IN_PROGRESS = 'in_progress';

    public const STALE_AFTER_SECONDS = 600;

    /** Completed claims are kept well past Buckaroo's push retries, then pruned. */
    public const KEEP_COMPLETED_DAYS = 30;

    private const PRUNE_BATCH = 100;

    private const TYPES = [
        self::TYPE_PAYMENT,
        self::TYPE_PARTIAL_PAYMENT,
        self::TYPE_REFUND,
        self::TYPE_RESERVATION,
        self::TYPE_REFUND_PAYMENT,
    ];

    /** Buckaroo transaction keys are 32 hex characters; anything else cannot be claimed. */
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

    /** @var \Db|null */
    private $db;

    /** @var array<string, string> owner token per claim this instance holds */
    private $owned = [];

    public function __construct(?\Db $db = null)
    {
        $this->db = $db;
    }

    public static function createTableSql(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
				`id`               INT(11) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				`transaction_key`  VARCHAR(100) NOT NULL,
				`status_code`      INT(11) NOT NULL,
				`push_type`        VARCHAR(32) NOT NULL,
				`created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
				`completed_at`     DATETIME NULL DEFAULT NULL,
				`owner`            CHAR(32) NOT NULL DEFAULT \'\',
				UNIQUE KEY `push_claim_unique` (`transaction_key`, `status_code`, `push_type`),
				KEY `push_claim_completed` (`completed_at`)
			) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = ' . _MYSQL_ENGINE_;
    }

    /**
     * Replies without a transaction key (a data request reply) cannot be claimed.
     */
    public function isClaimable(string $transactionKey, string $type): bool
    {
        return preg_match(self::KEY_PATTERN, $transactionKey) === 1 && in_array($type, self::TYPES, true);
    }

    /**
     * @return string self::CLAIMED, self::PROCESSED or self::IN_PROGRESS
     *
     * @throws \InvalidArgumentException for a reply that cannot be claimed (see isClaimable())
     * @throws PushStorageException when the claim cannot be stored, so the request fails and Buckaroo retries
     */
    public function claim(string $transactionKey, int $statusCode, string $type): string
    {
        $this->assertClaimable($transactionKey, $type);
        $db = $this->db();
        $owner = bin2hex(random_bytes(16));

        $insert = 'INSERT IGNORE INTO `' . _DB_PREFIX_ . self::TABLE . '` (`transaction_key`, `status_code`, `push_type`, `owner`)'
            . " VALUES ('" . pSQL($transactionKey) . "', " . (int) $statusCode . ", '" . pSQL($type) . "', '" . $owner . "')";

        $executed = $db->execute($insert);
        if (!$executed) {
            // Shops that skipped the upgrade have no claim table yet.
            $executed = $db->execute(self::createTableSql()) && $db->execute($insert);
        }
        if (!$executed) {
            throw new PushStorageException('Buckaroo push claim could not be stored');
        }
        $claimKey = $this->claimKey($transactionKey, $statusCode, $type);
        if ($this->changedOneRow($db)) {
            $this->owned[$claimKey] = $owner;

            return self::CLAIMED;
        }

        $where = $this->where($transactionKey, $statusCode, $type);

        if ($this->takeOverStaleClaim($db, $where, $owner)) {
            $this->owned[$claimKey] = $owner;

            return self::CLAIMED;
        }

        $completed = $db->getValue('SELECT `completed_at` IS NOT NULL FROM `' . _DB_PREFIX_ . self::TABLE . '` ' . $where, false);

        return (string) $completed === '1' ? self::PROCESSED : self::IN_PROGRESS;
    }

    public function complete(string $transactionKey, int $statusCode, string $type): void
    {
        $owner = $this->ownerOf($transactionKey, $statusCode, $type);
        if ($owner === null) {
            return;
        }

        $db = $this->db();
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '` SET `completed_at` = CURRENT_TIMESTAMP '
            . $this->where($transactionKey, $statusCode, $type) . " AND `owner` = '" . $owner . "'"
        );
        unset($this->owned[$this->claimKey($transactionKey, $statusCode, $type)]);

        // Keep the table small: a few old completed claims go with each completed one.
        $db->execute(
            'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `completed_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL '
            . (int) self::KEEP_COMPLETED_DAYS . ' DAY) LIMIT ' . (int) self::PRUNE_BATCH
        );
    }

    public function release(string $transactionKey, int $statusCode, string $type): void
    {
        $owner = $this->ownerOf($transactionKey, $statusCode, $type);
        if ($owner === null) {
            return;
        }

        $this->db()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` ' . $this->where($transactionKey, $statusCode, $type)
            . " AND `owner` = '" . $owner . "'"
        );
        unset($this->owned[$this->claimKey($transactionKey, $statusCode, $type)]);
    }

    /**
     * The owner token of a claim this instance took, or null.
     */
    private function ownerOf(string $transactionKey, int $statusCode, string $type): ?string
    {
        if (!$this->isClaimable($transactionKey, $type)) {
            return null;
        }

        return $this->owned[$this->claimKey($transactionKey, $statusCode, $type)] ?? null;
    }

    private function claimKey(string $transactionKey, int $statusCode, string $type): string
    {
        return $transactionKey . '|' . $statusCode . '|' . $type;
    }

    private function assertClaimable(string $transactionKey, string $type): void
    {
        if (!$this->isClaimable($transactionKey, $type)) {
            throw new \InvalidArgumentException('Reply cannot be claimed');
        }
    }

    private function where(string $transactionKey, int $statusCode, string $type): string
    {
        return "WHERE `transaction_key` = '" . pSQL($transactionKey) . "'"
            . ' AND `status_code` = ' . (int) $statusCode
            . " AND `push_type` = '" . pSQL($type) . "'";
    }

    /**
     * Take over the claim of a request that died before completing or releasing it.
     */
    private function takeOverStaleClaim(\Db $db, string $where, string $owner): bool
    {
        $executed = $db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . "` SET `created_at` = CURRENT_TIMESTAMP, `owner` = '" . $owner . "' " . $where
            . ' AND `completed_at` IS NULL AND `created_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL '
            . (int) self::STALE_AFTER_SECONDS . ' SECOND)'
        );

        return $executed && (int) $db->Affected_Rows() === 1;
    }

    private function changedOneRow(\Db $db): bool
    {
        return (int) $db->Affected_Rows() === 1;
    }

    private function db(): \Db
    {
        return $this->db ?? \Db::getInstance();
    }
}
