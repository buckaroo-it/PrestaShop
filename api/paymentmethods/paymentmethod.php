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
require_once dirname(__FILE__) . '/../corelogger.php';
require_once dirname(__FILE__) . '/../abstract.php';
require_once dirname(__FILE__) . '/responsefactory.php';
require_once _PS_ROOT_DIR_ . '/modules/buckaroo3/vendor/autoload.php';
use Buckaroo\BuckarooClient;
use Buckaroo\PrestaShop\Classes\Config;
use Buckaroo\PrestaShop\Src\Context\ContextAwareTrait;
use Buckaroo\PrestaShop\Src\Repository\RawTransactionModeRepository;
use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use PrestaShop\Decimal\DecimalNumber;

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class PaymentMethod extends BuckarooAbstract
{
    use ContextAwareTrait;

    protected $type;
    public $currency;
    public $amountDebit;
    public $amountCredit = 0;
    public $orderId;
    public $invoiceId;
    public $description;
    public $OriginalTransactionKey;
    public $returnUrl;
    public $pushUrl;
    /** @var string token of the session that starts the payment (ReturnSession) */
    public $returnToken = '';
    public $platformName;
    public $platformVersion;
    public $moduleVersion;
    public $moduleSupplier;
    public $moduleName;
    public $mode;
    public $version;
    public $usecreditmanagment = 0;
    protected $data = [];
    protected $payload = [];

    public function getBuckarooClient($mode)
    {
        return new BuckarooClient(Configuration::get('BUCKAROO_MERCHANT_KEY'), Configuration::get('BUCKAROO_SECRET_KEY'), $mode);
    }

    public function executeCustomPayAction($action)
    {
        return $this->payGlobal($action);
    }

    // @codingStandardsIgnoreStart
    public function pay($customVars = [])
    {
        // @codingStandardsIgnoreEnd
        // After a partial giftcard payment, Buckaroo requires PayRemainder + originalTransactionKey.
        if (!empty($this->OriginalTransactionKey)) {
            return $this->payGlobal('payRemainder');
        }

        $this->data['services'][$this->type]['action'] = 'Pay';
        $this->data['services'][$this->type]['version'] = $this->version;

        return $this->payGlobal();
    }

    public function refund()
    {
        $this->data['services'][$this->type]['action'] = 'Refund';
        $this->data['services'][$this->type]['version'] = $this->version;

        return $this->refundGlobal();
    }

    /**
     * @throws Exception
     */
    public function payGlobal($customPayAction = null)
    {
        (!$customPayAction) ? $payAction = 'pay' : $payAction = $customPayAction;

        // Partial giftcard flow: OriginalTransactionKey is only valid with PayRemainder.
        if (!empty($this->OriginalTransactionKey) && $payAction === 'pay') {
            $payAction = 'payRemainder';
        }

        $basePayload = [
            'currency' => $this->currency,
            'amountDebit' => $this->amountDebit,
            'invoice' => $this->invoiceId,
            'description' => $this->description,
            'order' => $this->orderId,
            'returnURL' => $this->returnUrl,
            'pushURL' => $this->pushUrl,
            'platformName' => $this->platformName,
            'platformVersion' => $this->platformVersion,
            'moduleVersion' => $this->moduleVersion,
            'moduleSupplier' => $this->moduleSupplier,
            'moduleName' => $this->moduleName,
        ];

        if (!empty($this->OriginalTransactionKey)) {
            $basePayload['originalTransactionKey'] = $this->OriginalTransactionKey;
        }

        $this->payload = array_merge($basePayload, $this->payload);
        if ($this->returnToken !== '') {
            $this->payload['additionalParameters'][ReturnSession::PARAMETER] = $this->returnToken;
        }

        $mode = $this->getGatewayMode();
        // Pushes and returns for this invoice must come from the same gateway.
        $this->recordGatewayMode((string) $this->invoiceId, $mode);

        $buckaroo = $this->getBuckarooClient($mode);
        // Pay
        $response = $this->sendPayRequest($buckaroo, $payAction);

        $result = ResponseFactory::getResponse($response);
        $result->setGatewayMode($mode);

        return $result;
    }

    /**
     * Send the payment request with the SDK method of this payment type.
     *
     * @param BuckarooClient $buckaroo
     *
     * @return mixed the SDK transaction response
     */
    protected function sendPayRequest($buckaroo, string $payAction)
    {
        return $buckaroo->method($this->type)->$payAction($this->payload);
    }

    /**
     * Gateway mode of the method the shopper chose. The checkout sets it from the
     * method validated in request.php, because the SDK type can differ from it
     * (PayByBank sends an iDEAL request for ING on mobile).
     *
     * @throws Exception
     */
    protected function getGatewayMode(): string
    {
        if (is_string($this->mode) && $this->mode !== '') {
            return $this->mode;
        }

        return Config::getMode($this->type);
    }

    protected function recordGatewayMode(string $invoice, string $mode): void
    {
        (new RawTransactionModeRepository())->record($invoice, $mode);
    }

    /**
     * @throws Exception
     */
    public function refundGlobal()
    {
        $refund_amount = Tools::getValue('refund_amount') ? Tools::getValue('refund_amount') : $this->amountCredit;
        if (in_array($this->type, ['afterpay', 'billink'])) {
            $refundAmountDecimal = new DecimalNumber((string) $refund_amount);
            $this->data['articles'] = [[
                'refundType' => 'Return',
                'identifier' => 1,
                'description' => 'Refund',
                'quantity' => 1,
                'price' => $refundAmountDecimal->toPrecision(2),
                'vatPercentage' => 0,
            ]];
        }

        $this->data = array_merge($this->data,
            [
                'currency' => $this->currency,
                'amountDebit' => $this->amountDebit,
                'amountCredit' => $this->amountCredit,
                'invoice' => $this->invoiceId,
                'order' => $this->orderId,
                'description' => $this->description,
                'originalTransactionKey' => $this->OriginalTransactionKey,
            ]);

        $buckaroo = $this->getBuckarooClient(Config::getMode($this->type));
        // Refund
        $response = $buckaroo->method($this->type)->refund($this->data);

        return ResponseFactory::getResponse($response);
    }

    // @codingStandardsIgnoreStart

    /**
     * @throws Exception
     */
    public function verify($customVars = [])
    {
        // @codingStandardsIgnoreEnd
        $this->data['services'][$this->type]['action'] = 'verify';
        $this->data['services'][$this->type]['version'] = $this->version;

        $this->payload = array_merge($this->payload,
            [
                'returnURL' => $this->returnUrl,
                'pushURL' => $this->pushUrl,
                'platformName' => $this->platformName,
                'platformVersion' => $this->platformVersion,
                'moduleVersion' => $this->moduleVersion,
                'moduleSupplier' => $this->moduleSupplier,
                'moduleName' => $this->moduleName,
            ]);

        $buckaroo = $this->getBuckarooClient(Config::getMode($this->type));
        // Verify
        $response = $buckaroo->method('idin')->verify($this->payload);

        return ResponseFactory::getResponse($response);
    }

    public function setDescription($cartId)
    {
        $description = (string) Configuration::get('BUCKAROO_TRANSACTION_LABEL');
        preg_match_all('/{\w+}/', $description, $matches);

        if (!empty($matches[0])) {
            $order = Order::getByCartId($cartId);
            $context = $this->getContext();
            $shopName = ($context && isset($context->shop) && is_object($context->shop)) ? (string) $context->shop->name : '';
            $patterns = ['/{order_number}/', '/{shop_name}/'];
            $replacement = [$order->reference, $shopName];

            foreach ($matches[0] as $match) {
                if (!in_array("/$match/", $patterns)) {
                    $property = trim($match, '{}');
                    if (isset($order->$property)) {
                        $replacement[] = $order->$property;
                        $patterns[] = "/$match/";
                    }
                }
            }
            $patterns[] = '/{\w+}/';
            $description = preg_replace($patterns, $replacement, $description);
        }

        $this->description = $description;
    }
}
