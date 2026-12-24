# Checkout integration and CLI

## Decision path

The module uses globally configured Magento plugins and observers. Native provider checks still run. Restrictions filter choices, explain unavailability and reject invalid selections.

| Stage | Integration |
| --- | --- |
| Shipping estimates and lists | Filter the quote address grouped and flat rate lists. The native shipping totals collector retains the unfiltered rate price. An unavailable rate in a grouped list is an error copy with zero display price and cannot be selected. Single-address lookup also rejects a blocked code. Multishipping keeps the underlying rate object available to its overview renderer. |
| Shipping selection | Capture the requested code while Magento handles shipping information or sets a method. Check the assigned address and collected totals before the quote resource saves. Check direct address saves for explicit shipping codes during cart totals estimates. Generic cart edits can still replace a stale selection. |
| Payment listing and selection | Filter the native method list, veto individual availability checks with a quote and validate payment imports using the recalculated quote. |
| Order submission | Check the converted order's selected methods on sales_model_service_quote_submit_before. Multishipping checks each prepared order on checkout_type_multishipping_create_orders_single before bulk placement. |
| Express checkout | Suppress restricted native PayPal and Payflow cart shortcuts. Check the quote again at order-number reservation during native Express start. Filter supported Payment Services and Braintree cart wallet buttons individually. |
| Adobe Payment Services | Resolve the method and funding source for Smart Buttons and order management. Check the recovered quote before the native order helper reserves its number. The legacy controller checks recognized session-based payment sources. |
| Optional KramKit Checkout | Check the selected shipping and payment methods before placement. Check the requested method before hosted checkout preparation, including `stripe_payments_checkout` when that bridge is installed. |

For multishipping, a common payment must work for every applicable delivery. Magento can substitute the free payment method for a zero-total delivery. A virtual delivery uses billing and skips the shipping check. Catalog conditions use the address items during multishipping. Coupon and customer group come from the quote.

REST and GraphQL use Magento's existing cart contracts. If a previously selected payment becomes restricted, REST and GraphQL return an empty selection. A restricted GraphQL shipping selection is null even if a different carrier is still offered. These read filters leave the stored quote and native prices untouched. No public rule endpoint is installed. Integrations that bypass the quote lifecycle, create orders directly, or start external express payments before Magento validates a quote need separate acceptance testing. A storefront that caches methods must request fresh choices after relevant changes.

For explicit estimates that stay in memory, the module checks the assigned address after totals calculation. For estimates that save the address, it checks before that write. The optional Hyvä shipping form has its own save handler. Regular quote saves do not invoke the form handler.

The Express start check runs while Magento reserves a number, including native PayPal Credit and Payflow Credit when selected. The Payment Services checks use the actual quote available to the corresponding order helper. Button visibility is separate from order validation. Re-test provider integrations after an upgrade, especially when the provider changes its start action or skips the native helper.

## Configuration and storage

The switch is `kramkit_restrictions/general/enabled`, with default, website and store view inheritance. Enforcement defaults to on with an empty library. Store views and website IDs are saved on the rule. Additional configuration paths under the same group are `shipping_message`, `payment_message`, `no_delivery` and `algorithm`. The engine reads ordered active rules once per request and prepares per-store, per-method lists. It never recollects totals. Category assignments, indexed catalog rules and selected product attributes use batched queries. Account and inventory lookups run only for relevant fields. Account history uses conditional SQL aggregates with request-local caching.

Magento declarative schema creates `kramkit_restriction_rule` and `kramkit_restriction_rule_history`. Restrictions and zones use the same tables. Admin writes lock the current rule set, check revisions and zone references, and store the previous snapshots in one transaction. A failed bulk change rolls back every affected entry. Previous versions remain in storage until deletion. The editor displays the latest 20. Rule records include an Admin user ID and a UTC change time. The simulator does not write scenarios to these tables.

The backend checks the Magento form key and ACL. Grant **Manage Shipping and Payment Restrictions** only to roles allowed to change shared checkout rules. **Delete Restrictions and Revision History** and **Configure Shipping and Payment Restrictions** control deletion and configuration.

## Shopper messages

A notice rule adds escaped text on the cart and checkout. In the standard checkout, JavaScript observes changes to shipping, billing, methods and totals. The Hyvä layout loads a separate listener for cart updates and checkout events. A POST to `kramkitrestrictions/checkout/notices` requires the current form key. It reads the current session quote, verifies the shopper and website, and returns only messages with private, no-store headers.

Luma keeps unavailable rows visible and excludes them from automatic selection, restoration and clicks. The Hyvä cart estimator removes unavailable radios and shows the explanation. Hyvä Checkout can hide native error rows, so it requests the corresponding explanation in the notice block. Editing the shipping address in the supported Hyvä form clears a newly restricted selection before the quote is saved. The selected method is also checked when the shipping step is evaluated.

The address preview is temporary. Notices use the stored quote amounts. An unsaved price or discount can therefore be reflected after the next persisted step. When estimated rates are unavailable, active carrier metadata may be used. Visibility of notices is advisory. Server-side checks enforce rules against the real quote.

Wallet filtering applies at cart render time to native PayPal Express and Payflow, Payment Services PayPal, Apple Pay and Google Pay, and supported Braintree PayPal funding options, Apple Pay and Google Pay. Shared product pages and mini-carts are outside this cart-specific filter. Test alternate buttons, native apps, custom checkout renderers and direct provider requests separately.

## Run a repeatable scenario

From the Magento root with the module installed under app/code, adjust the example store ID to an existing store view. For a Composer deployment, change the path to the installed package.

```sh
module=app/code/KramKit/ShippingPaymentRestrictions
php bin/magento kramkit:restrictions:simulate \
  "$module/docs/examples/cart.json" \
  --draft "$module/docs/examples/limit-cod.json" \
  --fail-on-empty
```

The [sample cart](examples/cart.json) has a discounted subtotal of 250. The [draft payment rule](examples/limit-cod.json) blocks cash on delivery from that amount. With no other rules the result for `cashondelivery` is `live=false` and `proposed=true`. Both flags mean **blocked** when true. Bank transfer remains available to the rules engine. The report includes the winning rule, condition outcomes and a list of candidate sets that would be empty.

Omit `--draft` to compare saved active and preview rules. A standalone CLI draft counts as a new rule for priority ties. A checkout test exported while editing a saved rule includes a `replace` object with its `id` and `revision`. When you run that test with `--draft`, the proposed list replaces the original rule, just as the Admin editor does. A changed or missing original requires a fresh export. Without `--draft` the suite checks the current stored rules. An enforcement switch that is off always leaves the live list unchanged.

| Exit code | Meaning |
| --- | --- |
| 0 | Comparison completed |
| 1 | Invalid file, scenario or rule, or an operational error |
| 2 | With --fail-on-empty, a list is empty or an eligible delivery has no remaining payment |
| 3 | A test suite has a different set of permitted methods from its expectations |

Each input is a local JSON object up to 300 KB. Supply up to 50 exact codes per method type as comma-separated strings. A scenario can omit one method type. Virtual scenarios skip shipping. Additional product attribute inputs use keys such as `attribute:material` with a comma-separated list of option IDs. Simulation is read-only and never places an order.


## Model a mixed cart and its delivery options

The report's `pairs` contain the allowed payments per delivery, with eligibility flags for each side. The `stranded` list contains only proposed deliveries without a remaining payment. Supply `shipping_totals` by delivery code to override `shipping_cost` and `grand_total` independently. Other fields stay constant across the matrix. For a new zone draft, `zone_match` is true, false or null when address data is missing.

Use `channel` equal to `admin` or `storefront`. The website comes from the supplied store view. Supply up to 100 separate objects in `items`. Enter quantities and line totals or unit prices for aggregate comparisons. Without lines, supplied product facts form one synthetic row. Add history windows with keys made from days, a colon and comma-separated status codes in rule order, for example `{"history":{"30:complete":{"order_count":2}}}`. With no history map a scalar input applies to every window. No actual account or stock records are fetched by the simulator.

## Repeat expected results in CI

Select **Export checkout test** after comparing a synthetic cart. To test a group, combine the entries in the `cases` arrays. Each entry has a name, scenario and expected proposed methods. The expectation can contain shipping, payment and per-delivery payment sets. The order of codes does not matter. A missing method, an unexpected method, or a blocked delivery included in the expected pairs fails the test.

Run the [two boundary cases](examples/checkout-tests.json) against the sample draft in a clean store. Use up to 100 cases per file. Review exported conditions and example IDs before sharing a file.

```sh
module=app/code/KramKit/ShippingPaymentRestrictions
php bin/magento kramkit:restrictions:simulate "$module/docs/examples/checkout-tests.json" \
  --draft "$module/docs/examples/limit-cod.json" --fail-on-empty
```

When an expected result differs, the command returns 3 even if there is also a warning about an empty list. The suite report identifies the changed methods without echoing the input carts.
