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

namespace Buckaroo\PrestaShop\Src\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Links a started payment to the session that started it.
 *
 * The session cookie keeps a random token per cart, and Buckaroo sends the same
 * token back with the customer return. The return shows the order or restores the
 * cart only in the session that holds the token, and only once.
 */
final class ReturnSession
{
    /** Name of the additional parameter; Buckaroo returns it as ADD_<name>. */
    public const PARAMETER = 'return_token';
    public const REPLY_FIELD = 'ADD_' . self::PARAMETER;
    public const COOKIE_FIELD = 'buckaroo_return';

    /** Payments started in other tabs stay usable; the limit keeps the cookie small. */
    private const MAX_PAYMENTS = 5;

    /** @var \Cookie */
    private $cookie;

    public function __construct(\Cookie $cookie)
    {
        $this->cookie = $cookie;
    }

    /**
     * Token for the payment of this cart. An open payment of the same cart keeps its token.
     */
    public function start(int $cartId): string
    {
        $tokens = $this->read();
        $token = $tokens[$cartId] ?? bin2hex(random_bytes(16));

        unset($tokens[$cartId]);
        $tokens[$cartId] = $token;
        $this->store(array_slice($tokens, -self::MAX_PAYMENTS, null, true));

        return $token;
    }

    public function matches(int $cartId, string $token): bool
    {
        $expected = $this->read()[$cartId] ?? '';

        return $expected !== '' && hash_equals($expected, $token);
    }

    public function finish(int $cartId): void
    {
        $tokens = $this->read();
        unset($tokens[$cartId]);
        $this->store($tokens);
    }

    /**
     * @return array<int, string> token per cart id, oldest payment first
     */
    private function read(): array
    {
        if (!isset($this->cookie->{self::COOKIE_FIELD})) {
            return [];
        }

        $tokens = json_decode((string) $this->cookie->__get(self::COOKIE_FIELD), true);

        return is_array($tokens) ? array_filter($tokens, 'is_string') : [];
    }

    /**
     * @param array<int, string> $tokens
     */
    private function store(array $tokens): void
    {
        if ($tokens === []) {
            $this->cookie->__unset(self::COOKIE_FIELD);
        } else {
            $this->cookie->__set(self::COOKIE_FIELD, (string) json_encode($tokens, JSON_FORCE_OBJECT));
        }
        $this->cookie->write();
    }
}
