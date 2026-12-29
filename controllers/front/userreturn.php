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
include_once __DIR__ . '/../../api/paymentmethods/responsefactory.php';
include_once __DIR__ . '/../../api/corelogger.php';
include_once __DIR__ . '/common.php';

use Buckaroo\PrestaShop\Src\Push\CreditReply;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use Buckaroo\PrestaShop\Src\Service\CheckoutErrorNotice;
use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use Buckaroo\PrestaShop\Src\Service\ReturnStateSigner;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Buckaroo3UserreturnModuleFrontController extends BuckarooCommonController
{
    private const STATE_PARAMETER = 'bk_state';
    /** Refresh count of the pending page; it stops refreshing after PENDING_MAX_REFRESHES. */
    private const PENDING_TRY_PARAMETER = 'bk_try';
    private const PENDING_REFRESH_SECONDS = 5;
    private const PENDING_MAX_REFRESHES = 24;

    public $ssl = true;
    protected $logger;

    /**
     * True when the browser did not send the shop session cookie. Buckaroo returns the
     * customer with a cross-site POST, and browsers leave out SameSite=Lax cookies there.
     *
     * @var bool
     */
    private $withoutSession = false;

    /** @var string token of the returned payment, compared with the one in the session (BTI-1721) */
    private $returnToken = '';

    public function __construct()
    {
        parent::__construct();
        $this->logger = new CoreLogger('userreturn');
    }

    public function init()
    {
        if (!Tools::getValue(self::STATE_PARAMETER) && !$this->context->cookie->exists()) {
            // Writing the cookie now would replace the customer's session with an empty one.
            $this->withoutSession = true;
            $this->context->cookie->disallowWriting();
        }

        parent::init();
    }

    /**
     * @see FrontController::initContent()
     */
    public function initContent()
    {
        $this->logger->logDebug("\n\n\n\n***************** User return start ***********************");

        try {
            $state = (string) Tools::getValue(self::STATE_PARAMETER);
            if ($state !== '') {
                $this->handleSignedState($state);

                return;
            }

            $response = ResponseFactory::getResponse();
            if ($response instanceof IdinResponse) {
                $this->handleIdinReturn($response);

                return;
            }

            $this->handleReturn($response);
        } catch (Throwable $e) {
            $this->logger->logError('User return fatal: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $this->redirectToCheckoutError($this->defaultErrorMessage());
        }
    }

    /**
     * Return from an iDIN age verification: there is no order yet. Store the signed
     * result and send the customer back to the payment step, where the regular
     * payment methods are offered once the verification counts.
     */
    private function handleIdinReturn(IdinResponse $response): void
    {
        if ($response->storeCustomerVerification() && $response->getPushValue('brq_SERVICE_idin_IsEighteenOrOlder') === 'True') {
            $this->logger->logInfo('iDIN verification stored on return');
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 3]));
            exit;
        }

        $this->logger->logError('iDIN verification not completed on return', ['statuscode' => $response->getStatusCodeValue()]);
        $this->redirectToCheckoutError(
            $this->module->l('Your age could not be verified with iDIN. Please try again.')
        );
    }

    /**
     * @param Response $response
     */
    private function handleReturn($response): void
    {
        if ($response->isValid()) {
            $token = $response->getPushValue(ReturnSession::REPLY_FIELD);
            $this->returnToken = is_string($token) ? $token : '';

            // A refund reply never completes an order (BTI-1720). Refunds started before
            // 5.5.0 still send their pushes here: handle them like the push controller does.
            if (CreditReply::matches($response->brq_relatedtransaction_refund, $response->amount_credit)) {
                $this->logger->logInfo('Credit reply on the customer return; no order completion', [
                    'transaction' => $response->transactions,
                    'statuscode' => $response->getStatusCodeValue(),
                ]);
                if ($response->brq_relatedtransaction_refund != null) {
                    $refundOrderId = (int) Order::getIdByCartId((int) $response->getCartId());
                    $this->handleRefundPush($refundOrderId > 0 ? new Order($refundOrderId) : null, $response);
                } else {
                    echo 'OK';
                }
                exit;
            }

            $this->logger->logDebug('Payment request succeeded');

            if (!empty($response->payment_method)
                && ($response->payment_method == 'paypal')
                && !empty($response->statuscode)
                && ($response->statuscode == 791)
            ) {
                $response->statuscode = 890;
                $response->status = BuckarooAbstract::BUCKAROO_CANCELED;
            }

            $cartId = (int) $response->getCartId();
            $id_order = $cartId > 0 ? (int) Order::getIdByCartId($cartId) : 0;
            $this->logger->logDebug('Update the order', 'Order ID: ' . $id_order);

            $attempt = $this->findPaymentAttempt($response);
            if ($attempt !== null && $response->hasSucceeded()) {
                $this->handleAttemptReturn($attempt, $response, $cartId);

                return;
            }
            if ($attempt !== null && (int) $attempt['id_order'] <= 0) {
                (new RawPaymentAttemptRepository())->markFailed((int) $attempt['id_bk_payment_attempt'], (string) $response->transactions);
            }

            if ($response->hasSucceeded()) {
                if ($cartId <= 0 || $id_order <= 0) {
                    $this->logger->logError('Missing cart/order on successful return', [
                        'cartId' => $cartId,
                        'orderId' => $id_order,
                    ]);
                    $this->redirectToCheckoutError(
                        $this->module->l('Your payment was received, but the order could not be loaded. Please contact the shop.')
                    );

                    return;
                }

                if (!$this->isReplyForOrder($response, new Order($id_order))) {
                    $this->logger->logError('Return does not match the order of its cart', [
                        'cartId' => $cartId,
                        'orderId' => $id_order,
                    ]);
                    $this->redirectToCheckoutError(
                        $this->module->l('Your payment was received, but the order could not be loaded. Please contact the shop.')
                    );

                    return;
                }

                $cart = new Cart($cartId);
                $customer = new Customer((int) $cart->id_customer);

                if (!Validate::isLoadedObject($customer)) {
                    $this->logger->logError('Load a customer', 'Failed to load the customer with ID: ' . $cart->id_customer);
                    Tools::redirect('index.php?controller=order&step=1');
                    exit;
                }

                if ($response->isPaid()) {
                    $this->markOrderPaidAfterSuccessfulReturn((int) $id_order, $response);
                } else {
                    $this->logger->logInfo('Pending return; order state left for the push', [
                        'orderId' => $id_order,
                        'statuscode' => $response->getStatusCodeValue(),
                    ]);
                }

                $this->finishSuccess($cartId);

                return;
            }

            $msg = $response->statusmessage ?: $this->defaultErrorMessage();
            $this->logger->logError('Payment failed', ['statusMessage' => $msg]);
            $this->finishFailure($cartId, $msg);

            return;
        }

        $this->logger->logError('Payment failed or invalid response');
        $this->finishFailure(
            (int) $response->getCartId(),
            $response->statusmessage ?: $this->defaultErrorMessage()
        );
    }

    /**
     * Successful return of a payment that creates the order only after payment.
     *
     * @param array<string, mixed> $attempt
     */
    private function handleAttemptReturn(array $attempt, $response, int $cartId): void
    {
        if (!$response->isPaid()) {
            (new RawPaymentAttemptRepository())->markPending((int) $attempt['id_bk_payment_attempt'], (string) $response->transactions);
            $this->logger->logInfo('Pending return; the push creates the order', ['attempt' => $attempt['reference']]);
            $this->redirectToPending($cartId);
        }

        $result = $this->createOrderForAttempt($attempt, $this->getReplyAmount($response), (string) $response->transactions);
        if ($result === null) {
            // Paid, but the order could not be created now: the push creates it.
            $this->redirectToPending($cartId);
        }

        if (!$result['duplicate'] && $result['amount_matches']) {
            $this->markOrderPaidAfterSuccessfulReturn((int) $result['id_order'], $response);
        }

        // Creating the order put its cart and customer in the context of this request.
        // Finish in a new request, which has the cart and customer of the session.
        $this->redirectWithState($cartId, ReturnStateSigner::OUTCOME_SUCCESS);
    }

    private function redirectToPending(int $cartId, int $try = 0): void
    {
        Tools::redirect($this->getPendingUrl($cartId, $try));
        exit;
    }

    private function getPendingUrl(int $cartId, int $try): string
    {
        $params = [self::STATE_PARAMETER => $this->getStateSigner()->sign($cartId, ReturnStateSigner::OUTCOME_PENDING, '', $this->returnToken)];
        if ($try > 0) {
            $params[self::PENDING_TRY_PARAMETER] = $try;
        }

        return $this->context->link->getModuleLink('buckaroo3', 'userreturn', $params, true);
    }

    /**
     * The payment is not confirmed yet. Show the order once the push created it, the
     * checkout once the payment failed, and otherwise a page that checks again.
     */
    private function showPending(int $cartId): void
    {
        if ($cartId > 0 && (int) Order::getIdByCartId($cartId) > 0) {
            $this->finishSuccess($cartId);

            return;
        }

        if (!$this->isReturnOfSession($cartId)) {
            $this->showReceived($cartId);

            return;
        }

        $attempt = (new RawPaymentAttemptRepository())->findLatestByCart($cartId);
        if ($attempt !== null && (string) $attempt['status'] === RawPaymentAttemptRepository::STATUS_FAILED) {
            $this->finishFailure($cartId, $this->defaultErrorMessage());
        }

        $try = max(0, (int) Tools::getValue(self::PENDING_TRY_PARAMETER));
        $refresh = $try < self::PENDING_MAX_REFRESHES;

        $this->showNotice(
            $refresh
                ? $this->module->l('Your payment is being processed. Your order is created as soon as the payment is confirmed.', 'userreturn')
                : $this->module->l('We have not received the payment confirmation yet. You will receive an email as soon as your order is confirmed.', 'userreturn'),
            $refresh ? $this->getPendingUrl($cartId, $try + 1) : ''
        );
    }

    /**
     * The payment was handled, but it was not started in this session: show a general
     * message and leave the cart and the cookie of this session as they are.
     */
    private function showReceived(int $cartId): void
    {
        $this->logger->logInfo('Return outside the session of the payment; general message shown', ['cartId' => $cartId]);
        $this->showNotice(
            $this->module->l('Thank you. We have received your payment details. You will receive an email with the status of your order.', 'userreturn')
        );
    }

    private function showNotice(string $message, string $refreshUrl = ''): void
    {
        // The return controller skips the page setup; the notice page needs it (page.tpl).
        parent::initContent();

        $this->context->smarty->assign([
            'buckaroo_pending_message' => $message,
            'buckaroo_pending_refresh_url' => $refreshUrl,
            'buckaroo_pending_refresh_seconds' => self::PENDING_REFRESH_SECONDS,
        ]);
        $this->setTemplate('module:buckaroo3/views/templates/front/payment-pending.tpl');
    }

    /**
     * Second leg of a return that arrived without the session: a same-site GET that carries the cookie.
     */
    private function handleSignedState(string $state): void
    {
        $data = $this->getStateSigner()->verify($state);

        if ($data === null) {
            $this->logger->logError('Invalid or expired return state');
            $this->redirectToCheckoutError($this->defaultErrorMessage());

            return;
        }

        $this->returnToken = $data['token'];

        if ($data['outcome'] === ReturnStateSigner::OUTCOME_SUCCESS) {
            $this->finishSuccess($data['cartId']);

            return;
        }

        if ($data['outcome'] === ReturnStateSigner::OUTCOME_PENDING) {
            $this->showPending($data['cartId']);

            return;
        }

        $this->finishFailure($data['cartId'], $data['message'] ?: $this->defaultErrorMessage());
    }

    /**
     * Session work after a successful return: clear the giftcard state and show the order confirmation.
     */
    private function finishSuccess(int $cartId): void
    {
        if ($this->withoutSession) {
            $this->redirectWithState($cartId, ReturnStateSigner::OUTCOME_SUCCESS);
        }

        if (!$this->isReturnOfSession($cartId)) {
            $this->showReceived($cartId);

            return;
        }

        $cart = new Cart($cartId);
        $customer = new Customer((int) $cart->id_customer);
        $id_order = $cartId > 0 ? (int) Order::getIdByCartId($cartId) : 0;

        if ($id_order <= 0 && (new RawPaymentAttemptRepository())->findLatestByCart($cartId) !== null) {
            // Order after payment: the push has not created the order yet.
            $this->redirectToPending($cartId);
        }

        if ($id_order <= 0 || !Validate::isLoadedObject($customer)) {
            $this->logger->logError('Missing cart/order/customer on successful return', [
                'cartId' => $cartId,
                'orderId' => $id_order,
            ]);
            Tools::redirect('index.php?controller=order&step=1');
            exit;
        }

        $this->getReturnSession()->finish($cartId);
        $this->clearGiftcardCookies();

        if (Validate::isLoadedObject($this->context->cart)) {
            try {
                $this->context->cart->delete();
            } catch (Throwable $e) {
                $this->logger->logError('Cart delete failed: ' . $e->getMessage());
            }
        }

        $redirectUrl = $this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $cartId,
            'id_module' => $this->module->id,
            'id_order' => $id_order,
            'key' => $customer->secure_key,
            'success' => 'true',
        ]);
        $this->logger->logDebug('Redirecting to order confirmation', [
            'cartId' => $cartId,
            'orderId' => $id_order,
        ]);
        Tools::redirect($redirectUrl);
        exit;
    }

    /**
     * Session work after a failed return: give the customer their cart back and show the message.
     */
    private function finishFailure(int $cartId, string $msg): void
    {
        if ($this->withoutSession) {
            $this->redirectWithState($cartId, ReturnStateSigner::OUTCOME_FAILURE, $msg);
        }

        if ($this->isReturnOfSession($cartId)) {
            $this->setCartCookie($cartId);
            $this->getReturnSession()->finish($cartId);
        } else {
            $this->logger->logInfo('Return outside the session of the payment; cart not restored', ['cartId' => $cartId]);
        }

        $cookie = new Cookie('ps');
        $cookie->__set('statusMessage', $msg);

        $this->redirectToCheckoutError($msg);
    }

    private function redirectWithState(int $cartId, string $outcome, string $msg = ''): void
    {
        $this->logger->logDebug('Continuing the return with a signed state', [
            'cartId' => $cartId,
            'outcome' => $outcome,
        ]);

        Tools::redirect($this->context->link->getModuleLink('buckaroo3', 'userreturn', [
            self::STATE_PARAMETER => $this->getStateSigner()->sign($cartId, $outcome, $msg, $this->returnToken),
        ], true));
        exit;
    }

    private function getStateSigner(): ReturnStateSigner
    {
        return new ReturnStateSigner(_COOKIE_KEY_);
    }

    private function getReturnSession(): ReturnSession
    {
        return new ReturnSession($this->context->cookie);
    }

    private function defaultErrorMessage(): string
    {
        return $this->module->l('Your payment was unsuccessful. Please try again or choose another payment method.');
    }

    private function redirectToCheckoutError(string $msg): void
    {
        if ($this->withoutSession) {
            // The cookie cannot be written in this request: pass the message on to the
            // same-site request, which stores it. No cart id: no cart is restored there.
            $this->redirectWithState(0, ReturnStateSigner::OUTCOME_FAILURE, $msg);
        }

        Tools::redirect($this->context->link->getPageLink(
            'order',
            true,
            null,
            ['step' => 3] + CheckoutErrorNotice::forQuery($this->context->cookie, $msg)
        ));
        exit;
    }

    private function setCartCookie($cartId)
    {
        $cartId = (int) $cartId;
        if ($cartId <= 0) {
            return;
        }

        $oldCart = new Cart($cartId);
        $orderId = Order::getIdByCartId($cartId);

        if ($orderId) {
            $duplication = $oldCart->duplicate();

            if ($duplication && Validate::isLoadedObject($duplication['cart']) && $duplication['success']) {
                $this->context->cookie->__set('id_cart', $duplication['cart']->id);
                $this->context->cookie->write();
            } else {
                $this->logger->logError('Cart duplication failed');
            }
        } else {
            $this->context->cookie->__set('id_cart', $cartId);
            $this->context->cookie->write();
        }
    }

    /**
     * Whether this session started the payment of the cart, for the customer it still holds.
     */
    private function isReturnOfSession(int $cartId): bool
    {
        if ($cartId <= 0 || !$this->getReturnSession()->matches($cartId, $this->returnToken)) {
            return false;
        }

        $customerId = (int) (new Cart($cartId))->id_customer;

        return $customerId > 0 && $customerId === (int) $this->context->customer->id;
    }
}
