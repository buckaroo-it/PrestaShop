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
 * The error notice shown on the checkout page after a failed payment step.
 *
 * The checkout URL only carries a code from a fixed list. The message text
 * itself stays in the customer's PrestaShop cookie and is read back (once)
 * when the checkout page renders. Unknown codes show the generic message.
 */
final class CheckoutErrorNotice
{
    /** Query parameter on the checkout URL; its value is one of the CODE_* constants. */
    public const QUERY_PARAMETER = 'buckaroo_error';

    /** Cookie field that holds the message text for CODE_STORED. */
    public const COOKIE_FIELD = 'buckaroo_error_msg';

    /** Show the generic "payment unsuccessful" message. */
    public const CODE_GENERIC = 'generic';

    /** Show the message stored in the customer's cookie by forQuery(). */
    public const CODE_STORED = 'message';

    private const MAX_LENGTH = 500;

    /**
     * Stores the message for the next checkout page and returns the query
     * parameters to add to the checkout redirect.
     *
     * The cookie must allow writing: PrestaShop's Cookie::write() returns
     * silently when it does not (see the userreturn controller).
     *
     * @return array<string, string>
     */
    public static function forQuery(\Cookie $cookie, string $message): array
    {
        $message = self::normalize($message);
        if ($message === '') {
            return [self::QUERY_PARAMETER => self::CODE_GENERIC];
        }

        try {
            $cookie->__set(self::COOKIE_FIELD, $message);
            $cookie->write();
        } catch (\Throwable $e) {
            return [self::QUERY_PARAMETER => self::CODE_GENERIC];
        }

        return [self::QUERY_PARAMETER => self::CODE_STORED];
    }

    /**
     * Message for the code on the checkout URL. A stored message is consumed,
     * whatever the code, so it is shown at most once.
     */
    public static function resolve(\Cookie $cookie, string $code, string $genericMessage): string
    {
        $stored = '';
        if (isset($cookie->{self::COOKIE_FIELD})) {
            $stored = self::normalize((string) $cookie->__get(self::COOKIE_FIELD));
            $cookie->__unset(self::COOKIE_FIELD);
            try {
                $cookie->write();
            } catch (\Throwable $e) {
                // The message is still shown; it is cleared with the next cookie write.
            }
        }

        if ($code === self::CODE_STORED && $stored !== '') {
            return $stored;
        }

        return self::normalize($genericMessage);
    }

    /**
     * Plain one-line text of bounded length. Module translations arrive
     * HTML-encoded and the message is rendered as text, so entities are
     * decoded. The PrestaShop cookie rejects values containing its own
     * separators, so those are replaced.
     */
    private static function normalize(string $message): string
    {
        $message = html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $message = str_replace(['¤', '|'], ' ', $message);
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));

        return mb_substr($message, 0, self::MAX_LENGTH);
    }
}
