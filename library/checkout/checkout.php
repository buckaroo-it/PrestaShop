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

use Buckaroo\PrestaShop\Classes\Config;
use Buckaroo\PrestaShop\Src\AddressComponents;
use Buckaroo\PrestaShop\Src\Repository\RawBuckarooFeeRepository;
use Buckaroo\PrestaShop\Src\Service\BuckarooConfigService;
use Buckaroo\PrestaShop\Src\Service\BuckarooFeeService;
use PrestaShop\Decimal\DecimalNumber;

include_once _PS_MODULE_DIR_ . 'buckaroo3/api/paymentmethods/paymentrequestfactory.php';

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class Checkout
{
    protected $customVars = [];
    public const CHECKOUT_TYPE_PAYPAL = 'paypal';
    public const CHECKOUT_TYPE_IDEAL = 'ideal';
    public const CHECKOUT_TYPE_PAYBYBANK = 'paybybank';
    public const CHECKOUT_TYPE_SEPADIRECTDEBIT = 'sepadirectdebit';
    public const CHECKOUT_TYPE_KBCPAYMENTBUTTON = 'kbcpaymentbutton';
    public const CHECKOUT_TYPE_BANCONTACTMRCASH = 'bancontactmrcash';
    public const CHECKOUT_TYPE_GIFTCARD = 'giftcard';
    public const CHECKOUT_TYPE_CREDITCARD = 'creditcard';
    public const CHECKOUT_TYPE_TRANSFER = 'transfer';
    public const CHECKOUT_TYPE_AFTERPAY = 'afterpay';
    public const CHECKOUT_TYPE_KLARNA = 'klarna';
    public const CHECKOUT_TYPE_APPLEPAY = 'applepay';
    public const CHECKOUT_TYPE_GOOGLEPAY = 'googlepay';
    public const CHECKOUT_TYPE_BELFIUS = 'belfius';
    public const CHECKOUT_TYPE_IDIN = 'idin';
    public const CHECKOUT_TYPE_IN3 = 'in3';
    public const CHECKOUT_TYPE_IN3Old = 'in3Old';
    public const CHECKOUT_TYPE_BILLINK = 'billink';
    public const CHECKOUT_TYPE_EPS = 'eps';
    public const CHECKOUT_TYPE_PAYPEREMAIL = 'payperemail';
    public const CHECKOUT_TYPE_PRZELEWY24 = 'przelewy24';
    public const CHECKOUT_TYPE_TRUSTLY = 'trustly';
    public const CHECKOUT_TYPE_WECHATPAY = 'wechatpay';
    public const CHECKOUT_TYPE_ALIPAY = 'alipay';
    public const CHECKOUT_TYPE_MBWAY = 'mbway';
    public const CHECKOUT_TYPE_MULTIBANCO = 'multibanco';
    public const CHECKOUT_TYPE_BLIK = 'blik';
    public const CHECKOUT_TYPE_TWINT = 'twint';
    public const CHECKOUT_TYPE_SWISH = 'swish';
    public const CHECKOUT_TYPE_BIZUM = 'bizum';
    public const CHECKOUT_TYPE_WERO = 'wero';
    public const CHECKOUT_TYPE_CLICKTOPAY = 'clicktopay';

    public static $payment_method_type = [
        self::CHECKOUT_TYPE_PAYPAL => 'PayPal',
        self::CHECKOUT_TYPE_IDEAL => 'IDeal',
        self::CHECKOUT_TYPE_PAYBYBANK => 'PayByBank',
        self::CHECKOUT_TYPE_SEPADIRECTDEBIT => 'SepaDirectdebit',
        self::CHECKOUT_TYPE_KBCPAYMENTBUTTON => 'Kbcpaymentbutton',
        self::CHECKOUT_TYPE_BANCONTACTMRCASH => 'Bancontactmrcash',
        self::CHECKOUT_TYPE_GIFTCARD => 'GiftCard',
        self::CHECKOUT_TYPE_CREDITCARD => 'CreditCard',
        self::CHECKOUT_TYPE_TRANSFER => 'Transfer',
        self::CHECKOUT_TYPE_AFTERPAY => 'AfterPay',
        self::CHECKOUT_TYPE_KLARNA => 'Klarna',
        self::CHECKOUT_TYPE_APPLEPAY => 'ApplePay',
        self::CHECKOUT_TYPE_GOOGLEPAY => 'GooglePay',
        self::CHECKOUT_TYPE_BELFIUS => 'Belfius',
        self::CHECKOUT_TYPE_IDIN => 'Idin',
        self::CHECKOUT_TYPE_IN3 => 'In3',
        self::CHECKOUT_TYPE_IN3Old => 'In3Old',
        self::CHECKOUT_TYPE_BILLINK => 'Billink',
        self::CHECKOUT_TYPE_EPS => 'Eps',
        self::CHECKOUT_TYPE_PAYPEREMAIL => 'PayPerEmail',
        self::CHECKOUT_TYPE_PRZELEWY24 => 'Przelewy24',
        self::CHECKOUT_TYPE_TRUSTLY => 'Trustly',
        self::CHECKOUT_TYPE_WECHATPAY => 'Wechatpay',
        self::CHECKOUT_TYPE_ALIPAY => 'Alipay',
        self::CHECKOUT_TYPE_MBWAY => 'Mbway',
        self::CHECKOUT_TYPE_MULTIBANCO => 'Multibanco',
        self::CHECKOUT_TYPE_BLIK => 'Blik',
        self::CHECKOUT_TYPE_TWINT => 'Twint',
        self::CHECKOUT_TYPE_SWISH => 'Swish',
        self::CHECKOUT_TYPE_BIZUM => 'Bizum',
        self::CHECKOUT_TYPE_WERO => 'Wero',
        self::CHECKOUT_TYPE_CLICKTOPAY => 'ClickToPay',
    ];

    protected $payment_request;
    protected $payment_response;
    protected $cart;
    protected $customer;
    protected $invoice_address;
    protected $shipping_address;
    protected $products;
    protected $reference;

    public $platformName;
    public $platformVersion;
    public $moduleSupplier;
    public $moduleName;
    public $moduleVersion;
    public $returnUrl;
    public $pushUrl;
    /** @var string token of the session that starts the payment (ReturnSession) */
    public $returnToken = '';

    /** @var Buckaroo3 */
    public $module;

    /** @var BuckarooConfigService */
    protected $buckarooConfigService;

    /** @var BuckarooFeeService */
    protected $buckarooFeeService;

    /** @var Context */
    protected $context;

    public function __construct($cart, $context)
    {
        $this->context = $context;
        $this->initialize();
        if (is_object($this->payment_request) && method_exists($this->payment_request, 'setContext')) {
            // Hand the controller context down so the request never resolves it statically.
            $this->payment_request->setContext($context);
        }
        /** @var Buckaroo3 $module */
        $module = Module::getInstanceByName('buckaroo3');
        $this->module = $module;
        $this->cart = $cart;
        $this->customer = new Customer($cart->id_customer);
        $this->invoice_address = new Address((int) $cart->id_address_invoice);
        $this->shipping_address = $cart->id_address_invoice != $cart->id_address_delivery ? new Address((int) $cart->id_address_delivery) : $this->invoice_address;
        $this->products = $this->cart->getProducts();
        $this->buckarooConfigService = $this->module->getBuckarooConfigService();
        $this->buckarooFeeService = $this->module->getBuckarooFeeService();
    }

    abstract protected function initialize();

    /**
     * @param mixed $reference
     */
    public function setReference($reference)
    {
        $this->reference = $reference;
    }

    /**
     * @return mixed
     */
    public function getReference()
    {
        return $this->reference;
    }

    public function setCheckout()
    {
        $currency = new Currency((int) $this->cart->id_currency);
        $cartTotalInclTax = (float) $this->cart->getOrderTotal(true, Cart::BOTH);

        // When a giftcard was partially applied, charge only the outstanding remainder
        // (skip for GiftCardCheckout itself so the full amount reaches Buckaroo first)
        $giftcardRemainder = 0.0;
        $giftcardGroupTx = '';
        $isGiftcardCheckout = $this instanceof GiftCardCheckout;

        try {
            $groupTransactionService = new Buckaroo\PrestaShop\Src\Service\BuckarooGroupTransactionService();
            $alreadyPaid = $groupTransactionService->getAlreadyPaid((int) $this->cart->id);
            if ($alreadyPaid > 0) {
                $giftcardRemainder = $groupTransactionService->getRemainingAmount(
                    (int) $this->cart->id,
                    $cartTotalInclTax
                );
                $giftcardGroupTx = $groupTransactionService->getOriginalTransactionKey((int) $this->cart->id);

                // Cookie fallback only when it belongs to this same cart.
                $cookieCartId = (int) ($this->context->cookie->buckaroo_giftcard_cart_id ?? 0);
                if ($giftcardGroupTx === ''
                    && $cookieCartId === (int) $this->cart->id
                ) {
                    $giftcardGroupTx = (string) ($this->context->cookie->buckaroo_giftcard_group_tx ?? '');
                }
                if ($giftcardRemainder <= 0
                    && $cookieCartId === (int) $this->cart->id
                ) {
                    $giftcardRemainder = (float) ($this->context->cookie->buckaroo_giftcard_remainder ?? 0);
                }
            }
        } catch (Throwable $e) {
            // Keep remainder at 0 — never reuse stale cookies from another cart.
        }

        if (!$isGiftcardCheckout && $giftcardRemainder > 0 && !empty($giftcardGroupTx)) {
            $this->payment_request->amountDebit = $this->roundBuckarooPrice($giftcardRemainder);
            $this->payment_request->OriginalTransactionKey = $giftcardGroupTx;
        } else {
            $this->payment_request->amountDebit = $this->roundBuckarooPrice($cartTotalInclTax);
        }

        $buckarooFee = $this->module->getBuckarooFee(Tools::getValue('method'), $cartTotalInclTax);

        if (is_array($buckarooFee) && $buckarooFee['buckaroo_fee_tax_incl'] > 0) {
            $this->updateOrderFee($buckarooFee);
        } else {
            $this->recordRequestWithoutFee($currency);
        }

        $this->setPaymentRequestDetails($currency);
    }

    protected function setPaymentRequestDetails($currency)
    {
        $reference = $this->reference . '_' . $this->cart->id;
        $this->payment_request->setDescription($this->cart->id);
        $this->payment_request->currency = $currency->iso_code;
        $this->payment_request->invoiceId = $reference;
        $this->payment_request->orderId = $reference;
        $this->payment_request->platformName = $this->platformName;
        $this->payment_request->platformVersion = $this->platformVersion;
        $this->payment_request->moduleSupplier = $this->moduleSupplier;
        $this->payment_request->moduleName = $this->moduleName;
        $this->payment_request->moduleVersion = $this->moduleVersion;
        $this->payment_request->returnUrl = $this->returnUrl;
        $this->payment_request->pushUrl = $this->pushUrl;
        $this->payment_request->returnToken = $this->returnToken;
    }

    /**
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Exception
     */
    public function updateOrderFee($buckarooFee)
    {
        if (!is_array($buckarooFee)) {
            throw new Exception('buckarooFee should be an array');
        }

        $buckarooFeeTaxExcl = $buckarooFee['buckaroo_fee_tax_excl'];
        $buckarooFeeTaxIncl = $buckarooFee['buckaroo_fee_tax_incl'];

        $currency = new Currency((int) $this->cart->id_currency);
        $order_id = Order::getIdByCartId($this->cart->id);

        PrestaShopLogger::addLog('buckarooFeeTaxExcl: ' . $buckarooFeeTaxExcl . ', buckarooFeeTaxIncl: ' . $buckarooFeeTaxIncl, 1);

        $this->payment_request->amountDebit = $this->roundBuckarooPrice(
            (float) $this->payment_request->amountDebit + (float) $buckarooFeeTaxIncl
        );

        (new RawBuckarooFeeRepository())->insertFee($this->reference, $this->cart->id, $order_id, $buckarooFeeTaxExcl, $buckarooFeeTaxIncl, $currency->iso_code);

        // Order after payment: the fee is stored on the attempt reference and added to
        // the order totals when the order is created (OrderAfterPaymentService).
        if ((int) $order_id > 0) {
            $this->updateOrderTotals($order_id, $buckarooFeeTaxExcl, $buckarooFeeTaxIncl);
        }
    }

    /**
     * Record that this request for an existing order carries no fee (a 0.00 fee row). A paid
     * reply is accepted for the amount of any request made for the order, with or without
     * a fee, whatever order the customer tried the methods in (BTI-1718).
     */
    protected function recordRequestWithoutFee($currency): void
    {
        $order_id = (int) Order::getIdByCartId($this->cart->id);
        if ($order_id <= 0) {
            return;
        }

        (new RawBuckarooFeeRepository())->insertFee($this->reference, $this->cart->id, $order_id, 0, 0, $currency->iso_code);
    }

    /**
     * Amount sent to Buckaroo, including the payment fee.
     */
    public function getAmountDebit(): float
    {
        return is_object($this->payment_request) ? (float) $this->payment_request->amountDebit : 0.0;
    }

    protected function updateOrderTotals($order_id, $buckarooFeeTaxExcl, $buckarooFeeTaxIncl)
    {
        $originalAmountExcl = new DecimalNumber((string) $this->cart->getOrderTotal(false, Cart::BOTH));
        $originalAmountIncl = new DecimalNumber((string) $this->cart->getOrderTotal(true, Cart::BOTH));
        $totalPriceExcl = $originalAmountExcl->plus(new DecimalNumber((string) $buckarooFeeTaxExcl));
        $totalPriceIncl = $originalAmountIncl->plus(new DecimalNumber((string) $buckarooFeeTaxIncl));

        $order = new Order($order_id);
        $order->total_paid_tax_excl = (float) $totalPriceExcl->toPrecision(2);
        $order->total_paid_tax_incl = (float) $totalPriceIncl->toPrecision(2);
        $order->total_paid = (float) $totalPriceIncl->toPrecision(2);
        $order->total_paid_real = (float) $totalPriceIncl->toPrecision(2);
        $order->update();
    }

    public function startPayment()
    {
        $this->payment_response = $this->payment_request->pay();
    }

    public function isRequestSucceeded()
    {
        return !empty($this->payment_response) && $this->payment_response->hasSucceeded();
    }

    abstract public function isRedirectRequired();

    abstract public function isVerifyRequired();

    /**
     * Start a verification request. Only checkouts that report
     * isVerifyRequired() implement it.
     *
     * @param array $customVars
     *
     * @throws Exception
     */
    public function startVerify($customVars = [])
    {
        throw new Exception('Verification is not available for this payment method');
    }

    public function doRedirect($redirect_url = null)
    {
        if (is_null($redirect_url)) {
            $redirect_url = $this->payment_response->getRedirectUrl();
        }
        Tools::redirect($redirect_url);
        exit(0);
    }

    public function getStatusCode()
    {
        return $this->payment_response->statuscode ?? 0;
    }

    public function getResponse()
    {
        return $this->payment_response ?? null;
    }

    /**
     * Given a checkout_type_id, return an instance of that subclass.
     *
     * @param string $payment_method
     * @param Cart $cart
     * @param Context $context
     *
     * @return Checkout
     *
     * @throws Exception
     */
    final public static function getInstance($payment_method, $cart, $context)
    {
        $class_name = self::$payment_method_type[$payment_method] . 'Checkout';
        checkoutautoload($class_name);

        if (!class_exists($class_name)) {
            throw new Exception('Payment method not found', 1);
        }

        $checkout = new $class_name($cart, $context);
        $checkout->setGatewayMode(Config::getMode($payment_method));

        return $checkout;
    }

    /**
     * Gateway mode of the method validated in request.php. The payment request
     * may switch its SDK service (PayByBank to iDEAL), so it must not look its
     * mode up again.
     */
    public function setGatewayMode(string $mode)
    {
        if (is_object($this->payment_request)) {
            $this->payment_request->mode = $mode;
        }
    }

    /**
     * Split address to parts
     *
     * @param string $address
     *
     * @return array
     */
    protected function getAddressComponents($address)
    {
        return AddressComponents::getAddressComponents($address);
    }

    /**
     * Check if company exists
     *
     * @param mixed $company
     *
     * @return bool
     */
    protected function companyExists($company)
    {
        return is_string($company) && strlen(trim($company)) !== 0;
    }

    public function getPhone($address)
    {
        return !empty($address->phone_mobile) ? $address->phone_mobile : $address->phone ?? '';
    }

    public function getArticles()
    {
        $products = $this->prepareProductArticles();

        $additionalArticles = [
            $this->prepareWrappingArticle(),
            $this->prepareBuckarooFeeArticle(),
            $this->prepareShippingCostArticle(),
        ];

        foreach ($additionalArticles as $article) {
            if (!empty($article)) {
                $products[] = $article;
            }
        }

        $products = $this->mergeProductsBySKU($products);

        return $this->applyRoundingAdjustment($products);
    }

    protected function prepareWrappingArticle()
    {
        $wrappingCostInclTax = (float) $this->cart->getOrderTotal(true, CartCore::ONLY_WRAPPING);
        $wrappingRounded = $this->roundBuckarooPrice($wrappingCostInclTax);

        if ((float) $wrappingRounded <= 0) {
            return [];
        }

        $wrappingVatRate = $this->getTaxRate($this->cart->id_address_delivery, (int) Configuration::get('PS_GIFT_WRAPPING_TAX_RULES_GROUP'));

        return [
            'identifier' => '0',
            'quantity' => '1',
            'price' => $wrappingRounded,
            'vatPercentage' => $wrappingVatRate,
            'description' => 'Wrapping',
        ];
    }

    protected function prepareBuckarooFeeArticle()
    {
        $buckarooFee = $this->module->getBuckarooFee(Tools::getValue('method'), (float) $this->cart->getOrderTotal(true, Cart::BOTH));

        if (!is_array($buckarooFee) || (float) $buckarooFee['buckaroo_fee_tax_excl'] <= 0) {
            return [];
        }

        $buckarooFeeTaxIncl = $this->roundBuckarooPrice($buckarooFee['buckaroo_fee_tax_incl']);

        return [
            'identifier' => '0',
            'quantity' => '1',
            'price' => $buckarooFeeTaxIncl,
            'vatPercentage' => '0',
            'description' => 'buckaroo_fee',
        ];
    }

    protected function prepareProductArticles()
    {
        $articles = [];
        foreach ($this->products as $item) {
            $productPrice = $this->roundBuckarooPrice($item['price_wt']);

            $article = [
                'identifier' => $item['id_product'],
                'quantity' => $item['quantity'],
                'price' => $productPrice,
                'vatPercentage' => $item['rate'],
                'description' => $item['name'],
            ];

            $productImg = $this->getProductImgUrl($item);
            if (!empty($productImg)) {
                $article['imageUrl'] = $productImg;
            }

            $articles[] = $article;
        }

        return $articles;
    }

    /**
     * Get product image URL if method is "afterpay" or "klarna"
     *
     * @param array $product
     *
     * @return string|null
     */
    private function getProductImgUrl($product)
    {
        if (!in_array(Tools::getValue('method'), ['afterpay', 'klarna'], true)) {
            return null;
        }

        $cover = Product::getCover($product['id_product']);
        $imageTypes = ImageType::getImagesTypes('products', true);

        foreach ($imageTypes as $imageType) {
            if (isset($imageType['height'], $imageType['width'])
                && $imageType['height'] <= 1280
                && $imageType['height'] >= 100
                && $imageType['width'] <= 1280
                && $imageType['width'] >= 100) {
                return $this->context->link->getImageLink($product['link_rewrite'], $cover['id_image'], $imageType['name']);
            }
        }

        return null;
    }

    protected function mergeProductsBySKU($products)
    {
        $mergedProducts = [];

        foreach ($products as $item) {
            if (!isset($mergedProducts[$item['identifier']])) {
                $mergedProducts[$item['identifier']] = $item;
            } else {
                $mergedProducts[$item['identifier']]['quantity'] += $item['quantity'];
            }
        }

        return $mergedProducts;
    }

    /**
     * Add a small adjustment line if the summed article amounts differ from the total.
     */
    protected function applyRoundingAdjustment(array $products)
    {
        $sum = new DecimalNumber('0');

        foreach ($products as $item) {
            $linePrice = new DecimalNumber((string) $item['price']);
            $lineTotal = $linePrice->times(new DecimalNumber((string) $item['quantity']));
            $sum = $sum->plus($lineTotal);
        }

        $amountDebit = new DecimalNumber((string) $this->payment_request->amountDebit);
        $difference = $amountDebit->minus($sum);
        $differencePrecise = $difference->toPrecision(2);

        if (abs((float) $differencePrecise) >= 0.01) {
            $products[] = [
                'identifier' => 'adjustment',
                'quantity' => 1,
                'price' => $this->roundBuckarooPrice($differencePrecise),
                'vatPercentage' => '0',
                'description' => 'Adjustment',
            ];
        }

        return $products;
    }

    protected function prepareShippingCostArticle()
    {
        $shippingCost = (float) $this->cart->getOrderTotal(true, CartCore::ONLY_SHIPPING);
        $shippingRounded = $this->roundBuckarooPrice($shippingCost);

        if ((float) $shippingRounded <= 0) {
            return null;
        }

        $shippingCostsTax = $this->getTaxRate($this->cart->id_address_delivery, (int) Configuration::get('PS_TAX'));

        return [
            'identifier' => 'shipping',
            'description' => 'Shipping Costs',
            'vatPercentage' => $shippingCostsTax,
            'quantity' => 1,
            'price' => $shippingRounded,
        ];
    }

    /**
     * Get tax rate for a given address and tax rules group ID
     *
     * @param int $addressId
     * @param int $taxRulesGroupId
     *
     * @return float
     */
    protected function getTaxRate($addressId, $taxRulesGroupId)
    {
        $address = new Address($addressId);
        $taxManager = TaxManagerFactory::getManager($address, $taxRulesGroupId);
        $taxCalculator = $taxManager->getTaxCalculator();

        return $taxCalculator->getTotalRate();
    }

    /**
     * Round amounts using the shop price precision and rounding configuration.
     */
    protected function roundBuckarooPrice($amount)
    {
        $precision = $this->getPricePrecision();
        $decimal = new DecimalNumber((string) $amount);

        return $decimal->toPrecision($precision);
    }

    /**
     * Determine the precision based on the current cart currency.
     */
    protected function getPricePrecision()
    {
        return 2;
    }

    public function initials($str)
    {
        $ret = '';
        foreach (explode(' ', $str) as $word) {
            $ret .= Tools::strtoupper($word[0]) . '.';
        }

        return $ret;
    }
}

function checkoutautoload($payment_method)
{
    $class_name = Tools::strtolower($payment_method);
    $path = dirname(__FILE__) . "/{$class_name}.php";

    if (file_exists($path)) {
        require_once $path;
    } else {
        exit('Class not found!');
    }
}
