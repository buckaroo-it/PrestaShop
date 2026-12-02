<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Src\Entity\BkRefundRequest;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Refund\Payment\Service as PaymentService;
use Buckaroo\PrestaShop\Src\Refund\Request\Response\Handler as ResponseHandler;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Src\Refund\StatusService;
use Buckaroo\PrestaShop\Src\Repository\RawRefundRequestRepository;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RefundTestSupport.php';

/**
 * Test double for the Doctrine EntityManager that records persisted entities
 * instead of touching a database.
 */
class RecordingEntityManager extends \Doctrine\ORM\EntityManager
{
    /** @var array<int,object> */
    public $persisted = [];

    /** @var int */
    public $flushed = 0;

    public function persist($entity)
    {
        $this->persisted[] = $entity;
    }

    public function flush()
    {
        ++$this->flushed;
    }

    public function getRepository($className)
    {
        return new class {
            public function findBy($criteria)
            {
                return [];
            }

            public function findOneBy($criteria)
            {
                return null;
            }
        };
    }
}

class SpyStatusService extends StatusService
{
    /** @var bool */
    public $refundedCalled = false;

    public function __construct()
    {
        // Bypass the real constructor; no EntityManager needed for the spy.
    }

    public function setRefunded(\Order $order)
    {
        $this->refundedCalled = true;
    }
}

/**
 * Records the refund rows the handler writes; $recorded holds keys that exist already.
 */
class RecordingRefundRecords extends RawRefundRequestRepository
{
    /** @var array<int, array<string, mixed>> */
    public $rows = [];

    /** @var string[] */
    public $recorded = [];

    /** @var array<string, array{0:array<mixed>,1:string}> request body and status added to existing records */
    public $filled = [];

    public function __construct()
    {
    }

    public function completeExisting(string $refundKey, array $payload, string $status): void
    {
        $this->filled[$refundKey] = [$payload, $status];
    }

    public function insertIfNew(
        int $orderId,
        float $amount,
        string $status,
        string $refundKey,
        string $paymentKey,
        array $payload,
        array $data
    ): bool {
        if ($refundKey !== '' && in_array($refundKey, $this->recorded, true)) {
            return false;
        }
        $this->rows[] = compact('orderId', 'amount', 'status', 'refundKey', 'paymentKey', 'payload');
        if ($refundKey !== '') {
            $this->recorded[] = $refundKey;
        }

        return true;
    }
}

class SpyPaymentService extends PaymentService
{
    /** @var bool */
    public $createCalled = false;

    /** @var array<int, array{0:string,1:string,2:float}> refunds offered for booking */
    public $bookings = [];

    public function create(\Order $order, string $transactionId, string $paymentMethod, float $amount)
    {
        $this->createCalled = true;
    }

    public function bookRefundOnce(\Order $order, string $refundKey, string $paymentMethod, float $amount): bool
    {
        $this->bookings[] = [$refundKey, $paymentMethod, $amount];

        return true;
    }
}

/**
 * Verifies how the refund response handler treats Buckaroo responses:
 * a genuine error must surface (and not mark the order refunded), while a
 * successful refund must be recorded and the order status updated.
 */
class RefundResponseHandlerTest extends TestCase
{
    private function body(): array
    {
        return [
            'name' => 'fashioncheque',
            'amountCredit' => 28.80,
            'invoice' => 'GGADEYTRM_55',
            'originalTransactionKey' => 'ORIGKEY',
        ];
    }

    public function testFailedRefundThrowsAndIsRecordedAsFailed(): void
    {
        \Configuration::$values = [];
        $em = new RecordingEntityManager();
        $status = new SpyStatusService();
        $records = new RecordingRefundRecords();
        $handler = new ResponseHandler($em, new SpyPaymentService(), $status, $records);

        $failure = new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 490]],
            'Key' => 'REFUNDTX',
            'RequestErrors' => [
                'ChannelErrors' => [
                    ['ErrorMessage' => 'An unhandled exception occurred, please contact Buckaroo Technical Support.'],
                ],
            ],
        ]);

        $thrown = null;
        try {
            $handler->parse($failure, $this->body(), 326);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'A failed refund must raise an exception');
        $this->assertStringContainsString('unhandled exception', $thrown->getMessage());
        $this->assertFalse($status->refundedCalled, 'Order must not be marked refunded on failure');
        $this->assertCount(1, $records->rows);
        $this->assertSame(BkRefundRequest::STATUS_FAILED, $records->rows[0]['status']);
    }

    public function testSuccessfulRefundIsRecordedAndOrderMarkedRefunded(): void
    {
        \Configuration::$values = []; // negative-payment creation disabled
        $em = new RecordingEntityManager();
        $status = new SpyStatusService();
        $records = new RecordingRefundRecords();
        $handler = new ResponseHandler($em, new SpyPaymentService(), $status, $records);

        $success = new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 190]],
            'Key' => 'REFUNDTX2',
            'AmountCredit' => 28.80,
            'Services' => [['Name' => 'fashioncheque']],
            'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
        ]);

        $handler->parse($success, $this->body(), 326);

        $this->assertTrue($status->refundedCalled, 'Order must be marked refunded on success');
        $this->assertCount(1, $records->rows);
        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $records->rows[0]['status']);
        $this->assertEqualsWithDelta(28.80, $records->rows[0]['amount'], 0.001);
        $this->assertSame('REFUNDTX2', $records->rows[0]['refundKey']);
        $this->assertSame($this->body(), $records->rows[0]['payload']);
    }

    public function testRefundAlreadyRecordedByItsPushIsUpdatedNotDuplicated(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $recorded = (new BkRefundRequest())
            ->setKey('REFUNDTX3')
            ->setStatus(BkRefundRequest::STATUS_SUCCESS)
            ->setAmount(28.80)
            ->setOrderId(326)
            ->setPaymentKey('ORIGKEY')
            ->setPayload([])
            ->setData(['pushes' => []]);
        $em = new class($recorded) extends RecordingEntityManager {
            /** @var BkRefundRequest */
            private $recorded;

            public function __construct(BkRefundRequest $recorded)
            {
                $this->recorded = $recorded;
            }

            public function getRepository($className)
            {
                return new class($this->recorded) {
                    private $recorded;

                    public function __construct($recorded)
                    {
                        $this->recorded = $recorded;
                    }

                    public function findOneBy($criteria)
                    {
                        return ($criteria['key'] ?? null) === $this->recorded->getKey() ? $this->recorded : null;
                    }

                    public function findBy($criteria)
                    {
                        return [];
                    }
                };
            }
        };
        $payments = new SpyPaymentService();
        $records = new RecordingRefundRecords();
        $handler = new ResponseHandler($em, $payments, new SpyStatusService(), $records);

        $handler->parse(new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 190]],
            'Key' => 'REFUNDTX3',
            'AmountCredit' => 28.80,
            'Services' => [['Name' => 'ideal']],
            'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
        ]), $this->body(), 326);

        $this->assertSame([], $records->rows);
        $this->assertGreaterThan(0, $em->flushed);
        $this->assertSame($this->body(), $recorded->getPayload());
        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $recorded->getStatus());
        // Booked once per refund key, whichever request gets there first (RefundPaymentServiceTest).
        $this->assertSame('REFUNDTX3', $payments->bookings[0][0]);
        $this->assertFalse($payments->createCalled);
    }

    public function testPendingResponseKeepsTheSuccessThePushRecorded(): void
    {
        \Configuration::$values = [];
        $recorded = (new BkRefundRequest())->setKey('REFUNDTX5')->setStatus(BkRefundRequest::STATUS_SUCCESS)->setPayload([]);
        $em = $this->entityManagerWith($recorded);
        $handler = new ResponseHandler($em, new SpyPaymentService(), new SpyStatusService(), new RecordingRefundRecords());

        try {
            $handler->parse(new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 792]],
                'Key' => 'REFUNDTX5',
            ]), $this->body(), 326);
        } catch (\Throwable $e) {
        }

        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $recorded->getStatus());
        $this->assertSame($this->body(), $recorded->getPayload());
    }

    public function testRefundBeingBookedByItsPushIsNoFailure(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $payments = new class extends SpyPaymentService {
            public function bookRefundOnce(\Order $order, string $refundKey, string $paymentMethod, float $amount): bool
            {
                throw new PushInProgressException('busy');
            }
        };
        $status = new SpyStatusService();
        $handler = new ResponseHandler(new RecordingEntityManager(), $payments, $status, new RecordingRefundRecords());

        $handler->parse(new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 190]],
            'Key' => 'REFUNDTX6',
            'AmountCredit' => 28.80,
            'Services' => [['Name' => 'ideal']],
            'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
        ]), $this->body(), 326);

        $this->assertTrue($status->refundedCalled);
    }

    private function entityManagerWith(BkRefundRequest $recorded): RecordingEntityManager
    {
        return new class($recorded) extends RecordingEntityManager {
            private $recorded;

            public function __construct($recorded)
            {
                $this->recorded = $recorded;
            }

            public function getRepository($className)
            {
                return new class($this->recorded) {
                    private $recorded;

                    public function __construct($recorded)
                    {
                        $this->recorded = $recorded;
                    }

                    public function findOneBy($criteria)
                    {
                        return ($criteria['key'] ?? null) === $this->recorded->getKey() ? $this->recorded : null;
                    }

                    public function findBy($criteria)
                    {
                        return [];
                    }
                };
            }
        };
    }

    public function testRefundOfACancelledOrderLeavesItsState(): void
    {
        \Configuration::$values = [];
        \Order::$loadedState = 6;
        $status = new SpyStatusService();
        $handler = new ResponseHandler(
            new RecordingEntityManager(),
            new SpyPaymentService(),
            $status,
            new RecordingRefundRecords(),
            new OrderStateTransition([1], [6, 8], [2])
        );

        try {
            $handler->parse(new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 190]],
                'Key' => 'REFUNDTX7',
                'AmountCredit' => 28.80,
                'Services' => [['Name' => 'ideal']],
                'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
            ]), $this->body(), 326);
        } finally {
            \Order::$loadedState = null;
        }

        $this->assertFalse($status->refundedCalled);
    }

    public function testRequestBodyIsKeptWhenThePushInsertedTheRecordFirst(): void
    {
        \Configuration::$values = [];
        $records = new RecordingRefundRecords();
        $records->recorded = ['REFUNDTX8'];
        $handler = new ResponseHandler(new RecordingEntityManager(), new SpyPaymentService(), new SpyStatusService(), $records);

        $handler->parse(new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 190]],
            'Key' => 'REFUNDTX8',
            'AmountCredit' => 28.80,
            'Services' => [['Name' => 'ideal']],
            'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
        ]), $this->body(), 326);

        $this->assertSame(['REFUNDTX8' => [$this->body(), BkRefundRequest::STATUS_SUCCESS]], $records->filled);
    }

    public function testRefundRecordedByItsPushInBetweenIsNoFailure(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $records = new RecordingRefundRecords();
        $records->recorded = ['REFUNDTX4'];
        $payments = new SpyPaymentService();
        $status = new SpyStatusService();
        $handler = new ResponseHandler(new RecordingEntityManager(), $payments, $status, $records);

        $handler->parse(new TransactionResponse(null, [
            'Status' => ['Code' => ['Code' => 190]],
            'Key' => 'REFUNDTX4',
            'AmountCredit' => 28.80,
            'Services' => [['Name' => 'ideal']],
            'RelatedTransactions' => [['RelatedTransactionKey' => 'ORIGKEY']],
        ]), $this->body(), 326);

        $this->assertTrue($status->refundedCalled);
        $this->assertSame([], $records->rows);
        $this->assertSame('REFUNDTX4', $payments->bookings[0][0]);
    }

    public function testFailedRefundWithoutKeyIsStoredWithoutKey(): void
    {
        \Configuration::$values = [];
        $em = new RecordingEntityManager();
        $records = new RecordingRefundRecords();
        $handler = new ResponseHandler($em, new SpyPaymentService(), new SpyStatusService(), $records);

        try {
            $handler->parse(new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 491]],
            ]), $this->body(), 326);
        } catch (\Throwable $e) {
        }

        $this->assertCount(1, $records->rows);
        $this->assertSame('', $records->rows[0]['refundKey']);
    }
}
