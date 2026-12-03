<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Src\Entity\BkRefundRequest;
use Buckaroo\PrestaShop\Src\Push\OrderStateTransition;
use Buckaroo\PrestaShop\Src\Push\PushPayload;
use Buckaroo\PrestaShop\Src\Refund\Push\Handler as PushHandler;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Tests\Unit\Push\JsonPushFixtures;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RefundTestSupport.php';
require_once __DIR__ . '/RefundResponseHandlerTest.php';
require_once __DIR__ . '/../Push/JsonPushFixtures.php';

class NoRefundRecordEntityManager extends RecordingEntityManager
{
    public function getRepository($className)
    {
        return new class {
            public function findOneBy($criteria)
            {
                return null;
            }
        };
    }
}

/**
 * A refund push records the refund, and changes the order state only when the
 * order was paid.
 */
class RefundPushHandlerTest extends TestCase
{
    private const PAID = 2;
    private const CANCELLED = 6;

    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [
            'brq_invoicenumber' => 'GGADEYTRM_55',
            'brq_statuscode' => '190',
            'brq_amount_credit' => '28.80',
            'brq_transactions' => 'F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3',
            'brq_relatedtransaction_refund' => '5340604668D74435AA344E1428ED1292',
            'brq_transaction_method' => 'ideal',
        ];
    }

    protected function tearDown(): void
    {
        $_POST = [];
        \Order::$byCart = null;
        \Configuration::$values = [];
    }

    private function transition(): OrderStateTransition
    {
        return new OrderStateTransition([1], [self::CANCELLED, 8], [self::PAID]);
    }

    private function orderIn(int $state): \Order
    {
        $order = new \Order(326);
        $order->current_state = $state;
        \Order::$byCart = $order;

        return $order;
    }

    public function testRefundPushForACancelledOrderLeavesItsStateUnchanged(): void
    {
        $this->orderIn(self::CANCELLED);
        $em = new NoRefundRecordEntityManager();
        $status = new SpyStatusService();

        (new PushHandler($em, new SpyPaymentService(), $status, $this->transition()))->handle();

        $this->assertFalse($status->refundedCalled);
        $this->assertCount(1, $em->persisted);
        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $em->persisted[0]->getStatus());
    }

    public function testRefundPushForAPaidOrderMarksItRefunded(): void
    {
        $this->orderIn(self::PAID);
        $em = new NoRefundRecordEntityManager();
        $status = new SpyStatusService();

        (new PushHandler($em, new SpyPaymentService(), $status, $this->transition()))->handle();

        $this->assertTrue($status->refundedCalled);
        $this->assertCount(1, $em->persisted);
        $this->assertSame('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', $em->persisted[0]->getKey());
        $this->assertSame(326, $em->persisted[0]->getOrderId());
    }

    public function testSuccessfulPushBooksTheRefundAlsoWhenItWasRecordedBefore(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $this->orderIn(self::PAID);
        $recorded = (new BkRefundRequest())->setKey('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3')->setStatus(BkRefundRequest::STATUS_FAILED);
        $em = new class($recorded) extends RecordingEntityManager {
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
                        return $this->recorded;
                    }
                };
            }
        };
        $payments = new SpyPaymentService();

        (new PushHandler($em, $payments, new SpyStatusService(), $this->transition()))->handle();

        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $recorded->getStatus());
        $this->assertSame([['F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', 'ideal', -28.80]], $payments->bookings);
    }

    public function testLaterPendingPushKeepsTheRecordedSuccess(): void
    {
        $_POST['brq_statuscode'] = '792';
        $this->orderIn(self::PAID);
        $recorded = (new BkRefundRequest())->setKey('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3')->setStatus(BkRefundRequest::STATUS_SUCCESS);

        (new PushHandler($this->entityManagerWith($recorded), new SpyPaymentService(), new SpyStatusService(), $this->transition()))->handle();

        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $recorded->getStatus());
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
                        return $this->recorded;
                    }
                };
            }
        };
    }

    public function testFailedRefundPushLeavesTheOrderState(): void
    {
        $_POST['brq_statuscode'] = '490';
        $this->orderIn(self::PAID);
        $status = new SpyStatusService();

        (new PushHandler(new NoRefundRecordEntityManager(), new SpyPaymentService(), $status, $this->transition()))->handle();

        $this->assertFalse($status->refundedCalled);
    }

    public function testPendingPushBooksNothing(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $_POST['brq_statuscode'] = '791';
        $this->orderIn(self::PAID);
        $payments = new SpyPaymentService();

        (new PushHandler(new NoRefundRecordEntityManager(), $payments, new SpyStatusService(), $this->transition()))->handle();

        $this->assertSame([], $payments->bookings);
    }

    /**
     * The refund push handler reads the push it is given, so a JSON refund push
     * is recorded like a form one (BTI-2093).
     */
    public function testJsonRefundPushIsRecorded(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $_POST = [];
        $this->orderIn(self::PAID);
        $em = new NoRefundRecordEntityManager();
        $payments = new SpyPaymentService();
        $status = new SpyStatusService();
        $payload = PushPayload::fromJson(JsonPushFixtures::refund(['Invoice' => 'GGADEYTRM_55']), '', '');

        (new PushHandler($em, $payments, $status, $this->transition()))->handle($payload);

        $this->assertCount(1, $em->persisted);
        /** @var BkRefundRequest $refund */
        $refund = $em->persisted[0];
        $this->assertSame(326, $refund->getOrderId());
        $this->assertSame(5.5, $refund->getAmount());
        $this->assertSame('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', $refund->getKey());
        $this->assertSame('5340604668D74435AA344E1428ED1292', $refund->getPaymentKey());
        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $refund->getStatus());
        $this->assertSame(['pushes' => [$payload->all()]], $refund->getData());
        $this->assertSame([['F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', 'ideal', -5.5]], $payments->bookings);
        $this->assertTrue($status->refundedCalled);
    }
}
