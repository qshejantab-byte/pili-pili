# Working when the internet is down (staff and managers)

How it works, set-up and recovery details: `../OFFLINE_OPERATION.md`. This page is what staff do.

## What still works
**Works offline:**
- sign in with your PIN;
- tables;
- adding and changing items;
- **Send**, with tickets printing at the venue, and the optional note for the kitchen and bar;
- **Void** of a sent item, while the order has no bill yet (the CANCEL ticket prints);
- **Move to another table** (a free one, with a reason);
- **Print bill**, for an order with no bill yet;
- **Cash**, for cashiers whose shift was opened online.

**Waits for the internet:**
- MoMo and card;
- cancelling items that are already on a bill;
- discounts and splits;
- refunds and bill corrections;
- opening or closing a shift;
- day close, reports and settings;
- stock deliveries and counts.

## Step by step
1. The screen shows **No connection** and a **Work offline** button. Tap it.
2. Sign in with your usual username and PIN.
3. Work as usual. Tickets and bills print and show **OFFLINE**. Order numbers start with **L** (L1, L2…), and bills are numbered **OFFLINE-xxxx**. The final numbers come when the internet is back.
4. Write on paper anything that must wait: a MoMo payment the customer wants to make, a discount, an item to cancel after the bill was printed.
5. When the internet is back, the screen says so. Finish what you are doing, tap **Return to the normal POS**, and sign in again.
6. Do what you wrote on paper.

## Managers
- **After the outage:**
  - **Sync issues** lists any offline action the system could not apply on its own (for example, work by a person who was switched off meanwhile);
  - decide each one: try again, apply anyway with a reason, or dismiss with a reason;
  - nothing is lost or overwritten silently.
- **Closing:** shift close and day close wait until all offline work has reached the cloud. That usually takes less than a minute after the internet returns.
- **Stock:** with stock permission, the offline screen shows an **estimate**. It is the last known level minus what was used here since.
- **Never delete or move** anything on the venue PC (`offline.sqlite`). If the PC is broken, call the installer.

## If "Work offline" does not appear or does not work
| Message | Meaning |
|---|---|
| "Print station not answering" | The venue PC is off, or not on the venue network. Check it. |
| "This device is not registered for offline service" | Sign in once on this device while the internet works. |
| "The venue data is more than 72 hours old" | The internet has been down for 3 days. Offline service stops: restore the connection. |

## Practise it
Once a month, and before the pilot, do the **unplug-the-router drill**:
1. take a practice order;
2. send it;
3. print the bill;
4. take cash;
5. plug the router back in;
6. check **Sync issues** is empty and the order is in the day's figures.
