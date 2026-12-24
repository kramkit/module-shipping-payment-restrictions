<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Paypal\Model\Config;
use Magento\Paypal\Model\PayflowExpress\Checkout as Payflow;
use Magento\Quote\Model\Quote;
use WeakMap;

/** Native Express reserves its order number after totals and before the first payment request. */
class ExpressStart
{
    private array $methods = [];
    private readonly WeakMap $credit;

    public function __construct(private readonly Policy $policy)
    {
        $this->credit = new WeakMap();
    }

    public function beforeSetIsBml(object $subject, $isBml): void
    {
        $this->credit[$subject] = (bool)$isBml;
    }

    public function aroundStart(object $subject, callable $proceed, ...$arguments)
    {
        $payflow = $subject instanceof Payflow;
        $methods = [$payflow ? Config::METHOD_WPP_PE_EXPRESS : Config::METHOD_WPP_EXPRESS];
        if ($this->credit[$subject] ?? false) {
            $methods[] = $payflow ? Config::METHOD_WPP_PE_BML : Config::METHOD_WPP_BML;
        }
        $this->methods[] = $methods;
        try {
            return $proceed(...$arguments);
        } finally {
            array_pop($this->methods);
        }
    }

    public function beforeReserveOrderId(Quote $subject): void
    {
        foreach (end($this->methods) ?: [] as $method) {
            $this->policy->assertAvailable($subject, 'payment', $method);
        }
    }
}
