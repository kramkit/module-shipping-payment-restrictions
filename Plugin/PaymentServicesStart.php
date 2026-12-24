<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\PaymentServicesMethod;
use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Quote\Model\Quote;

/** Check the actual checkout quote before Adobe Payment Services opens an external order. */
class PaymentServicesStart
{
    private array $methods = [];

    public function __construct(private readonly Policy $policy)
    {
    }

    public function aroundCreatePayPalOrder(
        object $subject,
        callable $proceed,
        string $paymentSource = '',
        ...$arguments
    ) {
        return $this->duringOrderCreation(
            [PaymentServicesMethod::forSmartButtonsSource($paymentSource)],
            $proceed,
            [$paymentSource, ...$arguments]
        );
    }

    public function aroundCreate(
        object $subject,
        callable $proceed,
        string $methodCode,
        string $paymentSource,
        ...$arguments
    ) {
        $methods = [$methodCode];
        $sourceCode = PaymentServicesMethod::forSource($paymentSource);
        if ($sourceCode !== null && $sourceCode !== $methodCode) {
            $methods[] = $sourceCode;
        }
        return $this->duringOrderCreation($methods, $proceed, [$methodCode, $paymentSource, ...$arguments]);
    }

    public function beforeReserveAndGetOrderIncrementId(object $subject, Quote $quote): void
    {
        // At this point Adobe has loaded the quote and recovered any previous express attempt.
        foreach (end($this->methods) ?: [] as $method) {
            $this->policy->assertAvailable($quote, 'payment', $method);
        }
    }

    private function duringOrderCreation(array $methods, callable $proceed, array $arguments)
    {
        $this->methods[] = $methods;
        try {
            return $proceed(...$arguments);
        } finally {
            array_pop($this->methods);
        }
    }
}
