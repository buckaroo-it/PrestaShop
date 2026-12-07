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

namespace Buckaroo\PrestaShop\Tests\Unit\Logs;

use Buckaroo\PrestaShop\Src\Config\Config;
use Buckaroo\PrestaShop\Src\Logs\LogContext;
use Buckaroo\PrestaShop\Src\Logs\LogLevel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../api/corelogger.php';

/**
 * What CoreLogger writes for the message and the context of an entry.
 */
final class LogContextTest extends TestCase
{
    /** @var string */
    private $file;

    /** @var \CoreLogger */
    private $logger;

    protected function setUp(): void
    {
        \Configuration::$values = [Config::BUCKAROO_LOG_LEVEL => LogLevel::DEBUG];
        $channel = 'contexttest' . bin2hex(random_bytes(4));
        $this->file = \CoreLogger::logDirectory() . 'api-' . $channel . '-log-' . date('Y-m-d') . '.txt';
        $this->logger = new \CoreLogger($channel);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        \Configuration::$values = [];
    }

    public function testIdentifiersInTheContextAreWritten(): void
    {
        $this->logger->logInfo('Redirecting to order confirmation', ['cartId' => 12, 'orderId' => 34, 'transaction' => 'ABC123']);

        $content = $this->content();
        self::assertStringContainsString('Redirecting to order confirmation', $content);
        self::assertStringContainsString('[cartId] => 12', $content);
        self::assertStringContainsString('[orderId] => 34', $content);
        self::assertStringContainsString('[transaction] => ABC123', $content);
    }

    public function testLinkParametersThatIdentifyACustomerAreMasked(): void
    {
        $url = 'https://shop.example/order-confirmation?id_cart=12&id_order=34&key=0123456789abcdef0123456789abcdef&success=true';

        $this->logger->logDebug('Redirecting to ' . $url, ['url' => $url]);

        $content = $this->content();
        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $content);
        self::assertStringContainsString('id_cart=12&id_order=34&key=***&success=true', $content);
    }

    public function testContextValuesStoredUnderSensitiveNamesAreMasked(): void
    {
        $this->logger->logError('Reply', [
            'invoice' => 'INV-1',
            'key' => 'customer-key-value',
            'secure_key' => 'secure-key-value',
            'brq_signature' => 'signature-value',
            'nested' => ['token' => 'token-value', 'Authorization' => 'hmac header-value', 'password' => 'password-value'],
        ]);

        $content = $this->content();
        foreach (['customer-key-value', 'secure-key-value', 'signature-value', 'token-value', 'header-value', 'password-value'] as $value) {
            self::assertStringNotContainsString($value, $content);
        }
        self::assertStringContainsString('[invoice] => INV-1', $content);
        self::assertStringContainsString('[key] => ***', $content);
    }

    /**
     * @dataProvider maskedTexts
     */
    public function testTextFormsOfSensitiveValuesAreMasked(string $text, string $expected): void
    {
        self::assertSame($expected, LogContext::text($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function maskedTexts(): array
    {
        return [
            'camel case name' => ['secureKey=abc123&id=4', 'secureKey=***&id=4'],
            'joined name' => ['apikey=abc123', 'apikey=***'],
            'quoted value' => ['key="abc 123" next', 'key=*** next'],
            'value with a quote' => ['key=a"b&x=1', 'key=***&x=1'],
            'spaces around the sign' => ['key = abc123', 'key = ***'],
            'encoded link' => ['back=order%3Fkey%3Dabc123%26id%3D4', 'back=order%3Fkey%3D***%26id%3D4'],
            'list parameter' => ['key[]=abc123', 'key[]=***'],
            'json' => ['{"secure_key":"abc","brq_statuscode":"190"}', '{"secure_key":***,"brq_statuscode":"190"}'],
            'printed array' => ["[brq_signature] => deadbeef\n[brq_amount] => 10.00", "[brq_signature] => ***\n[brq_amount] => 10.00"],
            'header' => ["Authorization: hmac abc:def:ghi\nAccept: text/html", "Authorization: ***\nAccept: text/html"],
            'header as parameter' => ['Authorization=Bearer abc.def', 'Authorization=***'],
            'transaction identifiers stay' => ['transaction_key=ABC123 TransactionKey=DEF456', 'transaction_key=ABC123 TransactionKey=DEF456'],
            'plain values stay' => ['Order ID: 34, status=190', 'Order ID: 34, status=190'],
        ];
    }

    public function testSensitiveContextNamesAreRecognisedInAnySpelling(): void
    {
        $this->logger->logError('Settings', [
            'secretKey' => 'value-one',
            'WebsiteKey' => 'value-two',
            'apikey' => 'value-three',
            'transaction_key' => 'TX-1',
            'TransactionKey' => 'TX-2',
        ]);

        $content = $this->content();
        foreach (['value-one', 'value-two', 'value-three'] as $value) {
            self::assertStringNotContainsString($value, $content);
        }
        self::assertStringContainsString('[transaction_key] => TX-1', $content);
        self::assertStringContainsString('[TransactionKey] => TX-2', $content);
    }

    public function testTheCustomerReturnLogsIdentifiersOnly(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../controllers/front/userreturn.php');
        preg_match_all('/->log(?:Debug|Info|Warn|Error)\((?:[^;]|;(?!\s*$))*?;\s*$/m', $source, $calls);

        self::assertNotEmpty($calls[0]);
        foreach ($calls[0] as $call) {
            self::assertDoesNotMatchRegularExpression('/secure_key|url|\$_(?:GET|POST|REQUEST|COOKIE)|Tools::getAllValues/i', $call);
        }
    }

    public function testObjectsAreNamedInsteadOfDumped(): void
    {
        $reply = new \stdClass();
        $reply->statuscode = '190';
        $reply->consumerName = 'J. Jansen';

        $this->logger->logDebug('Parse response', $reply);
        $this->logger->logDebug('Wrapped', ['reply' => $reply]);

        $content = $this->content();
        self::assertStringNotContainsString('J. Jansen', $content);
        self::assertStringContainsString('stdClass', $content);
    }

    public function testExceptionsKeepTheirMessageAndLocation(): void
    {
        $this->logger->logError('Failed', new \RuntimeException('Order 34 could not be saved'));

        $content = $this->content();
        self::assertStringContainsString('RuntimeException: Order 34 could not be saved', $content);
        self::assertStringContainsString(basename(__FILE__), $content);
    }

    private function content(): string
    {
        return (string) @file_get_contents($this->file);
    }
}
