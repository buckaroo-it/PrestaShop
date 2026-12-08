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

namespace Buckaroo\PrestaShop\Controllers\admin;

use Buckaroo\PrestaShop\Src\Service\BuckarooConfigService;
use Doctrine\ORM\OptimisticLockException;
use PrestaShopBundle\Security\Annotation\AdminSecurity;
use PrestaShopBundle\Security\Attribute\AdminSecurity as AdminSecurityAttribute;

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymentMethodConfig extends BaseApiController
{
    private BuckarooConfigService $configService;

    public function __construct(BuckarooConfigService $configService)
    {
        $this->configService = $configService;
    }

    /**
     * @AdminSecurity("is_granted('update', 'AdminBuckaroo')")
     */
    #[AdminSecurityAttribute("is_granted('update', 'AdminBuckaroo')")]
    public function initContent()
    {
        switch ($_SERVER['REQUEST_METHOD']) {
            case 'GET':
                return $this->handleGet();
            case 'POST':
                return $this->handlePost();
        }
    }

    private function handleGet()
    {
        $paymentName = \Tools::getValue('paymentName');

        if (!$paymentName) {
            return $this->sendErrorResponse('Payment name is missing.', 400);
        }

        $data = [
            'status' => true,
            'config' => [
                'value' => $this->configService->getConfigArrayForMethod($paymentName),
            ],
        ];

        return $this->sendResponse($data);
    }

    /**
     * @throws OptimisticLockException
     * @throws \Exception
     */
    private function handlePost()
    {
        $data = $this->getJsonInput();

        $paymentName = \Tools::getValue('paymentName');
        if (!$paymentName || !$data) {
            return $this->sendErrorResponse('Invalid data provided.', 400);
        }
        $result = $this->configService->updatePaymentMethodConfig($paymentName, $data);

        return $this->sendResponse(['status' => $result]);
    }
}
