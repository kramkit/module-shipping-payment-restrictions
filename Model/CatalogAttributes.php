<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as Attributes;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Option\CollectionFactory as Options;
use Magento\Framework\Exception\LocalizedException;

/** Load only attributes the merchant has made available to promotion rules. */
class CatalogAttributes implements RequestStateInterface
{
    private ?array $attributes = null;
    private array $values = [];

    public function __construct(
        private readonly Attributes $attributesFactory,
        private readonly Products $products,
        private readonly Options $optionsFactory
    ) {
    }

    public function labels(): array
    {
        $labels = [];
        foreach ($this->attributes() as $key => $attribute) {
            $labels[$key] = (string)__(
                'Product attribute: %1 (%2)',
                $attribute->getFrontendLabel(),
                $attribute->getAttributeCode()
            );
        }
        return $labels;
    }

    public function options(string $key): array
    {
        $attribute = $this->attributes()[$key] ?? null;
        if (!$attribute) {
            throw new LocalizedException(__('Choose an attribute enabled for promotion rules.'));
        }
        if ($attribute->getFrontendInput() === 'boolean') {
            return [['value' => '1', 'label' => (string)__('Yes')], ['value' => '0', 'label' => (string)__('No')]];
        }
        if (!in_array($attribute->getFrontendInput(), ['select', 'multiselect'], true)) {
            return [];
        }
        $items = $this->optionsFactory->create()->setAttributeFilter($attribute->getId())
            ->setStoreFilter(0)->setPositionOrder()->setPageSize(500);
        $options = [];
        foreach ($items as $option) {
            $options[] = ['value' => (string)$option->getId(), 'label' => (string)$option->getValue()];
        }
        return $options;
    }

    public function values(int $store, array $ids, array $fields): array
    {
        $facts = [];
        foreach ($this->valuesByProduct($store, $ids, $fields) as $row) {
            foreach ($row as $field => $values) {
                $facts[$field] = array_merge($facts[$field] ?? [], $values);
            }
        }
        return $facts;
    }

    public function valuesByProduct(int $store, array $ids, array $fields): array
    {
        $attributes = array_intersect_key($this->attributes(), $fields);
        if (!$ids || !$attributes) {
            return [];
        }
        sort($ids);
        ksort($attributes);
        $key = $store . ':' . implode(',', $ids) . ':' . implode(',', array_keys($attributes));
        if (isset($this->values[$key])) {
            return $this->values[$key];
        }
        $codes = array_map(static fn($a) => $a->getAttributeCode(), $attributes);
        $items = $this->products->create()->setStoreId($store)->addIdFilter($ids)
            ->addAttributeToSelect(array_values($codes));
        $facts = [];
        foreach ($items as $item) {
            foreach ($attributes as $field => $attribute) {
                $value = $item->getData($codes[$field]);
                if (is_bool($value)) {
                    $value = (int)$value;
                }
                if (!is_scalar($value) || trim((string)$value) === '') {
                    continue;
                }
                $facts[(int)$item->getId()][$field] = $attribute->getFrontendInput() === 'multiselect'
                    ? array_map('trim', explode(',', (string)$value)) : [trim((string)$value)];
            }
        }
        return $this->values[$key] = $facts;
    }

    private function attributes(): array
    {
        if ($this->attributes === null) {
            $this->attributes = [];
            $list = $this->attributesFactory->create()
                ->addFieldToFilter('is_used_for_promo_rules', 1);
            foreach ($list as $attribute) {
                if (
                    $attribute->isAllowedForRuleCondition()
                    || in_array($attribute->getFrontendInput(), ['select', 'multiselect', 'boolean'], true)
                ) {
                    $this->attributes['attribute:' . $attribute->getAttributeCode()] = $attribute;
                }
            }
        }
        return $this->attributes;
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->attributes = null;
        $this->values = [];
    }
}
