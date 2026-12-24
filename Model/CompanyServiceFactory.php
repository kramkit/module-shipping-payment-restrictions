<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Company\Api\CompanyRepositoryInterface;
use Magento\Company\Model\CompanyContextInterface;
use Magento\Company\Model\ResourceModel\Customer\Collection as CompanyCustomers;
use Magento\Company\Model\UserRoleManagement;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;

class CompanyServiceFactory
{
    public function __construct(
        private readonly ObjectManagerInterface $objects,
        private readonly ModuleManager $modules,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->modules->isEnabled('Magento_Company');
    }

    public function isEnabledForStore(int $storeId): bool
    {
        return $this->config->isSetFlag(
            'btob/website_configuration/company_active',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function selectedCompanyId(): int
    {
        return interface_exists(CompanyContextInterface::class)
            ? (int)$this->objects->get(CompanyContextInterface::class)->getCompanyId()
            : 0;
    }

    /** @return array{status: mixed}|null */
    public function membership(int $customerId, int $companyId): ?array
    {
        $assignment = $this->objects->create(CompanyCustomers::class)
            ->addFilter('customer_id', $customerId)
            ->addFilter('company_id', $companyId)
            ->getFirstItem();
        return (int)$assignment->getData('customer_id') === $customerId
            && (int)$assignment->getData('company_id') === $companyId
            ? ['status' => $assignment->getData('status')]
            : null;
    }

    public function company(int $companyId): ?object
    {
        try {
            return $this->objects->get(CompanyRepositoryInterface::class)->get($companyId);
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    public function roles(int $customerId, int $companyId): array
    {
        if (!method_exists(UserRoleManagement::class, 'getRolesForCompanyUser')) {
            return [];
        }
        try {
            $management = $this->objects->get(UserRoleManagement::class);
            return $management->getRolesForCompanyUser($customerId, $companyId) ?: [];
        } catch (NoSuchEntityException) {
            return [];
        }
    }
}
