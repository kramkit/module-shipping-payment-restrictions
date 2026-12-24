# Performance measurements

## What changed

For a given store, channel and method type the evaluator indexes exact codes and prefixes. Allowlist rules and rules that can stop subsequent decisions remain visible even when the code is absent from the list. Scope, schedule, promotion and group checks are shared by methods at the same destination. A change of address, quantity, delivery choice or customer still triggers a new decision.

The simulator retains its detailed per-method explanations. Its delivery and payment matrix uses the same batch decisions as checkout. A deterministic suite compares 1,500 decisions against the full trace and one-code evaluator, including tied priorities, exemptions, account roles, product lines, stop rules and the free method.

## Timing in milliseconds

The first call includes reading the active rules and building the method index. The repeat call changes the postcode on the same request. Each cell reports the median followed by the 95th percentile. Lower is faster. These are policy timings on one local Magento 2.4.9 store.

| Target pattern | Rules | 2.0.1 first | 2.1.0 first | 2.0.1 repeat | 2.1.0 repeat |
| --- | ---: | ---: | ---: | ---: | ---: |
| None | 0 | 0.103 / 0.326 | 0.094 / 0.129 | 0.003 / 0.024 | 0.002 / 0.006 |
| Exact | 100 | 2.452 / 2.635 | 0.693 / 0.774 | 1.828 / 1.934 | 0.070 / 0.089 |
| Exact | 1,000 | 23.346 / 25.595 | 5.700 / 5.892 | 18.179 / 19.358 | 0.526 / 0.584 |
| Exact | 5,000 | 122.723 / 134.467 | 34.209 / 35.439 | 93.825 / 108.181 | 2.524 / 2.604 |
| Prefix | 100 | 8.934 / 9.428 | 1.257 / 1.357 | 7.939 / 8.401 | 0.264 / 0.277 |
| Prefix | 1,000 | 89.250 / 99.835 | 8.650 / 9.183 | 81.954 / 90.797 | 2.476 / 2.590 |
| Prefix | 5,000 | 486.524 / 659.665 | 52.290 / 59.448 | 450.395 / 570.916 | 14.510 / 16.570 |

At 1,000 rules the median first evaluation took about 76% less time for exact codes and 90% less for prefixes. An earlier 2.1.0 run on the same host measured 6.165 ms and 9.876 ms respectively. The table uses the final repeat run. Incremental peak PHP memory at 5,000 rules was 28.72 MiB for exact codes and 28.65 MiB for prefixes on both versions. Leave additional headroom for Magento, cart contents and other extensions.

## Reproduce on an isolated installation

Use an enabled store with permission to create temporary tables. From the Magento root, run the same test harness against each installed version. For an older build, keep the harness outside the module and invoke it by path.

```sh
php -d memory_limit=1G app/code/KramKit/ShippingPaymentRestrictions/Test/Performance/Policy.php --isolated 1 31
```

The benchmark uses PHP 8.4.18 CLI, MySQL 8.4.8 and an Apple M2. It builds an isolated temporary copy of the rule table, evaluates 20 candidate shipping methods, discards two warm-up pairs and measures 31 pairs per workload. The policy resets before every pair. One read of the rule table is required per pair. The test asserts that only the intended method is blocked at 94105 and that all choices return at 90210. The regular rule table receives no writes.

Exact rules rotate over 100 codes. Prefix rules cover all candidates. In both cases earlier rules miss a postcode range and the last rule targets one exact method for the first postcode. This stresses large lists with late matches. The test excludes page rendering, network latency, carrier APIs, remote gateways, company lookups, inventory forecasts and concurrent shoppers. Measure representative carts and tail latency on staging before extrapolating to a production store.
