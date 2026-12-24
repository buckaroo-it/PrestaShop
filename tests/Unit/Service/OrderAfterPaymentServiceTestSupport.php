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
 * Stubs to construct OrderAfterPaymentService in unit tests.
 */
require_once __DIR__ . '/../Refund/RefundTestSupport.php';

// CartOrderLock names its lock after the shop database.
if (!defined('_DB_NAME_')) {
    define('_DB_NAME_', 'prestashop_test');
}

if (!class_exists('PaymentModule')) {
    class PaymentModule extends Module
    {
        public $currentOrder;
    }
}
