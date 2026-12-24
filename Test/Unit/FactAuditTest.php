<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use DateTime;
use KramKit\ShippingPaymentRestrictions\Model\CatalogAttributes;
use KramKit\ShippingPaymentRestrictions\Model\CheckoutContext;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use KramKit\ShippingPaymentRestrictions\Model\QuoteFacts;
use KramKit\ShippingPaymentRestrictions\Model\SourceForecast;
use KramKit\ShippingPaymentRestrictions\Model\StockFacts;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\ResourceModel\Attribute\CollectionFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Stdlib\DateTime\DateTime as Clock;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySourceSelectionApi\Api\Data\AddressInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestExtensionInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestInterface;
use Magento\InventorySourceSelectionApi\Api\Data\InventoryRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\ItemRequestInterface;
use Magento\InventorySourceSelectionApi\Api\Data\ItemRequestInterfaceFactory;
use Magento\InventorySourceSelectionApi\Api\Data\SourceSelectionItemInterface;
use Magento\InventorySourceSelectionApi\Api\Data\SourceSelectionResultInterface;
use Magento\InventorySourceSelectionApi\Api\SourceSelectionServiceInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Item as AddressItem;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FactAuditTest extends TestCase
{
    public function testMultishippingConfigurableUsesTheAddressParentPriceAndBothSkus(): void
    {
        $parent = $this->addressItem(12, 'SHIRT', 'SHIRT-BLUE', 'configurable', 2.0);
        $parent->setBasePrice(30.0)->setBaseRowTotal(60.0)->setBaseDiscountAmount(6.0);
        $child = $this->addressItem(13, 'SHIRT-BLUE', 'SHIRT-BLUE', 'simple', 1.0)->setParentItem($parent);

        $facts = $this->quoteFacts()->build($this->quote(), $this->shipping([$parent, $child]), array_fill_keys([
            '_items', 'sku', 'product_type', 'line_qty', 'line_price', 'line_total', 'line_discount',
        ], true));

        self::assertSame(2.0, $facts['qty']);
        self::assertSame(1, $facts['line_count']);
        self::assertSame(['SHIRT-BLUE', 'SHIRT'], $facts['items'][0]['sku']);
        self::assertSame('configurable', $facts['items'][0]['product_type']);
        self::assertSame('simple', $facts['items'][1]['product_type']);
        self::assertSame(2.0, $facts['items'][1]['line_qty']);
        self::assertSame(30.0, $facts['items'][1]['line_price']);
        self::assertSame(60.0, $facts['items'][1]['line_total']);
        self::assertSame(6.0, $facts['items'][1]['line_discount']);
        self::assertSame($facts['items'][0]['_line'], $facts['items'][1]['_line']);
    }

    public function testDynamicBundleComponentsKeepTheirAddressQuantityAndPrice(): void
    {
        $parent = $this->addressItem(12, 'KIT', 'KIT-PART', 'bundle', 3.0);
        $parent->setBasePrice(0)->setBaseRowTotal(0);
        $child = $this->addressItem(13, 'PART', 'PART', 'simple', 2.0)->setParentItem($parent);
        $child->setBasePrice(8.0)->setBaseRowTotal(48.0);

        $facts = $this->quoteFacts()->build($this->quote(), $this->shipping([$parent, $child]), array_fill_keys([
            '_items', 'line_qty', 'line_price', 'line_total',
        ], true));

        self::assertSame(3.0, $facts['qty']);
        self::assertSame(1, $facts['line_count']);
        self::assertSame(0, $facts['items'][0]['line_total']);
        self::assertSame(6.0, $facts['items'][1]['line_qty']);
        self::assertSame(8.0, $facts['items'][1]['line_price']);
        self::assertSame(48.0, $facts['items'][1]['line_total']);
        self::assertSame($facts['items'][0]['_line'], $facts['items'][1]['_line']);
    }

    #[DataProvider('forecastResults')]
    public function testSourceForecastUsesAddressStockSkusAndRequiresACompleteResult(bool $shippable): void
    {
        $parent = $this->addressItem(12, 'KIT', 'KIT-MUG', 'bundle', 2.0);
        $child = $this->addressItem(13, '0', '0-GIFT-WRAP', 'simple', 3.0)->setParentItem($parent);
        $duplicate = $this->addressItem(13, '0', '0', 'simple', 1.5);
        $zeroQuantity = $this->addressItem(13, 'ZERO-QTY', 'ZERO-QTY', 'simple', 0.0);
        $virtual = $this->addressItem(19, 'E-GIFT', 'E-GIFT', 'virtual', 1.0, true);
        $address = $this->shipping([$parent, $child, $duplicate, $zeroQuantity, $virtual]);
        $quote = $this->quote();

        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(8);
        $resolver = $this->createMock(StockResolverInterface::class);
        $resolver->expects(self::once())->method('execute')->with(SalesChannelInterface::TYPE_WEBSITE, 'retail')
            ->willReturn($stock);
        $managed = $this->createStub(IsSourceItemManagementAllowedForProductTypeInterface::class);
        $managed->method('execute')->willReturnCallback(
            static fn(string $type): bool => in_array($type, ['simple', 'virtual'], true)
        );
        $requestItem = $this->createStub(ItemRequestInterface::class);
        $items = $this->createMock(ItemRequestInterfaceFactory::class);
        $items->expects(self::once())->method('create')->with(['sku' => '0', 'qty' => 7.5])->willReturn($requestItem);
        $request = $this->createStub(InventoryRequestInterface::class);
        $requests = $this->createMock(InventoryRequestInterfaceFactory::class);
        $requests->expects(self::once())->method('create')->with(['stockId' => 8, 'items' => [$requestItem]])
            ->willReturn($request);
        $selection = $this->createStub(SourceSelectionItemInterface::class);
        $selection->method('getQtyToDeduct')->willReturn(2.0);
        $selection->method('getSourceCode')->willReturn('storehouse');
        $result = $this->createStub(SourceSelectionResultInterface::class);
        $result->method('isShippable')->willReturn($shippable);
        $result->method('getSourceSelectionItems')->willReturn([$selection]);
        $selector = $this->createMock(SourceSelectionServiceInterface::class);
        $selector->expects(self::once())->method('execute')->with($request, 'priority')->willReturn($result);

        $forecast = new SourceForecast(
            $resolver,
            $managed,
            $items,
            $requests,
            $this->createStub(InventoryRequestExtensionInterfaceFactory::class),
            $this->createStub(AddressInterfaceFactory::class),
            $selector,
            $this->createStub(ScopeConfigInterface::class),
            new NullLogger()
        );

        $expected = $shippable ? ['storehouse'] : [];
        self::assertSame($expected, $forecast->codes($quote, $address));
        self::assertSame($expected, $forecast->codes($quote, $address));
    }

    public static function forecastResults(): array
    {
        return ['complete' => [true], 'partial' => [false]];
    }

    public function testBackordersUseAllDeliveriesToAllocateStockAndReportOnlyTheRequestedDelivery(): void
    {
        $first = $this->addressItem(13, 'LAMP', 'LAMP-OPTION-A', 'simple', 2.0);
        $second = $this->addressItem(13, 'LAMP', 'LAMP-OPTION-B', 'simple', 3.0);
        $firstAddress = $this->shipping([$first]);
        $secondAddress = $this->shipping([$second]);
        $quote = $this->quote(addresses: [$firstAddress, $secondAddress]);
        $stock = $this->createMock(StockFacts::class);
        $stock->expects(self::exactly(2))->method('backorders')->with(2, [
            spl_object_id($first) => ['sku' => 'LAMP', 'type' => 'simple', 'qty' => 2.0],
            spl_object_id($second) => ['sku' => 'LAMP', 'type' => 'simple', 'qty' => 3.0],
        ])->willReturn([spl_object_id($first) => 0.0, spl_object_id($second) => 1.0]);
        $fields = ['_items' => true, 'backorder' => true, 'backorder_qty' => true];

        $firstFacts = $this->quoteFacts($stock)->build($quote, $firstAddress, $fields);
        $secondFacts = $this->quoteFacts($stock)->build($quote, $secondAddress, $fields);

        self::assertSame('no', $firstFacts['backorder']);
        self::assertSame(0.0, $firstFacts['backorder_qty']);
        self::assertSame('yes', $secondFacts['backorder']);
        self::assertSame(1.0, $secondFacts['backorder_qty']);
        self::assertSame(1.0, $secondFacts['items'][0]['backorder_qty']);
    }

    public function testUnknownDeliveryTotalsStayUnknownForMultishipping(): void
    {
        $quote = $this->quote()->setBaseSubtotal(120)->setBaseSubtotalWithDiscount(108)->setBaseGrandTotal(128);
        $facts = $this->context()->build($quote, $this->shipping(), [], [], null);

        foreach (['subtotal', 'discounted', 'taxed', 'taxed_discounted', 'discount', 'grand_total'] as $field) {
            self::assertNull($facts[$field], $field);
        }
    }

    public function testCollectedTaxTotalsUseTheDeliveryBaseCurrencyAndItemTax(): void
    {
        $address = $this->shipping()->setBaseSubtotal(100.0)->setBaseDiscountAmount(-15.0)
            ->setBaseShippingDiscountAmount(5.0)->setBaseGrandTotal(109.5)->setBaseShippingAmount(6.0)
            ->setBaseSubtotalTotalInclTax(120.0)->setBaseTaxAmount(19.5)->setBaseShippingTaxAmount(1.5)
            ->setBaseDiscountTaxCompensationAmount(2.0);
        $facts = $this->context()->build($this->quote(), $address, [], [], null);

        self::assertSame(100.0, $facts['subtotal']);
        self::assertSame(90.0, $facts['discounted']);
        self::assertSame(120.0, $facts['taxed']);
        self::assertSame(110.0, $facts['taxed_discounted']);
        self::assertSame(15.0, $facts['discount']);
        self::assertSame(109.5, $facts['grand_total']);
    }

    public function testSingleShippingQuoteFallbackDoesNotFabricateTax(): void
    {
        $quote = $this->quote(false)->setBaseSubtotal(120)->setBaseSubtotalWithDiscount(108)->setBaseGrandTotal(128);
        $facts = $this->context()->build($quote, $this->shipping(), [], [], null);

        self::assertSame(120, $facts['subtotal']);
        self::assertSame(108, $facts['discounted']);
        self::assertSame(128, $facts['grand_total']);
        self::assertNull($facts['taxed']);
        self::assertNull($facts['taxed_discounted']);
    }

    public function testMissingIdentityDoesNotExposeShopperFactsOutsideTheAdminCheckout(): void
    {
        $quote = $this->quote()->setCustomerId(42)->setCustomerIsGuest(false);
        $fields = ['logged_in' => true, 'customer_id' => true];

        $facts = $this->context()->build($quote, $this->shipping(), $fields, [], null);
        self::assertSame('no', $facts['logged_in']);
        self::assertArrayNotHasKey('customer_id', $facts);

        $facts = $this->context(Area::AREA_ADMINHTML)->build($quote, $this->shipping(), $fields, [], null);
        self::assertSame('yes', $facts['logged_in']);
        self::assertSame(42, $facts['customer_id']);
    }

    private function quoteFacts(?StockFacts $stock = null): QuoteFacts
    {
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('scopeDate')->willReturn(new DateTime('2026-01-10 12:00'));
        return new QuoteFacts(
            $timezone,
            $this->createStub(CatalogAttributes::class),
            $this->createStub(ResourceConnection::class),
            $stock ?? $this->createStub(StockFacts::class)
        );
    }

    private function context(string $area = Area::AREA_FRONTEND): CheckoutContext
    {
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn($area);
        $customers = new CustomerFacts(
            $this->createStub(CollectionFactory::class),
            $this->createStub(CustomerRepositoryInterface::class),
            $this->createStub(UserContextInterface::class),
            $this->createStub(ResourceConnection::class),
            $this->createStub(Clock::class)
        );
        return new CheckoutContext($this->quoteFacts(), $customers, $this->createStub(SourceForecast::class), $state);
    }

    private function quote(bool $multi = true, array $addresses = []): Quote
    {
        $website = $this->createStub(Website::class);
        $website->method('getCode')->willReturn('retail');
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(3);
        $store->method('getWebsite')->willReturn($website);
        $quote = new class ($store, $addresses) extends Quote {
            public function __construct(
                private readonly Store $fixtureStore,
                private readonly array $fixtureAddresses
            ) {
            }

            public function getStore(): Store
            {
                return $this->fixtureStore;
            }

            public function getAllItems(): array
            {
                throw new \LogicException('The fixture requires address-scoped items.');
            }

            public function getAllAddresses(): array
            {
                return $this->fixtureAddresses;
            }
        };
        return $quote->setStoreId(2)->setIsMultiShipping($multi)->setCustomerGroupId(0)->setCustomerIsGuest(true);
    }

    private function shipping(array $items = []): Address
    {
        $address = new class ($items) extends Address {
            public function __construct(private readonly array $fixtureItems)
            {
            }

            public function getAllItems(): array
            {
                return $this->fixtureItems;
            }
        };
        return $address->setAddressType(Address::TYPE_SHIPPING);
    }

    private function addressItem(
        int $productId,
        string $catalogSku,
        string $itemSku,
        string $type,
        float $qty,
        bool $virtual = false
    ): AddressItem {
        $product = new class ($itemSku) extends Product {
            public function __construct(private readonly string $displaySku)
            {
            }

            public function getSku(): string
            {
                return $this->displaySku;
            }
        };
        $product->setData(['sku' => $catalogSku, 'type_id' => $type]);
        $quoteItem = new class extends Item {
            public function __construct()
            {
            }
        };
        $quoteItem->setData(['product' => $product, 'product_type' => $type, 'is_virtual' => $virtual]);

        $item = new class extends AddressItem {
            public function __construct()
            {
            }
        };
        return $item->setData([
            'quote_item' => $quoteItem, 'sku' => $itemSku, 'product' => $product,
            'product_id' => $productId, 'qty' => $qty,
        ]);
    }
}
