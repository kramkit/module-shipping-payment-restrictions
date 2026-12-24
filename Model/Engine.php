<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use DateTimeImmutable;
use DateTimeZone;

/** Evaluate existing choices only. Each saved decision also applies to stale selections. */
class Engine
{
    public function decide(array $rules, array $facts, string $type, string $code, bool $preview = false): array
    {
        usort($rules, static fn(array $a, array $b) =>
            [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
        $facts['zones'] ??= $this->zones($rules, $facts, $preview);
        $trace = [];
        $winner = null;
        $stopped = false;
        foreach ($rules as $rule) {
            if (
                $rule['type'] !== $type || $rule['status'] === 'disabled'
                || (!$preview && $rule['status'] !== 'active')
            ) {
                continue;
            }
            $details = [];
            $reason = $this->skipReason($rule, $facts, $code, $details);
            if (!$reason && !$winner && !$stopped) {
                $winner = $rule;
                $reason = $rule['action'] === 'allow' ? 'exception' : 'blocked';
            } elseif ($reason === 'stop' && !$winner) {
                $stopped = true;
            }
            $trace[] = [
                'id' => $rule['id'], 'name' => $rule['name'], 'result' => $reason ?: 'overridden',
                'checks' => $details,
            ];
        }
        return ['blocked' => $winner && $winner['action'] !== 'allow', 'rule' => $winner, 'trace' => $trace];
    }

    /** Policy supplies ordered, active rules of a single type. */
    public function blockedBy(array $rules, array $facts, string $code): ?array
    {
        foreach ($rules as $rule) {
            $reason = $this->skipReason($rule, $facts, $code);
            if ($reason === 'stop') {
                return null;
            }
            if ($reason === null) {
                return $rule['action'] === 'allow' ? null : $rule;
            }
        }
        return null;
    }

    /** Evaluate shared conditions once per rule for a list of methods at a single destination. */
    public function blockedMethods(array $rules, array $facts, array $codes): array
    {
        $pending = $denied = [];
        foreach ($codes as $code) {
            if ($code !== '') {
                $pending[$code] = (string)$code;
            }
        }
        foreach ($rules as $rule) {
            if (!$pending) {
                break;
            }
            // The rule input has already been narrowed to candidate methods. Scope, schedule,
            // exceptions and conditions are identical for all undecided codes at this address.
            if ($this->skipReason($rule, $facts, null) !== null) {
                continue;
            }
            foreach ($pending as $key => $code) {
                $listed = $this->matches([$code], $rule['methods']);
                if ($listed === ($rule['action'] === 'only')) {
                    if (!empty($rule['stop'])) {
                        unset($pending[$key]);
                    }
                    continue;
                }
                if ($rule['action'] !== 'allow') {
                    $denied[$key] = $rule;
                }
                unset($pending[$key]);
            }
        }
        return $denied;
    }

    public static function windowKey(array $condition): string
    {
        return (int)($condition['days'] ?? 0) . ':' . ($condition['statuses'] ?? '');
    }

    private function skipReason(array $rule, array $facts, ?string $code, ?array &$details = null): ?string
    {
        if (
            ($rule['stores'] && !in_array((int)$facts['store_id'], $rule['stores'], true))
            || (!empty($rule['websites']) && !in_array((int)($facts['website_id'] ?? 0), $rule['websites'], true))
        ) {
            return 'store';
        }
        $channel = $rule['channel'] ?? 'all';
        if ($channel !== 'all' && $channel !== ($facts['channel'] ?? 'storefront')) {
            return 'channel';
        }
        $pass = $code !== null && $this->matches([$code], $rule['methods']) === ($rule['action'] === 'only');
        if ($pass && empty($rule['stop'])) {
            return 'method';
        }
        if (!$this->scheduled($rule, $facts['now'])) {
            return 'schedule';
        }
        $promo = (array)($facts['sales_rule'] ?? []);
        if (
            (!empty($rule['skip_on']) && $this->matchesIds($promo, $rule['skip_on']))
            || (!empty($rule['skip_coupons']) && $this->matches((array)($facts['coupon'] ?? []), $rule['skip_coupons']))
        ) {
            return 'exempt';
        }
        if (!empty($rule['activate_on']) && $this->matchesIds($promo, $rule['activate_on'])) {
            if ($details !== null) {
                $details[] = [
                    'group' => 0, 'matched' => true, 'field' => 'sales_rule',
                    'operator' => 'in', 'value' => $rule['activate_on'],
                ];
            }
            return $pass ? 'stop' : null;
        }
        if ($rule['groups']) {
            $groups = [];
            foreach ($rule['groups'] as $index => $group) {
                $match = $this->group($group, $facts, $index + 1, $details);
                $groups[] = $match;
                if ($details === null && $match === ($rule['match'] === 'any')) {
                    break;
                }
            }
            if (!$this->combine($rule['match'], $groups)) {
                return 'conditions';
            }
        }
        return $pass ? 'stop' : null;
    }

    private function group(array $group, array $facts, int $index, ?array &$details): bool
    {
        $scope = $group['scope'] ?? 'cart';
        if ($scope === 'cart') {
            $checks = [];
            foreach ($group['conditions'] as $row) {
                $field = $row['field'];
                $value = $facts[$field] ?? null;
                if ($field === 'zone') {
                    $matched = $this->inZone($row, $facts['zones'] ?? []);
                } else {
                    if (in_array($field, RuleValidator::HISTORY, true) && isset($facts['history'])) {
                        $value = $facts['history'][self::windowKey($row)][$field] ?? null;
                    }
                    $matched = $this->test($row, $value);
                }
                if ($details === null && $matched === ($group['match'] === 'any')) {
                    return $matched;
                }
                $checks[] = $matched;
                if ($details !== null) {
                    $details[] = ['group' => $index, 'matched' => $matched] + $row;
                }
            }
            return $this->combine($group['match'], $checks);
        }
        $items = $facts['items'] ?? [];
        $field = match ($scope) {
            'quantity' => 'line_qty',
            'amount' => 'line_total',
            default => null,
        };
        $lines = $matches = [];
        foreach ($items as $offset => $item) {
            $line = $item['_line'] ?? $offset;
            $lines[$line] = true;
            if (!$this->itemMatches($group, $item)) {
                continue;
            }
            if ($details === null && ($scope === 'any_item' || $scope === 'no_item')) {
                return $scope === 'any_item';
            }
            $tier = empty($item['_child']) ? 'parent' : 'children';
            $matches[$line][$tier][] = $field === null ? null : ($item[$field] ?? null);
        }
        $matching = count($matches);
        $value = $field === null ? $matching : $this->matchingTotal($matches, $scope === 'amount');
        $matched = $items && match ($scope) {
            'any_item' => $matching > 0,
            'all_items' => $matching === count($lines),
            'no_item' => $matching === 0,
            default => $value !== null && $this->number($value, $group['operator'], (float)$group['value']),
        };
        if ($details !== null) {
            $details[] = [
                'group' => $index, 'matched' => $matched, 'field' => $scope, 'actual' => $value,
                'operator' => $group['operator'] ?? 'eq',
                'value' => $group['value'] ?? (string)$matching, 'lines' => count($lines),
            ];
        }
        return $matched;
    }

    private function matchingTotal(array $matches, bool $amount): ?float
    {
        $value = 0.0;
        foreach ($matches as $tiers) {
            $line = $this->sumTier($tiers['parent'] ?? $tiers['children']);
            // A dynamic-price composite can carry its subtotal on the matching children.
            if ($amount && $line === 0.0 && isset($tiers['parent'], $tiers['children'])) {
                $line = $this->sumTier($tiers['children']);
            }
            if ($line === null) {
                return null;
            }
            $value += $line;
        }
        return is_finite($value) ? $value : null;
    }

    private function sumTier(array $values): ?float
    {
        $total = 0.0;
        foreach ($values as $value) {
            if (!is_numeric($value)) {
                return null;
            }
            $total += (float)$value;
        }
        return is_finite($total) ? $total : null;
    }

    public function matchingSkus(array $rule, array $facts): array
    {
        $skus = [];
        foreach ($rule['groups'] as $group) {
            if (in_array($group['scope'] ?? 'cart', ['cart', 'no_item'], true)) {
                continue;
            }
            $details = null;
            if (!$this->group($group, $facts, 0, $details)) {
                continue;
            }
            foreach ($facts['items'] ?? [] as $item) {
                if ($this->itemMatches($group, $item)) {
                    $skus[] = ((array)($item['sku'] ?? []))[0] ?? '';
                }
            }
        }
        return array_values(array_unique(array_filter($skus, 'strlen')));
    }

    private function itemMatches(array $group, array $item): bool
    {
        $checks = [];
        foreach ($group['conditions'] as $condition) {
            $match = $this->test($condition, $item[$condition['field']] ?? null);
            if ($match === ($group['match'] === 'any')) {
                return $match;
            }
            $checks[] = $match;
        }
        return $this->combine($group['match'], $checks);
    }

    private function combine(string $match, array $checks): bool
    {
        return $match === 'all' ? !in_array(false, $checks, true) : in_array(true, $checks, true);
    }

    private function scheduled(array $rule, string $now): bool
    {
        if (!$rule['start'] && !$rule['from'] && !$rule['to'] && !$rule['days'] && empty($rule['skip_dates'])) {
            return true;
        }
        $date = substr($now, 0, 10);
        $time = substr($now, 11, 5);
        $start = $rule['start'];
        $end = $rule['end'];
        if ($start !== '') {
            if ($start < $end && ($time < $start || $time >= $end)) {
                return false;
            }
            if ($start > $end) {
                if ($time < $end) {
                    $date = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
                } elseif ($time < $start) {
                    return false;
                }
            }
        }
        return $date >= $rule['from'] && (!$rule['to'] || $date <= $rule['to'])
            && !in_array($date, explode(',', $rule['skip_dates'] ?? ''), true)
            && (!$rule['days'] || in_array((int)(new DateTimeImmutable($date))->format('N'), $rule['days'], true));
    }

    /** A partial address cannot prove that an exclusion does not apply. */
    public function zones(array $rules, array $facts, bool $preview = false): array
    {
        $zones = [];
        foreach ($rules as $rule) {
            if (
                $rule['type'] === 'zone'
                && ($rule['status'] === 'active' || ($preview && $rule['status'] === 'preview'))
            ) {
                $zones[$rule['id']] = $this->zone($rule['areas'], $facts);
            }
        }
        return $zones;
    }

    public function zone(array $areas, array $facts): ?bool
    {
        $included = $uncertainInclude = $uncertainExclude = false;
        foreach ($areas as $area) {
            $known = true;
            foreach (['country', 'region', 'city', 'postcode'] as $field) {
                if (empty($area[$field]) && ($area[$field] ?? null) !== '0') {
                    continue;
                }
                $values = $this->values($facts[$field] ?? null, $field === 'postcode');
                if (!$values) {
                    $known = false;
                } elseif (!$this->matches($values, $area[$field], $field === 'postcode')) {
                    continue 2;
                }
            }
            if ($area['mode'] === 'exclude') {
                if ($known) {
                    return false;
                }
                $uncertainExclude = true;
            } elseif ($known) {
                $included = true;
            } else {
                $uncertainInclude = true;
            }
        }
        if (!$included && !$uncertainInclude) {
            return false;
        }
        return $included && !$uncertainExclude ? true : null;
    }

    private function inZone(array $row, array $zones): bool
    {
        $unknown = false;
        foreach (explode(',', $row['value']) as $id) {
            $value = $zones[(int)$id] ?? null;
            if ($value === true) {
                return $row['operator'] === 'in';
            }
            $unknown = $unknown || $value === null;
        }
        return !$unknown && $row['operator'] === 'not_in';
    }

    private function values(mixed $actual, bool $postcode = false): array
    {
        return array_filter((array)$actual, static fn($v) =>
            is_scalar($v) && trim((string)$v) !== '' && (!$postcode || preg_match('/[^\s-]/u', (string)$v) === 1));
    }

    private function test(array $row, mixed $actual): bool
    {
        $postal = in_array($row['field'], ['postcode', 'billing_postcode'], true);
        $values = $this->values($actual, $postal);
        $op = $row['operator'];
        if (!$values || $op === 'empty' || $op === 'present') {
            return $op === ($values ? 'present' : 'empty');
        }
        if (in_array($op, ['in', 'not_in', 'contains', 'not_contains'], true)) {
            $found = in_array($row['field'], RuleValidator::ID_LISTS, true)
                ? $this->matchesIds($values, $row['value'])
                : $this->matches($values, $row['value'], $postal, str_contains($op, 'contains'));
            return $found === !str_starts_with($op, 'not_');
        }
        if ($op === 'before' || $op === 'after') {
            return $op === 'before' ? $actual < $row['value'] : $actual > $row['value'];
        }
        foreach ($values as $value) {
            if (is_numeric($value) && $this->number((float)$value, $op, (float)$row['value'])) {
                return true;
            }
        }
        return false;
    }

    private function number(float $actual, string $op, float $expected): bool
    {
        if (!is_finite($actual)) {
            return false;
        }
        $value = round($actual, 4);
        return match ($op) {
            'lt' => $value < $expected,
            'lte' => $value <= $expected,
            'eq' => $value === $expected,
            'gte' => $value >= $expected,
            'gt' => $value > $expected,
        };
    }

    private function matchesIds(array $values, string $patterns): bool
    {
        $normalize = static fn($id): string => ltrim(trim((string)$id), '0');
        return (bool)array_intersect(array_map($normalize, $values), array_map($normalize, explode(',', $patterns)));
    }

    private function matches(array $values, string $patterns, bool $postcode = false, bool $contains = false): bool
    {
        $normalize = static function (string $text) use ($postcode): string {
            $text = mb_strtolower(trim($text), 'UTF-8');
            return $postcode ? preg_replace('/[\s-]+/u', '', $text) : $text;
        };
        $values = array_map($normalize, array_map('strval', $values));
        foreach (explode(',', $patterns) as $token) {
            $token = $normalize($token);
            $needle = trim($token, '*');
            foreach ($values as $value) {
                if ($postcode && str_contains($token, '..')) {
                    [$min, $max] = explode('..', $token);
                    $candidate = ctype_digit($min) ? $value : substr($value, 0, strlen($min));
                    if (
                        RuleValidator::postalShape($candidate) === RuleValidator::postalShape($min)
                        && strcmp($min, $candidate) <= 0 && strcmp($candidate, $max) <= 0
                    ) {
                        return true;
                    }
                    continue;
                }
                $leading = str_starts_with($token, '*');
                $trailing = str_ends_with($token, '*');
                if (
                    match (true) {
                    $contains || ($leading && $trailing) => str_contains($value, $needle),
                    $leading => str_ends_with($value, $needle),
                    $trailing => str_starts_with($value, $needle),
                    default => $value === $needle,
                    }
                ) {
                    return true;
                }
            }
        }
        return false;
    }
}
