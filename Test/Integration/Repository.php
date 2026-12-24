<?php

declare(strict_types=1);

use KramKit\ShippingPaymentRestrictions\Model\RuleRepository;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}
if (!is_file('app/bootstrap.php')) {
    throw new InvalidArgumentException('Run this script from the Magento root.');
}

require 'app/bootstrap.php';

$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$repository = $objectManager->get(RuleRepository::class);
$resource = $objectManager->get(ResourceConnection::class);
$connection = $resource->getConnection();
$table = $resource->getTableName('kramkit_restriction_rule');
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$expectException = static function (string $type, callable $action) use ($check): void {
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception::class === $type) {
            return;
        }
        throw $exception;
    }
    $check(false, "Expected {$type}.");
};

$name = 'Repository test ' . bin2hex(random_bytes(6));
$base = [
    'name' => $name,
    'status' => 'disabled',
    'priority' => 90,
    'type' => 'shipping',
    'configuration' => ['label' => 'Zürich – 東京', 'enabled' => false, 'quantity' => 1.0, 'value' => null],
];
$fixtureIds = [];
$create = static function (array $input, int $adminId) use ($repository, &$fixtureIds): array {
    $rule = $repository->save($input, 0, 0, $adminId);
    $fixtureIds[] = $rule['id'];
    return $rule;
};
$selection = static fn (array ...$rules): array => array_map(
    static fn (array $rule): array => ['id' => $rule['id'], 'revision' => $rule['revision']],
    $rules
);

try {
    $first = $create($base, 41);
    $second = $create(['name' => "$name B", 'priority' => 10] + $base, 42);
    $third = $create(['name' => "$name C", 'priority' => 10] + $base, 43);
    $firstId = $first['id'];
    $check($firstId > 0 && $first['revision'] === 1 && $first['admin_id'] === 41, 'Invalid initial metadata.');
    $check($first['configuration'] === $base['configuration'], 'The JSON configuration did not round-trip.');
    $check(
        (bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $first['updated_at']),
        'Invalid UTC timestamp format.'
    );
    $check($repository->find($firstId) === $first, 'The saved rule differs from the stored rule.');
    $check($repository->history($firstId) === [], 'A new rule unexpectedly has previous revisions.');
    $listed = array_values(array_intersect(array_column($repository->all(), 'id'), $fixtureIds));
    $check($listed === [$second['id'], $third['id'], $firstId], 'Rules are not ordered by priority and ID.');
    $check(
        array_intersect(array_column($repository->all(true), 'id'), $fixtureIds) === [],
        'Disabled rules appeared in the active list.'
    );

    $change = ['name' => "$name updated", 'type' => 'payment'] + $base;
    $updated = $repository->save($change, $firstId, 1, 44);
    $check($updated['revision'] === 2 && $updated['admin_id'] === 44, 'Invalid updated metadata.');
    $check($updated['type'] === 'payment' && $updated['name'] === $change['name'], 'The edit was not applied.');
    $expectException(LocalizedException::class, fn () => $repository->save($base, $firstId, 1, 45));
    $expectException(LocalizedException::class, fn () => $repository->delete($firstId, 1));
    $check($repository->find($firstId) === $updated, 'A stale operation changed the current rule.');

    $history = $repository->history($firstId);
    $check($history === [$first], 'The history differs from the original revision.');
    $restored = $repository->save($history[0], $firstId, 2, 46);
    $check(
        array_intersect_key($restored, $base) == $base && $restored['revision'] === 3 && $restored['admin_id'] === 46,
        'Saving a previous snapshot did not restore the rule as a new revision.'
    );
    for ($revision = 3; $revision <= 23; $revision++) {
        $repository->save($base, $firstId, $revision, 46);
    }
    $check(
        array_column($repository->history($firstId), 'revision') === range(23, 4),
        'History did not return the latest 20 previous revisions in descending order.'
    );
    $repository->delete($firstId, 24);
    $expectException(NoSuchEntityException::class, fn () => $repository->find($firstId));
    $check($repository->history($firstId) === [], 'Deleting the rule left history rows behind.');

    $zone = $create([
        'name' => "$name zone",
        'type' => 'zone',
        'status' => 'preview',
        'priority' => 0,
        'areas' => [['mode' => 'include', 'country' => 'CA']],
    ], 47);
    $zoneRule = static fn (int $zoneId, string $status): array => [
        'name' => "$name referring rule",
        'status' => $status,
        'groups' => [['match' => 'all', 'conditions' => [[
            'field' => 'zone', 'operator' => 'not_in', 'value' => (string)$zoneId,
        ]]]],
    ] + $base;
    $expectException(LocalizedException::class, fn () => $create($zoneRule(0, 'disabled'), 47));
    $expectException(
        LocalizedException::class,
        fn () => $create($zoneRule($second['id'], 'disabled'), 47)
    );
    $expectException(
        LocalizedException::class,
        fn () => $create($zoneRule($zone['id'], 'active'), 47)
    );
    $expectException(LocalizedException::class, fn () => $repository->save($base, $zone['id'], 1, 47));
    $expectException(LocalizedException::class, fn () => $repository->save($zone, $second['id'], 1, 47));

    $referring = $create($zoneRule($zone['id'], 'preview'), 47);
    $expectException(
        LocalizedException::class,
        fn () => $repository->bulk($selection($referring), 'active', 48)
    );
    $repository->bulk($selection($referring, $zone), 'active', 48);
    $activeZone = $repository->find($zone['id']);
    $activeReferring = $repository->find($referring['id']);
    foreach ([$activeZone, $activeReferring] as $rule) {
        $check(
            $rule['status'] === 'active' && $rule['revision'] === 2 && $rule['admin_id'] === 48,
            'Bulk activation did not create an audited active revision.'
        );
    }
    $expectException(
        LocalizedException::class,
        fn () => $repository->bulk($selection($activeZone, $referring), 'disabled', 49)
    );
    $check($repository->find($zone['id']) === $activeZone, 'A stale bulk action changed the delivery zone.');
    $check($repository->history($zone['id']) === [$zone], 'A stale bulk action left an audit entry.');
    $expectException(
        LocalizedException::class,
        fn () => $repository->save(['status' => 'preview'] + $activeZone, $zone['id'], 2, 49)
    );
    $expectException(
        LocalizedException::class,
        fn () => $repository->bulk($selection($second, $activeZone), 'delete', 49)
    );
    $check($repository->find($second['id']) === $second, 'A protected zone caused a partial bulk delete.');

    $repository->bulk($selection($activeZone, $activeReferring), 'disabled', 50);
    $disabledZone = $repository->find($zone['id']);
    $disabledReferring = $repository->find($referring['id']);
    $check(
        [$disabledZone['status'], $disabledReferring['status']] === ['disabled', 'disabled'],
        'A bulk change could not disable a zone along with its active rule.'
    );
    $expectException(LocalizedException::class, fn () => $repository->delete($zone['id'], 3));
    $repository->bulk($selection($disabledZone, $disabledReferring), 'delete', 51);
    $expectException(NoSuchEntityException::class, fn () => $repository->find($zone['id']));
    $expectException(NoSuchEntityException::class, fn () => $repository->find($referring['id']));

    $draft = ['name' => "$name assignment", 'status' => 'preview'] + $base;
    $invalidDraft = ['configuration' => ['value' => NAN]] + $draft;
    $expectException(JsonException::class, fn () => $repository->createMany([$draft, $invalidDraft], 52));
    $partial = array_filter($repository->all(), static fn (array $rule): bool => $rule['name'] === $draft['name']);
    $fixtureIds = array_merge($fixtureIds, array_column($partial, 'id'));
    $check($partial === [], 'A failed batch create left a partial draft.');
    $drafts = $repository->createMany([$draft, ['name' => "$name second assignment"] + $draft], 52);
    $fixtureIds = array_merge($fixtureIds, array_column($drafts, 'id'));
    $check(
        count($drafts) === 2 && array_column($drafts, 'revision') === [1, 1],
        'Batch create did not save both drafts.'
    );
} finally {
    if ($fixtureIds !== []) {
        $connection->delete($table, ['id IN (?)' => $fixtureIds]);
    }
}

fwrite(STDOUT, "Repository integration checks passed.\n");
