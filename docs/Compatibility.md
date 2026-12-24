# Compatibility matrix

## What ran on each platform

These results apply to version 2.1.0. All environments ran on a local development machine. Only the 2.4.9 store was used for HTTP and browser acceptance.

| Core | PHP | MySQL | Installation and verification |
| --- | --- | --- | --- |
| Magento Open Source 2.4.6-p15 | 8.2.37 | 8.0.46 | Fresh source installation with Inventory 1.2.6-p15, DI compilation, server suites and JavaScript tests |
| Magento Open Source 2.4.7-p10 | 8.2.37 | 8.0.46 | Fresh source installation with Inventory 1.2.7-p10, DI compilation, server suites and JavaScript tests |
| Magento Open Source 2.4.8-p5 | 8.4.18 | 8.4.8 | Fresh source installation with Inventory 1.2.8-p5, DI compilation, server suites and JavaScript tests |
| Mage-OS 3.6.0 | 8.4.18 | 8.4.8 | Fresh source installation with matching Inventory, DI compilation, server suites and JavaScript tests |
| Magento Open Source 2.4.9 | 8.4.18 | 8.4.8 | Upgrade in an existing store with KramKit Core, DI compilation, HTTP, browser, Admin and performance checks |
| Magento Open Source 2.4.9 libraries | 8.5.3 | No database | The same unit suite under a second PHP runtime |

The four fresh builds were installed without KramKit Core. Each passed 41 simulator checks, 13 storefront and 12 Admin scope checks, 59 checkout checks and 15 JavaScript tests. The JavaScript tests load the checkout resolver for that release. Separate checks verified registration, plugin methods, request reset support, repository writes, history queries and CLI expectations. A real stocked simple product and an offline placement probe exercised the quote. Temporary quotes, customers, orders and rules were absent at cleanup.

The dependency check covered PHP and 23 package constraints per build, including Mage-OS replacement versions. Fresh resolution of the distribution metapackages was blocked by upstream dependency advisories in the available repositories. The isolated builds used release source trees with locked dependencies for Magento and matching dependencies for Mage-OS. Do not infer that a fresh distribution install will resolve in your repository. Keep Composer advisory checks enabled and review the store's lock file before deployment.

The local search service put the disposable catalog indexes into read-only mode because of a disk watermark. The checkout fixtures used the product repository by SKU, with stock, inventory and price indexes rebuilt separately. Catalog search was outside this check. Search configuration and disk watermarks were left unchanged.

## Checkout and external services

| Component | Verified | Still requires a store-specific check |
| --- | --- | --- |
| Hyvä Default and Default CSP 1.5.7, Hyvä Checkout 1.3.16 | Guest cart, quantity, address edit, stale selection, delivery and payment choices on both themes | Custom templates, steps, logged-in buyers and wallet integrations |
| Luma 100.4.9 | Standard guest checkout, live rate updates, payment list, notices and totals | Other one-step checkouts and custom mixins |
| Native PayPal and Payflow | Native shortcut registration, offline Express and credit guards, quote reservation interception | Sandbox start, approval, cancellation, return and final authorization |
| Adobe Payment Services 2.17.1 | Local cart wallet filtering, method mapping, controller tests and rejection before native number reservation | Configured sandbox with each enabled funding source, including return and retry |
| Braintree 4.8.0 | Cart wallet visibility with active rules | Merchant-specific buttons and provider flows |
| KramKit hosted checkout | Preparation and placement guards, including the Stripe hosted code in tests | Official Stripe connector, standalone wallet buttons, sandbox sessions and webhooks |
| Adobe Commerce B2B | Synthetic company services, account switching, identity isolation, required roles, scenario validation and rule decisions | A licensed installation with actual company users, roles, multi-company switching and Admin orders |
| Long-running workers | Request reset contract where present and reset tests for cached facts | A deployed GraphQL Application Server under concurrent load |

An enforced CSP header was present on checkout for all three theme configurations. Cart responses used report-only mode. The accessibility checks covered programmatic labels, keyboard focus after edits, inline errors, announcements and text rendering. They do not establish WCAG conformance. Test keyboard-only operation, zoom, screen readers, extensions and the merchant's actual CSP before release.

## Acceptance for a configured payment provider

1. In a sandbox, record the method codes that the provider actually uses for a regular checkout, a cart shortcut and an express return. Use the store's base currency.
2. Add an active restriction for one test SKU and one funding source. Keep another payment available. Verify the button and the checkout list, then try a previously selected method.
3. Check the gateway dashboard. A blocked start covered by the native guard should have no external order. Confirm the user can select the alternative.
4. Repeat with the restriction removed. Test authorization, cancellation, retry, a changed delivery address on return and a webhook replay. Confirm one order and one authorization on success.
5. Reconcile the test records, void any sandbox authorization, restore the previous rules and verify the native choices again.
