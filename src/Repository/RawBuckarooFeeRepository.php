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

if (!defined('_PS_VERSION_')) {
    exit;
}
class RawBuckarooFeeRepository
{
    /**
     * Inserts a fee record into the database.
     *
     * @param string $reference
     * @param int $cartId
     * @param int $orderId
     * @param float $feeExcl
     * @param float $feeIncl
     * @param string $currency
     *
     * @return bool
     */
    public function insertFee($reference, $cartId, $orderId, $feeExcl, $feeIncl, $currency)
    {
        try {
            $data = [
                'reference' => pSQL($reference),
                'id_cart' => (int) $cartId,
                'id_order' => (int) $orderId,
                'buckaroo_fee_tax_excl' => (float) $feeExcl,
                'buckaroo_fee_tax_incl' => (float) $feeIncl,
                'currency' => pSQL($currency),
                'created_at' => date('Y-m-d H:i:s'),
            ];

            return \Db::getInstance()->insert('bk_buckaroo_fee', $data);
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog('Failed to insert buckaroo fee: ' . $e->getMessage(), 3);

            return false;
        }
    }

    /**
     * The payment fee of an order: the newest fee row with a fee, which is the one in the
     * order totals. Rows of requests without a fee (0.00, BTI-1718) are no fee.
     *
     * @param int $orderId
     *
     * @return array|false
     */
    public function getFeeByOrderId($orderId)
    {
        foreach ($this->getFeesByOrderId((int) $orderId) as $row) {
            if ((float) ($row['buckaroo_fee_tax_incl'] ?? 0) > 0) {
                return $row;
            }
        }

        return false;
    }

    /**
     * Every fee stored for an order, newest first: one row per payment request, 0.00 for a
     * request without a fee (BTI-1718).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFeesByOrderId(int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }

        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM ' . _DB_PREFIX_ . 'bk_buckaroo_fee WHERE id_order = ' . (int) $orderId . ' ORDER BY id DESC'
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Retrieves the fee stored for a payment reference (an order or payment attempt reference).
     *
     * @return array|false
     */
    public function getFeeByReference(string $reference)
    {
        if ($reference === '') {
            return false;
        }

        $sql = 'SELECT * FROM ' . _DB_PREFIX_ . 'bk_buckaroo_fee WHERE reference = \'' . pSQL($reference) . '\' ORDER BY id DESC';

        return \Db::getInstance()->getRow($sql);
    }

    /**
     * Links the fee stored for a payment attempt to the order created after the payment.
     */
    public function assignOrder(string $reference, int $orderId): bool
    {
        if ($reference === '' || $orderId <= 0) {
            return false;
        }

        try {
            return \Db::getInstance()->update(
                'bk_buckaroo_fee',
                ['id_order' => $orderId],
                'reference = \'' . pSQL($reference) . '\' AND id_order = 0'
            );
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog('Failed to link buckaroo fee to order: ' . $e->getMessage(), 3);

            return false;
        }
    }

    /**
     * Marks the payment fee for an order as refunded.
     *
     * @param int $orderId
     *
     * @return bool
     */
    public function markFeeRefunded(int $orderId): bool
    {
        try {
            return \Db::getInstance()->update(
                'bk_buckaroo_fee',
                ['fee_refunded' => 1],
                'id_order = ' . (int) $orderId
            );
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog('Failed to mark buckaroo fee as refunded: ' . $e->getMessage(), 3);

            return false;
        }
    }

    /**
     * Returns whether the payment fee for an order has already been refunded.
     *
     * @param int $orderId
     *
     * @return bool
     */
    public function isFeeRefunded(int $orderId): bool
    {
        $row = $this->getFeeByOrderId($orderId);

        return !empty($row['fee_refunded']);
    }
}
