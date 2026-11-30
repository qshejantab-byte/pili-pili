# Billing, payments, receipts and shifts (phase 4)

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

**Expected cash** = opening float + confirmed cash payments (amount + tip). Change handed back never entered the drawer, so it is already left out.

On closing:
- counted − expected = variance;
- a variance needs a note;
- a closed shift never changes.

Each person closes their own shift. Seeing other people's shifts needs `shifts.view_all`. Day close is phase 5.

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

Every change writes an audit row with the user, the action and the before/after values: `bill.created`, `bill.versioned`, `bill.discounted`, `bill.service_charge_removed`, `bill.split`, `bill.printed`, `bill.paid`, `payment.recorded`, `payment.confirmed`, `payment.failed`, `payment.cancelled`, `payment.expired`, `receipt.printed`, `receipt.reprinted`, `order.paid`, `order.reopened`, `shift.opened`, `shift.closed`. Denials are logged as `access.denied`.
