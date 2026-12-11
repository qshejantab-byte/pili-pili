# PILI PILI: printer test results

> One **sheet 1** for the venue, then one copy of **sheets 2 to 4 for each physical printer**. The numbers match `VENUE_TEST_PACKAGE.md`.
>
> Every line starts as **Not tested**. Tick **Pass** only for what you saw on paper, on this printer. If you did not do the test, tick **Not tested** and say why. Keep every printed slip, write the test number on it and attach it.

## Sheet 1. Venue and agent

**Date:** __________ **Tester:** ____________________ **Witness:** ____________________

**Venue PC (name, Windows version):** ______________________________ **PHP version:** __________

**Agent version before:** __________ **after:** __________ **Test server used:** ______________________________

| Test | What must be seen | Pass | Fail | Not tested | Observations |
|---|---|---|---|---|---|
| A1 | Archive checksum matches | ☐ | ☐ | ☐ | |
| A2 | Nothing waiting before the upgrade | ☐ | ☐ | ☐ | |
| A3 | Backup made and locked | ☐ | ☐ | ☐ | |
| A4 | `status` shows version 1.6.0 and the same counters | ☐ | ☐ | ☐ | |
| A5 | Print station **Online** in the app | ☐ | ☐ | ☐ | |
| A6 | Agent stopped by hand: back by itself, one new log line. Seconds: ____ | ☐ | ☐ | ☐ | |
| A7 | PC restarted, nobody signed in: agent back, waiting ticket prints | ☐ | ☐ | ☐ | |
| A8 | Rollback done, previous version prints, then 1.6.0 installed again | ☐ | ☐ | ☐ | |
| S1 | Mixed order: each item prints **only** at its own department's printer | ☐ | ☐ | ☐ | |
| S2 | 20 orders: every ticket present, none twice. Sent ____ On paper ____ | ☐ | ☐ | ☐ | |
| S3 | Server link cut during orders: none lost, none twice | ☐ | ☐ | ☐ | |
| S4 | One printer off: the others keep printing normally | ☐ | ☐ | ☐ | |
| S5 | Router restarted: PC and printers keep their addresses, printing resumes | ☐ | ☐ | ☐ | |
| S6 | Venue PC power cut while printing: no order lost | ☐ | ☐ | ☐ | |

## Sheet 2. Printer identity and basic printing

**Printer name in the app:** ____________________ **Location:** ____________________ **Departments:** ____________________

**Brand and exact model:** ____________________ **Serial no.:** ____________________ **Firmware:** __________

**Connection:** ☐ Ethernet ☐ Wi-Fi **IP:** ____________________ **Port:** ________ **Paper:** ☐ 58 ☐ 80 ☐ 112 mm **Characters per line (self-test):** ____

**Cutter:** ☐ yes ☐ no **Backup printer:** ____________________ **Character set that worked:** __________

| Test | What must be seen | Pass | Fail | Not tested | Observations |
|---|---|---|---|---|---|
| P1 | Self-test page printed and attached | ☐ | ☐ | ☐ | |
| P2 | `probe` says Reachable. Paper: ☐ ok ☐ not reported | ☐ | ☐ | ☐ | |
| P3 | Direct test page from the venue PC | ☐ | ☐ | ☐ | |
| P4 | **Test print** from the app; ruler on exactly one line | ☐ | ☐ | ☐ | |
| P5 | French characters all correct | ☐ | ☐ | ☐ | |
| P6 | Clean cut after the last line, 5 slips in a row | ☐ | ☐ | ☐ | |
| P7 | Readable at arm's length in the real light | ☐ | ☐ | ☐ | |

## Sheet 3. Tickets, receipts and copies

| Test | What must be seen | Pass | Fail | Not tested | Observations |
|---|---|---|---|---|---|
| K1 | Kitchen/bar ticket: department, table, order no., waiter, time, quantities; no prices | ☐ | ☐ | ☐ | |
| K2 | Item note under its item; whole-order note at the top | ☐ | ☐ | ☐ | |
| K3 | Second Send: only the new items | ☐ | ☐ | ☐ | |
| K4 | Two departments on this printer: one slip each, each cut | ☐ | ☐ | ☐ | |
| K5 | CANCEL ticket: item, quantity, reason, who | ☐ | ☐ | ☐ | |
| C1 | Customer bill: venue details, lines, total; "This is not a receipt" | ☐ | ☐ | ☐ | |
| C2 | Receipt after practice cash: received and change correct | ☐ | ☐ | ☐ | |
| C3 | Longest name and largest amount: nothing cut off, amounts aligned | ☐ | ☐ | ☐ | |
| C4 | Logo clear and centred | ☐ | ☐ | ☐ | |
| C5 | Bill and receipt in French correct | ☐ | ☐ | ☐ | |
| R1 | Ticket reprint says **COPY 1**, then **COPY 2** | ☐ | ☐ | ☐ | |
| R2 | Bill copy says **COPY** | ☐ | ☐ | ☐ | |
| R3 | Receipt copy says **COPY**, same amounts | ☐ | ☐ | ☐ | |
| D1 | **Send** tapped twice quickly: one ticket | ☐ | ☐ | ☐ | |

## Sheet 4. Failures

| Test | What must be seen | Pass | Fail | Not tested | Observations |
|---|---|---|---|---|---|
| F1 | Paper out before an order. App shows: ____________________ | ☐ | ☐ | ☐ | |
| F2 | Paper runs out during a ticket. Ticket: ☐ printed again ☐ rest only ☐ lost | ☐ | ☐ | ☐ | |
| F3 | Cover open. App shows: ____________________ | ☐ | ☐ | ☐ | |
| F4 | Network cable out 30 s, no backup: ticket prints afterwards, once | ☐ | ☐ | ☐ | |
| F5 | Cable out, with backup: ticket on the backup. Seconds: ____ | ☐ | ☐ | ☐ | |
| F6 | Cable out over 3 min, no backup: alert, then **Try again** prints it | ☐ | ☐ | ☐ | |
| F7 | Printer power off and on while idle: prints the next ticket | ☐ | ☐ | ☐ | |
| F8 | Printer power off **while printing**. Ticket: ☐ again ☐ partly ☐ lost. App says: __________ | ☐ | ☐ | ☐ | |

**Tickets lost without any alert in the app:** ____ (any number above 0 is a **Fail**, even if the printer caused it)

**Tickets printed twice without a COPY or RETRY mark:** ____ (any number above 0 is a **Fail**)

## Result for this printer

☐ **Accepted** ☐ **Accepted with conditions** ☐ **Not accepted**

**Conditions or defects:** ________________________________________________________________

| | Name | Signature | Date |
|---|---|---|---|
| Tester | | | |
| Witness | | | |
| Owner or manager | | | |
