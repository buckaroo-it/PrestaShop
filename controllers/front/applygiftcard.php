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

include_once __DIR__ . '/../../api/paymentmethods/paymentrequestfactory.php';
include_once __DIR__ . '/../../api/corelogger.php';
include_once __DIR__ . '/common.php';

use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentStatus;
use Buckaroo\PrestaShop\Src\Service\CartOrderLock;
use Buckaroo\PrestaShop\Src\Service\CheckoutErrorNotice;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Handles "Apply Gift Card" without creating an order.
 *
 * Calls the Buckaroo giftcard API directly with the card details the customer
 * entered.  If the card covers the whole cart it creates and confirms the order
 * immediately.  If only a partial amount is covered it stores the giftcard
 * state in session cookies and redirects the customer back to checkout step 3
 * so they can pay the remaining balance with another payment method.
 */
class Buckaroo3ApplygiftcardModuleFrontController extends BuckarooCommonController
{
    protected $logger;

    public function __construct()
    {
        parent::__construct();
        $this->logger = new CoreLogger('applygiftcard');
    }

    public function postProcess()
    {
        $this->logger->logDebug('Apply Giftcard – start');

        $cart = $this->context->cart;

        if (!Validate::isLoadedObject($cart) || $cart->id_customer == 0) {
            $this->redirectWithError(
                $this->module->l('Your shopping session expired. Please start the checkout again.')
            );

            return;
        }

        $cardNumber = (string) Tools::getValue('giftcard_card_number', '');
        $securityCode = (string) Tools::getValue('giftcard_security_code', '');
        $cardCode = (string) Tools::getValue('cardCode', '');

        if (empty($cardNumber) || empty($securityCode)) {
            // Card details missing – if a giftcard is already applied the customer should
            // choose another payment method for the remaining balance rather than re-apply.
            $alreadyApplied = (float) ($this->context->cookie->buckaroo_giftcard_applied ?? 0);
            $alreadyRemainder = (float) ($this->context->cookie->buckaroo_giftcard_remainder ?? 0);
            if ($alreadyApplied > 0 && $alreadyRemainder > 0) {
                $this->redirectWithGiftcardApplied($alreadyApplied, $alreadyRemainder);
            } else {
                $this->redirectWithError($this->module->l('Please fill in all giftcard fields.'));
            }

            return;
        }

        // The giftcard method must be active and available for this cart, also when the
        // stored giftcards already cover the cart and no new card is charged.
        $paymentService = $this->getBuckarooPaymentService();
        if (!$paymentService->isMethodAvailableForCart($cart, 'giftcard')) {
            $this->logger->logError('Giftcard not available for cart ' . (int) $cart->id);
            $this->redirectWithError(
                $this->module->l('Giftcards are not available for this order.')
            );

            return;
        }

        $currency = $this->context->currency;
        $cartTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $groupTransactionService = new BuckarooGroupTransactionService();

        // A giftcard charged in another currency does not count towards this cart (BTI-1718).
        $otherCurrency = $groupTransactionService->getOtherGiftcardCurrency((int) $cart->id);
        if ($otherCurrency !== null) {
            $this->logger->logError('Giftcard of cart ' . (int) $cart->id . ' was charged in ' . $otherCurrency);
            $this->redirectWithError(sprintf(
                $this->module->l('A giftcard on this order was paid in %s. Please switch the shop currency back to %s to complete your order.'),
                $otherCurrency,
                $otherCurrency
            ));

            return;
        }
        $alreadyPaid = $groupTransactionService->getAlreadyPaid((int) $cart->id);
        $amountToCharge = $groupTransactionService->getRemainingAmount((int) $cart->id, $cartTotal);

        if ($amountToCharge <= 0) {
            // Cards confirmed by push after an earlier pending reply already cover the cart.
            if ($alreadyPaid > 0 && !Order::getIdByCartId((int) $cart->id)) {
                $this->completeOrderWithGiftcard($cart, $cartTotal);

                return;
            }
            $this->redirectWithError(
                $this->module->l('The order is already fully covered by giftcard(s).')
            );

            return;
        }

        // Continue an existing group transaction when applying another giftcard.
        $existingGroupTx = '';
        $cookieCartId = (int) ($this->context->cookie->buckaroo_giftcard_cart_id ?? 0);
        if ($cookieCartId === (int) $cart->id) {
            $existingGroupTx = (string) ($this->context->cookie->buckaroo_giftcard_group_tx ?? '');
        }
        if ($existingGroupTx === '') {
            foreach ($groupTransactionService->getGroupTransactionItems((int) $cart->id) as $row) {
                if (!empty($row['group_transaction_id'])) {
                    $existingGroupTx = (string) $row['group_transaction_id'];
                    break;
                }
            }
        }

        // The card code (sent to Buckaroo as the service name) must be one the merchant enabled.
        $cardCode = $paymentService->resolveAllowedGiftcardCode($cardCode);
        if ($cardCode === '') {
            $this->logger->logError('Giftcard code not enabled by the merchant for cart ' . (int) $cart->id);
            $this->redirectWithError(
                $this->module->l('The selected giftcard is not accepted. Please choose another giftcard.')
            );

            return;
        }

        try {
            /** @var GiftCard $giftcardApi */
            $giftcardApi = PaymentRequestFactory::create(PaymentRequestFactory::REQUEST_TYPE_GIFTCARD);

            $giftcardApi->currency = $currency->iso_code;
            $giftcardApi->amountDebit = (string) round($amountToCharge, 2);
            $giftcardApi->invoiceId = BuckarooPaymentStatus::giftcardInvoice((int) $cart->id, time());
            $giftcardApi->orderId = 'gc_' . $cart->id;
            $giftcardApi->description = 'Giftcard';
            $giftcardApi->returnUrl = $this->context->link->getModuleLink('buckaroo3', 'userreturn', [], true);
            $giftcardApi->pushUrl = $this->context->link->getModuleLink('buckaroo3', 'return', [], true);
            $giftcardApi->platformName = 'PrestaShop';
            $giftcardApi->platformVersion = _PS_VERSION_;
            $giftcardApi->moduleVersion = $this->module->version;
            $giftcardApi->moduleSupplier = $this->module->author;
            $giftcardApi->moduleName = $this->module->name;

            if ($existingGroupTx !== '') {
                $giftcardApi->OriginalTransactionKey = $existingGroupTx;
            }

            $customVars = [
                'cardNumber' => $cardNumber,
                'pin' => $securityCode,
                'name' => $cardCode,
            ];

            $response = $giftcardApi->payDirect($customVars);
        } catch (Exception $e) {
            $this->logger->logError('Giftcard API error: ' . $e->getMessage());
            $this->redirectWithError(
                $this->module->l('The giftcard could not be applied. Please try again.')
            );

            return;
        }

        if (!$response->hasSucceeded()) {
            $error = method_exists($response, 'getSomeError') ? (string) $response->getSomeError() : '';
            if (empty($error)) {
                $error = $this->module->l(
                    'The giftcard could not be applied. Please check your card details and try again.'
                );
            }
            $this->logger->logError('Giftcard pay failed: ' . $error);
            $this->redirectWithError($error);

            return;
        }

        $transactionKey = ($response->getResponse()) ? (string) $response->getResponse()->getTransactionKey() : '';
        $groupTransaction = (string) ($response->getGroupTransaction() ?? '');
        if ($groupTransaction === '' && $existingGroupTx !== '') {
            $groupTransaction = $existingGroupTx;
        }
        $remainingAmount = (float) $response->getRemainderAmount();
        $appliedAmount = round($amountToCharge - $remainingAmount, 2);
        $totalApplied = round($alreadyPaid + $appliedAmount, 2);
        $statusCode = $response->getStatusCodeValue();
        $outcome = BuckarooPaymentStatus::giftcardOutcome(
            $statusCode,
            $remainingAmount,
            (float) $amountToCharge,
            $groupTransaction
        );

        $this->logger->logDebug('Giftcard response', [
            'status' => $statusCode,
            'outcome' => $outcome,
            'applied' => $appliedAmount,
            'total' => $totalApplied,
            'remainder' => $remainingAmount,
            'group_tx' => $groupTransaction,
        ]);

        if ($outcome !== BuckarooPaymentStatus::GIFTCARD_PAID && $outcome !== BuckarooPaymentStatus::GIFTCARD_PARTIAL) {
            // Not paid yet: keep the real status so a later push can confirm the row,
            // but do not count it, create an order or mark anything paid.
            if ($transactionKey !== '') {
                $groupTransactionService->saveGroupTransaction((int) $cart->id, [
                    'transaction_key' => $transactionKey,
                    'group_transaction_id' => $groupTransaction,
                    'amount' => round($amountToCharge, 2),
                    'currency' => $currency->iso_code,
                    'card_code' => $cardCode,
                    'status' => $statusCode,
                ]);
            }
            $this->redirectWithError(
                $this->module->l('Your giftcard payment is still being processed. Please try again in a few minutes or choose another payment method.')
            );

            return;
        }

        // Persist the payment to the DB so the checkout summary can reflect it across
        // page reloads and after Buckaroo push confirmation. A partial card is reported
        // as pending with a PayRemainder; its own amount was debited, so it counts as 190.
        $groupTransactionService->saveGroupTransaction((int) $cart->id, [
            'transaction_key' => $transactionKey,
            'group_transaction_id' => $groupTransaction,
            'amount' => $appliedAmount,
            'currency' => $currency->iso_code,
            'card_code' => $cardCode,
            'status' => BuckarooPaymentStatus::SUCCESS,
        ]);

        // Also store in session cookies as fast-access cache for this page-load
        $this->context->cookie->__set('buckaroo_giftcard_group_tx', $groupTransaction);
        $this->context->cookie->__set('buckaroo_giftcard_remainder', (string) $remainingAmount);
        $this->context->cookie->__set('buckaroo_giftcard_applied', (string) $totalApplied);
        $this->context->cookie->__set('buckaroo_giftcard_tx_key', $transactionKey);
        $this->context->cookie->__set('buckaroo_giftcard_card_code', $cardCode);
        $this->context->cookie->__set('buckaroo_giftcard_cart_id', (string) (int) $cart->id);
        $this->context->cookie->write();

        if ($remainingAmount <= 0) {
            $this->completeOrderWithGiftcard($cart, $cartTotal);
        } else {
            $this->redirectWithGiftcardApplied($appliedAmount, $remainingAmount);
        }
    }

    /**
     * Giftcard covers the full cart total: create the order now and mark it paid.
     */
    private function completeOrderWithGiftcard(Cart $cart, float $total): void
    {
        $customer = new Customer($cart->id_customer);
        $currency = $this->context->currency;
        $pendingState = (int) Configuration::get('BUCKAROO_ORDER_STATE_DEFAULT');
        $cartId = (int) $cart->id;

        // One order per cart: the same lock is held by every path that creates an order for
        // a cart (push, return, direct response), and the existing-order check runs inside it.
        $lock = new CartOrderLock();
        if (!$lock->acquire($cartId)) {
            $this->logger->logError('Giftcard order: cart ' . $cartId . ' is locked by another request');
            $this->redirectWithError(
                $this->module->l('Your giftcard payment is still being processed. Please try again in a few minutes or choose another payment method.')
            );

            return;
        }

        // Tools::redirect() exits, which skips finally blocks: redirect only after the lock is released.
        $error = null;
        try {
            $orderId = (int) Order::getIdByCartId($cartId);
            if ($orderId > 0) {
                // Another request created the order for this cart while this one waited:
                // show that order instead of creating a second one.
                $this->logger->logInfo('Giftcard order already exists for cart', ['cartId' => $cartId, 'orderId' => $orderId]);
            } else {
                try {
                    $this->module->validateOrder(
                        $cartId,
                        $pendingState,
                        $total,
                        $this->module->l('Giftcard'),
                        null,
                        [],
                        (int) $currency->id,
                        false,
                        $customer->secure_key
                    );
                } catch (Exception $e) {
                    $this->logger->logError('validateOrder failed: ' . $e->getMessage());
                    $error = $e->getMessage();
                }

                if ($error === null) {
                    $orderId = (int) $this->module->currentOrder;

                    $this->recordGroupTransactionPayments($orderId);
                    $this->syncOrderTotalPaidReal($orderId);

                    // Only confirmed (190) giftcard rows count; otherwise the push completes the order.
                    if ($this->isOrderFullyPaid(new Order($orderId))) {
                        $paidState = (int) Buckaroo3::resolveStatusCode(BuckarooAbstract::BUCKAROO_SUCCESS, $orderId);
                        $this->updatePendingOrderStatus($orderId, $paidState, true);
                    } else {
                        $this->logger->logInfo('Giftcard order left pending until confirmed', ['orderId' => $orderId]);
                    }
                }
            }
        } finally {
            $lock->release($cartId);
        }

        if ($error !== null) {
            $this->redirectWithError($error);

            return;
        }

        $this->clearGiftcardCookies();

        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $cart->id,
            'id_module' => $this->module->id,
            'id_order' => $orderId,
            'key' => $customer->secure_key,
            'success' => 'true',
        ]));
    }

    /**
     * Giftcard only partially covers the cart: redirect to checkout with an info message.
     */
    private function redirectWithGiftcardApplied(float $applied, float $remaining): void
    {
        $locale = isset($this->context->currentLocale) ? $this->context->currentLocale : null;
        $iso = $this->context->currency->iso_code;

        if ($locale && method_exists($locale, 'formatPrice')) {
            $appliedStr = $locale->formatPrice($applied, $iso);
            $remainingStr = $locale->formatPrice($remaining, $iso);
        } else {
            $sign = $this->context->currency->sign ?? '€';
            $appliedStr = $sign . number_format($applied, 2);
            $remainingStr = $sign . number_format($remaining, 2);
        }

        $msg = sprintf(
            $this->module->l('Giftcard applied (%s). Please pay the remaining %s with another payment method.'),
            $appliedStr,
            $remainingStr
        );

        Tools::redirect($this->context->link->getPageLink('order', null, null, [
            'step' => 3,
            'buckaroo_giftcard_applied' => 1,
            'buckaroo_giftcard_msg' => urlencode($msg),
        ]));
    }

    private function redirectWithError(string $msg): void
    {
        Tools::redirect($this->context->link->getPageLink(
            'order',
            null,
            null,
            ['step' => 3] + CheckoutErrorNotice::forQuery($this->context->cookie, $msg)
        ));
    }
}
