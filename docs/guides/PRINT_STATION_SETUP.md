# Setting up printing: step by step

This guide is for the venue manager. It takes about 15 minutes. You do not need to know anything about computers beyond opening a web page and running a program.

## The two words to know

| Word | What it means |
|---|---|
| **Print station** | A Windows PC at the venue that prints the tickets. It stays on during service. Phones and tablets send orders to PILI POS on the internet; the print station picks up the tickets and prints them on its printers. |
| **Cloud printing** | What a phone, tablet or till does: it only talks to PILI POS. It needs nothing installed. Its tickets are printed by the print station. |

```
Waiters' phones and tablets ──► PILI POS (internet) ◄── Print station (venue PC) ──► kitchen, bar and cashier printers
```

Most venues need **one** print station. Add a second one only if a printer is plugged into another PC by USB, or paired with it by Bluetooth.

## What you need

- [ ] A Windows 10 or 11 PC that stays on during service, on the same Wi-Fi or cable network as the printers. It can be the cashier PC.
- [ ] The printers switched on and connected (network cable, Wi-Fi, USB or Bluetooth).
- [ ] A PILI POS account that may **set up printers** (Owner or Manager).
- [ ] The administrator password of the PC, or someone who has it (Windows asks for it once).

---

## Step 1. Prepare the PC (2 minutes)

1. On the PC, open **Settings → System → Power** and set **Sleep** to **Never** (when plugged in). A PC that sleeps does not print.
2. For a **USB** printer: plug it in and install the driver that came with it (or from the maker's website). Check it appears in **Settings → Bluetooth & devices → Printers & scanners**.
3. For a **Bluetooth** printer: switch it on, then in **Settings → Bluetooth & devices → Add device** pair it with the PC.
4. For a **network** printer: nothing to do on the PC. Ask whoever set up the router to give it a fixed address (a "DHCP reservation").

## Step 2. Create the print station in PILI POS (1 minute)

You can do this on any phone, tablet or computer.

1. Sign in to PILI POS and open **Back office → Printers**.
2. Scroll down to **Print stations**.
3. Type a name that says where the PC is, for example **Bar PC**, and press **Add**.
4. A window opens with **three things you will need in step 3**:
   - a **Download the installer** button,
   - the **server address** (for example `https://pos.yourvenue.com`),
   - an 8-letter **pairing code**, for example **K7PM-4QXR**.

   Keep this window open. The code works **once**, for **30 minutes**. If it expires, press **Install on a PC** next to the station to get a new one.

## Step 3. Install the print station on the PC (5 minutes)

On the PC that will print:

1. Open the browser, sign in to PILI POS, go to **Printers → Print stations**, press **Install on a PC** next to your station, and press **Download the installer**.
   (Or type the download address shown in the window into the browser.)
2. Open the downloaded file **PILI-Print-Station-Setup.exe**.
   - If Windows says *"Windows protected your PC"*, press **More info**, then **Run anyway**. (The installer is not signed yet; this is expected.)
   - When Windows asks *"Do you want to allow this app to make changes?"*, press **Yes**.
3. The **PILI Print Station setup** window opens:
   - **Server address**: it is usually filled in already. Check it is the same as in PILI POS.
   - **Pairing code**: type the code from step 2. Dashes and small letters do not matter.
   - Press **Install**.
4. Wait about 30 seconds. The window says:
   > **Connected. This PC is now the print station "Bar PC".**

   Press **Close**.

That is all on the PC. From now on the print station starts by itself when the PC starts, even before anyone signs in, and restarts by itself if it ever stops. Nothing needs to stay open on the screen.

If the window shows a message in red, see [When something goes wrong](#when-something-goes-wrong).

## Step 4. Check it in PILI POS (1 minute)

Back in **Printers → Print stations**, your station shows **Online** (refresh the page if needed).

## Step 5. Add the printers (2 minutes each)

1. In **Printers**, press **+ Add printer**.
2. Under your print station you see the printers this PC can reach: the ones installed in Windows (USB) and the Bluetooth ones. Tap yours: the connection, the PC and the paper width are filled in for you.
   - A **network** printer is not in this list: press **Set it up by hand instead**, choose **Network** and type its IP address (port **9100**).
   - Plugged in a printer a moment ago? Press **Find printers**; the list updates within a few seconds.
3. Give it a name (**Kitchen**, **Bar**, **Till**…), choose a **backup printer** if you have one, and tick **Bills and receipts** for the cashier printer.
4. Press **Save**, then **Test print**. Check that:
   - the ruler `1234567890…` fills exactly one line (if not, change the paper width);
   - `é è à ç €` print correctly (if not, change **Character set** and test again);
   - the paper is cut.

## Step 6. Send each department to its printer (1 minute)

In **Products → Departments**, open **Kitchen**, **Bar**, etc. and choose the printer for each. Kitchen tickets now print in the kitchen, bar tickets at the bar.

## Step 7. Set up the devices (optional, 1 minute each)

Phones, tablets and tills appear by themselves in **Settings → Devices** the first time staff sign in on them. Press **Print settings** next to one to choose:
- **How it prints**: leave **Cloud printing** for phones and tablets. For the PC where you installed the print station, choose **Print station** and pick it.
- **Bills and receipts print on**: for example the bar till for the bar tablet. Leave **Venue default** to use the first cashier printer.

Each device shows its settings in **My account → This device**.

## Step 8. Final check with a real order

1. On a phone or tablet, open a table, add one kitchen item and one bar item, and press **Send**.
2. The kitchen ticket prints in the kitchen and the bar ticket at the bar.
3. Ask for the bill: it prints on the cashier printer (or the device's own printer).
4. Open **Print status**: everything is green.

You are ready for service.

---

## Every day

Nothing to do. Keep the print station PC switched on and connected. If it was switched off, switch it on: printing restarts by itself and tickets that were waiting print.

To see how the print station is doing on the PC itself: **Start menu → PILI Print Station status**.

## When something goes wrong

| What you see | What to do |
|---|---|
| Setup says **"This pairing code is wrong or has expired"** | In PILI POS press **Install on a PC** next to the station for a new code, and type it again. Check you did not type a 0 for an O: codes never use 0, 1, I, L or O. |
| Setup says **"Cannot reach the server"** | Check the PC has internet (open any website) and the server address is exactly the one shown in PILI POS, starting with `https://`. |
| Setup says **"PILI POS refused its key"** | The station was paired again from another PC, or removed. Get a new code and run the setup again. |
| Setup says **"cannot reach PILI POS right now"** | It is installed and keeps trying. Check the internet. It shows Online as soon as it gets through. |
| Windows says **"Windows protected your PC"** | Press **More info → Run anyway**. |
| The station shows **Offline** in PILI POS | Check the PC is on, not asleep, and has internet. Then **Start menu → PILI Print Station status** and look at the last lines. |
| A printer is missing in **Add printer** | Check it appears in Windows (**Printers & scanners**, or paired in **Bluetooth**), then press **Find printers**. |
| A printer says **Not reachable** | Check it is on, has paper, and its cable or Wi-Fi. Waiting tickets print when it is back, or go to its backup printer. |
| Accents print as wrong symbols | In the printer's settings change **Character set** (PC858 first, then PC850) and press **Test print**. |

More: [PRINTER_TROUBLESHOOTING.md](PRINTER_TROUBLESHOOTING.md).

## Update the print station

When your technician gives you a new installer (or **Download the installer** in PILI POS), run it on the print station PC and press **Install** **without typing a code**. It keeps its connection and its waiting tickets.

## Move the print station to another PC

1. Install it on the new PC as in step 3, with a new code (**Install on a PC** next to the station). The old PC stops printing at once.
2. On the old PC: **Settings → Apps → PILI Print Station → Uninstall**.
3. USB and Bluetooth printers: plug them into or pair them with the new PC, then edit those printers in **Printers** if their name changed.

## Remove the print station

- On the PC: **Settings → Apps → PILI Print Station → Uninstall**.
- In PILI POS: **Printers → Print stations → Remove access**. A lost or stolen PC can no longer print or read anything from that moment.

---

## For technicians

### Build the installer

On a Windows PC with this repository and PHP 8.5 x64 (XAMPP is fine):

```powershell
powershell -ExecutionPolicy Bypass -File agent\installer\build-installer.ps1 -ServerUrl https://pos.yourvenue.com -PhpDir C:\xampp\php
```

It writes `agent\installer\dist\PILI-Print-Station-Setup.exe` (about 11 MB: a trimmed PHP 8.5, the agent, the setup window; packed with IExpress, which is part of Windows). `-ServerUrl` is only the address the window suggests; the manager can change it.

### Put it on the server

Copy the file to `storage/app/downloads/PILI-Print-Station-Setup.exe` on the PILI POS server. PILI POS then offers it at `/downloads/pili-print-station-setup.exe` and shows **Download the installer** in **Print stations**. The file holds no key: a station's key comes only from its pairing code.

### What the installer does

1. Asks for administrator rights.
2. Copies PHP and the agent to `C:\Program Files\PILI Print Station` (keeps `agent\config.json` and `agent\data\` on an update).
3. Runs `pili-agent pair <server> <code>`: `POST /api/pair` trades the code for the station's key and writes `config.json`. The code works once, for 30 minutes; pairing replaces the station's previous key (one station, one PC).
4. Runs `agent\install\install-agent.ps1` with the bundled PHP: the task **PILI-PrintAgent** (at start-up, as SYSTEM, restarts itself), and locks `config.json` and `data\` to Administrators and SYSTEM.
5. Adds **PILI Print Station** to *Settings → Apps* and **PILI Print Station status** to the Start menu.

Setup log: `%TEMP%\pili-print-station-setup.log`. Agent logs: `C:\Program Files\PILI Print Station\agent\data\logs`.

### Silent install (many PCs)

```powershell
PILI-Print-Station-Setup.exe /Q /C:"cmd /c .\setup.cmd -Server https://pos.yourvenue.com -Code K7PM-4QXR -Quiet"
```

Exit code 0: connected; 2: installed but not connected yet; 1: failed (see the setup log).

### Offline service

The installer sets up printing only. To let tablets keep working when the internet is down, follow [OFFLINE_OPERATION.md](../OFFLINE_OPERATION.md) on the print station PC (TLS certificate, `lan` section in `config.json`, then `install-agent.ps1 -Lan`).

### Known limits

- The installer is not code-signed: Windows SmartScreen shows "Windows protected your PC" until it is signed with a code-signing certificate.
- Windows only. The agent itself also runs on Linux or macOS with PHP 8.5, installed by hand ([PRINT_AGENT.md](../PRINT_AGENT.md)).
