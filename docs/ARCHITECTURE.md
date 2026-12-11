# JSM Technical Architecture

## Package layout

```
src/
  pkg_jsm.xml, pkg_script.php      package manifest + PHP/Joomla version gate
  com_jsm/                          core component (admin + site + media)
    jsm.xml, script.php
    admin/
      access.xml, config.xml
      services/provider.php         DI bootstrap (site + admin)
      sql/install.mysql.utf8.sql    20 tables
      sql/updates/mysql/*.sql       schema migrations (one file per version)
      src/Domain/                   enums + value objects, no Joomla dependency
      src/Service/                  business services (DB via DatabaseInterface only)
      src/Controller, Model, View   thin MVC layer
      tmpl/, language/
    site/
      src/Dispatcher                login gate for member views
      src/Service/Router.php        SEF router (RouterView + Menu/Standard/Nomenu rules)
      src/Controller, Model, View   plans, plan, member dashboard, billing profile
      tmpl/, language/
    media/                          joomla.asset.json, css, js
  plg_system_jsm/                   user lifecycle (1.1.0); route guard, cache isolation, menu/module filters, feeds (1.4.0)
  plg_content_jsm/                  article restriction: preview, notice, plugin output removal (1.4.0)
  plg_task_jsm/                     Joomla Scheduled Tasks routines (1.5.0)
  plg_jsmpayment_{bank,promptpay,gateway}/   payment adapters (1.3.0): bank transfer, PromptPay QR, hosted checkout (Stripe)
build/build.php                     produces dist/pkg_jsm.zip
tests/Unit, tests/Integration       PHPUnit (integration runs on real MySQL)
tests/Install, tests/Live           install/upgrade lifecycle and HTTP ACL tests against a real Joomla 6 site
```

Namespaces: `Jsm\Component\Jsm\Administrator\…`, `Jsm\Component\Jsm\Site\…`, `Jsm\Plugin\<Group>\<Name>\…`.

## Layers

| Layer | Responsibility | Rules |
|---|---|---|
| Domain (`src/Domain`) | Status enums with transition tables, `Money` (integer minor units), `Clock` | Pure PHP, fully unit-tested, no I/O |
| Services (`src/Service`) | Business operations: dashboard stats, audit log, plans, members, checkout, orders, subscriptions, coupons, payments, refunds, webhooks; later access services | Receive `DatabaseInterface` + `Clock` by constructor; all writes in transactions; prepared statements only |
| MVC | Controllers check ACL + CSRF, call services, redirect. Views render. Models are read-side adapters | No business rules in controllers or templates |
| Plugins | Translate Joomla events into service calls | Built with the J6 constructor pattern (see COMPATIBILITY.md) |

Services are obtained from the component (`JsmComponent::getServices()`), which builds them from the
component's DI container, so plugins and controllers share one implementation.

## Key decisions

1. **Users** — `#__users` is the identity table. `#__jsm_members` holds only billing/profile extras, 1:1 by `user_id`.
   No FK to `#__users` (Joomla's user deletion must not be blocked); the system plugin handles `onUserAfterDelete`.
2. **Status values** — stored as `VARCHAR(32)`, validated by PHP backed enums. No DB `ENUM`.
3. **Money** — `DECIMAL(15,2)` + `CHAR(3)` currency in DB; `Money` value object with integer minor units in PHP.
   No floats in calculations.
4. **Time** — all DATETIME columns are UTC. Conversion to the Joomla site timezone happens only at presentation
   and when computing calendar boundaries (e.g. "this month"), via `Clock` + `DateRange`.
5. **History** — orders, order items (price snapshot), payments, transactions, invoices and audit logs use FK
   `ON DELETE RESTRICT`. Plans with orders cannot be hard-deleted; they are unpublished/archived.
6. **Idempotency** — `payments.idempotency_key` UNIQUE, `webhook_events (provider, event_id)` UNIQUE,
   `transactions (provider, provider_reference, type)` UNIQUE, `subscriptions.version` for optimistic locking.
7. **Subscription vs auto-renew** — `subscriptions.status` and `subscriptions.auto_renew_status` are separate columns.
8. **Revenue definition** — recognised paid revenue = `SUM(amount - refunded_amount)` over payments in
   `succeeded` or `partially_refunded`, grouped by currency, dated by `paid_at`. Pending, failed, rejected,
   cancelled, expired and fully refunded payments are excluded.
9. **Uninstall** — no uninstall SQL; data is retained. See INSTALLATION.md.
10. **Plan categories** — native `com_categories` with `extension=com_jsm` (no custom table).
11. **Email templates** — native `com_mails` templates (Phase 6).

## Subscription state machine

```
pending ──► active ◄──► grace ──► expired
   │          │  ▲         │         │
   │          ▼  │         ▼         │ (renewal)
   │       suspended ──────┴────► active
   ▼
failed / cancelled (terminal)
```

Exact allowed transitions: `SubscriptionStatus::canTransitionTo()` (unit-tested). Entitlement is granted only in
`active` and `grace`.

## Phase 2 services

| Service | Responsibility |
|---|---|
| `PlanService` | Validated create/update (`PlanDefinition`), features, alias uniqueness, usage counts, history-safe delete (row lock), audit of changed fields |
| `PlanCatalogService` | Published plans for a viewer's access levels and language (null = monolingual site) |
| `MemberService` | `ensureMember` (idempotent, `ON DUPLICATE KEY`), own-profile and admin updates, suspend/reactivate/user-deleted transitions (`MemberStatus`), detail read model |
| `ListQueries` | Admin list queries (search, filters, whitelisted ordering), shared by ListModels, CSV export and integration tests |

Joomla MVC classes are adapters: `PlanModel`/`MemberModel` delegate saves to the services and translate
domain exceptions (`ValidationException`, `StateConflictException`, `NotFoundException`) into Joomla errors.

## Phase 3 services (billing)

| Service | Responsibility |
|---|---|
| `TransactionRunner` | One transaction per business operation; nested `run()` joins the outer one (MySQL `transactionStart()` would otherwise commit it); `lock()` = `SELECT … FOR UPDATE` by id |
| `CheckoutService` | `quote`, `placeOrder`, `renew`, `issueRenewalOrder`, `previewPlanChange`, `changePlan`. Reads only plan id, coupon code and auto-renew from the request; prices from the database |
| `OrderService` | Order + snapshot item creation (`PREFIX-%06d` numbers), close/cancel/expire (releases coupon, fails a pending new subscription), owner-scoped reads |
| `OrderFulfilmentService` | The **only** path to activation: `onPaymentSucceeded` (payment succeeded, same order, exact amount and currency, idempotent) and `fulfilZeroTotal` |
| `SubscriptionService` | `createPending`, `applyPaidOrder` (new, renewal, upgrade, downgrade), member actions, admin actions with optimistic locking, `processLifecycle` (grace, expiry, period-end cancellation), renewal-failure counting |
| `CouponService` | Admin CRUD with locked terms once used, `lockAndPrice`, usage ledger `reserve → apply / release` |
| `BillingMaintenanceService` | `expireDue` + `processLifecycle` + issuing due renewal orders, audited as one run |
| `Settings` | Typed, clamped component options (currency, grace, order expiry, prefix, renewal lead time, max attempts, private storage path, slip size) |

Domain additions: `PlanTerms` (snapshot of billing terms, period arithmetic with billing-day anchor),
`Proration`, `CouponRule`, `CouponDefinition`.

Lock order everywhere: member → subscription → order → coupon → payment. Site controllers build the `Buyer`
(user id, view levels, language, IP) from the session only (`Site\Helper\CurrentBuyer`).

## Phase 4 payment layer

```
jsmpayment plugins ──onJsmPaymentGateways──▶ GatewayRegistry ──▶ PaymentService ──▶ OrderFulfilmentService
                                                 ▲                  │   ▲
                         WebhookService ─────────┘   RefundService ─┘   └── SlipStorage (private path)
```

| Component | Responsibility |
|---|---|
| `Payment\PaymentGatewayInterface` + value objects | Provider contract: create, verify, webhook, refund; capabilities and configuration errors |
| `Payment\PluginGatewayLoader` | Imports the `jsmpayment` group and dispatches `CollectGatewaysEvent` (lazily, on first use) |
| `PaymentService` | Methods, payment start (amount = order total), slips, officer approve/reject, provider reconciliation with reference/amount/currency checks, expiry. Approval and confirmation fulfil inside one transaction |
| `RefundService` | Provider refunds (pending → settled) and recorded manual refunds, capped by the remaining amount |
| `WebhookService` | Authenticate via the gateway, log, deduplicate on `(provider, event_id)`, re-verify payments, settle refunds |
| `SlipStorage` | Type-checked, randomly named files outside the web root |
| `HttpClient` / `JoomlaHttpClient` | HTTPS-only outbound calls; a fake client in tests |

A webhook or return URL never sets a status. It only makes JSM ask the provider (`verifyPayment`), and the
answer is applied only if it matches the stored payment. Lock order is unchanged (… → order → payment).

## Phase 5 access layer

```
                 ┌──────────── plg_system_jsm ────────────┐        ┌── plg_content_jsm ──┐
onAfterRoute ──▶ │ menu destination / category / format   │        │ onContentPrepare    │
                 │ guard, hide menu items, feed marker    │        │ preview + notice    │
onAfterCleanModuleList ─▶ drop protected modules           │        │ display events      │
onAfterDispatch (feed) ─▶ placeholder text                 │        │ cleared when locked │
onAfterRender / onPageCacheIsExcluded ─▶ no-store, no page │        └─────────┬───────────┘
                 └───────────────────┬────────────────────┘                  │
                                     ▼                                       ▼
                     Access\AccessGate (bypass ACL, notice, "this page is protected" flag)
                                     ▼
              SubscriptionAccessService ◀── AccessRuleService (admin)   DownloadService ──▶ DownloadStorage
              (#__jsm_access_rules, #__jsm_plan_access, live subscriptions)  (private path, log)
```

| Component | Responsibility |
|---|---|
| `SubscriptionAccessService` | Entitled plans per user (memoised per request), rule resolution (article → nearest category up the tree), decisions with a reason (`unrestricted`, `entitled`, `bypass`, `guest`, `no_plan`) |
| `AccessRuleService` | Validates and saves rules with their plans (one transaction), on-site redirect check, audit |
| `UserGroupSync` (1.8.0) | Plan to Joomla user group mapping (`#__jsm_plan_usergroups`); keeps members in the groups of their entitled plans, writing `#__user_usergroup_map` inside the status-change transaction; removes only groups mapped to some plan; `savePlan`/`changePlanGroups` save a mapping change with the plan in one transaction and resync only the affected members; `reconcileAll` backs the `jsm.users.groups` routine |
| `DownloadService` / `DownloadStorage` | Upload, replace, delete with history check; `authorize()` locks the row, checks plan and limit, logs, and returns the absolute path for streaming |
| `Access\AccessGate` | Shared by both plugins: bypass permission, notice HTML, protected-page flag for cache headers |
| `plg_content_jsm` | Locks article text in every `onContentPrepare` context that carries article text (including article modules, matched by introduction, and the Smart Search indexer); fails closed |
| `plg_system_jsm` | Guards routes before the component runs, filters menus and modules, rewrites feed items, sets cache headers and page-cache exclusion |

Joomla 6 contracts verified in the 6.0.3 source: `ContentPrepareEvent`, result-aware display events (results
can only be appended; the plugin removes the `result` argument instead), `AfterCleanModuleListEvent::updateModules()`,
`PageCache\IsExcludedEvent`, `SiteMenu` item `access` filtering, router `PROCESS_BEFORE` build rules, and
`AbstractWebApplication::allowCache()`.

## Phase 6 automation layer

```
Joomla scheduler ─ plg_task_jsm (TASKS_MAP, onExecuteTask) ─┐
Admin "Run now" ─ AutomationController ─────────────────────┼─ AutomationService::run(routine, batch, trigger)
                                                            │     └ TaskRunner: GET_LOCK, #__jsm_task_runs, audit
                                                            ├─ SubscriptionService::processLifecycle (expire | grace)
                                                            ├─ RenewalService: sendReminders, issueOrders, chargeDue
                                                            ├─ PaymentService / OrderService::expireDue (cleanup)
                                                            ├─ NotificationService: send, retryFailed
                                                            └─ UserGroupSync::reconcileAll (jsm.users.groups)
```

* **Idempotency.** Routines select only due rows and re-check them under a row lock; every state change is
  guarded by its current state. Notifications carry a UNIQUE dedupe key derived from the event
  (`grace_started:<sub>:<end date>`, `renewal_reminder:<sub>:<end>:<days>`…). Charge attempts are unique per
  (subscription, period end, attempt number) and send a deterministic provider idempotency key.
* **Concurrency.** `TaskRunner` takes `GET_LOCK('jsm.<routine>', 0)`; a second run of the same routine is
  recorded as *skipped*. Notification sending claims rows with a conditional UPDATE (`status` and
  `locked_until`), so two senders never send one e-mail, and a sender that died releases its rows after 15
  minutes.
* **Time.** All stored times are UTC and come from the injected `Clock`; nothing depends on the PHP default
  time zone or on page views. E-mails format dates in the recipient's Joomla time zone (user parameter, else
  site time zone) with the offset shown.
* **Renewal modes.** `RenewalService::renewalMode()` is *automatic* only when auto-renew is active, a saved
  method reference and payment method exist, the method is published, and its gateway implements
  `RecurringGatewayInterface` with `capabilities()->recurring`. Everything else is *manual*.
* **Automatic charge.** The attempt row and a pending payment (`instructions.type = automatic`) are created in
  one transaction; the provider is called outside it; the answer is applied through the same
  `applyVerification()` path as every other provider payment. No answer → asked again with the same key for
  20 hours (also when the plugin is disabled meanwhile), then a retryable failure.
* **Outbox.** `NotificationService` inserts the queue row inside the business transaction, resolving the
  recipient's address, language and time zone and all tags at that moment; `JoomlaMailSender` later renders
  the com_mails template in that language (falling back to the site language) with all tags escaped for HTML.

## Phase 7 reports layer

* **`ReportService`** reads only. Each figure is one grouped SQL query on the live tables, except revenue by
  period, which reads the paid payments of the range and buckets them in PHP by local day or month (MySQL
  time zone tables can't be assumed on shared hosts). Money is summed as integer minor units.
* **Exports** are generators: rows are read 1000 at a time with keyset pagination, so memory stays flat.
  `ReportsController::export` checks token, permissions, type and dates, audits, then streams `CsvCell` lines.
* **Date ranges**: the administrator picks local dates; `ReportService::range()` turns them into a half-open
  UTC `DateRange` matching how every datetime is stored.

## ACL actions (`access.xml`)

Core actions plus: `jsm.payment.approve`, `jsm.payment.refund`, `jsm.subscription.manage`, `jsm.member.manage`,
`jsm.reports.view`, `jsm.export`, `jsm.access.bypass` (1.4.0).

## Phase plan

| Phase | Scope |
|---|---|
| 1 | Component skeleton (admin + site MVC, router, dispatcher), full schema, domain enums/value objects, audit log, dashboard and member-portal services, admin dashboard, read-only member dashboard, ACL, config, Web Asset Manager, build, unit/integration/install tests |
| 2 ✅ | Plans + features, plan categories, members (list, detail, profile, suspend, CSV), Joomla user integration plugin, frontend plan list/detail, billing profile. Plan → resource access mapping moved to Phase 5 with the access engine that uses it |
| 3 ✅ | Subscription service and state transitions, orders with price snapshots, checkout, coupons, one-time billing, manual renewal, recurring renewal-order workflow, grace period, cancellation, plan changes; admin subscriptions/orders/coupons; member checkout, orders and actions |
| 4 ✅ | `PaymentGatewayInterface`, bank / PromptPay / gateway (Stripe Checkout) plugins, verified callbacks, signed webhooks with replay protection and idempotency, slip storage, refunds, admin payments / methods / webhook events, member payment pages |
| 5 ✅ | `SubscriptionAccessService`, access rules for articles, categories, menu items and modules, content plugin, system route guard, protected downloads with private storage and logs, cache isolation |
| 6 ✅ | Task plugin with 8 routines (9 since 1.8.0: user group sync), task runner and history, manual vs automatic renewal, off-session charging with retry policy, notification queue with com_mails templates, admin Notifications and Automation |
| 7 ✅ | Reports and revenue, CSV exports, manifest and language tests, install test on PHP 8.3, clean-site install on Joomla 6.2.2, upgrade from 1.5.0, release checklist |
