<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use Magento\Quote\Model\Quote;

/** Keep the form save interceptor off Quote::save(), which has a different contract. */
class EditedAddress
{
    public function __construct(private readonly HyvaShipping $editor)
    {
    }

    public function afterSetShippingAddress(Quote $subject, $result)
    {
        $this->editor->addressChanged($subject);
        return $result;
    }
}
