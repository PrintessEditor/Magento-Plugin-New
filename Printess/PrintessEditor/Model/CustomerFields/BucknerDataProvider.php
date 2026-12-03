<?php

declare(strict_types=1);

namespace Printess\PrintessEditor\Model\CustomerFields;

use Buckner\PurchaseOnBehalf\Model\CompanyCustomerManagement;
use Buckner\PurchaseOnBehalf\Model\ResourceModel\CompanyCustomer;
use Magento\Company\Api\CompanyRepositoryInterface;
use Magento\Company\Model\CountryInformationProvider;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Psr\Log\LoggerInterface;

/**
 * Buckner-specific adapter. Requires Adobe Commerce B2B and the existing
 * Buckner_PurchaseOnBehalf / Buckner_OrderLimitations modules.
 * No CHILI runtime dependency. Call only from the private customer endpoint.
 */
class BucknerDataProvider
{
    public const CUSTOMER_ATTRIBUTES = [
        'vm_profile', 'vm_desc', 'vm_mobile', 'vm_phone',
        'vm_spare_attr1', 'vm_spare_attr2',
    ];
    public const COMPANY_ATTRIBUTES = [
        'rm_cust', 'rm_xx_is_gov_fund',
        'rm_spare_attr1', 'rm_spare_attr2', 'rm_spare_attr3',
    ];
    public const COMPANY_FIELDS = [
        'rm_cust', 'RM_CUST', 'rm_name', 'rd_lgl_address', 'rd_lgl_suburb',
        'rd_lgl_city', 'rd_lgl_state', 'rd_lgl_post_code',
        'rm_xx_is_gov_fund', 'rm_spare_attr1', 'rm_spare_attr2', 'rm_spare_attr3',
    ];

    public function __construct(
        private readonly Session $session,
        private readonly CustomerRepositoryInterface $customers,
        private readonly CompanyRepositoryInterface $companies,
        private readonly CompanyCustomer $memberships,
        private readonly CountryInformationProvider $countryInformation,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Authoritative fields, including blanks to clear stale product defaults. */
    public function getFormFields(): array
    {
        if (!$this->session->isLoggedIn()) {
            return [];
        }
        $customerId = (int) $this->session->getCustomerId();
        // Always load the authenticated customer, never a request parameter.
        $customer = $this->customers->getById($customerId);
        $values = [
            'firstname' => self::text($customer->getFirstname()),
            'lastname' => self::text($customer->getLastname()),
            'vm_name' => self::text($customer->getFirstname()),
            'vm_surname' => self::text($customer->getLastname()),
            'vm_xx_email' => self::text($customer->getEmail()),
        ];
        foreach (self::CUSTOMER_ATTRIBUTES as $code) {
            $attribute = $customer->getCustomAttribute($code);
            $values[$code] = self::text($attribute ? $attribute->getValue() : null);
        }
        $values += array_fill_keys(self::COMPANY_FIELDS, '');

        try {
            $extension = $customer->getExtensionAttributes();
            $companyAttributes = $extension ? $extension->getCompanyAttributes() : null;
            $defaultId = $companyAttributes ? (int) $companyAttributes->getCompanyId() : 0;
            // Mirrors the existing switcher's session selection. The persistent
            // company assignment is a fallback when session setup has not run.
            $selectedId = (int) $this->session->getData(CompanyCustomerManagement::COMPANY_ID_KEY);
            $sessionDefaultId = (int) $this->session->getData(CompanyCustomerManagement::DEFAULT_COMPANY_ID_KEY);
            $companyId = $this->session->getData(CompanyCustomerManagement::IS_COMPANY_CHANGED_KEY)
                && $selectedId > 0 ? $selectedId : ($sessionDefaultId ?: $defaultId);

            // Revalidate membership in case access was removed after login.
            // An invalid selection must not silently become another company.
            $allowed = $companyId > 0 && $companyId === $defaultId;
            if ($companyId > 0 && !$allowed) {
                foreach ($this->memberships->getAllowedCompanies($customerId) as $membership) {
                    if ((int) $membership['company_id'] === $companyId) {
                        $allowed = true;
                        break;
                    }
                }
            }
            if ($allowed) {
                $company = $this->companies->get($companyId);
                // Adobe Commerce CompanyInterface: status 1 means approved.
                if ((int) $company->getStatus() === 1) {
                    $street = $company->getStreet() ?: [];
                    $values['rm_name'] = self::text($company->getCompanyName());
                    $values['rd_lgl_address'] = self::text($street[0] ?? null);
                    $values['rd_lgl_suburb'] = self::text($street[1] ?? null);
                    $values['rd_lgl_city'] = self::text($company->getCity());
                    $values['rd_lgl_post_code'] = self::text($company->getPostcode());
                    $values['rd_lgl_state'] = self::text($company->getRegionId());
                    if ($values['rd_lgl_state'] !== '') {
                        try {
                            $values['rd_lgl_state'] = self::text(
                                $this->countryInformation->getActualRegionName(
                                    $company->getCountryId(), $company->getRegionId(), $company->getRegionId()
                                )
                            );
                        } catch (\Throwable $e) {
                            $this->logger->warning('Printess Buckner: region name unavailable');
                        }
                    }
                    $companyExtension = $company->getExtensionAttributes();
                    $advanced = $companyExtension ? $companyExtension->getCompanyAdvanced() : null;
                    if ($advanced) {
                        foreach (self::COMPANY_ATTRIBUTES as $code) {
                            $values[$code] = self::text($advanced->getData($code));
                        }
                    }
                    // Both current diagnostic/legacy and Printess spellings.
                    $values['RM_CUST'] = $values['rm_cust'];
                }
            }
        } catch (\Throwable $e) {
            // Never return a partially loaded company's context.
            $values = array_replace($values, array_fill_keys(self::COMPANY_FIELDS, ''));
            $this->logger->warning('Printess Buckner: company context unavailable');
        }

        $fields = [];
        foreach ($values as $name => $value) {
            $fields[] = ['name' => $name, 'value' => $value, 'overwriteEmpty' => true];
        }
        return $fields;
    }

    public function getEmptyFormFields(): array
    {
        return array_map(
            static fn (string $name): array => ['name' => $name, 'value' => '', 'overwriteEmpty' => true],
            array_merge(['firstname', 'lastname', 'vm_name', 'vm_surname', 'vm_xx_email'],
                self::CUSTOMER_ATTRIBUTES, self::COMPANY_FIELDS)
        );
    }

    private static function text($value): string
    {
        // In particular, preserve zero rather than treating it as missing.
        return is_scalar($value) ? (string) $value : '';
    }
}
