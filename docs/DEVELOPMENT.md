# PILI POS — Local development

The plan and decisions are in `POS_REBUILD_PLAN.md`; this file only covers how to run the project.

## Runtimes (side by side with XAMPP)

| Tool | Location | Notes |
|---|---|---|
| PHP 8.5 | `C:\php\8.5` | Use `php85` and `composer85` (Git Bash, in `~/bin`). XAMPP's PHP 8.2 stays as it is for BarMS/IMS. |
| MySQL 8.4 LTS | `C:\mysql\8.4`, data in `C:\mysql\data84`, logs in `C:\mysql\logs84` | `127.0.0.1:3307`. XAMPP MariaDB stays on 3306. |
| Node | 24 LTS | `npm` lifecycle scripts are disabled by `.npmrc`. |

MySQL root credentials are in `%USERPROFILE%\.pili-mysql84-root.cnf` (outside the project). The app connects as `pili_pos`, which can only access `pili_pos` and `pili_pos_test`.

## Start

```sh
# 1. MySQL 8.4 (until it is installed as a Windows service, see below)
/c/mysql/8.4/bin/mysqld.exe --defaults-file=C:/mysql/8.4/my.ini &

# 2. App
php85 artisan migrate
npm run build          # or: npm run dev (Vite hot reload)
php85 artisan serve    # http://localhost:8000
```

The first visit opens the **first-setup screen**, which creates the venue and the Owner account. There are no default users or PINs.

## Checks (the same ones CI runs)

```sh
composer85 validate --strict && composer85 audit
php85 vendor/bin/pint --test
php85 artisan test        # runs against pili_pos_test; refuses any database not ending in _test
npm audit && npm run lint && npm test && npm run build
```

## Optional: MySQL 8.4 as a Windows service (needs an Administrator shell)

```powershell
powershell -ExecutionPolicy Bypass -File scripts\windows\install-mysql-service.ps1
```

The script cleanly stops a manually started MySQL 8.4 on port 3307, registers `PILI-MySQL84` (automatic start, restart on crash) and starts it. It refuses to run if port 3307 belongs to anything else, and it never touches XAMPP.

## Rules

- Never commit `.env`, backups, `*.sql` or credential files (`.gitignore` covers these).
- Every new API route needs a `permission:` middleware and a feature test showing that a denied user gets 403.
- Money is stored as integers (RWF). History is never edited; corrections are new rows.

## Print agent (local development)

The agent lives in `agent/` and has no dependency on Laravel. Venue installation, delivery guarantees and recovery are covered in [PRINT_AGENT.md](PRINT_AGENT.md).

```sh
php85 agent/bin/fake-printer --port=9101 --out=storage/fake-printers/kitchen   # a simulated printer
# In the app: Printers → add a printer 127.0.0.1:9101; Print stations → Add → save the text as agent/config.json
php85 agent/bin/pili-agent run --verbose                                          # http://localhost is allowed for development
```

Agent tests: `php85 vendor/bin/phpunit --testsuite Agent`. `tests/Feature/PrintingEndToEndTest.php` runs the real agent against the API and the simulator.

## Offline operation (local development)

Design, protocol, security and venue set-up: [OFFLINE_OPERATION.md](OFFLINE_OPERATION.md).

```sh
# agent/config.json: add  "snapshot_seconds": 5, "lan": { "listen": "127.0.0.1:8790" }   (plain HTTP is allowed on 127.0.0.1 only)
php85 agent/bin/pili-agent run --verbose      # prints, pulls the snapshot, sends the outbox
php85 agent/bin/pili-agent lan --verbose      # the offline service for devices
php85 agent/bin/pili-agent status             # "offline": pending / failed / venue jobs / last sync
# In the app: Settings → print station address = http://127.0.0.1:8790, sign in once (registers the device).
# Stop "php artisan serve" to simulate the outage; the app (production build) offers "Work offline".
```

The service worker only runs in a production build (`npm run build`), so test the outage against the built app, not `npm run dev`.

Tests: `tests/Feature/OfflineSyncTest.php` (cloud replay, conflicts, guards), `tests/Agent/OfflineTest.php` (offline rules, LAN security, local printing, sync), `tests/js/offline.test.js` (device registration, offline screen, Sync issues).

## Billing, payments and financial controls

Rules for bills, splits, payments, receipts, shifts, voids, reversals, amendments and day close: [BILLING.md](BILLING.md). Price rules, events and sponsors: [PRICING.md](PRICING.md). MTN MoMo and Pesapal: [PAYMENT_PROVIDERS.md](PAYMENT_PROVIDERS.md).

The app runs on `APP_TIMEZONE=Africa/Kigali` (set in `.env.example` and `phpunit.xml`). Use `App\Support\BusinessDay` for anything date-based, never `today()`. A business day starts at `settings.day_starts_hour` (default 05:00) and moves to the next day once closed.

## Stock

Rules, units, the ledger and offline stock: [STOCK.md](STOCK.md). Quantities are exact: use `App\Support\Qty` (integer thousandths of the base unit), never floats, and post every change through `App\Services\Stock\StockLedger`. `php85 artisan stock:check` verifies every level against its movements.

## Reports and set-up import

Report definitions and permissions: [REPORTS.md](REPORTS.md). Sales and money figures come only from `App\Services\Reports\SalesPeriod` and `MoneyPeriod` (also used by the day close); add a report in `App\Services\Reports\Reports` with the same table shape, never a second formula. Set-up templates and import: [SETUP.md](SETUP.md) (`public/templates/`). Staff guides and launch checklists: [README.md](README.md).

## Interface

Design tokens, components and layout conventions: [DESIGN_SYSTEM.md](DESIGN_SYSTEM.md). Use the shared utilities (`btn-*`, `panel`, `badge-*`, `alert-*`, `field`) and components (`BaseModal`, `PageHeader`, `confirmAction()`, `toast()`), not one-off styles. Never call `window.confirm`. Check new screens for horizontal overflow at 1440, 1024, 768, 430 and 390 px, in English and French.

## Scheduler

Electronic payments are reconciled by `php artisan payments:reconcile` every minute. In production, run the Laravel scheduler (`* * * * * php artisan schedule:run`). Tests never call a provider: they use `Http::fake()` with `Http::preventStrayRequests()`, and a production endpoint is refused unless `APP_ENV=production` and `PAYMENTS_ALLOW_LIVE=true`.
