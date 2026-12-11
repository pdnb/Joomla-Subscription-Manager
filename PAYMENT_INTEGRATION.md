# Payment Integration (v1.7.0)

JSM takes payments through independent Joomla plugins in the `jsmpayment` group. The component never trusts
the browser about money: amounts come from the order, and a payment becomes *succeeded* only after a payment
officer checks the money arrived (manual methods) or after JSM asks the provider server-to-server and the
answer matches the payment exactly (provider methods).

| Plugin | Method | Confirmation | Refunds | Webhooks |
|---|---|---|---|---|
| `plg_jsmpayment_bank` | Bank transfer + slip upload | Payment officer | Recorded by an administrator | — |
| `plg_jsmpayment_promptpay` | PromptPay QR (EMVCo) + slip upload | Payment officer (manual verification mode) | Recorded by an administrator | — |
| `plg_jsmpayment_gateway` | Hosted checkout (Stripe Checkout adapter) | Provider, verified by API | Through the provider API | Signed |
| `plg_jsmpayment_twoctwop` | 2C2P hosted payment page (cards, QR, mobile banking, installments) | Provider, verified by Payment Inquiry API | Made in the 2C2P portal, recorded in JSM | Signed (JWT) |

Bank transfer and PromptPay renew through JSM's **manual renewal** workflow: a renewal order is issued before
the period ends and the member pays it like any other order. From 1.5.0 the payment gateway can also renew
**automatically** by charging a payment method the member saved at checkout (see *Automatic renewal* below).
JSM never receives, stores or forwards card data. Payers enter card details on the provider's hosted page.

## After installing

1. Configure each plugin under **System → Plugins → (type: jsmpayment)**. Credentials are stored only in the
   plugin parameters and are never shown on JSM screens.
2. Open **Components → JSM → Payment Methods**. Rename and order methods, then **Publish** them. A method can
   only be published while its plugin is enabled and fully configured. The page also shows each plugin's
   configuration problems and the webhook URL.
3. Grant **Approve Payments** (`jsm.payment.approve`) to your payment officers and **Record Refunds**
   (`jsm.payment.refund`) to whoever handles refunds (**Options → Permissions**).
4. Check **Options → Private Storage Path**. It defaults to a `jsm_private` folder next to (not inside) the
   Joomla root. JSM refuses a path inside the web root and writes deny-all `.htaccess`, `web.config` and
   `index.html` files there as a second line of defence. Make sure no other virtual host serves that
   folder.
5. Run billing maintenance regularly (**Subscriptions → Run Maintenance**; a scheduled task follows in
   Phase 6). It closes payments whose window has passed, and for provider payments it first asks the
   provider. Webhooks and the return page confirm provider payments without waiting for it.

## Payment lifecycle

```
pending ──slip──▶ pending_verification ──approve──▶ succeeded ──refund──▶ partially_refunded / refunded
   │                       └──reject──▶ rejected
   ├──provider verified paid──▶ succeeded
   └──cancel / expire / provider failure──▶ cancelled / expired / failed
```

* A member starts a payment from their pending order (**Choose how to pay**). The payment row is created
  with the order total and currency; nothing else is read from the request except the method name.
* Only one payment per order is open at a time. Choosing the same manual method again reopens the same
  payment. Choosing another manual method cancels the open one. A slip under review, or an open hosted
  checkout that the provider still reports as unpaid, blocks a second payment.
* The method sets the payment window (transfer hours, QR minutes, checkout lifetime). It never extends past
  the order's own expiry.
* Manual payments accept a slip for 24 hours after their window, so a transfer made just in time is not
  lost. A payment with a slip under review never expires, and its order is kept open.
* Approving a payment, or a provider confirmation, calls `OrderFulfilmentService::onPaymentSucceeded()` in
  the same database transaction, so the payment status and the subscription activation commit together.
  If the order was already paid or closed by then, the payment stays *succeeded* (the money did arrive),
  nothing is activated, and the case is audited for a refund.

## Bank transfer

Settings: bank name, branch (optional), account name, account number, payer instructions, transfer window
in hours (default 48, 1–720), and accepted currencies (empty = any).

The payer sees the account details, the exact amount and the **payment reference** (the payment number) to
put in the transfer note. They then upload a slip: JPEG, PNG or PDF up to the configured size (default
5120 KB). JSM checks the real file type (finfo plus image decoding, or a `%PDF-` header), stores the file
under a random name in private storage, and records its SHA-256. If the same file was already uploaded for
another payment, the officer sees a warning.

The payment officer opens **Payments → payment** and views the slip. Slips are streamed only to users with
*Approve Payments*, with `X-Content-Type-Options: nosniff`, a sandbox CSP and `no-store`, and every view is
audited. The officer then checks the bank statement and either:

* **Approves**, entering the amount actually received. It must equal the amount due exactly, otherwise
  approval is refused. An optional note is stored.
* **Rejects** with a reason (required), which is shown to the payer. The order stays payable.

## PromptPay

Settings: proxy type (mobile number, national ID / tax ID, or e-wallet ID), proxy ID, account name, and QR
lifetime in minutes (default 30, 5–1440). Only THB is accepted.

JSM builds the EMVCo merchant-presented QR payload on the server: tag 29 with application ID
`A000000677010111`, country `TH`, currency `764`, the amount in tag 54 and a CRC-16/CCITT-FALSE checksum.
It is unit-tested against the published vectors of the reference implementation
(github.com/dtinth/promptpay-qr). The browser only draws the payload with Joomla's bundled `qrcode` asset.

**Verification mode: manual.** A PromptPay QR is not a confirmation. The PromptPay network gives the
receiver no public notification API, and bank-specific payment-notification APIs need a merchant agreement
with that bank, so JSM does not claim to verify PromptPay payments automatically. The payer uploads the slip
and a payment officer approves it exactly as for a bank transfer. For automatic PromptPay confirmation, use
the payment gateway plugin with a provider that offers PromptPay (Stripe Checkout supports `promptpay` for
THB).

## Payment gateway (Stripe Checkout adapter)

The gateway plugin is provider-independent: `GatewayFactory` builds the adapter named by the **Provider**
setting, and an unknown provider yields an adapter that reports itself unconfigured. The adapter shipped is
**Stripe Checkout**, implemented from Stripe's API reference over plain HTTPS. No Stripe SDK is bundled.

### External setup in the Stripe Dashboard

1. **API key.** Create a restricted key (`rk_…`) with write access to Checkout Sessions and Refunds (and to
   PaymentIntents when you save payment methods for automatic renewal), or use the secret key (`sk_…`). Test mode needs a `*_test_*` key and live mode a `*_live_*` key; JSM refuses a
   key that does not match the selected mode.
2. **Webhook endpoint.** Add an endpoint with the URL shown on *Payment Methods*:
   `https://<your-site>/index.php?option=com_jsm&task=webhook.receive&provider=gateway`.
   Select these events:
   `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
   `checkout.session.async_payment_failed`, `checkout.session.expired`, `refund.updated`, `refund.failed`,
   and for automatic renewal also `payment_intent.succeeded`, `payment_intent.payment_failed`,
   `payment_intent.processing`, `payment_intent.canceled`.
   Copy the endpoint's signing secret (`whsec_…`) into the plugin.
3. **Payment methods.** Enable them in the Dashboard. Optionally restrict them in the plugin
   (*Allowed payment method types*, e.g. `card,promptpay`), which is sent as `allowed_payment_method_types`.
4. **Currencies.** List the ISO codes your account accepts. Only two-decimal currencies are offered, because
   JSM stores amounts with two decimals (`THB, USD, EUR, GBP, SGD, AUD, CAD, NZD, HKD, MYR, CHF, DKK, NOK,
   SEK`).
5. Use **Mode: Test** with test keys first. Switch the key, the webhook secret and the mode together.

### What happens

* **Create.** `POST /v1/checkout/sessions` with `mode=payment`, one `price_data` line (currency and
  `unit_amount` in minor units, taken from the payment), `client_reference_id` = payment number, metadata
  with the payment and order numbers, `expires_at` (the session lifetime, 30 min–24 h, never past the order),
  success and cancel URLs, an optional `customer_email`, and an `Idempotency-Key` header. The payer is
  redirected to the session URL.
* **Return.** The success URL is JSM's *Payment result* page. It proves nothing by itself: the page asks
  Stripe for the session (`GET /v1/checkout/sessions/{id}`) and shows the stored status.
* **Verify.** The payment is marked paid only when `payment_status` is `paid` **and** the session id, the
  `client_reference_id`, the amount (`amount_total`) and the currency all equal the stored payment, and
  `livemode` matches the configured mode. Any difference is audited (`payment.verification_mismatch`) and
  changes nothing. `status=expired` closes the payment. If money arrives for a payment JSM already closed,
  it is recorded as an *unapplied* charge and audited for refund (`payment.late_success`).
* **Webhook.** See *Webhook security* below. A payment event never carries the decision: it only triggers
  the same server-side verification, so a forged or replayed event can't mark anything paid.
* **Refund.** `POST /v1/refunds` with the PaymentIntent, the amount in minor units, `reason=requested_by_customer`,
  metadata and an `Idempotency-Key` header. The refund stays *pending* until Stripe reports it succeeded,
  either in the API response or later through `refund.updated`.

### Automatic renewal (saved payment methods)

Turn on **Save payment methods for automatic renewal** in the plugin (off by default). Then:

* **Checkout.** Only for an order whose subscription has auto-renew on, the session is created with
  `payment_intent_data[setup_future_usage]=off_session` and `customer_creation=always`, so Stripe keeps the
  card for later charges and shows the payer the matching notice. Other orders are unchanged.
* **Saving.** When the payment is verified as paid, JSM reads the session with `expand[]=payment_intent` and
  stores `customer|payment_method` ids (`cus_…|pm_…`) on the subscription. Nothing else about the card is
  stored. The reference is deleted when auto-renew is turned off or stops.
* **Charging.** Ahead of the end date the *Process automatic renewal charges* scheduled task creates a renewal
  order and a payment, then calls `POST /v1/payment_intents` with the amount, currency, customer,
  payment_method, `off_session=true`, `confirm=true`, metadata (payment and order numbers) and an
  `Idempotency-Key` of `jsm-renew-<subscription>-<period end>-<attempt>`. A `succeeded` answer is verified like
  any provider payment and renews the subscription; `processing` is checked again by later runs and by the
  `payment_intent.*` webhooks.
* **Declines.** A `card_error` is a decline. Codes that can't succeed later (`expired_card`, `lost_card`,
  `stolen_card`, `incorrect_number`, `fraudulent`, …) and `authentication_required` (the bank wants the
  member present, e.g. 3-D Secure) stop automatic renewal at once; other declines are retried on the
  *Automatic charge retry schedule*. Any other error (network, rate limit, Stripe outage) has an unknown
  outcome: the call is repeated with the same idempotency key for up to 20 hours, after which it counts as a
  failed attempt.
* **Unanswered charges.** Stripe keeps idempotency keys for at least 24 hours, so repeating the call within 20
  hours returns the original result instead of charging again. A `payment_intent.*` webhook can also settle
  the charge meanwhile: it carries the payment number in the intent's metadata, which JSM uses to link the
  intent to its automatic payment that has no reference yet (audited as `payment.reference_linked`) before
  verifying it with Stripe as usual.
* **Residual risk.** If Stripe accepted a charge but neither the API answer nor a webhook reached JSM within
  those 20 hours, the attempt is counted as failed and the member may pay the renewal order another way. When
  the charge's webhook arrives later (Stripe retries deliveries for days), it is linked as above and recorded
  as an *unapplied* charge audited for refund (`payment.late_success`); the closed payment is not reopened.
  Watch *Webhook Events* for failed deliveries and *Automation → Automatic charge attempts* for *Needs review*.

Members who pay by bank transfer, PromptPay or 2C2P, or who turn auto-renew off, always renew manually.

## 2C2P

`plg_jsmpayment_twoctwop` (added in 1.7.0) sends the payer to 2C2P's hosted payment page through the PGW
Redirect API. 2C2P shows the cards, QR, mobile banking and installment channels enabled on your merchant
account. It is a separate plugin, so it can be offered alongside Stripe. It is implemented from
developer.2c2p.com over plain HTTPS, and no 2C2P SDK is bundled. It handles one-time payments only: members
renew by paying the renewal order again.

### Setup

1. In the **2C2P merchant portal**, copy the **Merchant ID** and **Secret key** into the plugin
   (**System → Plugins → JSM Payment - 2C2P**). Sandbox and production have different credentials. Set
   **Mode** to match the credentials.
2. **Backend notification URL.** JSM sends it with every payment, so nothing has to be entered in the portal.
   If your account requires it, use the URL shown on *Payment Methods*:
   `https://<your-site>/index.php?option=com_jsm&task=webhook.receive&provider=twoctwop`. The site must be
   reachable by 2C2P over HTTPS.
3. **Currencies.** List the ISO codes your account accepts (default `THB`). Only two-decimal currencies are
   offered (`THB, USD, EUR, GBP, SGD, MYR, PHP, HKD, AUD, NZD, CAD, CHF, CNY`).
4. Optionally restrict **Payment channels** (2C2P channel codes such as `CC,QR`; empty means every channel
   on the account) and choose the **Payment page language**.
5. Publish the method under *Payment Methods*. Try a small amount first.

### What happens

* **Create.** `POST /payment/4.3/paymentToken` (or `4.5`) with a JWT signed with HMAC-SHA256 using the secret
  key. It carries:
  * `merchantID`;
  * `invoiceNo`, derived from the payment number: `JSM-P261211-AB12CD34` becomes `P261211AB12CD34`, because
    2C2P accepts only letters and digits, and at most 20 characters for QR;
  * `description`, and `amount` and `currencyCode` taken from the payment;
  * `frontendReturnUrl` and `backendReturnUrl`;
  * the payment and order numbers in `userDefined1` and `userDefined2`.

  The answer must be signed and have `respCode` `0000`. The payer is redirected to `webPaymentUrl`.
  `paymentExpiry` is not sent, because the 2C2P docs give no timezone for it. 2C2P's default window of
  20 minutes applies, and JSM uses the same window.
* **Return.** 2C2P sends the payer back with a cross-site form POST. That request carries no session cookie,
  so it goes to a public *return bounce* (`task=return.receive`). The bounce reads only the payment number
  from the query string, ignores the posted `paymentResponse`, changes nothing, and redirects to *Payment
  result*. The result page asks 2C2P for the status.
* **Verify.** `POST /payment/4.3/paymentInquiry` with `merchantID` and `invoiceNo`. The answer is signed, and
  its merchant ID, invoice number, amount and currency must equal the stored payment. Any difference is
  audited (`payment.verification_mismatch`) and changes nothing.
* **Notification.** 2C2P POSTs `{"payload": "<JWT>"}` to the backend URL. JSM verifies the signature and the
  merchant ID, then runs the same inquiry. The notification's own data is never applied. Its event id is a
  hash of invoice number, response code and transaction reference, so 2C2P's retries are processed once.

How each `respCode` is handled:

| `respCode` | JSM outcome |
|---|---|
| `0000` | Paid (after the checks above) |
| `0001`, `2001`, `0004`, `1001` (pending or in progress) | Pending. *Continue payment* returns to the same 2C2P page. |
| `0003`, `4080` (cancelled, browser closed) | Failed |
| `5009` (expired) | Expired |
| `2002` (not found yet), declines (`4xxx`, `2003`, `9035`) and other codes | Pending until the 20-minute window plus 15 minutes of grace has passed, then Expired (`2002`) or Failed |
| `0999` (system error), HTTP errors, unsigned answers | No change. The check is retried later. |

A decline is not final while the 2C2P page is still open, because the payer can try another card or channel
there. Closing the payment at the first decline would turn a later success into a *late success* needing a
refund.

### Refunds

2C2P refunds go through a separate Payment Maintenance API that needs certificates, and JSM does not call it.
Refund the payer in the **2C2P merchant portal**, then record the refund in JSM (**Payments → payment →
Record refund**) with the portal's refund reference. The reference is required.

## Webhook security

The controls below describe Stripe. 2C2P notifications are a JWT signed with HMAC-SHA256 using the merchant
secret. Only `HS256` is accepted and the signature is compared in constant time. The merchant ID must match
the configured one. 2C2P sends no timestamp or event id, so a replayed notification only re-runs the inquiry
and cannot change anything.

| Control | Implementation |
|---|---|
| Signature | `Stripe-Signature: t=…,v1=…`. HMAC-SHA256 of `t + "." + raw body` with the endpoint secret, compared in constant time against every `v1` (secret rolling). `v0` is ignored. |
| Timestamp | Refused if more than 300 seconds from the server clock. A zero tolerance is never used. |
| Mode | An event whose `livemode` differs from the configured mode is rejected. |
| Replay protection | Timestamp tolerance, plus `UNIQUE (provider, event_id)` on `#__jsm_webhook_events`. |
| Idempotency | A repeated event answers `200 duplicate` and only increments `attempts`. Charges are unique per provider reference. Fulfilment is idempotent (`UNIQUE (payment_id, action)`). Refunds settle only while pending. Every provider POST carries an idempotency key. |
| Amount and currency | Re-read from the provider and compared with the stored payment or refund. |
| Provider reference | The session id, PaymentIntent and refund id are stored. Lookups are by provider *and* reference. |
| Logging | Every delivery is logged. Rejected deliveries are stored without payload or headers (only a body hash as the id). Accepted ones keep the payload and a few diagnostic headers, never the signature. |
| Failure handling | A provider or network failure answers 500 so the provider retries; the next delivery is processed. Unknown references are logged as *ignored*. |
| Exposure | The endpoint accepts POST only, at most 256 KB, and answers a minimal JSON status. The only other JSM task reachable without login is the return bounce, which writes nothing and only redirects. |

## Refunds

**Payments → payment → Refund** (needs *Record Refunds*). A reason is required and the amount may not
exceed the payment minus refunds already made or pending.

* **Provider payments:** JSM asks the provider. The refund transaction stays *pending* until confirmed;
  while pending, its amount is reserved. A failed refund releases the amount and keeps the provider's
  reason.
* **Manual payments:** record a refund you have already made outside JSM (e.g. a bank transfer back), with
  its external reference. It is stored as succeeded at once.
* **Providers without a refund API (2C2P):** refund in the provider's merchant portal, then record it in the
  same way. The provider's refund reference is required.

Refunds update `refunded_amount` and move the payment to *partially refunded* or *refunded*. A refund does
not end the subscription; cancel it separately if access should end. Every request, result and mismatch is
audited.

## Adding a provider

Create a plugin in the `jsmpayment` group that subscribes to `onJsmPaymentGateways` and adds an object
implementing `PaymentGatewayInterface` (see API_DOCUMENTATION.md). To offer automatic renewal, implement
`RecurringGatewayInterface` as well and report `recurring` in `GatewayCapabilities` only when it is configured. Follow the provider's official
documentation for endpoints and signatures. If the provider cannot confirm payments, report
`manualVerification` in `GatewayCapabilities` and return `VerificationResult::manual()`. Add a row to
`#__jsm_payment_methods` with the plugin's element name.

Two more `GatewayCapabilities` and `PaymentContext` fields exist for providers like 2C2P:

* **`postReturn: true`.** Set it when the provider returns the payer with a cross-site POST. JSM then hands
  the provider the public return bounce as its return URL.
* **`PaymentContext::$redirectUrl` and `$expiresAt`.** They carry the stored checkout URL and payment window.
  A provider whose status check returns no URL can still offer *Continue payment* and decide expiry itself.

`plg_jsmpayment_twoctwop` is a complete example of a separate provider plugin.
