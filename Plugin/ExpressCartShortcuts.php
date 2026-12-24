<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Plugin;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use Magento\Checkout\Block\QuoteShortcutButtons;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Element\Template;
use Magento\Paypal\Block\Bml\Shortcut as CreditShortcut;
use Magento\Paypal\Block\Express\InContext\Minicart\Button;
use Magento\Paypal\Block\Express\InContext\Minicart\SmartButton;
use Magento\Paypal\Block\Express\Shortcut;
use Magento\Paypal\Model\Config;

class ExpressCartShortcuts
{
    public function __construct(
        private readonly Http $request,
        private readonly Session $checkoutSession,
        private readonly Policy $policy
    ) {
    }

    public function aroundAddShortcut(QuoteShortcutButtons $subject, callable $proceed, Template $block): void
    {
        if ($this->request->getFullActionName() === 'checkout_cart_index' && !$block->getIsInCatalogProduct()) {
            $codes = $this->paymentCodes($block);
            if ($codes && $this->checkoutSession->getQuoteId()) {
                $quote = $this->checkoutSession->getQuote();
                if ($quote->getId() && $this->policy->blocked($quote, 'payment', $codes)) {
                    return;
                }
            }
        }
        $proceed($block);
    }

    private function paymentCodes(Template $block): array
    {
        if ($block instanceof SmartButton || $block instanceof Button) {
            return [Config::METHOD_WPP_EXPRESS];
        }
        if (!$block instanceof Shortcut && !$block instanceof CreditShortcut) {
            return [];
        }
        return match ($block->getAlias()) {
            'product.info.addtocart.paypal' => [Config::METHOD_WPP_EXPRESS],
            'product.info.addtocart.paypalbml' => [Config::METHOD_WPP_EXPRESS, Config::METHOD_WPP_BML],
            'product.info.addtocart.payflow' => [Config::METHOD_WPP_PE_EXPRESS],
            'product.info.addtocart.payflowbml' => [Config::METHOD_WPP_PE_EXPRESS, Config::METHOD_WPP_PE_BML],
            default => [],
        };
    }
}
