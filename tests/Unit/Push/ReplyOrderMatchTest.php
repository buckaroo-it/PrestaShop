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

namespace Buckaroo\PrestaShop\Tests\Unit\Push;

use Buckaroo\PrestaShop\Src\Push\PushClaimRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ReplyCheckTestSupport.php';

/**
 * A reply is processed only for its own order and with a transaction key in Buckaroo's format (BTI-2264).
 */
final class ReplyOrderMatchTest extends TestCase
{
    public const TRANSACTION = 'D3A1C0FFEE0000000000000000000001';

    protected function setUp(): void
    {
        \Db::reset();
        \Db::$namedLocksFree = true;
    }

    public function testReplyCarryingTheOrderReferenceIsForTheOrder(): void
    {
        $this->assertTrue($this->controller()->isFor($this->reply('GGADEYTRM'), new \Order(326)));
    }

    public function testReplyCarryingAnotherReferenceIsNotForTheOrder(): void
    {
        $this->assertFalse($this->controller()->isFor($this->reply('OTHERREF'), new \Order(326)));
        $this->assertFalse($this->controller()->isFor($this->reply(''), new \Order(326)));
    }

    public function testGiftcardReplyWithoutATransactionOnTheCartIsNotForTheOrder(): void
    {
        $this->assertFalse($this->controller()->isFor($this->reply('gc_1700000000'), new \Order(326)));
    }

    public function testReplyWithoutTransactionKeyIsProcessedAsBefore(): void
    {
        $this->assertSame(PushClaimRepository::CLAIMED, $this->controller()->claim(['', 190, PushClaimRepository::TYPE_PAYMENT]));
    }

    public function testReplyWithATransactionKeyInAnotherFormatIsNotProcessed(): void
    {
        $this->assertSame(
            PushClaimRepository::PROCESSED,
            $this->controller()->claim(['D3A1 C0FFEE;', 190, PushClaimRepository::TYPE_PAYMENT])
        );
    }

    private function reply(string $reference): object
    {
        return new class($reference) {
            public $transactions = ReplyOrderMatchTest::TRANSACTION;
            private $reference;

            public function __construct(string $reference)
            {
                $this->reference = $reference;
            }

            public function getReferenceId(): string
            {
                return $this->reference;
            }
        };
    }

    private function controller(): object
    {
        return new class extends \BuckarooCommonController {
            public function isFor($response, \Order $order): bool
            {
                return $this->isReplyForOrder($response, $order);
            }

            /**
             * @param array{0:string,1:int,2:string} $claim
             */
            public function claim(array $claim): string
            {
                return $this->claimReply($claim);
            }
        };
    }
}
