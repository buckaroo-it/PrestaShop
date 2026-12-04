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

namespace Buckaroo\PrestaShop\Controllers\admin;

use Buckaroo\PrestaShop\Src\Refund\Admin\Provider as RefundProvider;
use Buckaroo\PrestaShop\Src\Refund\OrderService;
use Buckaroo\PrestaShop\Src\Refund\RefundableOrder;
use Buckaroo\PrestaShop\Src\Refund\RefundAmount;
use Buckaroo\PrestaShop\Src\Refund\RefundSplit;
use Buckaroo\PrestaShop\Src\Refund\Request\Handler as RefundRequestHandler;
use Buckaroo\PrestaShop\Src\Refund\Request\QuantityBasedBuilder;
use Buckaroo\PrestaShop\Src\Refund\Request\Response\Handler as RefundResponseHandler;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Service\PriceFormatter;
use PrestaShop\PrestaShop\Core\Domain\Order\Exception\InvalidCancelProductException;
use PrestaShop\PrestaShop\Core\Localization\Exception\LocalizationException;
use PrestaShopBundle\Security\Annotation\AdminSecurity;
use PrestaShopBundle\Security\Attribute\AdminSecurity as AdminSecurityAttribute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Extends Symfony's AbstractController directly: PrestaShop's
 * FrameworkBundleAdminController is deprecated in 9.x and its replacement
 * (PrestaShopAdminController) does not exist on 1.7.8/8.x. Everything this
 * controller needs (dependency injection, flash messages) is provided by
 * AbstractController on every supported version.
 */
class AdminRefundController extends AbstractController
{
    /**
     * @var QuantityBasedBuilder
     */
    private $refundBuilder;

    /**
     * @var RefundRequestHandler
     */
    private $refundHandler;

    /**
     * @var RefundResponseHandler
     */
    private $responseHandler;

    /**
     * @var OrderService
     */
    private $orderService;

    /**
     * @var SessionInterface
     */
    private $session;

    /**
     * @var PriceFormatter
     */
    private $priceFormatter;

    /**
     * @var RefundProvider|null
     */
    private $refundProvider;

    /**
     * @param object|null $legacyContext prestashop.adapter.legacy.context service (optional for backward compatibility)
     * @param RefundProvider|null $refundProvider source of the maximum refundable amount; refunds are refused without it
     */
    public function __construct(
        QuantityBasedBuilder $refundBuilder,
        RefundRequestHandler $refundHandler,
        RefundResponseHandler $responseHandler,
        OrderService $orderService,
        SessionInterface $session,
        $legacyContext = null,
        ?RefundProvider $refundProvider = null
    ) {
        $this->refundHandler = $refundHandler;
        $this->refundBuilder = $refundBuilder;
        $this->responseHandler = $responseHandler;
        $this->orderService = $orderService;
        $this->session = $session;
        $this->priceFormatter = new PriceFormatter($legacyContext);
        $this->refundProvider = $refundProvider;
    }

    /**
     * @AdminSecurity("is_granted('update', 'AdminOrders')")
     */
    #[AdminSecurityAttribute("is_granted('update', 'AdminOrders')")]
    public function refund(Request $request)
    {
        $orderId = $request->get('orderId');
        $refundAmount = $request->get('refundAmount');

        if (!is_scalar($orderId) || (int) $orderId <= 0) {
            return $this->renderError('Invalid value for `orderId`');
        }

        if (!is_scalar($refundAmount)) {
            return $this->renderError('Invalid value for `refundAmount`');
        }

        $order = new \Order((int) $orderId);
        if (!RefundableOrder::isBuckarooOrder($order)) {
            return $this->renderError($this->translate('The refund could not be validated. Please reload the page and try again.'));
        }

        if (!\Configuration::get(Settings::LABEL_REFUND_CONF)) {
            return $this->renderError($this->translate('Buckaroo refunds are turned off in the module settings.'));
        }

        try {
            $validationError = $this->validateRefundAmount($order, $refundAmount);
            if ($validationError !== null) {
                return $this->renderError($validationError);
            }

            $requestedAmount = RefundAmount::toCents($refundAmount) / 100;
            $totalRefundAmount = $this->sendRefundRequests($order, $requestedAmount);

            $message = 'Successfully refunded amount of ' . $this->formatPrice($order, $totalRefundAmount);
            $this->addFlash('success', $message);

            return new JsonResponse(
                ['error' => false, 'message' => $message]
            );
        } catch (\Throwable $th) {
            return $this->renderError($this->exceptionMessage($th));
        }
    }

    /**
     * Check the entered amount against the maximum shown in the refunds block,
     * before anything is sent to Buckaroo or recorded on the order. The entered
     * amount is never capped: an amount above the maximum is refused.
     *
     * @param \Order $order
     * @param mixed $refundAmount
     *
     * @return string|null error message, or null when the amount is valid
     */
    private function validateRefundAmount(\Order $order, $refundAmount): ?string
    {
        if ($this->refundProvider === null || !\Validate::isLoadedObject($order)) {
            return $this->translate('The refund could not be validated. Please reload the page and try again.');
        }

        $maxRefundAmount = $this->refundProvider->getMaxRefundAmount($order);

        switch (RefundAmount::validate($refundAmount, $maxRefundAmount)) {
            case RefundAmount::VALID:
                return null;
            case RefundAmount::NOTHING_TO_REFUND:
                return $this->translate('This order has no remaining amount to refund.');
            case RefundAmount::EXCEEDS_MAXIMUM:
                return sprintf(
                    $this->translate('The refund amount cannot exceed the maximum refundable amount of %s.'),
                    $this->formatPrice($order, $maxRefundAmount)
                );
            default:
                return $this->translate('Please enter a valid refund amount greater than 0, with at most two decimals.');
        }
    }

    private function translate(string $message): string
    {
        $module = \Module::getInstanceByName('buckaroo3');
        if (!$module instanceof \Module) {
            return $message;
        }

        return $module->l($message, 'adminrefundcontroller');
    }

    /**
     * Refund each Buckaroo transaction for its own amount, then record one
     * shop credit slip for the total. A slip per transaction marks a single
     * product unit as fully refunded on the first chunk, so the remainder
     * method is never refunded.
     *
     * @param \Order $order
     * @param float $maxRefundAmount
     *
     * @return float
     */
    private function sendRefundRequests(\Order $order, float $maxRefundAmount): float
    {
        $chunks = RefundSplit::chunks(RefundableOrder::payments($order), $maxRefundAmount);
        if ($chunks === []) {
            throw new \Exception('This order has no remaining Buckaroo amount to refund.');
        }

        $refunded = 0.0;
        foreach ($chunks as $chunk) {
            $this->sendBuckarooRefund($order, $chunk['payment'], $chunk['amount']);
            $refunded = round($refunded + $chunk['amount'], 2);
        }

        try {
            $this->orderService->refund($order, $refunded);
        } catch (InvalidCancelProductException $exception) {
            if ((int) $exception->getCode() !== InvalidCancelProductException::NO_REFUNDS) {
                throw $exception;
            }
        }

        return $refunded;
    }

    /**
     * @param \Order $order
     * @param \OrderPayment $payment
     * @param float $amount
     *
     * @return void
     */
    private function sendBuckarooRefund(\Order $order, \OrderPayment $payment, float $amount): void
    {
        $body = $this->refundBuilder->create($order, $payment, $amount);
        $this->responseHandler->parse(
            $this->refundHandler->refund(
                $body,
                $payment->payment_method
            ),
            $body,
            (int) $order->id
        );
    }

    private function exceptionMessage(\Throwable $th): string
    {
        $message = trim($th->getMessage());
        if ($message !== '') {
            return $message;
        }

        return 'The refund could not be completed. Check Buckaroo Plaza for the transaction details.';
    }

    /**
     * Set or clear the session flag that instructs the partial-refund decorator
     * to include the Buckaroo payment fee in the next PrestaShop partial refund.
     *
     * @AdminSecurity("is_granted('update', 'AdminOrders')")
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[AdminSecurityAttribute("is_granted('update', 'AdminOrders')")]
    public function setRefundFeeFlag(Request $request): JsonResponse
    {
        $orderId = (int) $request->request->get('orderId');
        $include = (bool) $request->request->get('include');

        if ($orderId <= 0 || !RefundableOrder::isBuckarooOrder(new \Order($orderId))) {
            return $this->renderError('Invalid value for `orderId`');
        }

        $feeSessionKey = 'buckaroo_include_fee_' . $orderId;
        $feeRepository = new RawBuckarooFeeRepository();

        if ($include) {
            $fee = $feeRepository->getFeeByOrderId($orderId);

            if (!$fee || empty($fee['buckaroo_fee_tax_incl'])) {
                return $this->renderError('No payment fee found for this order');
            }

            if (!empty($fee['fee_refunded'])) {
                return $this->renderError('Payment fee has already been refunded');
            }

            $this->session->set($feeSessionKey, (float) $fee['buckaroo_fee_tax_incl']);
        } else {
            $this->session->remove($feeSessionKey);
        }

        return new JsonResponse(['error' => false, 'message' => 'OK']);
    }

    /**
     * Render any errors generated
     *
     * @param string $message
     *
     * @return JsonResponse
     */
    private function renderError(string $message): JsonResponse
    {
        $this->addFlash('error', $message);

        return new JsonResponse(['error' => true, 'message' => $message]);
    }

    /**
     * Format price based on order currency
     *
     * @param \Order $order
     * @param float $price
     *
     * @return string
     *
     * @throws LocalizationException
     * @throws \Exception
     */
    private function formatPrice(\Order $order, float $price): string
    {
        return $this->priceFormatter->formatForCurrencyId($price, (int) $order->id_currency);
    }
}
