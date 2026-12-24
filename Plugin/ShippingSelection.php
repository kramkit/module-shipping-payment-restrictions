<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\Data\TotalsInformationInterface;
use Magento\Checkout\Model\ShippingInformationManagement;
use Magento\Checkout\Model\TotalsInformationManagement;
use Magento\Framework\Model\AbstractModel;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Quote\Model\ShippingMethodManagement;

/**
 * Restrict explicit selections after assignment and totals, before quote persistence.
 * Magento also calls apply() while saving unrelated cart changes.
 */
class ShippingSelection
{
    private array $pending = [];
    private array $estimates = [];

    public function __construct(
        private readonly Policy $policy,
        private readonly CartRepositoryInterface $carts
    ) {
    }

    public function aroundSaveAddressInformation(
        ShippingInformationManagement $subject,
        callable $proceed,
        $cartId,
        ShippingInformationInterface $addressInformation
    ) {
        $code = $addressInformation->getShippingCarrierCode() . '_' . $addressInformation->getShippingMethodCode();
        return $this->select((int)$cartId, $code, fn() => $proceed($cartId, $addressInformation));
    }

    public function aroundSet(ShippingMethodManagement $subject, callable $proceed, $cartId, $carrierCode, $methodCode)
    {
        return $this->select(
            (int)$cartId,
            $carrierCode . '_' . $methodCode,
            fn() => $proceed($cartId, $carrierCode, $methodCode)
        );
    }

    public function aroundCalculate(
        TotalsInformationManagement $subject,
        callable $proceed,
        $cartId,
        TotalsInformationInterface $addressInformation
    ) {
        $carrier = $addressInformation->getShippingCarrierCode();
        $method = $addressInformation->getShippingMethodCode();
        if (!$carrier || !$method) {
            return $proceed($cartId, $addressInformation);
        }
        $id = (int)$cartId;
        $code = $carrier . '_' . $method;
        $estimate = (object)['code' => $code, 'checked' => false];
        $this->estimates[$id][] = $estimate;
        try {
            $result = $proceed($cartId, $addressInformation);
            // Some releases calculate the estimate in memory without saving the address.
            if (!$estimate->checked) {
                $cart = $this->carts->get($cartId);
                if ($cart instanceof Quote && !$cart->isVirtual()) {
                    $this->policy->assertAvailable($cart, 'shipping', $code, $cart->getShippingAddress());
                }
            }
            return $result;
        } finally {
            array_pop($this->estimates[$id]);
            if (!$this->estimates[$id]) {
                unset($this->estimates[$id]);
            }
        }
    }

    private function select(int $id, string $code, callable $operation)
    {
        $this->pending[$id][] = $code;
        try {
            return $operation();
        } finally {
            array_pop($this->pending[$id]);
            if (!$this->pending[$id]) {
                unset($this->pending[$id]);
            }
        }
    }

    public function beforeSave(QuoteResource|QuoteResource\Address $subject, AbstractModel $quote): void
    {
        if ($quote instanceof Quote\Address) {
            if ($this->estimates && $quote->getAddressType() === Quote\Address::TYPE_SHIPPING) {
                $cart = $quote->getQuote();
                $id = (int)$cart?->getId();
                $stack = $this->estimates[$id] ?? [];
                $estimate = $stack ? end($stack) : null;
                if ($estimate && $quote->getShippingMethod() === $estimate->code) {
                    $this->policy->assertAvailable($cart, 'shipping', $estimate->code, $quote);
                    $estimate->checked = true;
                }
            }
            return;
        }
        if (!$this->pending || !$quote instanceof Quote) {
            return;
        }
        $codes = $this->pending[(int)$quote->getId()] ?? [];
        if ($codes && !$quote->isVirtual()) {
            $this->policy->assertAvailable($quote, 'shipping', end($codes), $quote->getShippingAddress());
        }
    }
}
