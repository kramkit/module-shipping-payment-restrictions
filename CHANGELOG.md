# Release notes

## 2.1.2-rc.1

The simulation command checks the JSON input during the read and rejects local files larger than 300,000 bytes.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 2.1.1

- Move the request state compatibility contract to a separate interface file. Cached services keep Magento's native request reset contract where available and keep their existing reset hook on earlier versions.
- Add regression checks for the public interface name, reset method signature and the six cached services. Existing rules and database schema require no migration.

## 2.1.0

- Index exact method codes and prefixes by store, channel and method type. Evaluate shared conditions once per rule and address. Reuse candidate lists when a customer edits the address. Recalculate decisions on every call.
- Reuse the same evaluation for payment choices in each row of the simulator. Preserve full traces for individual methods.
- Add optional company status, company user status, administrator and role conditions, including selected-company verification, input validation and simulated buyer profiles.
- Check native Express and credit methods, Adobe Payment Services order reservations and hosted checkout preparation before handing off to a provider.
- Delay simulator dependencies until the CLI command runs so setup can create its first tables. Support the Magento 2.4.6 reset and console contracts. Make KramKit Core optional.
- Check shipping estimates even when the platform calculates totals without saving the address. Keep the Hyvä form interceptor separate from ordinary quote saves.
- Improve form labels, keyboard focus, validation, contrast and announcement behavior. Preserve the last good message during a temporary request failure.
- Add a reproducible benchmark, plugin contract checks, differential tests and coverage of the Admin workspace. Existing rules, IDs and revisions require no migration.

## 2.0.1

- Fixed stale selected shipping and payment responses in GraphQL and REST, including a GraphQL field error when another carrier remained available.
- Kept disabled delivery options out of Luma automatic selection, stored choices and clickable rows. Updated Hyvä address changes, totals, step validation and shopper messages.
- Scoped notice rendering to the store, website and checkout channel. Preserved native selection behavior with no applicable display rules.
- Corrected configurable parent pricing, catalog SKUs, stock forecasts, incomplete delivery totals and customer facts during Admin orders.
- Preserved unknown amounts and partial backorder information. Normalized promotion IDs and tightened validation for postcodes, condition scopes, flags, product lines and history periods.
- Made edited draft exports reproducible with the CLI. A stale revision now triggers a refresh request.
- Added regression coverage for both checkout themes, native quote and customer contexts, the cart APIs and the decision engine. The database schema is unchanged.

## 2.0.0

- Added delivery zones, excluded areas, numeric postcode ranges and alphanumeric prefix ranges. Zone references are checked on every write.
- Added per-product matches, aggregate lines, quantities and subtotals, catalog rule membership, tax-aware totals, sales rule activation and exemptions.
- Added account attributes, company fields, purchase history by status and period, stock and inventory source conditions. The Magento Inventory modules listed in Composer are now required.
- Added website and channel scopes, an option to stop lower-priority rules, skipped dates, internal notes and per-store messages.
- Added optional cart and checkout notices, unavailable delivery rates and cart shortcut filtering for supported wallets.
- Added bulk assignments, catalog shortcuts and transactional status changes. Kept the existing tables and saved rule format compatible with 1.0.
- Added a delivery and payment matrix with per-rate totals, product-line scenarios, exported regression tests and CLI checks for newly blocked or unexpectedly available choices.
- Isolated the native shipping price calculation from filtering. Extended validation to cart estimates and the native express reservation step.

## 1.0.0

- Added a shared Magento Admin library for shipping and payment rules with six starter examples, grouped conditions, store scope, schedules, priorities and exceptions.
- Added a live and proposed comparison with condition details, empty-list warnings and a read-only CLI command.
- Added JSON import and export, revision checks, history and restoration through a preview draft.
- Added quote-level filtering, selection checks, pre-order validation and an optional KramKit Checkout handoff check.
- Included unit, storage, checkout and local HTTP integration checks. No restrictions are installed by default.
