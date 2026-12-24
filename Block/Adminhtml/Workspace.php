<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Block\Adminhtml;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Model\CatalogAttributes;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Backend\Block\Template;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;

class Workspace extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly CatalogAttributes $catalog,
        private readonly CustomerFacts $customers,
        private readonly OrderConfig $orders,
        private readonly RuleRepository $rules,
        private readonly CollectionFactory $groups,
        private readonly AuthorizationInterface $authorization,
        private readonly Policy $policy,
        private readonly ScopeConfigInterface $config,
        private readonly TimezoneInterface $timezone,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function settings(): string
    {
        $stores = $groups = $methods = [];
        foreach ($this->_storeManager->getStores() as $store) {
            $id = (int)$store->getId();
            $stores[] = [
                'id' => $id, 'name' => $store->getName(), 'code' => $store->getCode(),
                'website' => (int)$store->getWebsiteId(), 'websiteName' => $store->getWebsite()->getName(),
                'enabled' => $this->policy->enabled($id),
                'timezone' => $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $id),
                'currency' => $store->getBaseCurrencyCode(),
            ];
            foreach (['shipping' => 'carriers', 'payment' => 'payment'] as $type => $path) {
                foreach ((array)$this->config->getValue($path, ScopeInterface::SCOPE_STORE, $id) as $code => $data) {
                    if (!empty($data['active'])) {
                        $key = $type === 'shipping' ? $code . '_*' : $code;
                        $methods[$type][$key] = (string)($data['title'] ?? $code);
                    }
                }
            }
        }
        foreach ($this->groups->create() as $group) {
            $groups[] = ['id' => (int)$group->getId(), 'name' => $group->getCode()];
        }
        $settings = [
            'target' => (string)$this->getRequest()->getParam('target', ''),
            'entity' => (int)$this->getRequest()->getParam('entity', 0),
            'url' => $this->getUrl('kramkitrestrictions/rule/manage'),
            'canDelete' => $this->authorization->isAllowed('KramKit_ShippingPaymentRestrictions::delete'),
            'rules' => $this->rules->all(), 'stores' => $stores, 'groups' => $groups, 'methods' => $methods,
            'fields' => array_map(static fn($label) => (string)__($label), RuleValidator::FIELDS),
            'numeric' => RuleValidator::NUMERIC, 'attributes' => $this->catalog->labels() + $this->customers->labels(),
            'itemFields' => array_keys(RuleValidator::ITEMS), 'paymentOnly' => RuleValidator::PAYMENT_ONLY,
            'statuses' => $this->orders->getStatuses(),
        ];
        return json_encode(['KramKit_ShippingPaymentRestrictions/js/workspace' => $settings], JSON_THROW_ON_ERROR);
    }
}
