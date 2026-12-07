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

namespace Buckaroo\PrestaShop\Src\Logs;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Turns the message and the context of a log entry into the text CoreLogger
 * writes. A log entry holds identifiers (cart, order, invoice, transaction) and
 * status values; keys, tokens and signatures are replaced by a mask, and objects
 * are named instead of dumped.
 */
final class LogContext
{
    public const MASK = '***';

    /** A name (array key, link parameter, header) containing one of these words has its value masked. */
    private const SENSITIVE_WORD = '(?:key|token|signature|password|passwd|secret|authorization|cookie)';

    /** Written when a text cannot be checked. */
    private const UNREADABLE = '[text not written]';

    /** Nested context beyond this depth is not written. */
    private const MAX_DEPTH = 6;

    /**
     * A message or a text value. A value that follows a sensitive name keeps the
     * name only, in the forms a link, a header, JSON or a printed array use:
     * name=value, name%3Dvalue, "name":"value", [name] => value, Name: value.
     */
    public static function text(string $text): string
    {
        $text = preg_replace(
            '/\b((?:proxy-)?authorization|(?:set-)?cookie)(\s*:\s*)[^\r\n]+/i',
            '$1$2' . self::MASK,
            $text
        );
        if ($text === null) {
            return self::UNREADABLE;
        }

        $name = '[a-z0-9_.-]*' . self::SENSITIVE_WORD . '[a-z0-9_.-]*';
        $separator = '(?:(?:\[\]|%5B%5D)?["\'\]]?\s*(?:=>|=|%3D)\s*|["\']\s*:\s*)';
        $value = '(?:(?:bearer|basic|hmac)\s+)?(?:"[^"]*"|\'[^\']*\'|(?:(?!%26)[^&\s,;<>#])+)';

        $text = preg_replace_callback(
            '/(' . $name . ')(' . $separator . ')' . $value . '/i',
            static function (array $match): string {
                return self::isSensitiveName($match[1]) ? $match[1] . $match[2] . self::MASK : $match[0];
            },
            $text
        );

        return $text ?? self::UNREADABLE;
    }

    /**
     * The "Description" block of an entry.
     *
     * @param mixed $context
     */
    public static function describe($context): string
    {
        $clean = self::clean($context, 0);

        return is_array($clean) ? print_r($clean, true) : (string) $clean;
    }

    /**
     * @param mixed $value
     *
     * @return mixed arrays of scalars and strings only
     */
    private static function clean($value, int $depth)
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[array]';
            }
            $clean = [];
            foreach ($value as $name => $item) {
                $clean[$name] = is_string($name) && self::isSensitiveName($name)
                    ? self::MASK
                    : self::clean($item, $depth + 1);
            }

            return $clean;
        }

        if ($value instanceof \Throwable) {
            return get_class($value) . ': ' . self::text($value->getMessage())
                . ' (' . basename($value->getFile()) . ':' . $value->getLine() . ')';
        }

        if (is_object($value)) {
            return '[' . get_class($value) . ']';
        }

        if (is_string($value)) {
            return self::text($value);
        }

        if (is_resource($value)) {
            return '[resource]';
        }

        return $value;
    }

    /**
     * Transaction keys are identifiers Buckaroo support asks for; they stay readable.
     */
    private static function isSensitiveName(string $name): bool
    {
        return preg_match('/' . self::SENSITIVE_WORD . '/i', $name) === 1
            && stripos($name, 'transaction') === false;
    }
}
