<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Block\Checkout;

use KramKit\ShippingPaymentRestrictions\Model\ShopperNotices;
use Magento\Checkout\Model\Session;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Element\Template;

class Notices extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Session $checkoutSession,
        private readonly ShopperNotices $notices,
        private readonly Json $json,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function hasRateErrors(): bool
    {
        return $this->checkoutSession->getQuoteId()
            && $this->notices->hasRateErrors($this->checkoutSession->getQuote());
    }

    public function getMessages(): ?array
    {
        return $this->checkoutSession->getQuoteId()
            ? $this->notices->getMessages(
                $this->checkoutSession->getQuote(),
                [],
                (bool)$this->getData('include_unavailable')
            )
            : null;
    }

    public function getNoticeInit(): string
    {
        return $this->json->serialize([
            'KramKit_ShippingPaymentRestrictions/js/notices' => [
                'unavailable' => (bool)$this->getData('include_unavailable'),
                'url' => $this->getUrl('kramkitrestrictions_storefront/checkout/notices', ['_nosid' => true]),
            ],
        ]);
    }
}
