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

namespace Buckaroo\PrestaShop\Src\Refund\Request\Response;

use Buckaroo\PrestaShop\Src\Entity\BkRefundRequest;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Refund\Payment\Service as PaymentService;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Src\Refund\StatusService;
use Buckaroo\PrestaShop\Src\Repository\RawRefundRequestRepository;
use Buckaroo\Transaction\Response\TransactionResponse;
use Doctrine\ORM\EntityManager;
use PrestaShop\PrestaShop\Core\Domain\Order\Exception\OrderException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Handler
{
    /**
     * @var EntityManager
     */
    private $entityManager;

    /**
     * @var PaymentService
     */
    private $paymentService;

    /**
     * @var StatusService
     */
    private $statusService;

    /**
     * @var RawRefundRequestRepository
     */
    private $refundRecords;

    /**
     * @var OrderStateTransition|null
     */
    private $transition;

    public function __construct(
        EntityManager $entityManager,
        PaymentService $paymentService,
        StatusService $statusService,
        ?RawRefundRequestRepository $refundRecords = null,
        ?OrderStateTransition $transition = null
    ) {
        $this->entityManager = $entityManager;
        $this->paymentService = $paymentService;
        $this->statusService = $statusService;
        $this->refundRecords = $refundRecords ?? new RawRefundRequestRepository();
        $this->transition = $transition;
    }

    public function parse(TransactionResponse $response, array $body, int $orderId)
    {
        $order = new \Order($orderId);
        $this->createRefundRequest($response, $body, $orderId);

        if (!$response->isSuccess()) {
            $message = '';
            if ($response->hasSomeError()) {
                $message = $response->getSomeError();
            }
            if (strlen($message) == 0) {
                $message = 'Cannot create refund, check Buckaroo plaza for details https://plaza.buckaroo.nl/Transaction/Transactions/Details?transactionKey=' . $this->getRefundKey($response); // phpcs: ignore Generic.Files.LineLength.TooLong
            }
            throw new OrderException($message);
        }

        // Same rule as the refund push: an order that was never paid keeps its state (BTI-1720).
        $transition = $this->transition ?? OrderStateTransition::fromConfiguration();
        if ($transition->allowsRefundUpdate((int) $order->getCurrentState())) {
            $this->statusService->setRefunded($order);
        }
        $this->createNegativePayment($order, $response);
    }

    private function createRefundRequest(TransactionResponse $response, array $body, int $orderId): void
    {
        $status = $response->isSuccess() ? BkRefundRequest::STATUS_SUCCESS : BkRefundRequest::STATUS_FAILED;
        $refundKey = $this->getRefundKey($response);

        // The refund push may have recorded this refund already; the key is unique (BTI-1720).
        $refundRequest = $this->findRecordedRefund($refundKey);
        if ($refundRequest !== null) {
            // A pending response never undoes the success the push recorded.
            if ($refundRequest->getStatus() !== BkRefundRequest::STATUS_SUCCESS) {
                $refundRequest->setStatus($status);
            }
            $refundRequest->setPayload($body);
            $this->entityManager->flush();

            return;
        }

        // Inserted without Doctrine: the push may insert the same key in the meantime.
        $inserted = $this->refundRecords->insertIfNew(
            $orderId,
            $this->getRefundedAmount($response),
            $status,
            $refundKey,
            $this->getPaymentKey($response),
            $body,
            ['response' => $response->toArray()]
        );
        if (!$inserted) {
            // The push recorded it in between: add the request body and this result to its record.
            $this->refundRecords->completeExisting($refundKey, $body, $status);
        }
    }

    /**
     * A rejected request may come back without a key; the SDK getter cannot return that.
     */
    private function getRefundKey(TransactionResponse $response): string
    {
        $key = $response->get('Key');

        return is_string($key) ? $key : '';
    }

    private function findRecordedRefund(string $refundKey): ?BkRefundRequest
    {
        if ($refundKey === '') {
            return null;
        }

        $refundRequest = $this->entityManager->getRepository(BkRefundRequest::class)->findOneBy(['key' => $refundKey]);

        return $refundRequest instanceof BkRefundRequest ? $refundRequest : null;
    }

    /**
     * Get refunded amount from response
     *
     * @param TransactionResponse $response
     *
     * @return float
     */
    private function getRefundedAmount(TransactionResponse $response): float
    {
        $amountRefunded = $response->get('AmountCredit');

        if (!is_scalar($amountRefunded)) {
            $amountRefunded = 0;
        }

        return (float) $amountRefunded;
    }

    protected function getPaymentKey(TransactionResponse $response): string
    {
        $related = $response->get('RelatedTransactions');
        if (!isset($related['RelationType'])) {
            return $related[0]['RelatedTransactionKey'] ?? '';
        }

        if ($related['RelationType'] === 'refund') {
            return $related['RelatedTransactionKey'];
        }

        return '';
    }

    /**
     * Create negative payment if enabled and the push is successful
     *
     * @param \Order $order
     *
     * @return void
     */
    private function createNegativePayment(\Order $order, TransactionResponse $response)
    {
        if (
            \Configuration::get(Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT)
        ) {
            // The refund push may have booked it already (BTI-1720).
            try {
                $this->paymentService->bookRefundOnce(
                    $order,
                    $this->getRefundKey($response),
                    (string) $response->getMethod(),
                    (-1) * $this->getRefundedAmount($response)
                );
            } catch (PushInProgressException $e) {
                // The refund push is booking it now; if it fails, Buckaroo sends it again.
            }
        }
    }
}
