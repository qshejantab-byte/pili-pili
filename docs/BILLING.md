# Billing, payments, receipts, shifts and financial controls (phases 4, 4b and 5)

How money flows through PILI POS, and the rules the code enforces. Plan references: `POS_REBUILD_PLAN.md` §5 steps 5, 6 and 8, and §5.2.

## Money

- **Amounts are whole RWF.** They are stored as unsigned integers and never handled as floating point.
- **Percentages are basis points** (10 % = 1000 bp). The service-charge setting is converted once, with `Money::percentToBasisPoints()`.
- **Rounding:** `Money::percentOf()` rounds half up.
- **Sharing out an amount:** `Money::allocate()` uses the largest-remainder method, so the parts always add up to the exact total.
- **Bill total** = items − discount + service charge. The service charge is calculated on the amount after discount. A tip is added at payment, on top of the bill.

## Bills

| State | Meaning | Can move to |
|---|---|---|
| `open` | Waiting for payment | `paid` (fully paid), `superseded` (replaced) |
| `paid` | Settled; it has a receipt | — (final) |
| `superseded` | Replaced by a newer version or by split bills | — (final; kept for history) |

- **What a bill contains.** "Print bill" bills every sent quantity that is not yet billed, at the price snapshotted on the order line. Menu prices are never read again.
  - Unsent items block billing.
  - The same request repeated (client UUID) creates nothing new.
- **Bill number.** The format is `B` + business date + daily sequence, for example `B261130-0007`.
  - A new version keeps the number and adds `v2`, `v3`…
  - A split creates new numbers that point to the original (`origin_bill_id`).
- **Never edited.** Bills and bill lines never change; the model refuses any edit or delete. A change before any payment produces a new version, and the old one is marked `superseded`. Changes include:
  - more items;
  - a discount (needs `pricing.apply_discount` and a reason);
  - removing or restoring the service charge (only if the venue allows it).
- **Locked once paying starts.** Once a payment is pending or confirmed, the bill is locked. Items ordered later go on an extra bill (origin `supplement`).
- **Every unit billed exactly once.** Each sent quantity is on exactly one active (open or paid) bill.

### Splitting

A split (needs `bills.split`) divides an unpaid bill by item and quantity into 2–6 customer bills:

- **Every unit goes to exactly one bill.** Anything missing or counted twice is refused.
- **Discount and service charge are shared out.** They are allocated in proportion with `Money::allocate()`, so the bills add up to the original total to the franc. The code checks this; if it ever differed, the whole split would roll back.
- **All or nothing.** The split runs in one transaction; the original becomes `superseded`.

## Payments

| Method | Created as | Counts as received when |
|---|---|---|
| Cash | `confirmed` | Immediately. The cashier enters the cash received; change = received − amount − tip. |
| MTN MoMo, card | `pending` | Someone with `payments.confirm` confirms it with the provider's transaction reference (phase 4). The provider's verified callback will do this in phase 4b. |

- **Shift required.** The person recording a payment needs an open shift (`shifts.open_own`).
- **Pending reserves money.** A pending payment reserves its amount: the most anyone can pay is total − confirmed − pending.
- **Expiry.** After 15 minutes a pending payment expires and frees the amount. A late MoMo that really arrived can still be confirmed while the bill has room.
- **Other endings.** A pending payment can also be marked `failed` (needs `payments.confirm`) or `cancelled` (by the person who recorded it, or someone with `payments.confirm`).
- **Transaction references.** A reference can be used once per method (database unique index), so the same money cannot be counted twice.
- **No overpayment.** An amount larger than what is left is refused.
- **Duplicates.** Every payment carries a client UUID, so a double tap or a lost answer records once. The app keeps the UUID until it gets a definite answer.
- **Concurrency.** Locks are taken in this order: order, then bill, then payment. In a live test, four processes paid the same bill at the same instant: one payment was recorded and three were refused.
- **Final states.** Confirmed, failed, cancelled and expired payments are final; amounts never change. Reversals are phase 5 and will be new records.

### Boundary for phase 4b (automatic confirmation)

`PaymentService::confirm($actor, $payment, $reference, source: 'provider')` is the single entry point. The phase 4b webhook handler must:

1. verify the provider's signature;
2. find the pending payment by its reference or attempt id;
3. call `confirm()` with `source: 'provider'`, or `fail()` when the provider reports failure.

Everything else is already enforced inside `confirm()`: locks, balance checks, the receipt and closing the order.

## Settlement

When confirmed payments reach the bill total:

1. the bill becomes `paid`;
2. its receipt is created and stored (`receipts.payload`, fixed);
3. the receipt prints on the cashier printer.

When every sent quantity of the order is on a paid bill, the order becomes `paid` and the table becomes `free`. A paid order takes no new items. A billed order that gets new items goes back to `open`.

## Printing

Bills and receipts are ordinary print jobs (`kind` `bill` / `receipt`). The phase 3 agent prints them on the first active cashier printer (`is_cashier`), or on its backup:

- **Fixed content.** A receipt's content never changes. Reprints add **COPY n** (needs `bills.reprint`).
- **Logo.** The venue logo is sent as a 1-bit raster (ESC/POS `GS v 0`).
- **Language.** Bills and receipts print in the customer's language, chosen on the bill screen (EN/FR).
- **Masked references.** MoMo and card references print as `***` plus the last 4 characters.
- **No cashier printer?** The bill is still valid and can be viewed on screen ("View bill" / "View receipt").

## Shifts

**Expected cash** = opening float + confirmed cash payments (amount + tip) − cash given back by reversals on this shift. Change handed back never entered the drawer, so it is already left out.

On closing:
- counted − expected = variance;
- a variance needs a note;
- a closed shift never changes.

Each person closes their own shift. Seeing other people's shifts needs `shifts.view_all`. Day close is described below.

## Permissions

| Action | Permission |
|---|---|
| View an order's bills | `bills.print`, `bills.reprint`, `payments.take`, `payments.confirm` or `orders.view_all`, plus access to the table/order |
| Create or print a bill; remove/restore the service charge | `bills.print` |
| Reprint a bill or receipt | `bills.reprint` |
| Discount | `pricing.apply_discount` |
| Split | `bills.split` |
| Record a payment | `payments.take` (+ open shift) |
| Confirm or fail a card/MoMo payment; list pending payments | `payments.confirm` (new in phase 4) |
| Cancel a pending payment | its recorder, or `payments.confirm` |
| Open / close own shift | `shifts.open_own` / `shifts.close_own` |
| Void a sent item | `orders.void_sent` |
| Approve or reject someone else's void (back office **Voids**) | `voids.approve` |
| Reverse a payment; mark a refund as made | `payments.reverse` (cash also needs the reverser's open shift) |
| Correct a paid bill (amendment) | `orders.amend_paid` (adding an item at a different price also needs `pricing.override`) |
| View the day-close report and closed days | `reports.dayclose` or `dayclose.approve` |
| View corrections (voids, reversals, amendments) | `reports.voids`, `reports.dayclose` or `dayclose.approve` |
| Close a day; add a note to a closed day | `dayclose.approve` |
| Carry an order over to the next day | Owner only |

Every change writes an audit row with the user, the action and the before/after values: `bill.created`, `bill.versioned`, `bill.discounted`, `bill.service_charge_removed`, `bill.split`, `bill.printed`, `bill.paid`, `payment.recorded`, `payment.confirmed`, `payment.failed`, `payment.cancelled`, `payment.expired`, `receipt.printed`, `receipt.reprinted`, `order.paid`, `order.reopened`, `shift.opened`, `shift.closed`, and from phase 5 `order_item.voided_sent`, `order.cancelled`, `payment.reversed`, `payment.refunded`, `bill.amendment_started`, `order.amendment_started`, `order_item.added_in_amendment`, `order.amendment_completed`, `order.carried_over`, `day.closed`, `day.note_added`, and from 2026-12-09 `void.approved`, `void.rejected`. Denials are logged as `access.denied`.

---

# Phase 5: financial controls

Nothing is ever edited or deleted to correct a mistake. Every correction is a **new, permanent record** linked to the original, with who, when and why. Model guards refuse updates and deletes, and database CHECK constraints keep the counters honest.

## Business day

- The venue runs on **Africa/Kigali** time (`APP_TIMEZONE`).
- A business day starts at `settings.day_starts_hour` (default **05:00**, Settings → *Day starts at*, 00–12) and lasts 24 hours. An order placed at 01:30 belongs to the previous evening.
- `App\Support\BusinessDay::today()` gives the open business day. **Once a day is closed, new activity goes to the next day**, even if the clock has not reached the next day's start yet.
- Orders, bills, payments, voids and reversals each store the business date they happened on. Payments and reversals use the date they were **confirmed / made**, not the order's date.

## Voiding sent items

A void removes units of a line that has already gone to the kitchen or bar.

- **Required:** `orders.void_sent`, a quantity and a reason: one from Settings, or typed by the staff member when none fits ("Other reason", 3–80 characters; `void_reason_id` is then empty and the typed text is the reason). An optional note.
- **Back to stock / wasted** is asked, and required by the server, **only when the line took counted stock** when it was sent (it has `sale` stock movements; the order shows `has_stock` per line). For anything else the disposition is left empty: nothing moves in the stock, and reports show it as **No counted stock**.
- **Before confirming**, the screen lists what will happen: the amount removed, the CANCEL ticket (or the cancelled ticket), a new bill version if it is on an unpaid bill, the stock effect, that the void is recorded with name, time and reason, and that a manager then reviews it (the Owner's own voids: approved at once).
- **Partial quantities** are allowed. A void can never exceed the units still standing (`order_items.voided_qty ≤ qty`, checked under a row lock and by a CHECK constraint). A second attempt at the same units is refused.
- **The original line is never changed** except its `voided_qty` counter, which only grows. Each void is its own row in `order_item_voids`, with the price, reason name, disposition and amount frozen at that moment.
- **Bills:** units come off the part not yet billed first. Then they come off an **open** bill, which is reissued as a new version (the old one stays `superseded`). Money already paid on it carries over (see *Lineage credit*). A unit on a **paid** bill cannot be voided directly: the answer is *void_needs_amendment* — correct the paid bill instead.
- **Kitchen and bar:** if the original ticket has not printed yet and every unit on it is voided, the ticket is cancelled. Otherwise a **CANCEL - DO NOT MAKE** ticket prints on the department's printer (agent 1.2.0, payload type `void`).
- **Whole order voided:** when every sent unit is voided and no bill holds money, the order becomes `void` and the table is freed.
- **Stock:** see `STOCK.md` §6.
- **Idempotent:** the same `client_uuid` returns the same void.

## Void review (owner decision, 2026-12-09)

A void **takes effect at once** (CANCEL ticket, off the bill, stock as above). It then waits in the back office screen **Voids** until a second person decides.

- **Who:** anyone with `voids.approve` (Owner always; Manager role by default). **Nobody reviews their own void** (`void_own`, 409), managers included. The **Owner's own voids are approved automatically** (`review_note` "Owner: approved automatically.").
- **Each void shows** the person who made it ("Voided by …"), time, table and order, item, quantity, amount, reason, note and the stock choice.
- **Approve** (optional note): nothing else changes.
- **Reject** (reason required, 3–255 characters):
  - order still **open or billed**: the voided units come back as a **new sent line** in a new send batch noted "Void rejected: <reason>", at the void's unit price. **No ticket prints.** A billed order reopens (`order.reopened`) so the next bill includes the item. If the goods had gone **back to stock**, they leave the stock again with the recipe the original line used; **wasted** goods are not touched (they already left);
  - order **paid, void or closed**: nothing can come back. The rejection is recorded as **not recovered** — the person who voided is known, for the manager to follow up;
  - an order **being amended** is refused (`order_being_amended`): finish the amendment first.
- **Once only:** a void is decided once (`void_already_reviewed`, 409). The void row itself stays unchanged; the decision is `review_status` (pending, approved, rejected), `reviewed_by`, `reviewed_at`, `review_note` and `reinstated_item_id`.
- **Offline voids** arrive after the sync as pending, like any other.
- **Day close** is blocked while a void of that day or earlier waits (`voids_to_review`).
- **Reports → Voids** has *Review* (Waiting, Approved, Rejected back on the bill, Rejected not recovered) and *Reviewed by*.
- Voids recorded before this existed were marked approved by the migration ("Recorded before void review existed."). The migration gives `voids.approve` to roles named Manager.
- **Known limits:** a reinstated line counts in the next ticket's "send n" number; a rejection of a wasted void leaves the waste record as it is.

## Reversing a payment

A reversal takes back all or part of a **confirmed** payment. The original payment is never changed except its `reversed_total` counter (CHECK `reversed_total ≤ amount`).

- **Required:** `payments.reverse`, an amount up to what is still reversible, and a reason.
- **When:** on the open (current) bill version, or on a paid bill **during an amendment**. Reversing a paid bill outside an amendment is refused (*reverse_needs_amendment*), so receipts stay true.
- **Cash:** the money comes out of the reverser's drawer. They need an open shift, and the shift's expected cash goes down by the amount. The reversal is marked `cash_returned`.
- **MoMo and card:** the reversal is recorded as **`refund_due`**. PILI POS does **not** claim the provider refunded anything. Staff make the refund in the MoMo app or on the card terminal, then press **Mark refunded** and type the provider's reference. This sets `refunded` with `refund_source = manual`.
- **Phase 4b boundary:** `PaymentService::markRefunded($actor, $reversal, $reference, source: 'provider')` is the single entry point a provider refund callback will use. It is the only change a reversal row ever accepts (`refund_due → refunded`).
- **Idempotent and concurrent-safe:** the same `client_uuid` returns the same reversal. Locks are taken order → bill → payment, so two people cannot reverse the same money.

## Lineage credit

A bill number can have several versions (v1, v2, v3…). Money is credited to the **line of versions**, not to one row:

```
netPaid(bill) = Σ (paid_total − reversed_total) over every version of the same number up to this one
balance       = max(0, total − netPaid − pending)
refundDue     = max(0, netPaid − total)
```

So when a voided item reissues a part-paid bill, the earlier payment still counts, and receipts list payments and reversals from every version.

## Correcting a paid bill (amendment)

1. **Start.** Someone with `orders.amend_paid` presses *Correct this bill* and gives a reason. An `order_amendments` row opens (only one per order at a time), the order becomes `amending` (it does not hold the table), and a **new version** of the bill is made with origin `amendment`. The paid version becomes `superseded`. Its payments and receipt stay exactly as they were.
2. **Change.**
   - **Remove units:** this is a void (reason, and back to stock / wasted for counted stock), linked to the amendment.
   - **Add a forgotten item:** a new line linked to the amendment, sent to the kitchen or bar as usual. A price different from the menu needs `pricing.override`.
3. **Settle the difference** through the normal screens:
   - new total higher: take a payment as usual;
   - new total lower: **reverse** part of a payment (cash from the drawer, or MoMo/card as *refund due*).
4. **Finish.** This is allowed only when net paid equals the new total exactly. Otherwise the server answers *amendment_to_collect* / *amendment_to_refund* with the amount. The bill is paid again, a **new receipt marked AMENDED** prints with the refund lines, and the order returns to `paid`.

An open amendment blocks the day close.

## Day close

**Who:** `dayclose.approve` closes; `reports.dayclose` can view. Screen: *Day close*.

**The report** for a business day has four parts:

- **Sales** (accrual: the day's orders, whenever they are paid):
  - `gross` = Σ qty × unit price of sent lines;
  - `voided` = Σ void amounts;
  - `discounts` and `service_charge` from active (open or paid) bills;
  - `net = gross − voided − discounts + service_charge`;
  - `billed` = Σ active bill totals; `not_billed` = (gross − voided) − Σ active bill subtotals;
  - `paid` = Σ netPaid of active bills; `outstanding = billed − paid + not_billed`.
- **Money** (cash basis: what moved that day, whatever order it belongs to), by method:
  - `received` = confirmed payment amounts, with `tips` shown separately;
  - `reversed` = reversals made that day;
  - `net = received − reversed`;
  - `refunds_due` = MoMo/card reversals not yet marked refunded.
- **Cash drawers:** every shift that took or gave back cash that day, with expected, counted and difference.
- **Promotions** (phase 6, corrected in 4b): what price rules cost the venue (menu price − price charged). Not income, not owed by sponsors.
- **Voids:** count, value back to stock, value wasted, value without counted stock. Plus *corrections today*: voids, payments and reversals made today on earlier days' orders, so they are visible without being counted twice in sales.

**Reconciliation** — independent checks; any failure blocks the close:

1. every active bill: Σ line totals = Σ qty × unit price = subtotal, and total = subtotal − discount + service charge;
2. every paid bill: netPaid = total;
3. sales identity: `net = billed + not_billed`, and `not_billed ≥ 0`;
4. every payment: `reversed_total` = Σ its reversal rows (and never more than its amount);
5. every order line: `voided_qty` = Σ its void rows;
6. (phase 6) every sent line matches its price snapshot: unit price = the snapshot's price, sponsor share = base − price (0 for a hand-set price). See `docs/PRICING.md`.

**No double counting:** sales count each order once, on its own business day. Money counts each payment on the day it was confirmed and each reversal on the day it was made. Tips are outside sales.

**Blockers** (the *Close* button stays disabled and the reasons are listed):

- unresolved orders (`open`, `billed`, `amending`) from this day or earlier that were not carried over;
- pending MoMo/card payments;
- open shifts that handled money that day;
- an earlier day that is not closed;
- a failed reconciliation.

**Carry-over:** only the **Owner** can carry an unresolved order to the next day, with a reason (`carry_overs`, once per order and day). The order stays open and appears in the next day's list. Its sales stay on its own day.

**Closing** stores a permanent `day_closes` row:

- a frozen **snapshot** of the whole report, the cash difference, the closer and a note;
- once per business date (unique), idempotent per `client_uuid`;
- a second close is refused (*day_closed*).

A closed day's figures never change: the screen shows the snapshot. Later corrections (a void or reversal on an old order) land on **today's** report under *corrections today*.

**Correction after close:** add a note (`day_close_addenda`, `dayclose.approve`). It is shown with the closed day, while the snapshot itself is never edited.

---

# Phase 4b: automatic MoMo and card payments

MTN MoMo and Pesapal plug into the existing flow: `PaymentService` stays the only code that changes a payment or a bill. Full detail is in [PAYMENT_PROVIDERS.md](PAYMENT_PROVIDERS.md).

- **When a provider is configured:**
  - a MoMo or card payment is **provider-managed**. It stays pending until a **verified** status query matches the reference, the exact amount and the currency; then it is confirmed with `confirmation_source = provider` and no person in `confirmed_by`;
  - it does not expire on the 15-minute timer;
  - nobody can confirm or fail it by hand.
- **When it is not configured:** the phase 4 manual confirmation stays.
- **Callbacks, IPNs, the customer's return and the cashier's *Check now*** only trigger a status query. A scheduled job (`payments:reconcile`) polls whatever is unsettled.
- **Applying an answer:** it happens under row locks; duplicates are no-ops; settled states never flip. Anything that does not fit opens a **reconciliation incident** with its evidence.

**Reversal vs refund:**

- A reversal is the internal accounting fact, and is never undone.
- A refund is the money reaching the customer:
  - `refund_due` → `refund_requested` (accepted by the provider, **not refunded**) → `refunded` (provider status or staff record), or `refund_failed`;
  - cash is `cash_returned` at once;
  - Pesapal refunds follow Pesapal's rules (one request per payment; mobile money in full only); MTN refunds stay manual;
  - the day close counts every refund not yet `refunded` as still owed.

**Permissions** (no new keys):

| Action | Permission |
|---|---|
| Start a provider payment | `payments.take` |
| *Check now* | `payments.take` or `payments.confirm` |
| Cancel | the cashier who started it, or `payments.confirm` (the provider is asked first) |
| See *Electronic payments* | `payments.confirm` or `payments.reverse` |
| Provider refund, manual refund record | `payments.reverse` |
| Resolve an incident | `payments.confirm` |

**Audit actions:** `payment.provider_requested`, `payment.provider_refused`, `payment.provider_unreachable`, `payment.provider_verified`, `payment.confirmed` (source provider), `payment.failed`, `payment.refund_requested`, `payment.refund_failed`, `payment.refunded`, `payment.incident_opened`, `payment.incident_resolved`.


## Moving an order to another table (orders.transfer)

Owner decision: **an order moves only to a free table; a table that already has an open order is refused. Orders are never merged.**

- **Who:** `orders.transfer`, plus access to both tables: `tables.view_all`, or both assigned to the person. The order keeps its waiter.
- **What can move:** an open order, or a billed one not yet paid. A paid or cancelled order cannot.
- **What moves:** only the order's table. Items, prices, promotions, bills, payments, sent tickets, stock movements and audit history stay exactly as they were. No ticket prints and no stock is deducted.
- **The record:** each move is a permanent `order_transfers` row (from, to, who, when, reason, business day) plus an `order.transferred` audit entry. The order screen shows "Moved from T1".
- **Safety:**
  - both tables and the order are locked in one transaction (tables in id order, so two moves cannot deadlock);
  - the database's one-active-order-per-table index is the final guard: two moves to the same table at the same instant give exactly one success (verified with two real processes);
  - a retried request (same id) moves once.
- **Offline:** moves need the internet, because the print station has no move. Offline work refers to orders by id, never by table, so work on a moved order still syncs. If, during an outage, the cloud moves an order onto a table and someone opens that same table offline at the venue, the offline order becomes the existing `table_busy` sync conflict for a manager. It is never merged.
