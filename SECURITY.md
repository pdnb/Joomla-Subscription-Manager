# Security

These controls exist as of 1.2.0 (Phases 1–3). Later phases add their own controls to this document.

| Control | Implementation |
|---|---|
| Authentication | Joomla users and sessions only. JSM has no login of its own. |
| Authorisation | Joomla ACL (`access.xml`). The admin dispatcher enforces `core.manage`. There are dedicated payment-officer, refund, report and export actions. Member tasks (add, edit, save, suspend, reactivate) need `jsm.member.manage` and CSV export needs `jsm.export`, resolved through one map (`Helper\Acl`) where unknown tasks are denied. Controllers check the permission server-side; hidden buttons are only cosmetic. A live HTTP test confirms forged requests from an Administrator without these permissions are refused. |
| SQL injection | Services use `DatabaseQuery` with bound parameters (`bind`, `whereIn`). An integration test confirms that an injection payload is stored literally. |
| XSS | Templates escape every value with `htmlspecialchars`. `JsmHtml` helpers return escaped HTML. A unit test covers this. |
| Secrets in logs | `AuditLogService::redact()` replaces values whose keys contain secret, token, password, apikey, signature or authorization, or have a key segment pan, card, cvv, cvc, pin or key (`card_number`, `privateKey`). Ordinary fields such as `company` are not redacted; a unit test covers both lists. |
| Card data | No table has a column for card data. `subscriptions.provider_token_ref` holds only a provider-side reference. |
| Financial history | Foreign keys use `ON DELETE RESTRICT`, and no uninstall SQL ships. An integration test confirms that a plan with orders cannot be deleted. |
| Idempotency (schema) | Unique keys on `payments.idempotency_key`, `(provider, provider_reference)`, `webhook_events (provider, event_id)`, `transactions (provider, provider_reference, type)`, `subscription_history (payment_id, action)` and `notifications.dedupe_key`. |
| State integrity | Enum transition tables, so an active subscription cannot be activated twice and a terminal state cannot be revived. Unit tests cover this. |
| Mass assignment | The billing profile accepts only the whitelisted fields in `MemberProfile::FIELDS`; `user_id`, `status`, `notes` and suspension columns in a POST are ignored. The user id always comes from the session. Covered by an integration test and a live HTTP test with injected fields. |
| CSRF | Every state-changing task (`profile.save`, `member.suspend`, `member.reactivate`, `members.export`, plan and member saves) calls `checkToken()`. The live test confirms a request without a token changes nothing. |
| Input validation | Plans (`PlanDefinition`) and profiles (`MemberProfile`) are validated on the server with explicit rules; failures write nothing. Admin list ordering comes from a whitelist and search terms are bound parameters (an integration test feeds injection payloads). |
| CSV injection | Exported cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` (`CsvCell`). Exports are audited with the row count and filters. |
| History preservation | Plans referenced by orders or subscriptions can't be deleted (row lock + usage check). Members can't be deleted; a deleted Joomla user flags the member `user_deleted` and keeps its financial history. |
| Member data isolation (IDOR) | `MemberPortalService` takes the user id from the session identity only (`MemberModel`), never from the request. An integration test confirms each user sees exactly their own rows. A suspended member is never shown as entitled. |
| Login gate | The site `Dispatcher` redirects guests on member views to `com_users` login with a return URL. The view re-checks identity (defence in depth). The install test covers this over HTTP. |
| Cache | Member and profile views call `allowCache(false)` and send `Cache-Control: private, no-store`. The controller allows Joomla caching only for the public plan views and only for guests. |
| Information disclosure | Unpublished plans and plans above the visitor's access level return the same 404 as missing ones. |
| Activation only on verified payment | A subscription becomes active only through `OrderFulfilmentService::onPaymentSucceeded()`. It requires a payment with status `succeeded` that belongs to that order and matches its total and currency exactly. Anything else is refused and audited (`order.payment_rejected`). Placing an order, submitting a form or uploading a slip never activates anything. Zero-total orders are the only exception (`fulfilZeroTotal`). Integration tests cover pending, unverified, wrong-order, wrong-amount and wrong-currency payments. |
| Idempotent fulfilment | A payment is applied once: the history check and `UNIQUE (payment_id, action)` turn a repeat into a no-op. A payment for an order that was already paid by another payment, or that is closed, is not applied; it is audited for refund. |
| Prices from the server only | Checkout reads only the plan id, coupon code and auto-renew choice from the request. Price, discount, trial and terms are computed from the database; the live test posts forged `total`, `price`, `status` and `user_id` fields and confirms they are ignored. Order items snapshot the plan so later plan edits never change a sold order. |
| Transactions and locking | Each multi-row change runs in one transaction (`TransactionRunner`; nested calls join it, avoiding MySQL's implicit commit). Rows are locked with `SELECT … FOR UPDATE` in a fixed order: member → subscription → order → coupon → payment. Coupon rows are locked while an order is priced, so usage limits can't be overrun. |
| Optimistic locking | Every subscription update increments `version`. Admin lifecycle forms post the version they showed, and a stale screen is refused (`COM_JSM_ERROR_SUBSCRIPTION_STALE`). |
| Order and subscription isolation (IDOR) | Site services take the user id from the session (`CurrentBuyer`) and look orders and subscriptions up by id *and* owner. Another member's id behaves as not found (404), never 403. Integration and live tests try every member action against another member's records. |
| Billing permissions | Subscription suspend/resume/cancel, admin order cancel and maintenance need `jsm.subscription.manage`; coupons use the core create/edit/edit-state/delete actions. There is deliberately no admin task that marks an order paid. All member tasks are POST with a CSRF token. |
| File storage | Slips go to a configurable private path outside the web root (implemented in Phase 4). |

To report a vulnerability, contact the maintainers privately; don't open a public issue.
