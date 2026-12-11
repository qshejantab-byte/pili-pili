# Go-live readiness

> Go-live, production deployment and live payments need the Owner's **separate written approval**. This list shows when the system is ready to ask for it.

Status as of 2026-12-07 (end of development, before venue acceptance). Passing automated tests does **not** make the system ready for production: sections 2 to 5 decide that. ✅ = done and verified, ⏳ = to do before go-live, ❗ = blocker.

## 1. Software
| Item | Status |
|---|---|
| The planned scope and the owner feedback round of 2026-12-07 built and tested automatically (backend, agent, frontend) | ✅ |
| End-to-end runs with the real agent processes, simulated printers and browsers | ✅ |
| Reports reconcile with the day close (tests) | ✅ |
| English and French | ✅ |
| Layouts at 1440, 1024, 768, 430 and 390 px in a desktop browser (not on real devices) | ✅ |
| Screens evaluated with restaurant staff (`USABILITY_REVIEW.md`) | ⏳ |
| Security checks: permissions on the server; no plaintext PINs or secrets in code; audits clean | ✅ |

## 2. Hardware and network (never verified by the development team)
| Item | Status |
|---|---|
| Each **physical printer** model: paper width, cut, accents, paper-out reporting, power loss (`PRINT_AGENT.md` §7) | ❗ not yet tested on real printers |
| **Venue tablets and phones:** speed, screen sizes, installing the app | ⏳ |
| **Venue Wi-Fi coverage** at every table and in the kitchen | ⏳ |
| **Real internet outage** drill with the print station (`OFFLINE_OPERATION.md` §4 step 8), if offline service is wanted | ⏳ |
| **HTTPS certificate** for the print station (offline service only) | ⏳ |

## 3. Payments
| Item | Status |
|---|---|
| MTN MoMo and Pesapal **sandbox** credentials and tests (`PAYMENT_PROVIDERS.md`) | ⏳ |
| Provider **go-live** (production credentials, callback URLs, IPN registration) | ❗ needs the business and approval |
| Until then: cash, plus card/MoMo confirmed manually by a manager | ✅ available |

## 4. Hosting and operations
| Item | Status |
|---|---|
| Production server chosen and prepared (`DEPLOYMENT.md` §2) | ❗ not chosen (out of development scope) |
| Nightly backups and a tested restore | ⏳ |
| Scheduler cron running | ⏳ |
| Who to call: installer and support contacts written at the till | ⏳ |

## 5. Venue and people
| Item | Status |
|---|---|
| Venue set-up with confirmed data (`SETUP.md`) | ⏳ |
| Staff trained and signed (`TRAINING_CHECKLIST.md`) | ⏳ |
| Rehearsal service and day close | ⏳ |
| Pilot accepted (`PILOT_ACCEPTANCE.md`) | ⏳ |

## 6. Known limits to accept or plan around
- Moving an order works only to a **free** table; orders are never merged (owner decision).
- Stock never blocks a sale; low stock is only an alert.
- Offline service needs the venue PC, the Wi-Fi and the printers to be working. If one of them is down, use paper.
- Offline: no MoMo/card, voids of items already on a bill, discounts, splits, refunds, corrections of paid bills, opening or closing a shift, day close or back office (products, prices, stock entries, users, reports).
- Reports print from the browser (A4 / PDF); there is no scheduled e-mail of reports.
- The print station PC holds PIN hashes for offline sign-in: protect it (BitLocker, locked room).

## Go / no-go
Ready to ask for go-live approval when **sections 2 to 5 are all ✅** and the pilot is accepted.

**Owner decision:** ☐ Go on ________  ☐ Not yet  **Signature:** ____________
