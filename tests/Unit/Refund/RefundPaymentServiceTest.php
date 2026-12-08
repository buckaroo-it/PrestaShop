<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use Buckaroo\PrestaShop\Src\Push\PushInProgressException;
use Buckaroo\PrestaShop\Src\Push\PushStorageException;
use Buckaroo\PrestaShop\Src\Refund\Payment\Service as PaymentService;
use Buckaroo\PrestaShop\Tests\Unit\Push\ClaimTableDb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RefundTestSupport.php';
require_once __DIR__ . '/../Push/PushClaimRepositoryTest.php';

class RecordingRefundPayments extends PaymentService
{
    /** @var array<int, array{0:string,1:string,2:float}> */
    public $saved = [];

    /** @var string[] transaction keys of payments the order has already */
    public $existing = [];

    protected function hasPayment(\Order $order, string $transactionId): bool
    {
        return in_array($transactionId, $this->existing, true);
    }

    protected function savePayment(\Order $order, string $transactionId, string $paymentMethod, float $amount): void
    {
        $this->saved[] = [$transactionId, $paymentMethod, $amount];
    }
}

/**
 * The refund push, its fallback and the back-office refund response may each
 * book the same refund; it is booked as a negative payment once.
 */
class RefundPaymentServiceTest extends TestCase
{
    private const REFUND = 'F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3';

    public function testRefundIsBookedOnce(): void
    {
        $payments = new RecordingRefundPayments(new PushClaimRepository(new ClaimTableDb()));

        $this->assertTrue($payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80));
        $this->assertFalse($payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80));

        $this->assertSame([[self::REFUND, 'ideal', -28.80]], $payments->saved);
    }

    public function testOtherRefundsAreBookedToo(): void
    {
        $payments = new RecordingRefundPayments(new PushClaimRepository(new ClaimTableDb()));

        $payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -10.00);
        $payments->bookRefundOnce(new \Order(), 'A6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', 'ideal', -5.00);

        $this->assertCount(2, $payments->saved);
    }

    public function testFailedBookingCanBeRetried(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $failing = new class($claims) extends PaymentService {
            protected function hasPayment(\Order $order, string $transactionId): bool
            {
                return false;
            }

            protected function savePayment(\Order $order, string $transactionId, string $paymentMethod, float $amount): void
            {
                throw new \RuntimeException('save failed');
            }
        };

        try {
            $failing->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80);
            $this->fail('The save error must surface');
        } catch (\RuntimeException $e) {
        }

        $payments = new RecordingRefundPayments($claims);
        $this->assertTrue($payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80));
    }

    public function testRefundBeingBookedByAnotherRequestAsksForARetry(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $claims->claim(self::REFUND, 190, PushClaimRepository::TYPE_REFUND_PAYMENT);
        $payments = new RecordingRefundPayments($claims);

        $this->expectException(PushInProgressException::class);
        $payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80);
    }

    public function testPaymentThatWasNotSavedIsRetried(): void
    {
        $claims = new PushClaimRepository(new ClaimTableDb());
        $notSaved = new class($claims) extends PaymentService {
            protected function hasPayment(\Order $order, string $transactionId): bool
            {
                return false;
            }

            protected function newPayment(): \OrderPayment
            {
                return new class extends \OrderPayment {
                    public function save()
                    {
                        return false;
                    }
                };
            }
        };

        try {
            $notSaved->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80);
            $this->fail('A payment that was not saved must not count as booked');
        } catch (PushStorageException $e) {
        }

        $payments = new RecordingRefundPayments($claims);
        $this->assertTrue($payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80));
    }

    public function testRefundBookedBeforeTheUpgradeIsNotBookedAgain(): void
    {
        $payments = new RecordingRefundPayments(new PushClaimRepository(new ClaimTableDb()));
        $payments->existing = [self::REFUND];

        $this->assertFalse($payments->bookRefundOnce(new \Order(), self::REFUND, 'ideal', -28.80));
        $this->assertSame([], $payments->saved);
    }

    public function testRefundWithoutKeyIsNotBooked(): void
    {
        $payments = new RecordingRefundPayments(new PushClaimRepository(new ClaimTableDb()));

        $this->assertFalse($payments->bookRefundOnce(new \Order(), '', 'ideal', -28.80));
        $this->assertSame([], $payments->saved);
    }
}
