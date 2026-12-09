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
 * the text and the rows are extracted here and the template builds its own table
 * with escaped values.
 */
final class BankTransferDetails
{
    /**
     * @return array{lines: string[], rows: array<int, array{label: string, value: string}>}
     */
    public static function fromHtml(?string $html): array
    {
        $details = ['lines' => [], 'rows' => []];
        $html = trim((string) $html);
        if ($html === '') {
            return $details;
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
            $details['lines'] = self::lines(strip_tags($html));

            return $details;
        }

        $xpath = new \DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('.//script|.//style', $root)) as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach ($xpath->query('.//tr', $root) as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $cells[] = self::clean($cell->textContent);
                }
            }
            if (implode('', $cells) === '') {
                continue;
            }
            $details['rows'][] = [
                'label' => (string) array_shift($cells),
                'value' => trim(implode(' ', $cells)),
            ];
        }

        foreach (iterator_to_array($xpath->query('.//table', $root)) as $table) {
            $table->parentNode->removeChild($table);
        }
        foreach (iterator_to_array($xpath->query('.//br', $root)) as $br) {
            $br->parentNode->replaceChild($dom->createTextNode("\n"), $br);
        }
        foreach (iterator_to_array($xpath->query('.//p|.//div|.//li|.//h1|.//h2|.//h3|.//h4', $root)) as $block) {
            $block->appendChild($dom->createTextNode("\n"));
        }
        $details['lines'] = self::lines($root->textContent);

        return $details;
    }

    /**
     * @return string[]
     */
    private static function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = self::clean($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private static function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
