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

namespace Buckaroo\PrestaShop\Tests\Unit\Reply;

use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../api/paymentmethods/paymentmethod.php';

/**
 * Payment request that records its payload instead of sending it.
 */
class ReturnTokenTestRequest extends \PaymentMethod
{
    protected $type = 'ideal';
    public $mode = 'test';

    /** @var array<string,mixed> */
    public $sent = [];

    /**
     * @param array<string,mixed> $payload
     */
    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
    }

    public function getBuckarooClient($mode)
    {
        return null;
    }

    protected function recordGatewayMode(string $invoice, string $mode): void
    {
    }

    protected function sendPayRequest($buckaroo, string $payAction)
    {
        $this->sent = $this->payload;

        return new TransactionResponse(null, []);
    }
}

/**
 * The payment request carries the token of the session next to its own parameters (BTI-1721).
 */
final class ReturnTokenRequestTest extends TestCase
{
    public function testThePaymentRequestCarriesTheToken(): void
    {
        $request = new ReturnTokenTestRequest(['additionalParameters' => ['email' => 'buyer@example.com']]);
        $request->returnToken = 'abc';
        $request->pay();

        self::assertSame(
            ['email' => 'buyer@example.com', ReturnSession::PARAMETER => 'abc'],
            $request->sent['additionalParameters']
        );
    }

    public function testARequestWithoutATokenIsUnchanged(): void
    {
        $request = new ReturnTokenTestRequest();
        $request->pay();

        self::assertArrayNotHasKey('additionalParameters', $request->sent);
    }
}
