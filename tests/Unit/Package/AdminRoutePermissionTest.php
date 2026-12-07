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

namespace Buckaroo\PrestaShop\Tests\Unit\Package;

use PHPUnit\Framework\TestCase;

/**
 * Every back-office route names its tab and every route action declares the
 * permission it needs (BTI-1724). PrestaShop checks the method-level
 * `@AdminSecurity` annotation on 1.7.8, 8.x and 9.x, and the
 * `#[AdminSecurity]` attribute on 9.x; a route without either is open to
 * every employee profile.
 *
 * The controllers extend Symfony classes the unit suite does not load, so the
 * declarations are read from the source files.
 */
final class AdminRoutePermissionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const READ = "is_granted('read', 'AdminBuckaroo')";
    private const READ_OR_UPDATE = "is_granted(request.isMethod('GET') ? 'read' : 'update', 'AdminBuckaroo')";
    private const UPDATE = "is_granted('update', 'AdminBuckaroo')";
    private const UPDATE_ORDERS = "is_granted('update', 'AdminOrders')";

    /**
     * Route => [tab, permission expression]. Routes that return method
     * configuration or credentials need `update`, also on GET.
     */
    private const EXPECTED = [
        'buckaroo_klarna_cancel_reservation' => ['AdminOrders', self::UPDATE_ORDERS],
        'buckaroo_klarna_extend_reservation' => ['AdminOrders', self::UPDATE_ORDERS],
        'buckaroo_refund' => ['AdminOrders', self::UPDATE_ORDERS],
        'buckaroo_set_refund_fee_flag' => ['AdminOrders', self::UPDATE_ORDERS],
        'buckaroo_config_paymentMethod' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_countries' => ['AdminBuckaroo', self::READ],
        'buckaroo_config_creditcards' => ['AdminBuckaroo', self::READ],
        'buckaroo_config_giftcards' => ['AdminBuckaroo', self::READ_OR_UPDATE],
        'buckaroo_edit_giftcard' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_remove_giftcard' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_orderings' => ['AdminBuckaroo', self::READ_OR_UPDATE],
        'buckaroo_config_methodMode' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_methods' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_settings' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_testCredentials' => ['AdminBuckaroo', self::UPDATE],
        'buckaroo_config_verificationMethods' => ['AdminBuckaroo', self::UPDATE],
    ];

    public function testEveryRouteHasAKnownPermission(): void
    {
        self::assertSame(
            array_keys(self::EXPECTED),
            array_keys($this->routes()),
            'Add new routes to EXPECTED with the tab and permission they need.'
        );
    }

    public function testEveryRouteNamesItsTab(): void
    {
        foreach ($this->routes() as $name => $route) {
            self::assertSame(self::EXPECTED[$name][0], $route['legacy_controller'], $name . ': _legacy_controller');
        }
    }

    public function testEveryRouteActionDeclaresItsPermissionForEveryVersion(): void
    {
        foreach ($this->routes() as $name => $route) {
            [$class, $method] = explode('::', $route['controller']);
            $source = $this->controllerSource($class);
            $expression = self::EXPECTED[$name][1];

            $declarations = $this->declarationsAbove($source, $method);
            self::assertNotNull($declarations, $name . ': ' . $route['controller'] . ' not found');
            self::assertStringContainsString(
                '@AdminSecurity("' . $expression . '")',
                $declarations,
                $name . ': method-level annotation (1.7.8, 8.x, 9.x)'
            );
            self::assertStringContainsString(
                '#[AdminSecurityAttribute("' . $expression . '")]',
                $declarations,
                $name . ': attribute (9.x)'
            );
            self::assertStringContainsString('use PrestaShopBundle\Security\Annotation\AdminSecurity;', $source, $class);
            self::assertStringContainsString(
                'use PrestaShopBundle\Security\Attribute\AdminSecurity as AdminSecurityAttribute;',
                $source,
                $class
            );
        }
    }

    /**
     * Attributes must stay on one line: PHP 7.4 reads a one-line `#[...]` as a comment.
     */
    public function testPermissionAttributesStayOnOneLine(): void
    {
        foreach (glob(self::ROOT . '/controllers/admin/*.php') ?: [] as $file) {
            foreach (file($file) ?: [] as $number => $line) {
                if (strpos($line, '#[AdminSecurityAttribute(') !== false) {
                    self::assertMatchesRegularExpression('/^\s*#\[AdminSecurityAttribute\(.*\)\]\s*$/', $line, basename($file) . ':' . ($number + 1));
                }
            }
        }
    }

    /**
     * @return array<string, array{controller: string, legacy_controller: string|null}>
     */
    private function routes(): array
    {
        $routes = [];
        $current = null;
        foreach (file(self::ROOT . '/config/routes.yml') ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9_]+):\s*$/', $line, $match)) {
                $current = $match[1];
                $routes[$current] = ['controller' => '', 'legacy_controller' => null];
            } elseif ($current !== null && preg_match("/^\s+_controller:\s*'?([^'\s]+)'?\s*$/", $line, $match)) {
                $routes[$current]['controller'] = $match[1];
            } elseif ($current !== null && preg_match("/^\s+_legacy_controller:\s*'?([^'\s]+)'?\s*$/", $line, $match)) {
                $routes[$current]['legacy_controller'] = $match[1];
            }
        }

        return $routes;
    }

    private function controllerSource(string $class): string
    {
        $prefix = 'Buckaroo\\PrestaShop\\Controllers\\admin\\';
        self::assertStringStartsWith($prefix, $class);
        $file = self::ROOT . '/controllers/admin/' . substr($class, strlen($prefix)) . '.php';
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    /**
     * The docblock and attribute lines directly above `public function $method(`.
     */
    private function declarationsAbove(string $source, string $method): ?string
    {
        $pattern = '/((?:[ \t]*\/\*\*(?:(?!\*\/).)*\*\/\s*)?(?:[ \t]*#\[[^\n]*\]\s*)*)[ \t]*public function '
            . preg_quote($method, '/') . '\(/s';

        return preg_match($pattern, $source, $match) ? $match[1] : null;
    }
}
