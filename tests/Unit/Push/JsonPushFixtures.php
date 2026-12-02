<?php

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Push;

use Buckaroo\Config\DefaultConfig;
use Buckaroo\Handlers\HMAC\Generator;

/**
 * JSON push bodies in the shape Buckaroo sends them, plus a signer that uses
 * the SDK HMAC scheme over the exact body.
 */
final class JsonPushFixtures
{
    public const WEBSITE_KEY = 'TESTWEBSITEKEY';
    public const SECRET_KEY = 'a-test-secret-key-not-a-real-one';
    public const URI = 'https://shop.test/module/buckaroo3/return';

    /**
     * @param array<string,mixed> $overrides merged into Transaction
     */
    public static function payment(array $overrides = []): string
    {
        return self::encode(['Transaction' => array_replace(self::paymentTransaction(), $overrides)]);
    }

    /**
     * @param array<string,mixed> $overrides merged into Transaction
     */
    public static function refund(array $overrides = []): string
    {
        return self::encode(['Transaction' => array_replace(self::paymentTransaction(), [
            'Key' => 'F6E5D4C3B2A1F6E5D4C3B2A1F6E5D4C3',
            'TransactionType' => 'C102',
            'AmountDebit' => null,
            'AmountCredit' => 5.5,
            'MutationType' => 1,
            'RelatedTransactions' => [
                ['RelationType' => 'refund', 'RelatedTransactionKey' => '5340604668D74435AA344E1428ED1292'],
            ],
        ], $overrides)]);
    }

    /**
     * @param array<string,mixed> $overrides merged into DataRequest
     */
    public static function idin(array $overrides = []): string
    {
        return self::encode(['DataRequest' => array_replace([
            'Key' => 'D1D2D3D4D5D6D7D8D9D0D1D2D3D4D5D6',
            'ServiceCode' => 'IDIN',
            'Status' => [
                'Code' => ['Code' => 190, 'Description' => 'Success'],
                'SubCode' => ['Code' => 'S990', 'Description' => 'The request was successful.'],
                'DateTime' => '2026-11-30T10:00:00',
            ],
            'IsTest' => true,
            'Services' => [[
                'Name' => 'IDIN',
                'Action' => null,
                'Parameters' => [
                    ['Name' => 'ConsumerBIN', 'Value' => 'BIN-123'],
                    ['Name' => 'IsEighteenOrOlder', 'Value' => 'True'],
                ],
            ]],
            'AdditionalParameters' => ['AdditionalParameter' => [
                ['Name' => 'cid', 'Value' => '5'],
                ['Name' => 'cart', 'Value' => '77'],
            ]],
        ], $overrides)]);
    }

    public static function sign(string $body, string $uri = self::URI, string $secretKey = self::SECRET_KEY): string
    {
        $config = new DefaultConfig(self::WEBSITE_KEY, $secretKey);

        return 'hmac ' . (new Generator($config, $body, $uri, 'POST'))->generate();
    }

    /**
     * @return array<string,mixed>
     */
    private static function paymentTransaction(): array
    {
        return [
            'Key' => '5340604668D74435AA344E1428ED1292',
            'Invoice' => 'ABCDEF_42',
            'ServiceCode' => 'ideal',
            'Status' => [
                'Code' => ['Code' => 190, 'Description' => 'Success'],
                'SubCode' => ['Code' => 'S001', 'Description' => 'Transaction successfully processed'],
                'DateTime' => '2022-07-19T12:46:12',
            ],
            'IsTest' => true,
            'Order' => 'ABCDEF_42',
            'Currency' => 'EUR',
            'AmountDebit' => 10.1,
            'TransactionType' => 'C021',
            'Services' => [[
                'Name' => 'ideal',
                'Action' => null,
                'Parameters' => [
                    ['Name' => 'consumerIssuer', 'Value' => 'ABN AMRO'],
                ],
                'VersionAsProperty' => 2,
            ]],
            'CustomParameters' => null,
            'AdditionalParameters' => ['List' => [['Name' => 'initiated_by_shop', 'Value' => '1']]],
            'MutationType' => 1,
            'RelatedTransactions' => null,
            'IsCancelable' => false,
            'PaymentKey' => 'AEC974D455FF4A4B9B4C21E437A04838',
        ];
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES);
    }
}
