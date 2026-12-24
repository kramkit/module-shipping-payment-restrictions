<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Controller\Checkout;

use KramKit\ShippingPaymentRestrictions\Model\ShopperNotices;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

class Notices implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $jsonFactory,
        private readonly FormKey $formKey,
        private readonly CheckoutSession $checkoutSession,
        private readonly CustomerSession $customerSession,
        private readonly CartRepositoryInterface $quotes,
        private readonly StoreManagerInterface $stores,
        private readonly ShopperNotices $notices
    ) {
    }

    public function execute(): Json
    {
        $response = $this->jsonFactory->create();
        $response->setHeader('Cache-Control', 'private, no-store, no-cache, max-age=0', true);
        $response->setHeader('Pragma', 'no-cache', true);
        $post = $this->request->getPostValue();
        $submittedKey = $post['form_key'] ?? null;
        if (!is_string($submittedKey) || !Security::compareStrings($submittedKey, $this->formKey->getFormKey())) {
            return $response->setHttpResponseCode(400)->setData(['messages' => []]);
        }

        $quote = $this->getCurrentQuote();
        $includeUnavailable = ($post['include_unavailable'] ?? '') === '1';
        $messages = $quote ? $this->notices->getMessages($quote, $post, $includeUnavailable) : null;
        return $response->setData(['messages' => $messages ?? []]);
    }

    private function getCurrentQuote(): ?Quote
    {
        $quoteId = (int)$this->checkoutSession->getQuoteId();
        if (!$quoteId) {
            return null;
        }
        try {
            $quote = $this->quotes->getActive($quoteId);
            $store = $this->stores->getStore();
            if (
                !$quote instanceof Quote
                || (int)$quote->getCustomerId() !== (int)$this->customerSession->getCustomerId()
                || (int)$quote->getStore()->getWebsiteId() !== (int)$store->getWebsiteId()
            ) {
                return null;
            }
            return $quote->setStore($store);
        } catch (NoSuchEntityException) {
            return null;
        }
    }
}
