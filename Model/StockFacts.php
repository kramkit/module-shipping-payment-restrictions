<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Store\Model\StoreManagerInterface;

class StockFacts implements RequestStateInterface
{
    private array $stocks = [];
    private array $availability = [];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $resolver,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $stockManagedType,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly GetStockItemDataInterface $stockItems,
        private readonly GetReservationsQuantityInterface $reservations
    ) {
    }

    /**
     * Assign the available stock to rows in input order. Duplicate SKUs share the same stock.
     *
     * @param array<int, array{sku: string, type: string, qty: float}> $rows
     * @return array<int, float|null> Backordered quantity per row. Null means the stock is unknown.
     */
    public function backorders(int $store, array $rows): array
    {
        $remaining = [];
        $backorders = [];
        foreach ($rows as $key => ['sku' => $sku, 'type' => $type, 'qty' => $qty]) {
            if ($qty <= 0 || ($type !== '' && !$this->stockManagedType->execute($type))) {
                $backorders[$key] = 0.0;
                continue;
            }
            if (!array_key_exists($sku, $remaining)) {
                $remaining[$sku] = $sku === '' || $type === '' ? null : $this->available($store, $sku);
            }
            $available = $remaining[$sku];
            if ($available === null) {
                $backorders[$key] = null;
                continue;
            }
            $backorders[$key] = max(0.0, round($qty - $available, 4));
            $remaining[$sku] = max(0.0, round($available - $qty, 4));
        }
        return $backorders;
    }

    private function available(int $store, string $sku): ?float
    {
        if (!array_key_exists($store, $this->stocks)) {
            try {
                $website = $this->stores->getStore($store)->getWebsiteId();
                $code = (string)$this->stores->getWebsite($website)->getCode();
                $this->stocks[$store] = (int)$this->resolver->execute(SalesChannelInterface::TYPE_WEBSITE, $code)
                    ->getStockId();
            } catch (LocalizedException) {
                $this->stocks[$store] = null;
            }
        }
        $stock = $this->stocks[$store];
        if ($stock === null) {
            return null;
        }
        if (!array_key_exists($sku, $this->availability[$stock] ?? [])) {
            try {
                $this->availability[$stock][$sku] = $this->availableInStock($stock, $sku);
            } catch (LocalizedException) {
                $this->availability[$stock][$sku] = null;
            }
        }
        return $this->availability[$stock][$sku];
    }

    private function availableInStock(int $stock, string $sku): ?float
    {
        $config = $this->configuration->execute($sku, $stock);
        if (!$config->isManageStock() || $config->getBackorders() === StockItemConfigurationInterface::BACKORDERS_NO) {
            return INF;
        }
        $indexed = $this->stockItems->execute($sku, $stock);
        $quantity = $indexed[GetStockItemDataInterface::QUANTITY] ?? null;
        if (!is_numeric($quantity)) {
            return null;
        }
        // Backorder quantities exclude the out-of-stock threshold used for Magento salability.
        return max(0.0, round((float)$quantity + $this->reservations->execute($sku, $stock), 4));
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento ResetAfterRequestInterface
    public function _resetState(): void
    {
        $this->stocks = [];
        $this->availability = [];
    }
}
