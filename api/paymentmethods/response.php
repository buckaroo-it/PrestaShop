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
use Buckaroo\PrestaShop\Src\Push\PushPayload;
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
    public $consumerMessage;
    public $parameterError;
    protected ?TransactionResponse $response = null;

    /**
     * Replaces the transaction status lookup at Buckaroo (tests).
     *
     * @var callable|null fn(string, string): ?TransactionResponse
     */
    private static $statusLookup;
    protected ?PushPayload $payload = null;
    protected $logger;

    /**
     * @param PushPayload|null $payload the push or return to read; the current request when null
     */
    public function __construct(?TransactionResponse $response = null, ?PushPayload $payload = null)
    {
        $this->logger = new CoreLogger('response');
        $this->logger->logDebug("\n\n\n\n***************** Response start ***********************");

        if ($response) {
            $this->response = $response;
            $this->logger->logDebug('Response object provided directly');
            $this->parseResponseObject();
        } else {
            $this->payload = $payload ?? PushPayload::fromRequest();
            $this->isPush = $this->isPushRequest();
            $this->logger->logDebug(
                $this->isPush
                    ? 'Response determined to be a push/return request (' . ($this->payload->isJson() ? 'JSON' : 'form') . ')'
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
            $this->logger->logDebug('Not a push request');

            return false;
        }

        $this->payment = $this->getPushValue('brq_payment');
        if ($this->getPushValue('brq_payment_method')) {
            $this->payment_method = $this->getPaymentCode((string) $this->getPushValue('brq_payment_method'));
        } elseif ($this->getPushValue('brq_transaction_method')) {
            $this->payment_method = $this->getPaymentCode((string) $this->getPushValue('brq_transaction_method'));
        }
        $this->statuscode = $this->digitsOrNull($this->getPushValue('brq_statuscode'));
        $this->statusmessage = $this->getPushValue('brq_statusmessage');
        $this->statuscode_detail = $this->getPushValue('brq_statuscode_detail');
        $this->brq_relatedtransaction_partialpayment = $this->getPushValue('brq_relatedtransaction_partialpayment');
        $this->brq_transaction_type = $this->getPushValue('brq_transaction_type');
        $this->brq_relatedtransaction_refund = $this->getPushValue('brq_relatedtransaction_refund');
        $this->invoice = $this->getPushValue('brq_invoicenumber');
        $this->invoicenumber = $this->getPushValue('brq_invoicenumber');
        $this->amount = $this->getPushValue('brq_amount');
        $this->amount_credit = $this->getPushValue('brq_amount_credit');
        $this->currency = $this->getPushValue('brq_currency');
        $this->test = $this->getPushValue('brq_test');
        $this->timestamp = $this->getPushValue('brq_timestamp');
        $this->transactions = $this->getPushValue('brq_transactions');

        $this->logger->logDebug('Parsed push request', [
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

    /**
     * Fill the public reply fields from a direct transaction response, the way
     * parsePushRequest() fills them from a push or return.
     */
    protected function parseResponseObject(): void
    {
        $data = $this->response->data();
        if (!is_array($data)) {
            return;
        }

        $service = $data['Services'][0]['Name'] ?? ($data['ServiceCode'] ?? null);
        if (is_string($service) && $service !== '') {
            $this->payment_method = $this->getPaymentCode($service);
        }

        $this->transactions = $this->scalarOrNull($data['Key'] ?? null);
        $this->invoice = $this->scalarOrNull($data['Invoice'] ?? null);
        $this->invoicenumber = $this->invoice;
        $this->amount = $this->scalarOrNull($data['AmountDebit'] ?? null);
        $this->currency = $this->scalarOrNull($data['Currency'] ?? null);

        // brq_statusmessage of a push carries the sub code text; fall back to the code text.
        $statusMessage = $this->scalarOrNull($data['Status']['SubCode']['Description'] ?? null);
        if ($statusMessage === null || $statusMessage === '') {
            $statusMessage = $this->scalarOrNull($data['Status']['Code']['Description'] ?? null);
        }
        $this->statusmessage = $statusMessage;

        if (isset($data['ConsumerMessage']) && is_array($data['ConsumerMessage'])) {
            $this->consumerMessage = $data['ConsumerMessage'];
        }

        $statusCode = (int) ($data['Status']['Code']['Code'] ?? 0);
        if (isset($this->responseCodes[$statusCode])) {
            $this->status = $this->responseCodes[$statusCode]['status'];
            $this->message = $this->responseCodes[$statusCode]['message'];
        }
    }

    /**
     * @param mixed $value
     */
    private function scalarOrNull($value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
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
        return $this->payload !== null && (bool) $this->payload->get('brq_statuscode');
    }

    /**
     * A field of the push or return by its form name (brq_*, ADD_*), whether
     * Buckaroo sent the push as form fields or as JSON. Null when absent.
     *
     * @return mixed|null
     */
    public function getPushValue(string $key)
    {
        return $this->payload !== null ? $this->payload->get($key) : null;
    }

    public function getPushPayload(): ?PushPayload
    {
        return $this->payload;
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
                    $this->validated = $this->payload->isSignatureValid($buckaroo->client()->config())
                        && $this->isPushFromStartedGateway()
                        && $this->isConfirmedByBuckaroo();
                    $this->logValidation('Push request validation status');
                } catch (Throwable $e) {
                    $this->logger->logError('Push request validation failed', ['exception' => $e->getMessage()]);
                }
            } elseif ($this->response) {
                $this->validated = !$this->response->isValidationFailure() && $this->isResponseFromRequestedGateway();
                $this->logValidation('Response validation status');
            }
        }

        return $this->validated;
    }

    /** A valid reply is routine (Debug); a rejected one is worth a Warning. */
    private function logValidation(string $message): void
    {
        if ($this->validated) {
            $this->logger->logDebug($message, ['validated' => true]);
        } else {
            $this->logger->logWarn($message, ['validated' => false]);
        }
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
        return trim((string) $this->getPushValue('brq_datarequest')) !== '';
    }

    /**
     * An iDIN reply reports an identification, not a payment.
     */
    private function isIdinReply(): bool
    {
        return strtoupper((string) $this->payment_method) === 'IDIN'
            || strtoupper((string) $this->getPushValue('brq_primary_service')) === 'IDIN';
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
                        $this->logger->logDebug('Response has succeeded');

                        return true;
                    }
                }
            } catch (Exception $e) {
                $this->logger->logError('Exception while checking success', ['exception' => $e->getMessage()]);
            }
        } elseif (in_array($this->status, [self::BUCKAROO_PENDING_PAYMENT, self::BUCKAROO_SUCCESS])) {
            $this->logger->logDebug('Response status indicates success');

            return true;
        }

        $this->logger->logDebug('Response has not succeeded');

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
