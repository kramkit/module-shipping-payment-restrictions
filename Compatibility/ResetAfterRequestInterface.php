<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Compatibility;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface as NativeResetAfterRequestInterface;

// Magento 2.4.6 has no application-server reset contract. Use a local fallback on that release.
if (interface_exists(NativeResetAfterRequestInterface::class)) {
    class_alias(NativeResetAfterRequestInterface::class, ResetAfterRequestInterface::class);
} else {
    interface ResetAfterRequestInterface
    {
        public function _resetState(): void;
    }
}
