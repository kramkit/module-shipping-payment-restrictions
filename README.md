# KramKit Shipping and Payment Restrictions

> [Guided demo](https://kramkit.com/extensions/shipping-payment-restrictions/#demo) · [Screenshots](https://kramkit.com/extensions/shipping-payment-restrictions/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/shipping-payment-restrictions/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=shipping-payment-restrictions)

## 2.1.2-rc.1 · Staging release

The simulation command checks the JSON input during the read and rejects local files larger than 300,000 bytes.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**Version 2.1.1 · Magento 2 · MIT**

Control which shipping and payment methods a shopper can use. In **Marketing → Promotions → Shipping and Payment Restrictions**, start with a sample rule, compare a draft against live checkout and inspect which condition changed the result. The module ships with no rules. All features are included under the MIT license. There is no module subscription, account or remote rules service.

## What merchants can do

- Hide a carrier service or payment method, restrict checkout to a list, or protect an existing choice with a higher-priority exception.
- Assign allowed methods by shipping service, SKU, product or category in bulk. Start from a catalog edit page or the rule library.
- Combine delivery zones, exceptions, product conditions on the same line, quantity and amount thresholds, backorders, inventory sources, promotions and purchase history.
- Select websites, store views and checkout channels. Schedule in store time with overnight periods and excluded dates.
- On stores with Adobe Commerce B2B, include the shopper's company, account status, membership, administrator flag and roles in the same conditions.
- Hide restricted methods, show an unavailable delivery option with a reason, or add a localized cart and checkout notice.
- Inspect the deciding rule and every proposed shipping and payment combination. Export the expected choices to repeat the test from the command line.
- Review bulk changes in Preview. Copy, import, export and restore revisions with protection against concurrent edits.

Magento remains responsible for native availability, prices and payment processing. The extension rechecks the actual selections before order placement. It installs no tracking scripts and stores no simulation inputs. The default inventory algorithm runs locally. Check the data use of any other algorithm you choose.

## Install on staging

Use the PHP version supported by your store. The package declares PHP 8.2 or later within PHP 8 and Magento Framework 103.0.6 or later within 103. See [Composer requirements](composer.json) for the full list. The compatibility chapter identifies the builds, checkout themes and test coverage for each environment.

**Upgrading from 2.1.0** — The patch separates the request state compatibility contract from its public interface. Existing rules and database schema require no migration. Refresh the module and recompile dependency injection as part of the standard deployment.

**Upgrading from 2.0.x** — No schema changes or rule conversion are required. Keep installed shared dependencies used by other modules. Refresh the module, recompile dependency injection and deploy the affected frontend and Admin assets. Rebuild the RequireJS configuration and the matching script integrity manifests together. Test a change of destination in a fresh checkout session.

**Upgrading from 1.0** — Existing definitions, IDs and history use the same two tables. Unset options retain the earlier behavior. Version 2 requires the Magento Inventory APIs and native source selection modules in the manifest. Confirm the inventory stack is enabled before updating. Review your existing filters with the simulator, refresh static content and repeat your store's checkout tests.

1. Verify the required Magento inventory modules are enabled. KramKit Core is optional for extension inventory and update checks. The rules work independently of Core and AI Assistant.
2. Extract this archive directly into `app/code/KramKit/ShippingPaymentRestrictions`. Keep only one installed copy of the module.
3. Back up staging and review pending schema changes. Run the standard Magento deployment from the store root.

```sh
php bin/magento module:enable KramKit_ShippingPaymentRestrictions
php bin/magento setup:upgrade
php bin/magento cache:clean config layout block_html full_page
```

For production-mode deployment, compile dependency injection and deploy static assets for all required locales, including the Admin locale.

```sh
php -d memory_limit=2G bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean config layout block_html full_page
```

## First rule in five steps

1. Grant the appropriate role **Manage Shipping and Payment Restrictions**. Sign in again if the menu is missing.
2. Open **Marketing → Promotions → Shipping and Payment Restrictions**. Choose **Limit cash on delivery by order value**.
3. Verify the payment code, store views and base currency. Start in **Preview**.
4. Choose **Test draft**. Enter cash on delivery and an alternative as candidates. Compare discounted subtotals of 249.99 and 250. Expand the decision to see the checks.
5. Test on staging with the real payment provider. Change the rule to **Active** and save when ready.

For an immediate pause, open **Stores → Configuration → Sales → KramKit Shipping and Payment Restrictions** and set **Enforce active rules** to **No** at the intended scope. The rule library remains available.

## Documentation

- [Merchant guide and recipes](docs/Merchant.md)
- [Conditions and schedules](docs/Conditions.md)
- [Checkout integration and CLI](docs/Integration.md)
- [Compatibility matrix](docs/Compatibility.md)
- [Performance measurements](docs/Performance.md)
- [Verification and limits](docs/Verification.md)
- [Product plan](docs/Plan.md)
- [Release notes](CHANGELOG.md)
- [License](LICENSE)
