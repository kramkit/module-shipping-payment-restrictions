<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\PaymentServicesMethod;
use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

/** Hosted fields and other checkout renderers that use the session-based Adobe order controller. */
class PaymentServicesLegacyOrder
{
    public function __construct(
        private readonly Session $session,
        private readonly Http $request,
        private readonly ResultFactory $results,
        private readonly Policy $policy
    ) {
    }

    public function aroundExecute(object $subject, callable $proceed): ResultInterface
    {
        $source = $this->request->getPost('payment_source');
        $code = is_string($source) ? PaymentServicesMethod::forSource($source) : null;
        if ($code !== null && $this->session->getQuoteId()) {
            $quote = $this->session->getQuote();
            if ($quote->getId() && $quote->hasItems()) {
                try {
                    $this->policy->assertAvailable($quote, 'payment', $code);
                } catch (LocalizedException $exception) {
                    return $this->results->create(ResultFactory::TYPE_JSON)
                        ->setHttpResponseCode(500)
                        ->setData(['response' => ['error' => $exception->getMessage()]]);
                }
            }
        }
        return $proceed();
    }
}
