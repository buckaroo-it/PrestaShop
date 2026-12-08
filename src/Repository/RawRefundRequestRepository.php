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

namespace Buckaroo\PrestaShop\Src\Repository;

use Buckaroo\PrestaShop\Src\Push\PushStorageException;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Writes bk_refund_request rows (mapped by the BkRefundRequest entity) without Doctrine.
 *
 * The refund push may record the same refund at the same time; refund_key is unique.
 * A Doctrine flush that hits the unique key closes the EntityManager for the rest of
 * the request, so the record is inserted with INSERT IGNORE instead (BTI-1720).
 */
class RawRefundRequestRepository
{
    public const TABLE = 'bk_refund_request';

    /** @var \Db|null */
    private $db;

    public function __construct(?\Db $db = null)
    {
        $this->db = $db;
    }

    /**
     * @param array<mixed> $payload refund request body
     * @param array<mixed> $data Buckaroo response
     *
     * @return bool true when this call recorded the refund, false when it was recorded already
     *
     * @throws PushStorageException when the record cannot be written
     */
    public function insertIfNew(
        int $orderId,
        float $amount,
        string $status,
        string $refundKey,
        string $paymentKey,
        array $payload,
        array $data
    ): bool {
        $sql = 'INSERT IGNORE INTO `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' (`order_id`, `amount`, `status`, `refund_key`, `payment_key`, `payload`, `data`, `created_at`)'
            . ' VALUES ('
            . (int) $orderId . ', '
            . sprintf('%.6F', $amount) . ', '
            . "'" . pSQL($status) . "', "
            . ($refundKey === '' ? 'NULL' : "'" . pSQL($refundKey) . "'") . ', '
            . "'" . pSQL($paymentKey) . "', "
            . "'" . pSQL($this->json($payload), true) . "', "
            . "'" . pSQL($this->json($data), true) . "', "
            . "'" . date('Y-m-d H:i:s') . "')";

        $db = $this->db ?? \Db::getInstance();
        if (!$db->execute($sql)) {
            throw new PushStorageException('Buckaroo refund record could not be stored');
        }

        return (int) $db->Affected_Rows() === 1;
    }

    /**
     * Add the back-office result to a record its push created in the meantime: the
     * request body when the record has none, and the status unless it is a success
     * already (a stored success is never downgraded).
     *
     * @param array<mixed> $payload
     *
     * @throws PushStorageException when the record cannot be updated
     */
    public function completeExisting(string $refundKey, array $payload, string $status): void
    {
        if ($refundKey === '') {
            return;
        }

        $db = $this->db ?? \Db::getInstance();
        $updated = $db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '` SET'
            . " `payload` = CASE WHEN `payload` IN ('', '[]', '{}') THEN '" . pSQL($this->json($payload), true) . "' ELSE `payload` END,"
            . " `status` = CASE WHEN `status` = 'success' THEN `status` ELSE '" . pSQL($status) . "' END"
            . " WHERE `refund_key` = '" . pSQL($refundKey) . "'"
        );
        if (!$updated) {
            throw new PushStorageException('Buckaroo refund record could not be updated');
        }
    }

    /**
     * @param array<mixed> $value
     */
    private function json(array $value): string
    {
        // Read back by the Doctrine json type of BkRefundRequest.
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);

        return $json === false ? '[]' : $json;
    }
}
