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

namespace Buckaroo\PrestaShop\Tests\Unit\Reply;

use Buckaroo\PrestaShop\Src\Service\ReturnSession;
use Buckaroo\PrestaShop\Src\Service\ReturnStateSigner;
use Buckaroo\PrestaShop\Tests\Unit\Push\JsonPushFixtures;
use Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

/**
 * The customer return continues in the session that started the payment (BTI-1721).
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
final class UserReturnControllerTest extends TestCase
{
    private const CART = 34;
    private const CUSTOMER = 5;

    /** @var \Context */
    private $context;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Push/JsonPushFixtures.php';
        require_once __DIR__ . '/UserReturnTestSupport.php';

        \Configuration::$values['BUCKAROO_MERCHANT_KEY'] = JsonPushFixtures::WEBSITE_KEY;
        \Configuration::$values['BUCKAROO_SECRET_KEY'] = JsonPushFixtures::SECRET_KEY;
        \Db::reset();
        \Cart::$customers = [self::CART => self::CUSTOMER];
        \Order::$idByCart = 326;

        $this->context = \Context::getContext();
        $this->context->cookie = new \Cookie();
        $this->context->cookie->__set('id_cart', 50);
        $this->context->cookie->__set('buckaroo_giftcard_cart_id', 50);
        $this->context->cart = new \Cart(50);
        $this->context->customer = new \Customer(self::CUSTOMER);
        $this->context->link = new \Link();
        $this->context->smarty = new \ReturnSmartyStub();
    }

    public function testTheSessionOfThePaymentSeesItsOrderOnce(): void
    {
        $token = $this->startPayment();

        $this->returnWith(ReturnStateSigner::OUTCOME_SUCCESS, $token);

        self::assertStringContainsString('/order-confirmation?', \Tools::$redirects[0]);
        self::assertStringContainsString('key=order-key-5', \Tools::$redirects[0]);

        \Tools::$redirects = [];
        $this->assertGeneralMessage($this->returnWith(ReturnStateSigner::OUTCOME_SUCCESS, $token));
    }

    public function testAnotherSessionSeesTheGeneralMessage(): void
    {
        $controller = $this->returnWith(ReturnStateSigner::OUTCOME_SUCCESS, 'token-of-another-session');

        $this->assertGeneralMessage($controller);
        $this->assertSessionUnchanged();
    }

    public function testAReturnWithoutATokenSeesTheGeneralMessage(): void
    {
        $this->startPayment();

        $this->assertGeneralMessage($this->returnWith(ReturnStateSigner::OUTCOME_SUCCESS, ''));
        $this->assertSessionUnchanged();
    }

    public function testAnotherCustomerInTheSessionSeesTheGeneralMessage(): void
    {
        $token = $this->startPayment();
        $this->context->customer = new \Customer(6);

        $this->assertGeneralMessage($this->returnWith(ReturnStateSigner::OUTCOME_SUCCESS, $token));
        $this->assertSessionUnchanged();
    }

    public function testAPendingReturnShowsTheOrderInItsOwnSessionOnly(): void
    {
        $this->assertGeneralMessage($this->returnWith(ReturnStateSigner::OUTCOME_PENDING, 'other'));

        \Order::$idByCart = 0;
        $this->assertGeneralMessage($this->returnWith(ReturnStateSigner::OUTCOME_PENDING, 'other'));

        $token = $this->startPayment();
        $this->returnWith(ReturnStateSigner::OUTCOME_PENDING, $token);
        $refreshUrl = $this->context->smarty->assigned['buckaroo_pending_refresh_url'];
        self::assertSame([], \Tools::$redirects);

        // The refresh of the pending page still belongs to the session.
        parse_str((string) parse_url($refreshUrl, PHP_URL_QUERY), $_GET);
        \Order::$idByCart = 326;
        $this->runController();
        self::assertStringContainsString('/order-confirmation?', \Tools::$redirects[0]);
    }

    public function testAFailedReturnRestoresTheCartInItsOwnSessionOnly(): void
    {
        $this->returnWith(ReturnStateSigner::OUTCOME_FAILURE, 'other');

        self::assertStringContainsString('/order?step=3', \Tools::$redirects[0]);
        $this->assertSessionUnchanged();

        $this->returnWith(ReturnStateSigner::OUTCOME_FAILURE, $this->startPayment());

        self::assertSame('134', $this->context->cookie->id_cart);
    }

    public function testTheReplyFieldCarriesTheToken(): void
    {
        $token = $this->startPayment();
        $_POST = $this->reply('890', 'ABCDEF_' . self::CART, $token);

        $this->runController();

        self::assertSame('134', $this->context->cookie->id_cart);
    }

    public function testAReturnWithoutTheCookiePassesTheTokenOn(): void
    {
        $token = $this->startPayment();
        $session = $this->context->cookie;
        $this->context->cookie = new \Cookie();
        $this->context->cookie->sent = false;
        $_POST = $this->reply('890', 'ABCDEF_' . self::CART, $token);

        $this->runController();

        self::assertStringContainsString('/userreturn?bk_state=', \Tools::$redirects[0]);

        // The browser follows the redirect with the session cookie.
        $_POST = [];
        parse_str((string) parse_url(\Tools::$redirects[0], PHP_URL_QUERY), $_GET);
        $this->context->cookie = $session;
        $this->runController();

        self::assertSame('134', $this->context->cookie->id_cart);
    }

    public function testAReplyThatIsNotAcceptedLeavesTheSessionAsItIs(): void
    {
        $_POST = ['brq_statusmessage' => 'Changed'] + $this->reply('890', 'ABCDEF_' . self::CART, $this->startPayment());

        $this->runController();

        self::assertSame('50', $this->context->cookie->id_cart);
    }

    public function testAReturnThatCreatesTheOrderFinishesWithTheSessionCustomer(): void
    {
        \Db::getInstance()->insert('bk_payment_attempt', ['reference' => 'BK1', 'id_cart' => self::CART, 'status' => 'pending']);
        \Response::useStatusLookup(static function (): TransactionResponse {
            return new TransactionResponse(null, [
                'Status' => ['Code' => ['Code' => 190]],
                'Invoice' => 'BK1_34',
                'Currency' => 'EUR',
                'AmountDebit' => 10.00,
            ]);
        });
        $sessionCustomer = new \Customer(6);
        $this->context->customer = $sessionCustomer;
        $_POST = $this->reply('190', 'BK1_' . self::CART, $this->startPayment());

        // Creating the order replaces the customer in the context, as OrderAfterPaymentService does.
        $this->runController(new class extends \Buckaroo3UserreturnModuleFrontController {
            protected function createOrderForAttempt(array $attempt, float $paidAmount, string $transactionKey): ?array
            {
                $this->context->customer = new \Customer(5);

                return ['id_order' => 326, 'created' => true, 'amount_matches' => true, 'duplicate' => true];
            }
        });
        self::assertStringContainsString('/userreturn?bk_state=', \Tools::$redirects[0]);

        parse_str((string) parse_url(\Tools::$redirects[0], PHP_URL_QUERY), $_GET);
        \Tools::$redirects = [];
        $_POST = [];
        $this->context->customer = $sessionCustomer;

        $this->assertGeneralMessage($this->runController());
        $this->assertSessionUnchanged();
    }

    /**
     * @return array<string,string> a signed reply
     */
    private function reply(string $statusCode, string $invoice, string $token): array
    {
        $fields = [
            ReturnSession::REPLY_FIELD => $token,
            'brq_amount' => '10.00',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => $invoice,
            'brq_payment_method' => 'ideal',
            'brq_statuscode' => $statusCode,
            'brq_statusmessage' => 'Message',
            'brq_test' => 'true',
            'brq_transactions' => 'ABCDEF0123456789ABCDEF0123456789',
            'brq_websitekey' => JsonPushFixtures::WEBSITE_KEY,
        ];
        $signed = '';
        foreach ($fields as $key => $value) {
            $signed .= $key . '=' . $value;
        }

        return $fields + ['brq_signature' => sha1($signed . JsonPushFixtures::SECRET_KEY)];
    }

    private function startPayment(): string
    {
        return (new ReturnSession($this->context->cookie))->start(self::CART);
    }

    private function returnWith(string $outcome, string $token): \Buckaroo3UserreturnModuleFrontController
    {
        $_GET = ['bk_state' => (new ReturnStateSigner(_COOKIE_KEY_))->sign(self::CART, $outcome, '', $token)];

        return $this->runController();
    }

    private function runController(?\Buckaroo3UserreturnModuleFrontController $controller = null): \Buckaroo3UserreturnModuleFrontController
    {
        $controller = $controller ?? new \Buckaroo3UserreturnModuleFrontController();
        $controller->init();
        try {
            $controller->initContent();
        } catch (\RuntimeException $e) {
            self::assertSame('Redirect', $e->getMessage());
        }

        return $controller;
    }

    private function assertGeneralMessage(\Buckaroo3UserreturnModuleFrontController $controller): void
    {
        self::assertSame([], \Tools::$redirects);
        self::assertSame('module:buckaroo3/views/templates/front/payment-pending.tpl', $controller->template);
        self::assertSame('', $this->context->smarty->assigned['buckaroo_pending_refresh_url']);
        self::assertStringContainsString('We have received your payment details', $this->context->smarty->assigned['buckaroo_pending_message']);
    }

    private function assertSessionUnchanged(): void
    {
        self::assertSame('50', $this->context->cookie->id_cart);
        self::assertSame('50', $this->context->cookie->buckaroo_giftcard_cart_id);
        self::assertSame([], \Cart::$deleted);
    }
}
