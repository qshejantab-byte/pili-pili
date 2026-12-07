# Pricing rules, events and sponsors (phase 6)

How PILI POS decides the price of an item, and the rules the code enforces. Plan references: `POS_REBUILD_PLAN.md` §4 *Menu & pricing* and §5 step 2.

## Model

| Table | What it holds |
|---|---|
| `sponsors` | A brand that *presents* an offer (name, contact, on/off). **Attribution only** — see *Accounting treatment*. |
| `events` | A named period, for example a match night: `starts_at` ≤ t < `ends_at`, in venue wall-clock time (Africa/Kigali), plus an on/off switch. |
| `price_rules` | One rule (see below), with `version` (raised on every edit), `created_by`, `updated_by`. |
| `order_items` (new columns) | `price_rule_id`, `sponsor_id` (attribution), `sponsor_share` (always 0 since phase 4b; legacy values are documented, never used) and `pricing`, a frozen JSON copy of the rule as it was when the line was priced. |

A **price rule** has these parts:

- **Target:** exactly one item **or** one family (a category in the code). The plan's model has no department targets.
- **Schedule:** either an **event** (the rule applies while the event runs and is switched on), or a **weekly window**:
  - the ticked weekdays (bitmask, Mon = 1 … Sun = 64);
  - a start and end time; an end before the start means the window runs past midnight;
  - optional `valid_from` / `valid_until` dates.
- **Type and value:**
  - `percent`: the value is in basis points, 1–10 000 (1 250 = 12.5 %);
  - `fixed`: RWF off;
  - `price`: a set price in RWF, which may be higher than the menu price, for example at a concert.
- **Optional:** a sponsor and a priority (−100…100).
- **Active** on/off switch.

Database CHECK constraints enforce the shape: one target only; an event **or** a complete window (never both); `valid_until ≥ valid_from`; percent between 1 and 10 000; `sponsor_share ≤ base_price`; and a sponsor share needs a sponsor.

## Selection order (deterministic)

`App\Services\Orders\PriceResolver` is the only pricing engine. Order entry, amendments and the POS menu all call it. For an item at moment *t*:

1. **Candidates.** Take the rules that are switched on, target the item or its category, and whose schedule covers *t*:
   - **event rule:** its event is switched on and `starts_at ≤ t < ends_at`;
   - **weekly rule:** a window that *opened* on a ticked weekday, within `valid_from … valid_until`, contains *t*. A window that runs past midnight belongs to the day it opened: Friday 22:00–02:00 still applies at Saturday 01:30, and still applies after a `valid_until` of that Friday;
   - a rule whose sponsor is switched off (the sponsorship ended) does not apply.
2. **Most specific wins:**
   1. an event rule beats a weekly rule;
   2. then an item rule beats a category rule;
   3. then the **higher priority** wins;
   4. then the **older rule** (lower id) wins.
3. **Exactly one rule prices the line. Rules never stack.**

*t* is converted to Africa/Kigali before any comparison, so the result is the same whatever timezone the moment is given in.

## Calculation (integer RWF, no floating point)

| Type | Unit price |
|---|---|
| `percent` | `base − Money::percentOf(base, bp)`. The discount is rounded half up: 12.5 % of 1 500 = 187.5 → 188 off → **1 312**. |
| `fixed` | `max(0, base − value)`, so never negative. |
| `price` | `value` |

The bill is then calculated from the line prices exactly as before: items − discount + service charge (calculated after the discount); tips go on top at payment.

**Worked example** (checked in the browser run and in `PricingTest`). A sponsored event rule sets Primus at 1 000 (menu 1 500); a weekly 20 % rule covers all beers.

| Line | Price |
|---|---|
| 3 × Primus | event rule wins (event beats weekly): 3 × 1 000 = 3 000; the venue absorbs 3 × 500 = 1 500 |
| 1 × Mützig | 1 800 − 20 % = 1 440 |
| 1 × Goat brochette | no rule: 3 500 |

Subtotal 7 940 + service charge 10 % (794) = **8 734 RWF**.

## When prices are fixed (snapshot rules)

- **When a line is added:** the price is resolved and frozen on the line (`base_price`, `unit_price`, `price_rule_id`, `sponsor_id`, `sponsor_share`, `pricing`).
- **Drafts keep that price**, the one shown on the waiter's screen when they tapped the item, even if the window closes before Send. Send never reprices. A retried add (same `client_uuid`) never creates a second line or a second price.
- **Hand-set price** (`pricing.override`): it replaces the rule's price. The snapshot still records what the system offered, and setting the line back to that price restores the rule.
- **Amendments:** an item added during an amendment is priced by the same resolver at the moment it is added.
- **Editing, switching off or deleting a rule** never changes an existing line, bill or receipt. Bills copy prices from the lines, and receipts are frozen payloads.
- **Deleting rules:** a rule that has priced an order line cannot be deleted (409 `rule_in_use`); switch it off instead.
- **Concurrent edits** are safe:
  - Rule edits lock the rule row and need the `version` the editor saw (409 `stale_rule` otherwise).
  - A line added at the same instant gets either the old or the new version, never a mix. Its `pricing.rule_version`, type and value prove which one.
  - The browser run fired 6 adds and 1 edit at the same moment from separate processes: each line matched one version exactly.

## Accounting treatment (corrected in phase 4b)

**The venue absorbs every promotional discount.** A sponsor never reimburses it.

- The promotional price is the real selling price: sales, bills, payments and the day close count what the customer was charged.
- The difference from the menu price is a **promotion cost** borne by the venue. It is shown, never counted as income, and never a receivable.
- A sponsor is **attribution** ("presented with Bralirwa"). The name stays on the rule, the order line's snapshot and the reports.

Example: menu 1 500, promotional price 1 000. The customer pays 1 000; the sponsor contributes 0; the venue absorbs 500.

**History (phase 6 wrongly treated the discount as owed by the sponsor):**

- Order lines and closed day snapshots are **never rewritten**.
- The migration records one **documented correction** per affected business day in `accounting_corrections` (kind `sponsor_not_receivable`): the legacy amount, the number of lines, and whether the day was already closed.
- The correction is shown next to the day close and in the promotions report.
- The day-close reconciliation ignores legacy `sponsor_share` values, because they are not money.
- The development database had no such data when the correction ran.

## Day close and reports

- **Day close:** a **promotions** section, with what price rules cost the venue that day, per rule (sponsor as attribution). A sixth reconciliation check confirms that every sent line still matches its frozen price.
- **Promotions report** (`GET /api/reports/sponsors?from=&to=`, screen *Promotions*): units sold at a promotional price, sales, and the cost absorbed per rule and item, plus any documented corrections for the period. Counted on each order's business day; voided units excluded.

## Permissions and audit

| Action | Permission |
|---|---|
| See, create, edit, switch on/off, delete price rules; preview | `prices.manage` |
| Create, edit, delete events | `events.manage` (listing also with `prices.manage`) |
| Create, edit, delete sponsors | `sponsors.manage` (listing also with `prices.manage`) |
| Promotions report | `reports.sponsors` |
| Type a price by hand on an order line | `pricing.override` (unchanged) |

Every change is audited with its before and after values:

- `price_rule.created`, `price_rule.updated`, `price_rule.activated`, `price_rule.deactivated`, `price_rule.deleted`;
- `sponsor.created/updated/deleted` and `venue_event.created/updated/deleted`.

The rule screen shows the rule's own history. Denied requests are logged as `access.denied`.

## Screens

*Pricing* has three tabs: Price rules, Events and Sponsors (each shown only with its permission).

- **Rule list:** each rule's status (applying now, scheduled, upcoming, expired, off), target, schedule, effect, sponsor, how many lines it priced, and the next time it applies. A rule can be switched off from the list, after a confirmation that says existing orders keep their price.
- **Rule editor:** guided steps (what, when, price), with a live **preview computed by the server** from the same code that prices orders. The preview shows:
  - every affected item with its old and new price and what the venue absorbs per unit;
  - warnings for no change, a higher price or a free item;
  - the next periods the rule applies;
  - each overlapping rule, which rule wins and why.
- **Overlap warning:** saving a rule that loses an overlap asks for confirmation first.
- **Order screen:** shows the price right now, the menu price struck through and the rule name; the menu refreshes every minute. Order lines, bills and receipts name the rule.

## Limitations

- Rules target items or categories, not departments, as in the approved plan.
- There is no "happy hour per area/table" and no combined promotions (buy X get Y), which the plan does not include.
- Receipts print the rule name from agent **1.3.0**. Older agents print the receipt without it (no failure).
