# Pilot acceptance checklist

> The pilot is **not** run by the development team without the Owner's explicit approval. This is the checklist the Owner and manager use to accept it.

**Pilot:** a real service on the venue's **real** hardware (printers, tablets, venue PC, Wi-Fi), with trained staff and the manager present. It runs after the rehearsal in `SETUP.md` step 17. Keep a paper fallback (order pads, a calculator, receipt book) at the till for the first service.

**Venue:** __________ **Date(s):** __________ **Manager:** __________ **Witness:** __________

## A. Before the doors open
- [ ] Set-up done (`SETUP.md`); prices on the menu checked line by line by the Owner
- [ ] Every printer passes **Test print**; paper widths and accents correct
- [ ] Print service **online**; backup printers set
- [ ] Every staff member trained and signed (`TRAINING_CHECKLIST.md`)
- [ ] Cashier shifts opened with counted floats
- [ ] Payment methods agreed for the pilot:
  - [ ] cash only
  - [ ] plus manual MoMo/card confirmation
  - [ ] plus automatic providers (only with go-live approval for live payments)
- [ ] Backup of the database taken (`DEPLOYMENT.md` §3)

## B. During service
| # | Check | Pass | Notes |
|---|---|---|---|
| 1 | Orders reach the right printer within a few seconds of **Send** | ☐ | |
| 2 | No ticket lost: every sent order has its ticket (spot-check 10) | ☐ | |
| 3 | Bills print with the right prices, service charge and venue details | ☐ | |
| 4 | Cash change is right; receipts print | ☐ | |
| 5 | MoMo / card (as agreed in A) recorded and confirmed correctly | ☐ | |
| 6 | A void, a discount and a split are done by the manager without help | ☐ | |
| 7 | A printer turned off for 2 minutes: tickets go to the backup or wait, none lost | ☐ | |
| 8 | (If offline is installed) the router unplugged for 5 minutes: orders, tickets and cash continue; everything syncs; **Sync issues** empty | ☐ | |
| 9 | No screen error seen by staff (write down any) | ☐ | |

## C. After service
- [ ] Every shift closed; cash differences explained
- [ ] **Day close** passes all checks and closes
- [ ] Reports → Summary matches the day close; By method matches the money in the drawers, the MoMo merchant account and the card terminal
- [ ] Discounts, Voids, and Refunds and reversals reviewed by the Owner
- [ ] Stock: the counts of 3 to 5 chosen items match the system (or the differences are explained)
- [ ] `storage/logs/laravel.log` has no errors from the service
- [ ] Staff feedback written down

## Decision
- [ ] **Accepted:** continue with the new system (then `GO_LIVE_READINESS.md`)
- [ ] **Accepted with fixes** (list them, with dates)
- [ ] **Not accepted:** back to the previous way of working; reasons:

**Owner:** ____________ **Date:** ________
