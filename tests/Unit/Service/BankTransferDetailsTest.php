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

use Buckaroo\PrestaShop\Src\Service\BankTransferDetails;
use PHPUnit\Framework\TestCase;

final class BankTransferDetailsTest extends TestCase
{
    /** Shape of the HtmlText Buckaroo returned for test order #118. */
    private const TRANSFER_HTML = 'Please transfer the specified amount (EUR 23.14) stating the payment reference 50106911, using the bank details below:<br/>'
        . '<table class="bankdetails">'
        . '<tr><td class="label">Amount:</td><td class="labelvalue">EUR 23.14</td></tr>'
        . '<tr><td class="label">Payment reference:</td><td class="labelvalue">50106911</td></tr>'
        . '<tr><td class="label">Accountholder:</td><td class="labelvalue">Buckaroo Stichting Derdengelden</td></tr>'
        . '<tr><td class="label">IBAN-code:</td><td class="labelvalue">NL05 RABO 0121 5030 38</td></tr>'
        . '<tr><td class="label">BIC-code:</td><td class="labelvalue">RABONL2U</td></tr>'
        . '<tr><td class="label">&nbsp;</td><td class="labelvalue"></td></tr>'
        . '</table>';

    public function testTransferMessageBecomesTextThenTable(): void
    {
        self::assertSame([
            ['type' => 'text', 'text' => 'Please transfer the specified amount (EUR 23.14) stating the payment reference 50106911, using the bank details below:'],
            ['type' => 'table', 'rows' => [
                ['label' => 'Amount:', 'value' => 'EUR 23.14'],
                ['label' => 'Payment reference:', 'value' => '50106911'],
                ['label' => 'Accountholder:', 'value' => 'Buckaroo Stichting Derdengelden'],
                ['label' => 'IBAN-code:', 'value' => 'NL05 RABO 0121 5030 38'],
                ['label' => 'BIC-code:', 'value' => 'RABONL2U'],
            ]],
        ], BankTransferDetails::fromHtml(self::TRANSFER_HTML));
    }

    public function testTextAfterTheTableStaysAfterIt(): void
    {
        $blocks = BankTransferDetails::fromHtml(
            'Before the details'
            . '<table class="bankdetails"><tr><td class="label">IBAN:</td><td class="labelvalue">NL05</td></tr></table>'
            . 'After the details'
        );

        self::assertSame(['text', 'table', 'text'], array_column($blocks, 'type'));
        self::assertSame('Before the details', $blocks[0]['text']);
        self::assertSame('After the details', $blocks[2]['text']);
    }

    public function testLineBreakInsideACellKeepsTheValuePartsApart(): void
    {
        $blocks = BankTransferDetails::fromHtml(
            '<table><tr><td>Account holder:</td><td>Buckaroo<br>Stichting Derdengelden</td></tr>'
            . '<tr><td>Amount:</td><td><b>EUR</b><span>23.14</span></td></tr></table>'
        );

        self::assertSame([
            ['label' => 'Account holder:', 'value' => 'Buckaroo Stichting Derdengelden'],
            ['label' => 'Amount:', 'value' => 'EUR 23.14'],
        ], $blocks[0]['rows']);
    }

    public function testSourceNewlinesDoNotSplitASentence(): void
    {
        $blocks = BankTransferDetails::fromHtml("<p>Please transfer the amount\n   to Buckaroo\r\nwithin 14 days.</p><p>Thank you.</p>");

        self::assertSame([
            ['type' => 'text', 'text' => 'Please transfer the amount to Buckaroo within 14 days.'],
            ['type' => 'text', 'text' => 'Thank you.'],
        ], $blocks);
    }

    public function testNoMarkupSurvives(): void
    {
        $blocks = BankTransferDetails::fromHtml(
            '<p>Pay <b>now</b><script>alert(1)</script><style>p{}</style></p>'
            . '<table class="bankdetails"><tr><td class="label">IBAN:</td>'
            . '<td class="labelvalue"><a href="javascript:alert(1)" onclick="x()">NL13 TEST</a></td></tr></table>'
        );

        self::assertSame([
            ['type' => 'text', 'text' => 'Pay now'],
            ['type' => 'table', 'rows' => [['label' => 'IBAN:', 'value' => 'NL13 TEST']]],
        ], $blocks);
    }

    public function testPlainTextMessageWithoutTable(): void
    {
        self::assertSame([
            ['type' => 'text', 'text' => 'Transfer to IBAN NL13 TEST'],
            ['type' => 'text', 'text' => 'Reference 123'],
        ], BankTransferDetails::fromHtml('Transfer to IBAN NL13 TEST<br>Reference 123'));
    }

    public function testEmptyMessageHasNoBlocks(): void
    {
        self::assertSame([], BankTransferDetails::fromHtml(null));
        self::assertSame([], BankTransferDetails::fromHtml('   '));
    }
}
