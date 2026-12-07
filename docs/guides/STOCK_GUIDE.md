# Stock guide (storekeeper and manager)

The full rules are in `../STOCK.md`, which includes a one-page summary in §1. This page is the routine.

## Once, at set-up
1. **What is counted:** the items you choose. Usually those sold as they are (drinks, packaged products), but any item can be counted. In **Products**, open the item and tick **Count the stock of this item**, or fill the stock columns of `pili-menu.csv`.
2. **First count:** count the shelves and type each quantity there. Anything not counted shows **Not counted yet**.
3. **Alert level:** the quantity at which you want to reorder.

## Every day
- **Deliveries:** **Receive** on the item, the quantity in the unit on the delivery note, and the note number as reference.
- **Thrown away** (spoiled, dropped, expired): **Waste**, with a reason.
- **Low / Out** at the top of the Stock screen and on Home: reorder.

## Every week (or every evening for drinks)
1. **Count** the shelves. Type what you counted; the screen shows the difference with the system.
2. If the difference is big, look at the **History** for that item before confirming. Look for missed deliveries or waste that wasn't recorded.
3. Confirm with a reason ("Weekly count").

If the app says *"The stock level changed while you were entering this"*, something was sent or received while you counted. Check the new level and count again.

## What changes stock automatically
| Event | Stock |
|---|---|
| Items **sent** to the kitchen or bar | The amount in **Each item sold uses** is taken off (1 unless you changed it: 50 ml, 0.25 kg…) |
| A sent item voided **back to stock** | Put back |
| A sent item voided **wasted** | Not put back; recorded as waste |
| A sent item **without counted stock** voided | Nothing (the app does not ask) |
| Bills, payments, receipts | Nothing |

## Mistakes
Nothing in the history is deleted. Fix a mistake with an **Adjust** (+ or −) and a reason, or with a **Count**.

## Offline
While the internet is down, sending still counts stock at the venue. The offline screen shows an **estimate**, which leaves out deliveries and counts made elsewhere during the outage. Do deliveries and counts after the internet is back.
