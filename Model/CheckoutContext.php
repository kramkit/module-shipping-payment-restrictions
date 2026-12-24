<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;

class CheckoutContext
{
    public function __construct(
        private readonly QuoteFacts $quoteFacts,
        private readonly CustomerFacts $customers,
        private readonly SourceForecast $sources,
        private readonly State $state
    ) {
    }

    public function channel(): string
    {
        try {
            return $this->state->getAreaCode() === Area::AREA_ADMINHTML ? 'admin' : 'storefront';
        } catch (LocalizedException) {
            return 'storefront';
        }
    }

    public function build(Quote $quote, Address $address, array $fields, array $windows, ?string $shipping): array
    {
        $facts = $this->quoteFacts->build($quote, $address, $fields, $shipping);
        $facts['channel'] = $this->channel();
        $facts['website_id'] = (int)$quote->getStore()->getWebsiteId();
        $facts['street'] = (array)$address->getStreet();
        $facts['shipping_cost'] = $address->getBaseShippingAmount();
        $facts['grand_total'] = $address->getBaseGrandTotal()
            ?? ($quote->getIsMultiShipping() ? null : $quote->getBaseGrandTotal());
        $discount = $address->getBaseDiscountAmount();
        $facts['discount'] = $discount !== null ? abs((float)$discount) : null;
        $tax = $address->getBaseTaxAmount();
        $itemTax = $tax !== null ? (float)$tax - (float)$address->getBaseShippingTaxAmount() : null;
        $facts['taxed'] = $address->getBaseSubtotalTotalInclTax() ?? $address->getBaseSubtotalInclTax();
        if (
            $facts['taxed'] === null && $itemTax !== null
            && $facts['subtotal'] !== null && $facts['discounted'] !== null
            && (float)$facts['subtotal'] === (float)$facts['discounted']
        ) {
            $facts['taxed'] = (float)$facts['subtotal'] + $itemTax;
        }
        $facts['taxed_discounted'] = $itemTax !== null && $facts['discounted'] !== null
            ? (float)$facts['discounted'] + $itemTax + (float)$address->getBaseDiscountTaxCompensationAmount()
            : null;
        if (isset($fields['billing_region']) || isset($fields['billing_postcode']) || isset($fields['billing_city'])) {
            $billing = $quote->getBillingAddress();
            $facts['billing_region'] = [$billing->getRegionCode(), $billing->getRegion(), $billing->getRegionId()];
            $facts['billing_postcode'] = $billing->getPostcode();
            $facts['billing_city'] = $billing->getCity();
        }
        if (isset($fields['source'])) {
            $facts['source'] = $this->sources->codes($quote, $address);
        }
        if (isset($fields['sales_rule'])) {
            $ids = (array)$address->getAppliedRuleIds();
            if (!$quote->getIsMultiShipping()) {
                $ids = array_merge($ids, (array)$quote->getAppliedRuleIds());
            }
            foreach ($quote->getIsMultiShipping() ? $address->getAllItems() : $quote->getAllItems() as $item) {
                $ids = array_merge($ids, (array)$item->getAppliedRuleIds());
            }
            $facts['sales_rule'] = array_values(array_unique(array_filter(explode(',', implode(',', $ids)))));
        }
        $requested = array_filter($fields, static fn($key) =>
            isset(CustomerFacts::FIELDS[$key]) || str_starts_with($key, 'customer:'), ARRAY_FILTER_USE_KEY);
        if ($requested || $windows) {
            $facts += $this->customers->build($quote, $requested, $windows, $facts['channel'] === 'admin');
        }
        return $facts;
    }
}
