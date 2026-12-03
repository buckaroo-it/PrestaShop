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
 * A reply that pays money back (refund, chargeback) rather than collecting it.
 * Such a reply never marks an order paid; the push controller handles refunds (BTI-1720).
 */
final class CreditReply
{
    /**
     * @param mixed $relatedRefundKey brq_relatedtransaction_refund
     * @param mixed $amountCredit brq_amount_credit
     */
    public static function matches($relatedRefundKey, $amountCredit): bool
    {
        if (is_scalar($relatedRefundKey) && trim((string) $relatedRefundKey) !== '') {
            return true;
        }

        return is_scalar($amountCredit) && (float) $amountCredit > 0;
    }
}
