# PILI POS print agent: installation and recovery

The print agent is a small PHP program that runs on one Windows PC at the venue. It asks the PILI POS server for tickets every 1.5 seconds and prints them on the network thermal printers. It only makes outbound HTTPS calls, so nothing at the venue needs to be opened to the internet.

Since agent 1.4.0, the same PC can also keep the venue serving when the internet is down (orders, tickets, bills, cash), through a second task on the venue network only. That is optional and described in [OFFLINE_OPERATION.md](OFFLINE_OPERATION.md). Agent 1.5.0 also records the stock each offline Send used ([STOCK.md](STOCK.md) §9). Agent 1.5.1 prints the optional note for a whole send ("NOTE: serve together") at the top of every kitchen and bar ticket; an older agent prints the ticket without it, so update the venue PC. Agent 1.6.0 adds, while the internet is down: the Send note, voids of sent items on an order without a bill (CANCEL ticket printed at the venue) and moving an order to a free table ([OFFLINE_OPERATION.md](OFFLINE_OPERATION.md)).

```
Phones / tablets ──► PILI POS server (cloud) ◄── HTTPS, outbound only ── Print agent (venue PC) ──► printers (TCP 9100, LAN)
```

## 1. What you need

| Item | Notes |
|---|---|
| A Windows 10/11 PC that stays on during service | Same network as the printers. Disable sleep: *Settings → System → Power → Never*. |
| PHP 8.5 (x64, NTS) | Unzip to `C:\php\8.5`. In `php.ini`, enable `curl`, `mbstring`, `iconv`, `pdo_sqlite`. |
| Network thermal printers (ESC/POS, raw port 9100) | Give each printer a **fixed IP**: a DHCP reservation in the router is easiest. |
| The `agent` folder from the PILI POS project | Copy it to, for example, `C:\pili-agent`. It does not need Laravel or Composer. |

## 2. Install (about 10 minutes)

1. **Printers in PILI POS.** In *Printers*, add each printer with its IP address, port (usually 9100), paper width (58 / 80 / 112 mm) and backup printer. Link each department to its printer in *Products → Departments*.
2. **Create the print service.** In *Printers → Print services*, type a name (for example "Bar PC") and press *Add*. Copy the text that appears. **It is shown only once.**
3. **Save the key.** On the venue PC, save that text as `C:\pili-agent\config.json`. See `config.example.json` for the optional settings.
4. **Check by hand.** In a normal PowerShell window:
   ```powershell
   cd C:\pili-agent
   C:\php\8.5\php.exe bin\pili-agent probe 192.168.1.50      # each printer: "Reachable … Paper: ok"
   C:\php\8.5\php.exe bin\pili-agent once                    # one cycle: should print any waiting ticket
   ```
5. **Install as a background task** (Administrator PowerShell):
   ```powershell
   cd C:\pili-agent
   powershell -ExecutionPolicy Bypass -File install\install-agent.ps1
   ```
   This creates the task **PILI-PrintAgent**. The task:
   - starts when Windows starts, before anyone logs in;
   - runs as SYSTEM with no time limit;
   - is restarted by Windows if it fails;
   - restarts PHP within 5 seconds if PHP exits.

   The install also locks `config.json` and `data\` so only Administrators and SYSTEM can read them.
6. **Test print.** In *Printers*, open each printer and press **Test print**. Check that:
   - the ruler `1234567890…` fills exactly one line (if not, the paper width setting is wrong);
   - `é è ê à â ç ô €` print correctly (if not, change **Character set** and test again);
   - the paper is cut.
7. **Watch it.** *Print status* should show the print service **Online** and each printer **Ready**.

## 3. How delivery works, and its limits

- **One queue per printer.** Tickets for each printer print in order, one at a time. A broken printer only holds up its own tickets. The agent talks to all printers at once, so a printer that is switched off never slows the others down.
- **Leases.** The server gives each ticket to the agent for 30 seconds. If no answer arrives, it hands the ticket out again.
- **Retries.** A failed print is retried after 5, 15, 30 and 60 seconds. After 5 attempts the ticket is **failed**:
  - a red banner appears for managers and on *Print status*;
  - an order ticket is automatically printed on the printer's **backup** (marked "PRINTED HERE INSTEAD OF …");
  - nothing is discarded. A manager can *Try again*, *Print elsewhere* or *Cancel*, and every action is in the audit log.
- **Backup at Send.** If the agent reports a printer offline or out of paper, new tickets go straight to its backup.
- **No double printing from network problems.** The agent writes every ticket to its local database (`data\agent.sqlite`) before printing. If the answer "printed" cannot reach the server, the agent keeps it in its outbox and resends it until the server accepts it. If the server hands the same ticket out again, the agent recognises it and confirms instead of printing it twice.
- **Copies.** Reprints print the original ticket with **COPY n** at the top.
- **Voids (agent 1.2.0).** When sent items are voided, the kitchen or bar gets a **CANCEL - DO NOT MAKE** ticket listing the units, the reason and who voided them. If the original ticket was still waiting in the queue and all its units were voided, it is cancelled instead. Receipts for a corrected bill print **AMENDED** with refund lines. An agent older than 1.2.0 refuses the cancel ticket (it shows as failed on *Print status*) and prints amended receipts without the AMENDED banner, so update the agent together with the server.
- **Offline (agent 1.4.0).** Tickets, bills and receipts made during an internet outage are printed by the agent itself, marked **OFFLINE**, with the same retries, backup printer and duplicate warning. When the agent syncs, the cloud records them as already printed and never prints them again. See [OFFLINE_OPERATION.md](OFFLINE_OPERATION.md).
- **Price rules (agent 1.3.0).** A receipt line priced by a price rule prints the rule's name under it (`* Happy hour`). This field is optional: an agent older than 1.3.0 prints the receipt without it, and nothing fails. Venues must still run **1.2.0 or later** for CANCEL tickets.

**Limitations (honest):**

1. **"Printed" means "the printer accepted the data."** Raw port-9100 printing has no confirmation that paper actually came out. A paper jam, an open cover or an empty roll *after* the printer accepted the data cannot be detected. Paper-out is noticed by the check made every 15 seconds, on printers that answer the ESC/POS status request (`DLE EOT 4`); many do, but not all. New tickets then go to the backup printer. Without a working backup the ticket is still sent to the printer that is out of paper.
2. **A stopped agent can cause one duplicate.** If the PC loses power or the agent is killed *while sending a ticket*, nobody can know whether it came out. The agent reports it as failed, and the retry is printed with **"RETRY - CHECK FOR A DUPLICATE"** so staff can throw away a duplicate. This mark is on order tickets only: a repeated bill, receipt or CANCEL ticket has none. We prefer a possible duplicate to a lost order.
3. **A dead ticket that later turns out to have printed.** This is very rare. The server records it ("printed late" in the audit log). If it had already been sent to the backup, two copies exist.
4. **Internet down.** Tickets already on the server wait there and print when the connection returns. New orders print during the outage only with the offline service installed ([OFFLINE_OPERATION.md](OFFLINE_OPERATION.md)).
5. **Backup with another paper width.** A ticket moved to its backup keeps the line length of the original printer. Use a backup with the same paper width.

## 4. Recovery: what to do when…

| Symptom | What to do |
|---|---|
| Red banner "print service is offline" | Check the venue PC is on and connected. In Task Scheduler, check **PILI-PrintAgent** is *Running*; if not, right-click → *Run*. Logs: `C:\pili-agent\data\logs`. |
| A printer shows "Not reachable" | Check the printer's power, cable and IP (print its self-test page). Run `php bin\pili-agent probe <ip>`. Tickets wait and retry, then go to the backup. |
| "Out of paper" | Change the roll. Waiting tickets print on their next retry, or press *Try again* in *Print status*. |
| Tickets under "need attention" | Press *View* to see the ticket. Then *Try again* (same printer), *Print elsewhere*, or *Cancel* (tell the kitchen/bar first). |
| Accents print as wrong symbols | Change *Character set* on the printer (PC858 first, then PC850 or Windows-1252) and use *Test print*. |
| Text is cut off or there are wide margins | The paper width setting does not match the printer. |
| The venue PC was replaced | Install on the new PC with a **new** print service, then *Remove access* for the old one in *Printers → Print services*. |
| The key (config.json) leaked or was lost | *Remove access* for that print service; it stops at once. Create a new one and replace `config.json`. |
| Update the agent | Stop the tasks first, back up, replace the program files, start again: [launch/VENUE_TEST_PACKAGE.md](launch/VENUE_TEST_PACKAGE.md) §4, with the rollback. A running agent does not notice new files by itself. |
| Remove the agent | `powershell -ExecutionPolicy Bypass -File install\uninstall-agent.ps1` (keeps `config.json` and `data\`). |

Useful commands, run in `C:\pili-agent`:

```powershell
C:\php\8.5\php.exe bin\pili-agent status                  # local queue, unsent results, known printers
C:\php\8.5\php.exe bin\pili-agent probe 192.168.1.50      # is this printer reachable? paper?
C:\php\8.5\php.exe bin\pili-agent test 192.168.1.50 9100 80 cp858   # print a test page directly, without the server
```

`once` and `run` refuse to start while the task is running ("already running"). Stop the task first if you need them.

## 5. HTTPS certificates

The agent checks the server's certificate. Without settings it uses the Windows certificate store, which works for normal certificates (for example Let's Encrypt). Behind a company proxy with its own certificate, set `"ca_file": "C:\\path\\to\\ca.pem"` in `config.json`. `http://` is refused, except for `localhost` (development) or with `"allow_insecure_http": true`. Use that only for a test server on the same network.

## 6. Testing without printers (simulator)

```powershell
php agent\bin\fake-printer --port=9101 --out=storage\fake-printers\kitchen       # a "printer" on 127.0.0.1:9101
php agent\bin\fake-printer --port=9102 --out=storage\fake-printers\bar --paper-out
```

Each ticket received is saved as `.bin` (the exact bytes) and `.txt` (readable text). Other options:
- `--drop-after=N` simulates a printer that loses power mid-ticket;
- `--delay-ms=N` simulates a slow printer.

The automated tests use the simulator (`tests/Agent`, `tests/Feature/PrintingEndToEndTest.php`).

## 7. Still to verify on real printers

The simulator checks the bytes, the timing and the delivery logic. It cannot check paper. Before going live, verify on each printer model:

- [ ] The test page prints, and the ruler fills exactly one line at 58, 80 and 112 mm.
- [ ] Accents and € print correctly with the chosen character set.
- [ ] Double-size headings (department, table) and inverted "COPY n" look right.
- [ ] The paper is cut after each department slip (partial cut, `GS V 66`). Printers without a cutter simply feed.
- [ ] Unplug the printer: *Print status* shows "Not reachable" within about 15 s, tickets go to the backup after the retries, and the other printers keep printing.
- [ ] Open the cover or remove the roll: check whether the model reports "Out of paper" (depends on the model).
- [ ] Switch the PC off during service and on again: the task restarts by itself and waiting tickets print.
