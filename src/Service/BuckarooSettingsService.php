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

namespace Buckaroo\PrestaShop\Src\Service;

use Buckaroo\PrestaShop\Src\Config\Config;
use Buckaroo\PrestaShop\Src\Logs\LogLevel;

if (!defined('_PS_VERSION_')) {
    exit;
}

class BuckarooSettingsService
{
    public function getSettings()
    {
        return [
            'is_enabled' => 1,
            'website_key' => \Configuration::get(Config::BUCKAROO_MERCHANT_KEY),
            'secret_key' => \Configuration::get(Config::BUCKAROO_SECRET_KEY),
            'transaction_description' => \Configuration::get(Config::BUCKAROO_TRANSACTION_LABEL),
            'refundconf' => (bool) \Configuration::get(Config::LABEL_REFUND_CONF),
            'restock' => (bool) \Configuration::get(Config::LABEL_REFUND_RESTOCK),
            'creditSlip' => (bool) \Configuration::get(Config::LABEL_REFUND_CREDIT_SLIP),
            'voucher' => (bool) \Configuration::get(Config::LABEL_REFUND_VOUCHER),
            'negativePayment' => (bool) \Configuration::get(Config::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT),
            'payment_fee_mode' => \Configuration::get(Config::PAYMENT_FEE_MODE),
            'payment_fee_frontend_label' => \Configuration::get(Config::PAYMENT_FEE_FRONTEND_LABEL),
            'disable_unpaid_order_email' => (int) \Configuration::get(Config::BUCKAROO_DISABLE_UNPAID_ORDER_EMAIL) === 1,
            'log_level' => LogLevel::configured(),
        ];
    }

    public function isValidData($data)
    {
        $requiredKeys = [
            'website_key', 'secret_key',
            'transaction_description',
            'refundconf', 'restock', 'creditSlip',
            'voucher', 'negativePayment',
            'payment_fee_mode', 'payment_fee_frontend_label',
            'disable_unpaid_order_email',
        ];
        foreach ($requiredKeys as $key) {
            if (!isset($data[$key])) {
                return false;
            }
        }

        // Optional, so a configuration page cached from before the setting existed can still save.
        if (isset($data['log_level']) && LogLevel::normalize($data['log_level']) === null) {
            return false;
        }

        return true;
    }

    public function updateSettings($data)
    {
        \Configuration::updateValue(Config::BUCKAROO_MERCHANT_KEY, trim((string) $data['website_key']));
        \Configuration::updateValue(Config::BUCKAROO_SECRET_KEY, trim((string) $data['secret_key']));
        \Configuration::updateValue(Config::BUCKAROO_TRANSACTION_LABEL, $data['transaction_description']);
        \Configuration::updateValue(Config::LABEL_REFUND_CONF, $data['refundconf']);
        \Configuration::updateValue(Config::LABEL_REFUND_RESTOCK, $data['restock']);
        \Configuration::updateValue(Config::LABEL_REFUND_CREDIT_SLIP, $data['creditSlip']);
        \Configuration::updateValue(Config::LABEL_REFUND_VOUCHER, $data['voucher']);
        \Configuration::updateValue(Config::LABEL_REFUND_CREATE_NEGATIVE_PAYMENT, $data['negativePayment']);
        \Configuration::updateValue(Config::PAYMENT_FEE_MODE, $data['payment_fee_mode']);
        \Configuration::updateValue(Config::PAYMENT_FEE_FRONTEND_LABEL, $data['payment_fee_frontend_label']);
        \Configuration::updateValue(
            Config::BUCKAROO_DISABLE_UNPAID_ORDER_EMAIL,
            !empty($data['disable_unpaid_order_email']) ? 1 : 0
        );
        if (isset($data['log_level'])) {
            $logLevel = LogLevel::normalize($data['log_level']);
            if ($logLevel !== null) {
                \Configuration::updateValue(Config::BUCKAROO_LOG_LEVEL, $logLevel);
            }
        }
    }
}
