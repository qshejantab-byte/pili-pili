# PILI POS print agent: installation and recovery

The print agent is a small PHP program that runs on one Windows PC at the venue. It asks the PILI POS server for tickets every 1.5 seconds and prints them on the network thermal printers. It only makes outbound HTTPS calls, so nothing at the venue needs to be opened to the internet.

Since agent 1.4.0, the same PC can also keep the venue serving when the internet is down (orders, tickets, bills, cash), through a second task on the venue network only. That is optional and described in [OFFLINE_OPERATION.md](OFFLINE_OPERATION.md). Agent 1.5.0 also records the stock each offline Send used ([STOCK.md](STOCK.md) §9). Agent 1.5.1 prints the optional note for a whole send ("NOTE: serve together") at the top of every kitchen and bar ticket; an older agent prints the ticket without it, so update the venue PC. Agent 1.6.0 adds, while the internet is down: the Send note, voids of sent items on an order without a bill (CANCEL ticket printed at the venue) and moving an order to a free table ([OFFLINE_OPERATION.md](OFFLINE_OPERATION.md)).

```
Phones / tablets ──► PILI POS server (cloud) ◄── HTTPS, outbound only ── Print agent (venue PC) ──► printers (TCP 9100, LAN)
```

**Names used on screen.** Staff see two kinds of device:

| Name on screen | What it is | In the code |
|---|---|---|
| **Cloud printing** | A phone, tablet or till that only talks to the cloud. It sends orders; its kitchen and bar tickets are printed by the print stations. | `devices.print_mode = 'cloud'` |
| **Print station** (*poste d'impression*) | The venue PC where this agent program runs. It fetches tickets from the cloud and prints them on its printers. | `Agent` model, `/api/agent/*`; a device on that PC has `print_mode = 'station'` |

"Print agent", "print service" and "venue agent" in older notes all mean the print station.

**Print settings per device** (*Settings → Devices → Print settings*, permission `settings.manage`). Every device registers itself when staff sign in and sends its key with each request (`X-Pili-Device`), so the cloud knows which device is asking. For each device a manager sets:
- **How it prints**: *Cloud printing*, or *Print station* plus which one (the device is that station's PC);
- **Bills and receipts print on**: a printer of its own, or the venue default (the first cashier printer). A printer chosen on the till still wins; a switched-off printer falls back to the venue default. Kitchen and bar tickets always follow the department's printer.

Each device shows its own settings in *Account → This device*.

## 1. What you need

| Item | Notes |
|---|---|
| A Windows 10/11 PC that stays on during service | Same network as the printers. Disable sleep: *Settings → System → Power → Never*. |
| PHP 8.5 (x64, NTS) | Unzip to `C:\php\8.5`. In `php.ini`, enable `curl`, `mbstring`, `iconv`, `pdo_sqlite`. |
| Network thermal printers (ESC/POS, raw port 9100) | Give each printer a **fixed IP**: a DHCP reservation in the router is easiest. |
| The `agent` folder from the PILI POS project | Copy it to, for example, `C:\pili-agent`. It does not need Laravel or Composer. |

## 2. Install (about 10 minutes)

**Easiest: the installer.** Since agent 1.8.0, *Printers → Print stations → Add* shows a pairing code and a download link; the installer bundles PHP and does every step below by itself. Follow [guides/PRINT_STATION_SETUP.md](guides/PRINT_STATION_SETUP.md). The manual steps below are for technicians, other operating systems or troubleshooting.

1. **Printers in PILI POS.** In *Printers*, add each printer with its IP address, port (usually 9100), paper width (58 / 80 / 112 mm) and backup printer. Link each department to its printer in *Products → Departments*.
2. **Create the print station.** In *Printers → Print stations*, type a name (for example "Bar PC") and press *Add*. Copy the text that appears. **It is shown only once.**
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
7. **Watch it.** *Print status* should show the print station **Online** and each printer **Ready**.

## 2b. USB and Bluetooth printers (agent 1.7.0)

Each printer has a **Connected by** setting in *Printers*:

| Connected by | Who prints it | What to type | Set up |
|---|---|---|---|
| Network (Wi-Fi or cable) | any print station at the venue (or only the one chosen) | IP address and port | fixed IP, as in §2 |
| USB on a print station PC (installed in Windows) | only the print station of that PC | the Windows printer name, exactly | install the printer's Windows driver, then check the name in *Settings → Bluetooth & devices → Printers & scanners* |
| USB on a print station PC (COM port) | only that PC | `COM3` (and a speed if needed) | for printers that show up under *Ports (COM & LPT)* in Device Manager |
| Bluetooth on a print station PC (COM port) | only that PC | `COM5` | pair the printer in Windows, then *More Bluetooth options → COM Ports → Add → Outgoing*, and use that port |
| Bluetooth on a phone or tablet | the phone or tablet connected to it | nothing | staff open *Account → Printer on this phone or tablet → Connect* |
| USB on a phone or tablet | the tablet it is plugged into (OTG cable) | nothing | same as above |

**Pick instead of typing.** Every minute, each print station (1.7.0, on Windows) lists the printers its PC can reach and sends the list to PILI POS:
- the printers installed in Windows (PDF, OneNote, XPS and fax printers are left out);
- USB printers with a COM port;
- Bluetooth printers paired with the PC, by their outgoing COM port and their Bluetooth name.

When you add a printer, *Printers → Add* shows these lists, one per PC: tap the printer and it fills the connection, the PC and the name, and guesses the paper width from the name (`POS58` → 58 mm). Press **Find printers** after plugging in or pairing a new one, and the list updates within a few seconds. A printer already added is greyed out. For a network printer by IP, or a phone or tablet printer, press **Set it up by hand instead**. To see the same list on the PC itself:

```powershell
C:\php\8.5\php.exe bin\pili-agent devices
```

Check a printer on the PC by hand, before or after adding it:

```powershell
cd C:\pili-agent
C:\php\8.5\php.exe bin\pili-agent test COM5 58          # Bluetooth or USB COM port, 58 mm paper
C:\php\8.5\php.exe bin\pili-agent test "usb:XP-80C" 80  # USB printer installed in Windows
```

How it works, and its limits:
- **One PC, one owner.** A USB or Bluetooth printer is plugged into or paired with one PC, so only that PC's print station receives its tickets. A venue may run one print station per PC.
- **Each print runs in its own short process** with a time limit (20 s), so a Bluetooth printer that is off or out of range never delays the network printers or the other USB printers.
- **USB through Windows:** the ticket is sent as raw ESC/POS (the driver does not change it). Windows accepts tickets even for a printer that is unplugged, so the agent waits until the ticket leaves the Windows queue; if it does not within 20 s, or Windows reports a problem, the ticket is removed from the Windows queue and retried like any failed ticket.
- **Health.** Network printers are probed every 15 s. USB and Bluetooth printers are not probed (opening a Bluetooth port takes seconds): *Print status* shows the result of their last ticket.
- **Phone and tablet printers** need Chrome or Edge on Android or a computer; iPhone and iPad cannot reach printers from a web page. Bluetooth must be **BLE**: a printer that only offers "classic" Bluetooth (SPP) cannot be reached from a browser, so pair it with the venue PC instead. The device prints only while the app is open; if no device has reported the printer for 90 s, new tickets go to its backup printer. A lost "printed" answer never prints twice: the device remembers what it printed.
- **Internet down:** the venue PC prints its own network and USB/Bluetooth printers. Tickets for a printer on another PC or on a phone go to that printer's backup, so give those printers a backup.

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
- **One item at a time.** On the order screen, *Send now* next to a draft item sends only that item; the reprint button next to a sent item prints that item alone, headed **\*\*\* REPRINT \*\*\***, on its printer (or the backup). Each sent item shows its own status: printed, printing, retrying or failed. A double tap prints once.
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
| Red banner "print station is offline" | Check the venue PC is on and connected. In Task Scheduler, check **PILI-PrintAgent** is *Running*; if not, right-click → *Run*. Logs: `C:\pili-agent\data\logs`. |
| A printer shows "Not reachable" | Check the printer's power, cable and IP (print its self-test page). Run `php bin\pili-agent probe <ip>`. Tickets wait and retry, then go to the backup. |
| "Out of paper" | Change the roll. Waiting tickets print on their next retry, or press *Try again* in *Print status*. |
| Tickets under "need attention" | Press *View* to see the ticket. Then *Try again* (same printer), *Print elsewhere*, or *Cancel* (tell the kitchen/bar first). |
| Accents print as wrong symbols | Change *Character set* on the printer (PC858 first, then PC850 or Windows-1252) and use *Test print*. |
| Text is cut off or there are wide margins | The paper width setting does not match the printer. |
| The venue PC was replaced | Install on the new PC with a **new** print station, then *Remove access* for the old one in *Printers → Print stations*. |
| The key (config.json) leaked or was lost | *Remove access* for that print station; it stops at once. Create a new one and replace `config.json`. |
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
