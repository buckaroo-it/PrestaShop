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

namespace Buckaroo\PrestaShop\Tests\Unit\Checkout;

use Buckaroo\PrestaShop\Src\Service\CheckoutErrorNotice;
use PHPUnit\Framework\TestCase;

/**
 * The checkout URL carries only a code; the message text comes from the cookie.
 */
final class CheckoutErrorNoticeTest extends TestCase
{
    private const GENERIC = 'Your payment was unsuccessful.';

    public function testStoredMessageIsShownOnceForItsCode(): void
    {
        $cookie = new \Cookie();

        $query = CheckoutErrorNotice::forQuery($cookie, 'Card declined');

        $this->assertSame([CheckoutErrorNotice::QUERY_PARAMETER => CheckoutErrorNotice::CODE_STORED], $query);
        $this->assertSame('Card declined', CheckoutErrorNotice::resolve($cookie, CheckoutErrorNotice::CODE_STORED, self::GENERIC));
        $this->assertSame(self::GENERIC, CheckoutErrorNotice::resolve($cookie, CheckoutErrorNotice::CODE_STORED, self::GENERIC));
    }

    public function testQueryNeverContainsTheMessage(): void
    {
        $query = CheckoutErrorNotice::forQuery(new \Cookie(), '<b>Card declined</b>');

        $this->assertStringNotContainsString('Card declined', http_build_query($query));
    }

    /**
     * @dataProvider unknownCodes
     */
    public function testUnknownCodeShowsTheGenericMessage(string $code): void
    {
        $cookie = new \Cookie();
        CheckoutErrorNotice::forQuery($cookie, 'Card declined');

        $this->assertSame(self::GENERIC, CheckoutErrorNotice::resolve($cookie, $code, self::GENERIC));
        $this->assertFalse(isset($cookie->{CheckoutErrorNotice::COOKIE_FIELD}), 'the stored message is consumed');
    }

    /**
     * @return array<string, array{string}>
     */
    public function unknownCodes(): array
    {
        return [
            'legacy flag' => ['1'],
            'free text' => ['<b>Declined</b>'],
            'generic code' => [CheckoutErrorNotice::CODE_GENERIC],
        ];
    }

    public function testStoredCodeWithoutStoredMessageShowsTheGenericMessage(): void
    {
        $this->assertSame(self::GENERIC, CheckoutErrorNotice::resolve(new \Cookie(), CheckoutErrorNotice::CODE_STORED, self::GENERIC));
    }

    public function testEmptyMessageUsesTheGenericCode(): void
    {
        $cookie = new \Cookie();

        $this->assertSame(
            [CheckoutErrorNotice::QUERY_PARAMETER => CheckoutErrorNotice::CODE_GENERIC],
            CheckoutErrorNotice::forQuery($cookie, "  \n ")
        );
        $this->assertSame(0, $cookie->writes);
    }

    public function testEncodedTranslationsAreShownAsPlainText(): void
    {
        $cookie = new \Cookie();

        CheckoutErrorNotice::forQuery($cookie, 'Pay &amp; try &quot;again&quot; &lt;now&gt;');

        $this->assertSame('Pay & try "again" <now>', CheckoutErrorNotice::resolve($cookie, CheckoutErrorNotice::CODE_STORED, self::GENERIC));
        $this->assertSame('Pay & retry', CheckoutErrorNotice::resolve($cookie, CheckoutErrorNotice::CODE_GENERIC, 'Pay &amp; retry'));
    }

    public function testMessageIsStoredAsBoundedSingleLineText(): void
    {
        $cookie = new \Cookie();

        CheckoutErrorNotice::forQuery($cookie, "Declined | try\nagain ¤ " . str_repeat('x', 600));
        $shown = CheckoutErrorNotice::resolve($cookie, CheckoutErrorNotice::CODE_STORED, self::GENERIC);

        $this->assertStringStartsWith('Declined try again x', $shown);
        $this->assertSame(500, mb_strlen($shown));
    }
}
