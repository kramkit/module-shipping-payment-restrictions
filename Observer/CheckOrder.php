<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Observer;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CheckOrder implements ObserverInterface
{
    public function __construct(private readonly Policy $policy)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $quote = $event->getQuote();
        $order = $event->getOrder();
        $address = $event->getAddress() ?: ($order->getIsVirtual()
            ? $quote->getBillingAddress() : $quote->getShippingAddress());
        $shipping = (string)$order->getShippingMethod();
        if (!$order->getIsVirtual()) {
            $this->policy->assertAvailable($quote, 'shipping', $shipping, $address);
        }
        $this->policy->assertAvailable(
            $quote,
            'payment',
            (string)$order->getPayment()->getMethod(),
            $address,
            $shipping
        );
    }
}
