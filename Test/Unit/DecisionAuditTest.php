<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\CatalogAttributes;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use KramKit\ShippingPaymentRestrictions\Model\Engine;
use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Model\RegressionSuite;
use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use KramKit\ShippingPaymentRestrictions\Model\RuleValidator;
use KramKit\ShippingPaymentRestrictions\Model\Simulator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DecisionAuditTest extends TestCase
{
    private const FACTS = ['store_id' => 1, 'now' => '2026-12-24 13:00'];

    #[DataProvider('aggregateFields')]
    public function testMissingMatchingLineValueDoesNotBecomeZero(string $scope, string $field): void
    {
        $rule = self::rule(self::group('sku', 'in', 'kit') + ['scope' => $scope, 'operator' => 'eq', 'value' => '0']);
        $engine = new Engine();
        $facts = self::FACTS + ['items' => [['sku' => ['kit']]]];

        self::assertFalse($engine->decide([$rule], $facts, 'payment', 'checkmo')['blocked']);
        self::assertNull($engine->blockedBy([$rule], $facts, 'checkmo'));
        self::assertNull($engine->decide([$rule], $facts, 'payment', 'checkmo')['trace'][0]['checks'][0]['actual']);

        $facts['items'][0][$field] = 0;
        self::assertSame($rule, $engine->blockedBy([$rule], $facts, 'checkmo'));

        $facts['items'][0] = ['sku' => ['other']];
        self::assertSame($rule, $engine->blockedBy([$rule], $facts, 'checkmo'));
    }

    public static function aggregateFields(): array
    {
        return ['quantity' => ['quantity', 'line_qty'], 'amount' => ['amount', 'line_total']];
    }

    public function testCompositeUsesZeroParentQuantityAndChildSubtotalForUnpricedParent(): void
    {
        $facts = self::FACTS + ['items' => [
            ['sku' => ['kit-parent'], '_line' => 'item:1', 'line_qty' => 0, 'line_total' => 0],
            ['sku' => ['kit-child'], '_line' => 'item:1', '_child' => true, 'line_qty' => 6, 'line_total' => 42],
        ]];
        $group = self::group('sku', 'in', 'kit-*') + ['operator' => 'eq'];
        $quantity = self::rule($group + ['scope' => 'quantity', 'value' => '0']);
        $amount = self::rule($group + ['scope' => 'amount', 'value' => '42']);

        self::assertSame($quantity, (new Engine())->blockedBy([$quantity], $facts, 'checkmo'));
        self::assertSame($amount, (new Engine())->blockedBy([$amount], $facts, 'checkmo'));
    }

    public function testPostalSeparatorsAloneDoNotProveAConditionOrAnExclusionFalse(): void
    {
        $engine = new Engine();
        $facts = self::FACTS + ['country' => 'CA', 'postcode' => ' - - '];
        $rule = self::rule(self::group('postcode', 'not_in', 'H2K*'));
        $empty = self::rule(self::group('postcode', 'empty', ''));

        self::assertNull($engine->blockedBy([$rule], $facts, 'checkmo'));
        self::assertSame($empty, $engine->blockedBy([$empty], $facts, 'checkmo'));
        self::assertNull($engine->zone([
            ['mode' => 'include', 'country' => 'CA'],
            ['mode' => 'exclude', 'country' => 'CA', 'postcode' => 'H2K*'],
        ], $facts));
    }

    public function testAnExplicitNullDoesNotDefaultAnItemGroupToWholeCart(): void
    {
        $this->expectException(LocalizedException::class);
        self::rule(self::group('sku', 'in', 'kit') + ['scope' => null]);
    }

    public function testLeadingZerosOnSavedPromotionAndCatalogRuleIdsDoNotDisableMatches(): void
    {
        $engine = new Engine();
        $group = self::group('catalog_rule', 'in', '0012');
        $rule = self::rule($group, ['skip_on' => '0007']);

        self::assertSame('7', $rule['skip_on']);
        self::assertSame('12', $rule['groups'][0]['conditions'][0]['value']);

        $rule['skip_on'] = '0007';
        $rule['groups'][0]['conditions'][0]['value'] = '0012';
        $facts = self::FACTS + ['catalog_rule' => [12]];
        self::assertSame($rule, $engine->blockedBy([$rule], $facts, 'checkmo'));
        self::assertNull($engine->blockedBy([$rule], $facts + ['sales_rule' => [7]], 'checkmo'));
    }

    public function testPartialBackorderFactsDoNotEstablishZeroQuantityOrAStockedCart(): void
    {
        $simulator = $this->simulator();
        $scenario = self::FACTS + [
            'payment_codes' => 'checkmo',
            'items' => [
                ['sku' => 'known', 'backorder' => 'no', 'backorder_qty' => 0],
                ['sku' => 'unknown'],
            ],
        ];
        $quantity = self::rule(self::group('backorder_qty', 'eq', '0'));
        $stocked = self::rule(self::group('backorder', 'in', 'no'));
        self::assertFalse($simulator->compare($scenario, $quantity)['rows'][0]['proposed']);
        self::assertFalse($simulator->compare($scenario, $stocked)['rows'][0]['proposed']);

        $scenario['items'][1]['backorder_qty'] = 2;
        $backordered = self::rule(self::group('backorder', 'in', 'yes'));
        self::assertTrue($simulator->compare($scenario, $backordered)['rows'][0]['proposed']);
        $exact = self::rule(self::group('backorder_qty', 'eq', '2'));
        self::assertTrue($simulator->compare($scenario, $exact)['rows'][0]['proposed']);

        unset($scenario['items'][0]['backorder_qty'], $scenario['items'][0]['backorder']);
        $scenario['backorder_qty'] = 0;
        self::assertTrue($simulator->compare($scenario, $backordered)['rows'][0]['proposed']);
        self::assertFalse($simulator->compare($scenario, $exact)['rows'][0]['proposed']);
        self::assertFalse($simulator->compare($scenario, $quantity)['rows'][0]['proposed']);
    }

    public function testSimulatorNormalizesKnownVirtualFlagBeforeChoosingAddressAndMethods(): void
    {
        $scenario = self::FACTS + [
            'virtual' => 'YES', 'country' => 'US', 'billing_country' => 'CA',
            'payment_codes' => 'checkmo', 'shipping_codes' => 'flatrate_flatrate',
        ];
        $report = $this->simulator()->compare($scenario, self::rule(self::group('country', 'in', 'CA')));

        self::assertCount(1, $report['rows']);
        self::assertSame('payment', $report['rows'][0]['type']);
        self::assertTrue($report['rows'][0]['proposed']);
    }

    #[DataProvider('invalidScenarios')]
    public function testSimulatorRejectsInvalidFacts(array $facts): void
    {
        $this->expectException(LocalizedException::class);
        $this->simulator()->compare($facts + self::FACTS + ['payment_codes' => 'checkmo']);
    }

    public static function invalidScenarios(): array
    {
        return [
            'unknown checkout channel' => [['channel' => 'administration']],
            'unsupported virtual fact' => [['virtual' => 'maybe']],
            'overflow in derived subtotal' => [['items' => [['line_price' => '1e200', 'line_qty' => '1e200']]]],
            'product row with no usable values' => [['items' => [['sku' => ' , ']]]],
            'explicitly invalid history map' => [['history' => null]],
            'unrecognized history period' => [['history' => ['last month' => ['order_count' => 1]]]],
        ];
    }

    public function testReplayingAnEditedDraftReplacesTheSavedRuleWithoutChangingLiveResults(): void
    {
        $old = self::rule(self::group('country', 'in', 'US')) + ['revision' => 3];
        $draft = self::rule(self::group('country', 'in', 'CA'));
        $simulator = $this->simulator([$old]);
        $case = [
            'name' => 'Edit region',
            'scenario' => self::FACTS + ['country' => 'US', 'payment_codes' => 'checkmo'],
            'expect' => ['payment' => ['checkmo']],
            'replace' => ['id' => 1, 'revision' => 3],
        ];
        $suite = new RegressionSuite();
        self::assertTrue($suite->run($simulator, [$case], $draft)['passed']);
        self::assertFalse($suite->run($simulator, [$case], null)['passed']);
        $case['replace']['revision'] = 2;
        $this->expectException(LocalizedException::class);
        $suite->run($simulator, [$case], $draft);
    }

    private function simulator(array $rules = []): Simulator
    {
        $repository = $this->createStub(RuleRepository::class);
        $repository->method('all')->willReturn($rules);
        $catalog = $this->createStub(CatalogAttributes::class);
        $catalog->method('labels')->willReturn([]);
        $customers = $this->createStub(CustomerFacts::class);
        $customers->method('labels')->willReturn([]);
        $policy = $this->createStub(Policy::class);
        $policy->method('enabled')->willReturn(true);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([1 => $store]);
        $timezone = $this->createStub(TimezoneInterface::class);

        return new Simulator(
            $repository,
            new RuleValidator(),
            $catalog,
            $customers,
            new Engine(),
            $policy,
            $stores,
            $timezone
        );
    }

    private static function rule(array $group, array $changes = []): array
    {
        return (new RuleValidator())->validate($changes + [
            'name' => 'Checkout decision', 'status' => 'active', 'type' => 'payment', 'action' => 'block',
            'methods' => 'checkmo', 'groups' => [$group],
        ]) + ['id' => 1];
    }

    private static function group(string $field, string $operator, string $value): array
    {
        return ['match' => 'all', 'conditions' => [compact('field', 'operator', 'value')]];
    }
}
