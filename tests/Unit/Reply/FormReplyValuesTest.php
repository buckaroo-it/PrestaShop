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

use Buckaroo\PrestaShop\Src\Push\PushPayload;
use Buckaroo\PrestaShop\Tests\Unit\Push\JsonPushFixtures;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Push/JsonPushFixtures.php';
require_once __DIR__ . '/../../../api/paymentmethods/responsefactory.php';

/**
 * Form reply whose payment was started without a recorded gateway mode.
 */
class FormReplyTestResponse extends \ResponseDefault
{
    protected function getStartedGatewayModes(string $invoice): array
    {
        return [];
    }
}

/**
 * The return and push read the invoice, and so the cart, as the reply check read it (BTI-2264).
 */
class FormReplyValuesTest extends TestCase
{
    protected function setUp(): void
    {
        \Response::useStatusLookup(static function (): TransactionResponse {
            return new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 190]],
                'Invoice' => 'ABCDEF_42',
                'Currency' => 'EUR',
                'AmountDebit' => 10.00,
            ]);
        });
        $_GET = [];
        $_POST = [];
        \Configuration::$values['BUCKAROO_MERCHANT_KEY'] = JsonPushFixtures::WEBSITE_KEY;
        \Configuration::$values['BUCKAROO_SECRET_KEY'] = JsonPushFixtures::SECRET_KEY;
    }

    protected function tearDown(): void
    {
        \Response::useStatusLookup(null);
        $_GET = [];
        $_POST = [];
        unset(
            \Configuration::$values['BUCKAROO_MERCHANT_KEY'],
            \Configuration::$values['BUCKAROO_SECRET_KEY']
        );
    }

    public function testReturnReadsTheCartFromTheCheckedInvoice(): void
    {
        $this->postReply($this->fields('ABCDEF_4&#50;'));

        $response = new FormReplyTestResponse(null, PushPayload::fromRequest());

        $this->assertTrue($response->isValid());
        $this->assertSame('ABCDEF_42', $response->invoicenumber);
        $this->assertSame(42, $response->getCartId());
        $this->assertSame('ABCDEF', $response->getReferenceId());
    }

    public function testReplyOfTheCurrentRequestReadsTheCartFromTheCheckedInvoice(): void
    {
        $this->postReply($this->fields('ABCDEF_4&#50;'));

        $response = \ResponseFactory::getResponse();

        $this->assertSame('ABCDEF_42', $response->invoicenumber);
        $this->assertSame(42, $response->getCartId());
    }

    public function testPaidReplyReadsTheCartFromTheCheckedInvoice(): void
    {
        $this->postReply($this->fields('ABCDEF_4&#50;', '190'));

        $response = new FormReplyTestResponse(null, PushPayload::fromRequest());

        $this->assertTrue($response->isValid());
        $this->assertSame(42, $response->getCartId());
    }

    public function testReplyWithoutEntitiesKeepsItsInvoice(): void
    {
        $this->postReply($this->fields('ABCDEF_42'));

        $response = new FormReplyTestResponse(null, PushPayload::fromRequest());

        $this->assertTrue($response->isValid());
        $this->assertSame(42, $response->getCartId());
        $this->assertSame('ABCDEF', $response->getReferenceId());
    }

    public function testReplyWithAnotherInvoiceThanTheOneSignedIsNotValid(): void
    {
        $fields = $this->fields('ABCDEF_42');
        $fields['brq_signature'] = $this->sign($fields);
        $fields['brq_invoicenumber'] = 'ABCDEF_4';
        $_POST = $fields;

        $response = new FormReplyTestResponse(null, PushPayload::fromRequest());

        $this->assertFalse($response->isValid());
    }

    public function testReplyWithoutTheWebsiteKeyIsNotValid(): void
    {
        $fields = $this->fields('ABCDEF_42');
        unset($fields['brq_websitekey']);
        $this->postReply($fields);

        $response = new FormReplyTestResponse(null, PushPayload::fromRequest());

        $this->assertFalse($response->isValid());
    }

    /**
     * @return array<string,string>
     */
    private function fields(string $invoice, string $statusCode = '791'): array
    {
        return [
            'brq_amount' => '10.00',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => $invoice,
            'brq_payment_method' => 'ideal',
            'brq_statuscode' => $statusCode,
            'brq_statusmessage' => 'Pending processing',
            'brq_test' => 'true',
            'brq_timestamp' => '2026-12-23 11:00:00',
            'brq_transactions' => 'ABCDEF0123456789ABCDEF0123456789',
            'brq_websitekey' => JsonPushFixtures::WEBSITE_KEY,
        ];
    }

    /**
     * Signs the fields and puts them on the request, as the shop receives them.
     *
     * @param array<string,string> $fields
     */
    private function postReply(array $fields): void
    {
        $fields['brq_signature'] = $this->sign($fields);
        $_POST = $fields + ['fc' => 'module', 'module' => 'buckaroo3', 'controller' => 'userreturn'];
    }

    /**
     * Same signing scheme as the SDK form reply check.
     *
     * @param array<string,string> $fields
     */
    private function sign(array $fields): string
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
}
