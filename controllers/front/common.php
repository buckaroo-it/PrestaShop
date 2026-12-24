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

use Buckaroo\PrestaShop\Src\Container\ContainerAwareTrait;
use Buckaroo\PrestaShop\Src\Push\OrderStateLock;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Push\PaidAmountCheck;
use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Push\RefundPushFallback;
use Buckaroo\PrestaShop\Src\Push\RetryablePushFailure;
use Buckaroo\PrestaShop\Src\Refund\Payment\Service as RefundPaymentService;
use Buckaroo\PrestaShop\Src\Refund\Settings as RefundSettings;
use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentStatus;
use Buckaroo\PrestaShop\Src\Service\OrderAfterPaymentService;
use Buckaroo\PrestaShop\Src\Service\OrderNote;
use PrestaShop\PrestaShop\Core\Localization\Exception\LocalizationException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class BuckarooCommonController extends ModuleFrontController
{
    use ContainerAwareTrait;

    /** @var Buckaroo3 */
    public $module;

    /** @var CoreLogger|null set by each controller */
    protected $logger;

    /** @var PushClaimRepository|null one per request: it keeps the owner token of each claim it took */
    private $pushClaims;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * The payment service is defined for the shop front (config/front/services.yml),
     * which the module container resolves. The Symfony container of a PrestaShop
     * 1.7.8 or 8 front request only holds the back office services.
     */
    protected function getBuckarooPaymentService(): BuckarooPaymentService
    {
        try {
            $service = $this->module->get('buckaroo.config.api.payment.service');
            if ($service instanceof BuckarooPaymentService) {
                return $service;
            }
        } catch (Throwable $e) {
            // fall back to the PrestaShop container below
        }

        return $this->getService('buckaroo.config.api.payment.service');
    }
    private $id_order;

    protected function displayConfirmationTransfer($response)
    {
        $this->id_order = Order::getIdByCartId($response->getCartId());
        $order = new Order($this->id_order);
        $message = '';
        if (!empty($response->consumerMessage['HtmlText'])) {
            $message = $response->consumerMessage['HtmlText'];
        }

        $this->context->smarty->assign(
            [
                'is_guest' => ($this->context->customer->is_guest || $this->context->customer->id == false),
                'order' => $order,
                'message' => $message,
            ]
        );
        $this->setTemplate('order-confirmation-transfer.tpl');
    }

    /**
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     * @throws LocalizationException
     * @throws Exception
     */
    protected function displayConfirmation($order_id)
    {
        $currency = $this->context->currency;
        $locale = Tools::getContextLocale($this->context);

        $this->id_order = $order_id;
        $order = new Order($this->id_order);

        $price = $order->getOrdersTotalPaid();

        $this->context->smarty->assign(
            [
                'is_guest' => ($this->context->customer->is_guest || $this->context->customer->id == false),
                'order' => $order,
                'price' => $locale->formatPrice($price, $currency->iso_code),
            ]
        );
        $this->setTemplate('order-confirmation.tpl');
    }

    protected function displayError($invoicenumber = null, $error_message = null)
    {
        if (is_null($error_message)) {
            $error_message = $this->module->l(
                'Your payment was unsuccessful. Please try again or choose another payment method.'
            );
        }
        $this->context->smarty->assign(
            [
                'order_id' => $invoicenumber,
                'error_message' => $error_message,
            ]
        );

        $this->setTemplate('module:buckaroo3/views/templates/front/error.tpl');
    }

    /**
     * Method to initialize content, should be overridden in child classes
     */
    public function initContent()
    {
        parent::initContent();
    }

    /**
     * Backwards-compatible wrapper; prefer prepareOrderPaymentsBeforePaidStatus().
     */
    protected function recordAppliedGiftcardPayment(int $orderId): void
    {
        $this->prepareOrderPaymentsBeforePaidStatus($orderId);
        $this->clearGiftcardCookies();
    }

    protected function orderPaymentExists(string $orderReference, string $transactionKey): bool
    {
        if ($transactionKey === '') {
            return false;
        }

        $payments = OrderPayment::getByOrderReference($orderReference);
        if (!is_array($payments)) {
            return false;
        }

        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id === $transactionKey) {
                return true;
            }
        }

        return false;
    }

    protected function recordGroupTransactionPayments(int $orderId): void
    {
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || (int) $order->id_cart <= 0) {
            return;
        }

        $groupTransactionService = new BuckarooGroupTransactionService();
        $groupTransactionService->linkOrderToCart((int) $order->id_cart, $orderId);

        foreach ($groupTransactionService->getGroupTransactionItems((int) $order->id_cart) as $row) {
            $transactionKey = (string) ($row['transaction_key'] ?? '');
            $amount = (float) ($row['amount'] ?? 0) - (float) ($row['refunded_amount'] ?? 0);

            if ($amount <= 0 || $transactionKey === '') {
                continue;
            }

            if ($this->orderPaymentExists($order->reference, $transactionKey)) {
                continue;
            }

            $payment = new OrderPayment();
            $payment->order_reference = $order->reference;
            $payment->id_currency = $order->id_currency;
            $payment->conversion_rate = 1;
            $payment->amount = $amount;
            $payment->payment_method = (string) ($row['card_code'] ?: 'giftcard');
            $payment->transaction_id = $transactionKey;
            $payment->save();
        }
    }

    /**
     * Book the payment of a paid reply once per transaction key. Takes the order lock:
     * never call it while holding that lock.
     */
    protected function recordPushPayment(int $orderId, $response): bool
    {
        return (bool) $this->underOrderLock($orderId, function () use ($orderId, $response): bool {
            return $this->bookReplyPayment($orderId, $response);
        });
    }

    /**
     * Record a payment Buckaroo confirmed in its direct response (no push data yet),
     * so the order has the transaction key before it is marked paid. Takes the order lock.
     */
    protected function recordDirectPayment(int $orderId, string $transactionKey, float $amount, string $paymentMethod): bool
    {
        return (bool) $this->underOrderLock($orderId, function () use ($orderId, $transactionKey, $amount, $paymentMethod): bool {
            return $this->bookOrderPayment($orderId, $transactionKey, $amount, $paymentMethod);
        });
    }

    /**
     * Run $work while holding the order lock (BTI-2268), so the push, the customer return
     * and the payment response of one order read and write its payments one after the other.
     * Returns null when another request kept the order locked; $work did not run then.
     *
     * @return mixed|null
     */
    protected function underOrderLock(int $orderId, callable $work)
    {
        $lock = new OrderStateLock();
        if (!$lock->acquire($orderId)) {
            if (isset($this->logger)) {
                $this->logger->logWarn('Order is locked by another request; payment left to that request', [
                    'order' => $orderId,
                ]);
            }

            return null;
        }

        try {
            return $work();
        } finally {
            $lock->release($orderId);
        }
    }

    /**
     * Called under the order lock.
     */
    private function bookReplyPayment(int $orderId, $response): bool
    {
        $transactionKey = (string) ($response->transactions ?? '');
        if ($transactionKey === '' || $this->isGroupTransactionResponse($response)) {
            return false;
        }

        return $this->bookOrderPayment(
            $orderId,
            $transactionKey,
            (float) urldecode((string) ($response->amount ?? 0)),
            (string) ($response->payment_method ?? '')
        );
    }

    /**
     * Called under the order lock: the check for an existing payment and the insert
     * must not interleave with another request of the same order.
     */
    private function bookOrderPayment(int $orderId, string $transactionKey, float $amount, string $paymentMethod): bool
    {
        if ($transactionKey === '' || $amount <= 0) {
            return false;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        if ($this->orderPaymentExists($order->reference, $transactionKey)) {
            return false;
        }

        $payment = new OrderPayment();
        $payment->order_reference = $order->reference;
        $payment->id_currency = $order->id_currency;
        $payment->conversion_rate = 1;
        $payment->amount = $amount;
        $payment->payment_method = Tools::strtolower($paymentMethod !== '' ? $paymentMethod : (string) $order->payment);
        $payment->transaction_id = $transactionKey;
        $payment->save();

        return true;
    }

    protected function syncOrderTotalPaidReal(int $orderId): void
    {
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $payments = OrderPayment::getByOrderReference($order->reference);
        $sum = 0.0;
        if (is_array($payments)) {
            foreach ($payments as $payment) {
                if (!$this->isInOrderCurrency($payment, $order)) {
                    continue;
                }
                $sum += (float) $payment->amount;
            }
        }

        $totalDue = (float) $order->total_paid;
        $totalPaidReal = ($totalDue > 0 && abs($sum - $totalDue) <= 0.005) ? $totalDue : $sum;

        // Update only this column: saving the whole order could write back a status
        // that the push changed in the meantime.
        Db::getInstance()->update('orders', [
            'total_paid_real' => (float) $totalPaidReal,
            'date_upd' => date('Y-m-d H:i:s'),
        ], 'id_order = ' . (int) $orderId);
        $this->clearOrderCache($orderId);
    }

    /**
     * Only payments in the order currency count towards what the order has been paid (BTI-1718).
     */
    private function isInOrderCurrency(OrderPayment $payment, Order $order): bool
    {
        return (int) $payment->id_currency === (int) $order->id_currency;
    }

    /**
     * PrestaShop caches loaded orders per request; drop the copy so the next
     * new Order() reads what the push (another request) may have changed.
     */
    protected function clearOrderCache(int $orderId): void
    {
        Cache::clean('objectmodel_Order_' . (int) $orderId . '_*');
    }

    /**
     * Takes the order lock: never call it while holding that lock.
     */
    protected function prepareOrderPaymentsBeforePaidStatus(int $orderId, $response = null): void
    {
        $this->underOrderLock($orderId, function () use ($orderId, $response): void {
            $this->recordGroupTransactionPayments($orderId);

            if ($response !== null
                && method_exists($response, 'isPaid')
                && $response->isPaid()
            ) {
                $this->bookReplyPayment($orderId, $response);
            }

            $this->syncOrderTotalPaidReal($orderId);
        });
    }

    protected function isOrderFullyPaid(Order $order): bool
    {
        $epsilon = 0.005;
        $totalDue = (float) $order->total_paid;

        return $totalDue > 0 && ($this->getEffectivePaidAmount($order) + $epsilon >= $totalDue);
    }

    protected function getEffectivePaidAmount(Order $order): float
    {
        $totalPaidReal = (float) $order->total_paid_real;

        if ($order->id_cart <= 0) {
            return $totalPaidReal;
        }

        $groupTransactionService = new BuckarooGroupTransactionService();
        $groupPaid = $groupTransactionService->getAlreadyPaid((int) $order->id_cart);

        if ($groupPaid <= 0) {
            return $totalPaidReal;
        }

        // Giftcard amounts from group transactions may not yet be in total_paid_real
        // when the remainder push arrives before userreturn.
        if ($totalPaidReal + 0.005 < $groupPaid) {
            return $totalPaidReal + $groupPaid;
        }

        return $totalPaidReal;
    }

    protected function linkAllPaymentsToInvoice(int $orderId): void
    {
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || !$order->hasInvoice()) {
            return;
        }

        $invoices = $order->getInvoicesCollection();
        if (!count($invoices)) {
            return;
        }

        $invoice = $invoices[0];
        $invoiceId = (int) $invoice->id;
        $payments = OrderPayment::getByOrderReference($order->reference);
        if (!is_array($payments)) {
            return;
        }

        foreach ($payments as $payment) {
            $linked = (int) Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_invoice_payment`
                 WHERE `id_order_payment` = ' . (int) $payment->id . '
                 AND `id_order` = ' . (int) $orderId
            );
            if ($linked > 0) {
                continue;
            }

            Db::getInstance()->insert('order_invoice_payment', [
                'id_order_invoice' => $invoiceId,
                'id_order_payment' => (int) $payment->id,
                'id_order' => (int) $orderId,
            ]);
        }

        Cache::clean('order_invoice_paid_*');
    }

    protected function removeRedundantInvoicePayments(int $orderId): void
    {
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $payments = OrderPayment::getByOrderReference($order->reference);
        if (!is_array($payments)) {
            return;
        }

        $totalDue = (float) $order->total_paid;
        $authenticatedSum = 0.0;

        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id !== '' && $this->isInOrderCurrency($payment, $order)) {
                $authenticatedSum += (float) $payment->amount;
            }
        }

        if ($totalDue <= 0 || $authenticatedSum + 0.005 < $totalDue) {
            return;
        }

        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id !== '') {
                continue;
            }

            $this->deleteOrderPayment($payment);
        }
    }

    /**
     * The hosted giftcard flow closes with one group transaction for the full
     * amount. That key cannot be refunded as Belfius, iDEAL, or a giftcard.
     */
    protected function isGroupTransactionResponse($response): bool
    {
        if (!is_object($response)) {
            return false;
        }

        if ((string) ($response->brq_transaction_type ?? '') === 'I150') {
            return true;
        }

        return trim((string) ($response->payment_method ?? '')) === '';
    }

    private function deleteOrderPayment(OrderPayment $payment): void
    {
        Db::getInstance()->delete(
            'order_invoice_payment',
            'id_order_payment = ' . (int) $payment->id
        );
        $payment->delete();
    }

    protected function finalizeOrderPaymentsAfterStatusChange(int $orderId): void
    {
        $this->linkAllPaymentsToInvoice($orderId);
        $this->removeRedundantInvoicePayments($orderId);
        $this->syncOrderTotalPaidReal($orderId);
    }

    /**
     * PrestaShop books the open amount as a payment without a transaction key when the order
     * becomes paid. Give that payment the key of this push, unless a payment of the order
     * carries the key already: a transaction key is booked on one payment only (BTI-2268).
     * Called under the order lock, by the push request that claimed the reply.
     */
    protected function assignTransactionKeyToPayments(Order $order, $response, bool $hasPaymentFee): void
    {
        $transactionKey = (string) $response->transactions;
        $payments = OrderPayment::getByOrderReference($order->reference);
        if (!is_array($payments)) {
            return;
        }

        $keyBooked = $this->orderPaymentExists($order->reference, $transactionKey);
        $assignKey = !$keyBooked && $transactionKey !== '' && !$this->isGroupTransactionResponse($response);

        $payment = null;
        foreach ($payments as $payment) {
            if ($payment->payment_method == 'Group transaction') {
                $payment->amount = 0;
                $payment->update();
            }
            if ($assignKey
                && $payment->amount == $response->amount
                && $payment->transaction_id == ''
            ) {
                $payment->transaction_id = $transactionKey;
                $payment->payment_method = Tools::strtolower((string) $response->payment_method);
                $payment->update();
                $assignKey = false;
                $keyBooked = true;
            }
        }

        // With a payment fee the open amount may differ from the paid amount: only a paid push
        // this request applied (pushMayChangeOrder() checked its currency and amount) may set it.
        if ($keyBooked
            || !$response->isPaid()
            || $payment === null
            || $payment->payment_method == 'Group transaction'
            || !$hasPaymentFee
        ) {
            return;
        }

        foreach ($payments as $payment) {
            if ($payment->amount != $response->amount && $payment->transaction_id == '') {
                $payment->amount = $response->amount;
                $payment->transaction_id = $transactionKey;
                $payment->update();

                return;
            }
        }
    }

    /**
     * Change the order state when the transition table allows it (BTI-1720): to paid on a
     * paid reply, or to a failed state on an unsuccessful direct response.
     *
     * @param string $channel OrderStateTransition::CHANNEL_PUSH for a signed push, CHANNEL_RETURN otherwise
     * @param array{0:string,1:int,2:string}|null $claim reply to claim first (see replyClaim()); null when the caller holds it
     * @param bool $paidReply the reply reports a final paid status (190)
     * @param bool $notifyCustomer false: record the state without the customer email of that state
     * @param array<string, mixed>|null $attempt payment attempt of the reply (order after payment): a
     *                                           paid change clears its amount difference (BTI-1718)
     *
     * @throws PushInProgressException on the push channel while another request holds the claim
     */
    protected function updatePendingOrderStatus(
        int $orderId,
        int $newStatusCode,
        bool $sendEmail = false,
        string $channel = OrderStateTransition::CHANNEL_RETURN,
        ?array $claim = null,
        bool $paidReply = true,
        bool $notifyCustomer = true,
        ?array $attempt = null
    ): bool {
        // Replies of other transactions of this order wait until this change is done.
        $lock = new OrderStateLock();
        if (!$lock->acquire($orderId)) {
            if ($channel === OrderStateTransition::CHANNEL_PUSH) {
                throw new PushInProgressException('Order is being updated by another request');
            }

            return false;
        }

        try {
            $changed = $this->changePendingOrderState($orderId, $newStatusCode, $sendEmail, $channel, $claim, $paidReply, $notifyCustomer);
            // In the lock section that marked the order paid, so no other reply of the order
            // runs between the paid change and the clear.
            if ($changed && $paidReply) {
                $this->clearAttemptAmountMismatch($attempt, $orderId);
            }
        } finally {
            $lock->release($orderId);
        }

        if ($changed) {
            $this->finalizeOrderPaymentsAfterStatusChange($orderId);
        }

        return $changed;
    }

    /**
     * Called under the order lock.
     *
     * @param array{0:string,1:int,2:string}|null $claim
     */
    private function changePendingOrderState(
        int $orderId,
        int $newStatusCode,
        bool $sendEmail,
        string $channel,
        ?array $claim,
        bool $paidReply,
        bool $notifyCustomer
    ): bool {
        // The push may have changed the status already: compare with the stored one.
        $this->clearOrderCache($orderId);
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        $currentState = (int) $order->getCurrentState();
        if (!OrderStateTransition::fromConfiguration()->allowsPaymentUpdate($currentState, $newStatusCode, $paidReply, $channel)) {
            return false;
        }

        // Of a push and a return carrying the same reply, only the first changes the order.
        if ($claim !== null) {
            $claimState = $this->claimReply($claim);
            if ($claimState === PushClaimRepository::IN_PROGRESS && $channel === OrderStateTransition::CHANNEL_PUSH) {
                // The other request may still fail: the push must be sent again.
                throw new PushInProgressException('Order is being updated by another request');
            }
            if ($claimState !== PushClaimRepository::CLAIMED) {
                return false;
            }
        }

        try {
            $history = new OrderHistory();
            $history->id_order = $orderId;
            $history->date_add = date('Y-m-d H:i:s');
            $history->date_upd = date('Y-m-d H:i:s');
            $history->changeIdOrderState($newStatusCode, $orderId, true);
            if ($notifyCustomer) {
                $history->addWithemail($sendEmail);
            } else {
                $history->add(true);
            }
        } catch (Throwable $e) {
            if ($claim !== null) {
                $this->releaseReply($claim);
            }
            throw $e;
        }
        if ($claim !== null) {
            $this->completeReply($claim);
        }

        return true;
    }

    /**
     * @param string $channel OrderStateTransition::CHANNEL_PUSH for a signed push, CHANNEL_RETURN otherwise
     * @param array{0:string,1:int,2:string}|null $claim reply to claim before the order is marked paid
     */
    protected function completeOrderIfFullyPaid(
        int $orderId,
        $response = null,
        string $channel = OrderStateTransition::CHANNEL_RETURN,
        ?array $claim = null
    ): bool {
        $this->prepareOrderPaymentsBeforePaidStatus($orderId, $response);

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || !$this->isOrderFullyPaid($order)) {
            return false;
        }

        $newStatus = (int) Buckaroo3::resolveStatusCode(BuckarooAbstract::BUCKAROO_SUCCESS, $orderId);

        return $this->updatePendingOrderStatus($orderId, $newStatus, false, $channel, $claim);
    }

    /**
     * The claim of a reply: its transaction key, status code and type.
     *
     * @return array{0:string,1:int,2:string}
     */
    protected function replyClaim($response, string $type): array
    {
        $statusCode = (is_object($response) && method_exists($response, 'getStatusCodeValue'))
            ? (int) $response->getStatusCodeValue()
            : 0;

        return [(string) ($response->transactions ?? ''), $statusCode, $type];
    }

    /**
     * PushClaimRepository::CLAIMED when this request processes the reply: it claimed it, or
     * the reply carries no transaction key to claim (a data request reply), as before BTI-1720.
     * PROCESSED for a transaction key that is not in Buckaroo's format: such a reply is not
     * processed. PROCESSED or IN_PROGRESS otherwise.
     *
     * @param array{0:string,1:int,2:string} $claim
     */
    protected function claimReply(array $claim): string
    {
        if ($claim[0] === '') {
            return PushClaimRepository::CLAIMED;
        }

        $claims = $this->pushClaims();
        if (!$claims->isClaimable($claim[0], $claim[2])) {
            if (isset($this->logger)) {
                $this->logger->logInfo('Reply with an unexpected transaction key format not processed');
            }

            return PushClaimRepository::PROCESSED;
        }

        return $claims->claim($claim[0], $claim[1], $claim[2]);
    }

    /**
     * Whether a reply belongs to the order found for its cart: its invoice carries the
     * order reference, or it is a giftcard reply for a transaction stored on that cart.
     */
    protected function isReplyForOrder($response, Order $order): bool
    {
        $reference = (string) $response->getReferenceId();
        if ($reference !== '' && $reference === (string) $order->reference) {
            return true;
        }

        return $this->isGiftcardPushForOrder($response, $order);
    }

    /**
     * Giftcard invoices (gc_<time>_<cart>) are created before the order exists, so they
     * never carry the order reference. Accept them only for a transaction stored on that cart.
     */
    protected function isGiftcardPushForOrder($response, Order $order): bool
    {
        if (!BuckarooPaymentStatus::isGiftcardReference((string) $response->getReferenceId())) {
            return false;
        }

        return (new BuckarooGroupTransactionService())->hasTransaction(
            (int) $order->id_cart,
            (string) $response->transactions
        );
    }

    /**
     * @param array{0:string,1:int,2:string} $claim
     */
    protected function completeReply(array $claim): void
    {
        $this->pushClaims()->complete($claim[0], $claim[1], $claim[2]);
    }

    /**
     * @param array{0:string,1:int,2:string} $claim
     */
    protected function releaseReply(array $claim): void
    {
        $this->pushClaims()->release($claim[0], $claim[1], $claim[2]);
    }

    private function pushClaims(): PushClaimRepository
    {
        if ($this->pushClaims === null) {
            $this->pushClaims = new PushClaimRepository();
        }

        return $this->pushClaims;
    }

    protected function markOrderPaidAfterSuccessfulReturn(int $orderId, $response = null): bool
    {
        // A pending return (790-793) leaves the order pending; the push sets the final state.
        if ($response === null || !method_exists($response, 'isPaid') || !$response->isPaid()) {
            return false;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || !$this->replyMatchesOrderUnderLock($response, $order)) {
            return false;
        }

        $this->prepareOrderPaymentsBeforePaidStatus($orderId, $response);

        $newStatus = (int) Buckaroo3::resolveStatusCode(BuckarooAbstract::BUCKAROO_SUCCESS, $orderId);
        // BTI-1718: this reply passed the currency and amount check; once it marks the order
        // paid, the amount difference of its attempt is cleared under the same order lock.
        $updated = $this->updatePendingOrderStatus(
            $orderId,
            $newStatus,
            false,
            OrderStateTransition::CHANNEL_RETURN,
            $this->replyClaim($response, PushClaimRepository::TYPE_PAYMENT),
            true,
            true,
            $this->findPaymentAttempt($response)
        );

        if (!$updated) {
            $this->finalizeOrderPaymentsAfterStatusChange($orderId);
        }

        return $updated;
    }

    /**
     * An earlier paid reply of the attempt did not match the order total (BTI-1718); a later
     * paid reply passed the currency and amount check and marked the order paid. Clear the
     * difference, so later pushes of the attempt (refund, chargeback) are handled again.
     * Called under the order lock, only after the reply marked the order paid.
     *
     * @param array<string, mixed>|null $attempt
     */
    protected function clearAttemptAmountMismatch(?array $attempt, int $orderId): void
    {
        if ($attempt === null || $orderId <= 0) {
            return;
        }

        $attempts = new RawPaymentAttemptRepository();
        // Re-read the row: the one the caller loaded may predate the order.
        $current = $attempts->findById((int) $attempt['id_bk_payment_attempt']);
        if ($current === null
            || (int) $current['id_order'] !== $orderId
            || !RawPaymentAttemptRepository::hasAmountMismatch($current)
        ) {
            return;
        }

        $attempts->clearAmountMismatch((int) $current['id_bk_payment_attempt']);
    }

    /**
     * Unset all giftcard partial-payment session cookies.
     */
    protected function clearGiftcardCookies(): void
    {
        unset($this->context->cookie->buckaroo_giftcard_group_tx);
        unset($this->context->cookie->buckaroo_giftcard_remainder);
        unset($this->context->cookie->buckaroo_giftcard_applied);
        unset($this->context->cookie->buckaroo_giftcard_tx_key);
        unset($this->context->cookie->buckaroo_giftcard_card_code);
        unset($this->context->cookie->buckaroo_giftcard_cart_id);
        $this->context->cookie->write();
    }

    /**
     * The payment attempt a push or return refers to (order created only after payment), or null
     * for a payment that started with the order (its invoice carries the order reference).
     *
     * @return array<string, mixed>|null
     */
    protected function findPaymentAttempt($response): ?array
    {
        if (!is_object($response) || !method_exists($response, 'getReferenceId') || !method_exists($response, 'getCartId')) {
            return null;
        }

        $reference = (string) $response->getReferenceId();
        if (!RawPaymentAttemptRepository::isAttemptReference($reference)) {
            return null;
        }

        return (new RawPaymentAttemptRepository())->findByInvoice($reference, (int) $response->getCartId());
    }

    /**
     * Create the order for a paid attempt, or find the one another request created.
     *
     * @param array<string, mixed> $attempt
     *
     * @return array{id_order:int,created:bool,amount_matches:bool,duplicate:bool}|null
     */
    protected function createOrderForAttempt(array $attempt, float $paidAmount, string $transactionKey): ?array
    {
        if (!$this->module instanceof PaymentModule) {
            return null;
        }

        $service = new OrderAfterPaymentService($this->module, $this->context);
        $result = $service->createOrder($attempt, $paidAmount, $transactionKey);

        if ($result === null && isset($this->logger)) {
            $this->logger->logError('Order after payment: ' . $service->getLastError(), [
                'attempt' => (string) $attempt['reference'],
                'transaction' => $transactionKey,
            ]);
        }

        return $result;
    }

    /**
     * Whether a push may change the order to $newStatus (BTI-1720 transition table), and,
     * for a paid push, whether it carries the currency and amount of the order (BTI-1718).
     * Called under the order lock.
     */
    protected function pushMayChangeOrder(Order $order, int $newStatus, $response): bool
    {
        if (!OrderStateTransition::fromConfiguration()->allowsPaymentUpdate(
            (int) $order->getCurrentState(),
            $newStatus,
            $response->isPaid(),
            OrderStateTransition::CHANNEL_PUSH
        )) {
            return false;
        }

        return !$response->isPaid() || $this->replyMatchesOrder($response, $order);
    }

    /**
     * replyMatchesOrder() for a caller that does not hold the order lock. Under the lock the
     * push and the customer return of one reply leave a single note. False when another
     * request keeps the order locked: the order is then left to the push.
     */
    protected function replyMatchesOrderUnderLock($response, Order $order): bool
    {
        $lock = new OrderStateLock();
        if (!$lock->acquire((int) $order->id)) {
            return false;
        }

        try {
            return $this->replyMatchesOrder($response, $order);
        } finally {
            $lock->release((int) $order->id);
        }
    }

    /**
     * Whether a paid reply carries the currency and amount the order expects (BTI-1718).
     * When it does not, the reply must not book a payment or change the order state:
     * this logs it and leaves a private note on the order for the merchant. The caller
     * holds the order lock (see replyMatchesOrderUnderLock()).
     */
    protected function replyMatchesOrder($response, Order $order): bool
    {
        $result = PaidAmountCheck::payment(
            $this->replyCurrency($response),
            $this->getReplyAmount($response),
            $this->orderCurrencyIso($order),
            $this->expectedOrderTotals($order),
            $this->paidByOtherGiftcards($order, (string) ($response->transactions ?? ''))
        );

        return $this->acceptReply($result, $response, $order);
    }

    /**
     * Whether a paid part of a group transaction (giftcard checkout) may be applied (BTI-1718):
     * a giftcard part must carry the amount and currency stored when it was applied, any
     * other part may pay at most what is still open on the order. Checked before the part
     * confirms its giftcard row or is booked.
     */
    protected function partialPaymentMatches($response, int $orderId): bool
    {
        $transactionKey = (string) ($response->transactions ?? '');
        $order = $orderId > 0 ? new Order($orderId) : null;
        if ($order !== null && !Validate::isLoadedObject($order)) {
            $order = null;
        }

        $row = (new BuckarooGroupTransactionService())->findByTransactionKey($transactionKey);
        if ($row !== null) {
            $storedCurrency = trim((string) ($row['currency'] ?? ''));
            if ($storedCurrency === '' && $order !== null) {
                $storedCurrency = $this->orderCurrencyIso($order);
            }
            $result = PaidAmountCheck::giftcardPart(
                $this->replyCurrency($response),
                $this->getReplyAmount($response),
                $storedCurrency,
                (float) ($row['amount'] ?? 0),
                $order !== null ? $this->orderCurrencyIso($order) : null,
                !BuckarooPaymentStatus::isPaid($row['status'] ?? 0)
            );
        } elseif ($order !== null) {
            $result = PaidAmountCheck::partialPayment(
                $this->replyCurrency($response),
                $this->getReplyAmount($response),
                $this->orderCurrencyIso($order),
                max($this->expectedOrderTotals($order)) - $this->paidByOtherTransactions($order, $transactionKey)
            );
        } else {
            // No giftcard row and no order: the part is neither confirmed nor booked here.
            return true;
        }

        if ($result === PaidAmountCheck::MATCH || $order === null) {
            return $this->acceptReply($result, $response, $order);
        }

        // The note is written under the order lock, like the other replies of this order.
        $lock = new OrderStateLock();
        if (!$lock->acquire((int) $order->id)) {
            return false;
        }

        try {
            return $this->acceptReply($result, $response, $order);
        } finally {
            $lock->release((int) $order->id);
        }
    }

    /**
     * @param string $result a PaidAmountCheck result
     */
    private function acceptReply(string $result, $response, ?Order $order): bool
    {
        if ($result === PaidAmountCheck::MATCH) {
            return true;
        }

        $transactionKey = (string) ($response->transactions ?? '');
        if (isset($this->logger)) {
            $this->logger->logError('Paid reply does not match the order; payment not applied', [
                'order' => $order !== null ? (int) $order->id : 0,
                'transaction' => $transactionKey,
                'mismatch' => $result,
            ]);
        }

        if ($order === null) {
            return false;
        }

        $note = sprintf(
            'Buckaroo payment (transaction key %s) of %s %s was not applied: its %s does not match the order. Check the transaction in the Buckaroo Plaza.',
            $transactionKey,
            number_format($this->getReplyAmount($response), 2, '.', ''),
            (string) $this->replyCurrency($response),
            $result === PaidAmountCheck::CURRENCY_MISMATCH ? 'currency' : 'amount'
        );

        (new OrderNote())->addOnce($order, $note);

        return false;
    }

    private function replyCurrency($response): ?string
    {
        return is_scalar($response->currency ?? null) ? (string) $response->currency : null;
    }

    private function orderCurrencyIso(Order $order): string
    {
        return (string) (new Currency((int) $order->id_currency))->iso_code;
    }

    /**
     * The amounts requested from Buckaroo for the order (BTI-1718).
     *
     * Without a payment fee that is the cart total: the total of the orders PrestaShop made
     * from the cart (several under one reference when it splits the cart over carriers).
     * Each request with a fee put the cart total plus that fee on this order (see
     * Checkout::updateOrderTotals()); a request without a fee left a 0.00 fee row.
     * Every one of those requests may still be paid. An order without fee rows predates
     * them (or was split over carriers without a fee): its orders' total was requested.
     *
     * @return float[]
     */
    private function expectedOrderTotals(Order $order): array
    {
        $fees = (new RawBuckarooFeeRepository())->getFeesByOrderId((int) $order->id);
        if ($fees === []) {
            return [$this->referenceTotal($order)];
        }

        // The cart total: this order's total less the newest fee that changed it (the first
        // row with a fee, as getFeeByOrderId() picks it), or the total of the cart's orders
        // when no request carried a fee.
        $appliedFee = null;
        foreach ($fees as $fee) {
            if ((float) ($fee['buckaroo_fee_tax_incl'] ?? 0) > 0) {
                $appliedFee = (float) $fee['buckaroo_fee_tax_incl'];
                break;
            }
        }
        $cartTotal = $appliedFee !== null
            ? (float) $order->total_paid - $appliedFee
            : $this->referenceTotal($order);

        $totals = [];
        foreach ($fees as $fee) {
            $totals[] = round($cartTotal + (float) ($fee['buckaroo_fee_tax_incl'] ?? 0), 2);
        }

        return array_values(array_unique($totals));
    }

    private function referenceTotal(Order $order): float
    {
        $total = 0.0;
        $orders = 0;
        foreach (Order::getByReference($order->reference) as $sibling) {
            if (!$sibling instanceof Order || (int) $sibling->id_cart !== (int) $order->id_cart) {
                continue;
            }
            $total += (float) $sibling->total_paid;
            ++$orders;
        }

        return $orders > 0 ? $total : (float) $order->total_paid;
    }

    /**
     * What other transactions paid on the order in its currency: booked payments with a
     * transaction key, and confirmed giftcards that are not booked yet.
     */
    private function paidByOtherTransactions(Order $order, string $transactionKey): float
    {
        $paid = 0.0;
        $booked = [];
        $payments = OrderPayment::getByOrderReference($order->reference);
        if (is_array($payments)) {
            foreach ($payments as $payment) {
                $key = (string) $payment->transaction_id;
                if ($key === '' || $key === $transactionKey || !$this->isInOrderCurrency($payment, $order)) {
                    continue;
                }
                $booked[$key] = true;
                $paid += (float) $payment->amount;
            }
        }

        foreach ((new BuckarooGroupTransactionService())->getGroupTransactionItems((int) $order->id_cart) as $row) {
            $key = (string) ($row['transaction_key'] ?? '');
            if ($key === $transactionKey || isset($booked[$key])) {
                continue;
            }
            $paid += (float) ($row['amount'] ?? 0) - (float) ($row['refunded_amount'] ?? 0);
        }

        return round($paid, 2);
    }

    /**
     * Net amount the giftcards of this checkout paid, other than the given transaction.
     */
    private function paidByOtherGiftcards(Order $order, string $transactionKey): float
    {
        if ((int) $order->id_cart <= 0) {
            return 0.0;
        }

        $paid = 0.0;
        foreach ((new BuckarooGroupTransactionService())->getGroupTransactionItems((int) $order->id_cart) as $row) {
            if ($transactionKey !== '' && (string) ($row['transaction_key'] ?? '') === $transactionKey) {
                continue;
            }
            $paid += (float) ($row['amount'] ?? 0) - (float) ($row['refunded_amount'] ?? 0);
        }

        return round($paid, 2);
    }

    /**
     * Paid amount of a push or return (brq_amount, URL encoded in returns).
     */
    protected function getReplyAmount($response): float
    {
        return (float) urldecode((string) ($response->amount ?? 0));
    }

    /**
     * A signed refund push: recorded once per refund transaction and status (BTI-1720).
     * Refund pushes arrive at the push controller; refunds started before 5.5.0 still
     * send them to the customer return, which hands them over here.
     */
    protected function handleRefundPush(?Order $order, $response): void
    {
        $claim = $this->replyClaim($response, PushClaimRepository::TYPE_REFUND);
        try {
            $claimState = $this->claimReply($claim);
        } catch (Throwable $th) {
            if (!RetryablePushFailure::matches($th)) {
                throw $th;
            }
            // Also on the customer return: answer the push, never redirect it.
            header('HTTP/1.1 503 Service Unavailable');
            $this->logger->logError('Refund push could not be claimed; Buckaroo sends it again', $th);

            return;
        }
        if ($claimState !== PushClaimRepository::CLAIMED) {
            $this->answerUnclaimedPush($claimState, 'Refund push');

            return;
        }

        if (!$order instanceof Order) {
            // A refund of an order this shop does not have; sending it again changes nothing.
            $this->logger->logError('Refund push: no order for this refund', ['transaction' => $response->transactions]);
            $this->completeReply($claim);
            echo 'OK';

            return;
        }

        try {
            $this->processRefundPush($order, $response);
        } catch (Throwable $th) {
            if (RetryablePushFailure::matches($th)) {
                // Busy or not stored: let Buckaroo send the push again.
                $this->releaseReply($claim);
                header('HTTP/1.1 503 Service Unavailable');
                $this->logger->logError('Refund push failed; Buckaroo sends it again', $th);

                return;
            }

            // An invalid refund push fails the same way every time: log it and acknowledge it.
            $this->logger->logError('Refund push could not be processed', $th);
            $this->completeReply($claim);
            echo 'OK';

            return;
        }
        $this->completeReply($claim);
        echo 'OK';
    }

    /**
     * A push this request did not claim: processed before (200, Buckaroo stops sending it),
     * or being processed by another request (503, Buckaroo sends it again later).
     */
    protected function answerUnclaimedPush(string $claimState, string $label): void
    {
        if ($claimState === PushClaimRepository::IN_PROGRESS) {
            header('HTTP/1.1 503 Service Unavailable');
            $this->logger->logInfo($label . ' is being processed by another request');
            echo 'Push is being processed';

            return;
        }

        $this->logger->logInfo($label . ' already processed');
        echo 'OK';
    }

    private function processRefundPush(Order $order, $response): void
    {
        if ($this->hasService('buckaroo.refund.push.handler')) {
            // Preferred path: use the Symfony service so refunds are tracked
            $refundPushHandler = $this->getService('buckaroo.refund.push.handler');
            $refundPushHandler->handle($response->getPushPayload());

            if ($this->hasService('buckaroo.refund.order.message')) {
                $messageRepo = $this->getService('buckaroo.refund.order.message');
                $messageRepo->add(
                    $order,
                    'Buckaroo refund message (' . $response->transactions . '): ' . $response->statusmessage
                );
            }

            return;
        }

        // Fallback path: container service not available (common on some PS9 setups).
        $this->logger->logWarn('Refund push handler service not available, applying simple refund fallback');

        $amountCredit = (float) $response->amount_credit;
        $refundKey = (string) $response->transactions;
        $plan = RefundPushFallback::fromConfiguration()->plan(
            BuckarooPaymentStatus::isPaid($response->getStatusCodeValue()),
            $amountCredit,
            (float) $order->total_paid,
            (int) $order->getCurrentState(),
            (bool) Configuration::get(RefundSettings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT)
        );

        if ($plan['state'] > 0) {
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->date_add = date('Y-m-d H:i:s');
            $history->date_upd = date('Y-m-d H:i:s');
            $history->changeIdOrderState($plan['state'], (int) $order->id);
            $history->addWithemail(false);
        }

        $method = (string) $response->getPushValue('brq_transaction_method');
        if ($plan['book_payment'] && $method !== '') {
            // The back-office refund response may have booked it already.
            (new RefundPaymentService())->bookRefundOnce($order, $refundKey, $method, -1 * $amountCredit);
        }

        $message = new Message();
        $message->id_order = (int) $order->id;
        $message->message = sprintf(
            'Buckaroo refund (fallback) of %s received, status %d. Transaction key: %s. Message: %s',
            $amountCredit,
            $response->getStatusCodeValue(),
            $refundKey,
            (string) $response->statusmessage
        );
        $message->add();
    }
}
