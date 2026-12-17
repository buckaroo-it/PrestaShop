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
 * Stubs to load the front controller base class (controllers/front/common.php) in unit tests.
 */
require_once __DIR__ . '/../Refund/RefundTestSupport.php';
require_once __DIR__ . '/../../Fixtures/CustomerThread.php';

if (!class_exists('ModuleFrontController')) {
    class ModuleFrontController
    {
        public $context;
        public $module;

        public function __construct()
        {
        }

        public function initContent()
        {
        }
    }
}

if (!class_exists('Message')) {
    class Message
    {
        /** @var Message[] Messages added in the test. */
        public static $added = [];

        public $id_order;
        public $message;
        public $private = false;

        public static function getMessagesByOrderId($idOrder, $private = false)
        {
            $rows = [];
            foreach (self::$added as $message) {
                if ((int) $message->id_order === (int) $idOrder && ($private || !$message->private)) {
                    $rows[] = ['message' => $message->message];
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

if (!class_exists('OrderHistory')) {
    class OrderHistory
    {
        /** @var int[] States the code under test set, in order. */
        public static $changes = [];

        public $id_order;
        public $date_add;
        public $date_upd;

        public function changeIdOrderState($newOrderState, $idOrder, $useExistingPayment = false)
        {
            self::$changes[] = (int) $newOrderState;
        }

        public function addWithemail($autodate = true)
        {
            return true;
        }

        public function add($autodate = true)
        {
            return true;
        }
    }
}

if (!class_exists('Cache')) {
    class Cache
    {
        public static function clean($key)
        {
        }
    }
}

require_once __DIR__ . '/../../../controllers/front/common.php';
