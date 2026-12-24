<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use DateTimeImmutable;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;

class Simulator
{
    private const HISTORY_PERIOD = '/^(0|[1-9][0-9]{0,4}):(?:[a-zA-Z0-9_-]{1,32}(?:,[a-zA-Z0-9_-]{1,32})*)?$/D';

    public function __construct(
        private readonly RuleRepository $repository,
        private readonly RuleValidator $validator,
        private readonly CatalogAttributes $catalog,
        private readonly CustomerFacts $customers,
        private readonly Engine $engine,
        private readonly Policy $policy,
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function compare(
        array $scenario,
        ?array $draft = null,
        int $id = 0,
        ?int $revision = null
    ): array {
        $attributes = $this->catalog->labels() + $this->customers->labels();
        $live = $this->repository->all();
        $proposed = $live;
        if ($draft !== null) {
            $draft = $this->validator->validate($draft, $attributes);
            if ($id !== 0) {
                $current = array_column($live, null, 'id')[$id] ?? null;
                if (!$current || ($revision !== null && $current['revision'] !== $revision)) {
                    throw new LocalizedException(__('The original rule changed or was removed. Refresh the draft.'));
                }
                $proposed = array_filter($proposed, static fn($r) => $r['id'] !== $id);
            }
            $draft['id'] = $id ?: (max(array_column($live, 'id') ?: [0]) + 1);
            $draft['status'] = 'preview';
            $proposed[] = $draft;
        }
        $facts = $this->facts($scenario, $attributes);
        $prices = $this->prices($scenario['shipping_totals'] ?? []);
        $selected = $prices[$facts['shipping'] ?? ''] ?? [];
        $enabled = $this->policy->enabled($facts['store_id']);
        $live = $enabled ? $live : [];
        $beforeFacts = ['zones' => $this->engine->zones($live, $facts)] + $facts;
        $afterFacts = ['zones' => $this->engine->zones($proposed, $facts, true)] + $facts;
        $rows = $empty = $choices = [];
        $zone = ($draft['type'] ?? '') === 'zone';
        foreach (['shipping', 'payment'] as $type) {
            $codes = $this->codes($scenario[$type . '_codes'] ?? '');
            if (!$codes || ($type === 'shipping' && ($facts['virtual'] ?? '') === 'yes')) {
                continue;
            }
            $allowed = 0;
            foreach ($codes as $code) {
                $before = $this->engine->decide($live, $selected + $beforeFacts, $type, $code);
                $after = $this->engine->decide($proposed, $selected + $afterFacts, $type, $code, true);
                $choices[$type][$code] = ['live' => !$before['blocked'], 'proposed' => !$after['blocked']];
                $allowed += (int)!$after['blocked'];
                $rows[] = [
                    'type' => $type, 'code' => $code, 'live' => $before['blocked'],
                    'proposed' => $after['blocked'], 'winner' => $after['rule']['name'] ?? null,
                    'trace' => $after['trace'],
                ];
            }
            if (!$allowed) {
                $empty[] = $type;
            }
        }
        if (!$rows && !$zone) {
            throw new LocalizedException(__('Enter at least one candidate method for this scenario.'));
        }
        $pairs = $stranded = [];
        if (!empty($choices['payment']) && !empty($choices['shipping'])) {
            $methods = array_map('strval', array_keys($choices['payment']));
            $paymentRules = [
                'live' => (new MethodIndex($this->payments($live, false)))->forCodes($methods),
                'proposed' => (new MethodIndex($this->payments($proposed, true)))->forCodes($methods),
            ];
            foreach ($choices['shipping'] as $code => $eligible) {
                $pair = ['code' => (string)$code, 'eligible' => $eligible, 'live' => [], 'proposed' => []];
                foreach (['live' => $beforeFacts, 'proposed' => $afterFacts] as $state => $context) {
                    if (!$eligible[$state]) {
                        continue;
                    }
                    $context = ($prices[$code] ?? []) + $context;
                    $context['shipping'] = (string)$code;
                    $blocked = $this->engine->blockedMethods($paymentRules[$state], $context, $methods);
                    $pair[$state] = array_values(array_diff($methods, array_keys($blocked)));
                }
                $pairs[] = $pair;
                if ($eligible['proposed'] && !$pair['proposed']) {
                    $stranded[] = (string)$code;
                }
            }
        }
        $report = compact('enabled', 'rows', 'empty', 'pairs', 'stranded') + ['now' => $facts['now']];
        if ($zone) {
            $report['zone_match'] = $afterFacts['zones'][$draft['id']];
        }
        return $report;
    }

    private function prices(mixed $input): array
    {
        if (!is_array($input) || count($input) > 50) {
            throw new LocalizedException(__('Provide up to 50 sets of delivery totals.'));
        }
        $fields = array_intersect_key(RuleValidator::FIELDS, array_flip(['shipping_cost', 'grand_total']));
        $prices = [];
        foreach ($input as $code => $totals) {
            if (
                !is_array($totals) || array_diff_key($totals, $fields)
                || $this->codes((string)$code) !== [(string)$code]
            ) {
                throw new LocalizedException(__('Check the method code, shipping charge and grand total.'));
            }
            $prices[$code] = $this->values($fields, $totals);
        }
        return $prices;
    }

    private function payments(array $rules, bool $preview): array
    {
        $rules = array_filter($rules, static fn($rule) => $rule['type'] === 'payment'
            && ($rule['status'] === 'active' || ($preview && $rule['status'] === 'preview')));
        usort($rules, static fn($a, $b) => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
        return $rules;
    }

    private function facts(array $input, array $attributes): array
    {
        $store = $input['store_id'] ?? '';
        if (
            (!is_string($store) && !is_int($store)) || !ctype_digit((string)$store)
            || !isset($this->stores->getStores()[(int)$store])
        ) {
            throw new LocalizedException(__('Choose a store view for the simulation.'));
        }
        $now = $input['now'] ?? '';
        if ($now === '') {
            $now = $this->timezone->scopeDate((int)$store, null, true)->format('Y-m-d H:i');
        }
        if (
            !is_string($now) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/D', $now)
            || (DateTimeImmutable::createFromFormat('!Y-m-d H:i', str_replace('T', ' ', $now)) ?: null)
                ?->format('Y-m-d H:i') !== str_replace('T', ' ', $now)
        ) {
            throw new LocalizedException(__('Enter a valid local date and time for this store.'));
        }
        $facts = ['store_id' => (int)$store, 'now' => str_replace('T', ' ', $now)];
        $facts['website_id'] = (int)$this->stores->getStores()[(int)$store]->getWebsiteId();
        $channel = $input['channel'] ?? '';
        if (!in_array($channel, ['', 'admin', 'storefront'], true)) {
            throw new LocalizedException(__('Choose the storefront or admin checkout channel.'));
        }
        $facts['channel'] = $channel === '' ? 'storefront' : $channel;
        $fields = RuleValidator::FIELDS + $attributes;
        unset($fields['zone']);
        $facts += $this->backorderFacts($this->values($fields, $input));
        $productFields = RuleValidator::ITEMS + array_filter(
            $attributes,
            static fn($field) => str_starts_with($field, 'attribute:'),
            ARRAY_FILTER_USE_KEY
        );
        $items = $input['items'] ?? [];
        if (!is_array($items) || count($items) > 100 || !array_is_list($items)) {
            throw new LocalizedException(__('Use a list of up to 100 product lines.'));
        }
        $cart = [];
        foreach ($items as $item) {
            if (!is_array($item) || !$row = $this->values($productFields, $item)) {
                throw new LocalizedException(__('Enter product facts for each line.'));
            }
            if (isset($row['line_qty'], $row['line_price'])) {
                $row['line_total'] ??= $this->finite($row['line_qty'] * $row['line_price'], 'line_total');
            }
            $row = $this->backorderFacts($row);
            $facts['items'][] = $row;
            foreach ($row as $key => $value) {
                $cart[$key] = array_merge($cart[$key] ?? [], (array)$value);
            }
        }
        if ($items) {
            $facts['line_count'] = count($items);
            if (count($cart['line_qty'] ?? []) === count($items)) {
                $facts['qty'] = $this->finite(array_sum($cart['line_qty']), 'qty');
            }
            $backorderQty = $cart['backorder_qty'] ?? [];
            $backorders = $cart['backorder'] ?? [];
            unset($cart['backorder_qty'], $cart['backorder']);
            if ($backorders) {
                // Once line stock facts are supplied, derive cart stock facts from those lines.
                unset($facts['backorder_qty'], $facts['backorder']);
            }
            if (count($backorderQty) === count($items)) {
                $cart['backorder_qty'] = $this->finite(array_sum($backorderQty), 'backorder_qty');
            }
            if (in_array('yes', $backorders, true)) {
                $cart['backorder'] = 'yes';
            } elseif (count($backorders) === count($items)) {
                $cart['backorder'] = 'no';
            }
            $facts = $cart + $facts;
        } elseif ($row = array_intersect_key($facts, $productFields)) {
            $facts['items'] = [$row];
        }
        if (array_key_exists('history', $input)) {
            if (!is_array($input['history'])) {
                throw new LocalizedException(__('Check the order history format.'));
            }
            $periodFields = array_intersect_key($fields, array_flip(RuleValidator::HISTORY));
            $facts['history'] = [];
            foreach ($input['history'] as $key => $window) {
                if (!is_array($window) || array_diff_key($window, $periodFields)) {
                    throw new LocalizedException(__('Check the order totals for each period.'));
                }
                if (
                    !is_string($key)
                    || !preg_match(self::HISTORY_PERIOD, $key, $period)
                    || (int)$period[1] > RuleValidator::HISTORY_MAX_DAYS
                ) {
                    throw new LocalizedException(
                        __('Use days and status codes for each history period, such as 30:complete.')
                    );
                }
                $facts['history'][$key] = $this->values($periodFields, $window);
            }
        }
        if (($facts['virtual'] ?? '') === 'yes') {
            $facts['shipping'] = '';
            foreach (['country', 'city', 'postcode', 'region'] as $field) {
                $facts[$field] = $facts['billing_' . $field] ?? '';
            }
            $facts['weight'] = 0;
            $facts['shipping_cost'] = 0;
        }
        $facts['discounted'] ??= $facts['subtotal'] ?? null;
        return $facts;
    }

    private function backorderFacts(array $facts): array
    {
        if (isset($facts['backorder_qty'])) {
            $facts['backorder_qty'] = round($facts['backorder_qty'], 4);
            $flag = $facts['backorder_qty'] > 0 ? 'yes' : 'no';
            if (isset($facts['backorder']) && $facts['backorder'] !== $flag) {
                throw new LocalizedException(__('Use a backorder flag that matches the backordered quantity.'));
            }
            $facts['backorder'] = $flag;
        } elseif (($facts['backorder'] ?? '') === 'no') {
            $facts['backorder_qty'] = 0.0;
        }
        return $facts;
    }

    private function finite(float $value, string $field): float
    {
        if (!is_finite($value)) {
            throw new LocalizedException(__('Use a non-negative number for %1.', __(RuleValidator::FIELDS[$field])));
        }
        return $value;
    }

    private function values(array $fields, array $input): array
    {
        $facts = [];
        foreach ($fields as $field => $label) {
            $value = $input[$field] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_scalar($value) || strlen((string)$value) > 1024) {
                throw new LocalizedException(__('Check the value for %1.', __($label)));
            }
            if (in_array($field, RuleValidator::NUMERIC, true)) {
                if (!is_numeric($value) || $value < 0 || !is_finite((float)$value)) {
                    throw new LocalizedException(__('Use a non-negative number for %1.', __($label)));
                }
                $facts[$field] = (float)$value;
            } elseif ($field === 'company_role_id') {
                $facts[$field] = $this->validator->companyRoles((string)$value);
            } elseif (isset(RuleValidator::COMPANY_VALUES[$field])) {
                $status = strtolower(trim((string)$value));
                if (!in_array($status, RuleValidator::COMPANY_VALUES[$field], true)) {
                    throw new LocalizedException(__('Check the value for %1.', __($label)));
                }
                $facts[$field] = $status;
            } elseif (in_array($field, ['virtual', 'backorder', 'logged_in'], true)) {
                $flag = strtolower(trim((string)$value));
                if (!in_array($flag, ['yes', 'no'], true)) {
                    throw new LocalizedException(__('Use yes or no for %1.', __($label)));
                }
                $facts[$field] = $flag;
            } elseif (
                str_contains($field, ':')
                || in_array($field, ['sku', 'region', 'category', 'attribute_set', 'product_type', 'product_id',
                    'tax_class', 'billing_region', 'sales_rule', 'catalog_rule', 'source'], true)
            ) {
                $entries = array_values(array_filter(array_map('trim', explode(',', (string)$value)), 'strlen'));
                if ($entries) {
                    $facts[$field] = $entries;
                }
            } else {
                $value = trim((string)$value);
                if ($value !== '') {
                    $facts[$field] = $value;
                }
            }
        }
        return $facts;
    }

    private function codes(mixed $input): array
    {
        if (!is_string($input) || strlen($input) > 2048 || substr_count($input, ',') >= 50) {
            throw new LocalizedException(__('Use up to 50 method codes for each list.'));
        }
        $codes = array_unique(array_filter(array_map('trim', explode(',', $input)), 'strlen'));
        foreach ($codes as $code) {
            if (!preg_match('/^[a-zA-Z0-9_.:\/-]+$/D', $code)) {
                throw new LocalizedException(__('Use exact candidate codes without wildcards.'));
            }
        }
        return $codes;
    }
}
