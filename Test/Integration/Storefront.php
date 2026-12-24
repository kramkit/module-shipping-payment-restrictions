<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (
    ($argv[1] ?? '') !== '--isolated' || empty($argv[2])
    || !ctype_digit($argv[3] ?? '') || (int)$argv[3] < 1 || !in_array($argv[4] ?? null, ['hyva', 'luma'], true)
) {
    throw new InvalidArgumentException('On a test store supply --isolated SIMPLE-SKU STORE-ID hyva|luma.');
}

require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$store = $om->get(StoreManagerInterface::class)->getStore((int)$argv[3]);
$base = rtrim($store->getBaseUrl(), '/');
$host = parse_url($base, PHP_URL_HOST);
$port = parse_url($base, PHP_URL_PORT) ?: 80;
if (!$host || gethostbyname($host) !== '127.0.0.1' || parse_url($base, PHP_URL_SCHEME) !== 'http') {
    throw new RuntimeException('Use a local HTTP store on IPv4 loopback.');
}
$sku = $argv[2];
$hyva = $argv[4] === 'hyva';
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$repository = $om->get(RuleRepository::class);
$validator = $om->get(RuleValidator::class);
$carts = $om->get(CartRepositoryInterface::class);
$product = $om->get(ProductRepositoryInterface::class)->get($sku, false, $store->getId());
if ($repository->all() || $product->getTypeId() !== 'simple') {
    throw new RuntimeException('Use an empty rule library and a simple test product.');
}
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Failed check: ' . $label);
    }
    fwrite(STDOUT, 'OK ' . $label . PHP_EOL);
};
$client = static function () use ($host, $port): CurlHandle {
    $handle = curl_init();
    curl_setopt_array($handle, [
        CURLOPT_HEADER => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '',
        CURLOPT_RESOLVE => ["$host:$port:127.0.0.1"], CURLOPT_TIMEOUT => 45, CURLOPT_COOKIEFILE => '',
    ]);
    return $handle;
};
$request = static function (
    CurlHandle $client,
    string $path,
    ?array $data = null,
    bool $ajax = false
) use ($base): array {
    curl_setopt_array($client, [
        CURLOPT_URL => $base . $path,
        CURLOPT_HTTPHEADER => $ajax ? ['X-Requested-With: XMLHttpRequest'] : [],
        CURLOPT_REFERER => $base . '/checkout/cart/',
    ]);
    if ($data !== null) {
        curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($data));
    } else {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    }
    $result = curl_exec($client);
    if ($result === false) {
        throw new RuntimeException('Local store request failed.');
    }
    $size = curl_getinfo($client, CURLINFO_HEADER_SIZE);
    return [
        curl_getinfo($client, CURLINFO_RESPONSE_CODE), substr($result, $size), substr($result, 0, $size),
    ];
};
$formKey = static function (CurlHandle $client) use ($request): string {
    [, $html] = $request($client, '/checkout/cart/');
    foreach (curl_getinfo($client, CURLINFO_COOKIELIST) as $cookie) {
        $fields = explode("\t", $cookie);
        if (($fields[5] ?? '') === 'form_key') {
            return $fields[6];
        }
    }
    if (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $html, $match)) {
        return $match[1];
    }
    throw new RuntimeException('The cart did not provide a form key.');
};
$guest = $client();
$other = $client();
$key = $formKey($guest);
$secondKey = $formKey($other);
$notice = static function (CurlHandle $client, array $data, int $expected = 200) use ($request): array {
    [$status, $body, $headers] = $request($client, '/kramkitrestrictions/checkout/notices/', $data, true);
    if ($status !== $expected || stripos($headers, 'no-store') === false) {
        throw new RuntimeException('Unexpected notice response status or cache policy.');
    }
    return json_decode($body, true, 8, JSON_THROW_ON_ERROR)['messages'];
};
$check($notice($guest, ['form_key' => 'invalid-key'], 400) === [], 'invalid form key rejected');
$check($notice($guest, ['form_key' => $key]) === [], 'empty guest receives a private empty response');
$quotes = $resource->getTableName('quote');
$last = (int)$db->fetchOne($db->select()->from($quotes, 'entity_id')->order('entity_id DESC')->limit(1));
$rules = [];
$quoteId = null;
try {
    $request($guest, '/checkout/cart/add/', ['form_key' => $key, 'product' => $product->getId(), 'qty' => 1], true);
    [, $body] = $request($guest, '/customer/section/load/?sections=cart&force_new_section_timestamp=true', null, true);
    $items = json_decode($body, true, 32, JSON_THROW_ON_ERROR)['cart']['items'];
    $check(
        count($items) === 1 && (int)$items[0]['product_id'] === (int)$product->getId(),
        'the isolated guest cart contains the test product'
    );
    $quoteId = (int)$db->fetchOne($db->select()->from($resource->getTableName('quote_item'), 'quote_id')
        ->where('item_id = ?', $items[0]['item_id'])->where('quote_id > ?', $last)->where('sku = ?', $sku));
    $check($quoteId > $last, 'cart ownership identified by the new session item');
    [, $native] = $request($guest, '/checkout/cart/');
    $check(!str_contains($native, 'kramkit-rate-guard'), 'an empty library leaves native rates alone');
    $common = [
        'name' => 'Storefront ' . bin2hex(random_bytes(6)), 'status' => 'active', 'action' => 'block',
        'stores' => [(int)$store->getId()],
        'groups' => [['match' => 'all', 'conditions' => [
            ['field' => 'sku', 'operator' => 'in', 'value' => $sku],
            ['field' => 'postcode', 'operator' => 'in', 'value' => '90210'],
        ]]],
    ];
    $reason = 'No delivery to Zürich & Basel.';
    $rules[] = $repository->save($validator->validate([
        'type' => 'shipping', 'methods' => 'flatrate_flatrate', 'display' => 'unavailable', 'message' => $reason,
    ] + $common), 0, 0, 0);
    foreach (['/checkout/cart/', '/checkout/'] as $path) {
        [$status, $html] = $request($guest, $path);
        $check(
            $status === 200 && str_contains($html, 'class="kramkit-rate-guard"')
            && (bool)preg_match('~<script\b[^>]*\bsrc="[^"]*/hyva-notices\.js"~i', $html) === $hyva,
            'theme scripts and unavailable-rate handling on ' . $path
        );
        $fallback = $path === '/checkout/' && $hyva;
        $check(
            str_contains($html, 'class="kramkit-restriction-notices"') === $fallback
            && str_contains(html_entity_decode($html), '"unavailable":true') === $fallback,
            'the checkout fallback only renders where native error rows are hidden'
        );
    }
    $data = ['form_key' => $key, 'shipping' => ['country_id' => 'US', 'postcode' => '90210']];
    $check(!$notice($guest, $data), 'standard estimate does not duplicate native error rows');
    $check($notice($guest, $data + ['include_unavailable' => '1']) === [$reason], 'fallback returns a Unicode reason');
    $rules[] = $repository->save($validator->validate([
        'type' => 'payment', 'methods' => 'checkmo', 'display' => 'notice', 'message' => 'Choose another {method}.',
    ] + $common), 0, 0, 0);
    $check($notice($guest, $data) === ['Choose another checkmo.'], 'payment notice uses the projected destination');
    $check(!$notice($other, ['form_key' => $secondKey] + $data), 'independent guest cannot receive this cart notice');
    $data['shipping']['postcode'] = '99501';
    $check(!$notice($guest, $data + ['include_unavailable' => '1']), 'changing postcode removes both notices');
} finally {
    foreach ($rules as $rule) {
        $repository->delete($rule['id'], $rule['revision']);
    }
    if ($quoteId && $quoteId > $last) {
        $cart = $carts->get($quoteId);
        $lines = $cart->getAllItems();
        if ($cart->getCustomerId() || count($lines) !== 1 || (int)$lines[0]->getId() !== (int)$items[0]['item_id']) {
            throw new RuntimeException('The test cart changed. Review it manually.');
        }
        $carts->delete($cart);
    }
    $check(
        !$repository->all() && (!$quoteId || !$db->fetchOne(
            $db->select()->from($quotes, 'entity_id')->where('entity_id = ?', $quoteId)
        )),
        'guest cart and temporary rules removed'
    );
}
