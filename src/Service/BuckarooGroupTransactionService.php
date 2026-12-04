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

namespace Buckaroo\PrestaShop\Src\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Manages gift card group transactions for partial payments.
 *
 * Mirrors the behaviour of Magento 2's PaymentGroupTransaction helper:
 * each gift card deduction is stored as a row in bk_group_transaction so
 * that the checkout summary can display "Paid with X Giftcard" and
 * "Remaining Amount" lines that survive page reloads and are confirmed
 * by server-side Buckaroo push notifications.
 *
 * Status codes follow the Buckaroo convention: 190 = Success.
 */
class BuckarooGroupTransactionService
{
    private const TABLE = 'bk_group_transaction';
    private const STATUS_SUCCESS = 190;

    /** @var callable(int): string ISO code of a cart's currency */
    private $cartCurrency;

    /**
     * @param callable(int): string|null $cartCurrency ISO code of a cart's currency; the cart's own by default
     */
    public function __construct(?callable $cartCurrency = null)
    {
        $this->cartCurrency = $cartCurrency ?? static function (int $cartId): string {
            return (string) \Currency::getIsoCodeById((int) (new \Cart($cartId))->id_currency);
        };
    }

    /**
     * Persist a new gift card partial payment row.
     *
     * Expected keys in $data:
     *   transaction_key      (string) Buckaroo transaction key
     *   group_transaction_id (string) Buckaroo group transaction reference (may be empty)
     *   amount               (float)  Amount deducted by this gift card
     *   currency             (string) ISO currency code
     *   card_code            (string) Gift card service code / name
     *   status               (int)    Buckaroo status code (190 = success)
     */
    public function saveGroupTransaction(int $cartId, array $data): void
    {
        \Db::getInstance()->insert(
            self::TABLE,
            [
                'cart_id' => (int) $cartId,
                'order_id' => null,
                'transaction_key' => pSQL((string) ($data['transaction_key'] ?? '')),
                'group_transaction_id' => pSQL((string) ($data['group_transaction_id'] ?? '')),
                'amount' => (float) ($data['amount'] ?? 0),
                'refunded_amount' => 0,
                'currency' => pSQL((string) ($data['currency'] ?? '')),
                'card_code' => pSQL((string) ($data['card_code'] ?? '')),
                'status' => (int) ($data['status'] ?? self::STATUS_SUCCESS),
            ]
        );
    }

    /**
     * Update the status of an existing row identified by its Buckaroo transaction key.
     * Called from the push handler when Buckaroo confirms (or fails) a gift card auth.
     */
    public function updateGroupTransactionStatus(string $transactionKey, int $status): void
    {
        if ($transactionKey === '' || $status <= 0) {
            return;
        }

        $where = '`transaction_key` = \'' . pSQL($transactionKey) . '\'';
        // A late pending push must not undo a confirmed payment.
        if (BuckarooPaymentStatus::isPending($status)) {
            $where .= ' AND `status` <> ' . self::STATUS_SUCCESS;
        }

        \Db::getInstance()->update(self::TABLE, ['status' => (int) $status], $where);
    }

    /**
     * The row of a gift card transaction, whatever its status (BTI-1718).
     *
     * @return array<string, mixed>|null
     */
    public function findByTransactionKey(string $transactionKey): ?array
    {
        if ($transactionKey === '') {
            return null;
        }

        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . pSQL(self::TABLE) . '` WHERE `transaction_key` = \'' . pSQL($transactionKey) . '\''
        );

        return is_array($row) ? $row : null;
    }

    /**
     * A pending giftcard is stored with the requested amount. When its paid push confirms a
     * lower amount (the card covered less), store what was paid. A confirmed row keeps its
     * amount. Called before updateGroupTransactionStatus() confirms the row.
     */
    public function confirmPendingAmount(string $transactionKey, float $amount): void
    {
        $row = $this->findByTransactionKey($transactionKey);
        if ($row === null || $amount <= 0 || BuckarooPaymentStatus::isPaid($row['status'] ?? 0)) {
            return;
        }

        \Db::getInstance()->update(
            self::TABLE,
            ['amount' => round($amount, 2)],
            '`transaction_key` = \'' . pSQL($transactionKey) . '\' AND `status` <> ' . self::STATUS_SUCCESS
        );
    }

    public function hasTransaction(int $cartId, string $transactionKey): bool
    {
        if ($cartId <= 0 || $transactionKey === '') {
            return false;
        }

        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . pSQL(self::TABLE) . '`
             WHERE `cart_id` = ' . (int) $cartId . '
               AND `transaction_key` = \'' . pSQL($transactionKey) . '\''
        );
    }

    /**
     * Attach a PrestaShop order ID to all group-transaction rows for the given cart.
     * Called after validateOrder() so rows can be associated with the final order.
     */
    public function linkOrderToCart(int $cartId, int $orderId): void
    {
        \Db::getInstance()->update(
            self::TABLE,
            ['order_id' => (int) $orderId],
            '`cart_id` = ' . (int) $cartId
        );
    }

    /**
     * Return all successful (non-fully-refunded) rows for a cart.
     * Each row contains: transaction_key, amount, refunded_amount, currency, card_code.
     *
     * Only rows charged in the cart's currency: a giftcard charged in another currency
     * (the customer switched currency afterwards) never counts towards the cart or its
     * order (BTI-1718). Rows stored without a currency count.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getGroupTransactionItems(int $cartId): array
    {
        $rows = $this->getSuccessfulRows($cartId);
        if ($rows === []) {
            return [];
        }

        $cartCurrency = $this->cartCurrencyIso($cartId);
        $items = [];
        foreach ($rows as $row) {
            if ($this->rowCurrency($row) === '' || $this->rowCurrency($row) === $cartCurrency) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /**
     * The currency of a giftcard charged for the cart in another currency than the cart's,
     * or null. Such a giftcard does not count towards the cart: the customer must switch
     * back to that currency before paying the rest (BTI-1718).
     */
    public function getOtherGiftcardCurrency(int $cartId): ?string
    {
        $rows = $this->getSuccessfulRows($cartId);
        if ($rows === []) {
            return null;
        }

        $cartCurrency = $this->cartCurrencyIso($cartId);
        foreach ($rows as $row) {
            if ($this->rowCurrency($row) !== '' && $this->rowCurrency($row) !== $cartCurrency) {
                return $this->rowCurrency($row);
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSuccessfulRows(int $cartId): array
    {
        if ($cartId <= 0) {
            return [];
        }

        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . pSQL(self::TABLE) . '`
             WHERE `cart_id` = ' . (int) $cartId . '
               AND `status` = ' . self::STATUS_SUCCESS . '
             ORDER BY `created_at` ASC'
        );

        return is_array($rows) ? $rows : [];
    }

    private function cartCurrencyIso(int $cartId): string
    {
        return strtoupper(trim((string) call_user_func($this->cartCurrency, $cartId)));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowCurrency(array $row): string
    {
        return strtoupper(trim((string) ($row['currency'] ?? '')));
    }

    /**
     * Sum the net applied amounts (amount minus refunded_amount) across all successful rows.
     */
    public function getAlreadyPaid(int $cartId): float
    {
        $total = 0.0;
        foreach ($this->getGroupTransactionItems($cartId) as $row) {
            $total += (float) $row['amount'] - (float) $row['refunded_amount'];
        }

        return round($total, 2);
    }

    /**
     * Calculate the amount still owed after gift card deductions.
     * Returns 0 if the gift card(s) covered the full cart.
     */
    public function getRemainingAmount(int $cartId, float $cartTotal): float
    {
        return (float) max(0, round($cartTotal - $this->getAlreadyPaid($cartId), 2));
    }

    /**
     * The giftcard amounts checkout shows for the cart. The stored giftcards count; until
     * the first one is stored (the moment between applying it and the next page load) the
     * amounts kept in the customer session are shown. A giftcard charged in another
     * currency than the cart's counts for nothing, and the session amounts (in that other
     * currency) are not shown either: checkout asks to switch back to it (BTI-1718).
     *
     * @return array{already_paid: float, remaining: float, other_currency: string|null}
     */
    public function checkoutAmounts(int $cartId, float $cartTotal, float $sessionAlreadyPaid, float $sessionRemaining): array
    {
        $otherCurrency = $this->getOtherGiftcardCurrency($cartId);
        if ($otherCurrency !== null) {
            return ['already_paid' => 0.0, 'remaining' => 0.0, 'other_currency' => $otherCurrency];
        }

        $alreadyPaid = $this->getAlreadyPaid($cartId);
        if ($alreadyPaid > 0) {
            return [
                'already_paid' => $alreadyPaid,
                'remaining' => $this->getRemainingAmount($cartId, $cartTotal),
                'other_currency' => null,
            ];
        }

        return ['already_paid' => $sessionAlreadyPaid, 'remaining' => $sessionRemaining, 'other_currency' => null];
    }

    /**
     * OriginalTransactionKey required for PayRemainder after a partial giftcard.
     * Prefer the newest successful group transaction id for this cart.
     */
    public function getOriginalTransactionKey(int $cartId): string
    {
        if ($cartId <= 0) {
            return '';
        }

        $rows = $this->getGroupTransactionItems($cartId);
        for ($i = count($rows) - 1; $i >= 0; --$i) {
            if (!empty($rows[$i]['group_transaction_id'])) {
                return (string) $rows[$i]['group_transaction_id'];
            }
        }

        return '';
    }

    /**
     * Build the display-ready rows used by already-paid.tpl and the Ajax endpoint.
     * Each entry has: label, amount (float, positive), card_code, transaction_key.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDisplayItems(int $cartId): array
    {
        $items = [];
        foreach ($this->getGroupTransactionItems($cartId) as $row) {
            $net = (float) $row['amount'] - (float) $row['refunded_amount'];
            if ($net <= 0) {
                continue;
            }
            $cardCode = (string) $row['card_code'];
            $label = $this->buildLabel($cardCode);
            $items[] = [
                'label' => $label,
                'amount' => round($net, 2),
                'card_code' => $cardCode,
                'transaction_key' => (string) $row['transaction_key'],
            ];
        }

        return $items;
    }

    /**
     * Build a human-readable label for a gift card service code.
     */
    private function buildLabel(string $cardCode): string
    {
        if (empty($cardCode)) {
            return 'Giftcard';
        }

        $row = \Db::getInstance()->getRow(
            'SELECT `name` FROM `' . _DB_PREFIX_ . 'bk_giftcards`
             WHERE `code` = \'' . pSQL($cardCode) . '\''
        );

        if ($row && !empty($row['name'])) {
            return 'Paid with ' . $row['name'];
        }

        return 'Paid with ' . ucfirst($cardCode) . ' Giftcard';
    }
}
