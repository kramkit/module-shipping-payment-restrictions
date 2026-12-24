<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (($argv[1] ?? '') !== '--isolated' || empty($argv[2])) {
    throw new InvalidArgumentException('On an isolated local installation supply --isolated SIMPLE-SKU [store ID].');
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('webapi_rest');
$store = $om->get(StoreManagerInterface::class)->getStore((int)($argv[3] ?? 1));
$base = rtrim($store->getBaseUrl(), '/');
$host = parse_url($base, PHP_URL_HOST);
if (!$host || gethostbyname($host) !== '127.0.0.1' || parse_url($base, PHP_URL_SCHEME) !== 'http') {
    throw new RuntimeException('Use a local HTTP test store on IPv4 loopback.');
}
$port = parse_url($base, PHP_URL_PORT) ?: 80;
$repository = $om->get(RuleRepository::class);
$validator = $om->get(RuleValidator::class);
$carts = $om->get(CartRepositoryInterface::class);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($repository->all(true)) {
    throw new RuntimeException('Use a store without active restrictions.');
}
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Failed check: ' . $label);
    }
    fwrite(STDOUT, 'OK ' . $label . PHP_EOL);
};
$http = static function (string $path, ?array $body = null, bool $rejection = false) use ($host, $port, $base, $store) {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_PROXY => '',
        CURLOPT_RESOLVE => ["$host:$port:127.0.0.1"],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Store: ' . $store->getCode()],
    ]);
    if ($body !== null && str_ends_with($path, '/selected-payment-method')) {
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PUT');
    }
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object)$body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $data = json_decode((string)$raw, true, 64, JSON_THROW_ON_ERROR);
    if ($path === '/graphql' && $rejection) {
        if (
            $status === 200 && !empty($data['errors']) && !in_array(
                'internal',
                array_column(array_column($data['errors'], 'extensions'), 'category'),
                true
            )
        ) {
            return $data;
        }
        throw new RuntimeException('A restricted GraphQL selection must return a handled error.');
    }
    if ($rejection ? ($status < 400 || $status >= 500) : ($status !== 200 || isset($data['errors']))) {
        throw new RuntimeException('Unexpected response ' . $status . ' ' .
            ($data['message'] ?? $data['errors'][0]['message'] ?? 'Check local logs.'));
    }
    return $data;
};
$root = '/rest/' . $store->getCode() . '/V1/guest-carts';
$sku = $argv[2];
$address = [
    'country_id' => 'US', 'region_id' => 12, 'region' => 'California', 'postcode' => '94105',
    'city' => 'San Francisco', 'street' => ['100 Test Street'], 'firstname' => 'Jean', 'lastname' => 'Example',
    'telephone' => '5550100', 'email' => 'checkout@example.test',
];
$rules = [];
$mask = $http($root, []);
try {
    $id = $om->get(MaskedQuoteIdToQuoteIdInterface::class)->execute($mask);
    $cart = $root . '/' . $mask;
    $http($cart . '/items', ['cartItem' => ['sku' => $sku, 'qty' => 1, 'quote_id' => $mask]]);
    $estimateRates = static fn(array $data): array => $http($cart . '/estimate-shipping-methods', ['address' => $data]);
    $estimates = static fn(array $data): array => array_column($estimateRates($data), 'carrier_code');
    $otherAddress = ['postcode' => '90210'] + $address;
    $methodCode = static fn(array $rate): string => $rate['carrier_code'] . '_' . ($rate['method_code'] ?? '');
    $indexRates = static fn(array $rates): array => array_combine(array_map($methodCode, $rates), $rates);
    $shipping = ['addressInformation' => [
        'shipping_address' => $address, 'billing_address' => $address,
        'shipping_carrier_code' => 'flatrate', 'shipping_method_code' => 'flatrate',
    ]];
    $check(in_array('flatrate', $estimates($address), true), 'native REST flat rate');
    $available = $http($cart . '/shipping-information', $shipping);
    $check(in_array('checkmo', array_column($available['payment_methods'], 'code'), true), 'native REST payment');
    $http($cart . '/selected-payment-method', ['method' => ['method' => 'checkmo']]);
    $check(
        ($http($cart . '/selected-payment-method')['method'] ?? '') === 'checkmo',
        'native REST selected payment'
    );
    $baseline = $indexRates($estimateRates($address));
    $otherBaseline = $indexRates($estimateRates($otherAddress));
    $graphql = static fn() => $http('/graphql', [
        'query' => 'query ($id: String!) { cart(cart_id: $id) { available_payment_methods { code }
            selected_payment_method { code }
            shipping_addresses { selected_shipping_method { carrier_code method_code }
            available_shipping_methods { carrier_code method_code available error_message } } } }',
        'variables' => ['id' => $mask],
    ])['data']['cart'];
    $hasRate = static fn($data) => in_array('flatrate', array_column(
        $data['shipping_addresses'][0]['available_shipping_methods'],
        'carrier_code'
    ), true);
    $hasPay = static fn($data) => in_array('checkmo', array_column($data['available_payment_methods'], 'code'), true);
    $before = $graphql();
    $check($hasRate($before) && $hasPay($before), 'native GraphQL methods');
    $check(
        ($before['selected_payment_method']['code'] ?? '') === 'checkmo'
        && ($before['shipping_addresses'][0]['selected_shipping_method']['carrier_code'] ?? '') === 'flatrate',
        'GraphQL selected methods are present before restrictions'
    );
    $definitions = [];
    foreach (['payment' => 'checkmo', 'shipping' => 'flatrate_flatrate'] as $type => $code) {
        $definitions[$type] = $validator->validate([
            'name' => 'API test ' . bin2hex(random_bytes(6)),
            'type' => $type, 'status' => 'active', 'methods' => $code, 'action' => 'block',
            'stores' => [(int)$store->getId()], 'message' => 'Test selection restricted.',
            'groups' => [['match' => 'all', 'conditions' => [
                ['field' => 'sku', 'operator' => 'in', 'value' => $sku],
                ['field' => 'postcode', 'operator' => 'in', 'value' => $address['postcode']],
            ]]],
        ]);
        $rules[] = $repository->save($definitions[$type], 0, 0, 0);
    }
    $check(!in_array('flatrate', $estimates($address), true), 'REST rate restricted');
    $check(in_array('flatrate', $estimates($otherAddress), true), 'REST postcode restores rate');
    $check(!in_array('checkmo', array_column($http($cart . '/payment-methods'), 'code'), true), 'Payment restricted');
    $check(
        !in_array('flatrate', array_column($http($cart . '/shipping-methods'), 'carrier_code'), true),
        'REST saved-address rate list rejects the blocked carrier'
    );
    $after = $graphql();
    $check(!$hasRate($after) && !$hasPay($after), 'GraphQL shipping and payment restricted');
    $check(
        $after['shipping_addresses'][0]['selected_shipping_method'] === null,
        'GraphQL stale shipping selection is cleared even when another carrier remains'
    );
    $check(
        $after['selected_payment_method'] === null,
        'GraphQL stale payment selection is no longer offered'
    );
    $check(empty($http($cart . '/selected-payment-method')), 'REST stale payment selection is cleared');
    $methodMutation = 'mutation ($id: String!) {
        setShippingMethodsOnCart(input: {cart_id: $id, shipping_methods: [{
            carrier_code: "flatrate", method_code: "flatrate"
        }]}) { cart { id } } }';
    $paymentMutation = 'mutation ($id: String!) {
        setPaymentMethodOnCart(input: {cart_id: $id, payment_method: {code: "checkmo"}}) { cart { id } } }';
    foreach (['shipping' => $methodMutation, 'payment' => $paymentMutation] as $target => $query) {
        $failure = $http('/graphql', ['query' => $query, 'variables' => ['id' => $mask]], true);
        $check(!empty($failure['errors'][0]['message']), 'GraphQL rejects restricted ' . $target . ' selection');
    }

    $rejectedPayment = $http($cart . '/selected-payment-method', ['method' => ['method' => 'checkmo']], true);
    $check(str_contains(json_encode($rejectedPayment), 'Test selection restricted.'), 'REST payment rejected');
    $rejected = $http($cart . '/shipping-information', $shipping, true);
    $check(str_contains(json_encode($rejected), 'Test selection restricted.'), 'REST shipping rejected');

    $storeReason = 'Use a different delivery option for the Zürich test store.';
    $unavailable = $validator->validate([
        'name' => 'Unavailable option test ' . bin2hex(random_bytes(6)),
        'priority' => 1,
        'display' => 'unavailable',
        'message' => 'Use a different delivery option.',
        'messages' => [(int)$store->getId() => $storeReason],
    ] + $definitions['shipping']);
    $rules[] = $repository->save($unavailable, 0, 0, 0);
    $rates = $indexRates($estimateRates($address));
    $flatRate = $rates['flatrate_flatrate'] ?? null;
    $check(
        ($flatRate['available'] ?? null) === false && ($flatRate['error_message'] ?? null) === $storeReason,
        'REST lists the restricted flat rate as unavailable with the store message'
    );
    $unavailableCart = $graphql();
    $graphRates = $indexRates($unavailableCart['shipping_addresses'][0]['available_shipping_methods']);
    $check(
        $graphRates['flatrate_flatrate']['available'] === false
        && $graphRates['flatrate_flatrate']['error_message'] === $storeReason,
        'GraphQL preserves the store reason and unavailable flag'
    );
    unset($rates['flatrate_flatrate'], $baseline['flatrate_flatrate']);
    $check($rates === $baseline, 'REST preserves other native options and prices');
    $check(
        $indexRates($estimateRates($otherAddress)) === $otherBaseline,
        'REST preserves native options for a nonmatching postcode'
    );
    $rejected = $http($cart . '/shipping-information', $shipping, true);
    $check(
        str_contains(json_encode($rejected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $storeReason),
        'REST rejects direct selection of the unavailable rate with the store message'
    );
    $check(
        $unavailableCart['shipping_addresses'][0]['selected_shipping_method'] === null,
        'a displayed unavailable option cannot remain selected in GraphQL'
    );
    if (
        !empty($baseline['freeshipping_freeshipping']['available'])
        && in_array('banktransfer', array_column($after['available_payment_methods'], 'code'), true)
    ) {
        $alternatives = [
            str_replace('flatrate', 'freeshipping', $methodMutation),
            str_replace('checkmo', 'banktransfer', $paymentMutation),
        ];
        foreach ($alternatives as $query) {
            $http('/graphql', ['query' => $query, 'variables' => ['id' => $mask]]);
        }
        $alternative = $graphql();
        $check(
            $alternative['shipping_addresses'][0]['selected_shipping_method']['carrier_code'] === 'freeshipping'
            && $alternative['selected_payment_method']['code'] === 'banktransfer',
            'GraphQL accepts both eligible alternatives while the original options remain restricted'
        );
    }
    $shipping['addressInformation']['shipping_address'] = $otherAddress;
    $restored = $http($cart . '/shipping-information', $shipping);
    $check(
        in_array('checkmo', array_column($restored['payment_methods'], 'code'), true),
        'saving the allowed address restores payment eligibility'
    );
    $http($cart . '/selected-payment-method', ['method' => ['method' => 'checkmo']]);
    $allowed = $graphql();
    $check(
        $allowed['shipping_addresses'][0]['selected_shipping_method']['carrier_code'] === 'flatrate'
        && $allowed['selected_payment_method']['code'] === 'checkmo',
        'REST selections are restored in GraphQL after a real address change'
    );
} finally {
    foreach ($rules as $saved) {
        $repository->delete($saved['id'], $saved['revision']);
    }
    if (isset($id)) {
        $carts->delete($carts->get($id));
    }
    $check(!$db->fetchOne($db->select()->from($resource->getTableName('quote_id_mask'), 'quote_id')
        ->where('masked_id = ?', $mask)) && !$repository->all(true), 'test cart mask and rules removed');
}
