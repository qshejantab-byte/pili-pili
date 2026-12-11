# Venue acceptance checklist

> Everything here is done **at the venue, on the venue's own equipment**. Automated tests used simulated printers and browsers on a development PC, so no line below is ticked in advance.
>
> **Separate written approvals by the Owner:** production deployment, live payments, the pilot with real customers, and go-live. Ticking this list does not replace any of them.

**Venue:** __________ **Manager:** __________ **Installer:** __________ **Witness:** __________

| Part | Subject | When | Result (pass / fail / not applicable) | Date, initials |
|---|---|---|---|---|
| A | Before starting | First | | |
| B | Printers | Installation day | | |
| C | Devices | Installation day | | |
| D | Wi-Fi and network | Installation day | | |
| E | Internet outage | After B–D | | |
| F | Payments | After B–D | | |
| G | Backup and restoration | Before the rehearsal | | |
| H | Staff training and usability | Before the rehearsal | | |
| I | Rehearsal service | After A–H | | |
| J | Pilot service | After I, with approval | | |
| K | Sign-off | After J | | |

**Rules:** write the observed result, not what was expected. A line that fails stays failed until it was done again and passed. **Stop lines (⛔)** must pass before the next part.

---

## A. Before starting
- [ ] ⛔ The Owner approved in writing where the system runs for acceptance (server or venue PC): __________
- [ ] Version installed (commit or tag): __________ · Print station version (1.6.0 or later): __________
- [ ] Set-up done to step 16 of `../SETUP.md`
- [ ] ⛔ Prices and departments checked line by line by the Owner
- [ ] Void reasons checked; roles reviewed: who may void, move orders, discount, reverse, close the day
- [ ] Opening stock counted for every item that counts stock; unit and "each item sold uses" checked
- [ ] Automatic MoMo and card providers are **off**, and live payments are not allowed
- [ ] Paper fallback at the till (order pads, calculator, receipt book)

## B. Printers (each physical printer)
Follow `VENUE_TEST_PACKAGE.md` and record each printer in `VENUE_TEST_RESULTS.md`; then fill one column per printer here.

| # | Check | Kitchen | Bar | Till | Other |
|---|---|---|---|---|---|
| | Model / paper width / IP address | | | | |
| B1 | Fixed IP address; **Test print** works; the ruler fills exactly one line | ☐ | ☐ | ☐ | ☐ |
| B2 | Accents (é, è, ç) print correctly; big headings readable at arm's length | ☐ | ☐ | ☐ | ☐ |
| B3 | Paper is cut in the right place; nothing cut off | ☐ | ☐ | ☐ | ☐ |
| B4 | ⛔ One order with food and drinks: food prints **only** at the kitchen, drinks **only** at the bar | ☐ | ☐ | n/a | ☐ |
| B5 | The note for the whole send is on every ticket of that send; an item's note is under that item | ☐ | ☐ | n/a | ☐ |
| B6 | A void prints **CANCEL - DO NOT MAKE** with item, quantity and reason | ☐ | ☐ | n/a | ☐ |
| B7 | Bill and receipt: logo, venue details, service charge, totals, footer | n/a | n/a | ☐ | ☐ |
| B8 | ⛔ Switched off for 2 minutes during orders: tickets go to the backup or wait; none lost; other printers continue | ☐ | ☐ | ☐ | ☐ |
| B9 | Paper removed: write what **Print status** shows (depends on the model); tickets print after the new roll | ☐ | ☐ | ☐ | ☐ |
| B10 | 20 orders in 10 minutes: every ticket counted, none missing, none twice | ☐ | ☐ | ☐ | ☐ |

- [ ] ⛔ The venue PC restarted during service: the print station returns by itself and waiting tickets print. A ticket caught by the restart may print again marked **RETRY - CHECK FOR A DUPLICATE**
- [ ] The venue PC does not sleep, and Windows updates are set outside service hours

## C. Devices (each tablet, phone and till PC)
| Device | Model / screen | Browser and version | C1 | C2 | C3 | C4 | C5 | C6 |
|---|---|---|---|---|---|---|---|---|
| 1 | | | ☐ | ☐ | ☐ | ☐ | ☐ | ☐ |
| 2 | | | ☐ | ☐ | ☐ | ☐ | ☐ | ☐ |
| 3 | | | ☐ | ☐ | ☐ | ☐ | ☐ | ☐ |
| 4 | | | ☐ | ☐ | ☐ | ☐ | ☐ | ☐ |

- **C1** The app installs on the home screen and opens
- **C2** Nothing is cut off and there is no sideways scrolling, upright and turned
- **C3** Tables, order, Send, bill, payment and void can all be done with a thumb
- **C4** Complete in English and in French
- **C5** Signed in once online, so the device is listed in **Settings → Devices** (needed for offline)
- **C6** Battery lasts a full service, or a charging place is agreed

- [ ] One device switched off in **Settings → Devices**, as if lost: it can no longer use the offline service. Its user's PIN is changed too
- [ ] Automatic sign-out time tried during real work, and agreed by the manager

## D. Wi-Fi and network
- [ ] ⛔ Walk with a device signed in: every table, terrace, kitchen, bar and till. Places where **No connection** appears: __________
- [ ] Send an order from the farthest table: ticket after ____ seconds
- [ ] Staff devices, venue PC and printers are on the **same network**; customers use a separate guest Wi-Fi
- [ ] The venue PC and every printer keep their address after the router restarts
- [ ] All staff devices working at once with customers on the guest Wi-Fi: still usable
- [ ] Router, switch, venue PC and till printer on a UPS (or the risk accepted by the Owner)

## E. Internet outage
**What to expect:** the internet is down, but the venue's Wi-Fi, PC and printers work. Orders and printing continue through the venue PC; everything is sent when the internet returns. If the **venue PC or the Wi-Fi itself** is down, use paper.

**Preparation**
- [ ] Offline service installed with its certificate (`../OFFLINE_OPERATION.md` §4); every device signed in once online
- [ ] A cashier's till shift is **open before** the outage (it cannot be opened offline)
- [ ] Counted before the outage: stock of one drink ____ · tickets printed ____

⛔ **Unplug only the internet cable of the router (WAN); the Wi-Fi stays on.** Keep it out for at least 30 minutes.

| # | With the internet unplugged | Pass | Notes |
|---|---|---|---|
| E1 | The device shows **No connection** and **Work offline**; staff sign in with their PIN | ☐ | |
| E2 | Two devices take orders for different tables; each sees the other's order | ☐ | |
| E3 | **Send** with a note: tickets print at the right printers, marked OFFLINE, note included | ☐ | |
| E4 | Void a sent item **with** counted stock: Back to stock / Wasted is asked; CANCEL ticket prints | ☐ | |
| E5 | Void a sent item **without** counted stock, with a typed reason: no stock question; CANCEL ticket prints | ☐ | |
| E6 | Move an order to a free table; a busy table cannot be chosen | ☐ | |
| E7 | Print a bill and take cash with change; the receipt prints | ☐ | |
| E8 | A waiter without the permission cannot void or move | ☐ | |
| E9 | The venue PC is restarted during the outage: orders are still there | ☐ | |
| E10 | Staff know what must wait: MoMo, card, voids on a billed order, discounts, splits, refunds, opening or closing a shift, day close, the back office | ☐ | |

| # | Internet plugged in again | Pass | Notes |
|---|---|---|---|
| E11 | Everything is sent by itself; time taken: ____ | ☐ | |
| E12 | ⛔ **No ticket, CANCEL ticket, bill or receipt prints a second time** (count the paper) | ☐ | |
| E13 | ⛔ Every offline order, void, move and payment is in the normal POS once, with the right person and time | ☐ | |
| E14 | The stock of the counted drink is right: before − sent + back to stock | ☐ | |
| E15 | **Sync issues** is empty, or each line is understood and resolved by the manager | ☐ | |
| E16 | The shift and the day can be closed afterwards | ☐ | |

- [ ] E17 **Busy table case:** during an outage move an order to T__; meanwhile open T__ on a phone using mobile data. After the sync a **Sync issue** appears and the two orders are **not** merged
- [ ] E18 **Unstable internet:** plug and unplug 5 times in 10 minutes while ordering: nothing lost, nothing twice

## F. Payments
⛔ **No real electronic payment before the Owner's separate written approval.** Use practice orders.

**Without any provider**
- [ ] Cash: exact amount, with change, part payment, tip; the receipt is right each time
- [ ] Card recorded by hand with a terminal reference, without charging a card: it stays waiting until a manager confirms it
- [ ] MoMo recorded by hand with a practice reference: the same
- [ ] Split bill: the parts add up to the total
- [ ] Discount with a reason; service charge on, and removed if allowed
- [ ] Reversal of a cash payment: the drawer figure follows
- [ ] Correction of a paid bill: the AMENDED receipt prints and the original is kept
- [ ] The expected cash on shift close equals the practice money counted in the drawer

**Provider sandbox (test money only; needs credentials from MTN and Pesapal)** — `../PAYMENT_PROVIDERS.md`
- [ ] MTN sandbox: success, refusal, timeout
- [ ] Pesapal sandbox: success, refusal, refund request
- [ ] The internet lost while a payment is waiting: **not** charged twice, and it settles afterwards

**Live payments — only with approval.** Approved by ____________ on ________
- [ ] One small live payment and one refund per provider, followed to the merchant account and to the day close

## G. Backup and restoration
Procedure: `DEPLOYMENT.md` §3. Restore into a **separate test database**, never over the one in use.
- [ ] The nightly backup ran by itself last night: file, size, time: __________
- [ ] A copy is kept away from the server, encrypted. Where: __________
- [ ] `.env` and the venue PC's `config.json` are stored safely. Who has access: __________
- [ ] ⛔ **Restore test:** last night's backup restored into an empty test database. Time taken: ____ minutes
- [ ] ⛔ In the restored copy: a closed day's figures equal the printed day close; order and payment counts match; `php artisan stock:check` passes
- [ ] Someone other than the installer did the restore using only the written procedure: __________
- [ ] The Owner knows and accepts how much work could be lost (everything since the last backup)
- [ ] Spare venue PC: the steps and the time to replace it are known

## H. Staff training and usability
- [ ] Every person has a signed sheet (`TRAINING_CHECKLIST.md`). Trained ____ of ____
- [ ] Each person uses their **own** username and PIN
- [ ] Every shift has at least one person who can void, use **Print status** and handle an outage
- [ ] The guides are printed and placed: waiter, cashier, offline, printer troubleshooting
- [ ] Screens evaluated with staff (`USABILITY_REVIEW.md`). ⛔ No open severity A
- [ ] Who to call, with phone number, written at the till

## I. Rehearsal service (no customers)
At least 2 hours with the real team in their real places. Staff play the customers. Nothing is deleted: practice orders are paid or voided, and the practice day is closed.

| # | Scenario | Pass | Notes |
|---|---|---|---|
| I1 | Shifts opened with counted floats; tables assigned | ☐ | |
| I2 | 15 or more orders, several waiters at once, food and drinks mixed | ☐ | |
| I3 | Two waiters open the same table at the same moment: one order only | ☐ | |
| I4 | Items added after the first Send: only the new ones print | ☐ | |
| I5 | Voids with and without counted stock, with a listed and a typed reason | ☐ | |
| I6 | An order moved to another table, then billed and paid | ☐ | |
| I7 | A split, a discount, a part payment, a reversal | ☐ | |
| I8 | A printer off for 5 minutes, without warning the staff | ☐ | |
| I9 | The internet unplugged for 15 minutes, without warning the staff | ☐ | |
| I10 | Shift change: one cashier closes, another opens | ☐ | |
| I11 | ⛔ All shifts closed and **Day close** passed by the manager, without the installer | ☐ | |
| I12 | ⛔ Paper tickets, drawer cash and stock counts compared with the reports: differences explained | ☐ | |

**Rehearsal decision:** ☐ ready for the pilot ☐ repeat after fixing: ______________________ **Manager:** __________ **Date:** ______

## J. Pilot service (real customers)
- [ ] ⛔ Owner's written approval for the pilot. Date(s): __________ Payment methods allowed: ☐ cash ☐ card/MoMo confirmed by hand ☐ automatic providers (only with live approval)
- [ ] ⛔ Backup taken just before opening
- [ ] A quiet day chosen first; manager present; installer reachable
- [ ] Agreed in advance **when to go back to paper** (for example no tickets for 10 minutes) and who decides: __________

| # | During service | Pass | Notes |
|---|---|---|---|
| J1 | Tickets reach the right printer within the time the kitchen accepts: ____ seconds | ☐ | |
| J2 | No ticket lost or printed twice (check 10 at random) | ☐ | |
| J3 | Bills have the right prices, service charge and venue details | ☐ | |
| J4 | Cash change is right; receipts print | ☐ | |
| J5 | MoMo and card, as agreed above, recorded and confirmed correctly | ☐ | |
| J6 | Voids, moves, discounts and splits done without help | ☐ | |
| J7 | Every error message seen is written down with the time and the screen | ☐ | |

**After each pilot service**
- [ ] Every shift closed; cash differences explained
- [ ] ⛔ **Day close** passes
- [ ] ⛔ Reports equal the day close; by method they equal the drawers, the MoMo merchant account and the card terminal
- [ ] Discounts, voids, refunds and reversals reviewed by the Owner
- [ ] 3 to 5 counted items match the stock, or the differences are explained
- [ ] Nothing waiting in **Sync issues** or **Print status**
- [ ] `storage/logs/laravel.log` and the print station logs checked by the installer
- [ ] Staff feedback written down

| Pilot day | Orders | Cash difference | Tickets lost / twice | Stops, minutes | Accepted by |
|---|---|---|---|---|---|
| 1 | | | | | |
| 2 | | | | | |
| 3 | | | | | |

Recommended: at least three services, including one busy evening.

## K. Sign-off
**Open points** (what, who, by when): ____________________________________________

- [ ] Every ⛔ line passed
- [ ] The known limits (`GO_LIVE_READINESS.md` §6) were read and accepted by the Owner
- [ ] **Accepted:** ask for go-live with `GO_LIVE_READINESS.md`
- [ ] **Accepted with fixes** (listed above, with dates)
- [ ] **Not accepted:** back to the previous way of working. Reasons: __________

| | Name | Signature | Date |
|---|---|---|---|
| Owner | | | |
| Manager | | | |
| Cashier (for the team) | | | |
| Installer | | | |

This signature accepts the **pilot**. Go-live and live payments are approved separately.
