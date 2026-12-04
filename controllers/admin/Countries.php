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

use Buckaroo\PrestaShop\Src\Repository\CountryRepository;
use PrestaShopBundle\Security\Annotation\AdminSecurity;
use PrestaShopBundle\Security\Attribute\AdminSecurity as AdminSecurityAttribute;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Countries extends BaseApiController
{
    private CountryRepository $countryRepository;

    public function __construct(CountryRepository $countryRepository)
    {
        $this->countryRepository = $countryRepository;
    }

    /**
     * @AdminSecurity("is_granted('read', 'AdminBuckaroo')")
     */
    #[AdminSecurityAttribute("is_granted('read', 'AdminBuckaroo')")]
    public function initContent()
    {
        $countries = $this->countryRepository->getCountries();

        $data = [
            'status' => true,
            'countries' => $countries,
        ];

        return $this->sendResponse($data);
    }
}
