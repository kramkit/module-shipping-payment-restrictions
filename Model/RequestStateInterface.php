<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

// Magento 2.4.6 has no application-server reset contract. Keep the same reset hook on all releases.
if (interface_exists(ResetAfterRequestInterface::class)) {
    interface RequestStateInterface extends ResetAfterRequestInterface
    {
    }
} else {
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- Mutually exclusive Magento contracts.
    interface RequestStateInterface
    {
        // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Matches Magento's reset contract
        public function _resetState(): void;
    }
}
