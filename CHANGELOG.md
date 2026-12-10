# Changelog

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
