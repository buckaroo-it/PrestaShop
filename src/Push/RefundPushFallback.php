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
 * What a refund push changes when the refund push service is not in the front
 * container (BTI-1720): only a successful refund changes the order or is booked as a
 * negative payment, and an order that was never paid keeps its state.
 */
final class RefundPushFallback
{
    private const EPSILON = 0.005;

    /** @var OrderStateTransition */
    private $transition;

    /** @var int */
    private $refundedState;

    /** @var int */
    private $partiallyRefundedState;

    public function __construct(OrderStateTransition $transition, int $refundedState, int $partiallyRefundedState)
    {
        $this->transition = $transition;
        $this->refundedState = $refundedState;
        $this->partiallyRefundedState = $partiallyRefundedState;
    }

    public static function fromConfiguration(): self
    {
        return new self(
            OrderStateTransition::fromConfiguration(),
            (int) \Configuration::get('PS_OS_REFUND'),
            (int) \Configuration::get('PS_CHECKOUT_STATE_PARTIALLY_REFUNDED')
        );
    }

    /**
     * @param bool $successful the push reports a successful refund (190)
     * @param bool $bookNegativePayments the merchant books refunds as negative payments
     *                                   (Payment\Service::bookRefundOnce() books each refund once)
     *
     * @return array{state:int, book_payment:bool} state 0: leave the order state
     */
    public function plan(
        bool $successful,
        float $amountCredit,
        float $orderTotal,
        int $currentState,
        bool $bookNegativePayments
    ): array {
        if (!$successful || $amountCredit <= 0) {
            return ['state' => 0, 'book_payment' => false];
        }

        $state = 0;
        if ($this->refundedState > 0 && $orderTotal > 0 && abs($amountCredit - $orderTotal) <= self::EPSILON) {
            $state = $this->refundedState;
        } elseif ($this->partiallyRefundedState > 0) {
            $state = $this->partiallyRefundedState;
        }

        if ($state === $currentState || !$this->transition->allowsRefundUpdate($currentState)) {
            $state = 0;
        }

        return ['state' => $state, 'book_payment' => $bookNegativePayments];
    }
}
