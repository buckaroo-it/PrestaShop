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

namespace Buckaroo\PrestaShop\Src\Refund;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Which orders and order payments a Buckaroo refund may use (BTI-1724).
 *
 * Shared by the back-office refund button and the PrestaShop refund decorators,
 * so both refund only orders placed with this module and only its payments.
 */
final class RefundableOrder
{
    public const MODULE = 'buckaroo3';

    /**
     * @param \Order|null $order
     */
    public static function isBuckarooOrder($order): bool
    {
        return $order instanceof \Order
            && (int) $order->id > 0
            && \Validate::isLoadedObject($order)
            && $order->module === self::MODULE;
    }

    /**
     * The order payments a refund may be sent for: Buckaroo transactions with a
     * positive amount. Payments added by hand without a transaction key and
     * booked refunds (negative amounts) are left out.
     *
     * @return \OrderPayment[]
     */
    public static function payments(\Order $order): array
    {
        if (!self::isBuckarooOrder($order)) {
            return [];
        }

        $payments = [];
        foreach ($order->getOrderPayments() as $payment) {
            if ((float) $payment->amount > 0 && trim((string) $payment->transaction_id) !== '') {
                $payments[] = $payment;
            }
        }

        return $payments;
    }
}
