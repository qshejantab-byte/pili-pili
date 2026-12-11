# Offline operation (Phase 7)

When the venue's internet is down, staff keep serving through the **print station**, the same PC that runs the print agent. Orders, kitchen and bar tickets, bills and cash keep working. Everything done offline is sent to the cloud, in order, when the internet comes back.

```
                    internet up                                   internet down
Tablets ──HTTPS──► PILI POS cloud ◄──HTTPS── print station      Tablets ──HTTPS (venue Wi-Fi)──► print station ──► printers
                                              │                                                   │
                                              └──► printers                                       └── outbox (SQLite) ──► cloud, later
```

The browser keeps no queue of its own. The agent's SQLite outbox is the only offline copy, and the agent writes each change there before it answers the device. A closed tab, a tablet that runs out of battery or a page reload therefore loses nothing the device saw confirmed.

## 1. What works offline, and what does not

| Works offline | Needs the internet |
|---|---|
| Sign in with username + PIN (5 wrong PINs lock the username for 15 minutes) | MoMo and card payments (no provider can be reached) |
| See tables, the menu with today's prices, open orders | Voiding items that are already on a bill |
| Open an order, add items, change or remove items not yet sent | Discounts, splitting bills, service-charge waivers |
| **Send**, with the optional note for the whole send: tickets print at the venue (kitchen, bar, backup printers) | Reversals, refunds, amendments of paid bills |
| **Void sent items** of an order that has no bill yet (agent 1.6.0): same reason and stock rules as online, the CANCEL ticket prints at the venue | Opening or closing a till shift; day close |
| **Move an order to a free table** (agent 1.6.0), with a reason; never merged | Products, prices, stock entries, users, printers, settings; reports (the whole back office) |
| **Print bill** for an order that has no bill yet | |
| **Cash** payment, with change, by a cashier whose till shift was opened online | |

The agent refuses anything not in the left column. The offline screen lists what is unavailable.

## 2. How it fits together

| Part | Where | Role |
|---|---|---|
| `pili-agent run` | venue PC (task *PILI-PrintAgent*) | Prints cloud jobs. Prints venue jobs. Pulls the **snapshot** every 30 s. Pushes the **outbox**. Reports pending work in its heartbeat. |
| `pili-agent lan` | venue PC (task *PILI-VenueService*) | HTTPS service on the venue network for the offline screen (`/offline` in the app). |
| `data\offline.sqlite` | venue PC | Snapshot, open orders, outbox, venue print jobs, PIN sessions, failed PIN attempts. WAL, `synchronous=FULL`. |
| Cloud: `/api/agent/sync/*` | server | Snapshot for the agent. Replay of operations, exactly once. |
| Cloud: *Sync issues* screen | server | Operations that need a manager's decision. |

### The snapshot (cloud → agent)

`GET /api/agent/sync/snapshot`, authenticated with the print-service token, contains:

- **Settings**: service charge in basis points, business-day start hour, last closed day, languages.
- **Active users**:
  - the **bcrypt PIN hash**, never a PIN;
  - effective permissions;
  - the cloud lock, if any.

  Switched-off users are left out, so the agent refuses them after its next snapshot.
- **Registered devices**: the SHA-256 hash of each device key, never the key.
- **Tables**, with their current assignment.
- **Printers, departments and routing**, including backup printers.
- **Open till shifts.**
- **Open orders**, with their bills.
- **Stock (agent 1.5, phase 8)**: current recipes (version and quantities per menu item) and stock levels as of the snapshot time. The agent uses them only for the provisional estimate described in [STOCK.md](STOCK.md) §9.
- **The menu, with a price timeline** for the next **72 hours**. The cloud's price resolver computes it from the price rules (happy hours, events, sponsor promotions). The agent picks the segment that applies at that moment. It never computes a price itself. After 72 hours without a snapshot, the agent stops selling (`snapshot_expired`).

While operations are still waiting to be sent, a new snapshot does **not** replace the venue's copy of the open orders. The venue copy is newer.

### The outbox (agent → cloud)

Every change is one row in `outbox`, written in **one SQLite transaction** together with the updated order and its print jobs. Each row holds:

| Field | Meaning |
|---|---|
| `seq` | Order of operations at the venue (the cloud replays in this order) |
| `op_id` | Random UUID: the cloud's idempotency key |
| `idempotency_key` | `type:uuid` from the device, so a device retry does not create a second operation |
| `type` | `order.open`, `order.add_line`, `order.update_line`, `order.remove_line`, `order.send` (with `note`), `order.void_sent`, `order.transfer`, `bill.create`, `payment.cash`, `auth.login`, `auth.login_failed` |
| `user_id`, `device_id` | Who did it, on which device |
| `occurred_at`, `business_date` | Original time (Kigali) and business day, by the cloud's own rule (start hour, never a closed day) |
| `refs`, `payload` | What it applies to: cloud records by id, venue records by their uuid. Prices as charged. |
| `status`, `retries`, `last_error`, `answer` | `pending` → `applied` / `conflict` / `rejected`, with the cloud's answer |

### Synchronisation protocol

`POST /api/agent/sync/operations` with at most 50 operations, oldest first, plus the agent's counts (`pending`, `failed`, `oldest_date`).

1. For each operation in order, the cloud:
   - looks up `op_id` and, if it already has an answer, returns that stored answer and changes nothing (this covers a lost response);
   - otherwise opens a database transaction;
   - checks the person, device, permission and business date;
   - applies the operation through the **same services as the online POS**, with the clock set to `occurred_at` and the audit actor set to the original person;
   - records the `sync_operations` row;
   - commits.

   Only then is "applied" returned.
2. Anything that cannot be applied safely becomes a **conflict**. It keeps its full payload and nothing is half applied.
3. If an operation is missing from the answer, the request was cut short: the agent resends from that point. A network failure makes the whole queue back off (2, 4 … 60 s) without skipping ahead.
4. A Send, bill or receipt that printed at the venue waits until each of its tickets has been tried once. The agent then tells the cloud which printers already printed (`printed_printer_ids`):
   - the cloud records those jobs as **printed**, so they are not printed twice;
   - any ticket the venue could not print is handed to the cloud's normal print queue.
5. When a snapshot succeeds again, the internet is back, so the outbox is sent at once.

### Conflicts (never last-write-wins)

| Reason | Example | Manager can |
|---|---|---|
| `actor_revoked` | Person switched off in the cloud before the sync | Apply anyway (replays as that person; the account stays off), dismiss |
| `device_revoked` | Tablet switched off in *Settings → Devices* | Apply anyway, dismiss |
| `permission`, `table_access` | Role or table assignment changed meanwhile | Apply anyway, dismiss |
| `item_unavailable` | Item switched off in the cloud during the outage | Apply anyway (the price charged is kept), dismiss |
| `table_busy` | The table was opened in the cloud during the outage | Apply anyway (the offline items join that order), dismiss |
| `missing_reference` | An earlier operation it depends on is itself in conflict | Applied automatically once the earlier one is resolved |
| `business_date` | That business day was closed before the sync | Dismiss only. A closed day is never reopened; enter the sale again if needed. |
| `bill_differs` | The cloud would bill a different total than the bill printed offline | Dismiss only, after checking the order. Prices are never changed to make it fit. |
| `unknown_user`, `invalid`, `pos_*` | Data the POS rules refuse | Retry or dismiss |

Every decision needs a reason and is written to the audit log. Prices are never altered and orders are never discarded. If the price the cloud would charge differs from the one charged offline, the offline price is kept and a note is attached ("Price kept as charged offline").

### What stops closing while work is offline

- **Shift close** is refused (`offline_sync_pending`) while any agent reports offline operations still to send: the cash taken offline is not in the expected cash yet.
- **Day close** shows two blockers:
  - `offline_unsynced`: the agent has not sent everything;
  - `sync_conflicts`: decisions are waiting in *Sync issues*.

## 3. Security

| Risk | Control |
|---|---|
| Someone on the internet reaches the agent | The service listens on the venue network only. The Windows Firewall rule allows the **Private** profile only, and `allowed_networks` (default: private ranges) refuses other addresses. Nothing is forwarded from the router. |
| A stranger's device on the venue Wi-Fi | A **device key** is required. The device gets it when someone signs in online (*Settings → Devices* lists them). The agent knows only its SHA-256 hash, from the snapshot. A lost device: *Switch off*, effective at the agent's next snapshot. |
| Guessing PINs | PINs are checked against the cloud's **bcrypt hash**. 5 wrong PINs lock that username for 15 minutes at the agent. A sign-in rate limit applies per IP. Every attempt is recorded and sent to the cloud audit log (`auth.offline_login`, `auth.offline_login_failed`). |
| Sniffing PINs on the Wi-Fi | The service refuses to listen beyond 127.0.0.1 without a TLS certificate (`lan.tls_cert` / `lan.tls_key`). |
| Another website using the agent from a staff browser | CORS: only `allowed_origins` (default: the cloud address from `server_url`) gets an answer. |
| Stolen session token | Random 256-bit token, stored hashed, tied to the device that opened it. It ends after the venue's idle timeout, at 12 hours, at sign-out, or when the person leaves the snapshot. |
| The agent impersonating staff in the cloud | It cannot. The cloud checks the person, permission and table again, and applies only the approved operation types. |
| Large or malformed requests | 64 KB body limit, strict JSON and field validation, uuids required for every change. |
| **The venue PC is stolen** | `data\offline.sqlite` holds the bcrypt hashes of the active staff PINs. A 4–6 digit PIN can be guessed from its hash offline with enough computing time, **whatever the hashing**. The installer limits `data\` to SYSTEM and Administrators. **Also turn on BitLocker on the venue PC.** If the PC is lost: revoke its print station (*Printers → Print stations*), switch off its devices, and have staff change their PINs. |

Secrets: the print-service token is in `config.json`, readable only by SYSTEM and Administrators (set by the installer). There are no other secrets: device keys live on the devices; the agent stores hashes.

## 4. Set-up at the venue (once)

1. **Agent 1.4.0 or later** (1.5.0 for offline stock, 1.6.0 for the Send note, voids and moves) with the print agent working (see `PRINT_AGENT.md`).
2. **A name and a certificate for the agent PC.** The POS web app is served over HTTPS, so browsers only talk to an HTTPS agent with a certificate they trust. Choose one:
   - **Recommended: a public DNS name pointing to the PC's LAN address**, for example `pos-agent.yourvenue.rw → 192.168.1.10`, with a certificate from a public CA obtained by DNS challenge (for example Let's Encrypt with your DNS provider). Devices trust it with no set-up.
   - **Or: your own certificate authority.** Install its root certificate on every tablet and phone. This works, but each device must be done by hand.

   Give the PC a fixed LAN address (DHCP reservation).
3. **config.json** (see `config.example.json`): add a `lan` section:
   ```json
   "lan": {
       "listen": "0.0.0.0:8443",
       "tls_cert": "C:\\pili-agent\\tls\\pos-agent.crt",
       "tls_key": "C:\\pili-agent\\tls\\pos-agent.key",
       "allowed_origins": ["https://pos.yourvenue.rw"],
       "allowed_networks": ["192.168.1.0/24"]
   }
   ```
   `snapshot_seconds` (default 30) sets how often the venue data is refreshed.
4. **Install** (Administrator PowerShell): `powershell -ExecutionPolicy Bypass -File install\install-agent.ps1 -Lan`. This adds the task **PILI-VenueService** and the firewall rule (Private networks only). Make sure Windows treats the venue network as **Private**.
5. **In PILI POS**, *Settings → Language and security*: set the **print station address** (`https://pos-agent.yourvenue.rw:8443`).
6. **Each device: sign in once while online.** The device registers itself (listed in *Settings → Devices*) and remembers the agent address. Open the app once on each device so it is installed and cached.
7. **Chrome and Edge** may ask "*pos.yourvenue.rw wants to access devices on your local network*" the first time. Answer **Allow**. Without it, the browser blocks the page from reaching the agent.
8. **Drill**: unplug the internet router's WAN cable during a quiet hour. Then:
   - take an order on a tablet;
   - check the tickets print;
   - plug the cable back in;
   - check *Sync issues* is empty and the order appears in the cloud.

## 5. Recovery: what to do when…

| Situation | What happens / what to do |
|---|---|
| **Internet down** | The app shows *No connection* and a **Work offline** button. Staff sign in with their PIN at the agent and continue. |
| **Internet back** | The agent sends everything within about 30 s (the status chip shows *Sending offline work*). Staff tap **Return to the normal POS** and sign in again online. |
| **Agent PC restarts or crashes** | Nothing confirmed is lost (SQLite, synchronous writes). The tasks restart by themselves. A ticket that was printing when the PC stopped is printed again with **RETRY - CHECK FOR A DUPLICATE**. |
| **Agent not answering** (status *Print station not answering* or *No connection*) | Check the PC is on, on the venue network, and both tasks run (`schtasks /query /tn PILI-VenueService`). Logs: `data\logs\lan-*.log`, `data\logs\agent-*.log`. |
| **"This device is not registered for offline service"** | Sign in once on that device while the internet works. |
| **"The venue data is more than 72 hours old"** | The agent has not reached the cloud for 3 days. Restore the internet to continue. |
| **Shift or day close refused: offline work not synchronised** | Wait for the agent to sync (*Sync issues* shows what is waiting per agent). If the agent PC is gone for good, contact support: never delete `offline.sqlite`. |
| **Operations in *Sync issues*** | A manager tries again, applies anyway (with a reason) or dismisses (with a reason). See the table in §2. |
| **A kitchen printer was down during the outage** | After 3 tries its tickets go to its backup printer (marked *PRINTED HERE INSTEAD OF*). Tickets not printed when the sync happens are handed to the cloud queue and print when the printer is back. |
| **Check the outbox by hand** | `php bin\pili-agent status`. The `offline` section shows pending, failed, oldest date, venue jobs and last sync. |

## 6. Staff guide (one page)

**When the screen says "No connection":**
1. Tap **Work offline**.
2. Sign in with your usual username and PIN.

**Taking orders:**
1. Tap the table, then the items.
2. Use − / + or the bin icon before sending.
3. Tap **Send**. The tickets print as usual and show **OFFLINE**. The order number starts with **L** (L1, L2…). The final number comes later.

**Bill:** tap **Print bill** once everything is sent. The bill shows **OFFLINE-xxxx**; the final bill number comes later.

**Cash:** cashiers tap **Take cash**, type the cash received, and give the change shown. The receipt prints.

**Void and Move:** a sent item can be voided (reason; "back to stock / wasted" only for an item with counted stock) as long as the order has no bill; the CANCEL ticket prints. **Move to another table** takes a free table and a reason.

**Not possible offline:** MoMo or card, voiding an item already on a bill, discounts, splitting a bill, refunds, closing your shift or the day. Write it down and do it when the internet is back.

**When the internet is back:** the screen says so. Finish what you are doing, tap **Return to the normal POS**, and sign in again.

**If a ticket says "RETRY - CHECK FOR A DUPLICATE":** check the kitchen or bar did not get the same ticket twice before preparing it again.

## 7. Limits, stated plainly

- **Same table on two devices offline:** both devices go through the same agent, so they share one order. If the cloud and the venue both opened the same table during an outage (for example a phone on mobile data), that becomes a `table_busy` conflict for a manager.
- **Offline bills only for orders without a bill.** Changing an existing bill (new items after billing, discounts, splits, voids of billed items) needs the cloud.
- **Offline voids and moves** are replayed through the same services as online (`VoidService`, `OrderService::transfer`). A void by someone who lost `orders.void_sent` during the outage becomes a `permission` conflict. A move to a table that someone opened in the cloud during the outage becomes a `pos_transfer_table_busy` conflict: the two orders are never merged; a manager decides. A CANCEL ticket printed at the venue is recorded as printed and never printed again. An offline void arrives in the back office **Voids** as waiting for review, like any other.
- **Cash only from a till shift opened online.** Shifts cannot be opened or closed offline.
- **Order and bill numbers are provisional offline** (`L1`, `OFFLINE-xxxx`). The cloud gives the final numbers at sync.
- **Printed means accepted by the printer.** Raw TCP printing cannot confirm that paper came out (same as online).
- **Kitchen display and reports** are not part of offline operation. **Stock** offline is limited to recording what each Send used and showing an estimate labelled with its age; stock entries (receive, count…) need the internet. See [STOCK.md](STOCK.md) §9.
- **Verified:**
  - automated tests;
  - a local end-to-end run with the real agent processes, simulated printers and a browser, where the outage was simulated by stopping the cloud server.

  **Not verified:** a real Wi-Fi or WAN outage, physical printers, tablets on a venue network, and a TLS certificate from a public CA on the agent. Do the drill in §4 step 8 before relying on it.
