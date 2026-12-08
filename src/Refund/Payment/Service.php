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

namespace Buckaroo\PrestaShop\Src\Refund\Payment;

use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Push\PushStorageException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Service
{
    /** @var PushClaimRepository|null */
    private $claims;

    public function __construct(?PushClaimRepository $claims = null)
    {
        $this->claims = $claims;
    }

    /**
     * Book a successful refund as a negative payment, once per refund transaction.
     *
     * The refund push, its fallback and the back-office refund response may each get
     * here for the same refund, also at the same time (BTI-1720); the first one books it.
     *
     * @return bool true when this call booked the refund
     *
     * @throws PushInProgressException while another request books it: that request may still fail
     */
    public function bookRefundOnce(\Order $order, string $refundKey, string $paymentMethod, float $amount): bool
    {
        $claims = $this->claims ?? new PushClaimRepository();
        $claim = [$refundKey, 190, PushClaimRepository::TYPE_REFUND_PAYMENT];
        if (!$claims->isClaimable($claim[0], $claim[2])) {
            return false;
        }
        // Refunds booked before 5.5.0 have a payment but no claim.
        if ($this->hasPayment($order, $refundKey)) {
            return false;
        }
        $claimState = $claims->claim($claim[0], $claim[1], $claim[2]);
        if ($claimState === PushClaimRepository::IN_PROGRESS) {
            throw new PushInProgressException('Refund is being booked by another request');
        }
        if ($claimState !== PushClaimRepository::CLAIMED) {
            return false;
        }

        try {
            $this->savePayment($order, $refundKey, $paymentMethod, $amount);
        } catch (\Throwable $e) {
            $claims->release($claim[0], $claim[1], $claim[2]);
            throw $e;
        }
        $claims->complete($claim[0], $claim[1], $claim[2]);

        return true;
    }

    public function create(
        \Order $order,
        string $transactionId,
        string $paymentMethod,
        float $amount
    ) {
        $this->savePayment($order, $transactionId, $paymentMethod, $amount);
    }

    protected function hasPayment(\Order $order, string $transactionId): bool
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_payment`'
            . " WHERE `order_reference` = '" . pSQL((string) $order->reference) . "'"
            . " AND `transaction_id` = '" . pSQL($transactionId) . "'"
        ) > 0;
    }

    /**
     * @throws PushStorageException when the payment is not saved (ObjectModel returns false, it does not throw)
     */
    protected function savePayment(\Order $order, string $transactionId, string $paymentMethod, float $amount): void
    {
        $payment = $this->newPayment();
        $payment->order_reference = $order->reference;
        $payment->id_currency = $order->id_currency;
        $payment->transaction_id = $transactionId;
        $payment->amount = $amount;
        $payment->payment_method = $paymentMethod;
        if (!$payment->save()) {
            throw new PushStorageException('Refund payment could not be stored');
        }
    }

    /**
     * An order payment that accepts a negative amount.
     */
    protected function newPayment(): \OrderPayment
    {
        return new OrderPayment();
    }
}
