<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\MethodIndex;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class MethodIndexTest extends TestCase
{
    public function testMixedListsAgreeWithTheFullTraceAndIndividualMethodChecks(): void
    {
        $generator = new Randomizer(new Mt19937(1491));
        $pick = static fn(array $choices) => $choices[$generator->getInt(0, count($choices) - 1)];
        $validator = new RuleValidator();
        $engine = new Engine();
        $pool = ['0', '7', 'bank', 'Bank_EU', 'BANK_us', 'banking', 'card', 'cash', 'wallet/fast', 'free'];
        $conditions = [
            ['field' => 'postcode', 'operator' => 'in', 'value' => '94*'],
            ['field' => 'company_role_id', 'operator' => 'in', 'value' => '2,07'],
        ];
        $items = [['field' => 'sku', 'operator' => 'in', 'value' => 'Kit-*']];
        $total = 0;
        for ($iteration = 0; $iteration < 100; ++$iteration) {
            $rules = [];
            for ($id = 1; $id <= 18; ++$id) {
                $action = $pick(['block', 'allow', 'only']);
                $pattern = $pick(['*', '0', 'ba*,BANK_*', 'Ca*,7', 'card, free', 'bank', 'wallet/*', 'other']);
                $rules[] = ['id' => $id] + $validator->validate([
                    'type' => 'payment', 'status' => 'active', 'name' => 'Test ' . $id,
                    'priority' => $generator->getInt(1, 5), 'action' => $action,
                    'methods' => $pattern === '*' && $action === 'only' ? 'bank_eu' : $pattern,
                    'stop' => $generator->getInt(0, 4) === 0,
                    'stores' => $pick([[], [1], [2]]), 'websites' => $pick([[], [1]]),
                    'channel' => $pick(['all', 'admin', 'storefront']),
                    'from' => $pick(['', '2026-01-01']), 'skip_on' => $pick(['', '9']),
                    'skip_coupons' => $pick(['', 'VIP*']), 'activate_on' => $pick(['', '7']),
                    'match' => $pick(['any', 'all']), 'groups' => $pick([[], [
                        ['match' => $pick(['all', 'any']), 'conditions' => $conditions],
                        [
                            'scope' => $pick(['any_item', 'no_item', 'all_items']),
                            'match' => 'all', 'conditions' => $items,
                        ],
                    ]]),
                ]);
            }
            usort($rules, static fn($a, $b) => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
            $index = new MethodIndex($rules);
            foreach ([[$pick($pool)], $pool, ['free'], ['cash', 'card', 'cash', '0']] as $codes) {
                $facts = [
                    'store_id' => $pick([1, 2]), 'website_id' => $pick([1, 2]),
                    'now' => $pick(['2026-03-21 14:00', '2025-10-01 18:00']),
                    'channel' => $pick(['admin', 'storefront']),
                    'sales_rule' => $pick([[7], [9], []]), 'coupon' => $pick(['', 'VIP-8']),
                    'postcode' => $pick(['94105', '10001']), 'company_role_id' => $pick([[7], [2], []]),
                    'items' => $pick([[], [['sku' => 'Kit-3']], [['sku' => 'Lamp'], ['sku' => 'Kit-2']]]),
                ];
                $subset = $index->forCodes($codes);
                $batch = $engine->blockedMethods($subset, $facts, $codes);
                foreach (array_unique($codes) as $code) {
                    $trace = $engine->decide($rules, $facts, 'payment', $code);
                    $expected = $trace['blocked'] ? $trace['rule'] : null;
                    self::assertSame($expected, $batch[$code] ?? null, "Batch $iteration, $code");
                    self::assertSame($expected, $engine->blockedBy($rules, $facts, $code));
                    ++$total;
                }
            }
        }
        self::assertSame(1500, $total);
    }

    public function testRejectsInvalidCompanyConditions(): void
    {
        $invalid = [
            ['company_admin', 'in', 'administrator'], ['company_role_id', 'in', '0'],
            ['company_user_status', 'in', 'pending'], ['company_status', 'contains', 'approved'],
            ['company_role_id', 'in', '5*'], ['company_status', 'in', 'approved,unknown'],
        ];
        foreach ($invalid as [$field, $operator, $value]) {
            try {
                (new RuleValidator())->validate([
                    'type' => 'payment', 'name' => 'Terms', 'action' => 'block', 'methods' => 'invoice',
                    'groups' => [['match' => 'all', 'conditions' => [compact('field', 'operator', 'value')]]],
                ]);
                self::fail("Invalid $field was accepted.");
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
