<?php

/**
 * Simple PHPUnit bootstrap for the Buckaroo PrestaShop module.
 *
 * Inspired by the Mollie PrestaShop test setup:
 * https://github.com/mollie/PrestaShop/tree/master/tests
 */

// Fake PrestaShop constants so module classes don't early-exit
if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '9.0.1.0');
}

// The legacy checkout/payment classes include their dependencies through
// _PS_MODULE_DIR_ . 'buckaroo3/...'. The unit tests replace those dependencies
// with the lightweight stubs below, so the constant must point to an isolated,
// empty directory: if it pointed at the real modules directory the real
// classes would be declared next to the stubs ("Cannot declare class Checkout").
if (!defined('_PS_MODULE_DIR_')) {
    $buckarooTestModuleDir = sys_get_temp_dir() . '/buckaroo3-phpunit-modules/';
    if (!is_dir($buckarooTestModuleDir)) {
        @mkdir($buckarooTestModuleDir, 0777, true);
    }
    define('_PS_MODULE_DIR_', $buckarooTestModuleDir);
}

// CoreLogger writes below _PS_ROOT_DIR_ . '/var/logs/buckaroo3/'. Keep the log
// files the tests produce out of any real tree. The legacy api/ files require
// the Composer autoloader through _PS_ROOT_DIR_ . '/modules/buckaroo3/vendor/autoload.php',
// so that path gets a stub pointing at the real autoloader (written on every run,
// before any test file is loaded).
if (!defined('_PS_ROOT_DIR_')) {
    $buckarooTestRootDir = sys_get_temp_dir() . '/buckaroo3-phpunit-root';
    $buckarooTestVendorStub = $buckarooTestRootDir . '/modules/buckaroo3/vendor';
    if (!is_dir($buckarooTestVendorStub)) {
        @mkdir($buckarooTestVendorStub, 0777, true);
    }
    file_put_contents(
        $buckarooTestVendorStub . '/autoload.php',
        '<?php return require_once ' . var_export(realpath(__DIR__ . '/../vendor/autoload.php'), true) . ';'
    );
    define('_PS_ROOT_DIR_', $buckarooTestRootDir);
}

// Shop base URI (root installation in tests; '/shop/' when installed in a subdirectory)
if (!defined('__PS_BASE_URI__')) {
    define('__PS_BASE_URI__', '/');
}

// Make sure we are in the module root when running tests
chdir(__DIR__ . '/..');

/*
 * Lightweight stubs for legacy module dependencies that rely on a full
 * PrestaShop runtime. For isolated unit tests we only need the symbols
 * to exist so the production code can be loaded safely.
 */
if (!class_exists('Checkout')) {
    class Checkout
    {
        public function setCheckout()
        {
            // No-op in tests; concrete subclasses can still override.
        }
    }
}

if (!class_exists('CarrierHandler')) {
    class CarrierHandler
    {
        public function __construct($cart = null)
        {
        }

        public function handleSendCloud()
        {
            // In unit tests we assume no external carrier integration.
            return null;
        }
    }
}

// Composer autoload for the module and its vendors
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Fixtures/Db.php';

/*
 * Lightweight test doubles for common PrestaShop classes used by the module.
 * These keep the unit tests isolated from a real PrestaShop runtime while
 * still exercising the module logic.
 */

// ---- Global Context / Tools / Currency stubs ----
if (!class_exists('Context')) {
    class Context
    {
        public $currency;
        public $shop;
        public $language;
        public $country;
        public $cookie;
        public $link;
        public $cart;
        public $customer;
        public $controller;

        private static $instance;

        public static function getContext()
        {
            if (!self::$instance) {
                self::$instance = new self();
                self::$instance->currency = new Currency();
            }

            return self::$instance;
        }
    }
}

// ---- Module registry stub (ContextResolver falls back to the module instance) ----
if (!class_exists('Module')) {
    class Module
    {
        /** @var array<string, object> */
        public static $instances = [];

        public $context;

        public static function getInstanceByName($name)
        {
            return self::$instances[$name] ?? false;
        }

        /** Mirrors Buckaroo3::getModuleContext(); Module::$context is protected in the core. */
        public function getModuleContext()
        {
            return $this->context;
        }
    }
}

if (!class_exists('Currency')) {
    class Currency
    {
        public $iso_code = 'EUR';

        /** @var array<int,string> */
        public static $isoById = [];

        /**
         * ISO code for a currency id. Mirrors PrestaShop's Currency::getIsoCodeById()
         * so refund request builders can resolve the order currency in unit tests.
         */
        public static function getIsoCodeById($id)
        {
            return self::$isoById[(int) $id] ?? 'EUR';
        }

        public function __construct($id = null)
        {
            // Allow tests to control the currency per ID while keeping a sane default.
            if ($id !== null && isset(self::$isoById[(int) $id])) {
                $this->iso_code = self::$isoById[(int) $id];
            } else {
                $this->iso_code = 'EUR';
            }
        }
    }
}

if (!class_exists('Tools')) {
    class Tools
    {
        public static function getContextLocale($context)
        {
            return new class {
                public function formatPrice($amount, $isoCode)
                {
                    // Simple, deterministic representation for assertions
                    return sprintf('%s %.2f', $isoCode, $amount);
                }
            };
        }

        /**
         * PrestaShop rounds prices half up by default (PS_PRICE_ROUND_MODE = PS_ROUND_HALF_UP),
         * pre-rounding away binary float noise such as 1.5 * 0.21 = 0.31499999...
         */
        public static function ps_round($value, $precision = 0, $roundMode = null)
        {
            return round((float) $value, (int) $precision, PHP_ROUND_HALF_UP);
        }

        public static function strtoupper($string)
        {
            return strtoupper($string);
        }

        public static function strtolower($string)
        {
            return strtolower($string);
        }

        /** Mirrors PrestaShop: POST first, then GET. */
        public static function getValue($key, $defaultValue = false)
        {
            if (isset($_POST[$key])) {
                return $_POST[$key];
            }

            return $_GET[$key] ?? $defaultValue;
        }

        /** Mirrors PrestaShop: POST wins over GET. */
        public static function getAllValues()
        {
            return $_POST + $_GET;
        }

        public static function isSubmit($submit)
        {
            return isset($_POST[$submit]) || isset($_GET[$submit]);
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

        public static function updateValue($key, $value)
        {
            self::$values[$key] = $value;

            return true;
        }

        public static function deleteByName($key)
        {
            unset(self::$values[$key]);

            return true;
        }
    }
}

if (!class_exists('Validate')) {
    class Validate
    {
        public static function isLoadedObject($object)
        {
            return $object !== null;
        }
    }
}

if (!class_exists('Country')) {
    class Country
    {
        /** @var array<int,string> */
        public static $isoById = [];

        public $iso_code = 'NL';

        public function __construct($id = null)
        {
            if ($id !== null && isset(self::$isoById[(int) $id])) {
                $this->iso_code = self::$isoById[(int) $id];
            }
        }

        public static function getIsoById($id)
        {
            return self::$isoById[(int) $id] ?? null;
        }

        /** @var array<int, array<string, mixed>> rows returned by getCountries() */
        public static $countries = [];

        /** @var int|null language id passed to the last getCountries() call */
        public static $lastLanguageId;

        public static function getCountries($idLang, $active = false, $containStates = false, $listStates = false)
        {
            self::$lastLanguageId = (int) $idLang;

            return self::$countries;
        }
    }
}

if (!class_exists('Order')) {
    class Order
    {
        /** @var array<int, object|null> */
        public static $byCartId = [];

        public $id = 326;
        public $id_cart = 55;
        public $id_currency = 1;
        public $id_customer = 28;
        public $reference = 'GGADEYTRM';
        public $total_paid = 28.80;
        public $module = 'buckaroo3';

        public function __construct($id = null)
        {
            if ($id !== null) {
                $this->id = (int) $id;
            }
        }

        public static function getByCartId($idCart)
        {
            return self::$byCartId[(int) $idCart] ?? null;
        }
    }
}

// ---- Namespaced PaymentOption stub ----
if (!class_exists('\PrestaShop\PrestaShop\Core\Payment\PaymentOption')) {
    eval('
    namespace PrestaShop\PrestaShop\Core\Payment;

    class PaymentOption
    {
        private $moduleName;
        private $callToActionText;
        private $action;
        private $inputs = [];
        private $form;
        private $logo;

        public function setCallToActionText($text)
        {
            $this->callToActionText = $text;
            return $this;
        }

        public function setAction($action)
        {
            $this->action = $action;
            return $this;
        }

        public function setModuleName($name)
        {
            $this->moduleName = $name;
            return $this;
        }

        public function setInputs(array $inputs)
        {
            $this->inputs = $inputs;
            return $this;
        }

        public function setForm($form)
        {
            $this->form = $form;
            return $this;
        }

        public function setLogo($logo)
        {
            $this->logo = $logo;
            return $this;
        }

        public function getModuleName()
        {
            return $this->moduleName;
        }

        public function getCallToActionText()
        {
            return $this->callToActionText;
        }

        public function getAction()
        {
            return $this->action;
        }

        public function getForm()
        {
            return $this->form;
        }

        public function getInputs()
        {
            return $this->inputs;
        }

        public function getLogo()
        {
            return $this->logo;
        }
    }
    ');
}

// ---- Minimal Doctrine ORM EntityManager stub ----
// The module services type-hint Doctrine\ORM\EntityManager, but for isolated
// unit tests we only need the symbol to exist so that anonymous subclasses
// in the tests can extend it and provide an in-memory repository.
if (!class_exists('\Doctrine\ORM\EntityManager')) {
    eval('
    namespace Doctrine\ORM;

    abstract class EntityManager
    {
        /**
         * In production this would return a Doctrine repository. For unit tests
         * we never call this implementation because test doubles override it.
         *
         * @param string $className
         * @return mixed
         */
        public function getRepository($className)
        {
            return null;
        }
    }
    ');
}

// ---- Minimal Doctrine ORM EntityRepository stub ----
// Lets the module repositories be loaded so their in-memory logic can be tested
// without a database; tests create them without calling a constructor.
if (!class_exists('\Doctrine\ORM\EntityRepository')) {
    eval('
    namespace Doctrine\ORM;

    class EntityRepository
    {
        /** @var EntityManager|null */
        protected $_em;
    }
    ');
}

// ---- Minimal PrestaShop Cookie stub ----
// In-memory field store with the core's magic accessors. Like the core class it
// rejects values containing its field separators, and write() silently does
// nothing after disallowWriting().
if (!class_exists('Cookie')) {
    class Cookie
    {
        /** @var bool */
        private $allowWriting = true;

        /** @var int */
        public $writes = 0;

        /** @var array<string, string> */
        private $content = [];

        public function __get($key)
        {
            return $this->content[$key] ?? false;
        }

        public function __set($key, $value)
        {
            if (preg_match('/¤|\|/', $key . $value)) {
                throw new Exception('Forbidden chars in cookie');
            }
            $this->content[$key] = (string) $value;
        }

        public function __isset($key)
        {
            return isset($this->content[$key]);
        }

        public function __unset($key)
        {
            unset($this->content[$key]);
        }

        public function disallowWriting()
        {
            $this->allowWriting = false;
        }

        public function write()
        {
            if (!$this->allowWriting) {
                return;
            }
            ++$this->writes;
        }
    }
}
