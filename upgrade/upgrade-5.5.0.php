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
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 5.5.0 upgrade:
 * - Add the log level setting. Until now every Info entry was written; existing
 *   shops start at Warning, the default for new installations.
 * - Remove the daily log files older than the retention period (BTI-1725).
 * - Add the push claim table and make the refund record key unique, after merging
 *   duplicate refund records (BTI-1720).
 *
 * @param object $object Module instance
 *
 * @return bool
 */
function upgrade_module_5_5_0($object)
{
    $levelKey = Buckaroo\PrestaShop\Src\Config\Config::BUCKAROO_LOG_LEVEL;
    if (Buckaroo\PrestaShop\Src\Logs\LogLevel::normalize(Configuration::get($levelKey)) === null
        && !Configuration::updateValue($levelKey, Buckaroo\PrestaShop\Src\Logs\LogLevel::DEFAULT_LEVEL)
    ) {
        return false;
    }

    require_once dirname(__FILE__) . '/../api/corelogger.php';
    (new Buckaroo\PrestaShop\Src\Logs\LogFileWriter(CoreLogger::logDirectory()))->prune();

    // The Google Pay "Merchant name" setting was removed; the Google Pay sheet shows the shop name.
    (new Buckaroo\PrestaShop\Src\Install\GooglePayMerchantNameRemover())->remove();

    return (new Buckaroo\PrestaShop\Src\Install\PushIdempotencyMigrator())->migrate();
}
