<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Src\Entity\BkRefundRequest;
use Buckaroo\PrestaShop\Src\Push\PushPayload;
use Buckaroo\PrestaShop\Src\Refund\Push\Handler as PushHandler;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\PrestaShop\Tests\Unit\Push\JsonPushFixtures;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RefundTestSupport.php';
require_once __DIR__ . '/RefundResponseHandlerTest.php';
require_once __DIR__ . '/../Push/JsonPushFixtures.php';

class NoRefundYetEntityManager extends RecordingEntityManager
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

class RecordingPaymentService extends SpyPaymentService
{
    /** @var array<int,mixed> */
    public $args = [];

    public function create(\Order $order, string $transactionId, string $paymentMethod, float $amount)
    {
        $this->args = [$transactionId, $paymentMethod, $amount];
    }
}

/**
 * The refund push handler reads the push it is given, so a JSON refund push
 * is recorded like a form one.
 */
class RefundPushHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        \Configuration::$values = [];
    }

    public function testJsonRefundPushIsRecorded(): void
    {
        \Configuration::$values = [Settings::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT => '1'];
        $em = new NoRefundYetEntityManager();
        $payments = new RecordingPaymentService();
        $status = new SpyStatusService();
        $payload = PushPayload::fromJson(JsonPushFixtures::refund(['Invoice' => 'GGADEYTRM_55']), '', '');

        (new PushHandler($em, $payments, $status))->handle($payload);

        $this->assertCount(1, $em->persisted);
        /** @var BkRefundRequest $refund */
        $refund = $em->persisted[0];
        $this->assertSame(326, $refund->getOrderId());
        $this->assertSame(5.5, $refund->getAmount());
        $this->assertSame('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', $refund->getKey());
        $this->assertSame('5340604668D74435AA344E1428ED1292', $refund->getPaymentKey());
        $this->assertSame(BkRefundRequest::STATUS_SUCCESS, $refund->getStatus());
        $this->assertSame(['pushes' => [$payload->all()]], $refund->getData());
        $this->assertSame(['F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', 'ideal', -5.5], $payments->args);
        $this->assertTrue($status->refundedCalled);
    }
}
