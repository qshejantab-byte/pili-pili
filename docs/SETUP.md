# Setting up a new venue (clean start)

PILI POS starts empty. Enter only **confirmed** venue information: there is no import from BarMS or any other system. This guide is the order to follow; allow half a day with the Owner and a manager.

Templates (download them from **Set-up import** in the app, or from `public/templates/`):

| File | What it is |
|---|---|
| `pili-menu.csv` | Families, items, departments, prices and, for drinks and packaged products, the stock. Imported. |
| `pili-staff-planning.csv` | A planning sheet for staff accounts. **Not imported.** PINs are never written in a file; each person chooses theirs in front of the manager. |

The example rows in the templates are only examples. Replace them all.

## The sequence

| # | Step | Where | Who | Check |
|---|---|---|---|---|
| 1 | **First start:** venue name, Owner name, Owner username and PIN, language | The set-up screen (shown once) | Owner | The Owner can sign in |
| 2 | **Venue details and branding:** name, phone, receipt footer, logo, ticket language | Settings | Owner | Print a test bill later (step 8) |
| 3 | **Business day and timezone:** the hour the business day starts (default 05:00). The timezone is always Africa/Kigali | Settings | Owner | The day shown on Home is right |
| 4 | **Service charge, tips and idle time:** service charge on/off and percentage, tips on/off, automatic sign-out after inactivity | Settings | Owner | — |
| 5 | **Printers:** name, IP address, port, paper size (58/80/112 mm), backup printer, which one is the till printer | Printers | Owner / installer | **Test print** on each printer |
| 6 | **Print station (print station):** create the print station, install the agent on the venue PC (see `PRINT_AGENT.md`) | Printers → Print station | Installer | The agent shows **online** |
| 7 | **Families, items and departments:** fill `pili-menu.csv` (count the drinks first; leave the quantity empty for anything not counted yet) → Set-up import → **Check** → fix → **Import**. Or type them in **Products**. New departments are created without a printer: choose each department's printer in **Products → Departments** | Set-up import, then Products | Manager | Every item shows the right price; every department has a printer |
| 8 | **Tables and floor:** add tables (a range such as T1–T20 at once) with their area and seats | Tables | Manager | — |
| 9 | **Stock:** check the levels of the counted items. Usually drinks and packaged products; any item can be counted | Stock | Manager | Stock → Levels shows each counted item |
| 10 | **Roles and permissions:** check the starter roles (Waiter, Cashier, Bartender, Manager) and adjust them. Give the reports and stock permissions only to those who need them. Only roles with **Access the back office** can switch to the back office (Manager by default) | Roles | Owner | — |
| 11 | **Users:** create each person from the staff planning sheet: name, username, role, language. Each person types their own PIN on the device | Users | Owner / manager | Each person signs in once |
| 12 | **Table assignments:** give tables to waiters | Assign tables | Manager | A waiter sees only their tables |
| 13 | **Void reasons:** check the list (for example "Customer changed mind", "Spilled", "Wrong order") | Settings → Void reasons | Owner | — |
| 14 | **Prices that change:** happy hours, events, promotions | Pricing | Manager | The preview shows the right prices |
| 15 | **Payment providers:** MTN MoMo and Pesapal credentials go into the **server environment**, never into the app (see `PAYMENT_PROVIDERS.md`). Until they are set and tested in the sandbox, MoMo and card payments are confirmed by hand | Server (installer) | Installer + Owner | A sandbox payment; nothing live before go-live approval |
| 16 | **Offline service (optional):** the print station LAN service and its certificate (see `OFFLINE_OPERATION.md` §4) | Venue PC + Settings | Installer | The unplug-the-router drill |
| 17 | **Rehearsal:** a full practice service with training orders, then a day close. Delete nothing: practice orders are voided or paid, and the practice day is closed | Everywhere | Everyone | Follow `launch/PILOT_ACCEPTANCE.md` parts A to I |

**Not before rehearsing:** do not take real customers' orders before step 17 is done and signed off.

## The import, in detail

- **Two steps.** **Check** reads the whole file and lists every problem with its row and column. It creates nothing. **Import** creates everything in one go, and only when there is no problem. One bad row means nothing is created.
- **Never overwrites.** An item that already exists in that family is reported as a problem. To change it, edit it in the app.
- **Permissions:** Edit families and items, Edit prices and Manage stock.
- **Format:**
  - CSV, with the first line naming the columns exactly as in the template;
  - commas or semicolons;
  - UTF-8 (Excel's "CSV UTF-8"); plain Excel CSV also works;
  - at most 1 000 rows.
- **Prices:** whole RWF (`3500` or `3 500`).
- **Stock (optional):** `stock_unit` is one of: pcs, bottle, can, glass, cup, shot, plate, portion, slice, pack, box, carton, crate, bag, sachet, jar, tin, tray, roll, kg, g, l, ml. `stock_quantity`, `alert_level` and `uses_per_item` (how much one item sold uses, 1 if empty) accept decimals with a point or a comma. Leave them all empty for items you do not count.
- **Audit:** every import is recorded in the audit log.

| Template | Columns |
|---|---|
| Products | `family, item, department, price`, then optional `stock_unit, stock_quantity, alert_level, uses_per_item`. Leave `stock_quantity` empty if not counted: the item shows **Not counted yet** |

## Starting again

Starting the database again (a fresh, empty venue) is an installer task. It is only for a venue that has **never** served real customers on the system, and it needs the Owner's written approval and a backup first (`launch/DEPLOYMENT.md` §5). Once real service has started, nothing is deleted. Corrections are always new records.
