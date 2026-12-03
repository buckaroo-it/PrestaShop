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

namespace Buckaroo\PrestaShop\Src\Refund\Request;

use Buckaroo\Resources\Constants\IPProtocolVersion;
use Symfony\Component\HttpFoundation\Request;

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class AbstractBuilder
{
    protected function buildCommon(\Order $order, \OrderPayment $payment, float $refundAmount): array
    {
        return [
            'order' => $payment->order_reference . '_' . $order->id_cart,
            'invoice' => $payment->order_reference . '_' . $order->id_cart,
            'amountCredit' => $refundAmount,
            'currency' => \Currency::getIsoCodeById($order->id_currency),
            'pushURL' => $this->getPushUrl(),
            'pushURLFailure' => $this->getPushUrl(),
            'clientIP' => $this->getIp(),
            'originalTransactionKey' => (string) $payment->transaction_id,
            'additionalParameters' => [
                'orderId' => $order->id,
            ],
        ];
    }

    /**
     * Get ip
     *
     * @return array
     */
    private function getIp(): array
    {
        $remoteIp = Request::createFromGlobals()->getClientIp();

        return [
            'address' => $remoteIp,
            'type' => IPProtocolVersion::getVersion($remoteIp),
        ];
    }

    /**
     * Refund pushes go to the push controller, where they are handled as refunds
     * (BTI-1720). Pushes of refunds started before 5.5.0 still reach the customer
     * return controller, which hands them to the same refund handling.
     *
     * @return string
     */
    private function getPushUrl(): string
    {
        $link = new \Link();

        return $link->getModuleLink('buckaroo3', 'return', [], true);
    }

    /**
     * Build body for credit & debit cards and gift cards
     *
     * @param \OrderPayment $payment
     *
     * @return array
     */
    protected function buildIssuers(\OrderPayment $payment): array
    {
        if (PaymentMethodHelper::isCreditCardMethod($payment->payment_method)) {
            return [
                'name' => $payment->payment_method,
                'version' => 2,
            ];
        }

        if (PaymentMethodHelper::isGiftCardMethod($payment->payment_method)) {
            return [
                'name' => $payment->payment_method,
            ];
        }

        return [];
    }

    /**
     * Round amount to 2 decimals for payment engine
     *
     * @param float $amount
     *
     * @return float
     */
    protected function round(float $amount): float
    {
        return round($amount, 2);
    }
}
