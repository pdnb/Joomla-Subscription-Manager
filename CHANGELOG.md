# Changelog

## [1.15.0] - 2026-12-13 (Members by country and type)

### Added
- **Reports**: a *Members by country and type* card, for current members or all members. The type is the plan
  category; the country is the user field named in the options.
- Two CSV exports of it: counts per country and type, and the member list. Both need *View Reports* and *Export
  Data*, are audited (with the scope), and are named `jsm-<export>-<current|all>-<date>.csv`.

### Changed
- Countries are also recognised by common other spellings (*United States of America*, *Korea, South*,
  *Viet Nam*, …). This also pre-fills the country on the donation form for members who have such a value.
- No database change.

### Setting it up
- Assign your plans to plan categories (for example *Regular* and *Student*); see ADMIN_GUIDE.md.

### Verified
- PHPUnit 466 tests, 2996 assertions on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.14.0 → 1.15.0 upgrade on Joomla 6.0.3: install test 186/186. Clean install on Joomla 6.2.2: 184/184.
- Live ACL test on Joomla 6.2.2: 290/290, with mail to a local sink. On Joomla 6.0.3: 278/278, registration sub-steps
  skipped because that site can send real mail.
- The card was viewed on Joomla 6.2.2 with made-up members.

## [1.14.0] - 2026-12-13 (Unicode receipts)

### Added
- Receipt PDFs print **Thai**, extended Latin (e.g. *Wyszyński*), Greek and Cyrillic with embedded subsets of TH
  Sarabun New (SIPA, GPL v2+ with font exception) and DejaVu Sans Mono, shipped in the component's `fonts` folder.
  **Chinese, Japanese and Korean** use the PDF viewer's own Asian fonts (not embedded). See *Text on receipt PDFs* in
  CONFIGURATION.md.
- Thai and CJK text without spaces wraps, and Thai vowel and tone marks are positioned.

### Changed
- The donation form accepts names and addresses in those scripts. It still refuses what cannot be printed (emoji,
  Arabic, Hebrew, Indic scripts); the two error keys are now `..._NAME_CHARACTERS` and `..._ADDRESS_CHARACTERS`.
- Text that Windows-1252 covers is drawn as before: such receipts are unchanged.
- Receipts are generated when they are downloaded or e-mailed, so receipts issued earlier print correctly too.
- No database change.

### Verified
- PHPUnit 459 tests, 2849 assertions on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.13.0 → 1.14.0 upgrade on Joomla 6.0.3: install test 186/186. Clean install on Joomla 6.2.2: 184/184.
- Live ACL test on Joomla 6.2.2: 284/284, with mail to a local sink. On Joomla 6.0.3: 272/272, registration sub-steps
  skipped because that site can send real mail.
- Sample receipts in all the listed scripts rendered with the PDF engine built into Windows.
- **Not yet checked**: Adobe Reader, macOS and mobile viewers (the CJK fonts depend on the viewer).

## [1.13.0] - 2026-12-12 (Donations)

### Added
- **Donations**: a *Donate* menu item (login required) where a user gives an amount in **USD** through 2C2P, chosen
  from preset buttons or typed within the configured limits. The donor gives name, country and address in English,
  and Thai donors a 13-digit tax ID (check digit validated).
- A donation is an order of type `donation` (no plan, member or subscription) with its details in
  `#__jsm_donations`. Paying it issues a **donation receipt** in a series of its own (`D000001`), with tax ID and
  address, e-mailed with the PDF (new template *Donation receipt*).
- Administration: **Donations** list with filters, totals, receipt download and CSV export; a *Donations* card and two
  exports in Reports; a series filter in Receipts; a *Donations* tab in the component options.
- Donations are off until switched on in the options.

### Changed
- Membership revenue (Reports and Dashboard), refunds made and payments by status leave donations out. The raw
  payment, refund and order CSV exports still list everything.
- Schema update 1.13.0.sql: `#__jsm_donations`; `#__jsm_receipts` gains `series`, `payer_tax_id`, `payer_address`
  and numbers are unique per series; `#__jsm_orders.member_id` may be NULL.
- `tools/migrate-com-membership` now needs JSM 1.13.0 (it reads the receipt series).

### Before donations work
- Add `USD` to the *Currencies* setting of the 2C2P plugin (default `THB`) and make sure the merchant account
  accepts USD. Then enable donations in the options and create the menu item.

### Verified
- PHPUnit 447 tests, 2700 assertions on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.12.0 → 1.13.0 upgrade on Joomla 6.0.3: install test 178/178. Clean install on Joomla 6.2.2: 176/176.
- Live ACL test 284/284 on both sites, with mail to a local sink. No 2C2P call was made.
- **Not yet run**: a browser walk-through, and a real payment through 2C2P.

## [1.12.0] - 2026-12-12 (Choose a plan while registering)

### Added
- **Membership plan on the Joomla registration form** (System - JSM plugin): an optional list of the plans visible to
  guests in the current language, default "No membership now". `?plan_id=N` preselects a plan.
- The choice is stored on the member (`signup_plan_id`, `signup_plan_at`; schema update `1.12.0.sql`). With
  *New User Account Activation* = None the new user is signed in right after registering (as J3 did, only when a plan
  was chosen) and sent to checkout once; with e-mail or administrator activation the redirect happens at the first
  login. The choice is used once and expires after 30 days; a plan the user already holds, a suspended member, or a plan
  no longer published is skipped. A forged or hidden plan id is ignored and never blocks registration; any JSM error
  is logged and cannot break account creation. Joomla still sends its own registration mails.
- **Register to subscribe** button on the plan page for guests, shown only when Joomla allows registration.
- A guest sent from checkout (or a stale checkout POST) to log in returns to that plan's checkout, and the registration
  form preselects the plan.
- Audit action `member.signup_plan`.

### Verified
- PHPUnit 432 tests, 2534 assertions on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.11.0 → 1.12.0 upgrade on Joomla 6.0.3: install test 166/166; live test 253/253 (registration sub-steps
  skipped there because that site's mailer could reach a real server).
- Clean install on Joomla 6.2.2 with mail to a local SMTP sink: install test 164/164; live test 265/265, including
  registration with activation None and Administrator.

## [1.11.0] - 2026-12-12 (Grant a membership by hand)

### Added
- **Grant membership** (Members, Subscriptions and the Member page): staff give any existing Joomla user a
  membership by hand, as J3 staff could by setting a transaction to Success. Two types:
  - *Paid outside the system* (needs *Approve Payments*): staff type the amount received, which must equal the
    plan price. JSM records a succeeded payment with the new `offline` method ("Recorded by staff (offline)"),
    issues the numbered receipt and e-mails it like any other payment. The reference is optional and can be used
    only once.
  - *Complimentary* (needs *Manage Subscriptions*): a reason is required; the order total is 0, with no payment
    and no receipt.
- The end date always follows the plan's rules (fixed expiry date, whole years on an early renewal, a new
  period after expiry); it can't be typed in. A plan the user already holds is renewed, any other starts a new
  subscription. The grant goes through the normal order and fulfilment path, so user groups, history, audit and
  notifications behave as for a member's own purchase, and the whole grant is one transaction.
- Refused, with nothing saved: suspended member, suspended subscription on the plan, archived or trashed plan,
  a plan change scheduled for the next renewal, an order with a payment waiting for verification, a free plan
  recorded as paid, a wrong amount, a reference already used.
- Payments recorded this way can be refunded with *Record refund*. The offline method is hidden from Payment
  Methods and checkout and can't be published or edited.
- Audit actions `subscription.admin_grant` and `payment.recorded_offline`; ACL tasks `grant.offline`
  (*Approve Payments*) and `grant.complimentary` (*Manage Subscriptions*).
- Schema update 1.11.0.sql seeds the `offline` payment method (unpublished, no schema change).

### Changed
- A staff grant sends no "please pay" e-mail for its order (`OrderService::create()` accepts `announce => false`).

### Verified
- PHPUnit 422 tests, 2491 assertions on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.10.0 → 1.11.0 upgrade on Joomla 6.0.3: install test 162/162 (PHP 8.3) and 164/164 (PHP 8.5, with the
  new offline-method checks); live test 243/243.
- Clean install on Joomla 6.2.2: install test 162/162; live test 243/243. Grant form checked in the browser.

## [1.10.0] - 2026-12-12 (Payment receipts)

### Added
- A numbered PDF receipt for every successful payment (renewals included; zero-total orders get none), in the
  AsianPA J3 layout: logo, "Receipt REF. No.", date, payer name with member ID, affiliation, country, e-mail,
  a chargeable-items table, total with the amount in words, and a footer line. Numbers continue from the J3
  series (`001085` next) and are handed out under a database lock, so they never repeat.
- The receipt is e-mailed to the member automatically with the PDF attached (new `receipt` mail template).
- Members download receipts from My Orders and My Payments; staff get a Receipts list (search, date filter,
  download, resend e-mail) and receipt links on the order and payment pages.
- Options, new Receipts tab: on/off, "Receipt number starts at", logo, issuer lines, footer text and the names of
  the user fields for affiliation and country.
- A built-in PDF writer (standard fonts, JPEG/PNG logo, no external library). Characters outside Latin-1 print as
  `?`.
- The com_membership migration script imports the J3 receipts (`#__membership_invoices`, source `j3`, duplicate
  numbers imported once) and creates new numbered receipts for J3 subscriptions that were paid but never got one.
  It queues no e-mail.
- Schema update 1.10.0.sql (`#__jsm_receipts`, `#__jsm_sequences`).

## [1.9.0] - 2026-12-11 (Fixed plan expiry date)

### Added
- Year-based plans can have a fixed expiry date (day and month, for example 31 December), following the J3 rule:
  a new term ends on the next such date not yet passed plus (years - 1) more years, and renewals add whole years.
- Checkout shows "valid until" for plans with a fixed expiry date, and order items snapshot the fixed date.
- The com_membership migration script sets 31 December (from the J3 configuration) on migrated plans, and
  updates already-imported plans that have none.
- Schema update 1.9.0.sql (plans and order items gain fixed_end_month / fixed_end_day).

## [1.8.2] - 2026-12-11

### Fixed
- The admin Member and Order pages listed each payment with its plugin element (for example "twoctwop"), and
  the Subscription page did the same for renewal charge attempts. They now show the payment method title,
  such as "2C2P (card / QR / mobile banking)", as the Payments list already did. The plugin element is still
  shown if the method no longer exists.

## [1.8.1] - 2026-12-11

### Fixed
- The suspend button on the admin Subscription page read "Suspend member" although it suspends only that
  subscription. It now reads "Suspend subscription" (th-TH: "ระงับการใช้งานรายการนี้"). The Member page keeps
  "Suspend member".
- The dashboard Recent Transactions and Upcoming Expirations cards are now full width, stacked. Side by side,
  the transactions table overflowed and the Amount column was cut off at common laptop widths.

## [1.8.0] - 2026-12-11 (Plan user groups)

### Added
- **Joomla user groups per plan.** New `#__jsm_plan_usergroups` table and a *User Groups* tab on the plan form.
  Members with an entitled subscription (the same rule as content access, so a grace period still counts) are
  added to the plan's groups; when no entitled plan grants a group any more, it is removed.
  - Only groups mapped to at least one plan are ever removed. Every other group a user holds is left alone,
    and users without a JSM member row are never touched.
  - Groups that can log in to the administrator or administer the site (`core.login.admin`, `core.admin`)
    cannot be mapped.
  - `UserGroupSync` runs inside the transaction of each subscription or member status change, writes
    `#__user_usergroup_map` directly (idempotent, no user events or mail) and audits each member whose groups
    changed as `member.groups_sync`.
  - Saving a plan with a changed group set re-syncs, in the same transaction as the plan row, only the members
    it affects: those with an active or grace subscription on the plan and those holding an added or removed
    group. It is audited once as `plan.groups_change` (old and new groups, member totals). A refused group
    saves nothing, the plan row included.
  - The group picker hides groups with `core.admin` or `core.login.admin`; the server still refuses them.
- **Task routine `jsm.users.groups`** (*JSM - Sync user groups*) in `plg_task_jsm`, also on the Automation page:
  a safety net that reconciles every member in batches. Summary: `users`, `added`, `removed`; a sweep that
  changed anything writes one `member.groups_reconcile` audit row.
- English and Thai strings; `UserGroupSyncTest`; install test checks the new table and 26 foreign keys.

### Changed
- Version 1.8.0 for the package, component and all seven plugins. `sql/updates/mysql/1.8.0.sql` creates the
  table.
- `PlanService::save()` runs through the shared `TransactionRunner`, so it joins an open transaction.

## [1.7.0] - 2026-12-11 (2C2P payment gateway)

### Added
- **`plg_jsmpayment_twoctwop`**, a 2C2P payment plugin for the PGW Redirect API (4.3 or 4.5, sandbox or
  production). It sits beside the Stripe gateway, so both can be offered.
  - Payers use 2C2P's hosted page; the channels enabled on the account (card, QR, mobile banking, installments)
    can be narrowed with *Payment channels*.
  - Every request, answer and backend notification is an HS256 JWT signed with the merchant secret. JSM
    verifies it with its own small `Jwt` class, accepting only `HS256` and comparing in constant time.
  - A payment is marked paid only after the Payment Inquiry API confirms `respCode` `0000` and the merchant,
    invoice number, amount and currency all match. Notifications and the return page only trigger that check.
  - Declines keep the payment open until 2C2P's 20-minute window plus 15 minutes of grace have passed, since
    the payer can still retry on 2C2P's page; *Continue payment* returns there.
  - One-time payments only. Refunds are made in the 2C2P merchant portal and recorded in JSM with their
    reference.
- **Public return bounce** `task=return.receive`. Providers that send the payer back with a cross-site POST,
  which carries no session cookie, return here. It reads only the payment number from the query string, writes
  nothing, and redirects to *Payment result*.
- `GatewayCapabilities::$postReturn`, plus `PaymentContext::$expiresAt` and `$redirectUrl`. A hosted payment's
  checkout URL is now stored in its `instructions` JSON.
- Tests:
  - `TwoCTwoPGatewayTest` (26): JWT forgeries, requests, every respCode outcome, exact amounts, notifications;
  - `TwoCTwoPFlowTest` (5): paid exactly once, forged notification, wrong amount, decline and grace,
    recorded refund;
  - `LanguageTest::testPluginLanguagesMatchAndCoverTheirCode`, which checks English/Thai parity and used keys
    for every plugin;
  - a live test step for the return bounce, 2C2P notifications and publishing.

### Changed
- Version 1.7.0 for the package, component and all seven plugins. `sql/updates/mysql/1.7.0.sql` seeds the
  unpublished 2C2P payment method.
- A hosted gateway without a refund API (2C2P) now offers *Record refund*, which requires the provider's refund
  reference. Previously such payments could not be refunded in JSM.
- `LanguageTest` now also checks the plugins. The install test checks the 2C2P plugin, its method, its files
  and the rejection of an unconfigured notification.

### Verified
- PHPUnit 321 tests, 1949 assertions on PHP 8.5.13 and 8.3; PHPStan level 6 clean against Joomla 6.2.2.
- Real 1.6.0 → 1.7.0 upgrade on Joomla 6.0.3: install test 158/158 on PHP 8.3 and 8.5; live test 213/213.
- Clean install on Joomla 6.2.2: install test 156/156; live test 213/213.
- No real 2C2P payment was made. The adapter follows developer.2c2p.com, and the first production payment
  should be a small one.

## [1.6.0] - 2026-12-11 (Phase 7: reports, exports and release)

### Added
- **Reports page** (*Subscription Manager → Reports*, needs *View Reports*): revenue per currency (paid,
  refunded, net) for any period of whole days in the site time zone, by day or by month, by plan and by
  payment method; refunds made in the period; payments by status; subscription movements (activated,
  renewed, upgraded, downgraded, cancelled, grace, expired, suspended) and current subscriptions per plan;
  member figures (all, with access, suspended, new, paying).
- **CSV exports** of revenue by period, plan and method, and of payments, refunds, orders and subscriptions for
  the period. They need *View Reports* and *Export Data*, are POST with a CSRF token, audited as
  `report.export` before any data is sent, UTF-8 with BOM, protected against formula injection, sent as
  `no-store` attachments, and streamed 1,000 rows at a time.
- `ReportService` (`Services::get()->reports()`): one revenue definition shared with the dashboard, money
  summed in integer minor units, date ranges validated and converted from the site time zone to UTC.
- Tests: `ReportServiceTest` (10), `ManifestTest` (7: all 8 manifests, package contents, native plugins,
  schema version, installer gates), `LanguageTest::testEveryLiteralKeyIsDefined`; live test step for reports
  and exports (20 checks, including forged and token-less requests).
- [RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md).

### Changed
- Version 1.6.0 for the package, component and all six plugins; `sql/updates/mysql/1.6.0.sql` records the
  schema version (no schema change).
- 17 admin menu entries (new *Reports*).

### Fixed
- The install test's HTTP checks reported status 0 on PHP 8.3 (`$http_response_header` fallback); they now
  read headers with `stream_get_meta_data()` and pass on PHP 8.3 and 8.5.

### Verified
- Clean install on a freshly installed Joomla 6.2.2 (150 install-test checks, 202 live checks), real upgrade
  from 1.5.0 on Joomla 6.0.3 (153 and 202), PHPUnit 289 tests on PHP 8.3 and 8.5, PHPStan level 6.
## [1.5.0] - 2026-12-11 (Phase 6: renewals, scheduled tasks and notifications)

### Added
- **plg_task_jsm** (new, installed and enabled): eight Joomla Scheduled Tasks routines: *Check expired
  subscriptions*, *Process grace period*, *Send renewal reminders*, *Create renewal orders*, *Process automatic
  renewal charges*, *Clean expired payment sessions*, *Send notifications* and *Retry failed notifications*,
  each with an optional batch size. They run from Joomla's scheduler (lazy, web cron or
  `php cli/joomla.php scheduler:run`) and never depend on member traffic.
- **Task runner**: every run takes a per-routine MySQL lock (a parallel run is skipped, not doubled), is
  recorded in `#__jsm_task_runs` with its trigger (scheduler, cli, admin), counts and error, and is audited
  when it failed or changed something. Runs older than 90 days are pruned by the cleanup routine.
- **Manual and automatic renewal are separate paths.** A subscription renews *automatically* only when
  auto-renew is on, a payment method reference was saved at checkout, and that method's gateway supports
  off-session charges; otherwise it renews *manually*: JSM issues the renewal order, e-mails it, and the
  member pays by bank transfer, PromptPay or card. Bank transfer and PromptPay are always manual.
  Auto-renew status stays separate from subscription status; the admin subscription page shows the mode.
- **Automatic charging** (`RecurringGatewayInterface::chargeSaved`): charged `charge_lead_hours` before the end
  date; each attempt is a row in `#__jsm_charge_attempts` with a deterministic idempotency key
  (`jsm-renew-<sub>-<period end>-<n>`), so a repeated or crashed run can never charge twice. A provider that
  does not answer, or whose plugin is disabled meanwhile, is asked again with the same key for 20 hours, then
  counted as a failed attempt; a `payment_intent.*` webhook naming the payment number settles it meanwhile, or
  is kept as an unapplied charge for refund if it comes later. Processing charges are checked, never repeated.
- **Retry policy**: declines are retried after `renewal_retry_days` (default 1, 3 days; the last value
  repeats) up to *Maximum automatic charge attempts* per period. A permanent decline (expired, lost or stolen
  card, …), a bank asking the member to authenticate, or the last failed attempt stops auto-renew, deletes
  the saved reference and asks the member to pay the open renewal order.
- **Stripe adapter**: option *Save payment methods for automatic renewal*. Checkout then sets
  `setup_future_usage=off_session` (only for auto-renewing orders) and JSM keeps only
  `customer|payment_method` ids; renewals are off-session PaymentIntents with an `Idempotency-Key`;
  `payment_intent.*` webhooks are accepted.
- **Notifications**: 15 Joomla Mail Templates (*System → Mail Templates*, filter JSM), editable per language,
  English and Thai texts: new subscription (administrators), order created, renewal order, payment pending,
  confirmed, rejected, subscription activated, renewed, renewal reminder (manual and automatic variants),
  grace period started, expired, cancelled, automatic payment failed, automatic renewal stopped.
- **Notification queue** (outbox): e-mails are queued in the same transaction as the business change, with a
  unique dedupe key per event, and sent by the scheduled task in the recipient's language and time zone
  (dates read "2027-01-10 15:00 (UTC+07:00)"). Failures back off 5 minutes doubling to a day, then are
  abandoned after *Delivery attempts per e-mail*. Blocked users and invalid addresses are skipped.
- **Renewal reminders** once per threshold (`reminder_days`, default 7 and 1 days); a late run sends only the
  nearest one; none after cancelling at period end.
- Admin **Notifications** (history with status, attempts, last error, filters; *Send again* for failed,
  abandoned or skipped e-mails) and **Automation** (routines with their Joomla scheduled task, next and last
  run, *Run now*, recent runs, automatic charge attempts). Subscription page lists its charge attempts and
  e-mails.
- Options: reminder days, retry schedule, charge lead hours, e-mail on/off, administrator addresses, site URL
  for links in e-mails sent from the command line, delivery attempts.
- `WebhookEvent::clientReference` (optional): gateways may report the payment number an event refers to.
- Schema 1.5.0: `#__jsm_charge_attempts`, `#__jsm_task_runs`; `#__jsm_notifications` gains `locked_until`,
  `modified` and a related-record index.
- Tests: 271 unit and integration tests (renewal automation, retry policy, notification delivery, template
  parity, Stripe off-session charges); install test runs every routine twice through Joomla's
  `scheduler:run` (153 checks); live test gains 16 Phase 6 checks over HTTP (182).

### Changed
- Renewal orders stay payable until the grace period ends instead of the 72-hour unpaid-order expiry, so a
  manual renewal order is not cancelled and re-issued while the member still has access.
- *Maximum Renewal Attempts* now limits automatic charge attempts per billing period (it was not enforced
  before).
- Turning auto-renew off, or an administrator changing it, deletes the saved payment method reference.

### Security
- No card data is stored or sent through JSM; only provider ids. A charge with an unknown outcome is never
  reported as a decline, and while it is unconfirmed the member is told a payment is in progress instead of
  being able to cancel it and pay twice.
- Every e-mail tag is escaped in HTML mail; the administrator actions (*Run now*, *Send again*) need *Manage
  Subscriptions* and a CSRF token and are audited.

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
