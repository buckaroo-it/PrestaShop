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
use PrestaShopBundle\Security\Annotation\AdminSecurity;
use PrestaShopBundle\Security\Attribute\AdminSecurity as AdminSecurityAttribute;

if (!defined('_PS_VERSION_')) {
    exit;
}

class VerificationMethods extends BaseApiController
{
    private BuckarooConfigService $configService;

    public function __construct(BuckarooConfigService $configService)
    {
        $this->configService = $configService;
    }

    /**
     * @AdminSecurity("is_granted('update', 'AdminBuckaroo')")
     *
     * @throws \Exception
     */
    #[AdminSecurityAttribute("is_granted('update', 'AdminBuckaroo')")]
    public function initContent()
    {
        $data = $this->getAllPaymentMethods();

        return $this->sendResponse($data);
    }

    /**
     * @throws \Exception
     */
    public function getAllPaymentMethods()
    {
        $payments = $this->getPaymentConfigurations();

        return [
            'status' => true,
            'payments' => $payments,
        ];
    }

    /**
     * @throws \Exception
     */
    private function getPaymentConfigurations()
    {
        return $this->configService->getVerificationMethodsFromDBWithConfig();
    }
}
