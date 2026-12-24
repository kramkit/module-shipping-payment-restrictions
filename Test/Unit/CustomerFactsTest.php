<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use ArrayIterator;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\ResourceModel\Attribute\Collection;
use Magento\Customer\Model\ResourceModel\Attribute\CollectionFactory;
use Magento\Framework\Api\AttributeInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerFactsTest extends TestCase
{
    #[DataProvider('unverifiedAccounts')]
    public function testUnverifiedAccountsExposeOnlyCheckoutFacts(bool $guest, int $type, int $userId): void
    {
        $quote = $this->quote($guest, 0);
        $quote->setCustomerEmail('shopper@BÜCHER.Example');
        $user = $this->user($type, $userId);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::never())->method('getById');
        $attributes = $this->createMock(CollectionFactory::class);
        $attributes->expects(self::never())->method('create');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');

        $builder = new CustomerFacts($attributes, $customers, $user, $resource, $this->clock());
        $facts = $builder->build(
            $quote,
            array_fill_keys(['logged_in', 'email_domain', 'customer_id', 'customer:level', 'order_count'], true),
            ['recent' => ['days' => 30, 'statuses' => ['complete']]]
        );

        self::assertSame(['email_domain' => 'bücher.example', 'logged_in' => 'no'], $facts);
    }

    public static function unverifiedAccounts(): array
    {
        return [
            'guest quote containing an ID' => [true, UserContextInterface::USER_TYPE_CUSTOMER, 42],
            'different authenticated customer' => [false, UserContextInterface::USER_TYPE_CUSTOMER, 43],
            'guest API context' => [false, UserContextInterface::USER_TYPE_GUEST, 0],
        ];
    }

    public function testAdminQuoteUsesTheAssignedCustomerAndAllowedAttributeValues(): void
    {
        $quote = $this->quote(false, 1);
        $user = $this->user(UserContextInterface::USER_TYPE_ADMIN, 7);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn(7);
        $customer->method('getCreatedAt')->willReturn('2024-01-01 12:00:00');
        $customer->method('getDob')->willReturn('1990-01-11');
        $customer->method('getGender')->willReturn(2);
        $value = $this->createStub(AttributeInterface::class);
        $value->method('getValue')->willReturn('42, 66, 42');
        $customer->expects(self::once())->method('getCustomAttribute')->with('level')->willReturn($value);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::once())->method('getById')->with(42)->willReturn($customer);

        $attribute = new DataObject(['attribute_code' => 'level', 'frontend_input' => 'multiselect']);
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('where')
            ->with('(scope_table.is_visible IS NULL OR scope_table.is_visible = 1)')->willReturnSelf();
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setWebsite')->with(4)->willReturnSelf();
        $filters = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            static function ($field, $condition) use ($collection, &$filters): Collection {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$attribute]));
        $attributes = $this->createMock(CollectionFactory::class);
        $attributes->expects(self::once())->method('create')->willReturn($collection);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $builder = new CustomerFacts($attributes, $customers, $user, $resource, $this->clock());
        $facts = $builder->build($quote, array_fill_keys([
            'logged_in', 'customer_id', 'customer_website', 'account_days', 'registered', 'age', 'gender',
            'customer:level', 'customer:hidden',
        ], true));

        self::assertSame([
            'logged_in' => 'yes',
            'customer_id' => 42,
            'customer_website' => 7,
            'registered' => '2024-01-01',
            'account_days' => 740,
            'age' => 35,
            'gender' => '2',
            'customer:level' => ['42', '66'],
        ], $facts);
        self::assertSame([
            'main_table.is_user_defined' => 1,
            'additional_table.is_visible' => 1,
            'additional_table.is_system' => 0,
            'main_table.frontend_input' => ['in' => ['select', 'multiselect', 'boolean']],
        ], $filters);
    }

    public function testHistoryUsesWebsiteAndCurrencyScopesAndCachesNormalizedWindows(): void
    {
        $quote = $this->quote(false, 4);
        $user = $this->user(UserContextInterface::USER_TYPE_CUSTOMER, 42);
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteInto')->willReturnCallback(static function ($sql, $value): string {
            $quoted = array_map(static fn($part) => "'$part'", (array)$value);
            return str_replace('?', implode(', ', $quoted), $sql);
        });
        $select = $this->createMock(Select::class);
        $columns = [];
        $select->method('from')->willReturnCallback(
            static function ($tables, $expressions) use ($select, &$columns): Select {
                self::assertSame(['orders' => 'sales_order'], $tables);
                $columns[] = array_map(static fn($expression) => (string)$expression, $expressions);
                return $select;
            }
        );
        $select->expects(self::exactly(3))->method('joinInner')
            ->with(['stores' => 'store'], 'stores.store_id = orders.store_id', [])
            ->willReturnSelf();
        $predicates = [];
        $select->method('where')->willReturnCallback(
            static function ($expression, $value = null) use ($select, &$predicates): Select {
                $predicates[] = [$expression, $value];
                return $select;
            }
        );
        $db->method('select')->willReturn($select);
        $db->expects(self::exactly(3))->method('fetchRow')->with($select)->willReturn([
            'count_0' => '8', 'sales_0' => '300.00', 'last_order' => '2026-01-07 13:00:00',
            'count_1' => '4', 'sales_1' => '200.25', 'count_2' => '2', 'sales_2' => '61.00',
        ]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::exactly(3))->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::never())->method('getById');
        $attributes = $this->createMock(CollectionFactory::class);
        $attributes->expects(self::never())->method('create');
        $builder = new CustomerFacts($attributes, $customers, $user, $resource, $this->clock());
        $fields = array_fill_keys([
            'order_count', 'order_sales', 'last_order_days', 'completed_orders', 'completed_sales',
        ], true);
        $windows = [
            'recent' => ['days' => 30, 'statuses' => ['processing', 'complete']],
            'same' => ['days' => 30, 'statuses' => ['complete', 'processing', 'complete']],
            'all' => ['days' => 0, 'statuses' => []],
        ];

        $result = $builder->build($quote, $fields, $windows);
        self::assertSame([
            'order_count' => 8, 'order_sales' => 300.0, 'last_order_days' => 2,
            'completed_orders' => 4, 'completed_sales' => 200.25,
            'history' => [
                'recent' => ['order_count' => 2, 'order_sales' => 61.0],
                'same' => ['order_count' => 2, 'order_sales' => 61.0],
                'all' => ['order_count' => 8, 'order_sales' => 300.0],
            ],
        ], $result);
        self::assertSame($result, $builder->build($quote, $fields, $windows));
        $quote->setBaseCurrencyCode('EUR');
        $builder->build($quote, $fields, $windows);
        $builder->_resetState();
        $builder->build($quote, $fields, $windows);

        self::assertCount(7, $columns[0]);
        self::assertStringContainsString("orders.state = 'complete'", $columns[0]['count_1']);
        self::assertStringContainsString("orders.created_at >= '2025-12-11 12:00:00'", $columns[0]['count_2']);
        self::assertStringContainsString("orders.status IN ('complete', 'processing')", $columns[0]['count_2']);
        self::assertStringNotContainsString('base_currency_code', $columns[0]['count_2']);
        self::assertStringContainsString("orders.base_currency_code = 'GBP'", $columns[0]['sales_2']);
        self::assertStringContainsString("orders.base_currency_code = 'EUR'", $columns[1]['sales_2']);
        self::assertSame($columns[1], $columns[2]);
        self::assertSame(array_merge(...array_fill(0, 3, [
            ['orders.customer_id = ?', 42],
            ['stores.website_id = ?', 4],
            ['(orders.customer_is_guest = 0 OR orders.customer_is_guest IS NULL)', null],
        ])), $predicates);
    }

    private function quote(bool $guest, int $storeCalls): Quote
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(4);
        $quote = $this->createPartialMock(Quote::class, ['getStore']);
        $quote->expects(self::exactly($storeCalls))->method('getStore')->willReturn($store);
        $quote->setCustomerId(42)->setCustomerIsGuest($guest)->setBaseCurrencyCode('GBP');
        return $quote;
    }

    private function user(int $type, int $id): UserContextInterface
    {
        $user = $this->createStub(UserContextInterface::class);
        $user->method('getUserType')->willReturn($type);
        $user->method('getUserId')->willReturn($id);
        return $user;
    }

    private function clock(): DateTime
    {
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(gmmktime(12, 0, 0, 1, 10, 2026));
        return $clock;
    }
}
