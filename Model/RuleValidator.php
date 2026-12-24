<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use DateTimeImmutable;
use Magento\Framework\Exception\LocalizedException;

class RuleValidator
{
    public const ITEMS = [
        'sku' => 'Product SKU',
        'product_id' => 'Product ID',
        'product_type' => 'Product type',
        'attribute_set' => 'Attribute set ID',
        'category' => 'Category ID',
        'tax_class' => 'Product tax class ID',
        'catalog_rule' => 'Matching catalog price rule ID',
        'line_qty' => 'Line quantity',
        'line_price' => 'Base unit price',
        'line_total' => 'Base line subtotal',
        'line_weight' => 'Line weight',
        'line_discount' => 'Base line discount',
        'backorder' => 'Contains backordered units (yes or no)',
        'backorder_qty' => 'Backordered quantity',
    ];
    public const FIELDS = [
        'country' => 'Destination country',
        'region' => 'Region code, name or ID',
        'postcode' => 'Destination postcode',
        'city' => 'Destination city',
        'street' => 'Destination street',
        'zone' => 'Delivery zone ID',
        'billing_country' => 'Billing country',
        'billing_region' => 'Billing region',
        'billing_postcode' => 'Billing postcode',
        'billing_city' => 'Billing city',
        'customer_group' => 'Customer group ID',
        'currency' => 'Quote currency',
        'base_currency' => 'Base currency',
        'subtotal' => 'Base subtotal before discounts',
        'discounted' => 'Base subtotal after discounts',
        'taxed' => 'Base subtotal including tax',
        'taxed_discounted' => 'Discounted base subtotal including tax',
        'discount' => 'Base discount amount',
        'grand_total' => 'Base grand total',
        'shipping_cost' => 'Base shipping charge',
        'qty' => 'Items quantity',
        'line_count' => 'Number of product lines',
        'weight' => 'Shipping weight',
        'coupon' => 'Coupon code',
        'sales_rule' => 'Applied cart price rule ID',
        'shipping' => 'Selected shipping method',
        'source' => 'Proposed inventory source code',
        'virtual' => 'Virtual cart (yes or no)',
    ] + self::ITEMS + CustomerFacts::FIELDS;
    public const NUMERIC = [
        'subtotal', 'discounted', 'taxed', 'taxed_discounted', 'discount', 'grand_total', 'shipping_cost',
        'qty', 'weight', 'line_count', 'line_qty', 'line_price', 'line_total', 'line_weight', 'line_discount',
        'backorder_qty', ...CustomerFacts::NUMERIC,
    ];
    public const PAYMENT_ONLY = [
        'shipping', 'billing_country', 'billing_postcode', 'billing_region', 'billing_city', 'grand_total',
        'shipping_cost', 'company',
    ];
    public const METADATA = ['id', 'revision', 'updated_at', 'admin_id'];
    public const HISTORY = ['order_count', 'order_sales'];
    public const HISTORY_MAX_DAYS = 36500;
    public const COMPARISONS = ['lt', 'lte', 'eq', 'gte', 'gt'];
    public const COMPANY_VALUES = [
        'company_status' => ['pending', 'approved', 'rejected', 'blocked'],
        'company_user_status' => ['active', 'inactive'],
        'company_admin' => ['yes', 'no'],
    ];
    public const ID_LISTS = ['sales_rule', 'catalog_rule', 'company_role_id'];

    public function validate(array $raw, array $attributes = []): array
    {
        $base = [
            'name' => $this->text($raw['name'] ?? '', 120),
            'status' => $this->choice($raw['status'] ?? 'disabled', ['active', 'preview', 'disabled']),
            'type' => $this->choice($raw['type'] ?? '', ['shipping', 'payment', 'zone']),
            'notes' => $this->text($raw['notes'] ?? '', 500),
        ];
        if ($base['name'] === '') {
            throw new LocalizedException(__('Enter a name.'));
        }
        if ($base['type'] === 'zone') {
            return $this->zone($raw, $base);
        }
        $rule = $base + [
            'priority' => $this->integer($raw['priority'] ?? 100, 0, 9999),
            'action' => $this->choice($raw['action'] ?? '', ['block', 'only', 'allow']),
            'methods' => $this->text($raw['methods'] ?? '', 2048),
            'message' => $this->text($raw['message'] ?? '', 500),
            'messages' => [],
            'display' => $this->choice($raw['display'] ?? 'hide', $base['type'] === 'shipping'
                ? ['hide', 'notice', 'unavailable'] : ['hide', 'notice']),
            'once' => $this->flag($raw['once'] ?? false),
            'stop' => $this->flag($raw['stop'] ?? false),
            'channel' => $this->choice($raw['channel'] ?? 'all', ['all', 'storefront', 'admin']),
            'websites' => $this->ids($raw['websites'] ?? [], 65535),
            'stores' => $this->ids($raw['stores'] ?? [], 65535),
            'from' => $this->date($raw['from'] ?? '', 'Y-m-d'),
            'to' => $this->date($raw['to'] ?? '', 'Y-m-d'),
            'days' => $this->ids($raw['days'] ?? [], 7),
            'start' => $this->date($raw['start'] ?? '', 'H:i'),
            'end' => $this->date($raw['end'] ?? '', 'H:i'),
            'skip_dates' => $this->csv($raw['skip_dates'] ?? '', 'date'),
            'activate_on' => $this->csv($raw['activate_on'] ?? '', 'id'),
            'skip_on' => $this->csv($raw['skip_on'] ?? '', 'id'),
            'skip_coupons' => $this->csv($raw['skip_coupons'] ?? '', 'coupon'),
            'match' => $this->choice($raw['match'] ?? 'all', ['all', 'any']),
            'groups' => [],
        ];
        $this->known($raw, array_merge(array_keys($rule), self::METADATA));
        if (!is_array($raw['messages'] ?? []) || count($raw['messages'] ?? []) > 500) {
            throw new LocalizedException(__('Check the store messages.'));
        }
        foreach ($raw['messages'] ?? [] as $id => $message) {
            $id = $this->integer($id, 1, 65535);
            $message = $this->text($message, 500);
            if ($message !== '') {
                $rule['messages'][$id] = $message;
            }
        }
        foreach (explode(',', $rule['methods']) as $method) {
            if (trim($method) === '*' && $rule['action'] !== 'only') {
                continue;
            }
            if (!preg_match('/^[a-zA-Z0-9_.:\/-]+\*?$/D', trim($method))) {
                throw new LocalizedException(__('Enter method codes separated by commas. Use * after a prefix.'));
            }
        }
        if (
            ($rule['to'] && $rule['from'] > $rule['to'])
            || (($rule['start'] === '') !== ($rule['end'] === ''))
            || ($rule['start'] !== '' && $rule['start'] === $rule['end'])
        ) {
            throw new LocalizedException(__('Check the date range and enter two different times or leave both blank.'));
        }
        foreach ($this->list($raw['groups'] ?? [], 10) as $group) {
            if (!is_array($group) || empty($group['conditions'])) {
                throw new LocalizedException(__('Each group needs at least one condition.'));
            }
            $this->known($group, ['match', 'conditions', 'scope', 'operator', 'value']);
            $scope = $this->choice($group['scope'] ?? 'cart', [
                'cart', 'any_item', 'all_items', 'no_item', 'count', 'quantity', 'amount',
            ]);
            $conditions = [];
            foreach ($this->list($group['conditions'], 10) as $row) {
                $condition = $this->condition($row, $rule['type'], $attributes);
                if (
                    $scope !== 'cart' && !isset(self::ITEMS[$condition['field']])
                    && !str_starts_with($condition['field'], 'attribute:')
                ) {
                    throw new LocalizedException(__('Only product fields can be used in a product group.'));
                }
                $conditions[] = $condition;
            }
            $normalized = [
                'scope' => $scope,
                'match' => $this->choice($group['match'] ?? '', ['all', 'any']),
                'conditions' => $conditions,
            ];
            if (in_array($scope, ['count', 'quantity', 'amount'], true)) {
                $normalized['operator'] = $this->choice($group['operator'] ?? '', self::COMPARISONS);
                $normalized['value'] = $this->amount($group['value'] ?? '');
            }
            $rule['groups'][] = $normalized;
        }
        return $rule;
    }

    private function zone(array $raw, array $base): array
    {
        $this->known($raw, array_merge(array_keys($base), self::METADATA, ['priority', 'areas']));
        $areas = [];
        foreach ($this->list($raw['areas'] ?? [], 100) as $row) {
            if (!is_array($row)) {
                throw new LocalizedException(__('Check the delivery zone format.'));
            }
            $this->known($row, ['mode', 'country', 'region', 'city', 'postcode']);
            $area = ['mode' => $this->choice($row['mode'] ?? '', ['include', 'exclude'])];
            foreach (['country', 'region', 'city', 'postcode'] as $field) {
                $input = $this->text($row[$field] ?? '', 500);
                if ($input !== '') {
                    $this->patterns($field, $input);
                    $area[$field] = $input;
                }
            }
            if (count($area) < 2) {
                throw new LocalizedException(__('Enter a destination in every zone row.'));
            }
            $areas[] = $area;
        }
        if (!in_array('include', array_column($areas, 'mode'), true)) {
            throw new LocalizedException(__('Include at least one destination in the zone.'));
        }
        return $base + ['priority' => 0, 'areas' => $areas];
    }

    private function condition(mixed $row, string $type, array $attributes): array
    {
        if (!is_array($row)) {
            throw new LocalizedException(__('Check the condition format.'));
        }
        $this->known($row, ['field', 'operator', 'value', 'days', 'statuses']);
        $field = $this->choice($row['field'] ?? '', array_keys(self::FIELDS + $attributes));
        if ($type === 'shipping' && in_array($field, self::PAYMENT_ONLY, true)) {
            throw new LocalizedException(__('That field requires a payment rule.'));
        }
        $numeric = in_array($field, self::NUMERIC, true);
        $ops = $numeric ? self::COMPARISONS : ['in', 'not_in', 'empty', 'present', 'contains', 'not_contains'];
        if ($field === 'zone') {
            $ops = ['in', 'not_in'];
        } elseif (in_array($field, self::ID_LISTS, true) || isset(self::COMPANY_VALUES[$field])) {
            $ops = ['in', 'not_in', 'empty', 'present'];
        } elseif ($field === 'registered') {
            $ops = ['in', 'not_in', 'before', 'after', 'empty', 'present'];
        }
        $operator = $this->choice($row['operator'] ?? '', $ops);
        $value = $this->text($row['value'] ?? '', 500);
        if (in_array($operator, ['empty', 'present'], true)) {
            $value = '';
        } elseif ($numeric) {
            $value = $this->amount($value);
        } elseif ($field === 'registered' && $value !== '') {
            $value = $this->date($value, 'Y-m-d');
        } elseif ($field === 'zone' || in_array($field, self::ID_LISTS, true)) {
            if ($value === '') {
                throw new LocalizedException(__('Enter at least one ID.'));
            }
            $value = $this->csv($value, 'id');
        } elseif (isset(self::COMPANY_VALUES[$field])) {
            $value = implode(',', array_unique(array_map(
                fn(string $token) => $this->choice(trim($token), self::COMPANY_VALUES[$field]),
                explode(',', strtolower($value))
            )));
        } else {
            $this->patterns($field, $value);
        }
        $condition = compact('field', 'operator', 'value');
        if (in_array($field, self::HISTORY, true)) {
            $condition['days'] = $this->integer($row['days'] ?? 0, 0, self::HISTORY_MAX_DAYS);
            $condition['statuses'] = $this->csv($row['statuses'] ?? '', 'status');
        }
        return $condition;
    }

    public function companyRoles(string $input): array
    {
        $ids = $this->csv($input, 'id');
        if ($ids === '') {
            throw new LocalizedException(__('Enter at least one company role ID.'));
        }
        return explode(',', $ids);
    }

    private function patterns(string $field, string $value): void
    {
        $postal = in_array($field, ['postcode', 'billing_postcode'], true);
        foreach (explode(',', $value) as $token) {
            $token = trim($token);
            if (
                $token === '' || trim($token, '*') === '' || str_contains(trim($token, '*'), '*')
                || str_contains($token, '**') || ($postal && preg_match('/^[\s*-]+$/u', $token))
            ) {
                throw new LocalizedException(__('Separate values with commas and put wildcards at the ends.'));
            }
            if (
                $postal && str_contains($token, '..')
                && (!preg_match('/^([A-Z0-9]{1,12})\.\.([A-Z0-9]{1,12})$/iD', $token, $m)
                    || self::postalShape($m[1]) !== self::postalShape($m[2])
                    || strcasecmp($m[1], $m[2]) > 0)
            ) {
                throw new LocalizedException(__('Use matching postcode formats, such as 01000..01999 or K1A..K9Z.'));
            }
        }
    }

    public static function postalShape(string $value): string
    {
        return preg_replace(['/[a-z]/i', '/[0-9]/'], ['A', '0'], $value);
    }

    private function csv(mixed $raw, string $type): string
    {
        $value = $this->text($raw, 2000);
        if ($value === '') {
            return '';
        }
        $tokens = [];
        foreach (array_map('trim', explode(',', $value)) as $token) {
            if ($token === '' || ($type === 'status' && !preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $token))) {
                throw new LocalizedException(__('Check the comma-separated list.'));
            }
            if ($type === 'id') {
                $token = (string)$this->integer($token, 1, 4294967295);
            }
            match ($type) {
                'date' => $this->date($token, 'Y-m-d'),
                'coupon' => $this->patterns('coupon', $token),
                default => null,
            };
            $tokens[$token] = $token;
        }
        return implode(',', $tokens);
    }

    private function amount(mixed $input): string
    {
        if (!is_string($input) || !preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $input)) {
            throw new LocalizedException(__('Use a non-negative number with up to four decimal places.'));
        }
        return $input;
    }

    private function flag(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new LocalizedException(__('Use true or false for switches.'));
        }
        return $value;
    }

    private function known(array $input, array $allowed): void
    {
        if (in_array(null, $input, true)) {
            throw new LocalizedException(__('Remove null settings from the rule.'));
        }
        if (array_diff(array_keys($input), $allowed)) {
            throw new LocalizedException(__('The rule contains unknown settings.'));
        }
    }

    private function text(mixed $input, int $length): string
    {
        if (
            !is_string($input) || !mb_check_encoding($input, 'UTF-8') || mb_strlen($input) > $length
            || preg_match('/[<>\x00-\x1f\x7f]/u', $input)
        ) {
            throw new LocalizedException(__('Use plain text of up to %1 characters without angle brackets.', $length));
        }
        return trim($input);
    }

    private function date(mixed $input, string $format): string
    {
        $value = $this->text($input, 10);
        if (
            $value !== ''
            && (DateTimeImmutable::createFromFormat('!' . $format, $value) ?: null)?->format($format) !== $value
        ) {
            throw new LocalizedException(__('Use a valid date (YYYY-MM-DD) or time (HH:MM).'));
        }
        return $value;
    }

    private function choice(mixed $value, array $choices): string
    {
        if (!in_array($value, $choices, true)) {
            throw new LocalizedException(__('Choose a supported value from %1.', implode(', ', $choices)));
        }
        return $value;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value) || $value < $min || $value > $max) {
            throw new LocalizedException(__('Enter a whole number from %1 to %2.', $min, $max));
        }
        return (int)$value;
    }

    private function list(mixed $value, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            throw new LocalizedException(__('Use a list with no more than %1 entries.', $max));
        }
        return $value;
    }

    private function ids(mixed $values, int $max): array
    {
        $ids = [];
        foreach ($this->list($values, $max) as $value) {
            $ids[] = $this->integer($value, 1, $max);
        }
        return array_values(array_unique($ids));
    }
}
