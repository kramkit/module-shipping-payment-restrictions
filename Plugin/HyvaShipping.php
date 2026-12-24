<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;

/** The optional checkout saves an edited address independently of a method selection. */
class HyvaShipping
{
    private ?Quote $editing = null;

    public function __construct(private readonly Policy $policy, private readonly Session $session)
    {
    }

    public function aroundSave(object $subject, callable $proceed, $form)
    {
        $previous = $this->editing;
        $this->editing = $this->session->getQuote();
        try {
            return $proceed($form);
        } finally {
            $this->editing = $previous;
        }
    }

    public function addressChanged(Quote $subject): void
    {
        if ($subject !== $this->editing || $subject->getIsMultiShipping() || $subject->isVirtual()) {
            return;
        }
        $address = $subject->getShippingAddress();
        $code = (string)$address->getShippingMethod();
        if ($code !== '' && $this->policy->blocked($subject, 'shipping', [$code], $address)) {
            $address->setShippingMethod(null)->setShippingDescription(null)->setCollectShippingRates(true);
            foreach ($subject->getExtensionAttributes()?->getShippingAssignments() ?? [] as $assignment) {
                $assignment->getShipping()?->setMethod(null);
            }
            $subject->setTotalsCollectedFlag(false);
        }
    }

    public function afterBoot(object $subject, $result)
    {
        $this->forgetBlockedMethod($subject);
        return $result;
    }

    public function beforeEvaluateCompletion(object $subject): void
    {
        $this->forgetBlockedMethod($subject);
    }

    private function forgetBlockedMethod(object $component): void
    {
        $code = (string)($component->method ?? '');
        if ($code !== '' && $this->policy->blocked($this->session->getQuote(), 'shipping', [$code])) {
            $component->method = null;
        }
    }
}
