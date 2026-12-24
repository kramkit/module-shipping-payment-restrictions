<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;

class Payments
{
    public function __construct(private readonly Policy $policy)
    {
    }

    public function afterGetAvailableMethods(MethodList $subject, array $result, ?CartInterface $quote = null): array
    {
        if (!$quote instanceof Quote || !$result) {
            return $result;
        }
        $codes = array_map(static fn($method) => (string)$method->getCode(), $result);
        $blocked = $this->policy->blocked($quote, 'payment', $codes);
        return !$blocked ? $result : array_values(array_filter(
            $result,
            static fn($method) => !isset($blocked[$method->getCode()])
        ));
    }

    public function aroundImportData(Payment $subject, callable $proceed, array $data)
    {
        // Native import collects payment-dependent totals before asking the adapter.
        try {
            $result = $proceed($data);
        } catch (LocalizedException $exception) {
            if (is_string($data['method'] ?? null) && $subject->getQuote()?->getTotalsCollectedFlag()) {
                $this->policy->assertAvailable($subject->getQuote(), 'payment', $data['method']);
            }
            throw $exception;
        }
        if ($subject->getQuote()) {
            $this->policy->assertAvailable($subject->getQuote(), 'payment', (string)$subject->getMethod());
        }
        return $result;
    }
}
