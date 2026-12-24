<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\ResourceModel\Attribute\CollectionFactory as Attributes;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

class CustomerFacts implements RequestStateInterface
{
    public const FIELDS = [
        'logged_in' => 'Signed in',
        'customer_id' => 'Customer ID',
        'customer_website' => 'Customer account website ID',
        'account_days' => 'Days since account registration',
        'registered' => 'Account registration date (YYYY-MM-DD)',
        'age' => 'Customer age in years',
        'gender' => 'Customer gender option ID',
        'email_domain' => 'Checkout email domain',
        'company' => 'Billing company',
        'company_id' => 'Customer company ID',
        'company_status' => 'Company account status',
        'company_user_status' => 'Company user status',
        'company_admin' => 'Company administrator',
        'company_role_id' => 'Company role ID',
        'completed_orders' => 'Completed order count',
        'completed_sales' => 'Completed order total in base currency',
        'last_order_days' => 'Days since latest order',
        'order_count' => 'Order count',
        'order_sales' => 'Order total in base currency',
    ];

    public const NUMERIC = [
        'customer_id', 'customer_website', 'account_days', 'age', 'company_id', 'completed_orders',
        'completed_sales', 'last_order_days', 'order_count', 'order_sales',
    ];

    private const COMPANY_FIELDS = [
        'company_id', 'company_status', 'company_user_status', 'company_admin', 'company_role_id',
    ];
    private const PROFILE_FIELDS = [
        'customer_website', 'account_days', 'registered', 'age', 'gender', ...self::COMPANY_FIELDS,
    ];
    private const HISTORY_FIELDS = [
        'completed_orders', 'completed_sales', 'last_order_days', 'order_count', 'order_sales',
    ];
    private const ATTRIBUTE_INPUTS = ['select', 'multiselect', 'boolean'];
    private const SECONDS_PER_DAY = 86400;

    private array $attributes = [];
    private array $profiles = [];
    private array $companyMemberships = [];
    private array $companyAccounts = [];
    private array $companyRoles = [];
    private array $aggregates = [];
    private ?int $timestamp = null;

    public function __construct(
        private readonly Attributes $attributesFactory,
        private readonly CustomerRepositoryInterface $customers,
        private readonly UserContextInterface $userContext,
        private readonly ResourceConnection $resource,
        private readonly DateTime $dateTime,
        private readonly ?CompanyServiceFactory $companyServices = null
    ) {
    }

    public function labels(): array
    {
        $labels = [];
        foreach ($this->attributes() as $key => $attribute) {
            $labels[$key] = (string)__(
                'Customer attribute (%1) %2',
                $attribute->getAttributeCode(),
                $attribute->getFrontendLabel()
            );
        }
        return $labels;
    }

    public function options(string $key): array
    {
        $attribute = $this->attributes()[$key] ?? null;
        if ($attribute === null) {
            throw new LocalizedException(__('Choose a visible customer attribute with selectable options.'));
        }
        if ($attribute->getFrontendInput() === 'boolean') {
            return [['value' => '1', 'label' => (string)__('Yes')], ['value' => '0', 'label' => (string)__('No')]];
        }

        $options = [];
        foreach ($attribute->getSource()->getAllOptions() as $option) {
            $ids = $this->attributeOptions('select', $option['value'] ?? null);
            if ($ids) {
                $options[] = ['value' => $ids[0], 'label' => (string)($option['label'] ?? '')];
            }
            if (count($options) === 500) {
                break;
            }
        }
        return $options;
    }

    /**
     * @param array<string, bool> $fields
     * @param array<string, array{days: int, statuses: string[]}> $windows
     */
    public function build(Quote $quote, array $fields, array $windows = [], bool $adminOrder = false): array
    {
        $facts = [];
        if (isset($fields['email_domain'])) {
            $facts['email_domain'] = $this->emailDomain((string)$quote->getCustomerEmail());
        }
        if (isset($fields['company'])) {
            $facts['company'] = trim((string)$quote->getBillingAddress()->getCompany());
        }
        $accountFields = array_diff_key($fields, ['email_domain' => true, 'company' => true]);
        if (!$accountFields && !$windows) {
            return $facts;
        }

        $customerId = $this->customerId($quote, $adminOrder);
        if (isset($fields['logged_in'])) {
            $facts['logged_in'] = $customerId > 0 ? 'yes' : 'no';
        }
        if ($customerId === 0) {
            return $facts;
        }
        if (isset($fields['customer_id'])) {
            $facts['customer_id'] = $customerId;
        }

        $profileFields = array_intersect_key($fields, array_fill_keys(self::PROFILE_FIELDS, true));
        $attributeFields = array_filter(
            $fields,
            static fn($field) => str_starts_with((string)$field, 'customer:'),
            ARRAY_FILTER_USE_KEY
        );
        $historyFields = array_intersect_key($fields, array_fill_keys(self::HISTORY_FIELDS, true));
        if (!$profileFields && !$attributeFields && !$historyFields && !$windows) {
            return $facts;
        }

        $store = $quote->getStore();
        $websiteId = (int)$store->getWebsiteId();
        if ($profileFields || $attributeFields) {
            $facts += $this->profileFacts(
                (int)$store->getId(),
                $websiteId,
                $customerId,
                $profileFields,
                $attributeFields
            );
        }
        if (($historyFields || $windows) && $websiteId > 0) {
            $currency = (string)($quote->getBaseCurrencyCode() ?: $store->getBaseCurrencyCode());
            $facts += $this->historyFacts($websiteId, $customerId, $currency, $historyFields, $windows);
        }
        return $facts;
    }

    private function customerId(Quote $quote, bool $adminOrder): int
    {
        $id = (int)$quote->getCustomerId();
        if ($id < 1 || $quote->getCustomerIsGuest()) {
            return 0;
        }
        // Native Admin order creation assigns a customer without registering a composite user context.
        $compatible = match ((int)$this->userContext->getUserType()) {
            UserContextInterface::USER_TYPE_CUSTOMER => $id === (int)$this->userContext->getUserId(),
            UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION => true,
            0 => $adminOrder,
            default => false,
        };
        return $compatible ? $id : 0;
    }

    private function emailDomain(string $email): ?string
    {
        $email = trim($email);
        $separator = strrpos($email, '@');
        if (!$separator) {
            return null;
        }
        $domain = substr($email, $separator + 1);
        return preg_match('/\A[\p{L}\p{M}\p{N}.-]+\z/u', $domain) ? mb_strtolower($domain, 'UTF-8') : null;
    }

    private function attributes(int $website = 0): array
    {
        if (!isset($this->attributes[$website])) {
            $list = $this->attributesFactory->create()
                ->setWebsite($website)
                ->addFieldToFilter('main_table.is_user_defined', 1)
                ->addFieldToFilter('additional_table.is_visible', 1)
                ->addFieldToFilter('additional_table.is_system', 0)
                ->addFieldToFilter('main_table.frontend_input', ['in' => self::ATTRIBUTE_INPUTS]);
            $list->getSelect()->where('(scope_table.is_visible IS NULL OR scope_table.is_visible = 1)');
            $attributes = [];
            foreach ($list as $attribute) {
                $attributes['customer:' . $attribute->getAttributeCode()] = $attribute;
            }
            $this->attributes[$website] = $attributes;
        }
        return $this->attributes[$website];
    }

    private function profileFacts(int $store, int $website, int $id, array $fields, array $attributeFields): array
    {
        $attributes = $attributeFields ? array_intersect_key($this->attributes($website), $attributeFields) : [];
        if (!$fields && !$attributes) {
            return [];
        }
        if (!array_key_exists($id, $this->profiles[$website] ?? [])) {
            try {
                $this->profiles[$website][$id] = $this->customers->getById($id);
            } catch (NoSuchEntityException) {
                $this->profiles[$website][$id] = null;
            }
        }
        $customer = $this->profiles[$website][$id];
        if (!$customer) {
            return [];
        }

        $facts = [];
        if (isset($fields['customer_website'])) {
            $facts['customer_website'] = $customer->getWebsiteId();
        }
        if (isset($fields['registered']) || isset($fields['account_days'])) {
            $registered = $this->date($customer->getCreatedAt());
            if ($registered !== null) {
                $facts['registered'] = $registered->format('Y-m-d');
                $facts['account_days'] = $this->daysSince($registered);
            }
        }
        if (isset($fields['age'])) {
            $birthday = $this->date($customer->getDob());
            if ($birthday !== null && $birthday->getTimestamp() <= $this->now()) {
                $facts['age'] = $birthday->diff($birthday->setTimestamp($this->now()))->y;
            }
        }
        if (isset($fields['gender']) && (int)$customer->getGender() > 0) {
            $facts['gender'] = (string)$customer->getGender();
        }
        $companyFields = array_intersect_key($fields, array_fill_keys(self::COMPANY_FIELDS, true));
        if ($companyFields) {
            $extension = $customer->getExtensionAttributes();
            $membership = $extension !== null && method_exists($extension, 'getCompanyAttributes')
                ? $extension->getCompanyAttributes()
                : null;
            $facts += $this->companyFacts(
                $store,
                $website,
                $id,
                $companyFields,
                is_object($membership) ? $membership : null
            );
        }
        $facts = array_intersect_key($facts, $fields);

        foreach ($attributes as $key => $attribute) {
            $value = $customer->getCustomAttribute($attribute->getAttributeCode())?->getValue();
            $options = $this->attributeOptions($attribute->getFrontendInput(), $value);
            if ($options) {
                $facts[$key] = $options;
            }
        }
        return $facts;
    }

    private function companyFacts(int $store, int $website, int $customerId, array $fields, ?object $membership): array
    {
        $companyId = $membership !== null && method_exists($membership, 'getCompanyId')
            ? (int)$membership->getCompanyId()
            : 0;
        if (!$this->companyServices?->isAvailable()) {
            return ['company_id' => $companyId > 0 ? $companyId : null];
        }
        if (!$this->companyServices->isEnabledForStore($store)) {
            return ['company_id' => null];
        }

        $userStatus = $membership !== null && method_exists($membership, 'getStatus') ? $membership->getStatus() : null;
        $activeCompany = (int)$this->userContext->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            ? $this->companyServices->selectedCompanyId()
            : 0;
        if ($activeCompany > 0 && $activeCompany !== $companyId) {
            $key = $website . ':' . $customerId . ':' . $activeCompany;
            if (!array_key_exists($key, $this->companyMemberships)) {
                $this->companyMemberships[$key] = $this->companyServices->membership($customerId, $activeCompany);
            }
            $selected = $this->companyMemberships[$key];
            if ($selected === null) {
                return ['company_id' => null];
            }
            $companyId = $activeCompany;
            $userStatus = $selected['status'];
        }
        if ($companyId < 1) {
            return ['company_id' => null];
        }

        $facts = ['company_id' => $companyId];
        if (isset($fields['company_user_status'])) {
            $facts['company_user_status'] = match ($userStatus) {
                0, '0' => 'inactive',
                1, '1' => 'active',
                default => null,
            };
        }
        $scope = $store . ':' . $website . ':' . $customerId . ':' . $companyId;
        if (isset($fields['company_status']) || isset($fields['company_admin'])) {
            $facts += $this->companyAccounts[$scope] ??= $this->companyAccountFacts($companyId, $customerId);
        }
        if (isset($fields['company_role_id'])) {
            $roles = $this->companyRoles[$scope] ??= $this->companyServices->roles($customerId, $companyId);
            $ids = [];
            foreach ($roles as $role) {
                $roleId = (int)$role->getId();
                if ($roleId > 0 && (int)$role->getCompanyId() === $companyId) {
                    $ids[$roleId] = $roleId;
                }
            }
            $facts['company_role_id'] = array_values($ids);
        }
        return $facts;
    }

    private function companyAccountFacts(int $companyId, int $customerId): array
    {
        $company = $this->companyServices->company($companyId);
        if ($company === null || (int)$company->getId() !== $companyId) {
            return [];
        }
        $adminId = (int)$company->getSuperUserId();
        return [
            'company_status' => match ($company->getStatus()) {
                0, '0' => 'pending',
                1, '1' => 'approved',
                2, '2' => 'rejected',
                3, '3' => 'blocked',
                default => null,
            },
            'company_admin' => $adminId > 0 ? ($adminId === $customerId ? 'yes' : 'no') : null,
        ];
    }

    private function attributeOptions(string $input, mixed $value): array
    {
        if ($input === 'boolean') {
            return in_array($value, [false, true, 0, 1, '0', '1'], true) ? [(string)(int)$value] : [];
        }
        $options = $input === 'multiselect' && is_array($value) ? $value : [];
        if (is_string($value) || is_int($value)) {
            $options = $input === 'multiselect' ? explode(',', (string)$value) : [$value];
        }
        $ids = [];
        foreach ($options as $option) {
            if ((is_string($option) || is_int($option)) && ctype_digit(trim((string)$option))) {
                $ids[] = trim((string)$option);
            }
        }
        return array_values(array_unique($ids));
    }

    private function historyFacts(int $website, int $id, string $currency, array $fields, array $windows): array
    {
        $filters = [];
        if (isset($fields['order_count']) || isset($fields['order_sales']) || isset($fields['last_order_days'])) {
            $filters['lifetime'] = [0, [], null];
        }
        if (isset($fields['completed_orders']) || isset($fields['completed_sales'])) {
            $filters['completed'] = [0, [], Order::STATE_COMPLETE];
        }
        $windowKeys = [];
        foreach ($windows as $key => $window) {
            $days = max(0, (int)$window['days']);
            $statuses = array_values(array_unique($window['statuses']));
            sort($statuses, SORT_STRING);
            $filterKey = $days === 0 && $statuses === [] ? 'lifetime' : $days . ':' . implode(',', $statuses);
            $filters[$filterKey] = [$days, $statuses, null];
            $windowKeys[$key] = $filterKey;
        }

        $totals = $this->orderTotals($website, $id, $currency, $filters);
        $facts = [];
        if (isset($filters['lifetime'])) {
            $facts += $totals['lifetime'];
        }
        if (isset($filters['completed'])) {
            $facts['completed_orders'] = $totals['completed']['order_count'];
            $facts['completed_sales'] = $totals['completed']['order_sales'];
        }
        $facts = array_intersect_key($facts, $fields);
        if ($windowKeys) {
            foreach ($windowKeys as $key => $filterKey) {
                $facts['history'][$key] = [
                    'order_count' => $totals[$filterKey]['order_count'],
                    'order_sales' => $totals[$filterKey]['order_sales'],
                ];
            }
        }
        return $facts;
    }

    private function orderTotals(int $website, int $id, string $currency, array $filters): array
    {
        $cacheKey = $website . ':' . $id . ':' . $currency;
        $cache = $this->aggregates[$cacheKey] ?? [];
        // Use conditional aggregates so each batch scans the customer's orders once.
        foreach (array_chunk(array_diff_key($filters, $cache), 100, true) as $batch) {
            $db = $this->resource->getConnection();
            $columns = $this->orderColumns($db, $currency, $batch);
            $select = $db->select()->from(['orders' => $this->resource->getTableName('sales_order')], $columns)
                ->joinInner(
                    ['stores' => $this->resource->getTableName('store')],
                    'stores.store_id = orders.store_id',
                    []
                )
                ->where('orders.customer_id = ?', $id)
                ->where('stores.website_id = ?', $website)
                ->where('(orders.customer_is_guest = 0 OR orders.customer_is_guest IS NULL)');
            $row = $db->fetchRow($select);
            $index = 0;
            foreach (array_keys($batch) as $key) {
                $cache[$key] = [
                    'order_count' => (int)($row['count_' . $index] ?? 0),
                    'order_sales' => (float)($row['sales_' . $index] ?? 0),
                ];
                if ($key === 'lifetime') {
                    $latest = $this->date($row['last_order'] ?? null);
                    $cache[$key]['last_order_days'] = $latest === null ? null : $this->daysSince($latest);
                }
                ++$index;
            }
        }
        return $this->aggregates[$cacheKey] = $cache;
    }

    private function orderColumns(AdapterInterface $db, string $currency, array $filters): array
    {
        $currencyMatch = $currency === '' ? '0 = 1' : $db->quoteInto('orders.base_currency_code = ?', $currency);
        $columns = [];
        $index = 0;
        foreach ($filters as $key => [$days, $statuses, $state]) {
            $predicate = [];
            if ($days > 0) {
                $cutoff = gmdate('Y-m-d H:i:s', $this->now() - $days * self::SECONDS_PER_DAY);
                $predicate[] = $db->quoteInto('orders.created_at >= ?', $cutoff);
            }
            if ($statuses) {
                $predicate[] = $db->quoteInto('orders.status IN (?)', $statuses);
            }
            if ($state !== null) {
                $predicate[] = $db->quoteInto('orders.state = ?', $state);
            }
            $match = $predicate ? implode(' AND ', $predicate) : '1 = 1';
            $columns['count_' . $index] = new Expression("COUNT(CASE WHEN $match THEN 1 END)");
            $columns['sales_' . $index] = new Expression(
                "SUM(CASE WHEN $match AND $currencyMatch THEN orders.base_grand_total ELSE 0 END)"
            );
            if ($key === 'lifetime') {
                $columns['last_order'] = new Expression('MAX(orders.created_at)');
            }
            ++$index;
        }
        return $columns;
    }

    private function now(): int
    {
        return $this->timestamp ??= $this->dateTime->gmtTimestamp();
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $format = strlen($value) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format($format) === $value && (int)$date->format('Y') > 0 ? $date : null;
    }

    private function daysSince(DateTimeImmutable $date): int
    {
        return intdiv(max(0, $this->now() - $date->getTimestamp()), self::SECONDS_PER_DAY);
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->attributes = [];
        $this->profiles = [];
        $this->companyMemberships = $this->companyAccounts = $this->companyRoles = [];
        $this->aggregates = [];
        $this->timestamp = null;
    }
}
