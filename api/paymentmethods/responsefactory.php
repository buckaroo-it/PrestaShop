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
require_once dirname(__FILE__) . '/idin/idinresponse.php';
require_once dirname(__FILE__) . '/responsedefault.php';
require_once _PS_ROOT_DIR_ . '/modules/buckaroo3/vendor/autoload.php';

use Buckaroo\PrestaShop\Src\Push\PushPayload;

if (!defined('_PS_VERSION_')) {
    exit;
}

class ResponseFactory
{
    /**
     * @param Buckaroo\Transaction\Response\TransactionResponse|null $transactionResponse
     * @param PushPayload|null $payload the push or return to read; the current request when null
     *
     * @return Response
     */
    final public static function getResponse($transactionResponse = null, ?PushPayload $payload = null)
    {
        $paymentmethod = null;

        if ($transactionResponse != null) {
            $data = $transactionResponse->data();

            if (isset($data['Services'][0]['Name'])) {
                $paymentmethod = $data['Services'][0]['Name'];
            } elseif (!empty($data['ServiceCode'])) {
                $paymentmethod = $data['ServiceCode'];
            }
        } else {
            $payload = $payload ?? PushPayload::fromRequest();
            $paymentmethod = $payload->get('brq_payment_method') ?: $payload->get('brq_primary_service');
        }
        if ($paymentmethod === 'IDIN') {
            return new IdinResponse($transactionResponse, null, $payload);
        }

        return new ResponseDefault($transactionResponse, $payload);
    }
}
