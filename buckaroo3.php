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
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'buckaroo3/vendor/autoload.php';
require_once _PS_MODULE_DIR_ . 'buckaroo3/api/paymentmethods/responsefactory.php';
require_once _PS_MODULE_DIR_ . 'buckaroo3/controllers/front/common.php';
include_once _PS_MODULE_DIR_ . 'buckaroo3/api/corelogger.php';

use Buckaroo\BuckarooClient;
use Buckaroo\PrestaShop\Classes\Issuers\PayByBank as IssuersPayByBank;
use Buckaroo\PrestaShop\Src\ApplePay\DomainAssociation;
use Buckaroo\PrestaShop\Src\ApplePay\ExpressSettings as ApplePayExpressSettings;
use Buckaroo\PrestaShop\Src\Config\Config;
use Buckaroo\PrestaShop\Src\Express\AbstractExpressSettings;
use Buckaroo\PrestaShop\Src\Express\ExpressCheckoutService;
use Buckaroo\PrestaShop\Src\Express\Wallet;
use Buckaroo\PrestaShop\Src\Form\Modifier\ProductFormModifier;
use Buckaroo\PrestaShop\Src\GooglePay\ExpressSettings as GooglePayExpressSettings;
use Buckaroo\PrestaShop\Src\Install\CookieSameSiteRestorer;
use Buckaroo\PrestaShop\Src\Install\DatabaseTableInstaller;
use Buckaroo\PrestaShop\Src\Install\DatabaseTableUninstaller;
use Buckaroo\PrestaShop\Src\Install\IdinColumnsRemover;
use Buckaroo\PrestaShop\Src\Install\Installer;
use Buckaroo\PrestaShop\Src\Install\Uninstaller;
use Buckaroo\PrestaShop\Src\PayPal\ExpressSettings as PayPalExpressSettings;
use Buckaroo\PrestaShop\Src\Refund\Settings as RefundSettings;
use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Repository\RawPaymentMethodRepository;
use Buckaroo\PrestaShop\Src\Service\BankTransferDetails;
use Buckaroo\PrestaShop\Src\Service\BuckarooClickToPayService;
use Buckaroo\PrestaShop\Src\Service\BuckarooFeeCalculator;
use Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService;
use Buckaroo\PrestaShop\Src\Service\BuckarooIdinService;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentService;
use Buckaroo\PrestaShop\Src\Service\CheckoutErrorNotice;
use Buckaroo\PrestaShop\Src\Service\DeferredOrderConfirmation;
use Buckaroo\PrestaShop\Src\Service\PaymentLabelResolver;
use Buckaroo\PrestaShop\Src\Service\PriceFormatter;
use PrestaShop\PrestaShop\Core\Localization\Exception\LocalizationException;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

class Buckaroo3 extends PaymentModule
{
    /**
     * Must match the literal assigned to $this->version in initializeModuleInfo(),
     * config.xml and composer.json. tests/Unit/Module/ModuleMetadataTest.php and
     * .github/scripts/validate-package.php fail when they drift apart.
     */
    public const MODULE_VERSION = '5.4.0';

    public $logger;

    /** @var string Module folder name used to build template paths */
    public $tpl_folder;

    /**
     * @var ContainerInterface|null
     */
    private $coreServiceContainer;

    /**
     * @var bool Guards against rebuilding the Click to Pay config per hook
     */
    private $clickToPayJsLoaded = false;

    /**
     * @var ApplePayExpressSettings|null
     */
    private $applePayExpressSettings;

    /**
     * @var GooglePayExpressSettings|null
     */
    private $googlePayExpressSettings;

    /**
     * @var PayPalExpressSettings|null
     */
    private $payPalExpressSettings;

    /**
     * @var PriceFormatter|null
     */
    private $priceFormatter;

    public function __construct()
    {
        $this->initializeModuleInfo();
        parent::__construct();
        $this->initializeLogger();
        $this->checkConfiguration();
    }

    private function initializeModuleInfo()
    {
        $this->name = 'buckaroo3';
        $this->tab = 'payments_gateways';
        // PrestaShop's validator and Module Manager read the version as a string literal.
        $this->version = '5.4.0';
        $this->author = 'Buckaroo';
        $this->need_instance = 1;
        $this->bootstrap = true;
        $this->module_key = '8d2a2f65a77a8021da5d5ffccc9bbd2b';
        // 1.7.8 is the first PrestaShop release that runs on PHP 7.4, the module's minimum.
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => '9.2.99'];
        $this->displayName = $this->l('Buckaroo Payments');
        $this->description = $this->l('Buckaroo Payment module. Compatible with PrestaShop 1.7.8 up to 9.2.x');
        $this->confirmUninstall = $this->l('Are you sure you want to delete Buckaroo Payments module?');
        $this->tpl_folder = 'buckaroo3';
    }

    private function initializeLogger()
    {
        $this->logger = new CoreLogger('');
    }

    /**
     * Human readable label of the payment method behind a push/return response.
     *
     * The module display name is intentionally never touched: PrestaShop uses it
     * for the Module Manager and regenerates config.xml from it. Callers that need
     * a response-specific label ask for it here instead.
     *
     * @param object|null $response Buckaroo response; defaults to the current push/return request
     */
    public function getPaymentLabel($response = null): string
    {
        if ($response === null) {
            $response = ResponseFactory::getResponse();
        }

        return (new PaymentLabelResolver(new RawPaymentMethodRepository()))
            ->resolve($response, $this->l('Buckaroo Payments'));
    }

    /**
     * The request context PrestaShop assigned to this module instance.
     *
     * Module::$context is protected in the core; services and helpers that are
     * built without an injected context fall back to this accessor instead of
     * performing a static Context lookup.
     *
     * @return Context|null
     */
    public function getModuleContext()
    {
        return $this->context;
    }

    /**
     * Shared locale aware price formatter bound to the module context.
     */
    public function getPriceFormatter(): PriceFormatter
    {
        if ($this->priceFormatter === null) {
            $this->priceFormatter = new PriceFormatter($this->context);
        }

        return $this->priceFormatter;
    }

    private function checkConfiguration(): bool
    {
        $requiredConfigs = [
            'BUCKAROO_MERCHANT_KEY',
            'BUCKAROO_SECRET_KEY',
            'BUCKAROO_ORDER_STATE_DEFAULT',
            'BUCKAROO_ORDER_STATE_SUCCESS',
            'BUCKAROO_ORDER_STATE_FAILED',
        ];

        foreach ($requiredConfigs as $config) {
            if (!Configuration::get($config)) {
                $this->warning = $this->l('Missing required configuration: ') . $config;

                return false;
            }
        }

        return true;
    }

    /**
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     */
    public function hookDisplayAdminOrderMainBottom($params)
    {
        $order = new Order($params['id_order']);

        if ($order->module !== 'buckaroo3') {
            return;
        }

        /** @var Buckaroo\PrestaShop\Src\Refund\Admin\Provider $refundProvider */
        $refundProvider = $this->get('buckaroo.refund.admin.provider');
        $refunds = $refundProvider->get($order);
        $this->context->smarty->assign($refunds);

        $buckarooFeeData = (new RawBuckarooFeeRepository())->getFeeByOrderId($order->id);

        // Ensure that $buckarooFeeData is an array
        if (!is_array($buckarooFeeData)) {
            $buckarooFeeData = [
                'buckaroo_fee_tax_excl' => 0,
                'buckaroo_fee_tax_incl' => 0,
                'buckaroo_fee_tax' => 0,
            ];
        } else {
            $buckarooFeeData['buckaroo_fee_tax'] = $buckarooFeeData['buckaroo_fee_tax_incl'] - $buckarooFeeData['buckaroo_fee_tax_excl'];
        }

        /** @var Symfony\Component\HttpFoundation\Session\SessionInterface $session */
        $session = $this->get('buckaroo.session');
        /** @var Symfony\Component\Routing\RouterInterface $router */
        $router = $this->get('prestashop.router');
        $feeSessionKey = 'buckaroo_include_fee_' . $order->id;

        $currency = new Currency($order->id_currency);
        $priceFormatter = $this->getPriceFormatter();
        $currencyIsoCode = !empty($currency->iso_code) ? (string) $currency->iso_code : null;

        $this->context->smarty->assign([
            // Numeric values stay available for conditions; display values are formatted here.
            'buckaroo_fee' => $buckarooFeeData,
            'buckaroo_fee_display' => [
                'tax_excl' => $priceFormatter->format($buckarooFeeData['buckaroo_fee_tax_excl'], $currencyIsoCode),
                'tax' => $priceFormatter->format($buckarooFeeData['buckaroo_fee_tax'], $currencyIsoCode),
                'tax_incl' => $priceFormatter->format($buckarooFeeData['buckaroo_fee_tax_incl'], $currencyIsoCode),
            ],
            'currency' => $currency,
            'buckaroo_fee_refunded' => !empty($buckarooFeeData['fee_refunded']),
            'buckaroo_fee_flag_set' => $session->has($feeSessionKey),
            'buckaroo_set_fee_flag_url' => $router->generate('buckaroo_set_refund_fee_flag'),
        ]);

        $klarnaReservation = '';
        /** @var Buckaroo\PrestaShop\Src\Klarna\ReservationService $klarnaReservationService */
        $klarnaReservationService = $this->get('buckaroo.klarna.reservation');
        $klarnaData = $klarnaReservationService->getAdminData($order);
        if (is_array($klarnaData)) {
            $this->context->smarty->assign([
                'klarnaReservationKey' => $klarnaData['key'],
                'klarnaCancelSent' => $klarnaData['cancelSent'],
                'klarnaOrderId' => (int) $order->id,
                'klarnaCancelUrl' => $router->generate('buckaroo_klarna_cancel_reservation'),
                'klarnaExtendUrl' => $router->generate('buckaroo_klarna_extend_reservation'),
            ]);
            $klarnaReservation = $this->display(__FILE__, 'views/templates/hook/klarna-reservation.tpl');
        }

        return $this->display(__FILE__, 'views/templates/hook/payment-fee-table.tpl') .
            $klarnaReservation .
            $this->display(__FILE__, 'views/templates/hook/refund-hook.tpl');
    }

    public function hookDisplayOrderConfirmation(array $params)
    {
        $order = isset($params['objOrder']) ? $params['objOrder'] : null;
        $order = isset($params['order']) ? $params['order'] : $order;

        if (!$order) {
            return '';
        }

        $this->restoreCartAfterExpress($order);

        // The payment fee line is added to the presented order (hookActionPresentOrder).
        return '';
    }

    /**
     * Adds the stored Buckaroo payment fee to the presented order as a subtotal.
     *
     * Themes render the order subtotals themselves (order confirmation, order details),
     * so the fee line follows the theme markup without any theme-specific code.
     */
    public function hookActionPresentOrder(array $params)
    {
        if (!isset($params['presentedOrder']) || !($params['presentedOrder'] instanceof ArrayAccess)) {
            return;
        }

        $presentedOrder = $params['presentedOrder'];

        try {
            $details = $presentedOrder['details'];
            $orderId = isset($details['id']) ? (int) $details['id'] : 0;
            if ($orderId <= 0) {
                return;
            }

            $buckarooFeeData = (new RawBuckarooFeeRepository())->getFeeByOrderId($orderId);
            if (!is_array($buckarooFeeData) || (float) $buckarooFeeData['buckaroo_fee_tax_incl'] <= 0) {
                return;
            }

            $subtotals = $presentedOrder['subtotals'];
            if (!($subtotals instanceof ArrayAccess) || isset($subtotals['buckaroo_fee'])) {
                return;
            }

            // Same amounts as the order total, the Admin order page and the invoice.
            $amount = (new TaxConfiguration())->includeTaxes()
                ? (float) $buckarooFeeData['buckaroo_fee_tax_incl']
                : (float) $buckarooFeeData['buckaroo_fee_tax_excl'];

            $subtotals['buckaroo_fee'] = [
                'type' => 'buckaroo_fee',
                'label' => Configuration::get(Config::PAYMENT_FEE_FRONTEND_LABEL) ?: 'Payment Fee',
                'amount' => $amount,
                'value' => $this->getPriceFormatter()->format($amount, (string) $buckarooFeeData['currency']),
            ];
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo3: could not add the payment fee to the presented order: ' . $e->getMessage(), 2);
        }
    }

    private function calculateTax($cart, $fee)
    {
        $address = new Address($cart->id_address_invoice);
        $taxManager = TaxManagerFactory::getManager($address, (int) Configuration::get('PS_TAX'));
        $taxCalculator = $taxManager->getTaxCalculator();
        $taxRate = $taxCalculator->getTotalRate();
        $taxAmount = $fee * ($taxRate / 100);
        $feeInclTax = $fee + $taxAmount;

        return [
            'taxRate' => $taxRate,
            'taxAmount' => $taxAmount,
            'feeInclTax' => $feeInclTax,
        ];
    }

    /**
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     */
    public function install()
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        if (!parent::install()) {
            $this->_errors[] = $this->l('Unable to install module');

            return false;
        }

        if (!$this->runInstallers()) {
            return false;
        }

        (new RefundSettings())->install();
        $this->configureOrderStates();
        $this->installApplePayDomainAssociation();
        // The shop cookie SameSite setting is left as the merchant configured it.
        (new CookieSameSiteRestorer())->markHandled();

        return true;
    }

    private function runInstallers()
    {
        $databaseTableInstaller = new DatabaseTableInstaller();
        $coreInstaller = new Installer($this, $databaseTableInstaller);

        if (!$coreInstaller->install()) {
            $this->_errors = array_merge($this->_errors, $coreInstaller->getErrors());

            return false;
        }

        return true;
    }

    private function configureOrderStates()
    {
        $states = OrderState::getOrderStates((int) Configuration::get('PS_LANG_DEFAULT'));
        $currentStates = [];

        foreach ($states as $state) {
            $state = (object) $state;
            $currentStates[$state->id_order_state] = $state->name;
        }

        $defaultOrderState = $this->getOrCreateDefaultOrderState($currentStates);
        Configuration::updateValue('BUCKAROO_ORDER_STATE_DEFAULT', $defaultOrderState->id);
        Configuration::updateValue('BUCKAROO_ORDER_STATE_SUCCESS', Configuration::get('PS_OS_PAYMENT'));
        Configuration::updateValue('BUCKAROO_ORDER_STATE_FAILED', Configuration::get('PS_OS_CANCELED'));
    }

    private function getOrCreateDefaultOrderState($currentStates)
    {
        if (($state_id = array_search($this->l('Awaiting for Remote payment'), $currentStates)) === false) {
            return $this->createDefaultOrderState();
        }
        $defaultOrderState = new stdClass();
        $defaultOrderState->id = $state_id;

        return $defaultOrderState;
    }

    private function createDefaultOrderState()
    {
        $defaultOrderState = new OrderState();
        $defaultOrderState->name = [Configuration::get('PS_LANG_DEFAULT') => $this->l('Awaiting for Remote payment')];
        $defaultOrderState->module_name = $this->name;
        $defaultOrderState->send_email = false;
        $defaultOrderState->template = '';
        $defaultOrderState->invoice = false;
        $defaultOrderState->color = '#FFF000';
        $defaultOrderState->unremovable = false;
        $defaultOrderState->logable = false;

        if ($defaultOrderState->add()) {
            $this->copyLogo($defaultOrderState->id);
        }

        return $defaultOrderState;
    }

    private function copyLogo($stateId)
    {
        $source = dirname(__FILE__) . '/views/img/order-state.gif';
        $destination = dirname(__FILE__) . '/../../img/os/' . (int) $stateId . '.gif';
        if (!file_exists($destination)) {
            copy($source, $destination);
        }
    }

    public function uninstall()
    {
        if (!$this->runUninstallers()) {
            return false;
        }

        try {
            $refundSettingsService = $this->get('buckaroo.refund.settings');
            if ($refundSettingsService) {
                $refundSettingsService->uninstall();
            }
        } catch (Exception $e) {
            $this->_errors[] = 'Failed to uninstall buckaroo.refund.settings: ' . $e->getMessage();
        }

        return parent::uninstall();
    }

    private function runUninstallers()
    {
        $databaseTableUninstaller = new DatabaseTableUninstaller();
        $databaseIdinColumnsRemover = new IdinColumnsRemover();
        $uninstall = new Uninstaller($this, $databaseTableUninstaller, $databaseIdinColumnsRemover);

        if (!$uninstall->uninstall()) {
            $this->_errors[] = $uninstall->getErrors();

            return false;
        }

        return true;
    }

    public function hookDisplayBackOfficeHeader()
    {
        if (Tools::getValue('controller') == 'AdminModules' && Tools::getValue('configure') == 'buckaroo3') {
            $this->context->controller->addCSS($this->_path . 'views/css/buckaroo3.vue.css', 'all');
        }
        $this->context->controller->addCSS($this->_path . 'views/css/buckaroo3.admin.css', 'all');
    }

    /**
     * Get the core PrestaShop service container
     *
     * @return PrestaShop\PrestaShop\Adapter\SymfonyContainer|ContainerInterface|null
     */
    public function getCoreServiceContainer()
    {
        if ($this->coreServiceContainer instanceof ContainerInterface) {
            return $this->coreServiceContainer;
        }

        $container = $this->getModuleContainerIfAvailable();
        if ($container instanceof ContainerInterface) {
            $this->coreServiceContainer = $container;

            return $this->coreServiceContainer;
        }

        $container = $this->getContextControllerContainer();
        if ($container instanceof ContainerInterface) {
            $this->coreServiceContainer = $container;

            return $this->coreServiceContainer;
        }

        $container = $this->getKernelServiceContainer();
        if ($container instanceof ContainerInterface) {
            $this->coreServiceContainer = $container;

            return $this->coreServiceContainer;
        }

        $container = $this->getLegacySymfonyContainer();
        if ($container instanceof ContainerInterface) {
            $this->coreServiceContainer = $container;

            return $this->coreServiceContainer;
        }

        return null;
    }

    /**
     * @return ContainerInterface|null
     */
    private function getModuleContainerIfAvailable()
    {
        if (!method_exists($this, 'getContainer')) {
            return null;
        }

        try {
            $container = $this->getContainer();
            if ($container instanceof ContainerInterface) {
                return $container;
            }
        } catch (Throwable $exception) {
            $this->logContainerAccessIssue('Module::getContainer unavailable', $exception);
        }

        return null;
    }

    /**
     * @return ContainerInterface|null
     */
    private function getContextControllerContainer()
    {
        /** @var Controller|null $controller The controller is not set outside a regular page request */
        $controller = $this->context->controller;
        if (!is_object($controller) || !method_exists($controller, 'getContainer')) {
            return null;
        }

        try {
            $container = $controller->getContainer();
            if ($container instanceof ContainerInterface) {
                return $container;
            }
        } catch (Throwable $exception) {
            $this->logContainerAccessIssue('Context controller container unavailable', $exception);
        }

        return null;
    }

    /**
     * @return ContainerInterface|null
     */
    private function getKernelServiceContainer()
    {
        global $kernel;

        if ($kernel instanceof KernelInterface) {
            try {
                $container = $kernel->getContainer();
                if ($container instanceof ContainerInterface) {
                    return $container;
                }
            } catch (Throwable $exception) {
                $this->logContainerAccessIssue('Kernel::getContainer failed', $exception);
            }
        }

        return null;
    }

    /**
     * @return ContainerInterface|null
     */
    private function getLegacySymfonyContainer()
    {
        if (!class_exists('\PrestaShop\PrestaShop\Adapter\SymfonyContainer')) {
            return null;
        }

        try {
            $container = PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance();
            if ($container instanceof ContainerInterface) {
                return $container;
            }
        } catch (Throwable $exception) {
            $this->logContainerAccessIssue('SymfonyContainer::getInstance failed', $exception);
        }

        return null;
    }

    /**
     * @param string $serviceId
     *
     * @return mixed|null
     */
    private function getServiceFromAvailableContainers($serviceId)
    {
        if (method_exists($this, 'has')) {
            try {
                if ($this->has($serviceId)) {
                    return $this->get($serviceId);
                }
            } catch (Throwable $exception) {
                $this->logContainerAccessIssue(
                    sprintf('Unable to resolve "%s" via module container', $serviceId),
                    $exception
                );
            }
        }

        $coreContainer = $this->getCoreServiceContainer();
        if ($coreContainer instanceof ContainerInterface && $coreContainer->has($serviceId)) {
            try {
                return $coreContainer->get($serviceId);
            } catch (Throwable $exception) {
                $this->logContainerAccessIssue(
                    sprintf('Unable to resolve "%s" via core container', $serviceId),
                    $exception
                );
            }
        }

        return null;
    }

    /**
     * @param string $message
     * @param Throwable $exception
     */
    private function logContainerAccessIssue($message, Throwable $exception)
    {
        if (!defined('_PS_MODE_DEV_') || !_PS_MODE_DEV_) {
            return;
        }

        $logMessage = sprintf('Buckaroo: %s - %s', $message, $exception->getMessage());
        if (class_exists('\PrestaShopLogger')) {
            PrestaShopLogger::addLog($logMessage, 2);
        } else {
            error_log($logMessage);
        }
    }

    /**
     * Get CSRF token from token manager
     *
     * @return string
     */
    protected function getCsrfToken(): string
    {
        $tokenManager = $this->getServiceFromAvailableContainers('buckaroo.csrf.token_manager');
        if (!$tokenManager) {
            $tokenManager = $this->getServiceFromAvailableContainers('security.csrf.token_manager');
        }

        if (!$tokenManager) {
            return '';
        }

        $userProvider = $this->getServiceFromAvailableContainers('prestashop.user_provider');
        if (!$userProvider) {
            return '';
        }

        try {
            $token = $tokenManager->getToken($userProvider->getUsername())->getValue();
            if (!empty($token)) {
                return $token;
            }
        } catch (Throwable $exception) {
            $this->logContainerAccessIssue('Unable to generate CSRF token', $exception);
        }

        return '';
    }

    public function getContent()
    {
        $token = $this->getCsrfToken();

        if (empty($token)) {
            $token = Tools::getValue('_token');
            if (false === $token || empty($token)) {
                $token = Tools::getValue('token', '');
            }
        }

        $adminUrl = explode('?', $this->context->link->getAdminLink('AdminDashboard'))[0];
        $adminUrl = rtrim($adminUrl, '/');

        $this->context->smarty->assign([
            'pathApp' => $this->_path . 'views/js/buckaroo.vue.js',
            'baseUrl' => $this->context->shop->getBaseURL(true),
            'adminUrl' => $adminUrl,
            'token' => $token,
            'moduleVersion' => $this->version,
        ]);

        return $this->context->smarty->fetch('module:buckaroo3/views/templates/admin/app.tpl');
    }

    private function isActivated()
    {
        $websiteKey = Configuration::get('BUCKAROO_MERCHANT_KEY');
        $secretKey = Configuration::get('BUCKAROO_SECRET_KEY');

        return $this->active && $this->checkKeys($websiteKey, $secretKey);
    }

    private function checkKeys($websiteKey, $secretKey): bool
    {
        if (empty($websiteKey) || empty($secretKey)) {
            return false;
        }
        $buckarooClient = new BuckarooClient($websiteKey, $secretKey);

        return $buckarooClient->confirmCredential();
    }

    /**
     * Payment options shown in the checkout (PrestaShop 1.7+ payment API).
     *
     * @param array $params
     *
     * @return PaymentOption[]
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->isActivated()) {
            return [];
        }

        $cookie = new Cookie('ps');
        $cart = new Cart($params['cookie']->__get('id_cart'));
        $customer = new Customer($cart->id_customer);
        $cookie_id_lang = (int) $cookie->__get('id_lang');
        $id_lang = $cookie_id_lang ? $cookie_id_lang : (int) (Configuration::get('PS_LANG_DEFAULT'));
        $addresses = $customer->getAddresses($id_lang);
        $company = '';
        $vat = '';
        $firstNameBilling = '';
        $firstNameShipping = '';
        $lastNameBilling = '';
        $lastNameShipping = '';
        $phone = '';
        $phone_mobile = '';
        $phone_billing = '';
        $phone_mobile_billing = '';

        foreach ($addresses as $address) {
            if ($address['id_address'] == $cart->id_address_delivery) {
                $phone = $address['phone'];
                $phone_mobile = $address['phone_mobile'];
                $firstNameShipping = $address['firstname'];
                $lastNameShipping = $address['lastname'];
            }
            if ($address['id_address'] == $cart->id_address_invoice) {
                $company = $address['company'];
                $vat = $address['vat_number'];
                $phone_billing = $address['phone'];
                $phone_mobile_billing = $address['phone_mobile'];
                $firstNameBilling = $address['firstname'];
                $lastNameBilling = $address['lastname'];
            }
        }
        $phone_afterpay_shipping = '';
        if (!empty($phone_mobile)) {
            $phone_afterpay_shipping = $phone_mobile;
        }
        if (empty($phone_afterpay_shipping) && !empty($phone)) {
            $phone_afterpay_shipping = $phone;
        }

        $phone_afterpay_billing = '';

        if (!empty($phone_mobile_billing)) {
            $phone_afterpay_billing = $phone_mobile_billing;
        } elseif (!empty($phone_billing)) {
            $phone_afterpay_billing = $phone_billing;
        }

        $address_differ = 0;

        if ($cart->id_address_delivery != $cart->id_address_invoice) {
            if ($lastNameShipping == $lastNameBilling
                && $firstNameShipping == $firstNameBilling) {
                $address_differ = 2;
            } else {
                $address_differ = 1;
            }
        }

        $buckarooConfigService = $this->getBuckarooConfigService();
        /** @var BuckarooPaymentService $buckarooPaymentService */
        $buckarooPaymentService = $this->get('buckaroo.config.api.payment.service');

        try {
            /** @var Buckaroo\PrestaShop\Classes\CapayableIn3 $capayableIn3 */
            $capayableIn3 = $this->get('buckaroo.classes.issuers.capayableIn3');
            $this->context->smarty->assign(
                [
                    'address_differ' => $address_differ,
                    'this_path' => $this->_path,
                    'customer_gender' => $customer->id_gender,
                    'customer_name' => $customer->firstname . ' ' . $customer->lastname,
                    'customer_email' => $customer->email,
                    'customer_birthday' => explode('-', $customer->birthday),
                    'customer_company' => $company,
                    'customer_vat' => $vat,
                    'phone' => $phone,
                    'phone_mobile' => $phone_mobile,
                    'phone_afterpay_shipping' => $phone_afterpay_shipping,
                    'phone_afterpay_billing' => $phone_afterpay_billing,
                    'total' => $cart->getOrderTotal(true, 3),
                    'country' => Country::getIsoById(Tools::getCountry()),
                    'afterpay_show_coc' => $buckarooPaymentService->showAfterpayCoc($cart),
                    'billink_show_coc' => $buckarooPaymentService->showBillinkCoc($cart),
                    'paybybankIssuers' => (new IssuersPayByBank($this->context))->get(),
                    'payByBankDisplayMode' => $buckarooConfigService->getConfigValue('paybybank', 'display_type'),
                    'creditcardIssuers' => $buckarooConfigService->getActiveCreditCards(),
                    'creditCardDisplayMode' => $buckarooConfigService->getConfigValue('creditcard', 'display_type'),
                    'giftCardDisplayMode' => $buckarooConfigService->getConfigValue('giftcard', 'display_in_checkout'),
                    'in3Method' => $capayableIn3->getMethod(),
                    'buckaroo_idin_test' => $buckarooConfigService->getConfigValue('idin', 'mode'),
                    'houseNumbersAreValid' => $buckarooPaymentService->areHouseNumberValidForCountryDE($cart),
                    'clickToPayConfigured' => $this->getBuckarooClickToPayService()->isConfigured(),
                ]
            );
        } catch (Exception $e) {
            $this->logger->logError('Buckaroo3::hookPaymentOptions - ' . $e->getMessage());
        }

        $this->ensureBuckarooJsLoaded();

        return $buckarooPaymentService->getPaymentOptions($cart);
    }

    /**
     * Ensure Buckaroo JavaScript is loaded and JS variables are defined
     */
    private function ensureBuckarooJsLoaded()
    {
        // Resolve gift card inline data separately so that a failure here
        // never prevents the core JS variables (buckarooAjaxUrl, buckarooFees)
        // from being registered.
        $alreadyPaidData = [
            'alreadyPaid' => 0,
            'remainingAmount' => 0,
            'giftcardItems' => [],
            'currencySign' => $this->context->currency ? $this->context->currency->sign : '',
            'cartTotal' => 0,
        ];
        try {
            /** @var Cart|null $cart The context has no cart outside a shop page request */
            $cart = $this->context->cart;
            if ($cart) {
                $cartTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
                $alreadyPaidData['cartTotal'] = $cartTotal;
                $giftcardAmounts = $this->getGiftcardCheckoutAmounts($cart);
                $alreadyPaidData['alreadyPaid'] = $giftcardAmounts['already_paid'];
                $alreadyPaidData['remainingAmount'] = $giftcardAmounts['remaining'];
                $alreadyPaidData['giftcardItems'] = $this->getGiftcardDisplayItems($cart);
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo: giftcard data error in ensureBuckarooJsLoaded() - ' . $e->getMessage(), 2);
        }

        try {
            Media::addJsDef([
                'buckarooAjaxUrl' => $this->context->link->getModuleLink('buckaroo3', 'ajax'),
                'buckarooFees' => $this->getBuckarooFeeService()->getBuckarooFees(),
                'paymentFeeLabel' => Configuration::get(Config::PAYMENT_FEE_FRONTEND_LABEL) ?: 'Payment Fee',
                'buckarooMessages' => [
                    'validation' => [
                        'date' => $this->l('Please enter correct birthdate date'),
                        'required' => $this->l('Field is required'),
                        'bank' => $this->l('Please select your bank'),
                        'agreement' => $this->l('Please accept licence agreements'),
                        'iban' => $this->l('A valid IBAN is required'),
                        'age' => $this->l('You must be at least 18 years old'),
                    ],
                ],
                'buckarooAlreadyPaidData' => $alreadyPaidData,
                'buckarooAlreadyPaidLabels' => [
                    'paidWith' => $this->l('Paid with Giftcard'),
                    'remaining' => $this->l('Remaining Amount'),
                ],
            ]);

            $jsPath = 'modules/' . $this->name . '/views/js/buckaroo.js';

            /** @var FrontController|null $controller The controller is not set outside a regular page request */
            $controller = $this->context->controller;
            if ($controller) {
                $controller->registerJavascript(
                    'module-buckaroo3',
                    $jsPath,
                    [
                        'position' => 'bottom',
                        'priority' => 200,
                    ]
                );
                $controller->registerJavascript(
                    'module-buckaroo3-already-paid',
                    'modules/' . $this->name . '/views/js/already-paid.js',
                    [
                        'position' => 'bottom',
                        'priority' => 210,
                    ]
                );

                $this->ensureClickToPayJsLoaded();
            } else {
                PrestaShopLogger::addLog('Buckaroo: ERROR - No controller available to register script', 3);
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo: ERROR in ensureBuckarooJsLoaded() - ' . $e->getMessage(), 3);
        }
    }

    /**
     * Load the Buckaroo SDK and the Click to Pay Drop-in UI integration, but
     * only when the method is enabled and fully configured, so shops that do
     * not offer Click to Pay never pull in the remote SDK.
     */
    private function ensureClickToPayJsLoaded()
    {
        // Three hooks call ensureBuckarooJsLoaded() on a checkout page, and
        // building the Drop-in UI config loads the address, currency and cart
        // tax rate. Only do that once per request.
        if ($this->clickToPayJsLoaded) {
            return;
        }

        try {
            /** @var Cart|null $cart The context has no cart outside a shop page request */
            $cart = $this->context->cart;
            $clickToPayService = $this->getBuckarooClickToPayService();

            if (!$cart
                || !$this->isPaymentModeActive(BuckarooClickToPayService::METHOD_NAME)
                || !$clickToPayService->isConfigured()
            ) {
                return;
            }

            $this->clickToPayJsLoaded = true;

            Media::addJsDef([
                'buckarooClickToPayConfig' => array_merge(
                    $clickToPayService->getCheckoutConfig($cart),
                    [
                        'tokenUrl' => $this->context->link->getModuleLink($this->name, 'clicktopaytoken'),
                        'token' => Tools::getToken(false),
                        'messages' => [
                            'initError' => $this->l('An error occurred, please try another payment method or try again later.'),
                            'acceptTerms' => $this->l('Please accept the terms of service to complete your payment.'),
                        ],
                    ]
                ),
            ]);

            $this->context->controller->registerJavascript(
                'module-buckaroo3-sdk',
                $clickToPayService->getSdkScriptUrl(),
                [
                    'server' => 'remote',
                    'position' => 'bottom',
                    'priority' => 190,
                ]
            );
            $this->context->controller->registerJavascript(
                'module-buckaroo3-clicktopay',
                'modules/' . $this->name . '/views/js/buckaroo-clicktopay.js',
                [
                    'position' => 'bottom',
                    'priority' => 220,
                ]
            );
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo: ERROR in ensureClickToPayJsLoaded() - ' . $e->getMessage(), 3);
        }
    }

    /**
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     * @throws LocalizationException
     */
    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return;
        }
        if (Tools::getValue('response_received') || (Tools::getValue('id_order') && Tools::getValue('success'))) {
            $order = new Order(Tools::getValue('id_order'));
            $price = $this->formatPrice($order->getOrdersTotalPaid());
            $isGuest = $this->context->customer->is_guest || !$this->context->customer->id;

            if (Tools::getValue('response_received') == 'transfer') {
                $this->context->smarty->assign([
                    'is_guest' => $isGuest,
                    'order' => $order,
                    'price' => $price,
                    'transfer_details' => BankTransferDetails::fromHtml((string) $this->context->cookie->__get('HtmlText')),
                ]);

                return $this->display(__FILE__, 'payment_return_redirectsuccess.tpl');
            }
            $this->context->smarty->assign([
                'is_guest' => $isGuest,
                'order' => $order,
                'price' => $price,
            ]);

            return $this->display(__FILE__, 'payment_return_success.tpl');
        }
        Tools::redirect('index.php?fc=module&module=buckaroo3&controller=error');
        exit;
    }

    public function hookDisplayHeader()
    {
        /** @var Controller|null $controller The controller is not set outside a regular page request */
        $controller = $this->context->controller;
        if ($controller && in_array($controller->php_self, ['order', 'order-opc'])) {
            $this->ensureBuckarooJsLoaded();
        }

        $errorCode = (string) Tools::getValue(CheckoutErrorNotice::QUERY_PARAMETER);
        if (Tools::getValue('controller') === 'order' && $errorCode !== '') {
            $msg = CheckoutErrorNotice::resolve(
                $this->context->cookie,
                $errorCode,
                $this->l('Your payment was unsuccessful. Please try again or choose another payment method.')
            );
            Media::addJsDef(['buckaroo_error_msg' => $msg]);

            $this->context->controller->registerJavascript(
                'module-buckaroo-error',
                'modules/' . $this->name . '/views/js/buckaroo-error.js',
                ['position' => 'bottom', 'priority' => 150]
            );
        }

        $this->context->controller->addCSS($this->_path . 'views/css/buckaroo3.css', 'all');

        $placement = $this->getExpressPlacementForPage();
        if ($placement !== null) {
            if ($this->canShowExpress($this->getApplePayExpressSettings(), $placement)) {
                $this->registerApplePayExpressAssets();
            }
            if ($this->canShowExpress($this->getGooglePayExpressSettings(), $placement)) {
                $this->registerGooglePayExpressAssets();
            }
            if ($this->canShowExpress($this->getPayPalExpressSettings(), $placement)) {
                $this->registerPayPalExpressAssets();
            }
        }
    }

    /**
     * Hook executed at the top of the payment section
     * This is a good place to ensure JS is loaded on checkout page
     */
    public function hookDisplayPaymentTop()
    {
        $this->ensureBuckarooJsLoaded();

        return $this->renderExpressButtons(AbstractExpressSettings::PLACEMENT_CHECKOUT) . $this->renderGiftcardAlreadyPaidBlock();
    }

    /**
     * Express buttons on the product page, for the selected product,
     * combination and quantity.
     */
    public function hookDisplayProductAdditionalInfo($params)
    {
        $product = $params['product'] ?? null;
        if ($product === null || empty($product['add_to_cart_url'])) {
            return '';
        }

        return $this->renderExpressButtons(
            AbstractExpressSettings::PLACEMENT_PRODUCT,
            (int) $product['id_product'],
            !empty($product['is_virtual'])
        );
    }

    /**
     * Express buttons on the cart page, below the checkout button.
     */
    public function hookDisplayExpressCheckout($params)
    {
        return $this->renderExpressButtons(AbstractExpressSettings::PLACEMENT_CART);
    }

    public function getApplePayExpressSettings(): ApplePayExpressSettings
    {
        if ($this->applePayExpressSettings === null) {
            $this->applePayExpressSettings = new ApplePayExpressSettings(
                $this->getBuckarooConfigService()->getConfigArrayForMethod(ApplePayExpressSettings::METHOD_NAME)
            );
        }

        return $this->applePayExpressSettings;
    }

    public function getGooglePayExpressSettings(): GooglePayExpressSettings
    {
        if ($this->googlePayExpressSettings === null) {
            $this->googlePayExpressSettings = new GooglePayExpressSettings(
                $this->getBuckarooConfigService()->getConfigArrayForMethod(GooglePayExpressSettings::METHOD_NAME)
            );
        }

        return $this->googlePayExpressSettings;
    }

    public function getPayPalExpressSettings(): PayPalExpressSettings
    {
        if ($this->payPalExpressSettings === null) {
            $this->payPalExpressSettings = new PayPalExpressSettings(
                $this->getBuckarooConfigService()->getConfigArrayForMethod(PayPalExpressSettings::METHOD_NAME)
            );
        }

        return $this->payPalExpressSettings;
    }

    /**
     * @return AbstractExpressSettings[] the wallets with an express button
     */
    private function getExpressSettings(): array
    {
        return [$this->getApplePayExpressSettings(), $this->getGooglePayExpressSettings(), $this->getPayPalExpressSettings()];
    }

    /**
     * Whether a wallet's express button may be shown on a page. Device and
     * browser support is checked in the browser; the express endpoints check
     * the payment method rules again for the express cart.
     */
    private function canShowExpress(AbstractExpressSettings $settings, string $placement): bool
    {
        $method = $settings->getWallet()->getMethod();

        try {
            // Only the presence of the keys: isActivated() verifies them with a
            // request to Buckaroo, which is too slow for every product page view.
            if (!$this->active
                || empty(Configuration::get('BUCKAROO_MERCHANT_KEY'))
                || empty(Configuration::get('BUCKAROO_SECRET_KEY'))
                || !$this->isPaymentModeActive($method)
            ) {
                return false;
            }

            if (!$settings->isConfigured() || !$settings->showsOn($placement)) {
                return false;
            }

            $customer = $this->context->customer;
            $loggedIn = $customer instanceof Customer && (int) $customer->id > 0 && $customer->isLogged();
            if (!$loggedIn && !Configuration::get('PS_GUEST_CHECKOUT_ENABLED')) {
                return false;
            }

            if ($placement === AbstractExpressSettings::PLACEMENT_PRODUCT) {
                return true;
            }

            $cart = $this->context->cart;
            if (!$cart instanceof Cart
                || !Validate::isLoadedObject($cart)
                || (int) $cart->nbProducts() <= 0
                || $this->hasGiftcardOnCart($cart)
            ) {
                return false;
            }

            $minimumPurchase = (float) Tools::convertPrice((float) Configuration::get('PS_PURCHASE_MINIMUM'), $this->context->currency);
            if ($minimumPurchase > 0 && (float) $cart->getOrderTotal(false, Cart::ONLY_PRODUCTS) < $minimumPurchase) {
                return false;
            }

            $paymentService = $this->get('buckaroo.config.api.payment.service');

            return $paymentService instanceof BuckarooPaymentService
                && $paymentService->isMethodAvailableForCart($cart, $method);
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo: ' . $settings->getWallet()->getLabel() . ' express availability - ' . $e->getMessage(), 2);

            return false;
        }
    }

    private function getExpressPlacementForPage(): ?string
    {
        /** @var object|null $controller The controller is not set outside a regular page request */
        $controller = $this->context->controller;
        $page = $controller && isset($controller->php_self) ? (string) $controller->php_self : '';

        switch ($page) {
            case 'product':
                return AbstractExpressSettings::PLACEMENT_PRODUCT;
            case 'cart':
                return AbstractExpressSettings::PLACEMENT_CART;
            case 'order':
            case 'order-opc':
                return AbstractExpressSettings::PLACEMENT_CHECKOUT;
            default:
                return null;
        }
    }

    /**
     * The express buttons of the wallets that may be shown on the page.
     *
     * @param bool|null $virtual whether nothing has to be shipped; the cart decides when null
     */
    private function renderExpressButtons(string $placement, int $idProduct = 0, ?bool $virtual = null): string
    {
        $html = '';

        foreach ($this->getExpressSettings() as $settings) {
            if (!$this->canShowExpress($settings, $placement)) {
                continue;
            }

            if ($virtual === null) {
                $cart = $this->context->cart;
                $virtual = $cart instanceof Cart && Validate::isLoadedObject($cart) && $cart->isVirtualCart();
            }

            $this->context->smarty->assign([
                'buckarooExpressPlacement' => $placement,
                'buckarooExpressProductId' => $idProduct,
                'buckarooExpressVirtual' => $virtual,
            ]);

            $html .= $this->display(__FILE__, 'views/templates/hook/' . $settings->getWallet()->getMethod() . '_express.tpl');
        }

        if ($html === '') {
            return '';
        }

        // One block for all buttons, so the theme spaces and places them as a group.
        return '<div class="buckaroo-express buckaroo-express--' . htmlspecialchars($placement, ENT_QUOTES, 'UTF-8') . '">'
            . $html
            . '</div>';
    }

    /**
     * The Buckaroo SDK validates the Apple Pay merchant session for the GUID
     * and loads Apple's Apple Pay JS SDK; the express script drives the sheet.
     */
    private function registerApplePayExpressAssets(): void
    {
        $settings = $this->getApplePayExpressSettings();
        $language = $this->context->language;
        $locale = !empty($language->locale) ? (string) $language->locale : (string) $language->language_code;

        Media::addJsDef([
            'buckarooApplePayExpress' => [
                'url' => $this->context->link->getModuleLink($this->name, 'applepayexpress', [], true),
                'token' => Tools::getToken(false),
                'merchantGuid' => $settings->getMerchantGuid(),
                'buttonStyle' => $settings->getButtonStyle(),
                'buttonType' => $settings->getButtonType(),
                'storeName' => (string) Configuration::get('PS_SHOP_NAME'),
                'countryCode' => (string) Country::getIsoById((int) Configuration::get('PS_COUNTRY_DEFAULT')),
                'currencyCode' => (string) $this->context->currency->iso_code,
                'cultureCode' => $locale,
                'messages' => [
                    'error' => $this->l('Apple Pay is not available at the moment. Please try again or choose another payment method.'),
                ],
            ],
        ]);

        $this->context->controller->registerJavascript(
            'module-buckaroo3-sdk',
            $this->getBuckarooClickToPayService()->getSdkScriptUrl(),
            ['server' => 'remote', 'position' => 'bottom', 'priority' => 190]
        );
        $this->context->controller->registerJavascript(
            'module-buckaroo3-applepay-express',
            'modules/' . $this->name . '/views/js/buckaroo-applepay-express.js',
            ['position' => 'bottom', 'priority' => 230]
        );
    }

    /**
     * The express script loads Google's Google Pay API (pay.js) itself and
     * tokenizes the card for Buckaroo with the gateway merchant ID.
     */
    private function registerGooglePayExpressAssets(): void
    {
        $settings = $this->getGooglePayExpressSettings();

        Media::addJsDef([
            'buckarooGooglePayExpress' => [
                'url' => $this->context->link->getModuleLink($this->name, 'googlepayexpress', [], true),
                'token' => Tools::getToken(false),
                'environment' => $settings->isLiveMode() ? 'PRODUCTION' : 'TEST',
                'gatewayMerchantId' => $settings->getGatewayMerchantId(),
                'googleMerchantId' => $settings->getGoogleMerchantId(),
                // The Google Pay sheet shows the shop name (BTI-2009).
                'merchantName' => (string) Configuration::get('PS_SHOP_NAME'),
                'buttonColor' => $settings->getButtonStyle(),
                'buttonType' => $settings->getButtonType(),
                'buttonLocale' => (string) $this->context->language->iso_code,
                'countryCode' => (string) Country::getIsoById((int) Configuration::get('PS_COUNTRY_DEFAULT')),
                'currencyCode' => (string) $this->context->currency->iso_code,
                'messages' => [
                    'error' => $this->l('Google Pay is not available at the moment. Please try again or choose another payment method.'),
                    'shipping' => $this->l('Shipping costs follow from your address'),
                ],
            ],
        ]);

        $this->context->controller->registerJavascript(
            'module-buckaroo3-googlepay-express',
            'modules/' . $this->name . '/views/js/buckaroo-googlepay-express.js',
            ['position' => 'bottom', 'priority' => 231]
        );
    }

    /**
     * The express script loads PayPal's JS SDK for Buckaroo's PayPal client
     * and the merchant ID; Buckaroo creates the PayPal order.
     */
    private function registerPayPalExpressAssets(): void
    {
        $settings = $this->getPayPalExpressSettings();

        Media::addJsDef([
            'buckarooPayPalExpress' => [
                'url' => $this->context->link->getModuleLink($this->name, 'paypalexpress', [], true),
                'token' => Tools::getToken(false),
                'clientId' => $settings->getClientId(),
                'merchantId' => $settings->getSdkMerchantId(),
                'partnerAttributionId' => $settings->getPartnerAttributionId(),
                'createOrderUrl' => $settings->getCheckoutUrl() . '/api/paypal/createOrder',
                'websiteKey' => (string) Configuration::get('BUCKAROO_MERCHANT_KEY'),
                'currencyCode' => (string) $this->context->currency->iso_code,
                'locale' => $this->getPayPalLocale(),
                'buttonColor' => $settings->getButtonStyle(),
                'buttonLabel' => $settings->getButtonType(),
                'buttonShape' => $settings->isButtonRounded() ? 'pill' : 'rect',
                'messages' => [
                    'error' => $this->l('PayPal is not available at the moment. Please try again or choose another payment method.'),
                ],
            ],
        ]);

        $this->context->controller->registerJavascript(
            'module-buckaroo3-paypal-express',
            'modules/' . $this->name . '/views/js/buckaroo-paypal-express.js',
            ['position' => 'bottom', 'priority' => 232]
        );
    }

    /**
     * PayPal button locale (en_US, nl_NL); empty lets PayPal pick one.
     */
    private function getPayPalLocale(): string
    {
        $language = $this->context->language;
        $locale = !empty($language->locale) ? (string) $language->locale : (string) $language->language_code;
        $parts = preg_split('/[-_]/', $locale);

        if (!is_array($parts) || count($parts) < 2 || strlen($parts[0]) !== 2 || strlen($parts[1]) !== 2) {
            return '';
        }

        return strtolower($parts[0]) . '_' . strtoupper($parts[1]);
    }

    /**
     * After a product page express order, give the shopper back the cart
     * they had before (the same for every wallet).
     */
    private function restoreCartAfterExpress(Order $order): void
    {
        if (empty($this->context->cookie->__get(ExpressCheckoutService::COOKIE_CART))) {
            return;
        }

        try {
            $paymentService = $this->get('buckaroo.config.api.payment.service');
            if ($paymentService instanceof BuckarooPaymentService) {
                // Restoring the cart works from the session cookies only, whatever the wallet.
                (new ExpressCheckoutService($this, $this->context, $paymentService, Wallet::applePay()))
                    ->restoreShopperCart($order);
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Buckaroo: express cart restore - ' . $e->getMessage(), 2);
        }
    }

    /**
     * Place Buckaroo's Apple Pay domain association file in /.well-known/.
     */
    public function installApplePayDomainAssociation(): string
    {
        $status = DomainAssociation::forModule(_PS_MODULE_DIR_ . $this->name)->install();

        if ($status === DomainAssociation::STATUS_FAILED || $status === DomainAssociation::STATUS_OTHER_FILE) {
            PrestaShopLogger::addLog(
                'Buckaroo: Apple Pay domain association file not placed in /.well-known/ (' . $status . ')',
                2
            );
        }

        return $status;
    }

    /**
     * Inject "Paid with X Giftcard" and "Remaining Amount" lines into the
     * checkout order summary. Mirrors the Magento 2 BuckarooAlreadyPay quote
     * total segment rendered by hookDisplayShoppingCartFooter.
     */
    public function hookDisplayShoppingCartFooter($params)
    {
        return $this->renderGiftcardAlreadyPaidBlock();
    }

    /**
     * Shared giftcard already-paid / remaining-amount markup for checkout.
     */
    private function renderGiftcardAlreadyPaidBlock(): string
    {
        /** @var Cart|null $cart The context has no cart outside a shop page request */
        $cart = $this->context->cart;
        if (!$cart || !Validate::isLoadedObject($cart)) {
            return '';
        }

        $giftcardAmounts = $this->getGiftcardCheckoutAmounts($cart);
        if ($giftcardAmounts['other_currency'] !== null) {
            // A giftcard was paid in another currency: ask to switch back instead of
            // showing amounts of that currency (BTI-1718).
            $this->context->smarty->assign([
                'buckarooAlreadyPaid' => 0,
                'buckarooGiftcardCurrencyNotice' => sprintf(
                    $this->l('A giftcard on this order was paid in %s. Please switch the shop currency back to %s to complete your order.'),
                    $giftcardAmounts['other_currency'],
                    $giftcardAmounts['other_currency']
                ),
            ]);

            return $this->display(__FILE__, 'views/templates/hook/already-paid.tpl');
        }

        $alreadyPaid = $giftcardAmounts['already_paid'];
        if ($alreadyPaid <= 0) {
            return '';
        }

        $remainingAmount = $giftcardAmounts['remaining'];
        $displayItems = $this->getGiftcardDisplayItems($cart);

        $priceFormatter = $this->getPriceFormatter();
        foreach ($displayItems as $index => $item) {
            $displayItems[$index]['amountFormatted'] = $priceFormatter->format($item['amount'] ?? 0);
        }

        $this->context->smarty->assign([
            // Numeric values drive the template conditions; formatted values are what gets rendered.
            'buckarooAlreadyPaid' => $alreadyPaid,
            'buckarooAlreadyPaidFormatted' => $priceFormatter->format($alreadyPaid),
            'buckarooRemainingAmount' => $remainingAmount,
            'buckarooRemainingAmountFormatted' => $priceFormatter->format($remainingAmount),
            'buckarooGiftcardItems' => $displayItems,
            'currency' => $this->context->currency,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/already-paid.tpl');
    }

    /**
     * Giftcard amounts for checkout (see BuckarooGroupTransactionService::checkoutAmounts()).
     * The session amounts cover the moment between applying a giftcard and the next page
     * load. On any failure the session amounts are returned, so callers never receive an
     * exception.
     *
     * @return array{already_paid: float, remaining: float, other_currency: string|null}
     */
    private function getGiftcardCheckoutAmounts(Cart $cart): array
    {
        $sessionAlreadyPaid = (float) ($this->context->cookie->buckaroo_giftcard_applied ?? 0);
        $sessionRemaining = (float) ($this->context->cookie->buckaroo_giftcard_remainder ?? 0);

        try {
            return (new BuckarooGroupTransactionService())->checkoutAmounts(
                (int) $cart->id,
                (float) $cart->getOrderTotal(true, Cart::BOTH),
                $sessionAlreadyPaid,
                $sessionRemaining
            );
        } catch (Exception $e) {
            $this->logger->logError('getGiftcardCheckoutAmounts: ' . $e->getMessage());
        }

        return ['already_paid' => $sessionAlreadyPaid, 'remaining' => $sessionRemaining, 'other_currency' => null];
    }

    /**
     * Whether a giftcard was applied to the cart, also one paid in another currency.
     */
    private function hasGiftcardOnCart(Cart $cart): bool
    {
        $amounts = $this->getGiftcardCheckoutAmounts($cart);

        return $amounts['already_paid'] > 0 || $amounts['other_currency'] !== null;
    }

    /**
     * Get display-ready gift card rows (label + amount) for the current cart.
     * Returns an empty array on any failure.
     *
     * @param Cart $cart
     *
     * @return array
     */
    private function getGiftcardDisplayItems(Cart $cart): array
    {
        try {
            $service = new BuckarooGroupTransactionService();

            return $service->getDisplayItems((int) $cart->id);
        } catch (Exception $e) {
            $this->logger->logError('getGiftcardDisplayItems: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Resolve a Buckaroo status into a concrete PrestaShop order state.
     *
     * This method is central for status handling and must work across
     * PrestaShop 1.7 and 9.x. It now includes:
     * - safer fallbacks when configured states are missing or deleted
     * - explicit backorder handling using stock information
     *
     * @param string $status_code Buckaroo payment status constant
     * @param int|null $id_order Optional order id for stock/backorder checks
     *
     * @return int Valid PrestaShop order state id
     */
    public static function resolveStatusCode($status_code, $id_order = null)
    {
        switch ($status_code) {
            case BuckarooAbstract::BUCKAROO_SUCCESS:
                $isBackOrder = $id_order ? self::isOrderBackOrder($id_order) : false;

                $candidates = [];

                // For successful payments on backorders prefer the out‑of‑stock‑paid state
                if ($isBackOrder) {
                    $candidates[] = Configuration::get('PS_OS_OUTOFSTOCK_PAID');
                }

                // Configured Buckaroo success state and default PrestaShop paid state
                $candidates[] = Configuration::get('BUCKAROO_ORDER_STATE_SUCCESS');
                $candidates[] = Configuration::get('PS_OS_PAYMENT');

                return self::resolveValidOrderStateId($candidates, Configuration::get('PS_OS_PAYMENT'));

            case BuckarooAbstract::BUCKAROO_PENDING_PAYMENT:
                // Pending payments fall back to the module specific default,
                // then to common waiting/pending core states.
                $candidates = [
                    Configuration::get('BUCKAROO_ORDER_STATE_DEFAULT'),
                    Configuration::get('PS_OS_BANKWIRE'),
                    Configuration::get('PS_OS_WAITING_PAYMENT'),
                ];

                return self::resolveValidOrderStateId($candidates, Configuration::get('PS_OS_BANKWIRE'));

            case BuckarooAbstract::BUCKAROO_CANCELED:
            case BuckarooAbstract::BUCKAROO_ERROR:
            case BuckarooAbstract::BUCKAROO_FAILED:
            case BuckarooAbstract::BUCKAROO_INCORRECT_PAYMENT:
                // Failed/cancelled/error map to a configured failure state,
                // then to the generic Cancelled state.
                $candidates = [
                    Configuration::get('BUCKAROO_ORDER_STATE_FAILED'),
                    Configuration::get('PS_OS_CANCELED'),
                ];

                return self::resolveValidOrderStateId($candidates, Configuration::get('PS_OS_ERROR'));

            default:
                // Any unknown status falls back to a generic error.
                return (int) Configuration::get('PS_OS_ERROR');
        }
    }

    /**
     * Return the first valid OrderState id from the list of candidates.
     *
     * This protects against misconfigured or deleted states, which is
     * particularly important on upgraded shops (e.g. PS 9.x).
     *
     * @param array $candidateIds List of ids (or scalar config values) to try
     * @param int|string $fallbackId Fallback state id when none of the candidates is valid
     *
     * @return int
     */
    private static function resolveValidOrderStateId(array $candidateIds, $fallbackId)
    {
        foreach ($candidateIds as $candidate) {
            $id = (int) $candidate;
            if ($id <= 0) {
                continue;
            }

            $state = new OrderState($id);
            if (Validate::isLoadedObject($state)) {
                return (int) $state->id;
            }
        }

        $fallback = (int) $fallbackId;
        if ($fallback > 0) {
            $fallbackState = new OrderState($fallback);
            if (Validate::isLoadedObject($fallbackState)) {
                return (int) $fallbackState->id;
            }
        }

        return (int) Configuration::get('PS_OS_ERROR');
    }

    /**
     * Determine whether an order should be treated as a backorder.
     *
     * Uses stock quantities captured on the order lines at order creation time
     * (`product_quantity_in_stock` vs `product_quantity`). Current live stock
     * must not be consulted: PrestaShop already decrements stock during
     * validateOrder, so comparing live stock to ordered qty falsely marks
     * normal paid orders as backorders and triggers a second stock mutation
     * via PS_OS_OUTOFSTOCK_PAID.
     *
     * @param int|null $orderId
     *
     * @return bool
     */
    private static function isOrderBackOrder($orderId)
    {
        if (!Configuration::get('PS_STOCK_MANAGEMENT')) {
            // If stock management is disabled, treat all orders as non‑backorder
            return false;
        }

        $orderId = (int) $orderId;
        if ($orderId <= 0) {
            return false;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        $orderDetails = $order->getOrderDetailList();
        if (!is_array($orderDetails) || empty($orderDetails)) {
            return false;
        }

        foreach ($orderDetails as $detail) {
            $orderedQty = (int) $detail['product_quantity'];
            $inStockAtOrder = (int) $detail['product_quantity_in_stock'];

            // If there wasn't enough stock at order time, this line is (at least partly) backordered
            if ($inStockAtOrder < $orderedQty) {
                return true;
            }
        }

        return false;
    }

    public function getBuckarooFee($payment_method, $percentageBaseAmount = null)
    {
        return $this->calculateBuckarooFee(
            $this->getBuckarooFeeService()->getBuckarooFeeValue($payment_method),
            $percentageBaseAmount
        );
    }

    /**
     * Calculates a configured fee value for the current cart. Every place that shows,
     * charges or stores the fee goes through here (see BuckarooFeeCalculator).
     *
     * @param mixed $configuredFee fixed amount (tax excl.) or percentage ("2%")
     * @param float|null $percentageBaseAmount
     *
     * @return array|null
     */
    public function calculateBuckarooFee($configuredFee, $percentageBaseAmount = null)
    {
        if ($configuredFee === null || $configuredFee === '' || $configuredFee === false) {
            return null;
        }

        $configuredFee = trim((string) $configuredFee);
        $percentageBase = BuckarooFeeCalculator::isPercentage($configuredFee)
            ? $this->resolvePercentageBaseAmount($percentageBaseAmount)
            : 0.0;

        return BuckarooFeeCalculator::calculate(
            $configuredFee,
            $percentageBase,
            $this->getAverageCartTaxRate(),
            (int) $this->context->getComputingPrecision()
        );
    }

    private function resolvePercentageBaseAmount($overrideAmount = null): float
    {
        if ($overrideAmount !== null) {
            return (float) $overrideAmount;
        }

        /** @var Cart|null $cart The context has no cart outside a shop page request */
        $cart = $this->context->cart;
        if ($cart instanceof Cart) {
            return (float) $cart->getOrderTotal(true, Cart::BOTH);
        }

        return 0.0;
    }

    private function getAverageCartTaxRate(): float
    {
        /** @var Cart|null $cart The context has no cart outside a shop page request */
        $cart = $this->context->cart;
        if ($cart instanceof Cart) {
            return (float) $cart->getAverageProductsTaxRate();
        }

        return 0.0;
    }

    public function hookActionOrderStatusPostUpdate($params)
    {
        DeferredOrderConfirmation::release($params, $this->name);
    }

    public function hookActionEmailSendBefore($params)
    {
        if (!isset($params['cart']->id)) {
            return DeferredOrderConfirmation::hold($params, $this->name, $this->context);
        }

        $cart = new Cart($params['cart']->id);
        $orderId = Order::getIdByCartId($cart->id);
        $order = new Order($orderId);

        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return DeferredOrderConfirmation::hold($params, $this->name, $this->context);
        }

        if ($params['template'] == 'order_conf') {
            $params['templatePath'] = _PS_MODULE_DIR_ . 'buckaroo3/mails/';
        }

        $templatesToModify = ['order_conf'];
        if (in_array($params['template'], $templatesToModify)) {
            $paymentMethodLabel = $order->payment;
            $buckarooFeeService = $this->getBuckarooFeeService();
            $paymentMethodName = $buckarooFeeService->getPaymentMethodByLabel($paymentMethodLabel);

            $cartTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
            $buckarooFee = $this->getBuckarooFee($paymentMethodName, $cartTotal);

            if (!is_array($buckarooFee)) {
                $buckarooFee = [
                    'buckaroo_fee_tax_excl' => 0,
                    'buckaroo_fee_tax' => 0,
                    'buckaroo_fee_tax_incl' => 0,
                ];
            }

            $buckarooFeeTaxExcl = $buckarooFee['buckaroo_fee_tax_excl'];
            $buckarooFeeTaxIncl = $buckarooFee['buckaroo_fee_tax_incl'];

            $paymentFeeLabel = Configuration::get(Config::PAYMENT_FEE_FRONTEND_LABEL);
            $currency = new Currency($order->id_currency);
            $priceFormatter = $this->getPriceFormatter();
            $currencyIsoCode = !empty($currency->iso_code) ? (string) $currency->iso_code : null;

            $params['templateVars']['{payment_fee_label}'] = $paymentFeeLabel;

            if ($buckarooFeeTaxIncl > 0) {
                $paymentFee = $priceFormatter->format($buckarooFeeTaxExcl, $currencyIsoCode);
                $paymentFeeTax = $priceFormatter->format($buckarooFee['buckaroo_fee_tax'], $currencyIsoCode);
                $params['templateVars']['{payment_fee}'] = $paymentFee;
                $params['templateVars']['{payment_fee_tax}'] = $paymentFeeTax;
                $params['templateVars']['{payment_fee_row_style}'] = '';
                $params['templateVars']['{payment_fee_txt}'] = $paymentFeeLabel . '     ' . $paymentFee . "\n"
                    . $paymentFeeLabel . ' tax     ' . $paymentFeeTax . "\n";
                $params['templateVars']['{total_paid}'] = $priceFormatter->format($order->total_paid + $buckarooFeeTaxIncl, $currencyIsoCode);
                // Include the total tax paid, which includes the payment fee tax
                $totalTaxPaid = $order->total_paid_tax_incl - $order->total_paid_tax_excl + $buckarooFee['buckaroo_fee_tax'];
                $params['templateVars']['{total_tax_paid}'] = $priceFormatter->format($totalTaxPaid, $currencyIsoCode);
            } else {
                // No fee: the shipped templates hide both fee rows. Every placeholder still gets a
                // value, so a customised template never shows a raw "{payment_fee_tax}" (#319).
                $zero = $priceFormatter->format(0, $currencyIsoCode);
                $params['templateVars']['{payment_fee}'] = $zero;
                $params['templateVars']['{payment_fee_tax}'] = $zero;
                $params['templateVars']['{payment_fee_row_style}'] = 'display:none;mso-hide:all;';
                $params['templateVars']['{payment_fee_txt}'] = '';
            }
        }

        return DeferredOrderConfirmation::hold($params, $this->name, $this->context);
    }

    public function hookDisplayPDFInvoice($params)
    {
        if ($params['object'] instanceof OrderInvoice) {
            $order = $params['object']->getOrder();
            $buckarooFeeData = (new RawBuckarooFeeRepository())->getFeeByOrderId($order->id);

            if (!$buckarooFeeData) {
                return;
            }

            $buckarooFee = (float) $buckarooFeeData['buckaroo_fee_tax_excl'];
            $taxData = $this->calculateTax($order, $buckarooFee);

            $this->context->smarty->assign([
                'payment_fee_label' => Configuration::get(Config::PAYMENT_FEE_FRONTEND_LABEL),
                'order_buckaroo_fee' => $this->formatPrice($taxData['feeInclTax']),
                'order_buckaroo_fee_tax' => $this->formatPrice($taxData['taxAmount']),
            ]);

            return $this->context->smarty->fetch($this->getLocalPath() . 'views/templates/admin/invoice_fee.tpl');
        }
    }

    public function isPaymentModeActive($method)
    {
        $configArray = $this->getBuckarooConfigService()->getConfigArrayForMethod($method);

        if (!empty($configArray) && isset($configArray['mode'])) {
            return Config::isPaymentModeEnabled($configArray['mode']);
        }

        return false;
    }

    public function isIdinProductBoxShow($params)
    {
        if (!$this->isPaymentModeActive('idin')) {
            return false;
        }

        switch ($this->getBuckarooConfigService()->getConfigValue('idin', 'display_mode')) {
            case 'product':
                return $this->isProductBuckarooIdinEnabled($params['product']->id);
            case 'global':
                return true;
            default:
                return false;
        }
    }

    private function isProductBuckarooIdinEnabled(int $productId)
    {
        $sql = new DbQuery();

        $sql->select('buckaroo_idin');
        $sql->from('bk_product_idin');
        $sql->where('product_id = ' . (int) $productId);

        $buckarooIdin = Db::getInstance()->getValue($sql);

        return $buckarooIdin == 1;
    }

    public function isIdinCheckout($cart)
    {
        if (!$this->isPaymentModeActive('idin')) {
            return false;
        }

        switch ($this->getBuckarooConfigService()->getConfigValue('idin', 'display_mode')) {
            case 'product':
                // Verification is required as soon as any product in the cart requires it.
                foreach ($cart->getProducts(true) as $value) {
                    if ($this->isProductBuckarooIdinEnabled((int) $value['id_product'])) {
                        return true;
                    }
                }
                break;
            case 'global':
                return true;
            default:
                return false;
        }

        return false;
    }

    public function getBuckarooConfigService()
    {
        return $this->get('buckaroo.config.api.config.service');
    }

    public function getBuckarooFeeService()
    {
        return $this->get('buckaroo.config.api.fee.service');
    }

    public function getBuckarooClickToPayService()
    {
        return $this->get('buckaroo.config.api.clicktopay.service');
    }

    public function hookDisplayProductExtraContent($params)
    {
        if ($this->isIdinProductBoxShow($params)) {
            $this->smarty->assign([
                'this_path' => _MODULE_DIR_ . $this->tpl_folder . '/',
            ]);

            $content = $this->display(__FILE__, 'views/templates/hook/idin_box.tpl');
            $productExtraContent = new PrestaShop\PrestaShop\Core\Product\ProductExtraContent();
            $productExtraContent->setTitle($this->l('iDIN Info'));
            $productExtraContent->setContent($content);

            return [$productExtraContent];
        }
    }

    /**
     * Modify product form builder
     *
     * @param array $params
     *
     * @throws Exception
     */
    public function hookActionProductFormBuilderModifier(array $params): void
    {
        /** @var ProductFormModifier $productFormModifier */
        $productFormModifier = $this->get(ProductFormModifier::class);
        $productId = (int) $params['id'];

        $productFormModifier->modify($productId, $params['form_builder']);
    }

    public function hookActionAfterUpdateProductFormHandler(array $params)
    {
        $this->updateProductFormHandler($params);
    }

    private function updateProductFormHandler(array $params)
    {
        $productId = $params['form_data']['id'];
        $buckarooIdin = $params['form_data']['buckaroo_idin']['buckaroo_idin'];

        $buckarooIdinService = new BuckarooIdinService();

        try {
            if ($buckarooIdinService->checkProductIdExists($productId)) {
                $buckarooIdinService->updateProductData($productId, $buckarooIdin);
            } else {
                $buckarooIdinService->insertProductData($productId, $buckarooIdin);
            }
        } catch (Exception $e) {
            $this->logger->logError('Buckaroo3::updateCustomerReviewStatus - ' . $e->getMessage());
        }
    }

    /**
     * Formats an amount in the context currency with the shop locale.
     */
    private function formatPrice($amount): string
    {
        return $this->getPriceFormatter()->format($amount);
    }
}
