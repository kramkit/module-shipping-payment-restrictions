<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Observer;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;

/** Also cover callers that ask an individual adapter directly. */
class PaymentAvailability implements ObserverInterface
{
    public function __construct(private readonly Policy $policy)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $quote = $event->getQuote();
        $result = $event->getResult();
        if (
            $quote instanceof Quote && $result->getIsAvailable()
            && $this->policy->blocked($quote, 'payment', [(string)$event->getMethodInstance()->getCode()])
        ) {
            $result->setIsAvailable(false);
        }
    }
}
