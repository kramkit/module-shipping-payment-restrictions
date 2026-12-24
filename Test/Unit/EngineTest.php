<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use PHPUnit\Framework\TestCase;

class EngineTest extends TestCase
{
    public function testPriorityAndIdDetermineFirstDecision(): void
    {
        $rules = [
            self::rule(9, ['priority' => 20, 'action' => 'block']),
            self::rule(4, ['priority' => 10, 'action' => 'block']),
            self::rule(3, ['priority' => 10, 'action' => 'allow']),
        ];
        $decision = (new Engine())->decide($rules, self::facts(), 'payment', 'checkmo');
        self::assertFalse($decision['blocked']);
        self::assertSame(3, $decision['rule']['id']);
        self::assertIsArray($decision['trace']);
    }

    public function testOnlyBlocksOutsideListAndLetsMatchingMethodReachLaterRule(): void
    {
        $rules = [self::rule(1, ['action' => 'only', 'methods' => 'bank*']), self::rule(2)];
        $engine = new Engine();
        $outside = $engine->decide($rules, self::facts(), 'payment', 'checkmo');
        self::assertTrue($outside['blocked']);
        self::assertSame(1, $outside['rule']['id']);
        $inside = $engine->decide($rules, self::facts(), 'payment', 'banktransfer');
        self::assertFalse($inside['blocked']);
        self::assertNull($inside['rule']);
        $rules[] = self::rule(3, ['priority' => 20, 'methods' => 'bank*']);
        $later = $engine->decide($rules, self::facts(), 'payment', 'banktransfer');
        self::assertTrue($later['blocked']);
        self::assertSame(3, $later['rule']['id']);
    }

    public function testStatusPreviewAndTypeFiltering(): void
    {
        $engine = new Engine();
        $rules = [self::rule(1, ['status' => 'disabled']), self::rule(2, ['status' => 'preview'])];
        self::assertFalse($engine->decide($rules, self::facts(), 'payment', 'checkmo')['blocked']);
        $preview = $engine->decide($rules, self::facts(), 'payment', 'checkmo', true);
        self::assertTrue($preview['blocked']);
        self::assertSame(2, $preview['rule']['id']);
        self::assertFalse($engine->decide($rules, self::facts(), 'shipping', 'checkmo', true)['blocked']);
    }

    public function testStoreAndMethodMatching(): void
    {
        $engine = new Engine();
        $rule = self::rule(1, ['stores' => [2], 'methods' => 'bank*']);
        self::assertFalse($engine->decide([$rule], self::facts(), 'payment', 'banktransfer')['blocked']);
        $rule = self::rule(1, ['stores' => [], 'methods' => 'bank*']);
        self::assertTrue($engine->decide([$rule], self::facts(), 'payment', 'banktransfer')['blocked']);
        self::assertFalse($engine->decide([$rule], self::facts(), 'payment', 'other')['blocked']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('conditionCases')]
    public function testConditions(string $field, string $operator, string $value, $actual, bool $expected): void
    {
        $rule = self::rule(1, ['groups' => self::group($field, $operator, $value)]);
        $facts = self::facts();
        $facts[$field] = $actual;
        self::assertSame($expected, (new Engine())->decide([$rule], $facts, 'payment', 'checkmo')['blocked']);
    }

    public static function conditionCases(): array
    {
        return [
            'case insensitive CSV' => ['country', 'in', 'US, CA', 'ca', true],
            'prefix' => ['sku', 'in', 'sku*', ['OTHER', 'SKU2'], true],
            'negative match' => ['country', 'not_in', 'US, CA', 'GB', true],
            'negative unknown' => ['country', 'not_in', 'US, CA', null, false],
            'inclusive postcode lower' => ['postcode', 'in', '10000..19999', '10000', true],
            'inclusive postcode upper' => ['postcode', 'in', '10000..19999', '19999', true],
            'postcode outside' => ['postcode', 'in', '10000..19999', '20000', false],
            'equal' => ['subtotal', 'eq', '100', 100.0, true],
            'greater boundary' => ['subtotal', 'gt', '100', 100.0, false],
            'greater equal boundary' => ['subtotal', 'gte', '100', 100.0, true],
            'less boundary' => ['subtotal', 'lt', '100', 100.0, false],
            'less equal boundary' => ['subtotal', 'lte', '100', 100.0, true],
        ];
    }

    public function testGroupAndTopLevelLogic(): void
    {
        $groups = [
            ['match' => 'any', 'conditions' => [
                ['field' => 'country', 'operator' => 'in', 'value' => 'US'],
                ['field' => 'subtotal', 'operator' => 'gte', 'value' => '100'],
            ]],
            ['match' => 'all', 'conditions' => [
                ['field' => 'country', 'operator' => 'in', 'value' => 'CA'],
                ['field' => 'subtotal', 'operator' => 'lt', 'value' => '100'],
            ]],
        ];
        $engine = new Engine();
        $all = self::rule(1, ['groups' => $groups, 'match' => 'all']);
        self::assertFalse($engine->decide([$all], self::facts(), 'payment', 'checkmo')['blocked']);
        $any = self::rule(1, ['groups' => $groups, 'match' => 'any']);
        self::assertTrue($engine->decide([$any], self::facts(), 'payment', 'checkmo')['blocked']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scheduleCases')]
    public function testScheduleBoundaries(array $changes, string $now, bool $expected): void
    {
        $facts = self::facts();
        $facts['now'] = $now;
        $result = (new Engine())->decide([self::rule(1, $changes)], $facts, 'payment', 'checkmo');
        self::assertSame($expected, $result['blocked']);
    }

    public static function scheduleCases(): array
    {
        return [
            'date inclusive' => [['from' => '2026-12-24', 'to' => '2026-12-24'], '2026-12-24 13:00', true],
            'before date' => [['from' => '2026-12-25'], '2026-12-24 13:00', false],
            'start inclusive' => [['start' => '13:00', 'end' => '15:00'], '2026-12-24 13:00', true],
            'end exclusive' => [['start' => '13:00', 'end' => '15:00'], '2026-12-24 15:00', false],
            'overnight weekday' => [['days' => [4], 'start' => '22:00', 'end' => '02:00'], '2026-12-25 01:59', true],
            'overnight end' => [['days' => [4], 'start' => '22:00', 'end' => '02:00'], '2026-12-25 02:00', false],
            'wrong weekday' => [['days' => [5], 'start' => '22:00', 'end' => '02:00'], '2026-12-25 01:00', false],
        ];
    }

    private static function group(string $field, string $operator, string $value): array
    {
        return [['match' => 'all', 'conditions' => [['field' => $field, 'operator' => $operator, 'value' => $value]]]];
    }

    private static function rule(int $id, array $changes = []): array
    {
        $raw = array_replace([
            'name' => 'Example', 'status' => 'active', 'priority' => 10,
            'type' => 'payment', 'action' => 'block', 'methods' => 'checkmo',
            'stores' => [], 'message' => 'Try a card.', 'from' => '', 'to' => '',
            'days' => [], 'start' => '', 'end' => '', 'match' => 'all', 'groups' => [],
        ], $changes);
        return array_replace((new RuleValidator())->validate($raw), ['id' => $id]);
    }

    private static function facts(): array
    {
        return ['store_id' => 1, 'now' => '2026-12-24 13:00', 'country' => 'CA',
            'postcode' => 'H2K 1A1', 'sku' => ['SKU1', 'SKU2'], 'subtotal' => 100.0,
            'shipping' => 'flatrate_flatrate'];
    }
}
