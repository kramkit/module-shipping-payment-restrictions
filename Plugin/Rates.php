<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total\Shipping;

class Rates
{
    private array $pricing = [];

    public function __construct(private readonly Policy $policy)
    {
    }

    /** A restriction must never change the amount the totals collector bills for the selected rate. */
    public function aroundCollect(
        Shipping $subject,
        callable $proceed,
        Quote $quote,
        ShippingAssignmentInterface $assignment,
        Address\Total $total
    ) {
        $address = $assignment->getShipping()->getAddress();
        $id = spl_object_id($address);
        $this->pricing[$id] = ($this->pricing[$id] ?? 0) + 1;
        try {
            return $proceed($quote, $assignment, $total);
        } finally {
            if (--$this->pricing[$id] === 0) {
                unset($this->pricing[$id]);
            }
        }
    }

    public function afterGetAllShippingRates(Address $subject, array $result): array
    {
        return isset($this->pricing[spl_object_id($subject)]) ? $result : $this->filter($subject, $result);
    }

    public function afterGetGroupedAllShippingRates(Address $subject, array $result): array
    {
        if (!$result || !$subject->getQuote()) {
            return $result;
        }
        $rates = array_merge(...array_values($result));
        $quote = $subject->getQuote();
        $store = (int)$quote->getStoreId();
        $blocked = $this->policy->blocked($quote, 'shipping', $this->codes($rates), $subject);
        if (!$blocked) {
            return $result;
        }
        $groups = $shown = [];
        $available = false;
        $first = null;
        foreach ($rates as $rate) {
            $carrier = $rate->getCarrier();
            $rule = $blocked[$rate->getCode()] ?? null;
            if ($rule === null) {
                $available = $available || !$rate->getErrorMessage();
                $groups[$carrier][] = $rate;
                continue;
            }
            $first ??= $rate;
            if (($rule['display'] ?? '') !== 'unavailable' || (!empty($rule['once']) && isset($shown[$carrier]))) {
                continue;
            }
            $shown[$carrier] = true;
            $message = $this->policy->message($rule, $store) ?: (string)__('This delivery service is unavailable.');
            $groups[$carrier][] = $this->error($rate, $message);
        }
        if (!$available && $first) {
            $message = $this->policy->noDelivery($store);
            if ($message !== '') {
                $error = $this->error($first, $message);
                $error->setCarrierTitle((string)__('Delivery'))->setMethodTitle('');
                return [$first->getCarrier() => [$error]];
            }
        }
        return $groups;
    }

    /** Never mutate a stored or billable rate. Magento maps an error to available=false. */
    private function error(Address\Rate $rate, string $message): Address\Rate
    {
        $copy = clone $rate;
        $copy->setErrorMessage($message)->setPrice(0);
        return $copy;
    }

    public function afterGetShippingRateByCode(Address $subject, $result)
    {
        if ($subject->getQuote()?->getIsMultiShipping()) {
            return $result;
        }
        return $result && !$this->filter($subject, [$result]) ? false : $result;
    }

    private function codes(array $rates): array
    {
        return array_map(static fn($rate) => (string)$rate->getCode(), $rates);
    }

    private function filter(Address $address, array $rates): array
    {
        $quote = $address->getQuote();
        if (!$rates || !$quote) {
            return $rates;
        }
        $blocked = $this->policy->blocked($quote, 'shipping', $this->codes($rates), $address);
        return !$blocked ? $rates : array_values(array_filter(
            $rates,
            static fn($rate) => !isset($blocked[$rate->getCode()])
        ));
    }
}
