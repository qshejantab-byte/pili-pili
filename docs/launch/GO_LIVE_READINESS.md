# Go-live readiness

> Go-live, production deployment and live payments need the Owner's **separate written approval**. This list shows when the system is ready to ask for it.

Status as of the end of Phase 9 (development). ✅ = done and verified, ⏳ = to do before go-live, ❗ = blocker.

## 1. Software
| Item | Status |
|---|---|
| All phases 0–9 built and tested automatically (backend, agent, frontend) | ✅ |
| End-to-end runs with the real agent processes, simulated printers and browsers | ✅ |
| Reports reconcile with the day close (tests) | ✅ |
| English and French | ✅ |
| Layouts at 1440, 1024, 768, 430 and 390 px | ✅ |
| Security checks: permissions on the server; no plaintext PINs or secrets in code; audits clean | ✅ |

## 2. Hardware and network (never verified by the development team)
| Item | Status |
|---|---|
| Each **physical printer** model: paper width, cut, accents, paper-out reporting, power loss (`PRINT_AGENT.md` §7) | ❗ not yet tested on real printers |
| **Venue tablets and phones:** speed, screen sizes, installing the app | ⏳ |
| **Venue Wi-Fi coverage** at every table and in the kitchen | ⏳ |
| **Real internet outage** drill with the venue agent (`OFFLINE_OPERATION.md` §4 step 8), if offline service is wanted | ⏳ |
| **HTTPS certificate** for the venue agent (offline service only) | ⏳ |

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
- Moving an order to another table is not available (the `orders.transfer` permission has no screen yet). Keep the order on its first table.
- Stock never blocks a sale; low stock is only an alert.
- Offline: no MoMo/card, voids of sent items, discounts, splits or refunds; stock entries wait for the internet.
- Reports print from the browser (A4 / PDF); there is no scheduled e-mail of reports.
- The venue agent PC holds PIN hashes for offline sign-in: protect it (BitLocker, locked room).

## Go / no-go
Ready to ask for go-live approval when **sections 2 to 5 are all ✅** and the pilot is accepted.

**Owner decision:** ☐ Go on ________  ☐ Not yet  **Signature:** ____________
