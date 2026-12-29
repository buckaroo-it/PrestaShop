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
 * Stubs to load the customer return controller. Loaded in the separate process of
 * UserReturnControllerTest only: these classes differ from the stubs of other tests.
 */
define('_COOKIE_KEY_', 'test-cookie-key');

class Cart
{
    /** @var array<int, int> customer id per cart */
    public static $customers = [];

    /** @var int[] */
    public static $deleted = [];

    public $id;
    public $id_customer;

    public function __construct($id = null)
    {
        $this->id = $id;
        $this->id_customer = self::$customers[(int) $id] ?? 0;
    }

    public function duplicate()
    {
        return ['success' => true, 'cart' => new self($this->id + 100)];
    }

    public function delete()
    {
        self::$deleted[] = (int) $this->id;

        return true;
    }
}

class Customer
{
    public $id;
    public $secure_key;

    public function __construct($id = null)
    {
        $this->id = $id;
        $this->secure_key = 'order-key-' . $id;
    }
}

class Link
{
    public function getModuleLink($module, $controller, array $params = [], $ssl = null)
    {
        return 'https://shop.test/' . $controller . '?' . http_build_query($params);
    }

    public function getPageLink($controller, $ssl = null, $idLang = null, $params = [])
    {
        return 'https://shop.test/' . $controller . '?' . http_build_query($params);
    }
}

class ReturnSmartyStub
{
    /** @var array<string, mixed> */
    public $assigned = [];

    public function assign(array $values)
    {
        $this->assigned = $values + $this->assigned;
    }
}

class ReturnModuleStub
{
    public $id = 7;

    public function l($text, $source = false)
    {
        return $text;
    }
}

class ModuleFrontController
{
    public $context;
    public $module;
    public $template;

    public function __construct()
    {
        $this->context = Context::getContext();
        $this->module = new ReturnModuleStub();
    }

    public function init()
    {
    }

    public function initContent()
    {
    }

    public function setTemplate($template)
    {
        $this->template = $template;
    }
}

require_once __DIR__ . '/../Refund/RefundTestSupport.php';
require_once __DIR__ . '/../../../controllers/front/userreturn.php';
