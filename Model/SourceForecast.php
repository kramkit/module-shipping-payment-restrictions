<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySourceSelectionApi\Api\Data\AddressInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestExtensionInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\ItemRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\SourceSelectionServiceInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Item as AddressItem;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class SourceForecast implements RequestStateInterface
{
    private array $results = [];

    public function __construct(
        private readonly StockResolverInterface $stocks,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $managed,
        private readonly ItemRequestInterfaceFactory $items,
        private readonly InventoryRequestInterfaceFactory $requests,
        private readonly InventoryRequestExtensionInterfaceFactory $extensions,
        private readonly AddressInterfaceFactory $destinations,
        private readonly SourceSelectionServiceInterface $selector,
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function codes(Quote $quote, Address $address): array
    {
        if ($address->getAddressType() === Address::TYPE_BILLING) {
            return [];
        }
        $quantities = [];
        $items = $quote->getIsMultiShipping() ? $address->getAllItems() : $quote->getAllItems();
        foreach ($items as $item) {
            $quoteItem = $item instanceof AddressItem ? ($item->getQuoteItem() ?: $item) : $item;
            $product = $item->getData('product') ?: $quoteItem->getData('product');
            $sku = (string)($product?->getData('sku') ?? $quoteItem->getSku());
            $type = (string)($product?->getTypeId() ?? $quoteItem->getProductType());
            $virtual = $quoteItem->getIsVirtual() ?? $product?->isVirtual();
            $qty = (float)$item->getTotalQty();
            if ($sku === '' || $virtual || $qty <= 0 || !$this->managed->execute($type)) {
                continue;
            }
            $quantities[$sku] = ($quantities[$sku] ?? 0) + $qty;
        }
        if (!$quantities) {
            return [];
        }
        $store = $quote->getStore();
        $algorithm = (string)$this->config->getValue(
            'kramkit_restrictions/general/algorithm',
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        ) ?: 'priority';
        $destination = [
            'country' => (string)$address->getCountryId(), 'postcode' => (string)$address->getPostcode(),
            'region' => (string)$address->getRegion(), 'city' => (string)$address->getCity(),
            'street' => implode("\n", (array)$address->getStreet()),
        ];
        $key = hash('sha256', json_encode(
            [$store->getId(), $quantities, $destination, $algorithm],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ));
        if (isset($this->results[$key])) {
            return $this->results[$key];
        }
        $codes = [];
        try {
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode());
            $lines = [];
            foreach ($quantities as $sku => $quantity) {
                $lines[] = $this->items->create(['sku' => (string)$sku, 'qty' => $quantity]);
            }
            $request = $this->requests->create(['stockId' => (int)$stock->getStockId(), 'items' => $lines]);
            if ($destination['country']) {
                $extension = $this->extensions->create();
                $extension->setDestinationAddress($this->destinations->create($destination));
                $request->setExtensionAttributes($extension);
            }
            $result = $this->selector->execute($request, $algorithm);
            if (!$result->isShippable()) {
                return $this->results[$key] = [];
            }
            foreach ($result->getSourceSelectionItems() as $selection) {
                if ($selection->getQtyToDeduct() > 0) {
                    $codes[] = $selection->getSourceCode();
                }
            }
        } catch (\Exception $error) {
            $this->logger->warning('Inventory source forecast unavailable.', [
                'store_id' => (int)$store->getId(), 'error_type' => get_class($error),
            ]);
        }
        return $this->results[$key] = array_values(array_unique($codes));
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->results = [];
    }
}
