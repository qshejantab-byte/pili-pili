# Deployment, backup and rollback

> **Approval needed.** Production deployment, live payments and go-live need the Owner's separate, written approval. Nothing in this repository deploys by itself. This page is the procedure for when that approval is given.

## 1. What runs where

| Part | Where | Notes |
|---|---|---|
| **Cloud app** (Laravel 13, PHP 8.5, MySQL 8.4) | A server with HTTPS | All business rules, data, reports, the print queue |
| **Scheduler** | The same server, cron every minute | Runs `payments:reconcile` (polls unsettled MoMo/Pesapal payments) |
| **Print station** (PHP 8.5 on a Windows PC at the venue) | The venue | Prints tickets, bills and receipts; optional offline service on the venue network (`PRINT_AGENT.md`, `OFFLINE_OPERATION.md`) |
| **Devices** | Tablets, phones and PCs with Chrome or Edge | The web app; installable as an app |

There are no queue workers: the app does not queue jobs. Sessions, cache and the job tables use the database.

## 2. First deployment (checklist)

1. **Server:**
   - PHP 8.5 with the extensions `pdo_mysql`, `mbstring`, `intl`, `gd`, `bcmath`, `openssl`, `curl`, `zip`;
   - MySQL 8.4;
   - nginx or Apache;
   - a valid HTTPS certificate;
   - the clock synchronised (NTP).
2. **Database:**
   - an empty database `pili_pos` and its own user with rights on that database only;
   - a different database name and user from any other system on the server.
3. **Code:**
   - check out the approved commit (a tag such as `v1.0.0`);
   - `composer install --no-dev --optimize-autoloader`;
   - `npm ci && npm run build`.
4. **`.env`:** copy `.env.example` and set:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`;
   - `APP_TIMEZONE=Africa/Kigali`;
   - the DB settings;
   - `SESSION_SECURE_COOKIE=true`;
   - `SANCTUM_STATEFUL_DOMAINS=<the app host>`.

   Then run `php artisan key:generate`.
5. **Payments:**
   - leave `PAYMENTS_ALLOW_LIVE=false`, `MTN_MOMO_ENABLED=false` and `PESAPAL_ENABLED=false` until go-live approval;
   - then follow `PAYMENT_PROVIDERS.md` (sandbox first, then its go-live checklist);
   - secrets only in `.env`, never in the database or the repository.
6. **Install:**
   ```
   php artisan migrate --force
   php artisan storage:link
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
7. **Web server:**
   - document root `public/`;
   - only `storage/` and `bootstrap/cache/` writable by the web user;
   - deny access to `.env` and to hidden files.
8. **Cron:** `* * * * * cd /path/to/pili-pos && php artisan schedule:run >> /dev/null 2>&1`.
9. **Open the app:** the set-up screen appears once. Continue with `SETUP.md`.
10. **Checks:**
    - `php artisan about`;
    - `php artisan stock:check`;
    - a test print through the print station;
    - signing in from a venue tablet.

## 3. Backups

| What | How | When | Keep |
|---|---|---|---|
| **Database** | `mysqldump --single-transaction --routines --triggers pili_pos > pili_pos-YYYYMMDD-HHMM.sql.gz` (compressed) | Every night after the day close; before every update and every migration | 30 nightly, 12 monthly |
| **Uploaded logo and storage** | Copy `storage/app` | Weekly and before updates | 4 |
| **`.env`** | Copied to a safe, encrypted place (it holds secrets) | After every change | Current + previous |
| **Print station** | `config.json` and `data\` (including `offline.sqlite`) | Before replacing the venue PC or updating the agent | Current |

- **Store copies away from the server:** at least one copy off the server, encrypted.
- **Test restores:** restore a backup into a test database once a month. Then check that the restored database opens, the day-close figures of a closed day match, and `php artisan stock:check` passes.
- **Never edit the database by hand.** History is append-only and checked by the reports.

## 4. Updating (with rollback)

**Before:**
1. Announce a short pause, outside service hours.
2. Make sure every print station has synced (Sync issues: nothing waiting).
3. Take a backup.
4. `php artisan down --retry=60`

**Update:**
1. Check out the new approved tag.
2. `composer install --no-dev --optimize-autoloader`
3. `npm ci && npm run build`
4. `php artisan migrate --force`
5. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
6. `php artisan up`

**Check:**
- sign in;
- Home;
- a test order on a practice table, sent, billed and paid in cash, then voided or amended as needed;
- a test print;
- `php artisan stock:check`.

**Rollback**, if anything is wrong:
1. `php artisan down`
2. Check out the previous tag.
3. Restore the database backup taken just before the update. Restore it whole; do not run `migrate:rollback` on real data.
4. Rebuild the caches.
5. `php artisan up`

Any sales recorded after that backup are lost by a restore, which is why updates happen with the venue closed. If service already happened on the new version, do not restore: fix forward and contact support.

**Print station:**
- follow `VENUE_TEST_PACKAGE.md` §4 (stop, back up, replace the program files, verify);
- roll back the program files only, never `data\`.

## 5. Starting again (empty system)

Only for a venue that has **never** served real customers on this system, with the Owner's written approval:
1. back up;
2. `php artisan migrate:fresh --force`;
3. set up again (`SETUP.md`).

Once real service has started, data is never wiped.

## 6. Monitoring
- **Home** for a manager shows printers, the print station, payments waiting, mismatches, sync issues and stock alerts.
- **`storage/logs/laravel.log`:** look at errors daily during the pilot.
- **Disk space and the nightly backup:** check them weekly.
