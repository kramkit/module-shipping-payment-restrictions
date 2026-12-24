<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model\Config;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\InventorySourceSelectionApi\Api\GetSourceSelectionAlgorithmListInterface;

class Algorithms implements OptionSourceInterface
{
    public function __construct(private readonly GetSourceSelectionAlgorithmListInterface $algorithms)
    {
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->algorithms->execute() as $algorithm) {
            $options[] = ['label' => $algorithm->getTitle(), 'value' => $algorithm->getCode()];
        }
        return $options;
    }
}
