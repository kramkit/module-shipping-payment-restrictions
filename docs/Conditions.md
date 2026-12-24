# Conditions and schedules

## Decide when a rule runs

Pick websites, store views and a channel. Empty website or store selections are unrestricted. When both are filled, the store must match both. **Admin orders** uses Magento's Admin area. **Storefront and API** includes storefront requests and cart APIs. The store's enforcement switch still applies.

Lower priorities run first. Each method keeps its earliest matching decision. A configured stop also ends later evaluation of undecided methods of the same type when the rule matches. An exception protects a native choice. Magento retains control over activation and pricing.

Schedules and scope apply before promotion shortcuts. **Skip for coupon codes** and **Skip for cart price rule IDs** win over **Activate for cart price rule IDs**. Activation skips the ordinary condition groups. To require a promotion together with other facts, use a coupon or applied rule ID condition within an **All** group.

## Choose a group scope

Choose **All** or **Any** for the groups and again for each group's conditions. Use up to ten groups of ten conditions each. No groups means an unconditional rule within its scope, schedule and promotion settings.

| Evaluate | How conditions are applied |
| --- | --- |
| Whole cart | Values are pooled by field. Category and price can match different products. |
| Any product | At least one product must satisfy the group's tests on its own. |
| Every product line | Each top-level cart line must have a matching product or component. |
| No product | A populated set of products must contain no matches. |
| Matching lines | Count distinct matching top-level lines. |
| Matching units | Compare the quantity on matching lines. A matching parent takes precedence over its children. |
| Matching subtotal | Sum base row totals before discounts on the matching tier of each line. A priced parent takes precedence. |

For example, a cart holds one lamp in category 31 at 20 and a desk in category 32 at 200. A whole-cart group for category 31 and unit price above 150 matches. An **Any product** group using the same tests does not. A configurable variant uses its parent line for pricing. Test bundle configurations separately, particularly dynamic pricing and separately shipped components.

## Field reference

Use Magento's base currency for amounts and its configured weight unit. Payment-only conditions require a payment rule.

| Area | Values and interpretation |
| --- | --- |
| Destination | Country code, region code, name or ID, postcode, city and street lines. A virtual delivery uses billing. |
| Delivery zone | One or more saved zone IDs. Any included area qualifies unless an exclusion applies. The nonempty fields of each row must all match. Missing details that could affect inclusion or exclusion leave the result unknown. |
| Billing | Country, city, region, postcode and company text are payment-only. They may be unknown before billing is provided. |
| Checkout | Customer group ID, quote and base currency codes, and virtual status as yes or no. A selected shipping code is payment-only. |
| Totals | Base subtotal before or after discounts, subtotal including tax, discounted subtotal including item tax and compensation, absolute discount amount, quantity, number of product lines and delivery weight. Base grand total and base shipping charge are payment-only. |
| Promotions | Quote coupon code and applied cart price rule IDs from the quote, address or items. Catalog price rule IDs use indexed product membership for the website, customer group and store time. Membership alone does not establish the final price. |
| Product | SKU, product ID, type, attribute set ID, tax class ID and directly assigned category IDs. Include child categories explicitly. |
| Product line | Effective quantity, base unit price, base subtotal, unit weight and base row discount. |
| Inventory | Contains backordered units as yes or no, backordered quantity and proposed inventory source code. See the inventory notes below. |
| Product attributes | Promotion-enabled product attributes. Compare stored option IDs or raw values. A source with option labels can have different stored codes. |
| Shopper | Signed in as yes or no, customer and account website IDs, days since registration, UTC registration date, age in years, gender option ID and checkout email domain. |
| Company | Company ID, company status, company user status, company administrator and company role IDs. Billing company text is independent of the account. |
| Customer attributes | Visible merchant-created select, multiselect and boolean fields. Availability can differ by website. |
| Purchase history | Completed order count and sales, days since the latest order, and order count or sales by status and lookback period. |

**Look up option IDs** shows up to 500 choices. Boolean options use 1 and 0. Review rules before removing an attribute or disabling its use in promotions.

## Company accounts

Company ID can come from the customer extension attributes. The other fields depend on enabled Adobe Commerce B2B company services. The storefront uses the authenticated buyer's selected account after verifying membership. Admin orders use the assigned customer's default account. Disabled company functionality, an unverified selection or missing data leaves affected fields unknown.

| Field | Accepted values | Example |
| --- | --- | --- |
| Company status | `pending`, `approved`, `rejected`, `blocked` | `approved` |
| Company user status | `active`, `inactive` | `active` |
| Company administrator | `yes`, `no` | `no` |
| Company role ID | Positive integer IDs from the selected company | `3, 7` |

Rules accept a comma-separated list of exact values, or a presence check. A role matches if any assigned ID appears in the list. The simulator takes one status per field and accepts multiple role IDs. It never looks up a live buyer. Use the administrator field for company owners who have no ordinary role assignment.

To restrict invoice terms to approved buyers, put an **Allow** exception for the existing invoice method first. Require an approved company, active membership and the authorized role in the same group. Add an explicit exception for owners if needed. Follow with a **Block** rule for that method. Check a guest, an inactive member, an owner and an account with a different role. An unknown status will not match a negative comparison. Always test the fallback rule.

## Account history

Account fields require an assigned customer and a compatible identity context. Guest and mismatched identities have no account history. Use a separate group for guests. The email domain and billing company can be supplied by a shopper and should never act as proof of identity.

History uses non-guest orders on the quote website. Counts include all matching currencies. Sales sum original base grand totals in the current base currency and do not subtract refunds. Completed metrics use the complete order state. Other history fields include all statuses unless you specify status codes. An empty status field and zero days mean all time. A positive day count uses rolling 24-hour periods from the current time. A customer without orders has no latest-order date.

## Inventory

Backorder checks use indexed stock for the website with reservations and the item's stock-management and backorder settings. Repeated SKUs consume available units in row order. For multiple deliveries, address order determines allocation. Unknown inventory can leave the quantity unset. For a cart containing only backordered lines, use **Every product line** with the backorder flag.

The source condition makes a read-only forecast for the requested quantities and destination. Select an algorithm in store configuration. The default priority algorithm runs locally. A distance provider may send address data to an external service. Virtual deliveries have no source. Unavailable forecasts have no source codes. A forecast neither reserves stock nor guarantees the eventual shipping warehouse.

## Enter values

- Use comma-separated values. Text comparisons ignore case and preserve accents. Use `BULKY-*`, `*XL` or `*linen*` to match prefixes, suffixes or substrings. Text fields also support contains and does not contain where applicable.
- Method targets accept exact codes or a trailing wildcard. A single `*` targets every method for block or keep actions. Always provide an effective exception or alternative before activating a blanket block.
- Postcodes ignore spaces and hyphens. Numeric ranges such as `01000..01999` include both endpoints and require the same width on the address. Letter-and-digit ranges such as `K1A..K9Z` compare prefixes with the matching letter and digit pattern. Combine them with the relevant country.
- A postcode containing only spaces and hyphens counts as missing. A matching line with an unknown quantity or amount leaves its corresponding aggregate unknown. A real zero remains a valid value.
- During multishipping, a missing delivery subtotal or grand total cannot be inferred from the full cart. A partial inventory allocation that cannot ship the whole delivery does not establish a source match.
- The simulator accepts yes and no for signed-in, virtual and backorder flags. A line with a positive backorder quantity establishes a backorder. A precise cart total requires stock quantities for every line or explicit no-backorder flags for the remaining lines.
- Missing values fail both positive and negative membership tests. Use explicit empty and present comparisons where supported. Zero is a value. Numeric thresholds are non-negative decimals with up to four decimal places.

## Schedule a restriction

From and through dates include their full start day. Start times are inclusive and end times exclusive. Enter both times or leave both empty. Empty weekday selection means every day. Enter excluded dates as comma-separated YYYY-MM-DD values.

A Friday window from 22:00 to 02:00 covers Friday at 22:00 and Saturday at 01:59. Saturday at 02:00 is outside it. The weekday, date range and excluded dates use Friday. Time follows each store's local clock.
