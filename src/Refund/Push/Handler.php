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

namespace Buckaroo\PrestaShop\Src\Refund\Push;

use Buckaroo\PrestaShop\Src\Entity\BkRefundRequest;
use Buckaroo\PrestaShop\Src\Push\PushPayload;
use Buckaroo\PrestaShop\Src\Refund\Payment\Service as PaymentService;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Src\Refund\StatusService;
use Buckaroo\Resources\Constants\ResponseStatus;
use Doctrine\ORM\EntityManager;
use Symfony\Component\HttpFoundation\Request;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Handler
{
    /**
     * @var Request
     */
    protected $request;

    /**
     * @var PushPayload|null
     */
    protected $payload;

    /**
     * @var EntityManager
     */
    protected $entityManager;

    /**
     * @var PaymentService
     */
    protected $paymentService;

    /**
     * @var StatusService
     */
    protected $statusService;

    public function __construct(
        EntityManager $entityManager,
        PaymentService $paymentService,
        StatusService $statusService
    ) {
        $this->request = Request::createFromGlobals();
        $this->entityManager = $entityManager;
        $this->paymentService = $paymentService;
        $this->statusService = $statusService;
    }

    /**
     * @param PushPayload|null $payload the validated push; read from the request when null
     */
    public function handle(?PushPayload $payload = null)
    {
        $this->payload = $payload;
        $order = $this->getOrder();
        if ($order === null) {
            throw new \Exception('Cannot determine order');
        }

        $refundRequest = $this->getRefundRequest();
        if ($refundRequest === null) {
            $this->addRefundToOrder($order);
        } else {
            $this->updateRefundRequest($refundRequest);
        }

        $this->statusService->setRefunded($order);
    }

    /**
     * Attempt to do a prestashop refund
     *
     * @param \Order $order
     *
     * @return void
     */
    private function addRefundToOrder(\Order $order)
    {
        try {
            $this->createRefundRequest($order->id);
            $this->createNegativePayment($order);
        } catch (\Throwable $th) {
            throw new \Exception('Cannot update order with refund', 0, $th);
        }
    }

    /**
     * Create negative payment if enabled and the push is successful
     *
     * @param \Order $order
     *
     * @return void
     */
    private function createNegativePayment(\Order $order)
    {
        if (
            \Configuration::get(Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT)
            && $this->refundIsSuccessful()
        ) {
            $this->paymentService->create(
                $order,
                $this->getRefundKey(),
                $this->getPushValue('brq_transaction_method'),
                (-1) * $this->getRefundAmount()
            );
        }
    }

    /**
     * Get refund amount
     *
     * @return float
     *
     * @throws \Exception
     */
    private function getRefundAmount(): float
    {
        $amount = $this->getPushValue('brq_amount_credit');

        if (!is_scalar($amount) || (float) $amount == (float) 0) {
            throw new \Exception('Invalid refund amount');
        }

        return (float) $amount;
    }

    /**
     * Get refund key
     *
     * @return string
     *
     * @throws \Exception
     */
    private function getRefundKey()
    {
        $refundKey = $this->getPushValue('brq_transactions');
        if (!is_string($refundKey)) {
            throw new \Exception('Invalid value for `brq_transactions`');
        }

        return $refundKey;
    }

    /**
     * Create a refund request to store state
     *
     * @param int $orderId
     *
     * @return void
     */
    private function createRefundRequest(int $orderId)
    {
        $paymentKey = $this->getPushValue('brq_relatedtransaction_refund');

        if (!is_string($paymentKey)) {
            throw new \Exception('Invalid value for `brq_relatedtransaction_refund`');
        }

        $refundRequest = new BkRefundRequest();
        $refundRequest->setData(['pushes' => [$this->getPushFields()]]);
        $refundRequest->setAmount($this->getRefundAmount());
        $refundRequest->setStatus(
            $this->refundIsSuccessful() ? BkRefundRequest::STATUS_SUCCESS : BkRefundRequest::STATUS_FAILED
        );
        $refundRequest->setOrderId($orderId);
        $refundRequest->setKey($this->getRefundKey());
        $refundRequest->setPaymentKey($paymentKey);
        $refundRequest->setCreatedAt(new \DateTime());
        $refundRequest->setPayload([]);

        $this->entityManager->persist($refundRequest);
        $this->entityManager->flush();
    }

    /**
     * Update refund request with the new status and
     * append the push data
     *
     * @param BkRefundRequest $refundRequest
     *
     * @return BkRefundRequest $refundRequest
     */
    private function updateRefundRequest(BkRefundRequest $refundRequest)
    {
        $refundRequest->setData(['pushes' => [$this->getPushFields()]]);
        $refundRequest->setStatus(
            $this->refundIsSuccessful() ? BkRefundRequest::STATUS_SUCCESS : BkRefundRequest::STATUS_FAILED
        );
        $this->entityManager->flush($refundRequest);

        return $refundRequest;
    }

    public function refundIsSuccessful(): bool
    {
        return $this->getPushValue('brq_statuscode') === ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS;
    }

    /**
     * Get saved refund request if any
     *
     * @return BkRefundRequest|null
     */
    private function getRefundRequest()
    {
        $refundKey = $this->getPushValue('brq_transactions');

        if (!is_string($refundKey)) {
            return null;
        }

        $refundRequestRepository = $this->entityManager->getRepository(BkRefundRequest::class);

        return $refundRequestRepository->findOneBy([
            'key' => $refundKey,
        ]);
    }

    /**
     * Get order by cart id from invoice number
     *
     * @return \Order|null
     */
    private function getOrder()
    {
        $cartId = $this->getCartId();
        if ($cartId === null) {
            return null;
        }

        /** @var \Order|null $order */
        $order = \Order::getByCartId($cartId);

        return $order;
    }

    /**
     * Get cart id from invoice number
     *
     * @return int|null
     */
    private function getCartId()
    {
        $invoiceNumber = $this->getPushValue('brq_invoicenumber');

        if (!is_string($invoiceNumber)) {
            return null;
        }
        $parts = explode('_', urldecode($invoiceNumber));

        if (!isset($parts[1])) {
            return null;
        }

        return (int) $parts[1];
    }

    /**
     * @return mixed|null
     */
    private function getPushValue(string $key)
    {
        if ($this->payload !== null) {
            return $this->payload->get($key);
        }

        return $this->request->get($key);
    }

    /**
     * @return array<string,mixed>
     */
    private function getPushFields(): array
    {
        return $this->payload !== null ? $this->payload->all() : $this->request->request->all();
    }
}
