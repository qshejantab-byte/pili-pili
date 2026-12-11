# Reports and dashboard (Phase 9)

Where: menu → **Reports**. Choose a period (Today, Yesterday, Last 7 days, This month, Last month, or two dates), then a report. **Print** gives an A4 page (or "Save as PDF" in the print dialog). **Download CSV** opens in Excel or Google Sheets.

## 1. One source of truth

Every figure comes from the same records and formulas as the **day close**. Nothing is calculated a second way:

| Source | Used by |
|---|---|
| `SalesPeriod`: sales of the orders of the chosen business days | Day close, Summary, By hour, By item, By department, By staff, Discounts, dashboard |
| `MoneyPeriod`: money moved on the chosen business days | Day close, Summary, Payment methods, By staff (cashiers), dashboard |
| `PromotionReport` (Phase 4b/6) | Promotions report, day close, dashboard |
| Voids, reversals, payments, incidents, print jobs, shifts and day closes | Their own reports, read as they are |
| Stock ledger (Phase 8) | Stock report (Stock → Report) |

**Business days, not calendar days.** A day starts at the hour set in Settings (default 05:00, Kigali time), so a sale at 01:30 belongs to the evening before.

- **Sales** follow the **order's** business day.
- **Money** follows the business day it **moved**: a payment, or a reversal.
- **Offline work** counts once, on its original business day, after it syncs. Work still waiting at the print station is not in the reports yet. The day close refuses to close until it arrives.

## 2. The reports

| Report | Permission | What it shows |
|---|---|---|
| **Summary** | `reports.sales` | **Headline figures:** net sales, money collected, orders, average order, still to collect, refunds due. **The sales sum:** items sent − voids − discounts + service charge = net sales, then billed, not billed, paid, outstanding. **By day.** |
| **By hour** | `reports.sales` | Item sales by the hour the items were **sent** (a void counts against the hour of its item), and money received by the hour it was confirmed. Hours run in business-day order (05:00 … 04:00). |
| **By item** | `reports.sales` | Per item: units sent, voided and sold; item sales; share of the total. |
| **By department** | `reports.department` | The same, per department (kitchen, bar…), with the number of orders. |
| **By staff** | `reports.sales` | **Waiters:** the orders they served, item sales, average order, voids on their orders, and tips paid on their orders. **Cashiers:** the money they took per method, and the reversals they made. |
| **Payment methods** | `reports.payments` | Cash, MTN MoMo and Card: count, received, tips, reversed, net. |
| **Discounts** | `reports.discounts` | Every discounted bill, with its amount, reason and who gave it. Totals by person. |
| **Promotions** | `reports.sponsors` | Units sold at a promotional price, the price charged and the cost absorbed by the venue. Also lists any accounting corrections. **Sponsors owe nothing:** this is information only, never deducted from sales again. |
| **Voids** | `reports.voids` | Every void of a sent item: time, order, item, quantity, amount, reason, back to stock, wasted or no counted stock, who, and the review (waiting, approved, rejected back on the bill, rejected not recovered) with who reviewed it. Totals by reason and by person. |
| **Refunds and reversals** | `reports.payments` | Reversals made in the period, and every refund **still owed**, whatever its date: to refund, requested from the provider, or refused by the provider. |
| **Electronic payments** | `reports.payments` | MoMo and card payments started in the period, by status, with the provider reference and any problem. Also: payments waiting now, failures, confirmed payments without a provider reference, and mismatches (incidents) with the provider. |
| **Print health** | `reports.print` | Per printer: jobs, printed, failed, sent to the backup, cancelled, reprints, still waiting, and the typical number of seconds to print. A list of failed tickets. |
| **Shifts and day close** | `reports.dayclose` | Shifts opened in the period (float, money by method, expected and counted cash, difference), and the day closes. |
| **Stock** | `reports.stock` | Stock → Report (see `STOCK.md` §10). |

### Item sales and net sales

By hour, item, department and staff show **item sales**: units sent × price charged, minus voids.
- They add up to *items sent − voids* in the Summary.
- Bill **discounts** and **service charge** are bill-level, so they appear only in the Summary and the Discounts report. Net sales = item sales − discounts + service charge.
- **Promotional prices** are already the price charged. The cost of promotions is shown separately and never subtracted a second time.

### Tips

Tips are reported on the **waiter of the order** (By staff → Waiters). The cashier who took the payment appears under Cashiers, with the amounts.

## 3. Dashboard (home)

Each block appears only with its permission. **Waiters and cashiers do not get the venue's financial figures.**

| Block | Permission |
|---|---|
| Net sales, money collected, still to collect, voids and discounts, by method, by hour | `reports.sales`, `reports.dayclose` or `dayclose.approve` |
| Average order, 7-day trend, best sellers, staff today | `reports.sales` |
| Departments today | `reports.department` |
| Voids today | `reports.voids` |
| Reversed today; refunds still owed; failed MoMo/card today; payment mismatches | `reports.payments` |
| Payments waiting for confirmation | `payments.confirm` |
| Offline operations needing a decision | `dayclose.approve` or `audit.view` |
| Printers, stock alerts, tables, open drawers, prices now | As in earlier phases |

The dashboard refreshes every minute. Its figures are the same calls as the reports, for today.

## 4. Checks built in

Automated tests check these points on every change (`tests/Feature/ReportsTest.php`):
- every report's totals equal the day-close figures for the same day;
- a period equals the sum of its days;
- the item, department, hour and staff totals equal items sent − voids;
- payment methods equal the day close;
- discounts and promotions equal their sources;
- each report refuses anyone without its permission.

## 5. Limits

- **Periods:** at most 366 days at a time.
- **Live figures:** reports read live data. A day that is still open can change until it is closed. A closed day's frozen figures are on the Day close screen.
- **CSV:** money is in whole RWF, with no separators, for spreadsheets.
