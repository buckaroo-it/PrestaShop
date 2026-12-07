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

use Buckaroo\PrestaShop\Src\Push\CreditReply;
use Buckaroo\PrestaShop\Src\Push\OrderStateLock;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Refund\KlarnaTransactionKey;
use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentStatus;

include_once __DIR__ . '/../../api/paymentmethods/responsefactory.php';
include_once __DIR__ . '/../../api/corelogger.php';
include_once __DIR__ . '/common.php';

if (!defined('_PS_VERSION_')) {
    exit;
}

class Buckaroo3ReturnModuleFrontController extends BuckarooCommonController
{
    public $ssl = true;
    protected $logger;
    private RawBuckarooFeeRepository $buckarooFeeRepository;

    public function __construct()
    {
        parent::__construct();
        $this->logger = new CoreLogger('return');
        $this->buckarooFeeRepository = $this->resolveBuckarooFeeRepository();
    }

    private function resolveBuckarooFeeRepository(): RawBuckarooFeeRepository
    {
        if ($this->hasService('buckaroo.repository.raw_buckaroo_fee')) {
            return $this->getService('buckaroo.repository.raw_buckaroo_fee');
        }

        return new RawBuckarooFeeRepository();
    }

    /**
     * @see FrontController::initContent()
     */
    public function initContent()
    {
        $this->logger->logDebug("\n\n\n\n***************** Return start ***********************");

        parent::initContent();

        $statuses = [];
        $tmp = OrderState::getOrderStates(1);
        foreach ($tmp as $stat) {
            $statuses[$stat['id_order_state']] = $stat['name'];
        }

        $response = ResponseFactory::getResponse();
        $this->logger->logDebug('Parse response', [
            'invoice' => $response->invoicenumber,
            'statuscode' => $response->statuscode,
            'transaction' => $response->transactions,
        ]);

        if ($response->isValid()) {
            $this->logger->logDebug('Response valid');

            // An iDIN verification has no order; store the result and stop here.
            if ($response instanceof IdinResponse) {
                $stored = $response->storeCustomerVerification();
                $this->logger->logInfo('iDIN push handled', ['stored' => $stored]);
                echo $stored ? 'OK' : 'iDIN result not stored';
                exit;
            }
            if (!empty($response->payment_method)
                && ($response->payment_method == 'paypal')
                && !empty($response->statuscode)
                && ($response->statuscode == BuckarooAbstract::BUCKAROO_STATUSCODE_PENDING_PROCESSING)
            ) {
                $response->statuscode = BuckarooAbstract::BUCKAROO_STATUSCODE_CANCELLED_BY_USER;
                $response->status = BuckarooAbstract::BUCKAROO_CANCELED;
            }

            $actionCode = Tools::strtolower((string) $response->getPushValue('brq_actioncode'));
            if (in_array($actionCode, ['cancelreservation', 'extendreservation'], true)
                && $this->handleReservationPush($response, $actionCode)
            ) {
                exit;
            }

            $id_order = Order::getIdByCartId($response->getCartId());
            $orders = Order::getByReference($response->getReferenceId());
            $references = [];
            foreach ($orders as $order) {
                $row = get_object_vars($order);
                $references[] = $row['reference'];
            }

            $this->logger->logDebug('Get order by cart id', 'Order ID: ' . $id_order);

            if ($response->brq_relatedtransaction_refund != null) {
                $order = $id_order ? new Order($id_order) : null;
                $this->handleRefundPush($order, $response);
                exit;
            }

            // Any other credit (chargeback, reversal) never marks an order paid (BTI-1720).
            if (CreditReply::matches(null, $response->amount_credit)) {
                $this->logger->logInfo('Credit push; order state left unchanged', [
                    'transaction' => $response->transactions,
                    'statuscode' => $response->getStatusCodeValue(),
                ]);
                echo 'OK';
                exit;
            }

            if ($response->brq_relatedtransaction_partialpayment != null) {
                $this->logger->logInfo('PUSH', 'Partial payment PUSH received ' . $response->status);

                // BTI-1718: a paid part confirms its giftcard and is booked only for its currency and amount.
                if ($response->isPaid() && !$this->partialPaymentMatches($response, (int) $id_order)) {
                    echo 'OK';
                    exit;
                }

                // Confirm the gift card group-transaction row in the DB regardless of whether
                // the order exists yet (the push may arrive before validateOrder completes).
                $groupTransactionService = new BuckarooGroupTransactionService();
                if ($response->isPaid()) {
                    // A pending giftcard may have covered less than requested: count what was paid.
                    $groupTransactionService->confirmPendingAmount(
                        (string) $response->transactions,
                        $this->getReplyAmount($response)
                    );
                }
                $groupTransactionService->updateGroupTransactionStatus(
                    (string) $response->transactions,
                    $response->getStatusCodeValue()
                );

                if ($id_order && $response->isPaid()) {
                    // A repeated partial payment push is booked once.
                    $claim = $this->replyClaim($response, PushClaimRepository::TYPE_PARTIAL_PAYMENT);
                    $claimState = $this->claimReply($claim);
                    if ($claimState !== PushClaimRepository::CLAIMED) {
                        $this->answerUnclaimedPush($claimState, 'Partial payment push');
                        exit;
                    }

                    try {
                        $this->recordPushPayment((int) $id_order, $response);
                        $this->removeRedundantInvoicePayments((int) $id_order);

                        $order = new Order($id_order);

                        if ($order->id_cart) {
                            $groupTransactionService->linkOrderToCart((int) $order->id_cart, (int) $order->id);
                        }

                        // The paid state is claimed like the customer return of the same payment claims it.
                        if ($this->completeOrderIfFullyPaid(
                            (int) $id_order,
                            $response,
                            OrderStateTransition::CHANNEL_PUSH,
                            $this->replyClaim($response, PushClaimRepository::TYPE_PAYMENT)
                        )) {
                            $this->logger->logInfo('Partial payment complete: order marked as paid', 'Order ID: ' . $id_order);
                        }

                        // Last, so a push that is sent again after a 503 adds no second message.
                        $message = new Message();
                        $message->id_order = $id_order;
                        $message->message = 'Buckaroo partial payment message (' . $response->transactions . '): ' . $response->statusmessage;
                        $message->add();
                    } catch (PushInProgressException $e) {
                        // The customer return is marking the order paid; Buckaroo sends this push again.
                        $this->releaseReply($claim);
                        $this->answerUnclaimedPush(PushClaimRepository::IN_PROGRESS, 'Partial payment push');
                        exit;
                    } catch (Throwable $e) {
                        $this->releaseReply($claim);
                        throw $e;
                    }
                    $this->completeReply($claim);
                }
                exit;
            }

            $attempt = $this->findPaymentAttempt($response);
            if ($attempt !== null) {
                $id_order = $this->handleAttemptPush($attempt, $response, (int) $id_order);
            }

            if (!$id_order) {
                header('HTTP/1.1 503 Service Unavailable');
                echo 'Order does not exist';
                $this->logger->logError('PUSH', 'Order does not exist');
                exit;
            }
            $this->logger->logDebug('Update the order', 'Order ID: ' . $id_order);

            $new_status_code = (int) Buckaroo3::resolveStatusCode($response->status, $id_order);
            $order = new Order($id_order);

            if (KlarnaTransactionKey::isCapturePush($response)) {
                KlarnaTransactionKey::storeCaptureKey($order, (string) $response->transactions);
            }

            // Validate that the resolved order state actually exists in this shop.
            if (!$this->isValidOrderStateId($new_status_code)) {
                $this->logger->logError(
                    sprintf(
                        'Resolved order state id %d is invalid for order %d; status change skipped',
                        $new_status_code,
                        $id_order
                    )
                );
                $new_status_code = (int) $order->getCurrentState();
            }

            if (!in_array($order->reference, $references)
                && !$this->isGiftcardPushForOrder($response, $order)
                && !($attempt !== null && (int) $attempt['id_cart'] === (int) $order->id_cart)
            ) {
                header('HTTP/1.1 503 Service Unavailable');
                $this->logger->logError('Order not in reference ' . $order->reference);
                echo 'Order not in reference: ' . $order->reference;
                exit;
            }

            $this->logger->logInfo(
                'Old order status code: ' . $order->getCurrentState() . '; new order status code: ' . $new_status_code
            );

            // BTI-1720: under the order lock, the transition table decides on the current
            // state whether this push may change the order, and the claim makes sure a
            // repeated push (or the customer return of the same payment) changes it once.
            $orderLock = new OrderStateLock();
            if (!$orderLock->acquire((int) $id_order)) {
                $this->answerUnclaimedPush(PushClaimRepository::IN_PROGRESS, 'Push');
                exit;
            }

            $claim = $this->replyClaim($response, PushClaimRepository::TYPE_PAYMENT);
            $claimState = null;
            try {
                $this->clearOrderCache((int) $id_order);
                $order = new Order($id_order);
                // BTI-1718: a paid push changes the order only for its currency and amount.
                if ($this->pushMayChangeOrder($order, $new_status_code, $response)) {
                    $claimState = $this->claimReply($claim);
                }

                if ($claimState === PushClaimRepository::CLAIMED) {
                    $this->logger->logInfo('Update order status');
                    try {
                        if ($response->isPaid()) {
                            $this->bookPendingKeyPayment($order, $response);
                        }
                        $history = new OrderHistory();
                        $history->id_order = $id_order;
                        $history->date_add = date('Y-m-d H:i:s');
                        $history->date_upd = date('Y-m-d H:i:s');
                        $history->changeIdOrderState($new_status_code, $id_order, true);
                        $history->addWithemail(false);
                    } catch (Throwable $e) {
                        $this->releaseReply($claim);
                        throw $e;
                    }
                    $this->completeReply($claim);
                }
            } finally {
                $orderLock->release((int) $id_order);
            }

            if ($claimState === PushClaimRepository::IN_PROGRESS) {
                // Another request is changing this order; Buckaroo sends the push again.
                $this->answerUnclaimedPush($claimState, 'Push');
                exit;
            }

            if ($claimState === PushClaimRepository::CLAIMED) {
                $payments = OrderPayment::getByOrderReference($order->reference);
                foreach ($payments as $payment) {
                    if ($payment->payment_method == 'Group transaction') {
                        $payment->amount = 0;
                        $payment->update();
                    }
                    if ($payment->amount == $response->amount
                        && $payment->transaction_id == ''
                        && !$this->isGroupTransactionResponse($response)
                    ) {
                        $payment->transaction_id = $response->transactions;
                        $payment->payment_method = Tools::strtolower((string) $response->payment_method);
                        $payment->update();
                    }
                }
            } else {
                $this->logger->logDebug('Order status not updated');
            }

            $statusCodeName = $new_status_code;
            if (!empty($statuses[$new_status_code])) {
                $statusCodeName = $statuses[$new_status_code];
            }

            $message = new Message();
            $message->id_order = $id_order;
            $message->message = 'Push message received. Buckaroo status: ' . $statusCodeName . '. Transaction key: ' . $response->transactions;
            $message->add();

            if ($response->statusmessage) {
                $message = new Message();
                $message->id_order = $id_order;
                $message->message = 'Buckaroo message: ' . $response->statusmessage;
                $message->add();
            }
        } else {
            header('HTTP/1.1 503 Service Unavailable');
            $this->logger->logError('Payment response not valid', [
                'invoice' => $response->invoicenumber,
                'statuscode' => $response->statuscode,
            ]);
            echo 'Payment response not valid';
            exit;
        }

        $buckarooFee = $this->buckarooFeeRepository->getFeeByOrderId($order->id);

        // Only a paid push this request applied (pushMayChangeOrder() checked its currency and
        // amount) may set the amount of the order payment.
        if ($buckarooFee
            && $claimState === PushClaimRepository::CLAIMED
            && $response->isPaid()
            && (isset($payments, $payment) && $payment->payment_method != 'Group transaction')
        ) {
            $jj = 0;
            foreach ($payments as $payment) {
                if ($jj > 0) {
                    continue;
                }
                if ($payment->amount != $response->amount && $payment->transaction_id == '') {
                    $payment->amount = $response->amount;
                    $payment->transaction_id = $response->transactions;
                    $payment->update();
                    ++$jj;
                }
            }
        }

        exit;
    }

    /**
     * Push for a payment that creates the order only after payment.
     *
     * A paid push creates the order (or finds the one the customer return created) and
     * returns its id, so the normal push handling marks it paid. Every other push only
     * updates the attempt and ends the request, unless the attempt created the order.
     *
     * @param array<string, mixed> $attempt
     *
     * @return int the order to continue with
     */
    private function handleAttemptPush(array $attempt, $response, int $orderId): int
    {
        $attempts = new RawPaymentAttemptRepository();
        $attemptId = (int) $attempt['id_bk_payment_attempt'];
        $transactionKey = (string) $response->transactions;

        if ($response->isPaid()) {
            $result = $this->createOrderForAttempt($attempt, $this->getReplyAmount($response), $transactionKey);
            if ($result === null) {
                // Buckaroo repeats the push, so the order is created on a later try.
                header('HTTP/1.1 503 Service Unavailable');
                echo 'Order could not be created';
                exit;
            }

            if ($result['duplicate'] || !$result['amount_matches']) {
                $this->logger->logError('Order after payment: order not marked paid', [
                    'order' => $result['id_order'],
                    'duplicate' => $result['duplicate'],
                    'amount_matches' => $result['amount_matches'],
                ]);
                echo 'OK';
                exit;
            }

            $this->logger->logInfo('Order after payment: order ' . $result['id_order'] . ($result['created'] ? ' created' : ' found'));

            return (int) $result['id_order'];
        }

        // A later push (refund, chargeback, ...) of the attempt that created the order.
        if ($orderId > 0 && (int) $attempt['id_order'] === $orderId) {
            if (RawPaymentAttemptRepository::hasAmountMismatch($attempt)) {
                echo 'OK';
                exit;
            }

            return $orderId;
        }

        // Not paid (yet): there is no order to change. Never touch an order another attempt created.
        if ($response->hasSucceeded()) {
            $attempts->markPending($attemptId, $transactionKey);
        } else {
            $attempts->markFailed($attemptId, $transactionKey);
        }
        $this->logger->logInfo('Order after payment: attempt ' . $attempt['reference'] . ' updated, status ' . $response->getStatusCodeValue());
        echo 'OK';
        exit;
    }

    /**
     * Check whether an order state id is valid and available in this shop.
     *
     * This is important on upgraded shops (including PS 9.x) where custom
     * states may have been removed or not migrated correctly.
     *
     * @param int $id_order_state
     *
     * @return bool
     */
    private function isValidOrderStateId($id_order_state)
    {
        $id_order_state = (int) $id_order_state;
        if ($id_order_state <= 0) {
            return false;
        }

        $state = new OrderState($id_order_state);

        return Validate::isLoadedObject($state);
    }

    /**
     * The request stores the key of a pending payment on a 0.00 OrderPayment.
     * Book the paid amount on it before the state change links it to the invoice.
     */
    private function bookPendingKeyPayment(Order $order, $response): void
    {
        $transactionKey = (string) $response->transactions;
        $amount = (float) urldecode((string) $response->amount);
        if ($transactionKey === '' || $amount <= 0) {
            return;
        }

        $payments = OrderPayment::getByOrderReference($order->reference);
        if (!is_array($payments)) {
            return;
        }

        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id === $transactionKey && (float) $payment->amount == 0.0) {
                $payment->amount = $amount;
                $payment->update();

                return;
            }
        }
    }

    /**
     * Giftcard invoices (gc_<time>_<cart>) are created before the order exists, so they
     * never carry the order reference. Accept them only for a transaction stored on that cart.
     */
    private function isGiftcardPushForOrder($response, Order $order): bool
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
     * Klarna cancel/extend pushes identify the order by the original reserve key.
     * Returns false when the order cannot be resolved, so the normal push path answers.
     */
    private function handleReservationPush($response, string $actionCode): bool
    {
        $reservationKey = (string) $response->getPushValue('brq_originalreservation_datarequest_key');
        if ($reservationKey === '') {
            return false;
        }

        $payments = new PrestaShopCollection('OrderPayment');
        $payments->where('transaction_id', '=', $reservationKey);
        /** @var OrderPayment|false $payment */
        $payment = $payments->getFirst();
        if (!$payment || !$payment->order_reference) {
            return false;
        }

        /** @var Order|false $order */
        $order = Order::getByReference($payment->order_reference)->getFirst();
        if (!$order) {
            return false;
        }

        if ($actionCode === 'cancelreservation'
            && (string) $response->statuscode === BuckarooAbstract::BUCKAROO_STATUSCODE_SUCCESS
        ) {
            $claim = [$reservationKey, (int) $response->statuscode, PushClaimRepository::TYPE_RESERVATION];
            $claimState = $this->claimReply($claim);
            if ($claimState !== PushClaimRepository::CLAIMED) {
                $this->answerUnclaimedPush($claimState, 'Reservation cancel push');

                return true;
            }

            try {
                $canceledState = (int) Buckaroo3::resolveStatusCode(BuckarooAbstract::BUCKAROO_CANCELED, (int) $order->id);
                if ((int) $order->getCurrentState() !== $canceledState) {
                    $history = new OrderHistory();
                    $history->id_order = (int) $order->id;
                    $history->changeIdOrderState($canceledState, (int) $order->id, true);
                    // First argument is $autodate: it must be true so date_add is filled in.
                    $history->addWithemail(true);
                }

                if ((float) $payment->amount != 0.0) {
                    $payment->amount = 0;
                    $payment->update();
                    $this->syncOrderTotalPaidReal((int) $order->id);
                }
            } catch (Throwable $e) {
                $this->releaseReply($claim);
                throw $e;
            }
            $this->completeReply($claim);
        }

        $message = new Message();
        $message->id_order = (int) $order->id;
        $message->message = ($actionCode === 'cancelreservation'
            ? 'Buckaroo reservation cancelled. '
            : 'Buckaroo reservation extended. ') . (string) $response->statusmessage;
        $message->add();

        return true;
    }
}
