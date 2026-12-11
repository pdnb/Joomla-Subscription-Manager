# Changelog

## [1.4.0] - 2026-12-11 (Phase 5: access control and content restriction)

### Added
- **SubscriptionAccessService**: `hasActiveSubscription()`, `canAccessPlan()`, `canAccessResource()`,
  `getUserPlans()`, `getUserEntitlements()` and `getResourceRestriction()`. Entitlement is computed live
  from the database on every request: an active subscription inside its end date plus grace days (plan
  override or global default), or a grace subscription inside `grace_end`, for an active member whose Joomla
  account is not blocked and whose start date has come. An expired member loses access at once, without
  waiting for maintenance to change the status.
- **Access rules** (admin *Access Rules*): one rule per article, category, menu item or module, with the
  plans that grant access, the restriction (full, preview, hide), preview length, a plain-text notice and an
  optional on-site redirect. An article's own rule beats its category's; a category rule covers its
  subcategories (nearest rule wins). A rule without plans locks everyone out except users with the new
  **Bypass Content Restrictions** permission (`jsm.access.bypass`; Super Users always pass).
- **plg_content_jsm** (new, installed and enabled): replaces locked article text with a preview and notice on
  the article, category, featured, archive, tag and API views and in article modules; empties custom fields,
  vote and other plugin output around a locked article; indexes only the preview in Smart Search; fails
  closed.
- **plg_system_jsm** route guard: refuses protected category listings (full mode), protected menu
  destinations however they are reached (Itemid, the same query without an Itemid or with another Itemid),
  non-HTML formats of protected articles and categories (403), and articles whose rule redirects; hides
  protected menu items and modules; replaces locked articles in RSS/Atom feeds with a placeholder.
- **Cache isolation**: pages that touched a protected resource are sent `Cache-Control: no-store` with
  `Vary: Cookie` and excluded from the System - Page Cache plugin (also by route, before rendering).
- **Protected downloads** (admin *Protected Downloads*, site *Protected Downloads* menu item type): files in
  the private storage path under random names, plan-based access, per-member download limits, a log of every
  attempt (served, denied, limit) with IP and user agent. The site link carries a 32-hex public token plus
  the session's CSRF token; files are streamed as attachments with `nosniff`, a sandbox CSP and `no-store`.
  Active types (HTML, SVG, XML, scripts) are sent as `application/octet-stream`.
- Schema 1.4.0: `#__jsm_downloads`, `#__jsm_download_logs`. Option *Maximum Download File Size*.
- Tests: access engine, rules, downloads and the 13 subscription states that do or do not grant access
  (`AccessControlTest`), preview, redirect and storage-path unit tests (242 tests in all); install test gains
  1.4.0 checks (114); live test gains 50 access-control checks over HTTP (166).

### Fixed
- File names with Thai vowel and tone marks (Unicode combining marks) lost those marks when slips were stored.

### Security
- Direct URLs, alternative layouts and formats, feeds, the Web Services API, article modules and the page
  cache were each tested against a guest, a member without the plan and an expired member. Hiding a menu item
  is never the only protection: its destination is checked on its own.

## [1.3.0] - 2026-12-10 (Phase 4: payments)

### Added
- **Payment architecture**: `PaymentGatewayInterface` (`getName`, `capabilities`, `configurationErrors`,
  `createPayment`, `verifyPayment`, `handleWebhook`, `refund`) with value objects, a `GatewayRegistry` fed by
  the new `jsmpayment` plugin group through the `onJsmPaymentGateways` event, and an `HttpClient` interface
  (HTTPS-only Joomla implementation).
- **Plugins** (installed and enabled by the package; methods start unpublished):
  `plg_jsmpayment_bank` (bank transfer with instructions and slip upload), `plg_jsmpayment_promptpay`
  (EMVCo PromptPay QR built on the server, THB, QR expiry, manual verification mode) and
  `plg_jsmpayment_gateway` (provider-independent hosted checkout; Stripe Checkout adapter for create,
  verify, signed webhooks and refunds, test and live modes).
- **PaymentService**: start/resume/cancel, slip submission to private storage (real file-type checks,
  random names, SHA-256, duplicate-slip warning), payment-officer approve (amount received must equal the
  amount due) and reject (reason required), provider reconciliation that accepts *paid* only when the
  provider reference, client reference, amount and currency all match, late-payment capture for refund,
  expiry with a 24-hour slip grace. Approval and provider confirmation fulfil the order in the same
  transaction.
- **WebhookService**: public endpoint `task=webhook.receive&provider=…`; signature and timestamp checks
  (in the gateway), replay protection and idempotency via `UNIQUE (provider, event_id)`, payment events
  re-verified with the provider, refund events settled only for a pending refund of the same amount,
  rejected deliveries logged without payload, 500 on provider outage so the provider retries.
- **RefundService**: provider refunds (pending until confirmed, amount reserved, idempotency key) and
  recorded manual refunds (external reference); partial and full; every step audited.
- Admin: **Payments** (filters, detail with slip viewer, verify/reject, check with provider, refund,
  transactions, webhook events and audit trail), **Payment Methods** (publish only when configured, titles,
  ordering, webhook URL) and **Webhook Events**. Order detail links to its payments.
- Site: payment method choice on the order page, **Payment** page (bank details, PromptPay QR, slip upload),
  **Payment result** page (verifies with the provider) and **My Payments** (menu item type).
- Schema 1.3.0: `payments.instructions`; `transactions.idempotency_key` (unique), `note`, `modified`; three
  seeded payment methods. Install-script repair for reinstalls over retained 1.2.0 tables.
- Billing maintenance closes expired payments first (reconciling provider payments).
- [PAYMENT_INTEGRATION.md](PAYMENT_INTEGRATION.md) and [API_DOCUMENTATION.md](API_DOCUMENTATION.md).
- Tests: PromptPay vectors and CRC, Stripe signature/adapter tests with a fake HTTP client, payment, webhook
  and refund integration tests, language-key test (191 tests); install test gains 1.3.0 checks and webhook
  HTTP checks (99); live test gains a full bank-transfer flow with permissions and IDOR checks (95).

### Changed
- Unpaid-order expiry keeps orders with any open payment (pending or under review).
- *Run Maintenance* reports closed payments.

### Security
- Payment status changes only through an officer's approval or a provider answer verified server-side;
  webhooks and return URLs never mark anything paid by themselves. Slips are served only to payment officers
  with `nosniff`, a sandbox CSP and `no-store`, and each view is audited.

## [1.2.0] - 2026-12-10 (Phase 3: subscription lifecycle and checkout)

### Added
- **Checkout**: quote (trial, coupon), place order, owner-scoped order pages, *My Orders* menu item type,
  Subscribe / Start free trial button on plan pages. Prices, discounts and terms are computed on the server;
  every order item keeps an immutable snapshot of the plan and price.
- **Activation only on verified payment**: `OrderFulfilmentService::onPaymentSucceeded()` is the only path to
  an active subscription. It requires a succeeded payment for the same order with the exact amount and
  currency, is idempotent, and audits rejected payments. Zero-total orders (free plan, trial, 100% coupon)
  are fulfilled by `fulfilZeroTotal()`. There is no mark-as-paid action.
- **Subscription lifecycle**: one-time billing, manual renewal (early renewals stack; renewals after expiry
  start a new period), billing-day anchor across short months, grace period and expiry, cancel at period end
  with undo, admin suspend/resume/cancel with a mandatory reason and optimistic locking (`version`),
  subscription history for every change.
- **Recurring workflow**: renewal orders issued within the renewal lead time for auto-renewing
  subscriptions, one open renewal order at a time, auto-renew marked failed after the maximum number of
  unpaid renewals. Trials convert through the same workflow. The charge itself arrives with Phase 4.
- **Plan changes**: upgrade with proration credit (pay the difference; the new period starts on payment),
  downgrade scheduled for the next renewal (`pending_plan_id`), withdrawable.
- **Coupons**: percentage or fixed, validity window, total and per-member limits, minimum amount, plan
  restriction; usage ledger reserved → applied / released; coupon rows locked while pricing; terms locked
  once used.
- Admin **Subscriptions** (filters, detail with orders and history, suspend/resume/cancel, *Run
  Maintenance*), **Orders** (filters, detail with snapshot and payments, cancel unpaid) and **Coupons** (CRUD).
- Site: checkout, orders, order detail, plan-change page and dashboard actions (renew, cancel, undo,
  auto-renew, change plan, withdraw change).
- Services: `CheckoutService`, `OrderService`, `OrderFulfilmentService`, `SubscriptionService`,
  `CouponService`, `BillingMaintenanceService`, `TransactionRunner`, `SubscriptionHistory`, `Settings`,
  `Buyer`. Domain: `PlanTerms`, `Proration`, `CouponRule`, `CouponDefinition`.
- Options: *Renewal Lead Time* (7 days) and *Maximum Renewal Attempts* (3).
- `sql/updates/mysql/1.2.0.sql`: `#__jsm_subscriptions.pending_plan_id` with index and foreign key (21 FKs);
  install-script column repair for reinstalls over retained 1.1.0 tables.
- en-GB and th-TH strings for everything new (key parity checked).
- Tests: `BillingDomainTest`, `CheckoutServiceTest`, `SubscriptionLifecycleTest` (143 tests total);
  install test gains `--from` for real upgrades and 1.2.0 checks (76 checks); live test gains a billing
  section and a PHP-warning scan of every page (70 checks).

### Changed
- `ServiceFactory` builds and caches the billing services and reads typed `Settings` from the component
  options.
- The member dashboard shows grace, cancellation, scheduled-change and next-renewal notes and the actions
  that apply to each subscription.
- `PlanService::usage()` counts subscriptions scheduled to move to a plan, so such a plan can't be deleted.

### Notes
- Paid orders wait for payment until the payment providers arrive in Phase 4; maintenance runs from the admin
  toolbar until the scheduled task arrives in Phase 6.
- Upgrade 1.1.0 → 1.2.0 verified on a live Joomla 6.0.3 site.

## [1.1.0] - 2026-12-10 (Phase 2: plans and members)

### Added
- Admin **Plans**: searchable/filterable list (status, type, category; `id:` search; subscriber counts),
  edit form with type-dependent fields, features subform (up to 50), save/save & new/save as copy,
  publish/unpublish/archive/trash/check-in, history-safe delete.
- Admin **Members**: searchable list (name, username, email, phone, company, `id:`), status and subscription
  filters, CSV export, member detail (account, billing profile, notes, subscriptions, payments, history),
  add/edit, suspend with mandatory reason, reactivate.
- Site: **Plan Listing** and **Single Plan** views (access level and language aware, 404 for hidden plans),
  **Billing Profile** view and `profile.save`, member dashboard links; menu item types and SEF routes
  (`/plans`, `/plan/<id>-<alias>`, `/profile`).
- `plg_system_jsm`: flags members `user_deleted` when their Joomla user is deleted (record kept).
- Domain: `PlanDefinition`, `MemberProfile`, `MemberStatus`, `BillingTerms`, `CsvCell`,
  `ValidationException`, `StateConflictException`, `NotFoundException`.
- Services: `PlanService`, `PlanCatalogService`, `MemberService`, `ListQueries`; `Helper\Acl` task map.
- `sql/updates/mysql/1.1.0.sql`: `idx_catalog` on `#__jsm_plans`; install-script repair for reinstalls over
  retained tables.
- ADMIN_GUIDE.md and MEMBER_GUIDE.md; en-GB and th-TH strings for everything new (key parity checked).
- Tests: `PlanDefinitionTest`, `MemberDomainTest`, `AclTest`, `PlanServiceTest`, `MemberServiceTest`
  (82 tests total), extended install test (62 checks) and new live HTTP ACL test (40 checks).

### Changed
- Audit-log redaction matches short secret words (`pan`, `card`, `key`, …) only as whole key segments, so
  fields like `company` are no longer redacted.
- `JsmHtml::statusBadge()` takes an optional translated label; status badges are translated everywhere.
- The site controller allows Joomla caching for public plan views for guests; member views stay uncached.
- Package postflight enables the system plugin whenever the run adds it, never re-enabling a disabled one.
- All queries use `DatabaseInterface::createQuery()` instead of the deprecated `getQuery(true)`.

### Notes
- Plan → resource access mapping (`#__jsm_plan_access`) is configured in Phase 5 together with the access
  engine. Subscribe/checkout arrives in Phase 3; plan pages have no purchase button yet.
- Upgrade 1.0.0 → 1.1.0 verified on a live Joomla 6.0.3 site.

## [1.0.0-phase1] - 2026-12-10

### Added
- Site MVC foundation: `Dispatcher` (login gate), SEF `Router`, `DisplayController` (never cached),
  read-only Member Dashboard view with a menu item type, and `MemberPortalService` (scoped to the session
  user).
- `com_jsm.site` web asset and site en-GB/th-TH language files.
- Automated installation lifecycle test `tests/Install/install-test.php` (40 checks).
- Package `pkg_jsm` with component `com_jsm`. The installer checks for PHP ≥ 8.3 and Joomla 6.x.
- Install schema with 18 tables, plus the schema update path `sql/updates/mysql`.
- Domain: `SubscriptionStatus`, `AutoRenewStatus`, `OrderStatus`, `OrderType`, `PaymentStatus`, `PlanType`,
  `Money`, `Clock`/`SystemClock`/`FrozenClock`, `DateRange`.
- Services: `AuditLogService`, `DashboardStatsService`, `ServiceFactory`.
- Admin dashboard with live statistics. The admin menu has Dashboard, Plan Categories (com_categories) and
  Configuration.
- ACL actions: member, subscription, payment approve, payment refund, reports and export.
- en-GB and th-TH language files.
- PHPUnit unit and integration suites, PHPStan level 6, and the build script.

### Notes
- Data is kept on uninstall. No uninstall SQL ships.
- Verified on a live Joomla 6.0.3 site: clean install, admin pages, upgrade migration, uninstall with data
  retained, and reinstall (see TESTING.md).
