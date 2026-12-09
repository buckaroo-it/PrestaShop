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
 * Turns the Bank Transfer ConsumerMessage HtmlText from Buckaroo into plain data.
 *
 * Buckaroo sends the transfer instructions as markup (text plus a
 * <table class="bankdetails"> of label/value rows). The PrestaShop front office
 * escapes every Smarty variable, so that markup cannot be printed as is. Instead
 * the message is read the way a browser lays it out and returned as an ordered
 * list of blocks, and the template rebuilds it with escaped values:
 *
 *  - ['type' => 'text', 'text' => '...']  one line of text
 *  - ['type' => 'table', 'rows' => [['label' => '...', 'value' => '...'], ...]]
 */
final class BankTransferDetails
{
    private const BREAK = "\n";

    private const BLOCK_ELEMENTS = [
        'address', 'blockquote', 'dd', 'div', 'dl', 'dt', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'hr', 'li', 'ol', 'p', 'pre', 'section', 'ul',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function fromHtml(?string $html): array
    {
        $html = trim((string) $html);
        if ($html === '') {
            return [];
        }

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML(
            '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
            . '<body><div id="buckaroo-transfer">' . $html . '</div></body></html>',
            LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? $dom->getElementById('buckaroo-transfer') : null;
        if (!$root instanceof \DOMElement) {
            return self::textBlocks(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $blocks = [];
        $buffer = '';
        self::walk($root, $blocks, $buffer);
        self::flush($blocks, $buffer);

        return $blocks;
    }

    /**
     * Collects text in document order. Source whitespace (including newlines) is
     * collapsed as in a browser; only <br>, block elements and tables break lines.
     *
     * @param array<int, array<string, mixed>> $blocks
     */
    private static function walk(\DOMNode $node, array &$blocks, string &$buffer): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                // Source whitespace, newlines included, is layout only (as in a browser).
                $buffer .= (string) preg_replace('/\s+/u', ' ', (string) $child->nodeValue);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $name = strtolower($child->nodeName);
            if ($name === 'script' || $name === 'style') {
                continue;
            }
            if ($name === 'br') {
                $buffer .= self::BREAK;
                continue;
            }
            if ($name === 'table') {
                self::flush($blocks, $buffer);
                $rows = self::rows($child);
                if ($rows !== []) {
                    $blocks[] = ['type' => 'table', 'rows' => $rows];
                }
                continue;
            }

            $isBlock = in_array($name, self::BLOCK_ELEMENTS, true);
            if ($isBlock) {
                $buffer .= self::BREAK;
            }
            self::walk($child, $blocks, $buffer);
            if ($isBlock) {
                $buffer .= self::BREAK;
            }
        }
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private static function rows(\DOMElement $table): array
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $cells[] = self::clean(self::cellText($cell));
                }
            }
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = [
                'label' => (string) array_shift($cells),
                'value' => trim(implode(' ', $cells)),
            ];
        }

        return $rows;
    }

    /**
     * Text of a table cell; a <br> inside a value becomes a space so its parts stay apart.
     */
    private static function cellText(\DOMNode $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $text .= $child->nodeValue;
            } elseif ($child instanceof \DOMElement) {
                $name = strtolower($child->nodeName);
                if ($name === 'br') {
                    $text .= ' ';
                } elseif ($name !== 'script' && $name !== 'style') {
                    $text .= ' ' . self::cellText($child) . ' ';
                }
            }
        }

        return $text;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private static function flush(array &$blocks, string &$buffer): void
    {
        foreach (self::textBlocks($buffer) as $block) {
            $blocks[] = $block;
        }
        $buffer = '';
    }

    /**
     * @return array<int, array{type: string, text: string}>
     */
    private static function textBlocks(string $text): array
    {
        $blocks = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $part) {
            $part = self::clean($part);
            if ($part !== '') {
                $blocks[] = ['type' => 'text', 'text' => $part];
            }
        }

        return $blocks;
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
