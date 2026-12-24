# Merchant guide

## Choose the intended outcome

Start in **Marketing → Promotions → Shipping and Payment Restrictions**. The library shows effective enforcement per store, priority, status, method codes and scope. Use the search box to find a rule by name or code. Type and status filters can be combined.

| Action | Effect on codes in the list | Effect on other codes |
| --- | --- | --- |
| Block listed methods | Restrict and reject | Continue to the next rule |
| Block unlisted methods | Continue to the next rule | Restrict and reject |
| Keep listed methods | Protect an available choice from later rules | Continue to the next rule |

The first decision wins **for each method**. Lower priority numbers run first, from 0 through 9999. A tie uses the lower rule ID. A saved rule keeps its ID when edited. A copy receives a new ID.

**Stop lower-priority rules** ends evaluation for other methods of the same type when this rule's conditions match, including methods outside a block list or inside an allowed list. Earlier decisions remain in place. Leave it off when several rules should narrow the choices together.

A keep rule cannot create a shipping rate, make an inactive gateway available, override native country restrictions or change the price. Two rules that block unlisted methods can leave no usable option. Test the intersection of their lists, including zero-value and virtual carts.

## Find the right code

Use **Configured shortcuts** to append codes found in active store configuration. A carrier shortcut such as `flatrate_*` covers all its services. For a single service, use the carrier and method joined by an underscore, for example `flatrate_flatrate`. Payment methods use their own code, for example `banktransfer`.

The shortcuts combine configuration across store views. A configured provider may decline a particular quote. For dynamic services, use the exact codes returned by that provider for a representative cart. Never enter a storefront label as a code.

## Test changes without affecting shoppers

**Disabled** excludes a saved rule from both live checkout and the library simulation. **Preview** includes it only in proposed results. **Active** enforces it wherever the store switch is on.

Use **Simulate checkout** to compare the saved library. **Test draft** also substitutes the open editor for its saved version. It treats the open draft as enabled for the proposed calculation, even if its selector says Disabled. The test never saves a change.

1. Enter exact candidate codes for the methods the provider would normally offer. The matrix tries each candidate delivery with the payment candidates. The main payment rows use the selected delivery code.
2. Enter the store, local time and relevant cart values. Use hypothetical values. Enter IDs for groups, categories and attribute options. Leave unknown address fields blank.
3. Select **Compare methods**. **Kept** means these rules permit the choice. **Blocked** means a restriction removes it. Expand a decision for rule names, condition results, exceptions and lower-priority matches.
4. If every candidate in a list is blocked, add a valid alternative or narrow the conditions. Test the same scenario in a real cart, especially if the provider can change service codes or eligibility.

The sample inputs are editable examples. The simulator does not calculate taxes, discounts, shipping rates or gateway approval. It uses the supplied discounted subtotal, falling back to the original subtotal if omitted.

Use **Amounts by delivery method** for shipping-cost and grand-total differences. If no value is entered, the row uses the sample cart amount. Test different coupons, taxes, sources or destinations as separate scenarios. Use **Product lines** for a mixed cart. For virtual carts fill in the billing fields.

**Export checkout test** saves the synthetic inputs, evaluation time and expected proposed choices. Review the result before using it as a baseline. A separate draft export is needed to reproduce an unsaved rule. Keep customer data out of test cases.

## Assign methods and manage changes

1. Select **Assign methods** or open **Checkout restrictions** on a saved category or product. The catalog shortcut opens a new tab with that ID filled in.
2. Choose a shipping method, category ID, product ID, SKU, customer group, customer ID or company ID as the condition. Use up to ten customer or company IDs per row. For shipping method conditions, select the permitted payments. For all other conditions, choose either shipping or payment.
3. Enter allowed method codes. Add a row for each independent condition. Multiple matching lists normally intersect. A rule for product A allowing only pickup and another for product B allowing only courier leave no common choice.
4. **Save as previews** creates regular editable rules. Set priority, scope, messages and exceptions as needed. Simulate a mixed cart and check every eligible delivery.
5. Select the reviewed entries in the library. Apply **Active** together. A stale revision cancels the entire action. Select all applies to the visible search results. Changing a filter clears the selection.

## Reuse a delivery zone

Create a preview zone named **Northern districts**. Include country CA and postcode range `K1A..K9Z`. Add an exclusion row for country CA and postcode `K2P*`. Test an included address, an excluded one and a missing postal code. Save and select its ID in the delivery zone condition of a preview rule. Activate both together. The zone must remain active while an active rule uses it. Any saved reference prevents deletion unless removed in the same operation.

## Eight ways to start

| Scenario | Rule | Boundary to test |
| --- | --- | --- |
| Limit cash on delivery | Block `cashondelivery` when discounted subtotal is at least 250 | 249.99, 250, and a coupon that crosses the threshold |
| Protect wholesale payments | Keep `banktransfer` for a verified wholesale group at priority 10. Block it generally at 100 | Compare a guest and a wholesale shopper |
| Require pickup for bulky goods | Block unlisted shipping methods with `instore_pickup` as the list and SKU `BULKY-*` | Verify that the pickup provider actually serves the destination |
| Exclude remote postcodes | Block `freeshipping_*` for the chosen country and postcode range | Try each endpoint and the next postcode outside it |
| Require prepayment for pickup | Block `cashondelivery` when shipping is `instore_*` | Switch between delivery and pickup |
| Backordered goods | Block express services for carts with backordered units | Use fully stocked and mixed carts |
| New accounts | Block cash on delivery when completed order count equals zero | Compare a new account, a repeat buyer and a guest. Account history is unknown for guests |
| Limit express parcels | Block the actual express codes for shipping weight above 20 | Check the store weight unit, 20 and 20.01 |

Examples are templates. Verify local group IDs, currency, units, shipping services and provider codes before activation. The wholesale exception requires a later restriction to make a visible difference.

## Recover from a change

Open an existing rule and select **Revision history**. The last 20 prior snapshots show the editing Admin ID and UTC timestamp. Load an earlier version as a preview, review scope and status, test it and save. This creates another revision. If another administrator saved first, reload the rule and reconcile the changes.

**Copy** starts a disabled draft. **Export JSON** downloads the current editor values without the database ID, revision or editor identity. **Import JSON** validates one rule at a time and initially disables it. Review IDs across stores and environments. An export can contain coupon codes, SKUs and commercial thresholds. Treat it as business configuration.

**Delete rule** permanently removes the rule and its full revision history. Use Disabled to retain it instead. Configuration access is separate from editing. Editing access covers the shared rule library across all store views.

## What shoppers see

**Hide** removes a method. The message still applies to a rejected direct selection. **Hide and explain** adds a notice to the cart and checkout for a matching method. **Show as unavailable** is available for delivery. It exposes an unavailable rate with an error in grouped lists. Luma displays the explanation in the method list. The Hyvä estimator and Hyvä Checkout display the explanation separately when the unavailable radio is omitted. Other themes may hide such rates. Select **Show one reason per carrier** to reduce repetition. Store settings also allow one delivery message when every method is restricted.

Use plain text with an action the shopper can take, such as “Choose pickup for {products}.” The field accepts up to 500 characters. A store-view message takes precedence over the rule message and the configured default for that method type. Blank messages fall back to a general explanation. The token `{method}` gives the code. The token `{products}` uses up to five matching SKUs from product groups or a generic phrase. Keep internal details such as purchase history in the notes.

Notices describe the current quote or address estimate. Actual rates and totals can change after Magento saves the next step. A provider or theme can also show its own error.

If no methods appear, check native availability first, compare the actual codes against the rule library, review store scope and time, and check for intersecting lists. Pause the relevant rule or switch off enforcement at the affected store view while investigating.
