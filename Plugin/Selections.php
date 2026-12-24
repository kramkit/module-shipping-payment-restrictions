<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Quote\Model\PaymentMethodManagement;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;

/** A cart can retain a stale selection after its postcode, contents or active rules change. */
class Selections
{
    public function __construct(private readonly Policy $policy)
    {
    }

    public function afterGet(PaymentMethodManagement $subject, $result)
    {
        if ($result instanceof Payment && $result->getQuote() instanceof Quote) {
            $code = (string)$result->getMethod();
            if ($code !== '' && $this->policy->blocked($result->getQuote(), 'payment', [$code])) {
                return null;
            }
        }
        return $result;
    }

    public function afterResolve(object $subject, $result, $field, $context, $info, ?array $value = null)
    {
        if (!is_array($result)) {
            return $result;
        }
        $model = $value['model'] ?? null;
        if ($model instanceof Address && $model->getQuote() instanceof Quote) {
            $code = (string)$model->getShippingMethod();
            // Magento can return an object with null non-nullable codes when a different rate remains.
            if ($code !== '' && $this->policy->blocked($model->getQuote(), 'shipping', [$code], $model)) {
                return null;
            }
        } elseif ($model instanceof Quote && isset($result['code']) && $result['code'] !== '') {
            if ($this->policy->blocked($model, 'payment', [(string)$result['code']])) {
                return null;
            }
        }
        return $result;
    }
}
