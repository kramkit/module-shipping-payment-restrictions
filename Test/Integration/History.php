<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Model\ResourceModel\Attribute\CollectionFactory;
use Magento\Customer\Model\ResourceModel\CustomerRepository;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Stdlib\DateTime\DateTime as Clock;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (array_slice($argv, 1) !== ['--isolated'] || !is_file('app/bootstrap.php')) {
    throw new InvalidArgumentException('Run with --isolated from a local Magento root.');
}

require 'app/bootstrap.php';

$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$connection = $objectManager->get(ResourceConnection::class)->getConnection();
$suffix = bin2hex(random_bytes(8));
$orderTable = 'history_orders_' . $suffix;
$storeTable = 'history_stores_' . $suffix;
$tables = ['sales_order' => $orderTable, 'store' => $storeTable];

$resource = new class ($connection, $tables) extends ResourceConnection {
    public int $connectionRequests = 0;

    public function __construct(private readonly AdapterInterface $connection, private readonly array $tables)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION): AdapterInterface
    {
        ++$this->connectionRequests;
        return $this->connection;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION): string
    {
        return $this->tables[$modelEntity] ?? throw new RuntimeException('History requested a non-fixture table.');
    }
};
$attributes = new class extends CollectionFactory {
    public function __construct()
    {
    }

    public function create(array $data = []): never
    {
        throw new RuntimeException('History requested customer attributes.');
    }
};
$customers = new class extends CustomerRepository {
    public function __construct()
    {
    }

    public function get($email, $websiteId = null): never
    {
        throw new RuntimeException('History looked up a customer by email.');
    }

    public function getById($customerId): never
    {
        throw new RuntimeException('History loaded a customer account.');
    }
};
$context = new class implements UserContextInterface {
    public int $id = 42;
    public int $type = self::USER_TYPE_CUSTOMER;

    public function getUserId(): int
    {
        return $this->id;
    }

    public function getUserType(): int
    {
        return $this->type;
    }
};
$clock = new class extends Clock {
    public function __construct()
    {
    }

    public function gmtTimestamp($input = null): int
    {
        return gmmktime(12, 0, 0, 1, 10, 2026);
    }
};
$builder = new CustomerFacts($attributes, $customers, $context, $resource, $clock);

$quote = new class {
    public function __invoke(
        int $website,
        int $customer = 42,
        string $currency = 'USD',
        bool $guest = false
    ): Quote {
        $store = new class ($website) extends Store {
            public function __construct(private readonly int $fixtureWebsite)
            {
            }

            public function getWebsiteId(): int
            {
                return $this->fixtureWebsite;
            }
        };
        $quote = new class ($store) extends Quote {
            public function __construct(private readonly Store $fixtureStore)
            {
            }

            public function getStore(): Store
            {
                return $this->fixtureStore;
            }
        };
        return $quote->setData([
            'customer_id' => $customer,
            'customer_is_guest' => $guest,
            'customer_email' => 'checkout@example.test',
            'base_currency_code' => $currency,
        ]);
    }
};

$check = static function (mixed $expected, mixed $actual, string $label): void {
    if ($expected !== $actual) {
        throw new RuntimeException($label . "\nExpected " . var_export($expected, true)
            . "\nReceived " . var_export($actual, true));
    }
};
$fields = array_fill_keys([
    'logged_in', 'customer_id', 'order_count', 'order_sales', 'completed_orders', 'completed_sales',
    'last_order_days',
], true);
$windows = [
    'recent_statuses' => ['days' => 30, 'statuses' => ['processing', 'packaged']],
    'recent_statuses_reordered' => ['days' => 30, 'statuses' => ['packaged', 'processing', 'processing']],
    'recent_all' => ['days' => 30, 'statuses' => []],
    'complete_status' => ['days' => 0, 'statuses' => ['complete']],
    'lifetime' => ['days' => 0, 'statuses' => []],
];

try {
    $connection->createTemporaryTable(
        $connection->newTable($storeTable)
            ->addColumn('store_id', Table::TYPE_SMALLINT, null, [], 'Store ID')
            ->addColumn('website_id', Table::TYPE_SMALLINT, null, [], 'Website ID')
            ->setComment('Isolated store fixture')
    );
    $connection->createTemporaryTable(
        $connection->newTable($orderTable)
            ->addColumn('store_id', Table::TYPE_SMALLINT, null, [], 'Store ID')
            ->addColumn('customer_id', Table::TYPE_INTEGER, null, [], 'Customer ID')
            ->addColumn('customer_is_guest', Table::TYPE_SMALLINT, null, [], 'Guest flag')
            ->addColumn('state', Table::TYPE_TEXT, 32, [], 'Order state')
            ->addColumn('status', Table::TYPE_TEXT, 32, [], 'Order status')
            ->addColumn('base_currency_code', Table::TYPE_TEXT, 3, [], 'Base currency code')
            ->addColumn('base_grand_total', Table::TYPE_DECIMAL, '12,4', [], 'Base grand total')
            ->addColumn('created_at', Table::TYPE_DATETIME, null, [], 'Order creation time')
            ->setComment('Isolated order fixture')
    );
    $connection->insertArray($storeTable, ['store_id', 'website_id'], [[101, 501], [102, 501], [103, 502]]);
    $connection->insertArray($orderTable, [
        'store_id', 'customer_id', 'customer_is_guest', 'state', 'status', 'base_currency_code',
        'base_grand_total', 'created_at',
    ], [
        [101, 42, 0, 'complete', 'packaged', 'USD', '50.25', '2026-01-08 12:00:00'],
        [102, 42, 0, 'complete', 'complete', 'EUR', '90.00', '2026-01-06 12:00:00'],
        [101, 42, 0, 'processing', 'processing', 'USD', '20.75', '2025-12-11 12:00:00'],
        [101, 42, 0, 'processing', 'processing', 'USD', '5.00', '2025-12-11 11:59:59'],
        [102, 42, null, 'complete', 'complete', 'USD', '100.00', '2025-10-01 12:00:00'],
        [102, 42, 0, 'canceled', 'canceled', 'USD', '13.00', '2026-01-07 12:00:00'],
        [102, 42, 1, 'complete', 'complete', 'USD', '999.00', '2026-01-10 12:00:00'],
        [101, 43, 0, 'complete', 'complete', 'USD', '999.00', '2026-01-10 12:00:00'],
        [103, 42, 0, 'complete', 'complete', 'USD', '77.00', '2026-01-09 12:00:00'],
        [104, 42, 0, 'complete', 'complete', 'USD', '999.00', '2026-01-10 12:00:00'],
        [101, null, 1, 'complete', 'complete', 'USD', '999.00', '2026-01-10 12:00:00'],
    ]);

    $guardFields = $fields + ['email_domain' => true, 'customer_website' => true];
    $guardFacts = ['email_domain' => 'example.test', 'logged_in' => 'no'];
    $check($guardFacts, $builder->build($quote(501, guest: true), $guardFields, $windows), 'Guest quote guard');
    $check($guardFacts, $builder->build($quote(501, 43), $guardFields, $windows), 'Customer ID mismatch guard');
    $check($guardFacts, $builder->build($quote(501, 0), $guardFields, $windows), 'Missing customer ID guard');
    $context->type = UserContextInterface::USER_TYPE_GUEST;
    $check($guardFacts, $builder->build($quote(501), $guardFields, $windows), 'Guest user context guard');
    $check(0, $resource->connectionRequests, 'Identity guards ran before any history query');
    $context->type = UserContextInterface::USER_TYPE_CUSTOMER;

    $usd = [
        'logged_in' => 'yes', 'customer_id' => 42, 'order_count' => 6, 'order_sales' => 189.0,
        'last_order_days' => 2, 'completed_orders' => 3, 'completed_sales' => 150.25,
        'history' => [
            'recent_statuses' => ['order_count' => 2, 'order_sales' => 71.0],
            'recent_statuses_reordered' => ['order_count' => 2, 'order_sales' => 71.0],
            'recent_all' => ['order_count' => 4, 'order_sales' => 84.0],
            'complete_status' => ['order_count' => 2, 'order_sales' => 100.0],
            'lifetime' => ['order_count' => 6, 'order_sales' => 189.0],
        ],
    ];
    $check($usd, $builder->build($quote(501), $fields, $windows), 'Website, order status, and inclusive window');
    $check($usd, $builder->build($quote(501), $fields, $windows), 'Repeat request facts');
    $check(1, $resource->connectionRequests, 'Requested windows use one cached aggregate batch');

    $eur = $builder->build($quote(501, currency: 'EUR'), $fields, $windows);
    $check(6, $eur['order_count'], 'Lifetime order count across base currencies');
    $check(3, $eur['completed_orders'], 'Completed order count across base currencies');
    $check(90.0, $eur['order_sales'], 'Lifetime sales in current base currency');
    $check(90.0, $eur['completed_sales'], 'Completed sales in current base currency');
    $check(['order_count' => 2, 'order_sales' => 0.0], $eur['history']['recent_statuses'], 'Window currency scope');
    $check([
        'logged_in' => 'yes', 'customer_id' => 42, 'order_count' => 1, 'order_sales' => 77.0,
        'last_order_days' => 1, 'completed_orders' => 1, 'completed_sales' => 77.0,
    ], $builder->build($quote(502), $fields), 'Second website with the same customer and currency');

    $context->id = 44;
    $check([
        'logged_in' => 'yes', 'customer_id' => 44, 'order_count' => 0, 'order_sales' => 0.0,
        'last_order_days' => null, 'completed_orders' => 0, 'completed_sales' => 0.0,
    ], $builder->build($quote(501, 44), $fields), 'Registered account with no order history');

    $context->type = UserContextInterface::USER_TYPE_ADMIN;
    $context->id = 7;
    $builder->_resetState();
    $check($usd, $builder->build($quote(501), $fields, $windows), 'Admin assigned quote after request reset');
    $check(5, $resource->connectionRequests, 'History cache key scopes and request reset');
} finally {
    try {
        $connection->dropTemporaryTable($orderTable);
    } finally {
        $connection->dropTemporaryTable($storeTable);
    }
}

fwrite(STDOUT, "Isolated history integration checks passed and temporary tables were dropped.\n");
