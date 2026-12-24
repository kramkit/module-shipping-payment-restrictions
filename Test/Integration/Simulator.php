<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\RegressionSuite;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\Simulator;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

$storeId = filter_var($argv[2] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (($argv[1] ?? '') !== '--isolated' || count($argv) > 3 || $storeId === false || !is_file('app/bootstrap.php')) {
    throw new InvalidArgumentException('Run from an isolated Magento root with --isolated [store ID].');
}

require 'app/bootstrap.php';

$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objectManager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$repository = $objectManager->get(RuleRepository::class);
$initialRules = $repository->all();
if (array_intersect(array_column($initialRules, 'status'), ['active', 'preview'])) {
    throw new RuntimeException('Use an isolated Magento installation without active or preview rules.');
}
$store = $objectManager->get(StoreManagerInterface::class)->getStores()[$storeId] ?? null;
if ($store === null) {
    throw new RuntimeException('Choose an existing storefront store ID.');
}
$websiteId = (int)$store->getWebsiteId();
$simulator = $objectManager->get(Simulator::class);
$check = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Failed check: ' . $label);
    }
    fwrite(STDOUT, 'OK ' . $label . PHP_EOL);
};

$context = ['store_id' => $storeId, 'now' => '2026-12-24T13:00'];
$delivery = ['flatrate_flatrate', 'freeshipping_freeshipping'];
$methods = ['checkmo', 'banktransfer'];
$scenario = $context + [
    'shipping_codes' => implode(', ', $delivery),
    'payment_codes' => implode(', ', $methods),
];
$draft = [
    'name' => 'Limit payment for flat rate',
    'type' => 'payment',
    'methods' => '*',
    'action' => 'block',
    'groups' => [['match' => 'all', 'conditions' => [[
        'field' => 'shipping', 'operator' => 'in', 'value' => $delivery[0],
    ]]]],
];
$report = $simulator->compare($scenario, $draft);
$check($report['now'] === '2026-12-24 13:00', 'scenario time is normalized');
$expectedPairs = [
    ['code' => $delivery[0], 'eligible' => ['live' => true, 'proposed' => true], 'live' => $methods, 'proposed' => []],
    [
        'code' => $delivery[1], 'eligible' => ['live' => true, 'proposed' => true],
        'live' => $methods, 'proposed' => $methods,
    ],
];
$check($report['pairs'] === $expectedPairs, 'payment availability is evaluated per delivery in both scenarios');
$check($report['empty'] === [] && $report['stranded'] === [$delivery[0]], 'only the eligible flat rate is stranded');
$check(
    array_column($report['rows'], 'live') === array_fill(0, 4, false)
    && array_column($report['rows'], 'proposed') === array_fill(0, 4, false),
    'method rows evaluate the supplied cart before assigning a candidate delivery'
);

$company = $draft;
$company['methods'] = 'check*';
$company['groups'][0]['conditions'] = [
    ['field' => 'company_role_id', 'operator' => 'in', 'value' => '7,8'],
    ['field' => 'company_user_status', 'operator' => 'in', 'value' => 'active'],
    ['field' => 'company_status', 'operator' => 'in', 'value' => 'Pending, APPROVED'],
    ['field' => 'company_admin', 'operator' => 'in', 'value' => 'no'],
];
$buyer = $scenario + [
    'company_role_id' => '3,007', 'company_status' => 'Approved', 'company_admin' => 'no',
    'company_user_status' => 'active',
];
$check(
    array_column($simulator->compare($buyer, $company)['pairs'], 'proposed') === [['banktransfer'], ['banktransfer']],
    'approved company buyer with a matching role sees the same choices in both delivery rows'
);
foreach (['company_admin' => 'yes', 'company_role_id' => '17', 'company_user_status' => 'inactive'] as $key => $value) {
    $result = $simulator->compare([$key => $value] + $buyer, $company);
    $check($result['pairs'][0]['proposed'] === $methods, 'company exception for ' . $key);
}
$invalid = ['company_admin' => '1', 'company_role_id' => '0', 'company_status' => '*', 'company_user_status' => 'a'];
foreach ($invalid as $key => $value) {
    try {
        $simulator->compare([$key => $value] + $buyer, $company);
        throw new RuntimeException('Accepted invalid company data.');
    } catch (LocalizedException $error) {
        $check(true, 'reject invalid scenario ' . $key);
    }
}

$byPrice = $draft;
$byPrice['groups'][0]['conditions'][0] = ['field' => 'grand_total', 'operator' => 'gte', 'value' => '100'];
$priced = $scenario + [
    'shipping' => $delivery[0],
    'grand_total' => '90',
    'shipping_totals' => [$delivery[0] => ['shipping_cost' => 15, 'grand_total' => 105]],
];
$report = $simulator->compare($priced, $byPrice);
$check(
    $report['stranded'] === [$delivery[0]] && $report['pairs'][1]['proposed'] === $methods
    && $report['empty'] === ['payment'],
    'method-specific totals affect the selected option and never leak into other matrix rows'
);

$suite = new RegressionSuite();
$case = [
    'name' => 'Shipping charge threshold', 'scenario' => $priced,
    'expect' => ['shipping' => array_reverse($delivery), 'payment' => [], 'pairs' => [$delivery[1] => $methods]],
];
$result = $suite->run($simulator, [$case], $byPrice);
$check($result['passed'] && $result['has_empty'], 'suite compares unordered sets and separates empty warnings');
$case['expect']['payment'] = ['checkmo'];
$case['expect']['pairs'][$delivery[1]] = ['banktransfer'];
$result = $suite->run($simulator, [$case], $byPrice);
$changes = $result['cases'][0]['changes'];
$check(
    !$result['passed'] && $changes['payment']['missing'] === ['checkmo']
    && $changes['pairs.' . $delivery[1]]['unexpected'] === ['checkmo'],
    'suite detects both lost methods and unexpected methods in a delivery matrix'
);

$deliveryDraft = ['name' => 'Restrict flat rate', 'type' => 'shipping', 'methods' => $delivery[0], 'action' => 'block'];
$report = $simulator->compare($scenario, $deliveryDraft);
$rows = array_column($report['rows'], null, 'code');
$check(
    $rows[$delivery[0]]['live'] === false && $rows[$delivery[0]]['proposed'] === true
    && $rows[$delivery[0]]['winner'] === $deliveryDraft['name'],
    'shipping proposal changes the flat-rate method only in proposed results'
);
$check($report['pairs'][0] === [
    'code' => $delivery[0], 'eligible' => ['live' => true, 'proposed' => false], 'live' => $methods, 'proposed' => [],
] && $report['pairs'][1]['proposed'] === $methods, 'blocked delivery is excluded from proposed payment evaluation');
$check($report['stranded'] === [], 'blocked delivery is not reported as stranded');
$report = $simulator->compare(['shipping_codes' => $delivery[0]] + $scenario, $deliveryDraft);
$check($report['empty'] === ['shipping'] && $report['stranded'] === [], 'all shipping blocked is reported separately');

$paymentContext = $context + ['payment_codes' => 'checkmo'];
$items = [
    ['sku' => 'reserve-linen', 'tax_class' => '2', 'line_qty' => '2.5', 'line_price' => '40', 'backorder' => 'yes'],
    ['sku' => 'standard-cotton', 'tax_class' => '4', 'line_qty' => '2.5', 'line_price' => '60', 'backorder' => 'no'],
];
$history = [
    '30:complete' => ['order_count' => '3'],
    '90:processing' => ['order_sales' => '180.25'],
];
$cart = $paymentContext + ['items' => $items, 'history' => $history, 'order_count' => '3', 'order_sales' => '180.25'];
$cartDraft = [
    'name' => 'Review grouped products and purchase history',
    'type' => 'payment', 'methods' => 'checkmo', 'action' => 'block',
    'groups' => [
        ['match' => 'all', 'conditions' => [
            ['field' => 'line_count', 'operator' => 'eq', 'value' => '2'],
            ['field' => 'qty', 'operator' => 'eq', 'value' => '5'],
            ['field' => 'order_count', 'operator' => 'eq', 'value' => '3', 'days' => 30, 'statuses' => 'complete'],
            [
                'field' => 'order_sales', 'operator' => 'eq', 'value' => '180.25',
                'days' => 90, 'statuses' => 'processing',
            ],
        ]],
        ['scope' => 'amount', 'operator' => 'eq', 'value' => '100', 'match' => 'all', 'conditions' => [
            ['field' => 'sku', 'operator' => 'in', 'value' => 'reserve-*'],
            ['field' => 'tax_class', 'operator' => 'in', 'value' => '2'],
            ['field' => 'backorder', 'operator' => 'in', 'value' => 'yes'],
        ]],
    ],
];
$report = $simulator->compare($cart, $cartDraft);
$check(
    $report['rows'][0]['live'] === false && $report['rows'][0]['proposed'] === true
    && $report['empty'] === ['payment'],
    'product rows supply cart quantity and grouped base subtotal alongside separate history windows'
);
$items[0]['tax_class'] = '4';
$items[1]['tax_class'] = '2';
$report = $simulator->compare(['items' => $items] + $cart, $cartDraft);
$check($report['rows'][0]['proposed'] === false, 'conditions on different products cannot satisfy an item group');
unset($history['90:processing']);
$report = $simulator->compare(['history' => $history] + $cart, $cartDraft);
$check($report['rows'][0]['proposed'] === false, 'lifetime values cannot replace a missing history window');

$adminDraft = [
    'name' => 'Restrict cheque for this admin website',
    'type' => 'payment', 'methods' => 'checkmo', 'action' => 'block',
    'websites' => [$websiteId], 'stores' => [$storeId], 'channel' => 'admin',
];
$adminContext = ['channel' => 'admin'] + $paymentContext;
$report = $simulator->compare($adminContext, $adminDraft);
$check($report['rows'][0]['proposed'] === true, 'simulator resolves the selected store website and admin channel');
$report = $simulator->compare($paymentContext, $adminDraft);
$check($report['rows'][0]['trace'][0]['result'] === 'channel', 'storefront does not match the admin draft');
$otherWebsite = $websiteId === 1 ? 2 : 1;
$report = $simulator->compare($adminContext, ['websites' => [$otherWebsite]] + $adminDraft);
$check($report['rows'][0]['trace'][0]['result'] === 'store', 'a different website does not match the draft');

$zoneDraft = ['name' => 'Local delivery zone', 'type' => 'zone', 'areas' => [
    ['mode' => 'include', 'country' => 'CA', 'region' => 'QC'],
    ['mode' => 'exclude', 'country' => 'CA', 'postcode' => 'H2K*'],
]];
$zoneContext = $context + ['country' => 'CA', 'region' => 'Québec, QC'];
foreach (['G1R 4S9' => true, 'H2K 1A1' => false, '' => null] as $postcode => $expected) {
    $report = $simulator->compare(['postcode' => $postcode] + $zoneContext, $zoneDraft);
    $check(
        array_key_exists('zone_match', $report) && $report['zone_match'] === $expected
        && $report['rows'] === [] && $report['empty'] === [] && $report['pairs'] === [] && $report['stranded'] === [],
        'zone draft works without candidate methods for ' . ($postcode === '' ? 'an incomplete address' : $postcode)
    );
}

$codes = array_map(static fn (int $number): string => 'test_' . $number, range(1, 51));
$report = $simulator->compare(['payment_codes' => implode(',', array_slice($codes, 0, 50))] + $context);
$check(count($report['rows']) === 50, 'a list of exactly 50 candidate methods is accepted');
$line = ['sku' => 'sample', 'line_qty' => '1'];
$report = $simulator->compare(['items' => array_fill(0, 100, $line)] + $paymentContext);
$check(count($report['rows']) === 1, 'a scenario with exactly 100 product lines is accepted');

$invalid = [
    'no candidate methods' => [$context, 'Enter at least one candidate method for this scenario.'],
    'wildcard candidate code' => [
        ['payment_codes' => 'check*'] + $context, 'Use exact candidate codes without wildcards.',
    ],
    'more than 50 candidate codes' => [
        ['payment_codes' => implode(',', $codes)] + $context, 'Use up to 50 method codes for each list.',
    ],
    'oversized candidate code list' => [
        ['shipping_codes' => str_repeat('a', 2049)] + $paymentContext, 'Use up to 50 method codes for each list.',
    ],
    'missing store' => [['store_id' => ''] + $paymentContext, 'Choose a store view for the simulation.'],
    'invalid calendar date' => [
        ['now' => '2026-02-30T13:00'] + $paymentContext, 'Enter a valid local date and time for this store.',
    ],
    'more than 100 product lines' => [
        ['items' => array_fill(0, 101, $line)] + $paymentContext, 'Use a list of up to 100 product lines.',
    ],
    'empty product line' => [['items' => [[]]] + $paymentContext, 'Enter product facts for each line.'],
    'non-finite number' => [
        ['subtotal' => '1e400'] + $paymentContext, 'Use a non-negative number for %1.',
    ],
    'malformed history window' => [
        ['history' => ['30:complete' => 3]] + $paymentContext, 'Check the order totals for each period.',
    ],
];
foreach ($invalid as $label => [$input, $expected]) {
    $actual = null;
    try {
        $simulator->compare($input);
    } catch (LocalizedException $exception) {
        $actual = $exception->getRawMessage();
    }
    $check($actual === $expected, 'rejects ' . $label);
}

$check($repository->all() === $initialRules, 'all simulations leave stored rules unchanged');
