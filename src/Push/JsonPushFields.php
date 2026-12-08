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
 * Maps a JSON push ({"Transaction": {...}} or {"DataRequest": {...}}) to the
 * field names of the form push, so one set of names serves both formats.
 */
final class JsonPushFields
{
    /**
     * @param array<mixed> $data the decoded JSON body
     *
     * @return array<string,string>
     */
    public static function map(array $data): array
    {
        $isDataRequest = !isset($data['Transaction']) && isset($data['DataRequest']);
        $reply = $data['Transaction'] ?? $data['DataRequest'] ?? null;
        if (!is_array($reply)) {
            return [];
        }

        $services = self::list($reply['Services'] ?? null);
        $firstService = $services[0] ?? [];
        $serviceCode = self::text($reply['ServiceCode'] ?? null) ?? self::text($firstService['Name'] ?? null);

        $fields = [
            'brq_statuscode' => self::text($reply['Status']['Code']['Code'] ?? null),
            'brq_statuscode_detail' => self::text($reply['Status']['SubCode']['Code'] ?? null),
            // brq_statusmessage of a form push carries the sub code text.
            'brq_statusmessage' => self::text($reply['Status']['SubCode']['Description'] ?? null)
                ?? self::text($reply['Status']['Code']['Description'] ?? null),
            'brq_timestamp' => self::text($reply['Status']['DateTime'] ?? null),
            'brq_invoicenumber' => self::text($reply['Invoice'] ?? null),
            'brq_ordernumber' => self::text($reply['Order'] ?? null),
            'brq_payment' => self::text($reply['PaymentKey'] ?? null),
            'brq_transaction_type' => self::text($reply['TransactionType'] ?? null),
            'brq_mutationtype' => self::text($reply['MutationType'] ?? null),
            'brq_currency' => self::text($reply['Currency'] ?? null),
            // Like the form push: brq_amount for debits only, credits in brq_amount_credit.
            'brq_amount' => self::amount($reply['AmountDebit'] ?? null),
            'brq_amount_credit' => self::amount($reply['AmountCredit'] ?? null),
            'brq_test' => self::text($reply['IsTest'] ?? null),
            'brq_actioncode' => self::text($reply['ActionCode'] ?? null) ?? self::text($firstService['Action'] ?? null),
        ];

        if ($isDataRequest) {
            $fields['brq_datarequest'] = self::text($reply['Key'] ?? null);
            $fields['brq_primary_service'] = $serviceCode;
        } else {
            $fields['brq_transactions'] = self::text($reply['Key'] ?? null);
            $fields['brq_payment_method'] = $serviceCode;
            $fields['brq_transaction_method'] = $serviceCode;
        }

        // RelatedTransactions [{RelationType: refund, RelatedTransactionKey: ...}]
        // become brq_relatedtransaction_refund, brq_relatedtransaction_partialpayment, ...
        foreach (self::list($reply['RelatedTransactions'] ?? null) as $related) {
            $type = self::text($related['RelationType'] ?? null);
            $key = self::text($related['RelatedTransactionKey'] ?? null);
            if ($type !== null && $key !== null) {
                $fields['brq_relatedtransaction_' . strtolower($type)] ??= $key;
            }
        }

        // Klarna cancel/extend reservation pushes name the original reserve request.
        if (isset($fields['brq_relatedtransaction_originalreservation'])) {
            $fields['brq_originalreservation_datarequest_key'] = $fields['brq_relatedtransaction_originalreservation'];
        }

        foreach ($services as $service) {
            $name = self::text($service['Name'] ?? null);
            if ($name === null) {
                continue;
            }
            foreach (self::list($service['Parameters'] ?? null) as $parameter) {
                self::addNamed($fields, 'brq_SERVICE_' . strtolower($name) . '_', $parameter);
            }
        }

        foreach (self::parameterList($reply['AdditionalParameters'] ?? null, 'AdditionalParameter') as $parameter) {
            self::addNamed($fields, 'ADD_', $parameter);
        }
        foreach (self::parameterList($reply['CustomParameters'] ?? null, 'CustomParameter') as $parameter) {
            self::addNamed($fields, 'CUST_', $parameter);
        }

        return array_filter($fields, static function ($value) {
            return $value !== null;
        });
    }

    /**
     * Parameter lists arrive as {"List": [...]}, {"<Singular>": [...]} or a plain list.
     *
     * @param mixed $value
     *
     * @return array<int,array<mixed>>
     */
    private static function parameterList($value, string $singular): array
    {
        if (!is_array($value)) {
            return [];
        }

        return self::list($value['List'] ?? $value[$singular] ?? $value);
    }

    /**
     * @param array<string,string|null> $fields
     * @param mixed $parameter
     */
    private static function addNamed(array &$fields, string $prefix, $parameter): void
    {
        if (!is_array($parameter)) {
            return;
        }

        $name = self::text($parameter['Name'] ?? null);
        $value = self::text($parameter['Value'] ?? null);
        if ($name !== null && $value !== null && !isset($fields[$prefix . $name])) {
            $fields[$prefix . $name] = $value;
        }
    }

    /**
     * @param mixed $value
     *
     * @return array<int,array<mixed>>
     */
    private static function list($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    /**
     * @param mixed $value
     */
    private static function text($value): ?string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!is_scalar($value)) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /**
     * Amounts come as JSON numbers (10.1); the form push sends "10.10".
     *
     * @param mixed $value
     */
    private static function amount($value): ?string
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
