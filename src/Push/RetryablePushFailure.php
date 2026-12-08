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
 * Whether a push failed for a reason that may pass (BTI-1720): another request is busy,
 * a claim or record could not be stored, or the database failed. Such a push gets a 503
 * so Buckaroo sends it again. Any other failure (an invalid or unknown refund) is final:
 * it is logged and acknowledged, since sending it again changes nothing.
 */
final class RetryablePushFailure
{
    private const MAX_DEPTH = 10;

    public static function matches(\Throwable $failure): bool
    {
        for ($depth = 0; $failure !== null && $depth < self::MAX_DEPTH; ++$depth) {
            if ($failure instanceof PushInProgressException
                || $failure instanceof PushStorageException
                || $failure instanceof \PDOException
                || $failure instanceof \PrestaShopDatabaseException
                || strpos(get_class($failure), 'Doctrine\\DBAL\\') === 0
            ) {
                return true;
            }
            $failure = $failure->getPrevious();
        }

        return false;
    }
}
