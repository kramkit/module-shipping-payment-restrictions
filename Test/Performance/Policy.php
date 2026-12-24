<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (($argv[1] ?? '') !== '--isolated' || !is_file('app/bootstrap.php')) {
    throw new InvalidArgumentException('Run from a local Magento root with --isolated [store ID] [samples].');
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$store = $om->get(StoreManagerInterface::class)->getStore((int)($argv[2] ?? 1));
$samples = (int)($argv[3] ?? 31);
if (!$store->getId() || $samples < 10 || $samples > 250) {
    throw new InvalidArgumentException('Use a storefront store ID and between 10 and 250 samples.');
}

$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
$table = 'checkout_measurement_' . bin2hex(random_bytes(8));
$fixture = new class ($db, $table) extends ResourceConnection {
    public int $reads = 0;

    public function __construct(private readonly AdapterInterface $db, private readonly string $table)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION): AdapterInterface
    {
        ++$this->reads;
        return $this->db;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION): string
    {
        if ($modelEntity !== 'kramkit_restriction_rule') {
            throw new LogicException('Unexpected table request.');
        }
        return $this->table;
    }
};
$policy = $om->create(Policy::class, ['repository' => new RuleRepository($fixture)]);
if (!$policy->enabled((int)$store->getId())) {
    throw new RuntimeException('Enable restrictions in the test store.');
}
$quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)->setCustomerIsGuest(true)
    ->setCustomerGroupId(0)->setQuoteCurrencyCode('USD')->setBaseCurrencyCode('USD');
$address = $quote->getShippingAddress()->setCountryId('US')->setBaseSubtotal(140)
    ->setBaseSubtotalWithDiscount(120)->setBaseGrandTotal(145);
$codes = array_map(static fn(int $i) => 'local_service_' . $i, range(0, 19));
$validator = new RuleValidator();
$quantile = static function (array $times, float $p): float {
    sort($times, SORT_NUMERIC);
    return round($times[(int)ceil(count($times) * $p) - 1] / 1000000, 3);
};
$base = [
    'name' => 'Example', 'status' => 'active', 'type' => 'shipping', 'action' => 'block',
    'groups' => [['match' => 'all', 'conditions' => [
        ['field' => 'postcode', 'operator' => 'in', 'value' => '10000..19999'],
        ['field' => 'subtotal', 'operator' => 'gte', 'value' => '100'],
    ]]],
];
$origin = $resources->getTableName('kramkit_restriction_rule');
$db->createTemporaryTableLike($table, $origin);
try {
    fwrite(STDOUT, "pattern,rules,methods,samples,cold_p50_ms,cold_p95_ms,warm_p50_ms,warm_p95_ms,reads,peak_mib\n");
    foreach (['exact', 'wildcard'] as $mode) {
        foreach ([0, 100, 1000, 5000] as $count) {
            if ($count === 0 && $mode === 'wildcard') {
                continue;
            }
            $db->delete($table);
            $rows = [];
            for ($i = 0; $i < $count; ++$i) {
                $code = $mode === 'exact' ? 'local_service_' . ($i % 100) : 'local_*';
                $rule = $validator->validate(['methods' => $code] + $base);
                if ($i === $count - 1) {
                    $rule['methods'] = $codes[0];
                    $rule['groups'][0]['conditions'][0]['value'] = '94105';
                }
                $rows[] = [
                    'name' => 'Example ' . $i, 'status' => 'active', 'type' => 'shipping',
                    'priority' => 100, 'revision' => 1, 'updated_at' => '2026-01-01 00:00:00', 'admin_id' => 0,
                    'definition' => json_encode($rule, JSON_THROW_ON_ERROR),
                ];
                if (count($rows) === 100) {
                    $db->insertMultiple($table, $rows);
                    $rows = [];
                }
            }
            $cold = $warm = [];
            $peak = 0;
            for ($i = -2; $i < $samples; ++$i) {
                $policy->_resetState();
                $fixture->reads = 0;
                memory_reset_peak_usage();
                $start = memory_get_usage();
                foreach (['94105', '90210'] as $postcode) {
                    $address->setPostcode($postcode);
                    $before = hrtime(true);
                    $denied = $policy->blocked($quote, 'shipping', $codes, $address);
                    $elapsed = hrtime(true) - $before;
                    if (array_keys($denied) !== ($count && $postcode === '94105' ? [$codes[0]] : [])) {
                        throw new LogicException('Incorrect availability after changing the address.');
                    }
                    if ($i >= 0) {
                        if ($postcode === '94105') {
                            $cold[] = $elapsed;
                        } else {
                            $warm[] = $elapsed;
                        }
                    }
                    unset($denied);
                }
                if ($fixture->reads !== 1) {
                    throw new LogicException('Expected a single rule query across both calls.');
                }
                $peak = max($peak, memory_get_peak_usage() - $start);
            }
            fwrite(STDOUT, implode(',', [
                $mode, $count, count($codes), $samples, $quantile($cold, .5), $quantile($cold, .95),
                $quantile($warm, .5), $quantile($warm, .95), $fixture->reads, round($peak / 1048576, 2),
            ]) . PHP_EOL);
        }
    }
} finally {
    $db->dropTemporaryTable($table);
}
