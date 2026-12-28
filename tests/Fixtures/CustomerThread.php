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

/*
 * Stubs of the customer service thread classes: the order page lists the private notes
 * of the order's thread (PrestaShop 1.7.8+).
 */
if (!class_exists('CustomerThread')) {
    class CustomerThread
    {
        /** @var CustomerThread[] Threads added in the test. */
        public static $added = [];

        public $id;
        public $id_contact;
        public $id_customer;
        public $id_shop;
        public $id_order;
        public $id_lang;
        public $email;
        public $status;
        public $token;

        public static function reset(): void
        {
            self::$added = [];
            CustomerMessage::$added = [];
        }

        public static function getIdCustomerThreadByEmailAndIdOrder($email, $idOrder)
        {
            foreach (self::$added as $thread) {
                if ($thread->email === $email && (int) $thread->id_order === (int) $idOrder) {
                    return $thread->id;
                }
            }

            return false;
        }

        public function add()
        {
            $this->id = count(self::$added) + 1;
            self::$added[] = $this;

            return true;
        }
    }
}

if (!class_exists('CustomerMessage')) {
    class CustomerMessage
    {
        /** @var CustomerMessage[] Messages added in the test. */
        public static $added = [];

        public $id_customer_thread;
        public $id_employee;
        public $message;
        public $private;

        public static function getMessagesByOrderId($idOrder, $private = true)
        {
            $rows = [];
            foreach (self::$added as $message) {
                foreach (CustomerThread::$added as $thread) {
                    if ((int) $thread->id === (int) $message->id_customer_thread
                        && (int) $thread->id_order === (int) $idOrder
                        && ($private || !$message->private)
                    ) {
                        $rows[] = ['message' => $message->message, 'private' => (int) $message->private];
                    }
                }
            }

            return $rows;
        }

        public function add()
        {
            self::$added[] = $this;

            return true;
        }
    }
}
