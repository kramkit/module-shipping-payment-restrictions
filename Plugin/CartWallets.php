<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\PaymentServicesMethod;
use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Element\Template;
use PayPal\Braintree\Block\ApplePay\Shortcut\Button as ApplePay;
use PayPal\Braintree\Block\GooglePay\Shortcut\Button as GooglePay;

/** Cart-only checks for optional providers. Shared product and mini-cart HTML stays independent of the quote. */
class CartWallets
{
    public function __construct(
        private readonly Http $request,
        private readonly Session $session,
        private readonly Policy $policy
    ) {
    }

    public function afterIsLocationEnabled(Template $subject, bool $result, string $location): bool
    {
        return $result && ($location !== 'cart' || $this->allowed(PaymentServicesMethod::SMART_BUTTONS));
    }

    public function afterIsApplePayLocationEnabled(Template $subject, bool $result, string $location): bool
    {
        return $result && ($location !== 'cart' || $this->allowed(PaymentServicesMethod::APPLE_PAY));
    }

    public function afterIsGooglePayLocationEnabled(Template $subject, bool $result, string $location): bool
    {
        return $result && ($location !== 'cart' || $this->allowed(PaymentServicesMethod::GOOGLE_PAY));
    }

    public function aroundToHtml(Template $subject, callable $proceed): string
    {
        $code = match (true) {
            $subject instanceof GooglePay => 'braintree_googlepay',
            $subject instanceof ApplePay => 'braintree_applepay',
            default => null,
        };
        return $code && !$this->allowed($code) ? '' : $proceed();
    }

    public function afterShowPayPalButton(Template $subject, bool $result, string $type, string $location): bool
    {
        $code = match ($type) {
            'paypal' => 'braintree_paypal',
            'credit' => 'braintree_paypal_credit',
            'paylater' => 'braintree_paypal_paylater',
            default => null,
        };
        return $result && ($location !== 'cart' || !$code || $this->allowed($code));
    }

    private function allowed(string $code): bool
    {
        if ($this->request->getFullActionName() !== 'checkout_cart_index' || !$this->session->getQuoteId()) {
            return true;
        }
        $quote = $this->session->getQuote();
        return !$quote->getId() || !$this->policy->blocked($quote, 'payment', [$code]);
    }
}
