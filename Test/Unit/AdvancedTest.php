<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdvancedTest extends TestCase
{
    private const ATTRIBUTES = ['attribute:material' => 'Material', 'customer:level' => 'Account level'];

    #[DataProvider('checkoutFields')]
    public function testCheckoutFields(string $field, string $operator, string $value, mixed $actual, bool $match): void
    {
        $rule = self::rule(['groups' => [self::group(self::condition($field, $operator, $value))]]);
        self::assertDecision($match, $rule, [$field => $actual]);
    }

    public static function checkoutFields(): array
    {
        return [
            'street text' => ['street', 'contains', 'ALLÉE', ['36 Rue du Port', '7 Allée du Parc'], true],
            'billing region alias' => ['billing_region', 'in', 'QC', ['Québec', 'QC', 66], true],
            'billing postcode wildcard' => ['billing_postcode', 'in', 'H2K*', 'H2K 1A1', true],
            'billing city' => ['billing_city', 'in', 'Québec', 'QUÉBEC', true],
            'tax-inclusive subtotal' => ['taxed', 'eq', '120', '120.0000', true],
            'discounted tax-inclusive subtotal' => ['taxed_discounted', 'lt', '120', 108.0, true],
            'base discount' => ['discount', 'eq', '12', 12, true],
            'grand total' => ['grand_total', 'gte', '110', 110, true],
            'free shipping charge' => ['shipping_cost', 'eq', '0', 0, true],
            'product line count' => ['line_count', 'eq', '2', 2, true],
            'product ID' => ['product_id', 'in', '42', [17, 42], true],
            'product tax class zero' => ['tax_class', 'in', '0', [2, 0], true],
            'numeric match across lines' => ['line_price', 'gte', '25', [20, 25], true],
            'numeric condition without matching line' => ['line_price', 'gt', '25', [20, 25], false],
            'line weight' => ['line_weight', 'lte', '1.5', [2, 1.5], true],
            'line discount' => ['line_discount', 'eq', '3', [0, 3], true],
            'known backorder quantity' => ['backorder_qty', 'eq', '1.25', 1.25, true],
            'unknown backorder quantity' => ['backorder_qty', 'eq', '0', null, false],
            'known no backorders' => ['backorder', 'in', 'no', 'no', true],
            'unknown backorder state' => ['backorder', 'not_in', 'yes', null, false],
            'source code' => ['source', 'in', 'north_*', 'north_01', true],
            'checkout email domain' => ['email_domain', 'in', 'bücher.example', 'BÜCHER.example', true],
            'customer company' => ['company', 'not_contains', 'Trade', 'Northwind Retail', true],
            'registration before date' => ['registered', 'before', '2025-01-01', '2024-12-31', true],
            'registration date boundary' => ['registered', 'after', '2025-01-01', '2025-01-01', false],
            'customer attribute options' => ['customer:level', 'in', '3', ['1', '3'], true],
            'product attribute suffix' => ['attribute:material', 'in', '*côtelé', ['Velours Côtelé'], true],
            'product attribute infix' => ['attribute:material', 'in', '*côt*', ['Velours Côtelé'], true],
        ];
    }

    #[DataProvider('ruleScopes')]
    public function testStoreWebsiteAndChannelFilters(array $facts, string $result): void
    {
        $rule = self::rule(['stores' => [2], 'websites' => [5], 'channel' => 'admin']);
        $decision = self::assertDecision($result === 'blocked', $rule, $facts);
        self::assertSame($result, $decision['trace'][0]['result']);
    }

    public static function ruleScopes(): array
    {
        return [
            'matching admin quote' => [['store_id' => 2, 'website_id' => 5, 'channel' => 'admin'], 'blocked'],
            'different store' => [['store_id' => 3, 'website_id' => 5, 'channel' => 'admin'], 'store'],
            'different website' => [['store_id' => 2, 'website_id' => 6, 'channel' => 'admin'], 'store'],
            'missing website' => [['store_id' => 2, 'channel' => 'admin'], 'store'],
            'default storefront channel' => [['store_id' => 2, 'website_id' => 5], 'channel'],
        ];
    }

    public function testPromotionActivationAndExemptions(): void
    {
        $rule = self::rule([
            'activate_on' => '7',
            'skip_on' => '12',
            'skip_coupons' => 'partner_*',
            'groups' => [self::group(self::condition('country', 'in', 'IE'))],
        ]);
        $unmatched = ['country' => 'CA'];
        self::assertDecision(false, $rule, $unmatched);
        $activated = self::assertDecision(true, $rule, $unmatched + ['sales_rule' => [7]]);
        self::assertSame('sales_rule', $activated['trace'][0]['checks'][0]['field']);
        self::assertSame('exempt', self::assertDecision(
            false,
            $rule,
            $unmatched + ['sales_rule' => [7, 12]]
        )['trace'][0]['result']);
        self::assertDecision(false, $rule, $unmatched + ['sales_rule' => [7], 'coupon' => 'PARTNER_SPRING']);
        self::assertDecision(true, $rule, ['country' => 'IE']);
    }

    #[DataProvider('zoneCases')]
    public function testZoneExclusionsAndIncompleteAddresses(array $facts, ?bool $membership): void
    {
        $zone = (new RuleValidator())->validate([
            'type' => 'zone', 'name' => 'North district', 'status' => 'active', 'areas' => [
                ['mode' => 'include', 'country' => 'CA', 'region' => 'QC'],
                ['mode' => 'exclude', 'country' => 'CA', 'postcode' => 'H2K*'],
            ],
        ]) + ['id' => 9];
        $engine = new Engine();
        $zones = $engine->zones([$zone], $facts);
        self::assertSame([9 => $membership], $zones);
        foreach (['in' => true, 'not_in' => false] as $op => $required) {
            $rule = self::rule(['groups' => [self::group(self::condition('zone', $op, '9'))]]);
            self::assertDecision($required === $membership, $rule, $facts + ['zones' => $zones]);
        }
    }

    public static function zoneCases(): array
    {
        return [
            'full inclusion' => [['country' => 'CA', 'region' => ['Québec', 'QC'], 'postcode' => 'G1R 4S9'], true],
            'explicit exclusion' => [['country' => 'CA', 'region' => 'QC', 'postcode' => 'H2K 1A1'], false],
            'known outside' => [['country' => 'IE'], false],
            'missing postcode may be excluded' => [['country' => 'CA', 'region' => 'QC'], null],
            'missing region may be included' => [['country' => 'CA', 'postcode' => 'G1R 4S9'], null],
        ];
    }

    public function testHistoryConditionsUseTheirOwnWindowAndStatusSelection(): void
    {
        $conditions = [
            self::condition('order_count', 'eq', '2') + ['days' => 30, 'statuses' => 'complete, complete'],
            self::condition('order_sales', 'gte', '91.25') + ['days' => 90, 'statuses' => 'processing, complete'],
        ];
        $rule = self::rule(['groups' => [['match' => 'all', 'conditions' => $conditions]]]);
        $normalized = $rule['groups'][0]['conditions'];
        $recent = Engine::windowKey($normalized[0]);
        $longer = Engine::windowKey($normalized[1]);
        self::assertSame('30:complete', $recent);
        self::assertSame('90:processing,complete', $longer);
        $history = [
            $recent => ['order_count' => 2, 'order_sales' => 25.0],
            $longer => ['order_count' => 6, 'order_sales' => 91.25],
        ];
        $lifetime = ['order_count' => 10, 'order_sales' => 500.0];
        self::assertDecision(true, $rule, $lifetime + ['history' => $history]);
        unset($history[$longer]);
        self::assertDecision(false, $rule, $lifetime + ['history' => $history]);
    }

    public function testSkippedDateUsesTheStartDateOfAnOvernightWindow(): void
    {
        $rule = self::rule(['start' => '22:00', 'end' => '02:00', 'skip_dates' => '2026-12-24']);
        self::assertDecision(true, $rule, ['now' => '2026-12-24 01:59']);
        self::assertDecision(false, $rule, ['now' => '2026-12-24 22:00']);
        self::assertDecision(false, $rule, ['now' => '2026-12-25 01:59']);
        self::assertDecision(true, $rule, ['now' => '2026-12-25 22:00']);
    }

    public function testItemConditionsMatchTheSameRow(): void
    {
        $rule = self::rule(['groups' => [[
            'scope' => 'any_item', 'match' => 'all', 'conditions' => [
                self::condition('attribute:material', 'contains', 'linen'),
                self::condition('line_qty', 'gte', '2'),
                self::condition('backorder', 'in', 'yes'),
            ],
        ]]]);
        $facts = ['items' => [
            ['sku' => ['linen-kit', 'linen-kit-alias'], 'attribute:material' => ['Irish linen'], 'line_qty' => 1],
            ['sku' => ['cotton-kit'], 'attribute:material' => ['Cotton'], 'line_qty' => 3, 'backorder' => 'yes'],
        ]];
        self::assertDecision(false, $rule, $facts);
        $facts['items'][0]['line_qty'] = 2;
        $facts['items'][0]['backorder'] = 'yes';
        self::assertDecision(true, $rule, $facts);
        self::assertSame(['linen-kit'], (new Engine())->matchingSkus($rule, $facts));
    }

    #[DataProvider('aggregateCases')]
    public function testAggregatesUseMatchingRows(string $scope, string $pattern, string $value, bool $match): void
    {
        $group = self::group(self::condition('sku', 'in', $pattern), $scope);
        if ($value !== '') {
            $group += ['operator' => 'eq', 'value' => $value];
        }
        $rule = self::rule(['groups' => [$group]]);
        self::assertDecision($match, $rule, ['items' => [
            ['sku' => ['kit-a'], 'line_qty' => 2, 'line_total' => 40],
            ['sku' => ['kit-b'], 'line_qty' => 0.5, 'line_total' => 17.25],
            ['sku' => ['case'], 'line_qty' => 10, 'line_total' => 1000],
        ]]);
    }

    public static function aggregateCases(): array
    {
        return [
            'aggregate line count' => ['count', 'kit-*', '2', true],
            'aggregate quantity' => ['quantity', 'kit-*', '2.5', true],
            'aggregate subtotal' => ['amount', 'kit-*', '57.25', true],
            'subtotal excludes unrelated lines' => ['amount', 'kit-*', '1057.25', false],
            'all rows match' => ['all_items', 'kit-*,case', '', true],
            'some rows match' => ['all_items', 'kit-*', '', false],
            'no rows match' => ['no_item', 'spare-*', '', true],
            'presence defeats no match' => ['no_item', 'case', '', false],
        ];
    }

    #[DataProvider('compositeCases')]
    public function testCompositeAggregatesCountParentAndChildOnce(string $scope, string $pattern, string $value): void
    {
        $group = self::group(self::condition('sku', 'in', $pattern), $scope) + ['operator' => 'eq', 'value' => $value];
        $rule = self::rule(['groups' => [$group]]);
        self::assertDecision(true, $rule, ['items' => [
            ['sku' => ['kit-child'], 'line_qty' => 6, '_line' => 'item:20', '_child' => true],
            ['sku' => ['kit-parent'], 'line_qty' => 2, '_line' => 'item:20', '_child' => false],
            ['sku' => ['spare-part'], 'line_qty' => 10, '_line' => 'item:30', '_child' => false],
        ]]);
    }

    public static function compositeCases(): array
    {
        return [
            'parent and child share one line' => ['count', 'kit-*', '1'],
            'parent quantity when both match' => ['quantity', 'kit-*', '2'],
            'child effective quantity when only child matches' => ['quantity', 'kit-child', '6'],
        ];
    }

    public function testShippingOnlyRuleCanStopLowerPriorityRulesForItsAllowedMethod(): void
    {
        $only = self::rule(['type' => 'shipping', 'action' => 'only', 'methods' => 'parcel_*', 'stop' => true]);
        $fallback = self::rule([
            'type' => 'shipping', 'methods' => '*', 'priority' => 200, 'display' => 'unavailable',
        ], 2);
        $facts = self::facts();
        $engine = new Engine();
        $rules = [$only, $fallback];
        $allowed = $engine->decide($rules, $facts, 'shipping', 'parcel_ground');
        self::assertFalse($allowed['blocked']);
        self::assertSame('stop', $allowed['trace'][0]['result']);
        self::assertNull($engine->blockedBy($rules, $facts, 'parcel_ground'));
        self::assertSame($only, $engine->blockedBy($rules, $facts, 'freight_express'));
        self::assertSame($fallback, $engine->blockedBy([$fallback], $facts, 'parcel_ground'));
        self::assertFalse($engine->decide($rules, $facts, 'payment', 'checkmo')['blocked']);
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidScopeAndWildcardSettingsAreRejected(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        self::rule($changes);
    }

    public static function invalidSettings(): array
    {
        return [
            'unavailable display restricted to shipping' => [['display' => 'unavailable']],
            'payment-only total restricted to payment' => [[
                'type' => 'shipping', 'groups' => [self::group(self::condition('shipping_cost', 'eq', '0'))],
            ]],
            'cart field in an item group' => [[
                'groups' => [self::group(self::condition('country', 'in', 'CA'), 'any_item')],
            ]],
            'only action requires specific methods' => [['action' => 'only', 'methods' => '*']],
            'wildcard inside a token' => [[
                'groups' => [self::group(self::condition('sku', 'in', 'kit*a'))],
            ]],
            'unregistered product attribute' => [[
                'groups' => [self::group(self::condition('attribute:unknown', 'in', '42'))],
            ]],
            'unknown zone syntax' => [[
                'groups' => [self::group(self::condition('zone', 'not_in', 'retail'))],
            ]],
        ];
    }

    public function testSavedRuleWithoutNewSettingsStillRunsAsACartRule(): void
    {
        $legacy = [
            'id' => 42, 'name' => 'Restrict cheque', 'status' => 'active', 'priority' => 10,
            'type' => 'payment', 'action' => 'block', 'methods' => 'checkmo', 'stores' => [1],
            'from' => '', 'to' => '', 'days' => [], 'start' => '', 'end' => '', 'match' => 'all',
            'groups' => [['match' => 'all', 'conditions' => [self::condition('country', 'in', 'CA')]]],
        ];
        self::assertDecision(true, $legacy, ['country' => 'CA']);
        self::assertDecision(false, $legacy, ['country' => 'IE']);
        $normalized = (new RuleValidator())->validate($legacy);
        self::assertSame('cart', $normalized['groups'][0]['scope']);
        self::assertSame('all', $normalized['channel']);
    }

    private static function assertDecision(bool $expected, array $rule, array $facts): array
    {
        $engine = new Engine();
        $facts += self::facts();
        $decision = $engine->decide([$rule], $facts, $rule['type'], 'checkmo');
        self::assertSame($expected, $decision['blocked']);
        self::assertSame($expected, $engine->blockedBy([$rule], $facts, 'checkmo') !== null);
        return $decision;
    }

    private static function rule(array $changes = [], int $id = 1): array
    {
        $input = $changes + [
            'name' => 'Checkout availability', 'status' => 'active', 'type' => 'payment',
            'action' => 'block', 'methods' => 'checkmo',
        ];
        return (new RuleValidator())->validate($input, self::ATTRIBUTES) + ['id' => $id];
    }

    private static function group(array $condition, string $scope = 'cart'): array
    {
        return ['scope' => $scope, 'match' => 'all', 'conditions' => [$condition]];
    }

    private static function condition(string $field, string $operator, string $value): array
    {
        return compact('field', 'operator', 'value');
    }

    private static function facts(): array
    {
        return ['store_id' => 1, 'now' => '2026-12-24 13:00'];
    }
}
