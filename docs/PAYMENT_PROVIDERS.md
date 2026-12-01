# Electronic payments: MTN MoMo and Pesapal (phase 4b)

How PILI POS takes MoMo payments through **MTN MoMo (Collection, "Request to Pay")** and card payments through **Pesapal API 3.0**, how it verifies them, and how refunds and reconciliation work. Billing rules are in [BILLING.md](BILLING.md).

> **Verification status.** Only **automated tests** (HTTP fakes) and a **local end-to-end run** against a stand-in server that implements the endpoints below have been done. **No real MTN or Pesapal sandbox, and no production account, has been called yet**, because no credentials are available. See *Sandbox testing* and *Go-live checklist*.
>
> **Source of the API contracts.** The official developer portals could not be read from the build environment: developer.pesapal.com timed out, and the momodeveloper pages render client-side. The contracts below match the Pesapal API 3.0 and MTN MoMo Open API as published, cross-checked against two independent open-source Pesapal v3 clients and an open-source MTN MoMo client. They must be confirmed against the official documentation and the sandbox before go-live.

## How a payment works

1. **The cashier starts it.** They choose MoMo or Card on the bill.
   - MoMo needs the customer's MTN number.
   - Card needs a phone number or an email, because Pesapal requires one.
2. **The payment is recorded.** `PaymentService::record()` checks the bill, the balance, the cashier's open shift and the request's client UUID, then creates a **pending** payment. In the same database transaction, a `provider_transactions` row gets a fresh merchant reference (UUID v4).
3. **The request goes to the provider.**
   - **MTN:** `POST /collection/v1_0/requesttopay`. `X-Reference-Id` and `externalId` are our UUID. `X-Callback-Url` is a per-attempt signed URL. Amount, currency and the payer's MSISDN go in the body.
   - **Pesapal:** `POST /api/Transactions/SubmitOrderRequest` with `id` (our reference), `currency`, `amount`, `notification_id` (the registered IPN) and `callback_url` (the customer return page). It answers with `order_tracking_id` and `redirect_url`.
4. **The cashier screen shows "waiting".** For a card, it shows the Pesapal page as a QR code and a link, to scan or open. *Accepted by the provider never means paid.*
5. **The provider's answer is verified.** The payment is confirmed (receipt printed, bill settled) or failed only after a **status query** — MTN `GET /collection/v1_0/requesttopay/{X-Reference-Id}`, Pesapal `GET /api/Transactions/GetTransactionStatus?orderTrackingId=` — whose answer matches the attempt:
   - the reference (MTN `externalId` / Pesapal `merchant_reference`);
   - the exact amount;
   - the currency;
   - a provider transaction id (MTN `financialTransactionId` / Pesapal `confirmation_code`) that has not settled any other payment.

### What triggers a status query

Every one of these only *triggers* a status query. None of them is trusted on its own.

| Trigger | Endpoint |
|---|---|
| MTN callback (PUT/POST to the signed URL; MTN may send it only once) | `/api/providers/mtn-momo/callback/{reference}/{signature}` |
| Pesapal IPN (registered as POST; GET also accepted) | `/api/providers/pesapal/ipn`. The answer is `{orderNotificationType, orderTrackingId, orderMerchantReference, status: 200}`. |
| Customer's browser back from Pesapal | `/payments/return/pesapal`: a neutral "being verified" page with no order details |
| Cashier's **Check now** | `POST /api/payments/{id}/check` (at most once every 5 s) |
| Scheduled reconciliation | `php artisan payments:reconcile`, every minute (see below) |

## Payment states

`payments.status` is the money authority, and `PaymentService` is the only code that changes it.

```
pending ──(verified SUCCESSFUL / COMPLETED, matching)──▶ confirmed   (final)
pending ──(verified FAILED, or provider refused, or never received)──▶ failed (final)
pending ──(cashier/manager cancels after a live status check)──▶ cancelled (final)
pending ──(15 minutes, manual MoMo/card only)──▶ expired ──(confirm by hand)──▶ confirmed
```

- **Provider-managed payments never expire on the timer.** They keep their amount reserved, and keep blocking the day close, until the provider answers.
- **Nobody can confirm or fail them by hand.** The API answers 409 `provider_managed`.
- **Cancelling asks the provider first.** If the customer already paid, the payment is confirmed instead and the cancel is refused (409 `payment_already_received`). Pesapal orders also get `CancelOrder` (best effort). MTN has no cancel operation, so approving later on the phone stays possible: that becomes a `late_success` incident, never a silent payment.

`provider_transactions.state` mirrors the provider:

- **States:** `created → pending → successful | failed | reversed`. `error` means the provider did not answer; it is checked again. `mismatch` means the answer did not match the attempt, and a person decides.
- **Settled states are final.** A later contradicting or out-of-order answer opens a `status_conflict` incident and never flips the state. The only exception is `successful → reversed`.

## Callbacks, polling and concurrency

- **Polling:** `payments:reconcile` runs every minute (`routes/console.php`, `withoutOverlapping`, `onOneServer`).
  - It checks unsettled attempts on a back-off of 20 s, 40 s, 60 s, 2 min, 5 min, then every 10 min.
  - It also watches cancelled/failed attempts for 24 hours, to catch a late success.
  - It checks requested refunds.
  - **Production needs the Laravel scheduler running:** `* * * * * php artisan schedule:run`.
- **One worker per attempt:** a worker *claims* an attempt with a conditional update before querying it, so two workers never query the same attempt at once.
- **Applying an answer:**
  - It takes row locks in the usual order (order → bill → payment → provider transaction) and re-reads the state.
  - A duplicate answer is therefore a no-op: one confirmation, one receipt.
  - The live run had 4 callbacks and 5 workers racing on one payment: 1 confirmation and 1 receipt.
- **Database guarantees:**
  - one provider transaction per payment;
  - unique merchant reference;
  - unique provider reference per provider;
  - unique provider transaction id per provider;
  - unique `(method, provider_reference)` on payments, so a provider transaction can never settle two payments.
- **Not found:** an MTN request that MTN never received (e.g. a timeout before it arrived) is reported "not found". After 10 minutes it is failed, since nobody can pay it. A Pesapal submission that timed out never gave the customer a payment page, so it is also failed.
- **A slow request is never re-sent.** A retried cashier request with the same client UUID returns the same payment. MTN treats a repeated `X-Reference-Id` as a duplicate (409).

## Refunds

**An internal reversal is not a provider refund.**

- The **reversal** (`PaymentService::reverse`) is the accounting fact. It takes money back off a payment on the bill and is never undone.
- The **refund** is whether that money actually reached the customer. `payment_reversals.refund_status` records it:

| refund_status | Meaning |
|---|---|
| `cash_returned` | Cash handed back from a drawer. |
| `refund_due` | Owed to the customer; nothing sent to the provider yet. |
| `refund_requested` | The provider **accepted a request**. **Not refunded yet.** |
| `refund_failed` | The provider refused it. Still owed; settled by hand. |
| `refunded` | The money reached the customer. Either the provider's status showed it (`refund_source = provider`), or staff made or checked it in the provider's portal and entered its reference (`manual`). |

The day close counts `refund_due + refund_requested + refund_failed` as **still owed**, with the requested part shown separately. Nothing is counted as refunded before it is.

### Pesapal (automatic, within Pesapal's rules)

`POST /api/Transactions/RefundRequest {confirmation_code, amount, username, remarks}`. The rules are enforced before anything is sent:

- only a completed (verified) payment;
- at most the amount collected;
- **card payments: partial or full; mobile money through Pesapal: full only** (unknown method names are treated as mobile money);
- **one refund request per payment**, enforced in the database. A second reversal on the same payment is refunded by hand;
- Pesapal requires **merchant approval**, so an accepted request stays `refund_requested`.

**Completion:**

- **Full refunds:** completion is read from GetTransactionStatus (status `REVERSED`).
- **Partial refunds:** they cannot be recognised there, so staff record them once done.
- **A request that got no answer** is never sent again (one request only). It opens a `refund_unverified` incident: check the Pesapal portal first.

### MTN MoMo (manual)

MTN refunds use a separate MTN product, with its own subscription and permissions, and its contract could not be confirmed for MTN Rwanda. Automatic MTN refunds are therefore **not implemented**. MoMo reversals stay `refund_due` until staff make the refund in the MTN merchant portal and record its reference. The capability layer (`PaymentProvider::refundBlocker/refund`) is where an MTN refund would plug in once the merchant account has the product and the contract is confirmed.

## Reconciliation incidents

When a provider reports something that does not fit, the evidence is kept and an **incident** opens. It is raised once per attempt and kind, and nothing is forced. Incidents appear in **Electronic payments → Incidents**; resolving one needs `payments.confirm`, a resolution and a note, and is audited.

| Kind | What happened |
|---|---|
| `amount_mismatch`, `currency_mismatch`, `reference_mismatch` | The provider's success does not match the attempt. The payment stays pending. |
| `duplicate_reference` | The provider transaction already settled another payment. It is not counted again. |
| `late_success` | Paid after we failed or cancelled the request. Refund the customer, or record what was done. |
| `late_success_no_room` | Paid, but the bill was already settled: the customer paid twice. |
| `status_conflict` | The provider changed a settled answer. Nothing changed. |
| `provider_reversed` | A confirmed payment was reversed at the provider without a refund request. |
| `stuck_pending` | Still pending after `PAYMENTS_STUCK_AFTER_MINUTES` (30). |
| `refund_unverified` | A refund request got no answer. |

## Configuration (`config/payments.php`, from the environment only)

| Variable | Meaning |
|---|---|
| `PAYMENTS_ALLOW_LIVE` | Must be `true`, **and** `APP_ENV=production`, before any production endpoint is called. Otherwise production is refused before a request is made. |
| `MTN_MOMO_ENABLED`, `MTN_MOMO_ENVIRONMENT` (`sandbox`/`production`) | Switch and environment. |
| `MTN_MOMO_COLLECTION_SUBSCRIPTION_KEY`, `MTN_MOMO_API_USER`, `MTN_MOMO_API_KEY` | Collection product credentials. |
| `MTN_MOMO_TARGET_ENVIRONMENT` | `sandbox`, or the market code MTN gives at go-live (e.g. `mtnrwanda`). |
| `MTN_MOMO_CURRENCY` | `RWF` in production. **The MTN sandbox only accepts `EUR`**: set it explicitly for sandbox tests. Amounts are never converted. |
| `MTN_MOMO_PRODUCTION_URL` | The production host MTN Rwanda gives at go-live. There is deliberately no default. |
| `MTN_MOMO_CALLBACK_HOST` | Public HTTPS base for callbacks (whitelisted with MTN in production). |
| `PESAPAL_ENABLED`, `PESAPAL_ENVIRONMENT` | Switch and environment (`https://cybqa.pesapal.com/pesapalv3` / `https://pay.pesapal.com/v3`). |
| `PESAPAL_CONSUMER_KEY`, `PESAPAL_CONSUMER_SECRET` | API 3.0 keys. |
| `PESAPAL_IPN_ID` | From `php artisan payments:pesapal-register-ipn`, which reuses an existing registration for the same URL. |
| `PESAPAL_PUBLIC_URL` | Public HTTPS base for the IPN and the customer return page. |
| `PESAPAL_REFUND_USERNAME` | The Pesapal account username sent with refund requests. |

- **When a provider is not configured** (or is disabled), its method falls back to the phase 4 flow: pending, then confirmed by hand by someone with `payments.confirm`.
- **Secrets:** credentials never reach the frontend. Tokens are cached in the cache store only, never in the database, logs or audit.
- **Logs:** they record the provider, the call and the HTTP status, never request bodies, keys or tokens.

## Sandbox testing (once credentials exist)

**MTN (sandbox portal):**

1. Subscribe to *Collection*. Create the API user (`POST /v1_0/apiuser` with an `X-Reference-Id`) and its key (`POST /v1_0/apiuser/{id}/apikey`).
2. Set `MTN_MOMO_*` with `MTN_MOMO_CURRENCY=EUR` and `MTN_MOMO_TARGET_ENVIRONMENT=sandbox`.
3. Expose the app over HTTPS (e.g. a tunnel) and set `MTN_MOMO_CALLBACK_HOST`.
4. Take a MoMo payment with an MTN sandbox test number.
5. Check that the callback and `payments:reconcile` settle it, and try the failed and pending test numbers.

**Pesapal (sandbox merchant):**

1. Set `PESAPAL_CONSUMER_KEY/SECRET` and `PESAPAL_PUBLIC_URL` (HTTPS).
2. Run `php artisan payments:pesapal-register-ipn` and put the printed `PESAPAL_IPN_ID` in `.env`.
3. Take a card payment and pay on the sandbox page with a test card.
4. Check the IPN, the status, and a refund request (subject to sandbox support).

**Record the results** in this file. Nothing here may be marked "sandbox verified" before that.

## Go-live checklist (needs the business)

1. **MTN MoMo Rwanda:**
   - a merchant account with the **Collection** product live;
   - production subscription key, API user and key;
   - the production host and target environment;
   - the callback host whitelisted;
   - a decision on MTN refunds (Disbursement/refund product), which stay manual until then.
2. **Pesapal:**
   - a live merchant account that accepts **RWF** for cards (and mobile money if wanted);
   - live consumer key and secret;
   - the IPN registered against the production URL;
   - the refund user and the merchant-approval process agreed.
3. **Deployment:**
   - HTTPS;
   - `APP_ENV=production`, `PAYMENTS_ALLOW_LIVE=true`;
   - the scheduler cron running;
   - the queue/cache stores configured.
4. **First live check:** one small live payment and one refund per provider, agreed with the Owner, then reconciled in the day close.

## Troubleshooting

- **"Provider not answering" on a payment:** it keeps being checked. Nothing is lost, and the payment stays pending; do not take a second electronic payment for the same amount. If the customer already approved, use *Check now*.
- **A payment stuck pending:** a `stuck_pending` incident opens. Ask the customer, check the merchant portal, then cancel the request. The provider is asked first.
- **Customer paid twice / paid after cancel:** see the incident, refund through the provider or the portal, then resolve with a note.
- **Pesapal IPN never arrives:**
  - check `PESAPAL_IPN_ID` matches the registered URL (`payments:pesapal-register-ipn` lists it);
  - check the URL is public HTTPS;
  - polling still settles payments without the IPN.
- **Token errors:** a 401 from the provider clears the cached token; the next call fetches a new one.
