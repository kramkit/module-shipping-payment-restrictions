<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Item as AddressItem;
use Magento\Quote\Model\Quote\Item\AbstractItem;

/** Use the quote being priced, including unsaved addresses. Never recollect totals here. */
class QuoteFacts implements RequestStateInterface
{
    private const LINE_FIELDS = [
        'sku', 'product_type', 'attribute_set', 'category', 'product_id', 'line_qty', 'line_price',
        'line_total', 'line_weight', 'line_discount', 'tax_class', 'catalog_rule',
    ];

    private array $categories = [];
    private array $catalogRules = [];

    public function __construct(
        private readonly TimezoneInterface $timezone,
        private readonly CatalogAttributes $catalog,
        private readonly ResourceConnection $resource,
        private readonly StockFacts $stock
    ) {
    }

    public function build(
        Quote $quote,
        Address $address,
        array $fields,
        ?string $shipping = null
    ): array {
        $store = (int)$quote->getStoreId();
        $virtual = $address->getAddressType() === Address::TYPE_BILLING;
        $subtotal = $address->getBaseSubtotal();
        $discounted = $subtotal === null ? null : $address->getBaseSubtotalWithDiscount();
        if ($subtotal === null && !$quote->getIsMultiShipping()) {
            $subtotal = $quote->getBaseSubtotal();
            $discounted = $quote->getBaseSubtotalWithDiscount() ?? $subtotal;
        }
        $facts = [
            'store_id' => $store,
            'now' => $this->timezone->scopeDate($store, null, true)->format('Y-m-d H:i'),
            'customer_group' => (string)$quote->getCustomerGroupId(),
            'currency' => $quote->getQuoteCurrencyCode(),
            'base_currency' => $quote->getBaseCurrencyCode(),
            'country' => $address->getCountryId(),
            'city' => $address->getCity(),
            'postcode' => $address->getPostcode(),
            'shipping' => $virtual ? '' : ($shipping ?? $address->getShippingMethod()),
            'subtotal' => $subtotal,
            'discounted' => $discounted,
            'weight' => $virtual ? 0 : $address->getWeight(),
            'virtual' => $virtual ? 'yes' : 'no',
            'coupon' => $quote->getCouponCode(),
        ];
        if (isset($fields['region'])) {
            $facts['region'] = [$address->getRegionCode(), $address->getRegion(), $address->getRegionId()];
        }
        if (isset($fields['billing_country'])) {
            $facts['billing_country'] = $quote->getBillingAddress()->getCountryId();
        }
        $custom = array_filter(
            $fields,
            static fn($key) => str_starts_with((string)$key, 'attribute:'),
            ARRAY_FILTER_USE_KEY
        );
        $lineFields = array_intersect_key($fields, array_fill_keys(self::LINE_FIELDS, true));
        $stock = isset($fields['backorder']) || isset($fields['backorder_qty']);
        $rows = isset($fields['_items']);
        if ($lineFields || $custom || $stock || $rows || isset($fields['qty']) || isset($fields['line_count'])) {
            $facts += $this->itemFacts($quote, $address, $lineFields, $custom, $rows, $stock);
        }
        return $facts;
    }

    private function itemFacts(
        Quote $quote,
        Address $address,
        array $fields,
        array $custom,
        bool $includeRows,
        bool $checkStock
    ): array {
        $items = $quote->getIsMultiShipping() ? $address->getAllItems() : $quote->getAllItems();
        $store = (int)$quote->getStoreId();
        $ids = array_unique(array_filter(array_map(static fn($item) => (int)$item->getProductId(), $items)));
        $attributes = $custom ? $this->catalog->valuesByProduct($store, $ids, $custom) : [];
        $categories = isset($fields['category']) ? $this->categoryIdsByProduct($ids) : [];
        $promotions = isset($fields['catalog_rule']) ? $this->catalogRules($quote, $ids) : [];
        $backorders = $checkStock ? $this->backorderQuantities($quote, $address, $items) : [];
        $facts = ['qty' => 0.0, 'line_count' => 0];
        if (isset($fields['category'])) {
            $facts['category'] = [];
        }
        $rows = [];
        $scopedBackorders = [];
        $children = [];
        foreach ($items as $item) {
            $key = spl_object_id($item);
            $isChild = (bool)($item->getParentItem() || $item->getParentItemId());
            if (!$isChild) {
                $facts['qty'] += (float)$item->getQty();
                $facts['line_count']++;
            }
            $id = (int)$item->getProductId();
            $row = $this->rowFacts($item, $fields) + ($attributes[$id] ?? []);
            if (isset($fields['category'])) {
                $row['category'] = $categories[$id] ?? [];
            }
            if (isset($fields['catalog_rule'])) {
                $row['catalog_rule'] = $promotions[$id] ?? [];
            }
            foreach ($row as $field => $value) {
                foreach ((array)$value as $entry) {
                    $facts[$field][] = $entry;
                }
            }
            if ($checkStock) {
                $scopedBackorders[$key] = $backorders[$key] ?? null;
            }
            if ($includeRows) {
                $row['_line'] = $this->lineKey($item);
                $row['_child'] = $isChild;
                $rows[$key] = $row;
                if ($checkStock && $isChild) {
                    $children[$row['_line']][] = $scopedBackorders[$key];
                }
            }
        }
        // Keep catalog attributes and categories tied to individual products in grouped conditions.
        if ($includeRows) {
            $facts['items'] = [];
            foreach ($rows as $key => $row) {
                if ($checkStock) {
                    $parts = $row['_child'] ? [] : ($children[$row['_line']] ?? []);
                    $row += $this->backorderFacts([$scopedBackorders[$key], ...$parts]);
                }
                $facts['items'][] = $row;
            }
        }
        return $facts + ($checkStock ? $this->backorderFacts($scopedBackorders) : []);
    }

    private function lineKey(AbstractItem $item): string
    {
        $line = $item->getParentItem() ?: $item;
        $id = $item->getParentItemId() ?: $line->getId();
        return $id ? 'item:' . $id : 'object:' . spl_object_id($line);
    }

    private function rowFacts(AbstractItem $item, array $fields): array
    {
        $source = $this->quoteItem($item);
        $product = $item->getData('product') ?: $source->getData('product');
        $parent = $item->getParentItem();
        $parentSource = $parent ? $this->quoteItem($parent) : null;
        $parentType = $parentSource?->getData('product_type') ?? $parentSource?->getData('product')?->getTypeId();
        $priced = $parentType === 'configurable' ? $parent : $item;
        $row = [];
        foreach (array_keys($fields) as $field) {
            $value = match ($field) {
                'sku' => array_values(array_unique(array_filter(
                    [$item->getSku(), $product?->getSku(), $product?->getData('sku')],
                    static fn($sku) => $sku !== null && $sku !== ''
                ))),
                'product_type' => $item->getProductType() ?: $source->getProductType(),
                'attribute_set' => $product?->getAttributeSetId(),
                'product_id' => (int)$item->getProductId() ?: null,
                'line_qty' => $item->getTotalQty(),
                'line_price' => $priced->getBasePrice() ?? $priced->getBaseCalculationPriceOriginal(),
                'line_total' => $priced->getBaseRowTotal(),
                'line_weight' => $item->getWeight(),
                'line_discount' => $priced->getBaseDiscountAmount(),
                'tax_class' => $product?->getTaxClassId(),
                'category', 'catalog_rule' => null,
            };
            if ($value !== null) {
                $row[$field] = $value;
            }
        }
        return $row;
    }

    private function quoteItem(AbstractItem $item): AbstractItem
    {
        return $item instanceof AddressItem ? ($item->getQuoteItem() ?: $item) : $item;
    }

    private function backorderQuantities(Quote $quote, Address $address, array $items): array
    {
        $stockItems = $items;
        if ($quote->getIsMultiShipping() && $items && reset($items) instanceof AddressItem) {
            $stockItems = [];
            $addresses = $quote->getAllAddresses();
            if (!in_array($address, $addresses, true)) {
                $addresses[] = $address;
            }
            foreach ($addresses as $context) {
                foreach ($context === $address ? $items : $context->getAllItems() as $item) {
                    if ($item instanceof AddressItem) {
                        $stockItems[] = $item;
                    }
                }
            }
        }
        $rows = [];
        foreach ($stockItems as $item) {
            $source = $this->quoteItem($item);
            $product = $item->getData('product') ?: ($source->getData('product') ?: null);
            $rows[spl_object_id($item)] = [
                'sku' => (string)$product?->getData('sku'),
                'type' => (string)$product?->getTypeId(),
                'qty' => (float)$item->getTotalQty(),
            ];
        }
        return $this->stock->backorders((int)$quote->getStoreId(), $rows);
    }

    private function backorderFacts(array $quantities): array
    {
        $total = round(array_sum($quantities), 4);
        if (in_array(null, $quantities, true)) {
            return $total > 0 ? ['backorder' => 'yes'] : [];
        }
        return ['backorder' => $total > 0 ? 'yes' : 'no', 'backorder_qty' => $total];
    }

    /** Indexed catalog membership is distinct from a cart discount recorded on the quote. */
    private function catalogRules(Quote $quote, array $ids): array
    {
        $website = (int)$quote->getStore()->getWebsiteId();
        $group = (int)$quote->getCustomerGroupId();
        $now = (int)$this->timezone->scopeTimeStamp((int)$quote->getStoreId());
        $key = implode(':', [$website, $group, $now]);
        $this->catalogRules[$key] ??= [];
        $missing = array_diff($ids, array_keys($this->catalogRules[$key]));
        if ($missing) {
            $db = $this->resource->getConnection();
            $select = $db->select()->from(
                $this->resource->getTableName('catalogrule_product'),
                ['product_id', 'rule_id']
            )->where('product_id IN (?)', $missing)
                ->where('website_id = ?', $website)
                ->where('customer_group_id = ?', $group)
                ->where('(from_time = 0 OR from_time < ?)', $now)
                ->where('(to_time = 0 OR to_time > ?)', $now);
            $this->catalogRules[$key] += array_fill_keys($missing, []);
            foreach ($db->fetchAll($select) as $row) {
                $this->catalogRules[$key][$row['product_id']][] = $row['rule_id'];
            }
        }
        return $this->catalogRules[$key];
    }

    private function categoryIdsByProduct(array $ids): array
    {
        $missing = array_diff($ids, array_keys($this->categories));
        if ($missing) {
            $db = $this->resource->getConnection();
            $select = $db->select()->from(
                $this->resource->getTableName('catalog_category_product'),
                ['product_id', 'category_id']
            )->where('product_id IN (?)', $missing);
            $this->categories += array_fill_keys($missing, []);
            foreach ($db->fetchAll($select) as $row) {
                $this->categories[$row['product_id']][] = $row['category_id'];
            }
        }
        return array_intersect_key($this->categories, array_flip($ids));
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->categories = [];
        $this->catalogRules = [];
    }
}
