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

namespace Buckaroo\PrestaShop\Tests\Unit\Service;

use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use PHPUnit\Framework\TestCase;

/**
 * The session keeps a token per started payment, so the return continues in that session (BTI-1721).
 */
final class ReturnSessionTest extends TestCase
{
    /** @var \Cookie */
    private $cookie;

    protected function setUp(): void
    {
        $this->cookie = new \Cookie();
    }

    public function testTheStartedPaymentIsRecognisedOnReturn(): void
    {
        $token = (new ReturnSession($this->cookie))->start(34);

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        self::assertSame(1, $this->cookie->writes);
        self::assertTrue((new ReturnSession($this->cookie))->matches(34, $token));
    }

    public function testOnlyTheTokenOfTheCartMatches(): void
    {
        $session = new ReturnSession($this->cookie);
        $first = $session->start(34);
        $second = $session->start(35);

        self::assertNotSame($first, $second);
        self::assertFalse($session->matches(34, $second));
        self::assertFalse($session->matches(36, $first));
        self::assertFalse($session->matches(34, ''));
        self::assertFalse($session->matches(0, $first));
        self::assertFalse((new ReturnSession(new \Cookie()))->matches(34, $first));
        self::assertFalse((new ReturnSession(new \Cookie()))->matches(34, ''));
    }

    public function testASecondAttemptForTheCartKeepsTheFirstUsable(): void
    {
        $session = new ReturnSession($this->cookie);

        self::assertSame($session->start(34), $session->start(34));
    }

    public function testAFinishedReturnIsUsedOnce(): void
    {
        $session = new ReturnSession($this->cookie);
        $token = $session->start(34);
        $other = $session->start(35);

        $session->finish(34);

        self::assertFalse($session->matches(34, $token));
        self::assertTrue($session->matches(35, $other));

        $session->finish(35);
        self::assertFalse(isset($this->cookie->{ReturnSession::COOKIE_FIELD}));
    }

    public function testTheCookieKeepsTheLatestPaymentsOnly(): void
    {
        $session = new ReturnSession($this->cookie);
        $tokens = [];
        foreach (range(1, 6) as $cartId) {
            $tokens[$cartId] = $session->start($cartId);
        }

        self::assertFalse($session->matches(1, $tokens[1]));
        self::assertTrue($session->matches(2, $tokens[2]));
        self::assertTrue($session->matches(6, $tokens[6]));
    }

    public function testAnUnreadableCookieFieldIsIgnored(): void
    {
        foreach (['not json', '"text"', '{"34":["x"]}'] as $value) {
            $this->cookie->__set(ReturnSession::COOKIE_FIELD, $value);
            $session = new ReturnSession($this->cookie);

            self::assertFalse($session->matches(34, 'x'));
            self::assertTrue($session->matches(34, $session->start(34)));
        }
    }
}
