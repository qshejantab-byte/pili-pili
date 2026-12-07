# Stock (Phase 8, simplified 2026-12-07)

> **Owner decision, 2026-12-07: families and products.** Stock is counted only for the items where it is switched on (drinks, packaged products, pizzas, anything the venue counts). The stock is set on the item itself in **Products** (back office): tick **Count the stock of this item**, choose the unit, say how much **each item sold uses** (1 bottle, 1 slice, 0.25 kg, 50 ml…), type the quantity in stock and an alert level. Units: counted one by one (piece, bottle, can, glass, cup, shot, plate, portion, slice, pack, box, carton, crate, bag, sachet, jar, tin, tray, roll; none converts into another: a crate is not always 24 bottles), weighed (kg, g) or measured (L, ml).
>
> Behind the scenes nothing new was invented: the item gets its own stock line (`items.stock_item_id`) and a one-line recipe "1 sold = the amount each item uses", kept by `ProductStock` (app/Services/Stock). So Send, voids, offline sales, the ledger and the report below all work exactly as before. The **Recipes** tab, the **New stock item** button and the stock and recipes import files are gone from the app; the recipe API stays for this internal use. Turning stock off keeps the line and its history; turning it on again continues it. The unit cannot change once the line has movements.
>
> Section 4 (recipes) and the recipe parts of sections 1 and 2 describe the engine; staff no longer edit recipes.

Simple restaurant stock: stock items, recipes, deduction when items are **sent**, voids back to stock or as waste, receiving, adjustments, waste, physical counts, alerts and a report. It is not procurement: there are no suppliers, purchase orders, invoices or costs.

Contents:
1. Staff guide
2. Concepts
3. Units and exact quantities
4. Recipes and versions
5. When stock moves
6. Voids and waste
7. Receiving, adjusting, waste and counting
8. The ledger and how to check it
9. Offline operation
10. Report
11. Permissions
12. Troubleshooting
13. Limits

---

## 1. Staff guide (one page)

**Where:** menu → **Stock**. You only see the buttons your role allows.

| I want to… | Do this |
|---|---|
| Count the stock of a drink or packaged product | **Products** → its family → the item → tick **Count the stock of this item** → unit, how much each item sold uses, quantity in stock (leave empty if not counted: it shows **Not counted yet**) and alert level → **Save**. |
| Stop counting an item | Untick it. Its history stays. |
| Record a delivery | **Receive** on the item → quantity and unit (you may type grams for a kg item) → optional delivery note number. |
| Throw something away | **Waste** → quantity and a reason (spoiled, dropped…). |
| Correct a mistake | **Adjust** → a positive or negative quantity (`-0.5`) and a reason. |
| Count the shelf | **Count** → the quantity you counted. The screen shows the difference with the system. Tick the confirmation, give a reason, save. If something was sent while you were counting, the app asks you to look again. |

- Stock leaves **when items are sent** to the kitchen or bar, never at billing or payment.
- Cancelling a sent item **with counted stock** asks **back to stock** or **wasted**: choose what really happened. For other items nothing is asked and no stock moves.
- **Low** and **Out** items appear at the top of the home screen.
- Nothing in the history can be edited or deleted. A mistake is corrected with a new adjustment or count.

## 2. Concepts

| Term | Meaning |
|---|---|
| **Stock item** | Something the venue counts: an ingredient (beef, rice, oil) or a product sold as it is (a bottle). One record per thing, however many recipes use it. |
| **Recipe** | What one sold unit of a menu item uses. A menu item without a recipe uses no stock: nothing is invented. |
| **Movement** | One line of the stock ledger: opening (first count), received, sent, back from void, waste, adjustment or count. |
| **Level** | The running balance. It always equals the sum of the item's movements. |

The status of a stock item:
- **Not counted yet**: no first count. The level is unknown, which is not the same as zero. There is no alert, and the offline estimate is not shown.
- **Out**: zero or less. A negative level means more was sent than was counted or received. Count it.
- **Low**: at or below the alert level.
- **In stock**: otherwise.

Sales are **never blocked** by stock numbers. The plan's optional "block sending when out" setting is not built. Counts in a busy kitchen are not reliable enough to refuse a customer's order.

## 3. Units and exact quantities

| Kind | Units | Stored in |
|---|---|---|
| Mass | g, kg (1 kg = 1 000 g) | grams |
| Volume | ml, L (1 L = 1 000 ml) | millilitres |
| Pieces, bottles, packs, portions | each is its own kind | itself |

- **Conversion** only happens within a kind. kg ↔ g works. kg → L, or bottle → pcs, is refused.
- **Storage:** quantities are stored as `DECIMAL(15,3)` in the base unit, so 0.001 g is the finest step.
- **Arithmetic:** PHP works in **integer thousandths** of the base unit (`App\Support\Qty`). For example 1.5 kg = 1 500 000. There is no floating point anywhere, so a level always equals the sum of its movements exactly.
- **Input:** a decimal comma (`2,5`) is accepted. A quantity finer than the base unit is refused (`too_precise`).
- **Display:** the screen shows quantities in the item's own unit, without useless zeros (`1.25 kg`). The ledger also keeps the quantity as typed (`entered`, for example "2000 g").
- **Changing an item's unit:** only within its kind (kg → g), so history stays valid.

## 4. Recipes and versions

- **Versions:** saving a recipe creates **version n+1** (`recipe_versions` + `recipe_lines`). Old versions are never edited.
  - `items.recipe_version_id` points at the current one.
  - `items.track_stock` now simply means "has a recipe". The old manual checkbox on the Menu screen is gone.
- **What each Send uses:**
  - each sale movement stores the `recipe_version_id` it used;
  - a later recipe change never rewrites past movements;
  - Sends after the save use the new version.
- **Saving without a real change** does not create a version. Typing 0.2 kg instead of 200 g is the same quantity.
- **Removing every line** removes the recipe: the item uses no stock from then on. Its history stays.
- **One line per stock item** in a recipe (validation plus a unique index). Two lines for the same ingredient would double-count.
- **Audit:** every save is in the audit log (`recipe.saved` / `recipe.removed`), with the lines before and after.

## 5. When stock moves

| Event | Movement | Balance |
|---|---|---|
| **Send** (online, or an offline Send when it syncs) | `sale`: recipe quantity × units sent, per ingredient | − |
| Item added while amending a paid bill (it was served) | `sale` | − |
| Void, back to stock | `void_return` | + exactly what that line took |
| Void, wasted | `waste` linked to the void | 0 (it already left at Send) |
| Receive | `receive` | + |
| Waste (spoiled, dropped) | `waste` | − |
| Adjustment | `adjust` | ± |
| Count / first count | `count` / `opening`: the difference | becomes the counted quantity |
| Bill, payment, receipt, reprint | none | none |

**Exactly once:**
- each movement has a unique `source_key`: `sale:<line>:<stock item>`, `void:<void>:<stock item>`, `manual:<request uuid>`;
- the database refuses a second one;
- a retried Send (same request id) returns the first batch and deducts nothing;
- two Sends at the same instant are serialised by the order lock, and the same request id is checked again after the lock;
- a retried manual entry returns the first movement.

Every movement records:
- the actor;
- `occurred_at`, the original time;
- `business_date`;
- `created_at`, the real recording time;
- the order, line, send batch, void and recipe version where relevant;
- the reason and reference;
- the balance before and after.

Stock items are locked in id order, so two Sends touching the same items cannot deadlock.

## 6. Voids and waste

The void dialog asks **back to stock** or **wasted** only when the line took counted stock at Send (it has `sale` movements); the server then requires the answer. A line without them has no disposition and moves nothing. With counted stock:

- **Back to stock** gives back `(what the line took ÷ units sent) × units voided`, taken from the line's **own sale movements**. It is never computed from today's recipe. Example: 5 brochettes × 200 g = 1 000 g taken; voiding 2 gives back 400 g, so 600 g is used.
- **Wasted** records a `waste` movement of −400 g with **no balance change**: the stock left when the items were sent. The waste report shows it, and the level is not deducted twice.
- **Never more than taken:** together, returns and waste for a line can never exceed what it took. Phase 5 already caps voided units at the quantity sent, and the ledger checks again.
- **The original sale movement is never changed.**

## 7. Receiving, adjusting, waste and counting

`POST /api/stock/items/{id}/movements` with `type`, `quantity` (text), `unit`, `reason`, `reference`, `client_uuid`.

| Type | Permission | Quantity | Reason |
|---|---|---|---|
| `receive` | `stock.receive` | > 0 | optional (+ reference) |
| `waste` | `stock.adjust` | > 0 (taken off) | required |
| `adjust` | `stock.adjust` | ≠ 0, signed | required |
| `count` | `stock.count` | ≥ 0, the counted quantity | required |
| `opening` | `stock.count` | ≥ 0, first count only | — |

- **A count** records the difference (counted − level) as its movement. The new level is the counted quantity.
- **Counting while the item moves:** the count sends `seen_balance`, the level shown when the dialog opened. If anything moved meanwhile, it is refused (`stock_changed`) and the person checks again.
- **After the first count:** an `opening` is refused (`stock_already_counted`). Use a count.
- **Audit:** every manual entry is in the audit log (`stock.receive`, `stock.adjust`…), with the level before and after.

## 8. The ledger and how to check it

- **No changes to history:** `stock_movements` rows refuse updates and deletes in the model. There is no API to change them.
- **Database checks:**
  - `balance_after = balance_before + balance_change`;
  - the signs per type (a sale is negative; a receive or return is positive);
  - `recipe_lines.quantity > 0`.
- **Reconciliation:** `php85 artisan stock:check` (and the report screen) confirms two things:
  - every level equals the sum of its movements' `balance_change`;
  - each movement starts where the previous one ended.

  It lists any item that does not match and exits with an error.
- **Two quantities per movement:**
  - `quantity` is what happened;
  - `balance_change` is what it did to the level.

  They differ only in two cases: waste of a voided item, and an offline movement already included in a later count (§9).

## 9. Offline operation

**What the agent knows:**
- the snapshot carries `stock.recipes` (current version and lines per menu item) and `stock.items`, with levels **as of** the snapshot time;
- quantities are integers in thousandths.

**An offline Send:**
- it records, **in the same SQLite transaction** as the outbox operation and its tickets:
  - the recipe version used for each line (`payload.recipes`: line uuid → version id or null);
  - the quantities used, in the `stock_used` table;
- a crash or restart keeps them.

**What staff see offline:**
- the offline screen shows **Stock (estimate)** to anyone with `stock.view`, with three numbers:
  - *last known* (with its time);
  - *used here since*;
  - *estimate*;
- it says that deliveries, counts and sales recorded online during the outage are not included;
- items never counted have no estimate;
- the agent never presents it as the real level.

**When the agent syncs:**
- the cloud replays the Send through the same `OrderService::send`;
- it uses **exactly the recipe version the agent used**, even if the recipe changed in the cloud meanwhile (a note is added to the sync record);
- the original time, business date and person are kept;
- exactly-once rules are as in §5;
- a version that does not belong to the item becomes a visible **Sync issue** (`invalid`), and nothing is deducted;
- an agent older than 1.5 sends no map, so the current recipe is used.

**A count made in the cloud during the outage:** the count already saw the physical stock the offline sales took. When those sales arrive later, dated **before** the count, they are recorded as consumption (they appear in the report) but with **no balance change**. They point at the count (`counted_in_id`), and the history says "Already included in a later count". Example from the end-to-end run:
1. 0.6 kg was used offline at 20:04.
2. The cloud counted 10.2 kg at 20:30.
3. Sync arrived at 20:40. The level stays 10.2: there is no double deduction.

The same rule applies to any movement dated before a later count.

**Concurrent offline orders:** each order's Send posts its own movements. Movements only add; they never overwrite a level.

**Between syncs:** the estimate counts Sends not yet applied by the cloud, and Sends applied after the last snapshot was taken. A Send drops out of the estimate once a newer snapshot includes it.

## 10. Report

**Stock → Report** (`reports.stock`), between two **business dates**, per stock item:

| Column | Meaning |
|---|---|
| Sent | All `sale` movements (online and synced offline, each once, on its own business date) |
| Back from voids | `void_return` |
| Waste | Waste after sending (voids) + other waste |
| Used (net) | Sent − back from voids − waste after sending: what customers were served |
| Received | `receive` |
| Adjusted | `adjust` |
| Count differences | `opening` + `count` differences |
| Level now | Current level and status |

- **Ledger check:** the report shows the check from §8 at the top.
- **History** (`stock.view`): every movement, filterable by date, item and type. Each one shows who, when, why, the order, what was typed and the level after.
- **No costs:** the report has no costs or values. Purchasing and accounting are out of scope.

## 11. Permissions

| Key | Allows |
|---|---|
| `stock.view` | See levels, history, recipes, and the offline estimate |
| `stock.manage` | Add and edit stock items (name, unit within its kind, alert level, on/off, first count while creating) |
| `stock.recipes` | Edit recipes |
| `stock.receive` | Receive |
| `stock.adjust` | Adjust and record waste |
| `stock.count` | Count and first count |
| `reports.stock` | Stock report |

- **New keys:** `stock.manage` and `stock.recipes` are new. The migration adds them to the catalogue.
- **Granting:** the Owner grants keys through roles or per-person overrides. No starter role gets them automatically.
- **Server checks:** the server checks every key. A movement's key depends on its type, and the check happens in the controller.

## 12. Troubleshooting

| Problem | What to do |
|---|---|
| "Not counted yet" | Do a first count (**First count** button). |
| Level is negative | Sends happened beyond what was counted or received. Count the shelf. |
| An item does not reduce stock | In **Products**, open it: **Count the stock of this item** must be ticked, with the right "Each item sold uses". |
| "The stock level changed while you were entering this" | Something was sent or received during your count. Close, check the new level, count again. |
| Report says some levels do not match their history | Run `php85 artisan stock:check`. Nobody may edit `stock_items.balance` by hand; restore from backup or post a correcting count, and investigate in the audit log. |
| An offline Send is a Sync issue with "invalid" | The recipe version it names does not belong to that item (an old agent or edited data). A manager reviews it in Sync issues. |
| History shows "Already included in a later count" | Normal: an offline sale arrived after a count that already saw it. |

## 13. Limits

- **Units:** there is a fixed list of units, with no custom ones such as crates of 24 or 33 cl bottles. Count crates as packs, or bottles as bottles.
- **Recipes:**
  - no sub-recipes (a sauce used in several dishes): list the sauce's ingredients in each dish;
  - no modifiers, such as "extra cheese" changing the recipe.
- **No costs:** stock has no costs, values or supplier data (out of scope).
- **Out-of-stock items can still be sold** (see §2).
- **Offline:**
  - the offline estimate is local only;
  - stock entries (receive, count…) need the internet.
- **Verified:**
  - automated tests;
  - a local end-to-end run with the real agent processes, simulated printers and several browser sessions, including a simulated outage and real concurrent Sends.

  **Not verified:** physical printers, a real network outage, venue tablets.
