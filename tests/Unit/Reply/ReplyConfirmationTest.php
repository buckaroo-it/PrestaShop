<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Reply;

use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../api/paymentmethods/responsefactory.php';

/**
 * Reply whose payment was started on the live gateway.
 */
class ConfirmationReply extends \ResponseDefault
{
    protected function getStartedGatewayModes(string $invoice): array
    {
        return ['live'];
    }
}

class ReplyConfirmationTest extends TestCase
{
    private const WEBSITE_KEY = 'TESTWEBSITEKEY';
    private const SECRET_KEY = 'a-test-secret-key-not-a-real-one';
    private const KEY = 'F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3';

    /** @var array<int,array{0:string,1:string}> */
    private $lookups = [];

    /** @var array<string,mixed> */
    private $status = [];

    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];
        \Configuration::$values['BUCKAROO_MERCHANT_KEY'] = self::WEBSITE_KEY;
        \Configuration::$values['BUCKAROO_SECRET_KEY'] = self::SECRET_KEY;
        $this->lookups = [];
        $this->status = [
            'Status' => ['Code' => ['Code' => 190]],
            'Invoice' => 'XKBKNABJK_42',
            'Currency' => 'EUR',
            'AmountDebit' => 10.0,
        ];
        \Response::useStatusLookup(function (string $key, string $mode): TransactionResponse {
            $this->lookups[] = [$key, $mode];

            return new TransactionResponse(null, $this->status);
        });
    }

    protected function tearDown(): void
    {
        \Response::useStatusLookup(null);
        $_POST = [];
        unset(
            \Configuration::$values['BUCKAROO_MERCHANT_KEY'],
            \Configuration::$values['BUCKAROO_SECRET_KEY']
        );
    }

    public function testPaidReplyConfirmedByBuckarooIsValid(): void
    {
        $_POST = $this->signedPush([]);
        $reply = new ConfirmationReply();

        $this->assertTrue($reply->isValid());
        $this->assertTrue($reply->isPaid());
        $this->assertSame([[self::KEY, 'live']], $this->lookups);
    }

    /**
     * @return array<string, array{0: array<string,mixed>, 1: array<string,string>}>
     */
    public static function differingStatusProvider(): array
    {
        return [
            'not paid at Buckaroo' => [['Status' => ['Code' => ['Code' => 890]]], []],
            'other invoice' => [['Invoice' => 'XKBKNABJK_43'], []],
            'other amount' => [[], ['brq_amount' => '100.00']],
            'other currency' => [[], ['brq_currency' => 'USD']],
        ];
    }

    /**
     * @dataProvider differingStatusProvider
     *
     * @param array<string,mixed> $status
     * @param array<string,string> $push
     */
    public function testPaidReplyNotConfirmedByBuckarooIsNotValid(array $status, array $push): void
    {
        $this->status = array_replace($this->status, $status);
        $_POST = $this->signedPush($push);
        $reply = new ConfirmationReply();

        $this->assertFalse($reply->isValid());
        $this->assertFalse($reply->isPaid());
    }

    public function testPaidReplyIsNotValidWhenTheLookupFails(): void
    {
        \Response::useStatusLookup(static function (): TransactionResponse {
            throw new \RuntimeException('timeout');
        });
        $_POST = $this->signedPush([]);

        $this->assertFalse((new ConfirmationReply())->isValid());
    }

    public function testPaidReplyWithoutTransactionKeyIsNotValid(): void
    {
        $_POST = $this->signedPush(['brq_transactions' => '']);

        $this->assertFalse((new ConfirmationReply())->isValid());
        $this->assertSame([], $this->lookups);
    }

    public function testDataRequestReplyIsValidWithoutLookup(): void
    {
        $_POST = $this->signedPush([
            'brq_payment_method' => 'klarnakp',
            'brq_transactions' => null,
            'brq_datarequest' => 'D1D2D3D4D5D6D7D8D9D0D1D2D3D4D5D6',
        ]);
        $reply = new ConfirmationReply();

        $this->assertTrue($reply->isValid());
        $this->assertTrue($reply->isPaid());
        $this->assertSame([], $this->lookups);
    }

    public function testGroupTransactionReplyIsLookedUp(): void
    {
        $this->status = array_replace($this->status, ['Invoice' => 'WTLZPRAZW_18', 'AmountDebit' => 25.22]);
        $_POST = $this->signedPush([
            'brq_invoicenumber' => 'WTLZPRAZW_18',
            'brq_amount' => '25.22',
            'brq_transaction_type' => 'I150',
            'brq_mutationtype' => 'Informational',
            'brq_transactions' => '6B265425CFE24FB2B0062042C739E8D1',
        ]);

        $this->assertTrue((new ConfirmationReply())->isValid());
        $this->assertSame([['6B265425CFE24FB2B0062042C739E8D1', 'live']], $this->lookups);
    }

    public function testPartialPaymentReplyIsLookedUpForItsOwnAmount(): void
    {
        $this->status = array_replace($this->status, ['AmountDebit' => 5.0]);
        $_POST = $this->signedPush([
            'brq_amount' => '5.00',
            'brq_payment_method' => 'giftcard',
            'brq_relatedtransaction_partialpayment' => '6B265425CFE24FB2B0062042C739E8D1',
        ]);

        $this->assertTrue((new ConfirmationReply())->isValid());
        $this->assertSame([[self::KEY, 'live']], $this->lookups);
    }

    public function testStatusCodeMustBeANumber(): void
    {
        $_POST = $this->signedPush(['brq_statuscode' => '190x']);
        $reply = new ConfirmationReply();

        $this->assertNull($reply->statuscode);
        $this->assertNull($reply->status);
        $this->assertFalse($reply->isPaid());
        $this->assertFalse($reply->hasSucceeded());
    }

    public function testRepliesThatReportNoPaymentAreNotLookedUp(): void
    {
        $_POST = $this->signedPush(['brq_statuscode' => '890']);
        $this->assertTrue((new ConfirmationReply())->isValid());

        $_POST = $this->signedPush(['brq_amount_credit' => '10.00']);
        $this->assertTrue((new ConfirmationReply())->isValid());

        $this->assertSame([], $this->lookups);
    }

    public function testKeysAreUsedWithoutSurroundingWhitespace(): void
    {
        \Configuration::$values['BUCKAROO_SECRET_KEY'] = ' ' . self::SECRET_KEY . "\n";
        $_POST = $this->signedPush([]);

        $this->assertTrue((new ConfirmationReply())->isValid());
    }

    /**
     * @param array<string,string|null> $fields null leaves the field out
     *
     * @return array<string,string>
     */
    private function signedPush(array $fields): array
    {
        $data = array_filter(array_merge([
            'brq_amount' => '10.00',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => 'XKBKNABJK_42',
            'brq_payment_method' => 'ideal',
            'brq_statuscode' => '190',
            'brq_statusmessage' => 'Transaction successfully processed',
            'brq_test' => 'false',
            'brq_transactions' => self::KEY,
            'brq_websitekey' => self::WEBSITE_KEY,
        ], $fields), static function ($value): bool {
            return $value !== null;
        });

        $signed = $data;
        uksort($signed, static function ($a, $b): int {
            return strcmp(strtolower((string) $a), strtolower((string) $b));
        });
        $string = '';
        foreach ($signed as $key => $value) {
            $string .= $key . '=' . $value;
        }
        $data['brq_signature'] = sha1($string . self::SECRET_KEY);

        return $data;
    }
}
