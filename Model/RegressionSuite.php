<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use InvalidArgumentException;

/** Compare a merchant's expected method sets without saving carts or exposing their inputs in CI. */
class RegressionSuite
{
    public function run(Simulator $simulator, array $cases, ?array $draft): array
    {
        if (!array_is_list($cases) || !$cases || count($cases) > 100) {
            throw new InvalidArgumentException('Provide a list of 1 to 100 checkout cases.');
        }
        $results = [];
        $failed = $empty = false;
        foreach ($cases as $i => $case) {
            $name = $case['name'] ?? '';
            $expected = $case['expect'] ?? null;
            if (
                !is_string($name) || trim($name) === '' || strlen($name) > 200
                || !is_array($case['scenario'] ?? null) || !is_array($expected)
                || !$expected || array_diff(array_keys($expected), ['shipping', 'payment', 'pairs'])
            ) {
                throw new InvalidArgumentException('Check name, scenario and expected methods in case ' . ($i + 1));
            }
            $replace = $case['replace'] ?? null;
            if (
                $replace !== null && (
                    !is_array($replace) || !is_int($replace['id'] ?? null) || $replace['id'] < 1
                    || !is_int($replace['revision'] ?? null) || $replace['revision'] < 1
                )
            ) {
                throw new InvalidArgumentException('Supply a positive rule ID and revision for an edited draft.');
            }
            $report = $simulator->compare(
                $case['scenario'],
                $draft,
                $draft && $replace ? $replace['id'] : 0,
                $draft && $replace ? $replace['revision'] : null
            );
            $changes = [];
            foreach (['shipping', 'payment'] as $type) {
                if (array_key_exists($type, $expected)) {
                    $choices = array_filter($report['rows'], static fn($r) => $r['type'] === $type);
                    if (!$choices) {
                        throw new InvalidArgumentException('Supply candidates for the expected method type.');
                    }
                    $kept = array_filter($choices, static fn($r) => !$r['proposed']);
                    $this->check($changes, $type, $expected[$type], array_column($kept, 'code'));
                }
            }
            if (array_key_exists('pairs', $expected)) {
                if (!is_array($expected['pairs']) || !$expected['pairs']) {
                    throw new InvalidArgumentException('Specify the expected payments for each tested delivery code.');
                }
                $pairs = array_column($report['pairs'], null, 'code');
                foreach ($expected['pairs'] as $code => $methods) {
                    $key = 'pairs.' . $code;
                    if (!isset($pairs[$code])) {
                        throw new InvalidArgumentException('A tested delivery code is missing from the matrix.');
                    }
                    $this->check($changes, $key, $methods, $pairs[$code]['proposed']);
                    if (!$pairs[$code]['eligible']['proposed']) {
                        $changes[$key]['shipping_blocked'] = true;
                    }
                }
            }
            $failed = $failed || (bool)$changes;
            $empty = $empty || $report['empty'] || $report['stranded'];
            $results[] = [
                'name' => $name, 'passed' => !$changes, 'changes' => $changes,
                'empty' => $report['empty'], 'stranded' => $report['stranded'],
            ];
        }
        return ['passed' => !$failed, 'has_empty' => $empty, 'cases' => $results];
    }

    private function check(array &$changes, string $key, mixed $expected, array $actual): void
    {
        if (!is_array($expected) || !array_is_list($expected) || count($expected) > 50) {
            throw new InvalidArgumentException('Expected methods must be a list of up to 50 codes.');
        }
        foreach ($expected as $code) {
            if (!is_string($code) || !preg_match('/^[a-zA-Z0-9_.:\/-]+$/D', $code)) {
                throw new InvalidArgumentException('Use exact method codes in expectations.');
            }
        }
        $missing = array_values(array_diff($expected, $actual));
        $unexpected = array_values(array_diff($actual, $expected));
        if ($missing || $unexpected) {
            $changes[$key] = compact('missing', 'unexpected');
        }
    }
}
