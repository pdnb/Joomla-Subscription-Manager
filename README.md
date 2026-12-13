# Joomla Subscription Manager (JSM)

A Joomla 6 extension package for memberships, subscription plans, billing, payments and content access
control. It is built on Joomla's own users, ACL, MVC, database, events, mail and Web Asset Manager, and it does
not modify Joomla core.

**Status: all 7 phases complete — version 1.15.0** (see [CHANGELOG](CHANGELOG.md)). See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the
phase plan.

| Phase | Status |
|---|---|
| 1 Foundation and component | ✅ done |
| 2 Plans and members | ✅ done |
| 3 Subscription lifecycle and checkout | ✅ done |
| 4 Payment architecture and providers | ✅ done |
| 5 Access control and content restriction | ✅ done |
| 6 Renewal and notifications | ✅ done |
| 7 Reports, testing and release | ✅ done |

## What 1.8.0 adds

* **Joomla user groups per plan.** Choose groups on the plan's *User Groups* tab; members with an active
  subscription are added to them and removed when it ends (grace counts as active, like access control). Only
  groups chosen on some plan are ever removed, groups that can administer the site cannot be mapped, and the
  *Sync user groups* routine (`jsm.users.groups`) is a safety net. See [ADMIN_GUIDE](ADMIN_GUIDE.md).

## What 1.7.0 added

* **2C2P payments** (`plg_jsmpayment_twoctwop`): the payer pays on 2C2P's hosted page by card, QR, mobile
  banking or installments. JSM confirms the payment through 2C2P's signed backend notification and the
  Payment Inquiry API, checking the merchant, invoice, amount and currency. It can be offered alongside Stripe.
  It handles one-time payments; refunds are made in the 2C2P portal and recorded in JSM with their reference.
  See [PAYMENT_INTEGRATION](PAYMENT_INTEGRATION.md#2c2p).

## What Phase 7 delivers

* **Reports** (*Subscription Manager → Reports*, permission *View Reports*): revenue per currency with paid,
  refunded and net amounts, by day or month, by plan and by payment method; refunds made; payments by status;
  subscription movements (activated, renewed, upgraded, cancelled, expired, …) and current subscriptions per
  plan; member figures. Dates are whole days in the site time zone.
* **CSV exports** of every report and of the underlying payments, refunds, orders and subscriptions (needs
  *View Reports* and *Export Data*): token-protected, audited, UTF-8 with BOM, formula-injection safe, read
  in pages so large sites don't run out of memory.
* **Release hardening**: manifest test for all 8 manifests, language-key test, install test fixed for PHP
  8.3, the package installed and tested on a fresh Joomla 6.2.2 site and upgraded from 1.5.0 on 6.0.3, and a
  [release checklist](RELEASE_CHECKLIST.md).

## What Phase 6 delivered

* **Joomla Scheduled Tasks** (new `plg_task_jsm`): expiry, grace period, renewal reminders, renewal orders,
  automatic renewal charges, payment cleanup, e-mail sending and retries. Every routine is idempotent, locked
  against parallel runs, logged in a task history and safe to run as often as you like.
* **Manual and automatic renewal kept apart**: bank transfer and PromptPay members get a renewal order and
  reminders; members who saved a card with a gateway that supports it (Stripe) are charged off-session with an
  idempotency key, with a configurable retry schedule and a clear stop when the card can't be charged.
* **E-mail notifications** through Joomla Mail Templates (15 events, English and Thai, editable per language),
  sent from a queue with dedupe, back-off and history; dates in each member's own time zone.
* **Admin Notifications and Automation pages**: delivery history with *Send again*, routine status with
  *Run now*, and every automatic charge attempt.

## What Phase 5 delivered

* **One access engine** (`SubscriptionAccessService`) decides for articles, categories, menu items, modules
  and downloads, from live subscription data: expired, suspended or blocked members lose access immediately.
* **Access Rules** in the administrator: protect an article, a category tree, a menu item or a module for
  chosen plans, with full, preview or hide restriction, a custom notice and an optional on-site redirect.
* **Content plugin** for article text everywhere it is rendered (article, blog, featured, tags, article
  modules, API, Smart Search) and a **system plugin** route guard for categories, menu destinations, feeds and
  other formats. Hidden menu items still have their destination checked.
* **Protected Downloads**: private storage, random tokens, plan checks, per-member limits and a download log.
* **Cache isolation**: protected responses are `no-store` and never enter the page cache.

## What Phase 4 delivered

* **Payment plugins** in a new `jsmpayment` group: bank transfer, PromptPay QR and a provider-independent
  payment gateway with a Stripe Checkout adapter. Credentials live only in plugin settings.
* **Nothing is paid until verified**: manual payments need a payment officer who confirms the amount that
  actually arrived; provider payments are confirmed only after JSM asks the provider and the reference,
  amount and currency match. Webhooks and return pages only trigger that check.
* **Webhooks**: signature and timestamp verification, replay protection, idempotent processing, every
  delivery logged, provider outages retried.
* **Slips** stored privately outside the web root, type-checked, hashed and shown only to payment officers.
* **Refunds** through the provider or recorded manually, partial or full, with idempotency and audit.
* **Admin**: Payments, Payment Methods and Webhook Events. **Site**: pay from the order, Payment, Payment
  result and My Payments pages.
* See [PAYMENT_INTEGRATION](PAYMENT_INTEGRATION.md) for setup, including the Stripe Dashboard steps.

## What Phase 3 delivered

* **Checkout**: members pick a plan, see the price worked out on the server (trial, coupon), and place an
  order. Prices, discounts and plan terms are never read from the browser. Every order keeps an immutable
  snapshot of the plan and price it was sold at.
* **Activation only on verified payment**: an order's subscription stays *pending* until
  `OrderFulfilmentService` receives a payment that the payment layer has marked *succeeded* for that exact
  order, amount and currency. Activation is idempotent. Zero-total orders (free plans, trials, 100%
  coupons) activate without payment. There is no "mark as paid" button anywhere.
* **Lifecycle**: one-time billing, manual renewal (early renewals stack on the current period; renewing
  after expiry starts a new one), grace period, expiry, cancel at period end (with undo), immediate admin
  cancel, suspend/resume with a reason and a stale-screen guard, and a billing-day anchor that survives
  short months (31 Jan → 28 Feb → 31 Mar).
* **Recurring workflow**: subscriptions with auto-renew get a renewal order a configurable number of days
  before they end; after repeated unpaid renewals auto-renew is marked failed. The actual charge arrives
  with the payment providers in Phase 4.
* **Plan changes**: upgrades credit the unused part of the current period and charge the difference; the
  new plan starts on payment. Downgrades are scheduled for the next renewal and can be withdrawn.
* **Coupons**: percentage or fixed, date window, total and per-member limits, minimum order and plan
  restriction. A use is reserved by an open order, applied on payment and released if the order is
  cancelled or expires. Coupon rows are locked while they are priced, so limits hold under concurrency.
* **Admin**: Subscriptions (filters, detail with history and orders, suspend/resume/cancel, *Run
  Maintenance*), Orders (filters, detail with the price snapshot and payments, cancel unpaid) and Coupons
  (full CRUD; used coupons keep their terms and can't be deleted).
* **Site**: checkout, *My Orders*, order detail, and dashboard actions: renew, cancel, undo, auto-renew,
  change plan, withdraw a scheduled change.
* Every multi-row change runs in one database transaction with row locks taken in a fixed order.

## What Phase 2 delivered

* **Plan management**: searchable, filterable admin list; edit form with per-type validation (free, one-time,
  monthly, quarterly, semi-annual, annual, lifetime, custom interval), trial, grace override, auto-renew,
  currency, category, access level, language and up to 50 features. Every change is audited. Plans used by
  any order or subscription can't be deleted, and orders keep their own snapshot of title and price.
* **Member management**: searchable member list (name, username, email, phone, company, `id:`), status and
  subscription filters, CSV export (formula-safe, audited, needs *Export Data*), member detail with
  subscriptions, payments and history, billing-profile and notes editing, and suspend/reactivate with a
  mandatory reason.
* **Joomla user integration**: members are Joomla users (no separate login). The new
  `plg_system_jsm` plugin keeps the member row when a Joomla user is deleted and flags it *user deleted*.
* **Site**: public plan listing (pricing comparison) and plan detail pages that respect access level and
  language, a member billing-profile page, and links from the member dashboard. All three have menu item
  types and SEF routes.
* ACL: member tasks need *Manage Members*, export needs *Export Data*; mapping is unit-tested.
* Upgrade path 1.0.0 → 1.1.0 with a schema migration, verified on a live site.
* [ADMIN_GUIDE](ADMIN_GUIDE.md) and [MEMBER_GUIDE](MEMBER_GUIDE.md).

## What Phase 1 delivered

* `com_jsm` installs through the Joomla Extension Installer (`pkg_jsm.zip`)
* The full schema: 18 InnoDB/utf8mb4 tables with indexes, unique keys and 20 foreign keys
  ([DATABASE_SCHEMA.md](DATABASE_SCHEMA.md))
* Domain model: status enums with tested transition rules, a float-free `Money` value object, and a UTC
  `Clock` with site-timezone `DateRange`
* `AuditLogService`, which redacts secrets, and `DashboardStatsService`, which reads live data only
* An admin dashboard built on real queries, plus an ACL with payment-officer permissions, component
  options, and Plan Categories through native `com_categories`
* A site-side MVC foundation: a dispatcher that requires login for member views, an SEF router, and a
  read-only **Member Dashboard** (`view=member`, also available as a menu item type) that shows only the
  logged-in user's own membership status and subscriptions, never cached
* Web Asset Manager registry with `com_jsm.admin` and `com_jsm.site`
* en-GB and th-TH language files
* PHPUnit unit tests and MySQL integration tests, PHPStan level 6, and an automated installation
  lifecycle test (`tests/Install/install-test.php`) run against a real Joomla 6 site

## Build and test

```
composer install
php build/build.php                 # -> dist/pkg_jsm.zip
vendor/bin/phpunit                  # needs local MySQL (creates/drops jsm_test)
php tests/Install/install-test.php --joomla=<J6 site path> --url=<site url> [--php=<php>] [--reset]
php tests/Live/acl-test.php --joomla=<J6 site path> --url=<site url> [--php=<php>]
JOOMLA6_PATH=/path/to/joomla6 vendor/bin/phpstan analyse -c phpstan.neon.dist
```

## Documentation

[INSTALLATION](INSTALLATION.md) · [CONFIGURATION](CONFIGURATION.md) · [ADMIN_GUIDE](ADMIN_GUIDE.md) ·
[MEMBER_GUIDE](MEMBER_GUIDE.md) · [SECURITY](SECURITY.md) · [PAYMENT_INTEGRATION](PAYMENT_INTEGRATION.md) ·
[API_DOCUMENTATION](API_DOCUMENTATION.md) ·
[DATABASE_SCHEMA](DATABASE_SCHEMA.md) · [TESTING](TESTING.md) · [CHANGELOG](CHANGELOG.md) ·
[RELEASE_CHECKLIST](RELEASE_CHECKLIST.md) ·
[Compatibility](docs/COMPATIBILITY.md) · [Architecture](docs/ARCHITECTURE.md)

The admin and member guides grow with each phase.
