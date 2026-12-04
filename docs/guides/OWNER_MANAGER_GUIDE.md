# Owner and manager guide

The Owner controls everything, including who may do what. Managers do what their role allows. Set-up of a new venue: `../SETUP.md`.

## Every day

**Before service**
- **Home:** check the attention list. Look for:
  - printers down;
  - the print service offline;
  - an earlier day not closed;
  - payments waiting;
  - sync issues;
  - stock low or out.
- **Assign tables** to the waiters on duty.
- Make sure each cashier **opens a till shift** with the right float.
- **Pricing:** check that today's happy hours and events are right. Home shows "Prices now".

**During service**
- **Print status:** tickets that need attention (try again, print elsewhere, or cancel after telling the kitchen).
- **Electronic payments** (Confirm payments): confirm MoMo and card payments that are not automatic, only after checking the money arrived in the merchant account or terminal. Look into mismatches.
- **Corrections:**
  - voids of sent items need a reason and **back to stock / wasted**;
  - discounts need a reason;
  - paid bills are corrected only with **Correct this bill**.

**After service**
1. Every cashier **closes their shift** (counted cash).
2. **Day close:** read the figures and the checks. Fix the blockers:
   - orders still open: carry them over only as Owner, with a reason;
   - payments waiting;
   - drawers open;
   - offline work not yet synced;
   - sync conflicts.
3. When the day closes, its figures are **frozen**. Later corrections show as "corrections today" on the next day.

## Every week
- **Reports → Summary, By item, By staff** for the week.
- **Discounts, Voids, Refunds and reversals:** look for unusual patterns (one person, one reason, one table).
- **Electronic payments:** no confirmed payment without a provider reference, and no open mismatch.
- **Stock:** count the shelves (**Count**) and check the **Report** for waste and count differences.
- **Print health:** printers that fail often need attention, paper or a cable.

## Permissions (Owner)
- **Roles** set what each job may do; **Users** can add or remove single permissions for one person.
- **Waiters and cashiers** should not get report, stock-adjust or settings permissions.
- **Who may correct** sent items, payments and paid bills (`orders.void_sent`, `payments.reverse`, `orders.amend_paid`): keep this to trusted managers. Everything they do is in the **Audit log**.
- **Leaving staff:** switch the user **off** the same day. A switched-off person can no longer sign in, not even offline (after the venue agent's next update, within a minute).

## What the system will not do (on purpose)
- **No deletions:** it never deletes orders, payments or stock history. Every correction is a new, signed record.
- **No silent refunds:** a MoMo or card refund stays "to refund" until the provider confirms.
- **Promotions are not owed by sponsors.** The Promotions report shows what the venue absorbed. It is information only.
- **Stock never blocks a sale.** Low stock is an alert, not a lock.

## Where to look when…
| Question | Screen |
|---|---|
| How much did we sell / collect today? | Home, then Day close |
| Who voided or discounted what? | Reports → Voids / Discounts, or Audit log |
| Did a MoMo payment really arrive? | Electronic payments, and Reports → Electronic payments |
| Why does the drawer differ? | Till shift (history) and Reports → Shifts and day close |
| What did the kitchen use? | Stock → Report and History |
| What happened while the internet was down? | Sync issues |
