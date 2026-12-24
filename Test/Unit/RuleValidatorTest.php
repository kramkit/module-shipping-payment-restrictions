<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class RuleValidatorTest extends TestCase
{
    public function testValidRuleIsAccepted(): void
    {
        $result = (new RuleValidator())->validate(self::rule());
        self::assertIsArray($result);
        self::assertSame('Example', $result['name']);
        self::assertSame('payment', $result['type']);
        self::assertSame('block', $result['action']);
    }

    public function testUnconditionalRuleIsAccepted(): void
    {
        $rule = self::rule();
        $rule['groups'] = [];
        self::assertIsArray((new RuleValidator())->validate($rule));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRules')]
    public function testInvalidRulesAreRejected(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        (new RuleValidator())->validate(array_replace(self::rule(), $changes));
    }

    public static function invalidRules(): array
    {
        return [
            'blank name' => [['name' => '  ']],
            'unknown status' => [['status' => 'pending']],
            'unknown type' => [['type' => 'carrier']],
            'unknown action' => [['action' => 'deny']],
            'reversed postcode' => [['groups' => self::conditionGroups('postcode', 'in', 'K9Z..K1A')]],
            'mixed postcode shape' => [['groups' => self::conditionGroups('postcode', 'in', 'K1A..K19')]],
            'negative priority' => [['priority' => -1]],
            'empty methods' => [['methods' => ' , ']],
            'inline wildcard' => [['methods' => 'bank*transfer']],
            'invalid date' => [['from' => '2026-02-30']],
            'invalid date format' => [['to' => '12/24/2026']],
            'invalid start time' => [['start' => '24:00']],
            'invalid end time' => [['end' => '12:60']],
            'invalid weekday' => [['days' => [0, 8]]],
            'invalid top match' => [['match' => 'none']],
            'invalid group match' => [['groups' => [['match' => 'none', 'conditions' => []]]]],
            'invalid operator' => [['groups' => self::conditionGroups('country', 'starts', 'US')]],
            'invalid numeric value' => [['groups' => self::conditionGroups('subtotal', 'gte', 'one hundred')]],
            'shipping condition on shipping rule' => [[
                'type' => 'shipping', 'groups' => self::conditionGroups('shipping', 'in', 'flatrate_flatrate'),
            ]],
            'HTML message' => [['message' => '<b>Try a card.</b>']],
        ];
    }

    private static function conditionGroups(string $field, string $operator, string $value): array
    {
        return [['match' => 'all', 'conditions' => [['field' => $field, 'operator' => $operator, 'value' => $value]]]];
    }

    private static function rule(): array
    {
        return [
            'name' => 'Example', 'status' => 'active', 'priority' => 10,
            'type' => 'payment', 'action' => 'block', 'methods' => 'checkmo, bank*',
            'stores' => [1, 2], 'message' => 'Try a card.', 'from' => '', 'to' => '',
            'days' => [], 'start' => '', 'end' => '', 'match' => 'all',
            'groups' => [['match' => 'any', 'conditions' => [
                ['field' => 'country', 'operator' => 'in', 'value' => 'US, CA'],
                ['field' => 'subtotal', 'operator' => 'gte', 'value' => '100'],
            ]]],
        ];
    }
}
