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

namespace Buckaroo\PrestaShop\Src\Push;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Serialises order state changes made by Buckaroo replies (BTI-1720).
 *
 * Replies of different transactions (a cancelled first attempt and a paid second one)
 * claim different keys, so the claim alone does not stop them from both changing the
 * order. Under this lock the state is read again and checked against the transition
 * table before it changes. A MySQL named lock is freed when the connection closes, so
 * a request that dies never keeps the order locked.
 */
final class OrderStateLock
{
    public const WAIT_SECONDS = 10;

    /** @var \Db|null */
    private $db;

    public function __construct(?\Db $db = null)
    {
        $this->db = $db;
    }

    /**
     * @return bool false when another request kept the order locked for WAIT_SECONDS
     */
    public function acquire(int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }

        return (string) $this->db()->getValue(
            "SELECT GET_LOCK('" . $this->name($orderId) . "', " . self::WAIT_SECONDS . ')',
            false
        ) === '1';
    }

    public function release(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }

        $this->db()->getValue("SELECT RELEASE_LOCK('" . $this->name($orderId) . "')", false);
    }

    /**
     * Lock names are server-wide: scope them to this shop's database and table prefix.
     */
    private function name(int $orderId): string
    {
        $database = defined('_DB_NAME_') ? (string) constant('_DB_NAME_') : '';

        return 'bk_' . substr(md5($database . '|' . _DB_PREFIX_), 0, 16) . '_order_' . $orderId;
    }

    private function db(): \Db
    {
        return $this->db ?? \Db::getInstance();
    }
}
