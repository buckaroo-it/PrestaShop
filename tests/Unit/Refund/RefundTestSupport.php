<?php

declare(strict_types=1);

/**
 * Shared lightweight stubs for the Buckaroo refund unit tests.
 *
 * The module test-suite runs in isolation (composer install of the module +
 * phpunit, without a full PrestaShop / Symfony / Doctrine runtime — see
 * .github/workflows/tests.yml). These stubs provide just enough of the
 * PrestaShop and framework symbols that the refund request/response code
 * touches, so the production classes can be exercised without a live shop.
 *
 * Every definition is guarded with class_exists() so that, if the tests are
 * ever run inside a fuller environment, the real implementations win.
 */

// ---- Symfony HttpFoundation Request (AbstractBuilder::getIp, refund push handler) ----
// get() reads the query string before the body, like Symfony.
if (!class_exists('Symfony\\Component\\HttpFoundation\\Request')) {
    eval('
    namespace Symfony\\Component\\HttpFoundation;
    class ParameterBag
    {
        private $values;

        public function __construct(array $values)
        {
            $this->values = $values;
        }

        public function all()
        {
            return $this->values;
        }

        public function get($key, $default = null)
        {
            return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
        }
    }

    class Request
    {
        public $query;
        public $request;

        public static function createFromGlobals()
        {
            $request = new self();
            $request->query = new ParameterBag($_GET);
            $request->request = new ParameterBag($_POST);

            return $request;
        }

        public function get($key, $default = null)
        {
            return $this->query->get($key, $this->request->get($key, $default));
        }

        public function getClientIp()
        {
            return $_SERVER["REMOTE_ADDR"] ?? "127.0.0.1";
        }
    }
    ');
}

// ---- PrestaShop OrderException (thrown by the refund response handler) ----
if (!class_exists('PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception\\OrderException')) {
    eval('
    namespace PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception;
    class OrderException extends \\Exception
    {
    }
    ');
}

// ---- Global PrestaShop class stubs ----
if (!class_exists('Order')) {
    class Order
    {
        public $id = 326;
        public $id_cart = 55;
        public $id_currency = 1;
        public $id_customer = 28;
        public $id_shop = 1;
        public $id_lang = 1;
        public $reference = 'GGADEYTRM';
        public $total_paid = 28.80;
        public $module = 'buckaroo3';
        public $current_state = 2;

        /** @var Order|null Order returned by getByCartId(). */
        public static $byCart;

        /** @var int|null State of orders the code under test loads itself. */
        public static $loadedState;

        /** @var string|null Module of orders the code under test loads itself. */
        public static $loadedModule;

        /** @var OrderPayment[] Payments returned by getOrderPayments(). */
        public static $loadedPayments = [];

        public function __construct($id = null)
        {
            if ($id !== null) {
                $this->id = (int) $id;
            }
            if (self::$loadedState !== null) {
                $this->current_state = self::$loadedState;
            }
            if (self::$loadedModule !== null) {
                $this->module = self::$loadedModule;
            }
        }

        public function getOrderPayments()
        {
            return self::$loadedPayments;
        }

        /**
         * The order a test set in $byCart, otherwise an order of the cart.
         */
        public static function getByCartId($cartId)
        {
            if (self::$byCart !== null) {
                return self::$byCart;
            }

            $order = new self();
            $order->id_cart = (int) $cartId;

            return $order;
        }

        /** @var int Order id returned by getIdByCartId() (0: the cart has no order). */
        public static $idByCart = 0;

        public static function getIdByCartId($cartId)
        {
            return self::$idByCart;
        }

        /** @var Order[] Orders returned by getByReference(). */
        public static $byReference = [];

        public static function getByReference($reference)
        {
            return self::$byReference;
        }

        public function getCurrentState()
        {
            return $this->current_state;
        }

        public function hasInvoice()
        {
            return false;
        }
    }
}

if (!class_exists('OrderPayment')) {
    class OrderPayment
    {
        public $order_reference = 'GGADEYTRM';
        public $id_currency = 1;
        public $transaction_id = 'ABCDEF0123456789ABCDEF0123456789';
        public $amount = 28.80;
        public $payment_method = 'fashioncheque';
        public $conversion_rate = 1;

        /** @var OrderPayment[] Payments returned by getByOrderReference(). */
        public static $byReference = [];

        /** @var int Number of payments saved. */
        public static $saved = 0;

        public static function getByOrderReference($reference)
        {
            return self::$byReference;
        }

        /** @var int Number of payments saved while the code under test held a named lock. */
        public static $savedUnderLock = 0;

        /** @var bool true: a saved payment is returned by getByOrderReference() from then on. */
        public static $keepSaved = false;

        public function save()
        {
            ++self::$saved;
            if (Db::$heldLocks > 0) {
                ++self::$savedUnderLock;
            }
            if (self::$keepSaved) {
                self::$byReference[] = $this;
            }

            return true;
        }

        public function update()
        {
            return true;
        }
    }
}

if (!class_exists('Customer')) {
    class Customer
    {
        public $email = 'buyer@example.com';
        public $lastname = 'Kastrati';

        public function __construct($id = null)
        {
        }
    }
}

if (!class_exists('Link')) {
    class Link
    {
        public function getModuleLink($module, $controller, array $params = [], $ssl = false)
        {
            return 'https://shop.test/module/' . $module . '/' . $controller;
        }
    }
}

if (!class_exists('DbQuery')) {
    class DbQuery
    {
        public function select($fields)
        {
            return $this;
        }

        public function from($table)
        {
            return $this;
        }

        public function where($condition)
        {
            return $this;
        }
    }
}

if (!class_exists('Db')) {
    class Db
    {
        /** @var Db|null */
        private static $instance;

        /** @var array<int,array<string,string>> Rows returned by executeS(); overridable by tests. */
        public static $giftcards = [
            ['code' => 'boekenbon'],
            ['code' => 'fashionucadeaukaart'],
            ['code' => 'fashioncheque'],
            ['code' => 'vvvgiftcard'],
            ['code' => 'webshopgiftcard'],
            ['code' => 'digitalebioscoopbon'],
            ['code' => 'yourgift'],
        ];

        public static function getInstance()
        {
            if (!self::$instance) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        public function executeS($query)
        {
            return self::$giftcards;
        }

        public function insert($table, $data)
        {
            return true;
        }

        public function execute($sql)
        {
            return true;
        }
    }
}

if (!class_exists('Configuration')) {
    class Configuration
    {
        /** @var array<string,mixed> */
        public static $values = [];

        public static function get($key)
        {
            return self::$values[$key] ?? false;
        }
    }
}
