<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EdgeCasesTest extends TestCase
{
    #[DataProvider('samples')]
    public function testDecisionParity(string $key, string $op, string $target, mixed $value, bool $blocked): void
    {
        $condition = ['field' => $key, 'operator' => $op, 'value' => $target];
        $rule = (new RuleValidator())->validate([
            'name' => 'Sample', 'methods' => 'custom_*', 'type' => 'payment', 'action' => 'block', 'status' => 'active',
            'groups' => [['match' => 'all', 'conditions' => [$condition]]],
        ], ['attribute:material' => 'Material']) + ['id' => 1];
        $facts = ['store_id' => 1, 'now' => '2026-01-01 09:30', $key => $value];
        $engine = new Engine();
        self::assertSame($blocked, $engine->blockedBy([$rule], $facts, 'custom_pay') !== null);
        $report = $engine->decide([$rule], $facts, 'payment', 'custom_pay');
        self::assertSame($blocked, $report['blocked']);
        self::assertSame($blocked, $report['trace'][0]['checks'][0]['matched']);
    }

    public static function samples(): array
    {
        return [
            'international city' => ['city', 'in', 'ZÜRICH', 'Zürich', true],
            'postal spacing' => ['postcode', 'in', 'H2K1*', 'h2k 1a1', true],
            'range leading zero' => ['postcode', 'in', '01000..01999', '01234', true],
            'different width' => ['postcode', 'in', '01000..01999', '1234', false],
            'Canadian lower prefix' => ['postcode', 'in', 'K1A..K9Z', 'K1A 0B1', true],
            'Canadian upper prefix' => ['postcode', 'in', 'K1A..K9Z', 'k9z-3r4', true],
            'outside prefix range' => ['postcode', 'in', 'K1A..K9Z', 'L1A 0B1', false],
            'different prefix format' => ['postcode', 'in', 'K1A..K9Z', 'K33 0B1', false],
            'catalog membership' => ['catalog_rule', 'in', '21, 32', ['13', '32'], true],
            'zero group' => ['customer_group', 'in', '0', 0, true],
            'no coupon' => ['coupon', 'empty', '', null, true],
            'present coupon' => ['coupon', 'present', '', 'SAVE', true],
            'no negative match on blank' => ['city', 'not_in', 'Ottawa', '   ', false],
            'one restricted option' => ['attribute:material', 'in', '13,44', [12, 44, 14], true],
            'negative option' => ['attribute:material', 'not_in', '13,44', [44, 14], false],
            'decimal normalization' => ['discounted', 'eq', '0.3', 0.1 + 0.2, true],
        ];
    }

    public function testUnknownAttributeCannotBeImported(): void
    {
        $this->expectException(LocalizedException::class);
        (new RuleValidator())->validate([
            'name' => 'Invalid', 'type' => 'payment', 'action' => 'block', 'methods' => 'checkmo',
            'groups' => [['match' => 'all', 'conditions' => [
                ['field' => 'attribute:unlisted', 'operator' => 'in', 'value' => '1'],
            ]]],
        ]);
    }
}
