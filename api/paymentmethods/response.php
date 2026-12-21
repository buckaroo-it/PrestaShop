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
require_once _PS_ROOT_DIR_ . '/modules/buckaroo3/vendor/autoload.php';

use Buckaroo\BuckarooClient;
use Buckaroo\Handlers\Reply\ReplyHandler;
use Buckaroo\PrestaShop\Src\Repository\RawTransactionModeRepository;
use Buckaroo\PrestaShop\Src\Service\BuckarooPaymentStatus;
use Buckaroo\PrestaShop\Src\Service\GatewayEnvironment;
use Buckaroo\Transaction\Response\TransactionResponse;

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class Response extends BuckarooAbstract
{
    private $validated = false;
    private $test = true;
    private $isPush;
    private ?string $gatewayMode = null;
    public $payment;
    public $payment_method;
    public $statuscode;
    public $statuscode_detail;
    public $status;
    public $statusmessage;
    public $message;
    public $invoice;
    public $invoicenumber;
    public $amount_credit;
    public $amount;
    public $currency;
    public $timestamp;
    public $ChannelError;
    public $brq_transaction_type;
    public $brq_relatedtransaction_partialpayment;
    public $brq_relatedtransaction_refund;
    public $transactions;
    public $parameterError;
    protected ?TransactionResponse $response = null;

    /**
     * Replaces the transaction status lookup at Buckaroo (tests).
     *
     * @var callable|null fn(string, string): ?TransactionResponse
     */
    private static $statusLookup;
    protected $logger;

    public function __construct(?TransactionResponse $response = null)
    {
        $this->logger = new CoreLogger(CoreLogger::INFO, 'response');
        $this->logger->logInfo("\n\n\n\n***************** Response start ***********************");

        if ($response) {
            $this->response = $response;
            $this->logger->logInfo('Response object provided directly');
        } else {
            $this->isPush = $this->isPushRequest();
            $this->logger->logInfo(
                $this->isPush
                    ? 'Response determined to be a push/return request'
                    : 'Response has no brq_statuscode (not a push/return payload)'
            );
            $this->parsePushRequest();
        }
    }

    protected function getPaymentCode(string $configCode): string
    {
        return $configCode === 'Capayable' ? 'in3' : $configCode;
    }

    private function parsePushRequest()
    {
        if (!$this->isPushRequest()) {
            $this->logger->logInfo('Not a push request');

            return false;
        }

        $this->payment = $this->setPostVariable('brq_payment');
        if (Tools::getValue('brq_payment_method')) {
            $this->payment_method = $this->getPaymentCode(Tools::getValue('brq_payment_method'));
        } elseif (Tools::getValue('brq_transaction_method')) {
            $this->payment_method = $this->getPaymentCode(Tools::getValue('brq_transaction_method'));
        }
        $this->statuscode = $this->digitsOrNull($this->setPostVariable('brq_statuscode'));
        $this->statusmessage = $this->setPostVariable('brq_statusmessage');
        $this->statuscode_detail = $this->setPostVariable('brq_statuscode_detail');
        $this->brq_relatedtransaction_partialpayment = $this->setPostVariable('brq_relatedtransaction_partialpayment');
        $this->brq_transaction_type = $this->setPostVariable('brq_transaction_type');
        $this->brq_relatedtransaction_refund = $this->setPostVariable('brq_relatedtransaction_refund');
        $this->invoice = $this->setPostVariable('brq_invoicenumber');
        $this->invoicenumber = $this->setPostVariable('brq_invoicenumber');
        $this->amount = $this->setPostVariable('brq_amount');
        $this->amount_credit = $this->setPostVariable('brq_amount_credit');
        $this->currency = $this->setPostVariable('brq_currency');
        $this->test = $this->setPostVariable('brq_test');
        $this->timestamp = $this->setPostVariable('brq_timestamp');
        $this->transactions = $this->setPostVariable('brq_transactions');

        $this->logger->logInfo('Parsed push request', [
            'statuscode' => $this->statuscode,
            'statusmessage' => $this->statusmessage,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'timestamp' => $this->timestamp,
        ]);

        if (!empty($this->statuscode) && isset($this->responseCodes[(int) $this->statuscode])) {
            $responseArray = $this->responseCodes[(int) $this->statuscode];
            $this->status = $responseArray['status'];
            $this->message = $responseArray['message'];
        }
    }

    /**
     * A status code is a number; anything else is not a status Buckaroo sent.
     *
     * @param mixed $value
     */
    private function digitsOrNull($value): ?string
    {
        return is_string($value) && ctype_digit($value) ? $value : null;
    }

    public function isSuccess(): bool
    {
        return $this->response->isSuccess();
    }

    public function isFailed(): bool
    {
        return $this->response->isFailed();
    }

    public function isCanceled(): bool
    {
        return $this->response->isCanceled();
    }

    public function isAwaitingConsumer(): bool
    {
        return $this->response->isAwaitingConsumer();
    }

    public function isPendingProcessing(): bool
    {
        return $this->response->isPendingProcessing();
    }

    public function isWaitingOnUserInput(): bool
    {
        return $this->response->isWaitingOnUserInput();
    }

    public function isRejected(): bool
    {
        return $this->response->isRejected();
    }

    private function isPushRequest(): bool
    {
        return (bool) Tools::getValue('brq_statuscode');
    }

    public function getServiceParameters()
    {
        return $this->response->getServiceParameters();
    }

    public function getBrqRelatedtransactionPartialpayment()
    {
        return $this->brq_relatedtransaction_partialpayment;
    }

    public function hasSomeError(): bool
    {
        return $this->response->hasSomeError();
    }

    public function getSomeError()
    {
        return $this->response->getSomeError();
    }

    /**
     * Whether the reply came from the test gateway: brq_test for a push or
     * return, IsTest for a direct transaction response.
     */
    public function isTest(): bool
    {
        if ($this->response) {
            return GatewayEnvironment::fromResponseFlag($this->response->get('IsTest')) === GatewayEnvironment::TEST;
        }

        return GatewayEnvironment::fromReplyFlag($this->test) === GatewayEnvironment::TEST;
    }

    /**
     * Gateway mode the direct response was requested on.
     */
    public function setGatewayMode(string $mode): void
    {
        $this->gatewayMode = $mode;
        $this->validated = false;
    }

    public function isValid(): bool
    {
        if (!$this->validated) {
            if ($this->isPush) {
                $buckaroo = new BuckarooClient(
                    trim((string) Configuration::get('BUCKAROO_MERCHANT_KEY')),
                    trim((string) Configuration::get('BUCKAROO_SECRET_KEY'))
                );
                try {
                    // Customer return may arrive as GET; push is usually POST. POST wins.
                    $data = Tools::getAllValues();
                    $reply_handler = new ReplyHandler($buckaroo->client()->config(), $data);
                    $reply_handler->validate();
                    $this->validated = $reply_handler->isValid()
                        && $this->isPushFromStartedGateway()
                        && $this->isConfirmedByBuckaroo();
                    $this->logger->logInfo('Push request validation status', ['validated' => $this->validated]);
                } catch (Throwable $e) {
                    $this->logger->logError('Push request validation failed', ['exception' => $e->getMessage()]);
                }
            } elseif ($this->response) {
                $this->validated = !$this->response->isValidationFailure() && $this->isResponseFromRequestedGateway();
                $this->logger->logInfo('Response validation status', ['validated' => $this->validated]);
            }
        }

        return $this->validated;
    }

    /**
     * A reply that reports a payment is checked against the transaction status at Buckaroo:
     * the same transaction must be paid, for the same invoice, amount and currency. When the
     * lookup fails the reply is not accepted, so Buckaroo sends the push again later.
     */
    private function isConfirmedByBuckaroo(): bool
    {
        if (!BuckarooPaymentStatus::isPaid((int) $this->statuscode)
            || !empty($this->amount_credit)
            || $this->isIdinReply()
        ) {
            return true;
        }

        $transactionKey = (string) ($this->transactions ?? '');
        if ($transactionKey === '' && $this->isDataRequestReply()) {
            return true;
        }
        if ($transactionKey === '') {
            return $this->refuseReply('no transaction key');
        }

        try {
            $status = $this->lookUpTransactionStatus($transactionKey, GatewayEnvironment::fromReplyFlag($this->test));
        } catch (Throwable $e) {
            return $this->refuseReply('status lookup failed: ' . $e->getMessage());
        }

        if ($status === null || !BuckarooPaymentStatus::isPaid((int) $status->getStatusCode())) {
            return $this->refuseReply('Buckaroo status ' . ($status !== null ? (string) $status->getStatusCode() : 'none'));
        }

        if (strcasecmp((string) $status->getInvoice(), urldecode((string) ($this->invoicenumber ?? ''))) !== 0
            || strcasecmp((string) $status->getCurrency(), (string) ($this->currency ?? '')) !== 0
            || !$this->sameAmount((string) $status->getAmount(), urldecode((string) ($this->amount ?? '')))
        ) {
            return $this->refuseReply('invoice, amount or currency differ from Buckaroo');
        }

        return true;
    }

    /**
     * A data request reply (Klarna reserve) carries a data request key instead of a
     * transaction key, so there is no transaction to look up.
     */
    private function isDataRequestReply(): bool
    {
        return trim((string) Tools::getValue('brq_datarequest')) !== '';
    }

    /**
     * An iDIN reply reports an identification, not a payment.
     */
    private function isIdinReply(): bool
    {
        return strtoupper((string) $this->payment_method) === 'IDIN'
            || strtoupper((string) Tools::getValue('brq_primary_service')) === 'IDIN';
    }

    /**
     * Status of one transaction at Buckaroo, on the gateway the reply came from.
     */
    protected function lookUpTransactionStatus(string $transactionKey, string $mode): ?TransactionResponse
    {
        if (self::$statusLookup !== null) {
            return (self::$statusLookup)($transactionKey, $mode);
        }

        $buckaroo = new BuckarooClient(
            trim((string) Configuration::get('BUCKAROO_MERCHANT_KEY')),
            trim((string) Configuration::get('BUCKAROO_SECRET_KEY')),
            $mode
        );

        return $buckaroo->transaction($transactionKey)->status();
    }

    /**
     * @param callable|null $lookup fn(string $transactionKey, string $mode): ?TransactionResponse
     */
    public static function useStatusLookup(?callable $lookup): void
    {
        self::$statusLookup = $lookup;
    }

    private function sameAmount(string $first, string $second): bool
    {
        if (!is_numeric($first) || !is_numeric($second)) {
            return false;
        }

        return (int) round((float) $first * 100) === (int) round((float) $second * 100);
    }

    private function refuseReply(string $reason): bool
    {
        $this->logger->logError('Reply not confirmed by Buckaroo', [
            'invoice' => urldecode((string) ($this->invoicenumber ?? '')),
            'reason' => $reason,
        ]);

        return false;
    }

    /**
     * Test and live replies share the secret key, so the signature alone does
     * not stop a test result from completing a live order.
     */
    private function isPushFromStartedGateway(): bool
    {
        $invoice = urldecode((string) ($this->invoicenumber ?? ''));
        $replyEnvironment = GatewayEnvironment::fromReplyFlag($this->test);
        $startedModes = $this->getStartedGatewayModes($invoice);

        if (GatewayEnvironment::replyMatches($startedModes, $replyEnvironment)) {
            return true;
        }

        $this->logger->logError('Push rejected: gateway environment does not match the payment', [
            'invoice' => $invoice,
            'reply' => $replyEnvironment,
            'started' => $startedModes,
        ]);

        return false;
    }

    /**
     * @return string[]
     */
    protected function getStartedGatewayModes(string $invoice): array
    {
        return (new RawTransactionModeRepository())->getModes($invoice);
    }

    private function isResponseFromRequestedGateway(): bool
    {
        $responseEnvironment = GatewayEnvironment::fromResponseFlag($this->response->get('IsTest'));
        if ($this->gatewayMode === null || $responseEnvironment === null) {
            return true;
        }

        if ($responseEnvironment === $this->gatewayMode) {
            return true;
        }

        $this->logger->logError('Response rejected: gateway environment does not match the request', [
            'requested' => $this->gatewayMode,
            'response' => $responseEnvironment,
        ]);

        return false;
    }

    public function hasSucceeded(): bool
    {
        if (isset($this->response)) {
            try {
                if ($this->isValid()) {
                    if ($this->isPendingProcessing() || $this->isAwaitingConsumer() || $this->isWaitingOnUserInput() || $this->isSuccess()) {
                        $this->logger->logInfo('Response has succeeded');

                        return true;
                    }
                }
            } catch (Exception $e) {
                $this->logger->logError('Exception while checking success', ['exception' => $e->getMessage()]);
            }
        } elseif (in_array($this->status, [self::BUCKAROO_PENDING_PAYMENT, self::BUCKAROO_SUCCESS])) {
            $this->logger->logInfo('Response status indicates success');

            return true;
        }

        $this->logger->logInfo('Response has not succeeded');

        return false;
    }

    /**
     * True only for a final 190. hasSucceeded() also accepts pending statuses
     * and must not be used to mark an order paid or book a payment.
     */
    public function isPaid(): bool
    {
        try {
            return $this->isValid() && BuckarooPaymentStatus::isPaid($this->getStatusCodeValue());
        } catch (Exception $e) {
            $this->logger->logError('Exception while checking paid status', ['exception' => $e->getMessage()]);
        }

        return false;
    }

    public function getStatusCodeValue(): int
    {
        if (isset($this->response)) {
            return (int) $this->response->getStatusCode();
        }

        return (int) $this->statuscode;
    }

    public function isRedirectRequired(): bool
    {
        return $this->response->hasRedirect();
    }

    public function getRedirectUrl(): string
    {
        return $this->response->getRedirectUrl();
    }

    public function getResponse(): ?TransactionResponse
    {
        return $this->response;
    }

    private function setPostVariable($key)
    {
        return Tools::getValue($key) ?? null;
    }

    public function getCartIdAndReferenceId($show = false)
    {
        $invoice = urldecode((string) ($this->invoicenumber ?? ''));
        [$cartId, $reference] = BuckarooPaymentStatus::parseInvoice($invoice);

        return $show == 'cartId' ? $cartId : $reference;
    }

    public function getCartId(): int
    {
        return $this->getCartIdAndReferenceId('cartId');
    }

    public function getReferenceId()
    {
        return $this->getCartIdAndReferenceId('reference');
    }

    public function isPartialPayment(): bool
    {
        return !empty($this->getGroupTransaction());
    }

    public function getRemainingAmount(): float
    {
        return $this->response->remaining_amount ?? 0;
    }

    public function getGroupTransaction()
    {
        $data = $this->response->data();
        if (isset($data['RequiredAction']['PayRemainderDetails']['GroupTransaction'])) {
            return $data['RequiredAction']['PayRemainderDetails']['GroupTransaction'];
        }

        return null;
    }

    public function getRemainderAmount()
    {
        $data = $this->response->data();
        if (!isset($data['RequiredAction']['PayRemainderDetails']['RemainderAmount'])
            || !is_scalar($data['RequiredAction']['PayRemainderDetails']['RemainderAmount'])
        ) {
            return 0;
        }

        return (float) $data['RequiredAction']['PayRemainderDetails']['RemainderAmount'];
    }
}
