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
        $this->logger->logDebug('Parse response', $response);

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

            if ($response->brq_relatedtransaction_partialpayment != null) {
                $this->logger->logInfo('PUSH', 'Partial payment PUSH received ' . $response->status);

                // Confirm the gift card group-transaction row in the DB regardless of whether
                // the order exists yet (the push may arrive before validateOrder completes).
                $groupTransactionService = new BuckarooGroupTransactionService();
                $groupTransactionService->updateGroupTransactionStatus(
                    (string) $response->transactions,
                    $response->getStatusCodeValue()
                );

                if ($id_order && $response->isPaid()) {
                    $this->recordPushPayment((int) $id_order, $response);
                    $this->removeRedundantInvoicePayments((int) $id_order);

                    $order = new Order($id_order);

                    if ($order->id_cart) {
                        $groupTransactionService->linkOrderToCart((int) $order->id_cart, (int) $order->id);
                    }

                    $message = new Message();
                    $message->id_order = $id_order;
                    $message->message = 'Buckaroo partial payment message (' . $response->transactions . '): ' . $response->statusmessage;
                    $message->add();

                    if ($this->completeOrderIfFullyPaid((int) $id_order, $response)) {
                        $this->logger->logInfo('Partial payment complete: order marked as paid', 'Order ID: ' . $id_order);
                    }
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

            $pending = Configuration::get('BUCKAROO_ORDER_STATE_DEFAULT');
            $canceled = Configuration::get('BUCKAROO_ORDER_STATE_FAILED');
            $error = Configuration::get('PS_OS_ERROR');
            $outofstock_unpaid = Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');

            if ($new_status_code != $order->getCurrentState()
                && ($pending == $order->getCurrentState() || $canceled == $order->getCurrentState()
                    || $error == $order->getCurrentState() || $outofstock_unpaid == $order->getCurrentState())
            ) {
                $this->logger->logInfo('Update order status');
                if ($response->isPaid()) {
                    $this->bookPendingKeyPayment($order, $response);
                }
                $history = new OrderHistory();
                $history->id_order = $id_order;
                $history->date_add = date('Y-m-d H:i:s');
                $history->date_upd = date('Y-m-d H:i:s');
                $history->changeIdOrderState($new_status_code, $id_order, true);
                $history->addWithemail(false);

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
            $this->logger->logDebug('Invalid payment response', $response);
            echo 'Payment response not valid';
            exit;
        }

        $buckarooFee = $this->buckarooFeeRepository->getFeeByOrderId($order->id);

        if ($buckarooFee && (isset($payments, $payment) && $payment->payment_method != 'Group transaction')) {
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
        }

        $message = new Message();
        $message->id_order = (int) $order->id;
        $message->message = ($actionCode === 'cancelreservation'
            ? 'Buckaroo reservation cancelled. '
            : 'Buckaroo reservation extended. ') . (string) $response->statusmessage;
        $message->add();

        return true;
    }

    private function handleRefundPush(?Order $order, $response): void
    {
        try {
            if ($this->hasService('buckaroo.refund.push.handler')) {
                // Preferred path: use the Symfony service so refunds are tracked
                $refundPushHandler = $this->getService('buckaroo.refund.push.handler');
                $refundPushHandler->handle($response->getPushPayload());

                if ($order instanceof Order && $this->hasService('buckaroo.refund.order.message')) {
                    $messageRepo = $this->getService('buckaroo.refund.order.message');
                    $messageRepo->add(
                        $order,
                        'Buckaroo refund message (' . $response->transactions . '): ' . $response->statusmessage
                    );
                }

                return;
            }

            // Fallback path: container service not available (common on some PS9 setups).
            // We still want the order in PrestaShop to reflect the refund, even if we
            // cannot use the full refund tracking stack.
            $this->logger->logWarn('Refund push handler service not available, applying simple refund fallback');

            if (!$order instanceof Order) {
                $this->logger->logError('Refund push fallback: unable to resolve Order instance');

                return;
            }

            $amountCredit = (float) $response->getPushValue('brq_amount_credit');
            if ($amountCredit <= 0) {
                $this->logger->logError('Refund push fallback: invalid or missing brq_amount_credit');

                return;
            }

            // Decide full vs partial based only on this refund amount vs order total
            $totalPaid = (float) $order->total_paid;
            $epsilon = 0.005;

            $statusRefunded = (int) Configuration::get('PS_OS_REFUND');
            $statusPartialRefunded = (int) Configuration::get('PS_CHECKOUT_STATE_PARTIALLY_REFUNDED');

            if ($statusRefunded <= 0 && $statusPartialRefunded <= 0) {
                $this->logger->logError('Refund push fallback: no refund order states configured (PS_OS_REFUND / PS_CHECKOUT_STATE_PARTIALLY_REFUNDED)');

                return;
            }

            $targetStatus = 0;
            if ($totalPaid > 0 && abs($amountCredit - $totalPaid) <= $epsilon && $statusRefunded > 0) {
                $targetStatus = $statusRefunded;
            } elseif ($statusPartialRefunded > 0) {
                $targetStatus = $statusPartialRefunded;
            }

            if ($targetStatus > 0) {
                $history = new OrderHistory();
                $history->id_order = (int) $order->id;
                $history->date_add = date('Y-m-d H:i:s');
                $history->date_upd = date('Y-m-d H:i:s');
                $history->changeIdOrderState($targetStatus, (int) $order->id);
                $history->addWithemail(false);
            }

            // Optionally create a negative payment when configured
            if (Configuration::get(Buckaroo\PrestaShop\Src\Refund\Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT)) {
                $refundKey = (string) $response->getPushValue('brq_transactions');
                $method = (string) $response->getPushValue('brq_transaction_method');

                if ($refundKey !== '' && $method !== '') {
                    $payment = new OrderPayment();
                    $payment->order_reference = $order->reference;
                    $payment->id_currency = $order->id_currency;
                    $payment->transaction_id = $refundKey;
                    $payment->amount = -1 * $amountCredit;
                    $payment->payment_method = $method;
                    $payment->save();
                }
            }

            // Add a basic order message so there is some audit trail
            if ($order instanceof Order) {
                $message = new Message();
                $message->id_order = (int) $order->id;
                $message->message = sprintf(
                    'Buckaroo refund (fallback) of %s received. Transaction key: %s. Message: %s',
                    $amountCredit,
                    (string) $response->transactions,
                    (string) $response->statusmessage
                );
                $message->add();
            }
        } catch (Throwable $th) {
            $this->logger->logError('Refund push fallback failed', (string) $th);
        }
    }
}
