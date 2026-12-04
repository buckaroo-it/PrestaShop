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

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Refund;

use Buckaroo\PrestaShop\Controllers\admin\AdminRefundController;
use Buckaroo\PrestaShop\Src\Refund\Admin\Provider as RefundProvider;
use Buckaroo\PrestaShop\Src\Refund\OrderService;
use Buckaroo\PrestaShop\Src\Refund\Request\Handler as RefundRequestHandler;
use Buckaroo\PrestaShop\Src\Refund\Request\QuantityBasedBuilder;
use Buckaroo\PrestaShop\Src\Refund\Request\Response\Handler as RefundResponseHandler;
use Buckaroo\PrestaShop\Src\Refund\Settings;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

require_once __DIR__ . '/RefundTestSupport.php';

// The unit suite has no Symfony FrameworkBundle; these stand in for the parts the controller uses.
if (!class_exists('Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController')) {
    eval('
    namespace Symfony\\Bundle\\FrameworkBundle\\Controller;
    abstract class AbstractController
    {
        protected function addFlash(string $type, $message): void
        {
        }
    }
    ');
}
if (!class_exists('Symfony\\Component\\HttpFoundation\\JsonResponse')) {
    eval('
    namespace Symfony\\Component\\HttpFoundation;
    class JsonResponse
    {
        private $data;

        public function __construct($data = null)
        {
            $this->data = $data;
        }

        public function getContent()
        {
            return json_encode($this->data);
        }
    }
    ');
}
if (!interface_exists('Symfony\\Component\\HttpFoundation\\Session\\SessionInterface')) {
    eval('
    namespace Symfony\\Component\\HttpFoundation\\Session;
    interface SessionInterface
    {
    }
    ');
}
if (!class_exists('PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception\\InvalidCancelProductException')) {
    eval('
    namespace PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception;
    class InvalidCancelProductException extends OrderException
    {
        public const NO_REFUNDS = 7;
    }
    ');
}

final class AdminRefundControllerTest extends TestCase
{
    /** @var RefundRequestHandler&MockObject */
    private $refundHandler;

    /** @var OrderService&MockObject */
    private $orderService;

    /** @var array<string, mixed> */
    private $configuration;

    protected function setUp(): void
    {
        $this->configuration = \Configuration::$values;
        \Configuration::$values[Settings::LABEL_REFUND_CONF] = true;
        \Order::$loadedModule = null;
        \Order::$loadedPayments = [];
        $this->refundHandler = $this->createMock(RefundRequestHandler::class);
        $this->orderService = $this->createMock(OrderService::class);
    }

    protected function tearDown(): void
    {
        \Configuration::$values = $this->configuration;
        \Order::$loadedModule = null;
        \Order::$loadedPayments = [];
    }

    public function testAnOrderOfAnotherModuleGetsAGenericErrorAndNoRefund(): void
    {
        \Order::$loadedModule = 'ps_wirepayment';
        \Order::$loadedPayments = [new \OrderPayment()];

        $this->refundHandler->expects(self::never())->method('refund');
        $this->orderService->expects(self::never())->method('refund');

        self::assertSame(
            ['error' => true, 'message' => 'The refund could not be validated. Please reload the page and try again.'],
            $this->refund(326, '10.00')
        );
    }

    public function testAMissingOrderIdGetsAnErrorAndNoRefund(): void
    {
        $this->refundHandler->expects(self::never())->method('refund');
        $this->orderService->expects(self::never())->method('refund');

        self::assertTrue($this->refund(0, '10.00')['error']);
    }

    public function testRefundsTurnedOffGetAnErrorAndNoRefund(): void
    {
        \Configuration::$values[Settings::LABEL_REFUND_CONF] = false;
        \Order::$loadedPayments = [new \OrderPayment()];

        $this->refundHandler->expects(self::never())->method('refund');
        $this->orderService->expects(self::never())->method('refund');

        self::assertSame(
            ['error' => true, 'message' => 'Buckaroo refunds are turned off in the module settings.'],
            $this->refund(326, '10.00')
        );
    }

    public function testAModuleOrderIsRefundedOnItsBuckarooTransactionOnly(): void
    {
        $buckaroo = new \OrderPayment();
        $buckaroo->transaction_id = '4F1B2C3D4E5F';
        $buckaroo->amount = 28.80;
        $manual = new \OrderPayment();
        $manual->transaction_id = '';
        $manual->amount = 5.00;
        \Order::$loadedPayments = [$manual, $buckaroo];

        $this->refundHandler->expects(self::once())
            ->method('refund')
            ->willReturn($this->createMock(TransactionResponse::class));
        $this->orderService->expects(self::once())->method('refund')->with(self::anything(), 10.0);

        self::assertFalse($this->refund(326, '10.00')['error']);
    }

    /**
     * @return array<string, mixed>
     */
    private function refund(int $orderId, string $amount): array
    {
        $builder = $this->createMock(QuantityBasedBuilder::class);
        $builder->method('create')->willReturn([]);
        $provider = $this->createMock(RefundProvider::class);
        $provider->method('getMaxRefundAmount')->willReturn(28.80);

        $controller = new AdminRefundController(
            $builder,
            $this->refundHandler,
            $this->createMock(RefundResponseHandler::class),
            $this->orderService,
            $this->createMock(SessionInterface::class),
            null,
            $provider
        );

        $request = new Request();
        $request->query = new \Symfony\Component\HttpFoundation\ParameterBag([]);
        $request->request = new \Symfony\Component\HttpFoundation\ParameterBag(['orderId' => (string) $orderId, 'refundAmount' => $amount]);

        return json_decode((string) $controller->refund($request)->getContent(), true);
    }
}
