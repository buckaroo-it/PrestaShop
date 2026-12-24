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
 * A private note for the merchant on the order page.
 *
 * Since PrestaShop 1.7.7 the order page lists the messages of the order's customer
 * service thread, not the legacy order messages (BTI-1718). The note is private, so the
 * customer never sees it, and it is written by no employee, like the core does for an
 * order message added by the shop.
 */
class OrderNote
{
    /**
     * Add the note unless the order already has it: the push, the customer return and a
     * reload of the return all report the same reply.
     *
     * @return bool true when the note was added
     */
    public function addOnce(\Order $order, string $text): bool
    {
        try {
            foreach (\CustomerMessage::getMessagesByOrderId((int) $order->id, true) as $existing) {
                if ((string) ($existing['message'] ?? '') === $text) {
                    return false;
                }
            }

            $threadId = $this->threadId($order);
            if ($threadId <= 0) {
                return false;
            }

            $message = new \CustomerMessage();
            $message->id_customer_thread = $threadId;
            $message->id_employee = 0;
            $message->message = $text;
            $message->private = true;

            return (bool) $message->add();
        } catch (\Throwable $e) {
            // A note must never stop the push or return that writes it.
            \PrestaShopLogger::addLog('Buckaroo: order note could not be added to order ' . (int) $order->id . ': ' . $e->getMessage(), 3);

            return false;
        }
    }

    private function threadId(\Order $order): int
    {
        $email = (string) (new \Customer((int) $order->id_customer))->email;
        $threadId = (int) \CustomerThread::getIdCustomerThreadByEmailAndIdOrder($email, (int) $order->id);
        if ($threadId > 0) {
            return $threadId;
        }

        $thread = new \CustomerThread();
        $thread->id_contact = 0;
        $thread->id_customer = (int) $order->id_customer;
        $thread->id_shop = (int) $order->id_shop;
        $thread->id_order = (int) $order->id;
        $thread->id_lang = (int) $order->id_lang;
        $thread->email = $email;
        // Closed: a note on every order created after payment must not fill the Customer
        // Service inbox; the order page lists the thread's messages in any status.
        $thread->status = 'closed';
        $thread->token = bin2hex(random_bytes(6));

        return $thread->add() ? (int) $thread->id : 0;
    }
}
