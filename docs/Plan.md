# Product plan

## Merchant outcome

A merchant can describe who should see a checkout method, test borderline carts before enabling a rule, and understand a later rejection. Magento's quote submission paths must reject stale selections when current rules block them. The entire rule system is free under the MIT license.

## Delivery sequence

1. **Decisions.** Define a common rule format for shipping and payment. Test ordering, overlapping restrictions, partial addresses, wildcard targets, store-local time and overnight schedules.
2. **Checkout.** Read actual quote data, filter offered rates and payments, check selections and recheck the converted order before placement. Keep native availability authoritative. Avoid totals collection and session reads in the evaluator.
3. **Operations.** Provide an Admin rule list, visual condition groups, starter rules, draft simulation, revision history, copying and rollback. Scope the emergency switch by store view. Keep the simulator free of customer records.
4. **Verification.** Exercise rule storage and optimistic locking, real rate and payment lists, rejected selections, the final order guard and a permitted path on a local Magento installation. Inspect the packaged files, configuration and English handbook.

## Version 2 priorities

1. Define reusable areas and rule scopes. Preserve unknown address values, check dependencies and keep old rule definitions readable.
2. Avoid false matches in mixed carts. Evaluate the same product against all conditions, aggregate distinct lines and read stock, promotion and account data only when needed.
3. Keep alternative payments visible for each delivery. Let the merchant supply rate-specific totals and turn a successful preview into a repeatable test.
4. Explain a missing choice without exposing internal rule names. Keep merchant messages store-specific and validate current quote ownership before returning notices.
5. Support catalog assignments and batch changes with one atomic revision check. Protect native pricing when restrictions are evaluated.

## Acceptance criteria

- No rules, disabled rules and preview rules preserve live checkout.
- A restriction can depend on destination, customer group, cart contents, money, coupon, store view and time. Payment may depend on the selected shipping method.
- An exception can protect a native choice. No decision can create a carrier rate or activate a payment provider.
- A merchant can identify competing decisions and spot a scenario with no remaining method before applying a draft.
- Changes are version checked. Restoring a revision creates another version. An editor cannot overwrite another editor's newer revision silently.
- The package installs independently of any checkout theme or payment gateway. Declared platform and integration coverage must reflect the checks actually run.

- A referenced zone cannot be removed while dependent rules remain. An outdated revision cancels the entire bulk change.
- The simulator identifies an eligible delivery without payments even when another delivery still works. A regression suite detects lost methods and unexpected availability.
- Shopper notices remain private to the cart. Tests must verify a different session and a changed destination.

## Version 2.1 acceptance

- Install with the rules module alone on fresh Magento and Mage-OS source builds. Verify CLI setup before any customer tables exist and exercise both saved and in-memory shipping estimates.
- Check that indexed decisions agree with the full trace. Measure exact and wildcard lists up to 5,000 rules, including a postcode change in the same request.
- Verify that a buyer switching company cannot inherit roles from the previous company. Make buyer fields available in simulations without looking up live customers.
- Exercise native express and payment service guards before number reservation. Keep the final quote checks active for alternate order paths.
- Test the cart, delivery step and payment step under both Hyvä themes and Luma. Exercise the Admin editor with keyboard focus and plain-text validation errors.

## Further validation

Collect merchant feedback on the rule editor and scenario templates. Measure complete checkout response times under realistic concurrent traffic. Run sandbox orders and returns with configured gateways, repeat company switching on Adobe Commerce B2B and commission an independent accessibility review.
