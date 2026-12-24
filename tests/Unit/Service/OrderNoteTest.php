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

namespace Buckaroo\PrestaShop\Tests\Unit\Service;

use Buckaroo\PrestaShop\Src\Service\OrderNote;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Refund/RefundTestSupport.php';
require_once __DIR__ . '/../../Fixtures/CustomerThread.php';

/**
 * Buckaroo notes for the merchant are shown in the messages of the order page (BTI-1718).
 */
final class OrderNoteTest extends TestCase
{
    protected function setUp(): void
    {
        \CustomerThread::reset();
    }

    public function testANoteIsAPrivateMessageOfTheOrderThread(): void
    {
        $this->assertTrue((new OrderNote())->addOnce($this->order(326), 'Buckaroo: check the payment.'));

        $this->assertCount(1, \CustomerThread::$added);
        $thread = \CustomerThread::$added[0];
        $this->assertSame(326, $thread->id_order);
        $this->assertSame(28, $thread->id_customer);
        $this->assertSame('buyer@example.com', $thread->email);
        $this->assertNotSame('', (string) $thread->token);

        $this->assertCount(1, \CustomerMessage::$added);
        $message = \CustomerMessage::$added[0];
        $this->assertSame($thread->id, $message->id_customer_thread);
        $this->assertSame('Buckaroo: check the payment.', $message->message);
        $this->assertTrue((bool) $message->private);
        $this->assertSame(0, $message->id_employee);
    }

    public function testLaterNotesUseTheSameThread(): void
    {
        $note = new OrderNote();
        $note->addOnce($this->order(326), 'First note.');
        $note->addOnce($this->order(326), 'Second note.');

        $this->assertCount(1, \CustomerThread::$added);
        $this->assertCount(2, \CustomerMessage::$added);
    }

    public function testTheSameNoteIsAddedOnce(): void
    {
        $note = new OrderNote();

        $this->assertTrue($note->addOnce($this->order(326), 'Same note.'));
        $this->assertFalse($note->addOnce($this->order(326), 'Same note.'));

        $this->assertCount(1, \CustomerMessage::$added);
    }

    public function testEachOrderHasItsOwnThread(): void
    {
        $note = new OrderNote();
        $note->addOnce($this->order(326), 'Same note.');
        $note->addOnce($this->order(327), 'Same note.');

        $this->assertCount(2, \CustomerThread::$added);
        $this->assertCount(2, \CustomerMessage::$added);
    }

    private function order(int $id): \Order
    {
        return new \Order($id);
    }
}
