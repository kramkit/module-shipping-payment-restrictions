# Verification and limits

## Local audit of 2.1.0

The test environment ran Magento Open Source 2.4.9, PHP 8.4.18, MySQL 8.4.8, en_US and KramKit Core 0.1.0. Two store views used Hyvä Default and Default CSP 1.5.7 with Hyvä Checkout 1.3.16 and Magento Luma 100.4.9 with the standard checkout. The installed module was refreshed from source. The existing restriction tables were reused. This release has no schema changes.

### Browser acceptance

A guest added a stocked simple product in a browser on each of the three theme configurations. The test enabled Free Shipping and Bank Transfer alongside Flat Rate and Check / Money order. Three temporary rules applied to the sample SKU. One restricted free delivery at US postcode 94105, another restricted Check / Money order with Flat Rate, and the third restricted Bank Transfer from three units.

| Action | Hyvä Default and Default CSP | Luma |
| --- | --- | --- |
| Change the cart to three units and return to one | The quantity restriction appeared and the cart returned to one unit. | The quantity restriction appeared and the cart returned to one unit. |
| Select Free Shipping at 90210 and change to 94105 | On continuing, checkout applied the address, removed Free Shipping, showed the reason and required a new selection. | The unavailable row showed the reason and Free Shipping was cleared. |
| Choose Flat Rate and continue to payment | The charge was €5. The delivery notice appeared and only Bank Transfer was offered. | The charge was €5. The notice appeared and only Bank Transfer was offered. |
| Finish the session | The test cart was emptied. | The test cart was emptied. |

The RequireJS configuration and four module scripts matched the integrity manifest for each of the three themes. Refresh static assets and integrity data together whenever scripts or mixins change. Checkout responses enforced CSP on each theme. Cart responses used report-only mode.

### Automated checks

The two-store run with alternative methods available completed **173 integration checks per store view**. The total includes cleanup assertions. Repeated runs, browser checks, unit tests and the independent storage, history, Admin and CLI checks are separate.

| Suite | Checks per store | Observed result |
| --- | ---: | --- |
| Simulator | 41 | Tested company status, role ID lists, membership, delivery-specific payment lists, exact thresholds, mixed carts, stale expectations, zone drafts and malformed input. |
| Customer and scope | 25 | Thirteen storefront and twelve Admin-area checks covered the assigned customer, absent identity, billing, website and channel isolation, history, coupon exceptions, promotions and the enforcement switch. The temporary account and rules were rolled back. |
| Checkout | 65 | Tested rate filtering, missing and stale methods, amounts, estimates, unavailable copies, a shared all-carriers message, no payments, virtual delivery, multishipping events, native express hooks, Payment Services reservation guards, wallet visibility, inventory selection and order guards. |
| REST and GraphQL | 27 | A real guest cart retained native choices and prices. Direct restricted selections failed. Stale selections returned empty results. Permitted alternatives succeeded, and changing the saved address restored the original methods. |
| Storefront HTTP | 15 | Exercised the guest cart, theme markup with only an unavailable-rate rule, invalid keys, private responses, Unicode reasons, projected addresses, independent sessions and cleanup. |

With the original store configuration restored, each store also passed 65 checkout checks and 26 API checks. The optional pair of alternative methods was absent in that configuration.

| Additional verification | Result |
| --- | --- |
| Unit and frontend tests | 175 PHPUnit tests with 3,619 assertions passed under PHP 8.4.18 and again under 8.5.3. All 15 Node tests passed, including the installed checkout resolver, simulated Alpine and Magewire behavior, company fields, focus, error reporting and live regions. |
| Repository and history | Create, edit, restore, stale revision rejection, transactional batch rollback, zone dependency protection and cleanup passed. Temporary SQL tables verified customer, website, currency, status and time-window isolation. |
| Admin | Authenticated requests verified the library, validation, edited and stale drafts, assignments, company and group filters, product groups, bulk conflicts and history. Fixtures were removed and the session was signed out. |
| CLI | Verified successful comparisons, invalid data, empty method lists and changed expectations with exit codes 0, 1, 2 and 3. |
| Packaging | PHP and JavaScript syntax, PSR-12, Magento coding-standard error checks, PHPCompatibility analysis for 8.2–8.5, Composer validation, 20 XML documents and dependency injection compilation passed. |

### What the tests did not cover

The permitted order path used an offline probe that stopped at the order placement boundary. No order was created and no payment gateway was contacted. The customer tests used native session and repository data with an uncommitted profile. They did not submit a browser login or complete an Admin sale. The physical test product had backorders disabled. Positive backorder quantities, composite items and partial source allocations were tested with synthetic inputs. The native inventory test used the priority algorithm.

Live transactions, full multishipping purchases, other checkout renderers, real Adobe Commerce B2B profiles and remote distance services need separate acceptance testing. See the compatibility chapter for the exact platform matrix. A payment provider or carrier can still decline an option allowed by the rules.

## Reproduce the checks

Use a disposable development store with the module enabled, no active restrictions, a salable simple product, a valid US address configuration, a nonzero Flat Rate charge, Check / Money order enabled and the priority inventory algorithm. The examples assume Hyvä on store 1 and Luma on store 2. Replace SIMPLE-SKU and store IDs with local fixtures. For the extra GraphQL selection check enable Free Shipping and Bank Transfer on the disposable stores. Keep transactions, scheduled jobs, provider connections and outbound mail isolated. The scripts are for local development only.

```sh
module=app/code/KramKit/ShippingPaymentRestrictions
vendor/bin/phpunit --no-configuration --do-not-cache-result \
  --bootstrap app/bootstrap.php "$module/Test/Unit"
php "$module/Test/Integration/Compatibility.php"
php "$module/Test/Integration/Repository.php"
php "$module/Test/Integration/History.php" --isolated
node --test "$module"/Test/Frontend/*.test.js
php "$module/Test/Integration/Simulator.php" --isolated 1
php "$module/Test/Integration/Scopes.php" --isolated frontend 1
php "$module/Test/Integration/Scopes.php" --isolated adminhtml 1
php "$module/Test/Integration/Checkout.php" --isolated SIMPLE-SKU 1
php "$module/Test/Integration/Api.php" --isolated SIMPLE-SKU 1
php "$module/Test/Integration/Storefront.php" --isolated SIMPLE-SKU 1 hyva
php "$module/Test/Integration/Storefront.php" --isolated SIMPLE-SKU 2 luma
```

Run the store-specific simulator, scope, checkout and API commands again with store ID 2. Use Node 20 or later for the frontend suite. The unit tests use PHPUnit data provider attributes. The repository test exercises status changes and removes its test records. The history check requires permission to create temporary tables. The simulator check requires no active or preview rules. The checkout test rolls back its fixtures. The scope checks insert a temporary customer inside a transaction and roll it back. The HTTP tests require an empty rule library, PHP cURL, REST, GraphQL and a local HTTP store resolved to IPv4 loopback. They briefly save scoped active rules and create isolated guest carts. The storefront check expects the standard guest routes and Check / Money order. Run one integration script at a time. Confirm cleanup before reusing a store after an interrupted process.

## Staging checklist

1. Confirm a clean baseline with all required customer groups and the actual carrier and gateway codes. Include zero-value carts and the native free payment method.
2. In preview, compare below, at and above every threshold. Check a destination change, coupons, mixed carts, selected shipping and billing-only carts.
3. Verify a protected exception and a competing restriction. Test an alternate store and both sides of any time window.
4. Activate on staging. Refresh checkout, retry a stale selection and verify the allowed path with a sandbox gateway. Check Admin order creation, express entry points and multiple deliveries where used.
5. Restore a revision and verify that pausing enforcement returns native availability. Remove disposable rules and test carts.
