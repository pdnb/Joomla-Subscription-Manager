# API Documentation (v1.4.0)

JSM has no public REST API. Its integration points are the payment webhook endpoint, the payment return
page, a plugin event for payment gateways, and the PHP services inside the component.

## HTTP: payment webhook

```
POST /index.php?option=com_jsm&task=webhook.receive&provider=<plugin element>
```

No login and no form token: authenticity comes from the provider's signature over the raw body, checked by
the gateway before anything is stored or changed. The response is `application/json`, `Cache-Control:
no-store`, with a body of `{"status": "<message>"}`.

| Status | Message | Meaning |
|---|---|---|
| 200 | `processed` | Authenticated and applied: the payment was re-verified with the provider, or the refund settled |
| 200 | `ignored` | Authenticated, but not an event JSM acts on, or no payment or refund with that reference |
| 200 | `duplicate` | The event id was already processed; only the attempt counter changed |
| 400 | `rejected` | Signature, timestamp, mode or format check failed; logged without payload |
| 404 | `unknown provider` | No enabled plugin by that name, or the method has no webhooks (bank, PromptPay) |
| 405 | `method not allowed` | Not a POST |
| 413 | `payload too large` | Body over 256 KB |
| 500 | `retry later` / `error` | Provider unreachable or internal error; the provider should redeliver |

## HTTP: payment return page

```
GET /index.php?option=com_jsm&view=paymentresult&number=<payment number>[&cancelled=1]
```

This page needs a login and shows only the member's own payment (anything else is a 404). For an open
provider payment it verifies the payment with the provider before showing the stored status. Query
parameters are never taken as proof of payment.

## HTTP: protected download

`GET index.php?option=com_jsm&task=download.file&token=<32 hex>&<session CSRF token>=1`

Login required. The link is printed on the *Protected Downloads* page for the logged-in member. Results:

| Case | Response |
|---|---|
| Guest | 303 to the Joomla login |
| Missing CSRF token | 303 to the downloads page with an error |
| Unknown, malformed or unpublished token | 303 to the downloads page, "Download not found" |
| Not in the member's active plans | 303 with an error; logged `denied` |
| Limit reached | 303 with an error; logged `limit` |
| Allowed | 200, `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox`, `Cache-Control: private, no-store`; logged `served` |

## Member and admin tasks

All tasks are POST and need the Joomla form token.

| Side | Task | Parameters | Permission |
|---|---|---|---|
| Site | `payment.start` | `order_id`, `method` | Owner of the pending order |
| Site | `payment.resume` | `id` | Owner (provider payment still open) |
| Site | `payment.cancel` | `id` | Owner (manual payment without slip) |
| Site | `payment.slip` | `id`, file `slip` (multipart) | Owner (open manual payment) |
| Admin | `payment.approve` | `id`, `amount_received`, `note` | `jsm.payment.approve` |
| Admin | `payment.reject` | `id`, `note` (required) | `jsm.payment.approve` |
| Admin | `payment.reconcile` | `id` | `jsm.payment.approve` |
| Admin | `payment.refund` | `id`, `amount`, `reason`, `external_reference` | `jsm.payment.refund` |
| Admin | `payment.slip` (GET, token in the URL) | `id` | `jsm.payment.approve` |
| Admin | `paymentmethod.publish` / `unpublish` | `id` | `core.edit.state` |
| Admin | `paymentmethod.save` | `id`, `title`, `description`, `ordering` | `core.edit` |

## Plugin event: `onJsmPaymentGateways`

JSM imports the `jsmpayment` plugin group and dispatches
`Jsm\Component\Jsm\Administrator\Payment\CollectGatewaysEvent` (name `onJsmPaymentGateways`). Each plugin
calls `$event->addGateway(PaymentGatewayInterface $gateway)`. The gateway's `getName()` must equal the
plugin element and the `#__jsm_payment_methods.plugin` value.

```php
final class MyProvider extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onJsmPaymentGateways' => 'onJsmPaymentGateways'];
    }

    public function onJsmPaymentGateways(CollectGatewaysEvent $event): void
    {
        $event->addGateway(new MyGateway($this->params->toArray()));
    }
}
```

## `PaymentGatewayInterface`

Namespace `Jsm\Component\Jsm\Administrator\Payment`.

| Method | Contract |
|---|---|
| `getName(): string` | Plugin element (`bank`, `promptpay`, `gateway`). |
| `capabilities(): GatewayCapabilities` | `manualVerification`, `refunds`, `recurring`, `webhooks`, `slipUpload`, `currencies` (null = any). |
| `configurationErrors(): array` | Language keys of missing or invalid settings; empty when usable. A method can't be published or used otherwise. |
| `createPayment(PaymentContext): PaymentInstruction` | Starts a payment. Returns `redirect` (an https URL, provider reference), `instructions` or `qr` with display data, and an optional expiry. Throws `GatewayException`. |
| `verifyPayment(PaymentContext): VerificationResult` | Authoritative status from the provider: `paid`, `pending`, `failed`, `expired` or `manual`, with provider reference, amount, charge reference and client reference. JSM compares these with the stored payment. |
| `handleWebhook(WebhookRequest): WebhookEvent` | Authenticates the raw request (throws `WebhookRejectedException`) and classifies it as `payment`, `refund` (with a `RefundResult`) or `ignored`. It must not decide that a payment succeeded. |
| `refund(RefundRequest): RefundResult` | `succeeded`, `pending` or `failed`, with the provider reference and amount. Throws `GatewayException`. |

Value objects: `PaymentContext` (payment id and number, idempotency key, `Money` amount, order number,
description, now, latest allowed expiry, provider reference, return and cancel URLs, payer email),
`PaymentInstruction`, `VerificationResult`, `WebhookRequest` (raw body, lower-cased headers, received time),
`WebhookEvent`, `RefundRequest`, `RefundResult`. Outbound HTTP goes through the `HttpClient` interface
(`JoomlaHttpClient` wraps Joomla's `HttpFactory` and refuses non-HTTPS URLs), so adapters are unit-tested with
a fake client.

## Services

`Services::get()` (`Jsm\Component\Jsm\Administrator\Helper\Services`) returns the `ServiceFactory`.

| Service | Main methods |
|---|---|
| `payments()` → `PaymentService` | `methods()`, `availableMethods($order)`, `setMethodState()`, `saveMethod()`, `start($orderId, $userId, $plugin, $urls, $email)`, `resumeUrl()`, `cancelByUser()`, `submitSlip()`, `approve($id, $officerId, $note, $amountReceived)`, `reject()`, `reconcile($id, $actorType, $actorId)`, `applyVerification()`, `expireDue()`, `get()`, `getForUser()`, `findByNumber()`, `findByProviderReference()`, `listForUser()`, `transactions()`, `webhookEvents()` |
| `refunds()` → `RefundService` | `refund($paymentId, $adminId, $amount, $reason, $externalReference)`, `settle($transactionId, RefundResult, ...)`, `findRefund()`, `remaining($payment)` |
| `webhooks()` → `WebhookService` | `receive($provider, WebhookRequest): array{status, message}` |
| `access()` → `SubscriptionAccessService` | `hasActiveSubscription($userId, ?$planId)`, `canAccessPlan()`, `getUserPlans()`, `getUserEntitlements()` → `{plans, resources: {article, category, menu, module, download}}`, `getResourceRestriction(ResourceType, $id, ?$categoryId)` → `?Restriction`, `canAccessResource($userId, ResourceType, $id, $bypass, ?$categoryId)` → `AccessDecision{granted, reason, restriction}` |
| `accessRules()` → `AccessRuleService` | `get()`, `save($input, $actorId, $id)`, `delete()`, `planIds($type, $id)` |
| `downloads()` → `DownloadService` | `get()`, `save($input, ?$file, $actorId, $id)`, `delete()`, `listForUser($userId, $bypass)`, `authorize($token, $userId, $bypass, $ip, $userAgent)`, `logs()` |

`reconcile()` and `applyVerification()` return `fulfilled`, `already`, `unapplied`, `late`, `mismatch` or
`none` (constants on `PaymentService`). Member-facing methods take the user id from the session and treat
someone else's id as not found.
