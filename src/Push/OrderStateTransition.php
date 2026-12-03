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
 * Which order state changes a Buckaroo reply may make (BTI-1720).
 *
 * - An order awaiting payment may follow any push. A return or direct response may
 *   mark it paid (paid reply) or failed (unsuccessful reply), nothing else.
 * - A cancelled or failed order is only reopened by a signed push that reports the
 *   payment as paid (190): a late payment after a cancel. A return never reopens it.
 * - Any other state (paid, shipped, refunded, ...) is never changed by a payment reply.
 * - A refund reply only changes an order that left the unpaid states.
 */
final class OrderStateTransition
{
    /** Signed server-to-server push (return controller). */
    public const CHANNEL_PUSH = 'push';

    /** Customer return or direct API response. */
    public const CHANNEL_RETURN = 'return';

    /** @var int[] */
    private $awaitingStates;

    /** @var int[] */
    private $closedStates;

    /** @var int[] */
    private $paidStates;

    /**
     * @param array<int, mixed> $awaitingStates states of an order still waiting for its payment
     * @param array<int, mixed> $closedStates cancelled / failed states set by an unsuccessful reply
     * @param array<int, mixed> $paidStates states a successful payment moves the order to
     */
    public function __construct(array $awaitingStates, array $closedStates, array $paidStates)
    {
        $this->awaitingStates = self::stateIds($awaitingStates);
        $this->closedStates = self::stateIds($closedStates);
        $this->paidStates = self::stateIds($paidStates);
    }

    public static function fromConfiguration(): self
    {
        return new self(
            [
                \Configuration::get('BUCKAROO_ORDER_STATE_DEFAULT'),
                \Configuration::get('PS_OS_OUTOFSTOCK_UNPAID'),
            ],
            [
                \Configuration::get('BUCKAROO_ORDER_STATE_FAILED'),
                \Configuration::get('PS_OS_CANCELED'),
                \Configuration::get('PS_OS_ERROR'),
            ],
            [
                \Configuration::get('BUCKAROO_ORDER_STATE_SUCCESS'),
                \Configuration::get('PS_OS_PAYMENT'),
                \Configuration::get('PS_OS_OUTOFSTOCK_PAID'),
            ]
        );
    }

    /**
     * @param bool $paidReply the reply reports a final paid status (190)
     */
    public function allowsPaymentUpdate(int $currentState, int $targetState, bool $paidReply, string $channel): bool
    {
        if ($currentState <= 0 || $targetState <= 0 || $currentState === $targetState) {
            return false;
        }

        $toPaid = $paidReply && in_array($targetState, $this->paidStates, true);
        $toClosed = !$paidReply && in_array($targetState, $this->closedStates, true);

        if (in_array($currentState, $this->awaitingStates, true)) {
            if ($channel === self::CHANNEL_PUSH) {
                return true;
            }

            return $channel === self::CHANNEL_RETURN && ($toPaid || $toClosed);
        }

        if (in_array($currentState, $this->closedStates, true)) {
            return $channel === self::CHANNEL_PUSH && $toPaid;
        }

        return false;
    }

    public function allowsRefundUpdate(int $currentState): bool
    {
        return $currentState > 0
            && !in_array($currentState, $this->awaitingStates, true)
            && !in_array($currentState, $this->closedStates, true);
    }

    /**
     * @param array<int, mixed> $states
     *
     * @return int[]
     */
    private static function stateIds(array $states): array
    {
        $ids = [];
        foreach ($states as $state) {
            $id = (int) $state;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
