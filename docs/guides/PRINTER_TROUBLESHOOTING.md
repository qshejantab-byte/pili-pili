# Printer troubleshooting (staff and managers)

Technical details and commands: `../PRINT_AGENT.md` §4. This page is for the person on the floor.

## First, where is the problem?
Open **Print status** (managers) or look at **Home**:
- **"Print service is offline":** the venue PC or its print task is not running. **Every** printer is affected.
- **One printer "Not reachable" or "Out of paper":** only that printer.
- **Tickets "need attention":** single tickets that could not print.

## Quick fixes
| What you see | Do this |
|---|---|
| Nothing prints anywhere | Check the **venue PC** is on and connected (cable or Wi-Fi). Restart it if needed: the print service starts by itself. Then check Home again after one minute. |
| One printer prints nothing | Check its **power**, **paper** and **cable**. Turn it off and on. Its tickets wait and retry; after a few tries they print on its **backup printer** ("PRINTED HERE INSTEAD OF …"). |
| Out of paper | Change the roll (shiny side towards the print head). Waiting tickets print by themselves; a manager can also press **Try again**. |
| A ticket "needs attention" | Manager: **View** it, then **Try again**, **Print elsewhere**, or **Cancel**. Before cancelling, tell the kitchen or bar. |
| Wrong letters instead of é, è, à | Manager: change the printer's **Character set** in Printers (PC858 first), then **Test print**. |
| Text cut off, or wide margins | The paper size in Printers does not match the printer (58, 80 or 112 mm). |
| Ticket says **RETRY - CHECK FOR A DUPLICATE** | The PC stopped while printing it. Check the kitchen did not already get it before cooking again. |
| Ticket says **COPY n** | Someone pressed Reprint. Do not prepare it twice. |

## Never
- **Never press Send again** because a ticket did not print. The order is already sent; reprint it from **Print status**, or ask a manager.
- **Never unplug the venue PC** during service unless it is frozen.

## Call the installer when
- the print service stays offline after restarting the PC;
- a printer is reachable but prints garbage after the character set change;
- the venue PC was replaced, or its files were copied somewhere (the print service key must be renewed).
