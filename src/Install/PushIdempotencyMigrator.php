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

namespace Buckaroo\PrestaShop\Src\Install;

use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Schema for processing each Buckaroo push once (BTI-1720).
 *
 * Creates the push claim table and makes bk_refund_request.refund_key unique.
 * Existing duplicate refund records (the same refund stored by its direct
 * response and by its push) are merged first into the first record, with the
 * rules the handlers follow now: successful when any duplicate was, the push data
 * when a push recorded it (else the latest data), and the request body when one
 * was stored. Empty keys of rejected requests become NULL, which the unique key
 * allows more than once. Safe to run again.
 */
class PushIdempotencyMigrator
{
    private const REFUND_TABLE = 'bk_refund_request';
    private const UNIQUE_KEY = 'refund_key_unique';
    private const OLD_INDEX = 'key_index';

    /** @var \Db|null */
    private $db;

    public function __construct(?\Db $db = null)
    {
        $this->db = $db;
    }

    public function migrate(): bool
    {
        $db = $this->db ?? \Db::getInstance();

        if (!$db->execute(PushClaimRepository::createTableSql())) {
            return false;
        }

        if (!$this->refundTableExists($db) || $this->hasIndex($db, self::UNIQUE_KEY)) {
            return true;
        }

        foreach ($this->refundKeyStatements($db) as $sql) {
            if (!$db->execute($sql)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function refundKeyStatements(\Db $db): array
    {
        $table = '`' . _DB_PREFIX_ . self::REFUND_TABLE . '`';
        $duplicates = 'SELECT `refund_key`, MIN(`id`) AS keep_id, MAX(`id`) AS latest_id FROM ' . $table
            . ' WHERE `refund_key` IS NOT NULL GROUP BY `refund_key` HAVING COUNT(*) > 1';
        $mergeSources = 'SELECT `refund_key`, MIN(`id`) AS keep_id, MAX(`id`) AS latest_id,'
            . " MAX(`status` = 'success') AS any_success,"
            . " MAX(CASE WHEN `data` LIKE '%\"pushes\"%' THEN `id` END) AS push_id,"
            . " MAX(CASE WHEN `payload` NOT IN ('', '[]', '{}') THEN `id` END) AS body_id"
            . ' FROM ' . $table
            . ' WHERE `refund_key` IS NOT NULL GROUP BY `refund_key` HAVING COUNT(*) > 1';

        $statements = [
            'ALTER TABLE ' . $table . ' MODIFY `refund_key` VARCHAR(255) NULL',
            'UPDATE ' . $table . " SET `refund_key` = NULL WHERE `refund_key` = ''",
            'UPDATE ' . $table . ' keep'
                . ' INNER JOIN (' . $mergeSources . ') dup ON keep.`id` = dup.keep_id'
                . ' INNER JOIN ' . $table . ' latest ON latest.`id` = dup.latest_id'
                . ' LEFT JOIN ' . $table . ' pushed ON pushed.`id` = dup.push_id'
                . ' LEFT JOIN ' . $table . ' body ON body.`id` = dup.body_id'
                . " SET keep.`status` = IF(dup.any_success = 1, 'success', latest.`status`),"
                . ' keep.`data` = COALESCE(pushed.`data`, latest.`data`),'
                . ' keep.`payload` = COALESCE(body.`payload`, keep.`payload`)',
            'DELETE extra FROM ' . $table . ' extra'
                . ' INNER JOIN (' . $duplicates . ') dup ON extra.`refund_key` = dup.`refund_key` AND extra.`id` > dup.keep_id',
        ];

        if ($this->hasIndex($db, self::OLD_INDEX)) {
            $statements[] = 'ALTER TABLE ' . $table . ' DROP INDEX `' . self::OLD_INDEX . '`';
        }

        // Prefix: utf8mb4 VARCHAR(255) exceeds the index length of older MySQL versions; keys are 32 characters.
        $statements[] = 'ALTER TABLE ' . $table . ' ADD UNIQUE KEY `' . self::UNIQUE_KEY . '` (`refund_key`(191))';

        return $statements;
    }

    private function refundTableExists(\Db $db): bool
    {
        $rows = $db->executeS("SHOW TABLES LIKE '" . pSQL(_DB_PREFIX_ . self::REFUND_TABLE) . "'");

        return is_array($rows) && count($rows) > 0;
    }

    private function hasIndex(\Db $db, string $name): bool
    {
        $rows = $db->executeS(
            'SHOW INDEX FROM `' . _DB_PREFIX_ . self::REFUND_TABLE . "` WHERE `Key_name` = '" . pSQL($name) . "'"
        );

        return is_array($rows) && count($rows) > 0;
    }
}
