<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Push;

use Buckaroo\PrestaShop\Src\Push\PushPayload;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/JsonPushFixtures.php';

/**
 * A push arrives as form fields or as a JSON body; both must read the same.
 */
class PushPayloadTest extends TestCase
{
    public function testJsonPaymentPushReadsLikeTheFormPush(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::payment(), 'hmac key:hash:nonce:1', 'shop.test/push');

        $this->assertTrue($payload->isJson());
        $this->assertSame('190', $payload->get('brq_statuscode'));
        $this->assertSame('S001', $payload->get('brq_statuscode_detail'));
        $this->assertSame('Transaction successfully processed', $payload->get('brq_statusmessage'));
        $this->assertSame('ABCDEF_42', $payload->get('brq_invoicenumber'));
        $this->assertSame('5340604668D74435AA344E1428ED1292', $payload->get('brq_transactions'));
        $this->assertSame('AEC974D455FF4A4B9B4C21E437A04838', $payload->get('brq_payment'));
        $this->assertSame('ideal', $payload->get('brq_payment_method'));
        $this->assertSame('ideal', $payload->get('brq_transaction_method'));
        $this->assertSame('C021', $payload->get('brq_transaction_type'));
        $this->assertSame('10.10', $payload->get('brq_amount'));
        $this->assertSame('EUR', $payload->get('brq_currency'));
        $this->assertSame('true', $payload->get('brq_test'));
        $this->assertSame('2022-07-19T12:46:12', $payload->get('brq_timestamp'));
        $this->assertSame('ABN AMRO', $payload->get('brq_SERVICE_ideal_consumerIssuer'));
        $this->assertSame('1', $payload->get('ADD_initiated_by_shop'));
        $this->assertNull($payload->get('brq_relatedtransaction_refund'));
    }

    public function testSignedJsonPushIsValid(): void
    {
        $body = JsonPushFixtures::payment();
        $payload = PushPayload::fromJson($body, JsonPushFixtures::sign($body), JsonPushFixtures::URI);

        $this->assertTrue($payload->isSignatureValid($this->config()));
    }

    public function testJsonPushSignedAsSentIsValidWhateverItsFormatting(): void
    {
        $body = "{\n  \"Transaction\": {\"Key\": \"ABC\", \"AmountDebit\": 10.10, \"Invoice\": \"a\\/b\"}\n}";
        $payload = PushPayload::fromJson($body, JsonPushFixtures::sign($body), JsonPushFixtures::URI);

        $this->assertTrue($payload->isSignatureValid($this->config()));
    }

    /**
     * @dataProvider hostProvider
     */
    public function testJsonPushToTheRequestedUrlIsValid(string $host): void
    {
        $path = '/module/buckaroo3/return?id_lang=1';
        $body = JsonPushFixtures::payment();
        $signature = JsonPushFixtures::sign($body, 'https://' . $host . $path);
        $uri = PushPayload::uriFromServer(['HTTP_HOST' => $host, 'REQUEST_URI' => $path]);

        $this->assertTrue(PushPayload::fromJson($body, $signature, $uri)->isSignatureValid($this->config()));
    }

    /**
     * @return array<string,array{string}>
     */
    public function hostProvider(): array
    {
        return [
            'domain' => ['shop.test'],
            'host without a dot' => ['localhost'],
            'host and port without a dot' => ['localhost:8080'],
        ];
    }

    public function testJsonPushBehindAProxyIsCheckedAgainstTheForwardedHost(): void
    {
        $path = '/module/buckaroo3/return';
        $body = JsonPushFixtures::payment();
        $signature = JsonPushFixtures::sign($body, 'https://shop.example.com' . $path);
        $uri = PushPayload::uriFromServer([
            'HTTP_HOST' => 'web:80',
            'HTTP_X_FORWARDED_HOST' => 'shop.example.com, proxy.internal',
            'REQUEST_URI' => $path,
        ]);

        $this->assertTrue(PushPayload::fromJson($body, $signature, $uri)->isSignatureValid($this->config()));
    }

    public function testRequestWithoutHostHasNoUri(): void
    {
        $this->assertSame('', PushPayload::uriFromServer(['REQUEST_URI' => '/x']));
    }

    public function testModifiedJsonPushIsInvalid(): void
    {
        $body = JsonPushFixtures::payment();
        $signature = JsonPushFixtures::sign($body);
        $modified = JsonPushFixtures::payment(['AmountDebit' => 999.99]);

        $this->assertFalse(PushPayload::fromJson($modified, $signature, JsonPushFixtures::URI)->isSignatureValid($this->config()));
    }

    public function testJsonPushSignedWithAnotherKeyIsInvalid(): void
    {
        $body = JsonPushFixtures::payment();
        $signature = JsonPushFixtures::sign($body, JsonPushFixtures::URI, 'another-secret-key');

        $this->assertFalse(PushPayload::fromJson($body, $signature, JsonPushFixtures::URI)->isSignatureValid($this->config()));
    }

    public function testJsonPushSignedForAnotherUrlIsInvalid(): void
    {
        $body = JsonPushFixtures::payment();
        $signature = JsonPushFixtures::sign($body, 'https://other.test/push');

        $this->assertFalse(PushPayload::fromJson($body, $signature, JsonPushFixtures::URI)->isSignatureValid($this->config()));
    }

    public function testJsonPushWithoutAuthorizationHeaderIsInvalid(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::payment(), '', JsonPushFixtures::URI);

        $this->assertFalse($payload->isSignatureValid($this->config()));
    }

    public function testUnsignedFormPushIsInvalid(): void
    {
        $payload = PushPayload::fromForm(['brq_statuscode' => '190', 'brq_invoicenumber' => 'ABCDEF_42']);

        $this->assertFalse($payload->isJson());
        $this->assertSame('190', $payload->get('brq_statuscode'));
        $this->assertFalse($payload->isSignatureValid($this->config()));
    }

    public function testRequestWithJsonContentTypeIsReadAsJson(): void
    {
        $body = JsonPushFixtures::payment();
        $payload = PushPayload::fromRequestParts(['fc' => 'module'], 'application/json; charset=utf-8', $body, 'hmac x', 'shop.test/push');

        $this->assertTrue($payload->isJson());
        $this->assertSame('190', $payload->get('brq_statuscode'));
    }

    public function testJsonBodyIsRecognisedWithoutContentType(): void
    {
        $payload = PushPayload::fromRequestParts([], '', JsonPushFixtures::idin(), '', '');

        $this->assertTrue($payload->isJson());
        $this->assertSame('IDIN', $payload->get('brq_primary_service'));
    }

    public function testFormFieldsWinOverABody(): void
    {
        $payload = PushPayload::fromRequestParts(['brq_statuscode' => '490'], 'application/json', JsonPushFixtures::payment(), '', '');

        $this->assertFalse($payload->isJson());
        $this->assertSame('490', $payload->get('brq_statuscode'));
    }

    public function testRequestWithoutPushIsAnEmptyFormPayload(): void
    {
        $payload = PushPayload::fromRequestParts(['fc' => 'module'], 'text/plain', 'not json', '', '');

        $this->assertFalse($payload->isJson());
        $this->assertNull($payload->get('brq_statuscode'));
    }

    public function testInvalidJsonBodyHasNoFields(): void
    {
        $payload = PushPayload::fromRequestParts([], 'application/json', '{not json', '', '');

        $this->assertTrue($payload->isJson());
        $this->assertSame([], $payload->all());
        $this->assertFalse($payload->isSignatureValid($this->config()));
    }

    public function testJsonRefundPushNamesTheRefundedPayment(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::refund(), '', '');

        $this->assertSame('5340604668D74435AA344E1428ED1292', $payload->get('brq_relatedtransaction_refund'));
        $this->assertSame('F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3', $payload->get('brq_transactions'));
        $this->assertSame('5.50', $payload->get('brq_amount_credit'));
        $this->assertNull($payload->get('brq_amount'));
        $this->assertSame('ideal', $payload->get('brq_transaction_method'));
    }

    public function testJsonPartialPaymentPushNamesTheGroupTransaction(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::payment([
            'ServiceCode' => 'giftcard',
            'RelatedTransactions' => [['RelationType' => 'partialpayment', 'RelatedTransactionKey' => 'GROUPKEY']],
        ]), '', '');

        $this->assertSame('GROUPKEY', $payload->get('brq_relatedtransaction_partialpayment'));
        $this->assertSame('giftcard', $payload->get('brq_payment_method'));
    }

    public function testJsonReservationPushNamesActionAndReservation(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::payment([
            'Services' => [['Name' => 'klarnakp', 'Action' => 'CancelReservation', 'Parameters' => []]],
            'RelatedTransactions' => [['RelationType' => 'OriginalReservation', 'RelatedTransactionKey' => 'RESERVEKEY']],
        ]), '', '');

        $this->assertSame('CancelReservation', $payload->get('brq_actioncode'));
        $this->assertSame('RESERVEKEY', $payload->get('brq_originalreservation_datarequest_key'));
    }

    public function testJsonIdinPushReadsLikeTheFormPush(): void
    {
        $payload = PushPayload::fromJson(JsonPushFixtures::idin(), '', '');

        $this->assertSame('IDIN', $payload->get('brq_primary_service'));
        $this->assertSame('D1D2D3D4D5D6D7D8D9D0D1D2D3D4D5D6', $payload->get('brq_datarequest'));
        $this->assertSame('BIN-123', $payload->get('brq_SERVICE_idin_ConsumerBIN'));
        $this->assertSame('True', $payload->get('brq_SERVICE_idin_IsEighteenOrOlder'));
        $this->assertSame('5', $payload->get('ADD_cid'));
        $this->assertSame('77', $payload->get('ADD_cart'));
        $this->assertNull($payload->get('brq_transactions'));
    }

    public function testLogDumpLeavesOutTheAuthorizationHeaderAndRawBody(): void
    {
        $body = JsonPushFixtures::payment();
        $header = JsonPushFixtures::sign($body);

        $dump = print_r(PushPayload::fromJson($body, $header, JsonPushFixtures::URI), true);

        $this->assertStringNotContainsString($header, $dump);
        $this->assertStringNotContainsString('"Transaction"', $dump);
        $this->assertStringContainsString('brq_statuscode', $dump);
    }

    public function testLogDumpLeavesOutCustomerDataAndSignature(): void
    {
        $dump = print_r(PushPayload::fromForm([
            'brq_statuscode' => '190',
            'brq_SERVICE_ideal_consumerIBAN' => 'NL13TEST0123456789',
            'brq_SERVICE_idin_ConsumerBIN' => 'BIN-SECRET',
            'brq_signature' => 'sig-value',
        ]), true);

        $this->assertStringNotContainsString('NL13TEST0123456789', $dump);
        $this->assertStringNotContainsString('BIN-SECRET', $dump);
        $this->assertStringNotContainsString('sig-value', $dump);
        $this->assertStringContainsString('form', $dump);
    }

    public function testAllHoldsOnlyThePushFields(): void
    {
        $payload = PushPayload::fromForm([
            'fc' => 'module',
            'controller' => 'return',
            'brq_statuscode' => '190',
            'ADD_cid' => '5',
            'cust_note' => 'x',
        ]);

        $this->assertSame(['brq_statuscode' => '190', 'ADD_cid' => '5', 'cust_note' => 'x'], $payload->all());
    }

    public function testFormFieldsAreReadAsTheSignatureCheckReadsThem(): void
    {
        $fields = [
            'brq_invoicenumber' => 'ABCDEF&#95;42',
            'brq_websitekey' => JsonPushFixtures::WEBSITE_KEY,
            'brq_statuscode' => '190',
            'brq_statusmessage' => 'Paid &amp; confirmed',
            'brq_transactions' => '5340604668D74435AA344E1428ED1292',
            'ADD_note' => 'caf&eacute;',
        ];
        $fields['brq_signature'] = $this->signForm($fields);
        $fields['controller'] = 'a&amp;b';

        $payload = PushPayload::fromForm($fields);

        $this->assertTrue($payload->isSignatureValid($this->config()));
        $this->assertSame('ABCDEF_42', $payload->get('brq_invoicenumber'));
        $this->assertSame('Paid & confirmed', $payload->get('brq_statusmessage'));
        $this->assertSame('café', $payload->get('ADD_note'));
        $this->assertSame('ABCDEF_42', $payload->all()['brq_invoicenumber']);
        $this->assertSame('a&amp;b', $payload->get('controller'), 'shop parameters are left as received');
    }

    public function testFormFieldsWithoutEntitiesAreReadUnchanged(): void
    {
        $fields = ['brq_invoicenumber' => 'ABCDEF_42', 'brq_statuscode' => '190', 'brq_websitekey' => JsonPushFixtures::WEBSITE_KEY];
        $fields['brq_signature'] = $this->signForm($fields);

        $payload = PushPayload::fromForm($fields);

        $this->assertTrue($payload->isSignatureValid($this->config()));
        $this->assertSame('ABCDEF_42', $payload->get('brq_invoicenumber'));
    }

    public function testCartIdIsTakenFromTheCheckedInvoice(): void
    {
        $fields = ['brq_invoicenumber' => 'ABCDEF_4&#50;', 'brq_statuscode' => '190', 'brq_websitekey' => JsonPushFixtures::WEBSITE_KEY];
        $fields['brq_signature'] = $this->signForm($fields);

        $payload = PushPayload::fromForm($fields);
        $this->assertTrue($payload->isSignatureValid($this->config()));

        [$cartId, $reference] = \Buckaroo\PrestaShop\Src\Service\BuckarooPaymentStatus::parseInvoice((string) $payload->get('brq_invoicenumber'));
        $this->assertSame(42, $cartId);
        $this->assertSame('ABCDEF', $reference);
    }

    /**
     * Same signing scheme as the SDK form reply check.
     *
     * @param array<string,string> $fields
     */
    private function signForm(array $fields): string
    {
        $fields = array_filter($fields, static function ($key) {
            $key = strtolower((string) $key);

            return $key !== 'brq_signature' && in_array(explode('_', $key)[0], ['brq', 'add', 'cust'], true);
        }, ARRAY_FILTER_USE_KEY);
        uksort($fields, static function ($a, $b): int {
            return strcmp(strtolower((string) $a), strtolower((string) $b));
        });

        $string = '';
        foreach ($fields as $key => $value) {
            $string .= $key . '=' . html_entity_decode($value);
        }

        return sha1($string . JsonPushFixtures::SECRET_KEY);
    }

    private function config(): \Buckaroo\Config\Config
    {
        return new \Buckaroo\Config\DefaultConfig(JsonPushFixtures::WEBSITE_KEY, JsonPushFixtures::SECRET_KEY);
    }
}
