# PILI PILI: venue testing package (parts A and B)

For the Owner, the manager and the person who runs the tests. It covers parts **A (before starting)** and **B (printers)** of `PILOT_ACCEPTANCE.md`.

**Status: for review. No physical test has been done.** Everything known so far comes from simulated printers. No printer model, product, price or department at PILI PILI has been confirmed, so this package leaves them blank on purpose.

**Not part of this:** production deployment, payment providers, real customers, real money. All orders are practice orders, and "cash" is typed without money changing hands.

## Decisions needed before the test day

| # | Decision | Recommendation | Decided (name, date) |
|---|---|---|---|
| 1 | Where the **test server** runs | The development laptop, brought to the venue and connected to the staff network. Nothing is hosted or deployed | |
| 2 | Which **data** it uses | A new, separate test database. The development data is not touched | |
| 3 | Which **venue PC** runs the print agent, and who may have its administrator password typed in | The PC that will do it in real service | |
| 4 | **When:** venue closed, about half a day for 3 printers | | |
| 5 | Who **signs** the results | Tester and one witness from PILI PILI | |

---

## 1. Information to confirm

The Owner or manager fills this in. **An empty box is not guessed: that item or printer is not tested.**

### 1.1 Venue and tickets

| Question | Answer |
|---|---|
| Venue name exactly as printed on bills | |
| Phone number, footer message | |
| Logo file supplied (PNG, JPG or WebP, up to 2 MB) | ☐ yes ☐ no logo |
| Language of kitchen and bar tickets | ☐ English ☐ French |
| Default language (also used for bills and receipts) | ☐ English ☐ French |
| Service charge | ☐ none ☐ ____ % · can be removed from one bill ☐ yes ☐ no |
| Tips recorded at payment | ☐ yes ☐ no |
| Hour the business day starts | |

### 1.2 Departments and their printer

A department is a place where items are prepared. **The department of an item decides where its ticket prints.** Each department has one printer; several departments may share one.

| Department (the venue's own name) | What is prepared there | Prints on (printer no. from 1.4) | Confirmed by |
|---|---|---|---|
| | | | |
| | | | |
| | | | |
| | | | |

Printer for **customer bills and receipts:** no. ____

### 1.3 Families and products

Fill `venue-products-to-confirm.csv` (it opens in Excel), one row per product. It is empty on purpose.

| Column | What to write | Required |
|---|---|---|
| `family` | The group staff tap first | Yes |
| `item` | The name as it must appear on the ticket and bill, with accents | Yes |
| `department` | Exactly as in 1.2 | Yes |
| `price` | Selling price in whole RWF | Yes |
| `stock_unit` | Only if this item's stock is counted: pcs, bottle, can, glass, cup, shot, plate, portion, slice, pack, box, carton, crate, bag, sachet, jar, tin, tray, roll, kg, g, l, ml | If counted |
| `stock_quantity` | Counted on the shelf. Empty = not counted yet (never an estimate) | No |
| `alert_level` | Warn when this quantity or less is left | No |
| `uses_per_item` | What one sale takes off, in the same unit. Empty = 1 | No |
| `confirmed_by`, `confirmed_on`, `observations` | Who checked the row, and when | Yes, for the Owner's check |

- Before the import, the last three columns are removed and the signed copy is kept.
- Do not start from the downloadable set-up template: its rows are **examples**, not PILI PILI's menu.
- **Minimum to start part B:** two confirmed products per department, one with counted stock, plus the longest product name and the highest price on the menu.

☐ **Every price and department was checked line by line.** Owner: ____________________ Date: __________

### 1.4 Printers present at the venue

Read it from the label under the printer and from its **self-test page** (usually: hold FEED while switching on).

| No. | Place | Brand and exact model | Serial no. | Connection sockets (Ethernet, Wi-Fi, USB, other) | Paper width | Characters per line, font A | Cutter | IP address | Backup printer no. |
|---|---|---|---|---|---|---|---|---|---|
| 1 | | | | | | | | | |
| 2 | | | | | | | | | |
| 3 | | | | | | | | | |
| 4 | | | | | | | | | |

Please send a **photo of each label and self-test page** before the test day. An unsuitable printer can then be found before anyone travels.

---

## 2. Printer requirements

**No model is required, and none has been certified.** PILI POS works with a *type* of printer. A model counts as supported at PILI PILI only after it passes part 3.

| | Required |
|---|---|
| **Type** | Thermal receipt printer that understands **ESC/POS** (Epson-compatible commands) |
| **Connection** | **Network: Ethernet (recommended) or Wi-Fi**, accepting raw printing on a TCP port, normally **9100** |
| **Address** | Fixed, on the same network as the venue PC |
| **Paper** | 58 mm (32 characters per line), 80 mm (48) or 112 mm (64) |
| **Accents** | One of the character tables PC858, PC850, PC437 or Windows-1252 |
| **Cutter** | Recommended. Without one the paper only feeds and is torn by hand |
| **Paper status** | Recommended: answers the ESC/POS paper request. Without it the app cannot warn that paper is out |

**Not supported by the agent:**
- USB-only, Bluetooth-only or serial-only printers;
- printers that work only through a Windows driver, and label or office printers;
- other layouts, such as 80 mm printers limited to 42 characters per line: long lines would wrap.

**Choosing a backup printer:** take one with the **same paper width**. A ticket moved to its backup keeps the line length of the original printer, so an 80 mm ticket moved to a 58 mm printer would be badly broken.

**Bring on the test day:** two spare rolls per printer, spare network cables, a USB stick with the agent archive, a phone for photos, a watch with seconds, pens, and one results sheet per printer.

---

## 3. Test procedure

### 3.1 Rules
1. Write down **what happened**, including when it differs from "expected". Use **Pass**, **Fail** or **Not tested**.
2. Number every slip with its test, for example "F5", and keep it. Photograph the screen when a message matters.
3. A failed test is repeated once, in the same way. Both results are recorded.
4. **Count paper.** The app's word "printed" means the printer *accepted* the data, not that paper came out.
5. **Stop and call the developer** if an order is missing on paper and the app shows no problem.

### 3.2 Preparation
- [ ] Section 1 is complete for the items and printers being tested
- [ ] Agent installed and verified (section 4)
- [ ] In the app: printers added with their IP, port, paper width and character set. Departments linked to their printer
- [ ] Backups set as decided. F4 and F6 need **no backup**, so remove it for those two tests and put it back
- [ ] Automatic MoMo and card providers are off

Commands are typed on the venue PC in an **Administrator PowerShell**, with the printer's real address:
```powershell
cd C:\pili-agent
C:\php\8.5\php.exe bin\pili-agent probe <printer IP>
C:\php\8.5\php.exe bin\pili-agent test <printer IP> 9100 <58, 80 or 112> cp858
```

### 3.3 Each printer: basic printing

| Test | Do | Expected |
|---|---|---|
| **P1** Identity | Print the self-test page | Model, width, characters per line and address match 1.4 |
| **P2** Reachable | `probe` command | "Reachable". Write whether paper is "ok" or "not reported" |
| **P3** Direct page | `test` command | A test page. This proves PC to printer, without the server |
| **P4** From the app | **Printers** → the printer → **Test print** | Page in a few seconds. The line `1234567890…` stays on **one** line. At 58 and 80 mm it fills the line; at 112 mm a small margin may remain |
| **P5** French characters | Read the accents line: é è ê à â ç ô û ù ï ë €. Set tickets to French and test again. If wrong, try the next **Character set** | Every character correct, capitals too (REÇU, ANNULÉ, À PAYER). Note the set that works. Check any product name with œ separately: some tables do not contain it |
| **P6** Cutting | 5 test prints in a row | Each slip is cut **after** its last line; nothing is cut through; slips do not jam |
| **P7** Readable | Put a ticket where it will hang | Readable at arm's length |

### 3.4 Kitchen and bar tickets

| Test | Do | Expected |
|---|---|---|
| **S1** Routing | One order with products from every department, then **Send** | Each product prints **only** at its own department's printer; nothing is missing |
| **K1** Content | Check that ticket | Department, table, order number, waiter, time, quantities. No prices |
| **K2** Notes | Note on one item and a note for the whole order, with accents | The item note is under the item. The order note is at the top of **every** ticket of that send |
| **K3** Second send | Add an item, **Send** again | Only the new item prints |
| **K4** Shared printer | Only if two departments share it: order from both | One slip per department, each cut |
| **K5** Cancel | Void one sent item | **CANCEL - DO NOT MAKE** with item, quantity, reason and name |

### 3.5 Customer bills and receipts (till printer)

| Test | Do | Expected |
|---|---|---|
| **C1** Bill | **Print bill** | Venue details, lines, service charge if used, total, "This is not a receipt". Add it up by hand |
| **C2** Receipt | Practice cash payment, received more than the total | Received and **CHANGE** are correct; the receipt prints |
| **C3** Long lines | Bill with the longest name, the highest price and a large quantity | Nothing cut off; amounts whole and aligned on the right |
| **C4** Logo | If a logo was supplied | Clear, centred, not stretched |
| **C5** French | Set the default language to French **before** making the bill, then bill and receipt | ADDITION, REÇU, Espèces, MONNAIE: all characters correct |

### 3.6 Reprints and duplicates

| Test | Do | Expected |
|---|---|---|
| **R1** Ticket | Order → **Reprint**, twice | **COPY 1**, then **COPY 2**, in large letters |
| **R2** Bill | Bill → **Print copy** | Marked **COPY**, same content |
| **R3** Receipt | Paid bill → **Print receipt copy** | Marked **COPY**, same amounts |
| **D1** Double tap | Tap **Send** twice quickly | One ticket |
| **S2** Busy period | 20 numbered orders in about 10 minutes from two devices | 20 orders on paper, in order per printer, none twice. Compare with **Reports → Print health** |
| **S3** Server link cut | Send 5 orders; during them unplug the **test server's** network cable for 1 minute, then plug it in | Every order **accepted by the app** is on paper once |

### 3.7 Failures

Do these last. Send one practice order in each test and follow that ticket to the end.

| Test | Do | Expected |
|---|---|---|
| **F1** Paper out | Remove the roll, wait 30 s, look at **Print status**, send an order, put the roll back | *Model reports paper:* "Out of paper"; a new ticket goes to the backup. *Model does not report:* the app may say **printed** with nothing on paper. Note exactly what comes out after the roll is back |
| **F2** Paper runs out during a ticket | Put in an almost empty roll, send a long order, change the roll | Note: printed again, continued, or lost. The app cannot always see this |
| **F3** Cover open | Open the cover, send an order, close it | Note what the app shows and whether the ticket prints |
| **F4** Short disconnection (no backup) | Unplug the network cable, send at once, plug in after 30 s | The ticket prints once, possibly marked **RETRY - CHECK FOR A DUPLICATE** |
| **F5** Disconnection with backup | Unplug, send at once, and wait. Then send a second order | First ticket on the backup after about 2 to 3 minutes, marked **PRINTED HERE INSTEAD OF**. Once the app says "Not reachable" (about 20 s), new orders go straight to the backup, recognisable by the department name only |
| **F6** Long disconnection (no backup) | Unplug for more than 3 minutes, then plug in. **Print status → Try again** | An alert and "Tickets that need attention". It prints after **Try again**, not by itself |
| **S4** Others unaffected | During F5 or F6, send to the other printers | They print in their usual time |
| **F7** Printer power, idle | Switch off and on, wait until **Ready**, send | Prints normally, same address |
| **F8** Printer power, printing | Long order; switch the printer off while paper is moving; on again after 10 s | Note: printed again, partly, or lost. If the printer had already accepted everything, the app says printed: use **Reprint** |
| **S5** Router restart | Restart the router or switch | PC and printers keep their addresses; printing resumes without help |
| **S6** Venue PC power cut | **Only with the Owner's agreement and other work on that PC saved.** Send orders, cut the PC's power while printing, switch it on again | No order lost. One ticket may print again, marked **RETRY - CHECK FOR A DUPLICATE** |

### 3.8 Known behaviour to watch

Found by reading the code while preparing this package. The physical tests will show how much each one matters with your printers.

| Behaviour | Why it matters | Tests |
|---|---|---|
| "Printed" means the data was accepted. Paper lost after that is not seen | An order could be missing with no alert. Backup printers and staff habits depend on this result | F1, F2, F3, F8 |
| If paper is out and there is no working backup, the ticket is still sent to that printer | Depends on whether the printer keeps it in memory | F1 |
| The **RETRY** mark exists on order tickets only. A bill, receipt or CANCEL ticket repeated after a crash has **no mark** | Two identical receipts are possible after a power cut | S6 |
| After repeated failures, kitchen and bar tickets move to the backup by themselves. Bills and receipts do not: use **Print elsewhere** | The till must know this | F6 |
| A ticket on its backup keeps the original line length | Use a backup with the same paper width | F5 |
| If the agent stops, it restarts after 5 seconds. On a development PC that pause failed when started in a particular way, and it restarted continuously | Must be checked under the real Windows task | A6 |

### 3.9 When is a printer accepted?
- **Must pass:** P1 to P6, every K, C, R and D test that applies to it, S1 to S4, F4, F5 (or F6 if it has no backup) and F7.
- **Zero** tickets lost without an alert, and **zero** unmarked duplicates.
- If F1, F2, F3, F8 or S6 loses a ticket, the result is **Fail**. The Owner then decides in writing: another printer, a staff procedure, or a software change followed by a new test.

---

## 4. Agent 1.6.0: install or upgrade, verify, roll back

**First find out what is there.** There is no record of an agent being installed at PILI PILI. On the venue PC, look for `C:\pili-agent`:
- **not there** → first installation (4.1);
- **there** → upgrade (4.2). If the folder is somewhere else, use that path in `$A`.

**Archive:** `pili-agent-1.6.0.zip`, built from commit `38a6756`. It contains no key and no venue data.
**SHA-256:** `ab061b4c3e0d2360397e5cb24cdc564a7c8721ed12f41d32c5d9761c292ea5a0`

**Conditions:** venue closed, an Administrator PowerShell, a server that is already on the matching version, and nobody sending orders.

Start every new PowerShell window with:
```powershell
$A   = 'C:\pili-agent'
$Php = 'C:\php\8.5\php.exe'
$Zip = 'C:\Install\pili-agent-1.6.0.zip'      # where you copied the archive
(Get-FileHash $Zip -Algorithm SHA256).Hash    # A1: must equal the value above, otherwise stop
```

### 4.1 First installation
1. Install PHP 8.5 (x64, NTS) in `C:\php\8.5` with the extensions `curl`, `mbstring`, `iconv` and `pdo_sqlite`. See `PRINT_AGENT.md` §1.
2. Unpack: `Expand-Archive $Zip C:\pili-agent-new; Move-Item C:\pili-agent-new\agent $A`
3. In the app: **Printers → Print stations → Add**. Save the text shown as `C:\pili-agent\config.json`. It contains a key: do not photograph or send it.
4. Only for the test server on the venue network, which has no HTTPS: add `"allow_insecure_http": true` to `config.json`. Use the staff network, never the guest Wi-Fi. **Remove it, and this print station, after the tests.**
5. Run P2 and P3 for each printer, then: `cd $A; powershell -ExecutionPolicy Bypass -File install\install-agent.ps1`
6. Verify (4.3). A2 and A3 do not apply; tick **Not tested** and write "first installation".

**If it fails:** `cd C:\pili-agent`, then `powershell -ExecutionPolicy Bypass -File install\uninstall-agent.ps1`. Then use **Remove access** for that print station in the app. The PC is back as it was, apart from the folder and PHP.

### 4.2 Upgrade

**Step 1. Nothing may be waiting (A2).**
```powershell
& $Php "$A\bin\pili-agent" status
```
Write down `version`. `outbox` and the offline `pending` must be **0**, and `venue_jobs` must show nothing queued, printing or failed. If not, let the agent finish first. **Do not upgrade with work waiting.**

**Step 2. Stop the agent, and check that it stopped.**
```powershell
Get-ScheduledTask 'PILI-*' | Disable-ScheduledTask | Out-Null
Get-ScheduledTask 'PILI-*' | Stop-ScheduledTask
Start-Sleep 5
Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='cmd.exe'" |
    Where-Object CommandLine -like "*$A\*" | Select-Object ProcessId, Name, CommandLine
```
The list must be empty. If not, read each line: it must belong to this agent. Stop `cmd.exe` first, then `php.exe`, with `Stop-Process -Id <number>`, and check again.

**Step 3. Back up everything (A3).** The folder contains the key and the staff PIN hashes, so the copy is locked before it is filled.
```powershell
$B = "C:\pili-agent-backup-$(Get-Date -Format yyyyMMdd-HHmm)"; $B      # write this name down
New-Item -ItemType Directory $B | Out-Null
icacls $B /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F'
Copy-Item "$A\*" $B -Recurse
(Get-ChildItem $A -Recurse -File).Count; (Get-ChildItem $B -Recurse -File).Count      # the same number
```

**Step 4. Replace the program only.** `config.json` and `data\` stay where they are.
```powershell
Expand-Archive $Zip C:\pili-agent-new
foreach ($x in 'bin', 'src', 'install', 'bootstrap.php') {
    Remove-Item "$A\$x" -Recurse
    Copy-Item "C:\pili-agent-new\agent\$x" "$A\$x" -Recurse
}
& $Php "$A\bin\pili-agent" status      # A4: version 1.6.0, the same counters as in step 1
```
Any error here: do not start it. Go to 4.4.

**Step 5. Start.**
```powershell
Get-ScheduledTask 'PILI-*' | Enable-ScheduledTask | Out-Null
Get-ScheduledTask 'PILI-*' | Start-ScheduledTask
```

### 4.3 Verify

| Test | Do | Expected |
|---|---|---|
| **A5** Online | **Print status**, and **Printers → Print stations** | **Online** and **v1.6.0** within a minute; one **Test print** per printer |
| **A6** Restarts itself | Find the agent's `php.exe` with the list in step 2, and `Stop-Process -Id <number>` | A new process after about 5 seconds, and **one** new line in `data\logs\supervisor.log`. Many lines per second = **Fail** |
| **A7** PC restart | Stop the agent (step 2), send one order, enable the tasks again **without starting them**, restart Windows, and do **not** sign in | The waiting ticket prints |
| **A8** Rollback drill | Upgrade only: do 4.4, print a test page, then do 4.2 again | Both versions print |

Then check `data\logs\agent-*.log`: it shows "PILI POS agent 1.6.0 started" and no repeated errors.

### 4.4 Roll back

**When:** A4 or A5 fails, or tickets are lost or repeated and the cause is not found within 15 minutes.

1. Check that nothing offline is waiting: `status` must show `pending` **0**. An older agent does not handle offline voids and moves made with 1.6.0 correctly: CANCEL tickets could print twice. If work is waiting, **stop and call the developer**.
2. Stop the agent (step 2 above).
3. Put the previous program back, keeping today's `config.json` and `data\`:
```powershell
$B = 'C:\pili-agent-backup-YYYYMMDD-HHMM'      # the name you wrote down
foreach ($x in 'bin', 'src', 'install', 'bootstrap.php') {
    Remove-Item "$A\$x" -Recurse
    Copy-Item "$B\$x" "$A\$x" -Recurse
}
& $Php "$A\bin\pili-agent" status      # shows the previous version
```
4. Start it (step 5) and make one test print per printer.

**Never copy the backup's `data\` over the current one.** It would forget tickets already printed and offline work recorded since. It is there only for the developer, if the current data is damaged.

Keep the backup until part B is signed, then delete it: it contains the key.

**Already checked on the development PC, with copies:** 1.6.0 reads data from 1.5.1, 1.5.1 reads data written by 1.6.0, and the step 4 and rollback file replacement works. **Not checked:** the Windows tasks, permissions and restart on a venue PC, and any version older than 1.5.1. A6 to A8 are there for that.

---

## 5. Results

Use `VENUE_TEST_RESULTS.md`: sheet 1 once, sheets 2 to 4 for each printer. Every test is marked **Pass**, **Fail** or **Not tested**, with observations.

**Evidence to keep together:** signed sheets, numbered slips, photos of labels and screens, the **Print health** report of the day, and a copy of `data\logs`. Do not copy `config.json`.

| Part B in `PILOT_ACCEPTANCE.md` | Tests here |
|---|---|
| B1, B2, B3 | P1 to P7 |
| B4, B5, B6 | S1, K1 to K5 |
| B7 | C1 to C5 |
| B8, B9 | F1 to F8, S4 |
| B10 | S2, S3, D1 |
| Venue PC restart | A6, A7, S6 |

## Review before we start

- [ ] The five decisions are made
- [ ] Section 1 is filled in, and the product file is confirmed
- [ ] Label and self-test photos received; every printer meets section 2
- [ ] This package is approved for the physical tests

**Owner:** ____________________ **Date:** __________
