<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Api\PaymentMethodListInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Shipping\Model\Config as ShippingConfig;

class ShopperNotices
{
    public function __construct(
        private readonly Policy $policy,
        private readonly PaymentMethodListInterface $paymentMethods,
        private readonly ShippingConfig $shippingConfig
    ) {
    }

    public function hasRateErrors(Quote $quote): bool
    {
        return $this->policy->hasRateErrors($quote) && !$quote->isVirtual();
    }

    /** Null means the cart has no active shopper notice rules. */
    public function getMessages(
        Quote $quote,
        array $estimate = [],
        bool $includeUnavailable = false
    ): ?array {
        if (
            !$quote->getId() || !$quote->getIsActive() || !$quote->hasItems()
            || !$this->policy->hasNotices($quote, $includeUnavailable)
        ) {
            return null;
        }

        $billing = $quote->getBillingAddress();
        $shipping = $quote->getShippingAddress();
        $multiShipping = $quote->getIsMultiShipping();
        $billingLocation = $multiShipping ? [] : $this->location($estimate['billing'] ?? null);
        $shippingLocation = $multiShipping || $quote->isVirtual()
            ? []
            : $this->location($estimate['shipping'] ?? null);
        $originalBilling = $billingLocation ? $billing->getData() : null;
        $originalShipping = $shippingLocation ? $shipping->getData() : null;
        $method = $estimate['method'] ?? null;
        $method = is_string($method) && preg_match('/^[a-z0-9_-]{0,128}$/iD', $method) ? $method : null;

        try {
            $useStoredRates = true;
            foreach ($shippingLocation as $field => $value) {
                if ((string)$shipping->getData($field) !== (string)$value) {
                    $useStoredRates = false;
                    break;
                }
            }
            $billing->addData($billingLocation);
            $shipping->addData($shippingLocation);

            $storeId = (int)$quote->getStoreId();
            $blocked = $this->policy->blocked(
                $quote,
                'payment',
                $this->paymentCodes($quote, $storeId),
                null,
                $multiShipping ? null : $method
            );
            $messages = $this->messages($blocked, $storeId, 'payment');
            if (!$quote->isVirtual()) {
                $addresses = $multiShipping ? $quote->getAllShippingAddresses() : [$shipping];
                foreach ($addresses as $address) {
                    $carriers = $this->shippingCarriers($address, $storeId, $useStoredRates);
                    $blocked = $this->policy->blocked(
                        $quote,
                        'shipping',
                        array_keys($carriers),
                        $address
                    );
                    if ($includeUnavailable && $blocked && count($blocked) === count($carriers)) {
                        $fallback = $this->policy->noDelivery($storeId);
                        if ($fallback !== '') {
                            $messages[] = $fallback;
                            continue;
                        }
                    }
                    $delivery = $this->messages($blocked, $storeId, 'shipping', $carriers, $includeUnavailable);
                    array_push($messages, ...$delivery);
                }
            }

            return array_values(array_unique($messages));
        } finally {
            if ($originalBilling !== null) {
                $billing->setData($originalBilling);
            }
            if ($originalShipping !== null) {
                $shipping->setData($originalShipping);
            }
        }
    }

    private function paymentCodes(Quote $quote, int $storeId): array
    {
        $codes = [];
        foreach ($this->paymentMethods->getActiveList($storeId) as $method) {
            $code = (string)$method->getCode();
            if ($code !== 'free' || (float)$quote->getGrandTotal() <= 0) {
                $codes[] = $code;
            }
        }
        return array_unique($codes);
    }

    private function shippingCarriers(Address $address, int $storeId, bool $useStoredRates): array
    {
        $codes = [];
        if ($useStoredRates && $address->getId()) {
            foreach ($address->getShippingRatesCollection() as $rate) {
                if (!$rate->isDeleted() && $rate->getMethod() && !$rate->getErrorMessage()) {
                    $codes[(string)$rate->getCode()] = (string)$rate->getCarrier();
                }
            }
        }
        if ($codes) {
            return $codes;
        }

        // Uncommitted estimates have no saved rates. Use carrier metadata without collecting rates again.
        $country = $address->getCountryId();
        foreach ($this->shippingConfig->getActiveCarriers($storeId) as $code => $carrier) {
            try {
                $countries = explode(',', (string)$carrier->getConfigData('specificcountry'));
                if ($country && $carrier->getConfigData('sallowspecific') && !in_array($country, $countries, true)) {
                    continue;
                }
                $methods = $carrier->getAllowedMethods();
            } catch (LocalizedException) {
                continue;
            }
            foreach (array_keys((array)$methods) as $method) {
                $codes[$code . '_' . $method] = $code;
            }
        }
        return $codes;
    }

    private function location(mixed $input): array
    {
        if (
            !is_array($input) || !is_string($input['country_id'] ?? null)
            || !preg_match('/^[A-Z]{2}$/D', $input['country_id'])
        ) {
            return [];
        }

        $location = ['country_id' => $input['country_id']];
        foreach (['region', 'region_code', 'city', 'postcode'] as $field) {
            $value = $input[$field] ?? '';
            $location[$field] = is_string($value) && mb_check_encoding($value, 'UTF-8')
                ? mb_substr(trim($value), 0, 255, 'UTF-8')
                : '';
        }
        $regionId = $input['region_id'] ?? '';
        $location['region_id'] = is_string($regionId) && preg_match('/^[0-9]{1,9}$/D', $regionId)
            ? (int)$regionId
            : null;
        return $location;
    }

    private function messages(
        array $rules,
        int $storeId,
        string $type,
        array $carriers = [],
        bool $includeUnavailable = false
    ): array {
        $messages = $shown = [];
        foreach ($rules as $code => $rule) {
            $display = $rule['display'] ?? '';
            if ($display !== 'notice' && !($includeUnavailable && $display === 'unavailable')) {
                continue;
            }
            if (!empty($rule['once']) && isset($carriers[$code])) {
                if (isset($shown[$carriers[$code]])) {
                    continue;
                }
                $shown[$carriers[$code]] = true;
            }
            $message = $this->policy->message($rule, $storeId);
            $messages[] = $message !== '' ? $message : (string)($type === 'payment'
                ? __('Some payment options are unavailable for this cart.')
                : __('Some delivery options are unavailable for this cart.'));
        }
        return $messages;
    }
}
