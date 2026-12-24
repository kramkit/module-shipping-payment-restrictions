<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Block\Adminhtml;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class CatalogButton implements ButtonProviderInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function getButtonData(): array
    {
        $id = (int)$this->request->getParam('id');
        $controller = $this->request->getControllerName();
        if (
            !$id || !in_array($controller, ['product', 'category'], true)
            || !$this->authorization->isAllowed('KramKit_ShippingPaymentRestrictions::manage')
        ) {
            return [];
        }
        $url = $this->url->getUrl('kramkitrestrictions/rule/index', [
            'target' => $controller === 'category' ? 'category' : 'product_id',
            'entity' => $id,
        ]);
        return [
            'label' => __('Checkout restrictions'),
            'on_click' => "window.open(" . json_encode($url, JSON_HEX_APOS | JSON_HEX_TAG) . ",'_blank','noopener')",
            'sort_order' => 25,
        ];
    }
}
