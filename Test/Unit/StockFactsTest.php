<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\StockFacts;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class StockFactsTest extends TestCase
{
    public function testDuplicateRowsShareStockAndReservations(): void
    {
        $stockItems = $this->createMock(GetStockItemDataInterface::class);
        $stockItems->expects(self::exactly(2))->method('execute')->with('sample', 7)
            ->willReturnOnConsecutiveCalls(['quantity' => '4.5000'], ['quantity' => '0.0000']);
        $reservations = $this->createMock(GetReservationsQuantityInterface::class);
        $reservations->expects(self::exactly(2))->method('execute')->with('sample', 7)->willReturn(-1.5);
        $facts = $this->stockFacts($stockItems, $reservations, 2);

        $rows = [
            51 => ['sku' => 'sample', 'type' => 'simple', 'qty' => 2.0],
            52 => ['sku' => 'sample', 'type' => 'simple', 'qty' => 2.25],
        ];
        self::assertSame([51 => 0.0, 52 => 1.25], $facts->backorders(3, $rows));
        self::assertSame([51 => 0.0, 52 => 1.25], $facts->backorders(3, $rows));
        $facts->_resetState();
        self::assertSame([51 => 2.0, 52 => 2.25], $facts->backorders(3, $rows));
    }

    public function testMissingStockDiffersFromAProductWithoutSourceStock(): void
    {
        $stockItems = $this->createMock(GetStockItemDataInterface::class);
        $stockItems->expects(self::once())->method('execute')->with('child', 7)->willReturn(null);
        $reservations = $this->createMock(GetReservationsQuantityInterface::class);
        $reservations->expects(self::never())->method('execute');
        $facts = $this->stockFacts($stockItems, $reservations);

        self::assertSame([51 => 0.0, 52 => null], $facts->backorders(3, [
            51 => ['sku' => 'parent', 'type' => 'configurable', 'qty' => 2.0],
            52 => ['sku' => 'child', 'type' => 'simple', 'qty' => 2.0],
        ]));
    }

    public function testDisabledBackordersRequireNoStockQuantityLookup(): void
    {
        $stockItems = $this->createMock(GetStockItemDataInterface::class);
        $stockItems->expects(self::never())->method('execute');
        $reservations = $this->createMock(GetReservationsQuantityInterface::class);
        $reservations->expects(self::never())->method('execute');
        $facts = $this->stockFacts($stockItems, $reservations, 1, StockItemConfigurationInterface::BACKORDERS_NO);

        self::assertSame([51 => 0.0], $facts->backorders(3, [
            51 => ['sku' => 'sample', 'type' => 'simple', 'qty' => 2.0],
        ]));
    }

    private function stockFacts(
        GetStockItemDataInterface $stockItems,
        GetReservationsQuantityInterface $reservations,
        int $resolutions = 1,
        int $backorders = StockItemConfigurationInterface::BACKORDERS_YES_NONOTIFY
    ): StockFacts {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(2);
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getCode')->willReturn('retail');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $stores->method('getWebsite')->willReturn($website);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(7);
        $resolver = $this->createMock(StockResolverInterface::class);
        $resolver->expects(self::exactly($resolutions))->method('execute')
            ->with(SalesChannelInterface::TYPE_WEBSITE, 'retail')->willReturn($stock);
        $stockType = $this->createStub(IsSourceItemManagementAllowedForProductTypeInterface::class);
        $stockType->method('execute')->willReturnCallback(static fn(string $type): bool => $type === 'simple');
        $backorder = $this->createStub(StockItemConfigurationInterface::class);
        $backorder->method('isManageStock')->willReturn(true);
        $backorder->method('getBackorders')->willReturn($backorders);
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $config->method('execute')->willReturn($backorder);

        return new StockFacts($stores, $resolver, $stockType, $config, $stockItems, $reservations);
    }
}
