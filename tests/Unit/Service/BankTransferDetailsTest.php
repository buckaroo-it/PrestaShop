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
    private const TRANSFER_HTML = 'Please transfer the amount below to Buckaroo.<br/>'
        . '<table class="bankdetails">'
        . '<tr><td class="label">Amount:</td><td class="labelvalue">&euro; 35,09</td></tr>'
        . '<tr><td class="label">Payment reference:</td><td class="labelvalue">4123 4567 8901 2345</td></tr>'
        . '<tr><td class="label">Account holder:</td><td class="labelvalue">Buckaroo Stichting Derdengelden</td></tr>'
        . '<tr><td class="label">IBAN:</td><td class="labelvalue">NL13 TEST 0123 4567 89</td></tr>'
        . '<tr><td class="label">BIC:</td><td class="labelvalue">TESTNL2A</td></tr>'
        . '<tr><td class="label">&nbsp;</td><td class="labelvalue"></td></tr>'
        . '</table><br/>Your order is shipped once the payment is received.';

    public function testTransferTableBecomesLabelValueRows(): void
    {
        $details = BankTransferDetails::fromHtml(self::TRANSFER_HTML);

        self::assertSame([
            ['label' => 'Amount:', 'value' => '€ 35,09'],
            ['label' => 'Payment reference:', 'value' => '4123 4567 8901 2345'],
            ['label' => 'Account holder:', 'value' => 'Buckaroo Stichting Derdengelden'],
            ['label' => 'IBAN:', 'value' => 'NL13 TEST 0123 4567 89'],
            ['label' => 'BIC:', 'value' => 'TESTNL2A'],
        ], $details['rows']);
    }

    public function testTextAroundTheTableBecomesPlainLines(): void
    {
        $details = BankTransferDetails::fromHtml(self::TRANSFER_HTML);

        self::assertSame([
            'Please transfer the amount below to Buckaroo.',
            'Your order is shipped once the payment is received.',
        ], $details['lines']);
    }

    public function testNoMarkupSurvivesInTheExtractedText(): void
    {
        $details = BankTransferDetails::fromHtml(
            '<p>Pay <b>now</b><script>alert(1)</script></p>'
            . '<table class="bankdetails"><tr><td class="label">IBAN:</td>'
            . '<td class="labelvalue"><a href="javascript:alert(1)" onclick="x()">NL13 TEST</a></td></tr></table>'
        );

        self::assertSame(['Pay now'], $details['lines']);
        self::assertSame([['label' => 'IBAN:', 'value' => 'NL13 TEST']], $details['rows']);
    }

    public function testPlainTextMessageWithoutTable(): void
    {
        $details = BankTransferDetails::fromHtml("Transfer to IBAN NL13 TEST<br>Reference 123");

        self::assertSame(['Transfer to IBAN NL13 TEST', 'Reference 123'], $details['lines']);
        self::assertSame([], $details['rows']);
    }

    public function testEmptyMessageHasNoDetails(): void
    {
        self::assertSame(['lines' => [], 'rows' => []], BankTransferDetails::fromHtml(null));
        self::assertSame(['lines' => [], 'rows' => []], BankTransferDetails::fromHtml('   '));
    }
}
