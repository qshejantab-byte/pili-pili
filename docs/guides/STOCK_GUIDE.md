# Stock guide (storekeeper and manager)

The full rules are in `../STOCK.md`, which includes a one-page summary in §1. This page is the routine.

## Once, at set-up
1. **Stock items:** list everything you follow, in the unit you count it in (kg, L, bottle…). Import `pili-stock.csv` or use **New stock item**.
2. **First count:** count the shelves and enter each quantity. Anything not counted shows **Not counted yet**.
3. **Recipes:** for each dish or drink, give what **one** portion uses (**Stock → Recipes**). A bottle sold as it is: 1 bottle.
4. **Alert level:** the quantity at which you want to reorder.

## Every day
- **Deliveries:** **Receive** on the item, the quantity in the unit on the delivery note, and the note number as reference.
- **Thrown away** (spoiled, dropped, expired): **Waste**, with a reason.
- **Low / Out** at the top of the Stock screen and on Home: reorder.

## Every week (or every evening for drinks)
1. **Count** the shelves. Type what you counted; the screen shows the difference with the system.
2. If the difference is big, look at the **History** for that item before confirming. Look for missed deliveries, waste that wasn't recorded, or a wrong recipe.
3. Confirm with a reason ("Weekly count").

If the app says *"The stock level changed while you were entering this"*, something was sent or received while you counted. Check the new level and count again.

## What changes stock automatically
| Event | Stock |
|---|---|
| Items **sent** to the kitchen or bar | Taken off using the recipe |
| A sent item voided **back to stock** | Put back |
| A sent item voided **wasted** | Not put back; recorded as waste |
| Bills, payments, receipts | Nothing |

## Mistakes
Nothing in the history is deleted. Fix a mistake with an **Adjust** (+ or −) and a reason, or with a **Count**. Recipe changes apply from now on; past sends keep the recipe they used.

## Offline
While the internet is down, sending still counts stock at the venue. The offline screen shows an **estimate**, which leaves out deliveries and counts made elsewhere during the outage. Do deliveries and counts after the internet is back.
