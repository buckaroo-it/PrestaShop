<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Push;

use Buckaroo\PrestaShop\Src\Push\PushPayload;
use Buckaroo\PrestaShop\Src\Service\BuckarooIdinService;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/JsonPushFixtures.php';
require_once __DIR__ . '/../../../api/paymentmethods/responsefactory.php';

/**
 * Push response whose payment was started on the gateway modes the test sets.
 */
class JsonPushTestResponse extends \ResponseDefault
{
    /** @var string[] */
    public static $startedModes = [];

    protected function getStartedGatewayModes(string $invoice): array
    {
        return self::$startedModes;
    }
}

class JsonPushIdinService extends BuckarooIdinService
{
    /** @var array<int,array<int,mixed>> */
    public $calls = [];

    public function __construct()
    {
    }

    public function checkCustomerIdExists(int $customerId)
    {
        return false;
    }

    public function updateCustomerData($customerId, $consumerbin, $iseighteenorolder)
    {
        $this->calls[] = ['update', $customerId, $consumerbin, $iseighteenorolder];

        return true;
    }

    public function insertCustomerData($customerId, $consumerbin, $iseighteenorolder)
    {
        $this->calls[] = ['insert', $customerId, $consumerbin, $iseighteenorolder];

        return true;
    }
}

class JsonPushIdinReply extends \IdinResponse
{
    protected function getCartCustomerId(int $cartId): int
    {
        return $cartId === 77 ? 5 : 0;
    }

    protected function getStartedGatewayModes(string $invoice): array
    {
        return [];
    }
}

/**
 * A JSON push goes through the same parsing and validation as a form push.
 */
class JsonPushResponseTest extends TestCase
{
    protected function setUp(): void
    {
        \Response::useStatusLookup(static function (): TransactionResponse {
            return new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 190]],
                'Invoice' => 'ABCDEF_42',
                'Currency' => 'EUR',
                'AmountDebit' => 10.10,
            ]);
        });
        $_GET = [];
        $_POST = [];
        \Configuration::$values['BUCKAROO_MERCHANT_KEY'] = JsonPushFixtures::WEBSITE_KEY;
        \Configuration::$values['BUCKAROO_SECRET_KEY'] = JsonPushFixtures::SECRET_KEY;
        JsonPushTestResponse::$startedModes = [];
    }

    protected function tearDown(): void
    {
        \Response::useStatusLookup(null);
        unset(
            \Configuration::$values['BUCKAROO_MERCHANT_KEY'],
            \Configuration::$values['BUCKAROO_SECRET_KEY']
        );
    }

    public function testSignedJsonPaymentPushIsValidAndPaid(): void
    {
        $response = \ResponseFactory::getResponse(null, $this->signed(JsonPushFixtures::payment()));

        $this->assertInstanceOf(\ResponseDefault::class, $response);
        $this->assertTrue($response->isValid());
        $this->assertTrue($response->isPaid());
        $this->assertTrue($response->hasSucceeded());
        $this->assertSame('190', $response->statuscode);
        $this->assertSame(\BuckarooAbstract::BUCKAROO_SUCCESS, $response->status);
        $this->assertSame('ideal', $response->payment_method);
        $this->assertSame('5340604668D74435AA344E1428ED1292', $response->transactions);
        $this->assertSame('10.10', $response->amount);
        $this->assertSame('ABCDEF_42', $response->invoicenumber);
        $this->assertSame(42, $response->getCartId());
        $this->assertTrue($response->isTest());
    }

    public function testModifiedJsonPushIsNotValid(): void
    {
        $signature = JsonPushFixtures::sign(JsonPushFixtures::payment());
        $payload = PushPayload::fromJson(JsonPushFixtures::payment(['Status' => [
            'Code' => ['Code' => 190, 'Description' => 'Success'],
        ], 'AmountDebit' => 0.01]), $signature, JsonPushFixtures::URI);

        $response = \ResponseFactory::getResponse(null, $payload);

        $this->assertFalse($response->isValid());
        $this->assertFalse($response->isPaid());
    }

    public function testUnsignedJsonPushIsNotValid(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::payment(), '', JsonPushFixtures::URI);

        $this->assertFalse(\ResponseFactory::getResponse(null, $payload)->isValid());
    }

    public function testTestGatewayJsonPushForALivePaymentIsNotValid(): void
    {
        JsonPushTestResponse::$startedModes = ['live'];

        $response = new JsonPushTestResponse(null, $this->signed(JsonPushFixtures::payment()));

        $this->assertFalse($response->isValid());
    }

    public function testTestGatewayJsonPushForATestPaymentIsValid(): void
    {
        JsonPushTestResponse::$startedModes = ['test'];

        $response = new JsonPushTestResponse(null, $this->signed(JsonPushFixtures::payment()));

        $this->assertTrue($response->isValid());
    }

    public function testJsonRefundPushFillsTheRefundFields(): void
    {
        $response = \ResponseFactory::getResponse(null, $this->signed(JsonPushFixtures::refund()));

        $this->assertTrue($response->isValid());
        $this->assertSame('5340604668D74435AA344E1428ED1292', $response->brq_relatedtransaction_refund);
        $this->assertSame('5.50', $response->getPushValue('brq_amount_credit'));
        $this->assertSame('ideal', $response->getPushValue('brq_transaction_method'));
    }

    public function testJsonPartialPaymentPushFillsTheGroupField(): void
    {
        $response = \ResponseFactory::getResponse(null, $this->signed(JsonPushFixtures::payment([
            'RelatedTransactions' => [['RelationType' => 'partialpayment', 'RelatedTransactionKey' => 'GROUPKEY']],
        ])));

        $this->assertTrue($response->isValid());
        $this->assertSame('GROUPKEY', $response->brq_relatedtransaction_partialpayment);
    }

    public function testJsonIdinPushIsAnIdinResponse(): void
    {
        $this->assertInstanceOf(\IdinResponse::class, \ResponseFactory::getResponse(null, $this->signed(JsonPushFixtures::idin())));
    }

    public function testSignedJsonIdinPushIsStoredForTheCartsCustomer(): void
    {
        $service = new JsonPushIdinService();

        $reply = new JsonPushIdinReply(null, $service, $this->signed(JsonPushFixtures::idin()));

        $this->assertTrue($reply->storeCustomerVerification());
        $this->assertSame([['insert', 5, 'BIN-123', 'True']], $service->calls);
    }

    public function testUnsignedJsonIdinPushIsNotStored(): void
    {
        $service = new JsonPushIdinService();

        $reply = new JsonPushIdinReply(null, $service, PushPayload::fromJson(JsonPushFixtures::idin(), '', JsonPushFixtures::URI));

        $this->assertFalse($reply->storeCustomerVerification());
        $this->assertSame([], $service->calls);
    }

    public function testFormPushIsStillReadFromTheRequest(): void
    {
        $_POST = ['brq_statuscode' => '190', 'brq_invoicenumber' => 'ABCDEF_42', 'brq_payment_method' => 'ideal'];

        $response = \ResponseFactory::getResponse();

        $this->assertSame('190', $response->statuscode);
        $this->assertSame('ideal', $response->payment_method);
        $this->assertFalse($response->isValid());
    }

    private function signed(string $body): PushPayload
    {
        return PushPayload::fromJson($body, JsonPushFixtures::sign($body), JsonPushFixtures::URI);
    }
}
