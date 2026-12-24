<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

/** Index rule positions, never shopper facts or decisions. Preserve priority and ID order. */
class MethodIndex
{
    private array $exact = [];
    private array $prefix = [];
    private array $global = [];

    public function __construct(array $rules)
    {
        foreach (array_values($rules) as $position => $rule) {
            // Even an unlisted code can match an allowlist or stop lower-priority rules.
            if ($rule['action'] === 'only' || !empty($rule['stop']) || $rule['methods'] === '*') {
                $this->global[$position] = $rule;
                continue;
            }
            foreach (explode(',', strtolower($rule['methods'])) as $pattern) {
                $pattern = trim($pattern);
                if ($pattern === '*') {
                    $this->global[$position] = $rule;
                } elseif (str_ends_with($pattern, '*')) {
                    $this->prefix[substr($pattern, 0, -1)][$position] = $rule;
                } else {
                    $this->exact[$pattern][$position] = $rule;
                }
            }
        }
    }

    public function forCodes(array $codes): array
    {
        $rules = $this->global;
        if (!$this->exact && !$this->prefix) {
            return $rules;
        }
        foreach ($codes as $code) {
            $key = strtolower(trim((string)$code));
            $rules += $this->exact[$key] ?? [];
            if ($this->prefix) {
                // Probe by code length rather than walking every configured wildcard.
                for ($i = 1, $length = strlen($key); $i <= $length; ++$i) {
                    $rules += $this->prefix[substr($key, 0, $i)] ?? [];
                }
            }
        }
        ksort($rules, SORT_NUMERIC);
        return $rules;
    }
}
