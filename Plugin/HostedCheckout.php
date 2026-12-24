<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Quote\Model\Quote;

/** Optional KramKit Checkout pre-order provider handoff. */
class HostedCheckout
{
    public function __construct(private readonly Policy $policy)
    {
    }

    public function beforePlace(object $subject, Quote $quote): void
    {
        $this->assertAvailable($quote, (string)$quote->getPayment()->getMethod());
    }

    public function beforePrepare(object $subject, Quote $quote, string $code): void
    {
        $this->assertAvailable($quote, $code);
    }

    private function assertAvailable(Quote $quote, string $code): void
    {
        if (!$quote->isVirtual()) {
            $shipping = (string)$quote->getShippingAddress()->getShippingMethod();
            $this->policy->assertAvailable($quote, 'shipping', $shipping);
        }
        $this->policy->assertAvailable($quote, 'payment', $code);
    }
}
