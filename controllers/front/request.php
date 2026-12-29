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

use Buckaroo\PrestaShop\Src\Express\ExpressCheckoutService;
use Buckaroo\PrestaShop\Src\Express\Wallet;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentAttemptRepository;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentMethodRepository;
use Buckaroo\PrestaShop\Src\Service\BuckarooFeeCalculator;
use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentService;
use Buckaroo\PrestaShop\Src\Service\CartOrderLock;
use Buckaroo\PrestaShop\Src\Service\CheckoutErrorNotice;
use Buckaroo\PrestaShop\Src\Service\OrderAfterPayment;
use Buckaroo\PrestaShop\Src\Service\PaidCartGuard;
use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use Buckaroo\PrestaShop\Src\Service\ReturnStateSigner;
use Buckaroo\Transaction\Response\TransactionResponse;

include_once __DIR__ . '/../../library/checkout/checkout.php';
include_once __DIR__ . '/common.php';
include_once __DIR__ . '/../../api/corelogger.php';

if (!defined('_PS_VERSION_')) {
    exit;
}

class Buckaroo3RequestModuleFrontController extends BuckarooCommonController
{
    public $checkout;
    public $display_column_left = false;
    public $display_column_right = false;
    protected $logger;
    private RawPaymentMethodRepository $paymentMethodRepository;
    /** Card brand/issuer validated for a credit card payment, handed to the checkout explicitly. */
    private string $creditCardIssuer = '';
    /**
     * Payment attempt of a method that creates the order only after payment; null when the
     * order is created before the payment.
     *
     * @var array<string, mixed>|null
     */
    private ?array $attempt = null;
    /** Express wallet payment: its cart is managed by ExpressCheckoutService. */
    private bool $isExpressPayment = false;

    public function __construct()
    {
        parent::__construct();
        $this->logger = new CoreLogger('request');
        $this->paymentMethodRepository = $this->resolvePaymentMethodRepository();
    }

    private function resolvePaymentMethodRepository(): RawPaymentMethodRepository
    {
        if ($this->hasService('buckaroo.repository.raw_payment_method')) {
            return $this->getService('buckaroo.repository.raw_payment_method');
        }

        return new RawPaymentMethodRepository();
    }

    public function postProcess()
    {
        $this->logger->logDebug("\n\n\n\n***************** Request start ***********************");

        try {
            if (!Validate::isLoadedObject($this->context->cart)) {
                $this->logger->logError('Cart is not available for this request.');
                $this->redirectToCheckoutStep(1, $this->module->l('Your shopping session expired. Please start the checkout again.'));

                return;
            }

            $cart = $this->context->cart;

            if (!$this->isValidCart($cart)) {
                return;
            }

            if (!$this->isValidConfiguration()) {
                return;
            }

            if (!$this->isAuthorized()) {
                return;
            }

            $customer = new Customer($cart->id_customer);
            if (!$this->isValidCustomer($customer, $cart)) {
                return;
            }

            $currency = $this->context->currency;
            if (!$this->isValidCurrency($currency)) {
                $this->redirectToCheckoutStep(1, $this->module->l('The selected currency is no longer available. Please refresh the checkout.'));

                return;
            }

            if (!$this->hasGiftcardsInCartCurrency($cart)) {
                return;
            }

            $payment_method = Tools::strtolower(trim((string) Tools::getValue('method', '')));
            if (!$this->isValidPaymentMethod($payment_method, $cart)) {
                return;
            }

            // Validate credit-card issuer before creating an order. Empty brand/service
            // names produce Buckaroo "' is not a valid service name" and left orphan orders.
            if (!$this->isValidCreditCardIssuer($payment_method)) {
                return;
            }

            if (!$this->isValidPayByBankIssuer($payment_method)) {
                return;
            }

            if (!$this->isValidClickToPayData($payment_method)) {
                return;
            }

            if (!$this->isValidWalletRequest($payment_method)) {
                return;
            }

            $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
            $total = $this->applyBuckarooFee($payment_method, $total);

            if (!$this->isValidService()) {
                return;
            }

            $debug = 'Currency: ' . $currency->name . "\nTotal Amount: " . $total . "\nPayment Method: " . $payment_method;
            $this->logger->logDebug('Checkout info', $debug);

            $this->initializeCheckout($cart, $payment_method, $currency, $total, $customer);

            if ($this->checkout->isRequestSucceeded()) {
                $this->handleSuccessfulRequest($cart->id, $customer);
            } else {
                $this->handleFailedRequest($cart->id);
            }
        } catch (Exception $exception) {
            $this->logger->logError('Unexpected checkout exception: ' . $exception->getMessage());
            $this->displayError(null, $this->module->l('We were unable to start your payment. Please try again or contact the merchant.'));
        }
    }

    private function isValidCart($cart)
    {
        if (!Validate::isLoadedObject($cart)) {
            $this->handleInvalidCart($cart, 'Cart object could not be loaded.');

            return false;
        }

        if ($cart->id_customer == 0 || $cart->id_address_delivery == 0 || $cart->id_address_invoice == 0 || !$this->module->active) {
            $this->handleInvalidCart($cart, 'Cart identifiers missing or module inactive.');

            return false;
        }

        if (!$this->cartHasProducts($cart)) {
            $this->handleInvalidCart($cart, 'Cart is empty.');

            return false;
        }

        if (!$this->cartAddressesAreValid($cart)) {
            $this->handleInvalidCart($cart, 'Cart addresses are invalid.');

            return false;
        }

        if (Order::getIdByCartId($cart->id)) {
            return $this->duplicateCartForRetry($cart);
        }

        return true;
    }

    private function handleInvalidCart($cart, $reason)
    {
        $debug = 'Reason: ' . $reason . "\nCustomer Id: " . $cart->id_customer . "\nDelivery Address ID: " . $cart->id_address_delivery . "\nInvoice Address ID: " . $cart->id_address_invoice . "\nModule Active: " . $this->module->active;
        $this->logger->logError('Validation Error', $debug);
        $this->redirectToCheckoutStep(1, $this->module->l('Your shopping cart is no longer available. Please restart the checkout.'));
    }

    private function isValidConfiguration()
    {
        $merchantKey = Configuration::get('BUCKAROO_MERCHANT_KEY');
        $secretKey = Configuration::get('BUCKAROO_SECRET_KEY');
        if (empty($merchantKey) || empty($secretKey)) {
            $error = $this->module->l('<b>Please contact merchant:</b><br/><br/> Buckaroo Plug-in is not properly configured.');
            Tools::redirect('index.php?fc=module&module=buckaroo3&controller=error&error=' . $error);

            return false;
        }

        return true;
    }

    private function isAuthorized()
    {
        foreach (PaymentModule::getInstalledPaymentModules() as $module) {
            if ($module['name'] == 'buckaroo3') {
                return true;
            }
        }
        $this->logger->logError('Authorization Error', 'This payment method is not available.');
        exit($this->module->l('This payment method is not available.', 'validation'));
    }

    private function isValidCustomer($customer, Cart $cart)
    {
        if (!Validate::isLoadedObject($customer)) {
            $this->logger->logError('Load a customer', 'Failed to load the customer with ID: ' . $cart->id_customer);
            $this->redirectToCheckoutStep(1, $this->module->l('We could not verify your customer information. Please sign in again.'));

            return false;
        }

        if ((int) $customer->id !== (int) $cart->id_customer) {
            $this->logger->logError('Customer mismatch detected for cart: ' . $cart->id);
            $this->redirectToCheckoutStep(1, $this->module->l('We could not verify your customer information. Please sign in again.'));

            return false;
        }

        if (property_exists($customer, 'active') && !$customer->active) {
            $this->logger->logError('Inactive customer tried to checkout: ' . $customer->id);
            $this->redirectToCheckoutStep(1, $this->module->l('Your account is inactive. Please contact the merchant.'));

            return false;
        }

        if (property_exists($customer, 'deleted') && $customer->deleted) {
            $this->logger->logError('Deleted customer tried to checkout: ' . $customer->id);
            $this->redirectToCheckoutStep(1, $this->module->l('We could not verify your customer information. Please sign in again.'));

            return false;
        }

        return true;
    }

    private function applyBuckarooFee($payment_method, $total)
    {
        $buckarooFee = $this->module->getBuckarooFee($payment_method, $total);

        if (!is_array($buckarooFee)) {
            return $total;
        }

        // Same rounding as the checkout summary (ajax controller), so both show one total.
        return BuckarooFeeCalculator::addToTotal((float) $total, $buckarooFee, (int) $this->context->getComputingPrecision());
    }

    private function isValidCurrency($currency): bool
    {
        if (!Validate::isLoadedObject($currency)) {
            $this->logger->logError('Currency is not set in context or invalid.');

            return false;
        }

        return true;
    }

    private function getPaymentService(): BuckarooPaymentService
    {
        return $this->getBuckarooPaymentService();
    }

    private function isValidPaymentMethod($payment_method, Cart $cart): bool
    {
        if (empty($payment_method)) {
            $this->logger->logError('Load a method', 'Failed to load the method');
            $this->redirectToCheckoutStep(3, $this->module->l('Please select a payment method and try again.'));

            return false;
        }

        $label = $this->paymentMethodRepository->getPaymentMethodsLabel($payment_method);
        if (!$label) {
            $this->logger->logError('Invalid payment method requested: ' . $payment_method);
            $this->redirectToCheckoutStep(3, $this->module->l('The selected payment method is not available.'));

            return false;
        }

        if (!$this->module->isPaymentModeActive($payment_method)) {
            $this->logger->logError('Inactive payment method requested: ' . $payment_method);
            $this->redirectToCheckoutStep(3, $this->module->l('The selected payment method is currently disabled.'));

            return false;
        }

        // Same rules as the checkout options (amount, country, conditions, iDIN),
        // so a direct POST cannot create an order the merchant would not offer.
        if (!$this->getPaymentService()->isMethodAvailableForCart($cart, $payment_method)) {
            $this->logger->logError('Payment method not available for cart ' . (int) $cart->id . ': ' . $payment_method);
            $this->redirectToCheckoutStep(3, $this->module->l('The selected payment method is not available for this order.'));

            return false;
        }

        return true;
    }

    private function isValidCreditCardIssuer(string $payment_method): bool
    {
        if ($payment_method !== 'creditcard') {
            return true;
        }

        require_once _PS_MODULE_DIR_ . 'buckaroo3/library/checkout/creditcardcheckout.php';

        $issuer = CreditCardCheckout::resolveIssuer();
        if ($issuer === '') {
            $this->logger->logError('Credit card payment started without a selected card brand/issuer.');
            $this->redirectToCheckoutStep(
                3,
                $this->module->l('Please select a credit or debit card before continuing with payment.')
            );

            return false;
        }

        // The brand becomes the Buckaroo service name: only the merchant's active cards are accepted.
        if (!$this->getPaymentService()->isCreditCardBrandAllowed($issuer)) {
            $this->logger->logError('Credit card brand not enabled by the merchant for cart ' . (int) $this->context->cart->id);
            $this->redirectToCheckoutStep(
                3,
                $this->module->l('The selected card is not available. Please choose another card.')
            );

            return false;
        }

        // The checkout receives this value explicitly (see initializeCheckout), so
        // checkout and pay always use the issuer validated here.
        $this->creditCardIssuer = $issuer;

        return true;
    }

    private function isValidPayByBankIssuer(string $payment_method): bool
    {
        if ($payment_method !== 'paybybank') {
            return true;
        }

        $issuer = Tools::getValue('BPE_Issuer');
        if (!is_string($issuer) || !$this->getPaymentService()->isPayByBankIssuerAllowed($issuer)) {
            $this->logger->logError('PayByBank payment started without a valid bank.');
            $this->redirectToCheckoutStep(3, $this->module->l('Please choose your bank.'));

            return false;
        }

        return true;
    }

    /**
     * The Click to Pay Drop-in UI must have authenticated the shopper before an
     * order is created; without the transient token Buckaroo rejects the Pay
     * request and we would be left with an orphan order.
     */
    private function isValidClickToPayData(string $payment_method): bool
    {
        if ($payment_method !== 'clicktopay') {
            return true;
        }

        require_once _PS_MODULE_DIR_ . 'buckaroo3/library/checkout/clicktopaycheckout.php';

        $paymentData = ClickToPayCheckout::resolveDropInPaymentData();
        if ($paymentData['transientToken'] === '' || $paymentData['identifier'] === '') {
            $this->logger->logError('Click to Pay payment started without a transient token.');
            $this->redirectToCheckoutStep(
                3,
                $this->module->l('Please complete the Click to Pay checkout before continuing with payment.')
            );

            return false;
        }

        return true;
    }

    /**
     * A wallet express payment (Apple Pay, Google Pay, PayPal) is only accepted for the
     * cart that was prepared and authorized in the wallet sheet, with its
     * token. Without the express button, the wallet is only accepted while the
     * merchant lists it as a checkout payment method.
     */
    private function isValidWalletRequest(string $payment_method): bool
    {
        if (!Wallet::isExpressMethod($payment_method) || !$this->module instanceof Buckaroo3) {
            return true;
        }

        $wallet = Wallet::fromMethod($payment_method);
        if ($payment_method === Wallet::APPLE_PAY) {
            require_once _PS_MODULE_DIR_ . 'buckaroo3/library/checkout/applepaycheckout.php';
            $isExpress = ApplePayCheckout::isExpressRequest();
            $settings = $this->module->getApplePayExpressSettings();
        } elseif ($payment_method === Wallet::GOOGLE_PAY) {
            require_once _PS_MODULE_DIR_ . 'buckaroo3/library/checkout/googlepaycheckout.php';
            $isExpress = GooglePayCheckout::isExpressRequest();
            $settings = $this->module->getGooglePayExpressSettings();
        } else {
            require_once _PS_MODULE_DIR_ . 'buckaroo3/library/checkout/paypalcheckout.php';
            $isExpress = PayPalCheckout::isExpressRequest();
            $settings = $this->module->getPayPalExpressSettings();
        }

        if (!$isExpress) {
            if ($settings->isListedInCheckout()) {
                return true;
            }

            $this->logger->logError($wallet->getLabel() . ' checkout payment requested while it is only offered as express button.');
            $this->redirectToCheckoutStep(3, $this->module->l('The selected payment method is not available.'));

            return false;
        }

        $this->isExpressPayment = true;
        $authorized = (new ExpressCheckoutService($this->module, $this->context, $this->getPaymentService(), $wallet))
            ->consumeAuthorization($this->context->cart);
        if ($payment_method === Wallet::APPLE_PAY) {
            $token = ApplePayCheckout::resolveExpressPaymentData();
        } elseif ($payment_method === Wallet::GOOGLE_PAY) {
            $token = GooglePayCheckout::resolveExpressPaymentData();
        } else {
            $token = PayPalCheckout::resolveExpressOrderId();
        }

        if (!$authorized || $token === '') {
            $this->logger->logError($wallet->getLabel() . ' express payment without an authorized cart or token for cart ' . (int) $this->context->cart->id);
            $this->redirectToCheckoutStep(3, sprintf($this->module->l('Your %s payment could not be started. Please try again.'), $wallet->getLabel()));

            return false;
        }

        return true;
    }

    private function isValidService()
    {
        if (Tools::getValue('service') && Tools::getValue('service') != 'digi' && Tools::getValue('service') != 'sepa') {
            $this->logger->logError('Load a method', 'Failed to load the method');
            Tools::redirect('index.php?controller=order&step=1');

            return false;
        }

        return true;
    }

    private function initializeCheckout($cart, $payment_method, $currency, $total, $customer)
    {
        try {
            $this->checkout = Checkout::getInstance($payment_method, $cart, $this->context);
            if ($this->checkout instanceof CreditCardCheckout) {
                $this->checkout->setIssuer($this->creditCardIssuer);
            }
            $this->setCheckoutProperties();
            $this->setCheckoutUrls();
            if (!$this->checkout->isVerifyRequired()) {
                $this->checkout->returnToken = (new ReturnSession($this->context->cookie))->start((int) $cart->id);
            }
        } catch (Exception $e) {
            $this->logger->logError('Set checkout info: ', $e->getMessage());
            $this->displayError(null, $e->getMessage());

            return;
        }

        $pending = Configuration::get('BUCKAROO_ORDER_STATE_DEFAULT');
        $payment_method_tr = $this->paymentMethodRepository->getPaymentMethodsLabel($payment_method);

        $id_order_cart = Order::getIdByCartId($cart->id);
        if (!$id_order_cart && $this->usesOrderAfterPayment($payment_method, $cart)) {
            $this->attempt = (new RawPaymentAttemptRepository())->start(
                (int) $cart->id,
                (int) $this->context->shop->id,
                (string) $payment_method,
                (string) $payment_method_tr,
                (string) $currency->iso_code
            );
            if ($this->attempt === null) {
                $this->logger->logError('Payment attempt could not be stored for cart ' . (int) $cart->id);
                $this->displayError(null, $this->module->l('We were unable to start your payment. Please try again or contact the merchant.'));

                return;
            }
            $this->logger->logInfo('Order after payment: attempt ' . $this->attempt['reference'] . ' started');
        } elseif (!$id_order_cart) {
            if (!$this->checkout->isVerifyRequired()) {
                // Same per-cart lock as every other order-creating path (giftcard, push, return):
                // re-check for an order inside it so one cart never gets two orders.
                $lock = new CartOrderLock();
                if (!$lock->acquire((int) $cart->id)) {
                    $this->logger->logError('Order validation: cart ' . (int) $cart->id . ' is locked by another request');
                    $this->displayError(null, $this->module->l('Your payment is already being processed. Please try again in a few minutes.'));

                    return;
                }

                $error = null;
                try {
                    $id_order_cart = (int) Order::getIdByCartId((int) $cart->id);
                    if ($id_order_cart > 0) {
                        $this->module->currentOrder = $id_order_cart;
                    } else {
                        $this->module->validateOrder(
                            (int) $cart->id,
                            (int) $pending,
                            (float) $total,
                            $payment_method_tr,
                            null,
                            [],
                            (int) $currency->id,
                            false,
                            $customer->secure_key
                        );
                    }
                } catch (Exception $e) {
                    $this->logger->logError('Order validation failed: ', $e->getMessage());
                    $error = $e->getMessage();
                } finally {
                    $lock->release((int) $cart->id);
                }

                if ($error !== null) {
                    $this->displayError(null, $error);

                    return;
                }
            }
        } else {
            $this->module->currentOrder = $id_order_cart;
        }

        if ($this->attempt !== null) {
            $this->checkout->setReference((string) $this->attempt['reference']);
        } else {
            $order = new Order($this->module->currentOrder);
            $this->checkout->setReference($order->reference);
        }

        try {
            $this->checkout->setCheckout();
            if ($this->attempt !== null) {
                (new RawPaymentAttemptRepository())->setAmount((int) $this->attempt['id_bk_payment_attempt'], $this->checkout->getAmountDebit());
            }
            if ($this->checkout->isVerifyRequired()) {
                $this->logger->logDebug('Start verify process');
                $this->checkout->startVerify(['cid' => (int) $cart->id_customer, 'cart' => (int) $cart->id]);
            } else {
                $this->logger->logDebug('Start the payment process');
                $this->checkout->startPayment();
            }
        } catch (Exception $e) {
            $this->logger->logError('Set checkout info: ', $e->getMessage());
            $this->displayError(null, $e->getMessage());

            return;
        }
    }

    private function setCheckoutProperties()
    {
        $this->checkout->platformName = 'PrestaShop';
        $this->checkout->platformVersion = _PS_VERSION_;
        $this->checkout->moduleSupplier = $this->module->author;
        $this->checkout->moduleName = $this->module->name;
        $this->checkout->moduleVersion = $this->module->version;
    }

    private function setCheckoutUrls()
    {
        $this->checkout->returnUrl = $this->context->link->getModuleLink('buckaroo3', 'userreturn', [], true);
        $this->checkout->pushUrl = $this->context->link->getModuleLink('buckaroo3', 'return', [], true);
    }

    /**
     * Whether this payment creates the order only after a successful payment. A verification
     * (iDIN) has no order, and a remainder after a giftcard keeps the order-first flow.
     */
    private function usesOrderAfterPayment(string $payment_method, Cart $cart): bool
    {
        if ($this->checkout->isVerifyRequired()) {
            return false;
        }

        $hasGiftcardPayment = false;
        try {
            $hasGiftcardPayment = (new BuckarooGroupTransactionService())->getAlreadyPaid((int) $cart->id) > 0;
        } catch (Throwable $e) {
            // No giftcard data: treat the cart as without a giftcard payment.
        }

        return OrderAfterPayment::appliesTo($payment_method, $hasGiftcardPayment);
    }

    private function handleSuccessfulRequest($cartId, $customer)
    {
        $response = $this->checkout->getResponse();
        $this->logger->logDebug('Request succeeded');

        if ($this->attempt !== null) {
            $this->handleAttemptResponse((int) $cartId, $customer, $response);

            return;
        }

        if ($this->checkout->isRedirectRequired()) {
            $this->storeKlarnaDataRequestKey($response);
            $this->setCartCookie($cartId);
            $this->logger->logDebug('Redirecting ... ');
            $this->checkout->doRedirect();
            exit;
        }

        if ($response->hasSucceeded()) {
            $this->processSuccessfulPayment($cartId, $customer, $response);
        } else {
            $this->processFailedPayment($cartId, $response);
        }
    }

    private function processSuccessfulPayment($cartId, $customer, $response)
    {
        $this->logger->logInfo('Payment request succeeded. Wait push message!');
        $id_order = $this->module->currentOrder;

        $responseData = $response->getResponse();
        $transactionKey = $responseData ? trim((string) $responseData->getTransactionKey()) : '';
        $this->createTransactionMessage($id_order, 'Transaction Key: ' . $transactionKey);

        $method = Tools::strtolower(trim((string) Tools::getValue('method', '')));
        if ($transactionKey !== '' && in_array($method, ['sepadirectdebit', 'transfer', 'payperemail'], true)) {
            $this->storeTransactionKeyOnOrderPayment((int) $id_order, $transactionKey);
        }

        if ($response->payment_method == 'SepaDirectDebit') {
            $this->processSepaDirectDebit($id_order, $responseData);
        }

        if ($response->payment_method == 'transfer' && !empty($response->consumerMessage['HtmlText'])) {
            $this->context->cookie->__set('HtmlText', $response->consumerMessage['HtmlText']);
        }

        // If a giftcard was applied before this payment, record it on the order now. A paid
        // response is booked only for the currency and amount of the order (BTI-1718).
        $paidReply = $response->isPaid() && $this->replyMatchesOrderUnderLock($response, new Order((int) $id_order)) ? $response : null;
        $this->prepareOrderPaymentsBeforePaidStatus((int) $id_order, $paidReply);
        (new ReturnSession($this->context->cookie))->finish((int) $cartId);
        $this->clearGiftcardCookies();

        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $cartId,
            'id_module' => $this->module->id,
            'id_order' => $id_order,
            'key' => $customer->secure_key,
            'success' => 'true',
            'response_received' => $response->payment_method,
        ]));
    }

    /**
     * Order after payment: no order exists yet. A redirect sends the customer to Buckaroo;
     * a direct paid response creates the order now. A pending response waits for the push.
     */
    private function handleAttemptResponse(int $cartId, $customer, $response): void
    {
        $attempts = new RawPaymentAttemptRepository();
        $attemptId = (int) $this->attempt['id_bk_payment_attempt'];
        $responseData = $response->getResponse();
        $transactionKey = $responseData ? trim((string) $responseData->getTransactionKey()) : '';

        if ($this->checkout->isRedirectRequired()) {
            $attempts->markPending($attemptId, $transactionKey);
            $this->freezePaidCart($cartId);
            $this->logger->logDebug('Redirecting ... ');
            $this->checkout->doRedirect();
            exit;
        }

        if (!$response->hasSucceeded()) {
            $attempts->markFailed($attemptId, $transactionKey);
            $this->processFailedPayment($cartId, $response);

            return;
        }

        if (!$response->isPaid()) {
            // Accepted but not final: the push creates the order once the payment is confirmed.
            $attempts->markPending($attemptId, $transactionKey);
            $this->freezePaidCart($cartId);
            $this->clearGiftcardCookies();
            $this->redirectToPending($cartId);
        }

        $result = $this->createOrderForAttempt($this->attempt, $this->checkout->getAmountDebit(), $transactionKey);
        if ($result === null) {
            // The payment succeeded; the push creates the order when it arrives.
            $this->freezePaidCart($cartId);
            $this->redirectToPending($cartId);
        }

        $id_order = (int) $result['id_order'];
        if ($transactionKey !== '') {
            $this->createTransactionMessage($id_order, 'Transaction Key: ' . $transactionKey);
        }
        if (!$result['duplicate']
            && $result['amount_matches']
            // BTI-1718: checked before the payment is booked.
            && $this->replyMatchesOrderUnderLock($response, new Order($id_order))
        ) {
            // Paid directly (express wallets): book the payment with its transaction key and
            // mark the order paid now, like a successful return. The push then finds it paid.
            $this->recordDirectPayment(
                $id_order,
                $transactionKey,
                $this->checkout->getAmountDebit(),
                (string) $this->attempt['payment_method']
            );
            $this->markOrderPaidAfterSuccessfulReturn($id_order, $response);
        } else {
            // Another payment created the order, or the amount or currency differs: only record the totals.
            // This payment is not booked on the order (BTI-1718).
            $this->prepareOrderPaymentsBeforePaidStatus($id_order);
        }
        (new ReturnSession($this->context->cookie))->finish((int) $cartId);
        $this->clearGiftcardCookies();

        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $cartId,
            'id_module' => $this->module->id,
            'id_order' => $id_order,
            'key' => $customer->secure_key,
            'success' => 'true',
            'response_received' => $response->payment_method,
        ]));
    }

    private function redirectToPending(int $cartId): void
    {
        Tools::redirect($this->context->link->getModuleLink('buckaroo3', 'userreturn', [
            'bk_state' => (new ReturnStateSigner(_COOKIE_KEY_))->sign($cartId, ReturnStateSigner::OUTCOME_PENDING, '', $this->checkout->returnToken),
        ], true));
        exit;
    }

    /**
     * The payment is still open: keep the paid cart as it is and let the session work on a
     * copy, so changes in another tab never reach the order. Express wallets keep their cart.
     */
    private function freezePaidCart(int $cartId): void
    {
        if ($this->isExpressPayment) {
            $this->setCartCookie($cartId);

            return;
        }

        $copy = (new PaidCartGuard($this->context))->moveSessionToCopy(new Cart($cartId));
        if ($copy === null) {
            $this->logger->logError('Cart ' . $cartId . ' could not be copied; the session keeps the paid cart');
            $this->setCartCookie($cartId);

            return;
        }

        $this->logger->logInfo('Paid cart ' . $cartId . ' kept unchanged; session continues with cart ' . (int) $copy->id);
    }

    private function processSepaDirectDebit($id_order, $responseData)
    {
        // The SDK returns the service parameter names in lower case.
        $parameters = $responseData->getServiceParameters();
        if (!empty($parameters['mandatereference'])) {
            $this->createTransactionMessage($id_order, 'MandateReference: ' . $parameters['mandatereference']);
        }
        if (!empty($parameters['mandatedate'])) {
            $this->createTransactionMessage($id_order, 'MandateDate: ' . $parameters['mandatedate']);
        }
    }

    private function processFailedPayment($cartId, $response)
    {
        $this->logger->logInfo('Payment request failed/canceled');

        $this->setCartCookie($cartId);

        if ($response->isValid()) {
            $this->updateOrderHistory($response);
        }

        $msg = $response->statusmessage ?: $this->module->l(
            'Your payment was unsuccessful. Please try again or choose another payment method.'
        );

        $redirectUrl = $this->context->link->getPageLink(
            'order',
            null,
            null,
            ['step' => 3] + CheckoutErrorNotice::forQuery($this->context->cookie, (string) $msg)
        );

        Tools::redirect($redirectUrl);
    }

    private function updateOrderHistory($response)
    {
        $this->logger->logDebug('Payment request valid');
        $id_order = Order::getIdByCartId($response->getCartId());
        if ($id_order) {
            $this->updateOrderStatus($response, $id_order);
        } else {
            $this->logger->logDebug('Find order by cart ID', 'Order not found.');
        }
    }

    private function updateOrderStatus($response, $id_order)
    {
        $this->logger->logDebug('Find order by cart ID', 'Order found. ID: ' . $id_order);
        $this->logger->logInfo('Update order history with status: ' . Buckaroo3::resolveStatusCode($response->status));

        // A paid response changes the order only for its currency and amount (BTI-1718).
        if ($response->isPaid() && !$this->replyMatchesOrderUnderLock($response, new Order((int) $id_order))) {
            return;
        }

        // Under the order lock and the transition table, like the push and the return (BTI-1720).
        // No customer email here, as before: the push of the payment notifies the customer.
        $this->updatePendingOrderStatus(
            (int) $id_order,
            (int) Buckaroo3::resolveStatusCode($response->status),
            false,
            OrderStateTransition::CHANNEL_RETURN,
            null,
            $response->isPaid(),
            false
        );
    }

    private function handleFailedRequest($cartId)
    {
        // It is possible that no payment response is available (e.g. when
        // the underlying Buckaroo SDK fails before returning a response).
        // In that case, we must gracefully fall back instead of causing a
        // fatal error by calling methods on null, and surface a clear error
        // back to the checkout page.
        $response = null;
        if ($this->checkout) {
            $response = $this->checkout->getResponse();
        }

        $this->logger->logDebug('Request not succeeded');

        if ($this->attempt !== null) {
            (new RawPaymentAttemptRepository())->markFailed((int) $this->attempt['id_bk_payment_attempt']);
        }

        $this->setCartCookie($cartId);

        $msg = $this->module->l(
            'Your payment was unsuccessful. Please try again or choose another payment method.'
        );

        if ($response instanceof Response && $response->getResponse() instanceof TransactionResponse) {
            $error = $response->getSomeError();
            if (!empty($error)) {
                $this->logger->logInfo('Buckaroo error', $error);
                $msg = $error;
            }
        }

        // Back to PrestaShop checkout payment step with an error message
        $redirectUrl = $this->context->link->getPageLink(
            'order',
            null,
            null,
            ['step' => 3] + CheckoutErrorNotice::forQuery($this->context->cookie, (string) $msg)
        );

        Tools::redirect($redirectUrl);
    }

    private function storeKlarnaDataRequestKey($response): void
    {
        $method = Tools::strtolower(trim((string) Tools::getValue('method', '')));
        if ($method !== 'klarna') {
            return;
        }

        $responseData = $response->getResponse();
        $dataRequestKey = $responseData ? trim((string) $responseData->getTransactionKey()) : '';
        if ($dataRequestKey === '') {
            return;
        }

        $id_order = (int) $this->module->currentOrder;
        $this->createTransactionMessage($id_order, Buckaroo\PrestaShop\Src\Klarna\ReservationKey::message($dataRequestKey));
        // Klarna capture and reservation handling expect the key on the booked payment.
        $this->storeTransactionKeyOnOrderPayment($id_order, $dataRequestKey, true);
    }

    private function createTransactionMessage($orderId, $messageString)
    {
        $message = new Message();
        $message->id_order = $orderId;
        $message->message = $messageString;
        $message->add();
    }

    private function storeTransactionKeyOnOrderPayment(int $orderId, string $transactionKey, bool $bookOrderTotal = false): void
    {
        if ($orderId <= 0 || $transactionKey === '') {
            return;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $payments = OrderPayment::getByOrderReference($order->reference);
        if (!is_array($payments)) {
            $payments = [];
        }

        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id !== '') {
                continue;
            }

            $payment->transaction_id = $transactionKey;
            $payment->update();

            return;
        }

        // Pending states (Awaiting for Remote payment) do not create OrderPayment
        // during validateOrder. Add one so the key is visible on Order Details.
        // Nothing is collected yet, so it books no amount; the paid push does.
        $payment = new OrderPayment();
        $payment->order_reference = $order->reference;
        $payment->id_currency = (int) $order->id_currency;
        $payment->conversion_rate = (float) ($order->conversion_rate ?: 1);
        $payment->amount = $bookOrderTotal ? (float) $order->total_paid_tax_incl : 0;
        $payment->payment_method = $order->payment ?: 'buckaroo3';
        $payment->transaction_id = $transactionKey;
        $payment->add();
    }

    private function setCartCookie($cartId)
    {
        $orderId = Order::getIdByCartId($cartId);

        if ($orderId) {
            $oldCart = new Cart($cartId);
            $duplication = $oldCart->duplicate();

            if ($duplication && Validate::isLoadedObject($duplication['cart']) && $duplication['success']) {
                $this->context->cookie->__set('id_cart', $duplication['cart']->id);
                $this->context->cookie->write();
            } else {
                $this->logger->logError('Cart duplication failed');
            }
        } else {
            $this->context->cookie->__set('id_cart', (int) $cartId);
            $this->context->cookie->write();
        }
    }

    private function cartHasProducts(Cart $cart): bool
    {
        return (int) $cart->nbProducts() > 0;
    }

    private function cartAddressesAreValid(Cart $cart): bool
    {
        return $this->isValidAddressId($cart->id_address_delivery, 'delivery')
            && $this->isValidAddressId($cart->id_address_invoice, 'invoice');
    }

    private function isValidAddressId($addressId, $type): bool
    {
        if (!Validate::isUnsignedId($addressId)) {
            $this->logger->logError(sprintf('Invalid %s address ID supplied: %s', $type, $addressId));

            return false;
        }

        $address = new Address($addressId);
        if (!Validate::isLoadedObject($address) || (property_exists($address, 'deleted') && $address->deleted)) {
            $this->logger->logError(sprintf('Unable to load %s address with ID %s', $type, $addressId));

            return false;
        }

        return true;
    }

    private function duplicateCartForRetry(Cart $cart): bool
    {
        $oldCart = new Cart($cart->id);
        $duplication = $oldCart->duplicate();

        if ($duplication && Validate::isLoadedObject($duplication['cart']) && $duplication['success']) {
            $this->context->cookie->__set('id_cart', $duplication['cart']->id);
            $this->context->cart = $duplication['cart'];
            $this->context->cookie->write();

            return true;
        }

        $this->handleInvalidCart($cart, 'Failed to duplicate cart for retry.');

        return false;
    }

    /**
     * A giftcard charged before the customer switched the shop currency does not count
     * towards the cart (BTI-1718). Ask them to switch back instead of charging the full total.
     */
    private function hasGiftcardsInCartCurrency(Cart $cart): bool
    {
        $otherCurrency = (new BuckarooGroupTransactionService())->getOtherGiftcardCurrency((int) $cart->id);
        if ($otherCurrency === null) {
            return true;
        }

        $this->logger->logError('Giftcard of cart ' . (int) $cart->id . ' was charged in ' . $otherCurrency . '; payment not started');
        $this->redirectToCheckoutStep(3, sprintf(
            $this->module->l('A giftcard on this order was paid in %s. Please switch the shop currency back to %s to complete your order.'),
            $otherCurrency,
            $otherCurrency
        ));

        return false;
    }

    private function redirectToCheckoutStep(int $step, ?string $message = null): void
    {
        if ($message !== null) {
            $params = ['step' => $step] + CheckoutErrorNotice::forQuery($this->context->cookie, $message);
            $url = $this->context->link->getPageLink('order', null, null, $params);
            Tools::redirect($url);
        }

        Tools::redirect('index.php?controller=order&step=' . (int) $step);
    }
}
