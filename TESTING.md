# Testing

```
composer install
vendor/bin/phpunit                         # all suites
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
JOOMLA6_PATH=/path/to/joomla6 vendor/bin/phpstan analyse -c phpstan.neon.dist
```

The integration tests create and drop the MySQL database named in `JSM_TEST_DB_NAME` (`phpunit.xml.dist`).
For safety, that name **must end in `_test`**. The tests load the real `install.mysql.utf8.sql` and use a
minimal `jt_users`, `jt_categories` (nested set), `jt_content`, `jt_menu`, `jt_modules` and `jt_viewlevels` stand-in. If MySQL can't be reached, they are skipped.

## 1.15.0 coverage (members by country and type)

* `tests/Unit/DonationDomainTest.php`: the country aliases (targets exist, lower-case keys, spacing and case, names
  deliberately not accepted).
* `tests/Integration/MemberCountryReportTest.php`: both scopes with exact counts per country and type, one row per
  member (which subscription counts), decoy custom fields, ordering, a missing field, both CSV exports and formula
  neutralisation.
* `tests/Live/acl-test.php` (Reports step) covers the card and the two exports over HTTP (not yet run for 1.15.0).

## 1.14.0 coverage (Unicode receipts)

* `tests/Unit/PdfDocumentTest.php`: Latin-1 documents embed nothing; per-run fallback; font subset checksum; Thai mark
  variants and `ActualText` for sara am; CID font choice; mixed widths; Thai and Chinese wrapping; document
  information; missing and damaged fonts.
* `tests/Unit/DonationDomainTest.php` (what is printable), `ReceiptLayoutTest.php` (a mixed-script receipt).
* `tests/Install/install-test.php` checks that the font files are installed (not yet run for 1.14.0).
* Placement of Thai marks can only be judged by eye: after touching `TextShaper`, render a receipt and look at it.

## 1.13.0 coverage (donations)

* `tests/Unit/DonationDomainTest.php`: Thai tax ID check digit, printable text, countries, limits, options, receipt layout.
* `tests/Integration/DonationTest.php`: form values to receipt through the 2C2P adapter with scripted answers
  (nothing is sent to 2C2P), receipt series, server-side validation, offered methods, ownership, closing and expiry,
  reports and the admin list.
* `tests/Install/install-test.php` and `tests/Live/acl-test.php` carry donation checks. Last run: upgrade from 1.12.0
  178/178 (Joomla 6.0.3), clean install 176/176 (6.2.2), live test 284/284 on both.

Another checkout can keep its own test database: set `JSM_TEST_DB_NAME` (it must end in `_test`).

## 1.11.0 coverage (grant a membership by hand)

| Area | Tests |
|---|---|
| Complimentary: member row created, fixed-date end, zero-total paid order with the reason, no payment, receipt or order mail, audited; reason required; free plan; renewal replaces an open renewal order | `AdminGrantTest` |
| Offline: succeeded `offline` payment with reference, note and staff member, charge transaction, receipt issued and mailed, groups synced, no "please pay" mail; any other amount refused with no rows left; free plan refused | `AdminGrantTest` |
| Renewal of an active fixed-date plan (+1 year), open renewal order paid instead of duplicated, renewal from expired by the fixed-date rule, another plan or a cancelled subscription starts a new one, open new order replaced | `AdminGrantTest` |
| Refusals (suspended member or subscription, archived or trashed plan, scheduled plan change, unknown user, plan or mode, payment in flight on a new or renewal order, duplicate reference); rollback after a mid-way failure (receipt insert blocked by a trigger) and after a refused fulfilment | `AdminGrantTest` |
| Offline method hidden from `methods()` and `availableMethods()`, refused by `setMethodState()`, `saveMethod()` and `start()`; offline payment refunded in two parts by recording the refund | `AdminGrantTest` |
| Grant ACL task map | `AclTest::testGrantTasksFollowTheMode` |
| Grant form needs a token and a permission, both modes over HTTP, renewal by a whole year, duplicate reference, payment page and hidden method | `tests/Live/acl-test.php` (Grant step) |

## 1.7.0 coverage (2C2P)

| Area | Tests |
|---|---|
| JWT round trip; wrong secret, tampered body, `alg=none` (with or without a signature), another algorithm, malformed tokens, empty secret and list payloads refused | `TwoCTwoPGatewayTest::testJwtRoundTrip`, `testJwtRejectsForgeries` |
| Configuration errors; capabilities (hosted, webhooks, `postReturn`, no refunds or recurring; zero-decimal currencies not offered); alphanumeric invoice number of at most 20 characters | `testConfigurationErrorsAndCapabilities`, `testInvoiceNumberIsAlphanumericAndShort` |
| Token request: signed JWT, server amount and currency, HTML-encoded description, return and notification URLs, filtered channels, locale, no `paymentExpiry`; host and version path per mode; refused, unsigned, forged or non-HTTPS answers throw | `testCreatesPaymentTokenWithServerAmount`, `testProductionHostAndVersion`, `testTokenFailuresThrow` |
| Inquiry: paid with references and exact amount (card number not stored); every respCode outcome; declines stay pending through the window plus grace; system error, foreign merchant or invoice throw; amounts exact or null, never rounded | `testPaidInquiry`, `testInquiryOutcomes` (11 cases), `testDeclineWithinGraceStaysPending`, `testInquiryProblemsThrow`, `testAmountsAreExactOrNull`, `testPaidWithWrongAmountReportsTheReportedAmount` |
| Notification verified and classified, same event id on retry; forged, foreign-merchant, malformed and unconfigured ones rejected; refund API not offered | `testNotificationIsVerifiedAndClassified`, `testForgedNotificationsAreRejected`, `testRefundIsNotOffered` |
| Through the real services: paid exactly once over three identical notifications (one inquiry), checkout URL and window stored; forged notification rejected without an inquiry; wrong amount audited and not paid; decline resumable, closed only after window and grace; refund recorded only with the portal reference and without calling 2C2P | `TwoCTwoPFlowTest` (5) |
| English/Thai parity and used keys for every plugin | `LanguageTest::testPluginLanguagesMatchAndCoverTheirCode` |
| Plan user group mapping, sync on every entitlement change, only managed groups removed, privileged groups refused, reconcile (1.8.0) | `UserGroupSyncTest` |
| Guest POST to the return bounce redirected to the result page; malformed number goes to the payment list; unconfigured, forged and unknown-invoice notifications; publishing and offering the method | `tests/Live/acl-test.php` (2C2P step) |

1.7.0 totals: **321 tests, 1949 assertions**, all passing on PHP 8.5.13 and 8.3.0; PHPStan level 6 clean
against the Joomla 6.2.2 source.

## Release verification (1.7.0, 2026-12-11)

| Site | Run | Result |
|---|---|---|
| Fresh Joomla 6.2.2 (`jsm-clean.test`) | `install-test.php --reset` (clean install, upgrade probe, uninstall, reinstall) | **156 passed, 0 failed** |
| same | `acl-test.php` | **213 passed, 0 failed** |
| Joomla 6.0.3 (`joomla.test`) | `install-test.php --reset --from=pkg_jsm_1.6.0.zip` (built from `c1bd13f`; real 1.6.0 → 1.7.0 upgrade), with PHP 8.3.13 and with PHP 8.5.13 | **158 passed, 0 failed** each |
| same | `acl-test.php` | **213 passed, 0 failed** |
| both | Extension records after the runs | `pkg_jsm`, `com_jsm` and 7 plugins at 1.7.0, enabled, linked to the package; schema 1.7.0 |

No real 2C2P payment is part of these runs: the adapter is tested against the documented request and answer
shapes with a scripted HTTP client.

## Phase 7 coverage

| Area | Tests |
|---|---|
| Inclusive local dates → UTC range; impossible dates, reversed ranges, SQL in a date and ranges over ten years refused; default period | `ReportServiceTest::testRangeIsInclusiveLocalDaysInUtc` |
| Revenue is net of refunds, per currency, dated by `paid_at` in the site zone (a payment at 18:00 UTC on 31 Dec counts for January in Bangkok); failed payments are not revenue; the dashboard agrees | `testRevenueIsNetOfRefundsPerCurrencyAndDatedInTheSiteZone` |
| Revenue by day and month fills every period of the range for each currency; unknown grouping refused | `testRevenueByPeriodFillsEveryPeriod` |
| Revenue by plan and by method; refunds dated when made, not when paid; payments by status include failed ones | `testRevenueByPlanMethodRefundsAndPaymentStatus` |
| Subscription movements, current subscriptions per plan, member figures | `testSubscriptionAndMemberFigures` |
| Every export has a header and rows of the header's width, only rows of the range, no token column; unknown type refused | `testExportsHaveAHeaderAndOnlyRowsOfTheRange` |
| A user named `=HYPERLINK(…)` is exported as text; no cell starts with a formula character | `testExportedCellsCannotRunAsFormulas` |
| Export controller: token, both permissions, audit | `testExportTypesAreAFixedList`, `AclTest` |
| 2,105 payments exported through keyset paging with none lost or repeated | `testLargeExportsArePagedWithoutLosingRows` |
| Money summed exactly in minor units | `testMoneyHelpersAreExact` |
| All 8 manifests well-formed, one version, `method="upgrade"`, GPL; package lists exactly the extensions that exist; plugins native (namespace, `services/provider.php`, `plugin` attribute = element); every listed file, folder and language file exists (en-GB and th-TH); every submenu view has a view class; newest update SQL = manifest version; no `ENUM`; installer PHP/Joomla gates match composer | `ManifestTest` |
| Every literal language key in component code and manifests is defined | `LanguageTest::testEveryLiteralKeyIsDefined` |
| Reports page and exports over HTTP (see the live test table) | `tests/Live/acl-test.php` |

Phase 7 totals: **289 tests, 1696 assertions**, all passing on PHP 8.5.13 and 8.3.13; PHPStan level 6 clean
against the Joomla 6.2.2 source.

## Release verification (1.6.0, 2026-12-11)

| Site | Run | Result |
|---|---|---|
| **Fresh Joomla 6.2.2** (official full package, SHA-256 checked against the release notes, installed with `installation/joomla.php install` into an empty database, served by nginx, mail routed to a local sink) | `install-test.php` clean install of `dist/pkg_jsm.zip`, then upgrade probe, uninstall and reinstall | **150 passed, 0 failed** |
| same | `acl-test.php` | **202 passed, 0 failed**, no mail sent |
| same | Extension records after the run | `pkg_jsm`, `com_jsm` and 6 plugins at 1.6.0, enabled, linked to the package; schema 1.6.0 |
| Joomla 6.0.3 (`joomla.test`) | `install-test.php --reset --from=pkg_jsm_1.5.0.zip` (real 1.5.0 → 1.6.0 upgrade), with PHP 8.3.13 and with PHP 8.5.13 | **153 passed, 0 failed** each |
| same | `acl-test.php` | **202 passed, 0 failed** |

The install test's HTTP helper read response headers through `$http_response_header`, which PHP fills only
when a function names it literally; on PHP 8.3 every HTTP check therefore saw status 0. It now uses
`stream_get_meta_data()`, which works on 8.3 and 8.4+ alike, and the test passes on both.

The PHP built-in web server is not suitable for these tests: Joomla computes a doubled `/index.php/index.php/`
base under it, for core pages as well. Use a real web server.
## Phase 6 coverage

| Area | Tests |
|---|---|
| Saved method kept only with auto-renew and only as a reference; cleared when auto-renew is turned off; mode becomes manual when the gateway stops supporting recurring charges | `RenewalAutomationTest` |
| Automatic charge once, 24 h before the end date, period continues from the old end date, deterministic idempotency key, reruns charge nothing, renewal and confirmation e-mails (no "pay your order" e-mail) | `RenewalAutomationTest` |
| Retry schedule 1 then 2 days, retry e-mail with the date in the member's time zone, not due before the retry date, stop after the last attempt (reference deleted, order left payable until grace end, stop e-mail, never charged again); permanent decline and authentication stop at once | `RenewalAutomationTest` |
| Provider unreachable: asked again with the same key, member blocked from paying twice meanwhile, failure after 20 h; gateway disabled mid-charge: not treated as a manual payment, same 20-hour rule; processing charge settled by a later run, never repeated; a provider event names the payment number and settles an unanswered charge (an unknown number links nothing), or, after JSM gave up, is kept as an unapplied charge for refund without reopening the payment | `RenewalAutomationTest` |
| Manual renewal: one renewal order payable until grace end, renewal-order e-mail, never charged, not re-issued after 72 h; reminders once per threshold, auto and manual wording, none after cancelling | `RenewalAutomationTest` |
| Expiry and grace routines separate, idempotent, notify once, every run recorded | `RenewalAutomationTest` |
| Delivery: back-off 5 then 10 minutes, abandon after the limit, send again, rendered tags and links; recipient language and time zone (Thai member in New York), dedupe, blocked users skipped, administrator recipients; notifications disabled | `RenewalAutomationTest` |
| Task runner: parallel run skipped (lock held by another connection), failure recorded and audited, lock released, unknown routine refused, every routine runs on a quiet site | `RenewalAutomationTest` |
| Setting lists, retry delays, reminder thresholds, back-off cap, date formatting with daylight saving, every event has a template whose texts use only its tags | `RenewalDomainTest` |
| Stripe: payment-intent events carry the payment number from metadata (checkout session events don't); checkout saves the method only when enabled and requested; saved reference only from valid ids; off-session PaymentIntent request with `Idempotency-Key`, no card data; declines (retryable, permanent, authentication), unknown outcomes raise instead of declining; renewal charge verified by its PaymentIntent and mode | `StripeCheckoutGatewayTest` |

Last run: 271 tests, 1332 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
level 6 reports no errors (the task plugin is analysed too). Install test: 153 checks (upgrade from a real
1.4.0 build, every routine run twice through Joomla's `scheduler:run`). Live test: 182 checks. A separate
manual run sent two queued e-mails through `scheduler:run` and Joomla's mailer to a local SMTP sink: subject
and body rendered from the language strings with tags filled, and a th-TH e-mail on a site without Thai fell
back to English.

## Phase 5 coverage

| Area | Tests |
|---|---|
| Unrestricted content open; article rule grants only mapped plans (guest, no plan, other plan, entitled, bypass); entitlements; 13 subscription/member states (active, inside/after grace, grace status, expired, cancelled, suspended, pending, future start, suspended or deleted member); blocked Joomla account; expiry by date without maintenance and per-plan grace of 0; category tree inheritance with nearest rule and article override; unpublished rules and rules without plans; menu and module rules; article modules matched by introduction; rule validation (type, resource, mode per type, open redirect, plans, preview length, duplicate) and audit | `AccessControlTest` |
| Downloads: served only to entitled members with the file in private storage; guests and other plans refused and logged; forged, upper-case, traversal and empty tokens 404; per-member limit; expired member and unpublished file refused; tampered storage path never opened; files with history can't be deleted; replaced files removed; a new download needs a file | `AccessControlTest` |
| Preview (plugin tags removed, escaped plain text, word cut), modes per resource type, decisions, on-site redirects (11 cases), download names (Thai marks kept, paths stripped), storage path pattern (6 bad paths) | `AccessDomainTest` |

Last run: 242 tests, 915 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
level 6 reports no errors (the content plugin is now analysed too). Install test: 114 checks (upgrade from a
real 1.3.0 build). Live test: 166 checks.

## Phase 4 coverage

| Area | Tests |
|---|---|
| PromptPay payloads match the reference implementation's published vectors (mobile, +66, dashes, national/tax ID, e-wallet, amount), CRC-16/CCITT-FALSE check value, invalid proxies and non-THB refused; PromptPay and bank gateways give QR/instructions with expiry and always answer *manual*; configuration errors | `PromptPayTest` |
| Stripe signature: valid, any v1, v0 ignored, wrong secret, tampered body, stale/future timestamp, missing parts, zero tolerance; key/mode/currency configuration; Checkout Session request (form fields, minor units, idempotency key, API version, expiry capped) and response checks (HTTP errors, non-JSON, live object in test mode, non-HTTPS URL); verification outcomes; webhook classification and mode mismatch; refunds | `StripeCheckoutGatewayTest` (fake `HttpClient`, no network) |
| Bank flow: slip → officer approval with exact amount → fulfilment, second approval refused; reject needs a reason and leaves the order payable; slip under review blocks a new payment; switching methods cancels the open one; IDOR on every member action; fake, non-uploaded and oversized slips refused; duplicate slip flagged; approval after the order was paid elsewhere keeps the money for refund without a second activation; provider payment paid only when reference, client reference, amount and currency match (four mismatch cases audited), officer approval refused, idempotent reconcile; open checkout blocks a second payment; late payment recorded as unapplied; provider outage; method publishing rules; expiry with slip grace | `PaymentServiceTest` |
| Webhooks: unknown/manual providers 404, forged signature 400 and logged without payload, 413, event re-verified with the provider, three deliveries processed once, unknown reference ignored, outage 500 then processed on redelivery; refunds: limits and reasons, manual partial and full, provider refund pending with reserved amount, mismatching refund event audited, confirmation applied once, failed refund releases the amount | `WebhookRefundTest` |
| Payment ACL map; en-GB/th-TH key parity and status keys present on the side that renders them | `AclTest`, `LanguageTest` |

Last run: 191 tests, 784 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
level 6 reports no errors. Install test: 99 checks (upgrade from a real 1.2.0 build). Live test: 95 checks.

## Phase 3 coverage

| Area | Tests |
|---|---|
| Interval arithmetic with month clamping and billing-day anchor, period ends per plan type, order-item snapshot round trip, proration (rounding down, capped to the period), coupon discounts and every rejection reason, coupon definition validation, settings clamping, entitlement | `BillingDomainTest` |
| A placed order is pending and grants nothing; a verified payment activates exactly once; pending, unverified, wrong-order, wrong-amount and wrong-currency payments never activate; the price snapshot survives plan edits; re-submitting is idempotent and a different choice replaces the open order; limited coupons are reserved, released and applied; free trial once per plan and never with a coupon; zero-total orders activate without payment; checkout guards (suspended member, hidden plan, already subscribed); orders scoped to their owner; unpaid orders expire, release the coupon and keep orders with a slip under review | `CheckoutServiceTest` |
| Early renewal stacks on the current period; the billing day survives short months; one-time plans renew by duration; grace → expiry and renewal from each state; cancel at period end keeps access until the end; upgrade proration and new period on payment; downgrade scheduled for the next renewal, withdrawable, with guards; auto-renew issues one order and gives up after repeated failures; auto-renew only where the plan allows it; admin suspend/resume/cancel with the stale-screen guard; a free trial converts through the renewal workflow; **every member action is refused on another member's subscription** | `SubscriptionLifecycleTest` |


## Phase 2 coverage

| Area | Tests |
|---|---|
| Plan validation per type (presets override input, custom interval, lifetime, one-time duration, price rules, trial/grace/state/access/language bounds, features, alias incl. Thai titles) | `PlanDefinitionTest` |
| Profile whitelist, field validation, member status transitions, CSV formula neutralisation, billing terms | `MemberDomainTest` |
| ACL task map: member tasks, export, unknown tasks denied, every action declared in `access.xml` | `AclTest` |
| Secret redaction does not hit ordinary words (`company`, `keyword`) | `JsmHtmlTest` |
| Plan create/update with features and field-level audit; duplicate alias; failed validation writes nothing; **price change leaves order snapshot untouched**; delete blocked when in use; unused delete; catalogue access/language/publish filtering; admin search, filters and injection-safe ordering | `PlanServiceTest` |
| `ensureMember` idempotency and user check; own-profile update ignores privileged columns; suspend/reactivate lifecycle and audit trail; user deletion is final; admin create; detail scoped to the member; member search/status/subscription filters; injection payloads | `MemberServiceTest` |

Last run: 82 tests, 256 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
level 6 (now including `plg_system_jsm`) reports no errors.

## Phase 1 coverage (still run)

| Area | Tests |
|---|---|
| Money: parsing, rounding, currency guard, rejection of invalid input | `MoneyTest` |
| Status transitions: no double activation, no revival of terminal states, revenue statuses | `StatusTransitionTest` |
| Timezone month boundaries | `DateRangeTest` |
| Output escaping and secret redaction | `JsmHtmlTest` |
| Dashboard figures on real rows: revenue exclusions, net refunds, site-timezone month, grace counted as active | `DashboardStatsServiceTest` |
| Audit log persistence, redaction, SQL injection stored literally, FK protection of history | `AuditLogServiceTest` |
| Member data isolation (no other user's rows; suspended member is not entitled; guest id rejected) | `MemberPortalServiceTest` |

Phase 1 baseline was 41 tests, 114 assertions.

## Live install verification (Joomla 6.0.3, PHP 8.3.13, MySQL 8.4.13, nginx), 2026-12-10

The test site is a local Laragon Joomla 6.0.3, set up with `php installation/joomla.php install`. The JSM
package was installed with `php cli/joomla.php extension:install --path=dist/pkg_jsm.zip`.

| Check | Result |
|---|---|
| Clean install | ✅ 18 `#__jsm_*` tables (utf8mb4_unicode_ci), schema version `1.0.0` recorded, 4 admin menu entries |
| Admin dashboard | ✅ Renders. With seeded rows it shows 1 member, 299.00 THB revenue, 1 pending payment, recent transaction and upcoming expiration lists |
| Plan Categories (com_categories) and Options | ✅ Both load. The custom ACL actions (e.g. Approve Payments) appear under Permissions |
| PHP warnings, notices, deprecations | ✅ None on JSM pages with error reporting at `maximum` |
| Upgrade 1.0.0 → 1.0.1 (throwaway probe build adding `sql/updates/mysql/1.0.1.sql`) | ✅ Migration applied, schema `1.0.1` recorded, data kept, menu items not duplicated |
| Remove `com_jsm` on its own | ✅ Blocked (`blockChildUninstall`) |
| Uninstall package | ✅ Code, media, menu items and asset removed. **All 18 tables and their rows kept.** The retention warning is shown |
| Reinstall over retained tables | ✅ Installs, and the dashboard shows the existing data again |

## Automated installation test

```
php tests/Install/install-test.php --joomla=D:/laragon/www/joomla --url=http://joomla.test \
    --php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe --reset [--from=<older pkg_jsm zip>]
```

`--from` installs an older package first, so the main install is a real upgrade from that release.

The script drives the Joomla CLI and checks the database, the deployed files and HTTP responses:

1. Build `pkg_jsm.zip`.
2. With `--reset`: uninstall, then **drop every `#__jsm_*` table**. Use this on a disposable test site only.
3. Clean install (or upgrade over existing tables): extension rows enabled, 22 InnoDB/utf8mb4 tables, 25
   FKs, schema version, 17 admin menu entries (1.6.0), the task plugin and 15 JSM mail templates (1.5.0), the 1.2.0 `pending_plan_id` column and its FK, ACL asset, `plg_system_jsm` installed and enabled, the
   `idx_catalog` index, admin, site and plugin files including th-TH, and Web Asset registry entries.
4. HTTP: a guest opening the member page is redirected (via Joomla's SEF redirect) to the login with a
   return URL, and an unknown view returns 404.
5. HTTP, public catalogue: seeded published, unpublished and Special-access plans. Guests see only the
   published public plan and its feature, prices render from decimal storage, the detail page works, hidden
   plans return 404, and the profile page sends guests to login.
6. Scheduled tasks (1.5.0): a Joomla scheduled task is created for each of the eight JSM routines and run
   twice with `php cli/joomla.php scheduler:run --id=…`; each run must exit OK and be recorded in
   `#__jsm_task_runs` with trigger `cli`.
7. Upgrade: a temporary build one patch version higher, with a probe migration. Checks that the schema
   version advances, the SQL is applied, data is kept, menus aren't duplicated, and an administrator-disabled
   plugin stays disabled.
8. Uninstall: removing `com_jsm` alone is blocked. Removing the package removes code, media, menus, the
   plugins and the JSM mail templates, keeps all 23 tables and their data, and shows the retention warning.
9. Reinstall over the retained data, after dropping `idx_catalog` (tables from 1.0.0) and the
   `pending_plan_id` column, index and FK (tables from 1.1.0): the install script restores all of them and
   the plugin is enabled again.

It exits with code 0 only if every check passes. Last Phase 6 run (2026-12-11, Joomla 6.0.3, MySQL 8.4.13):
**153 passed, 0 failed**, run with `--reset --from=pkg_jsm_1.4.0.zip`, a real 1.4.0 → 1.5.0 upgrade; the
reinstall step also drops the 1.5.0 tables and columns to check the repair.

Phase 3 run (2026-12-10, Joomla 6.0.3, MySQL 8.4.13,
PHP 8.3.13): **76 passed, 0 failed**, run with `--reset --from=pkg_jsm_1.1.0.zip` built from the Phase 2
commit, so it is a real 1.1.0 → 1.2.0 upgrade.

Previous Phase 2 run (2026-12-10, Joomla 6.0.3, MySQL 8.4.13):
**62 passed, 0 failed**, starting from a genuine **1.0.0 install** (built from the Phase 1 commit, with
the 1.0.0 schema) — so the run is a real 1.0.0 → 1.1.0 upgrade.

## Live ACL and integration test

```
php tests/Live/acl-test.php --joomla=D:/laragon/www/joomla --url=http://joomla.test \
    --php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe
```

Creates throwaway Manager, Administrator, Super User and two Registered users with random passwords through the
Joomla CLI, drives the real forms over HTTP with session cookies and CSRF tokens, checks the database, and
removes everything it created (users, members, plans, audit rows). Use a disposable site.

| Role | Checked |
|---|---|
| Registered member (site) | Profile form shown with `no-store`; whitelisted fields saved for the session user; injected `status`, `notes` and `user_id` ignored; no-token request rejected; invalid phone rejected; dashboard links |
| Manager | JSM admin pages return 403 (no `core.manage` by default) |
| Administrator without JSM actions | Member list visible; export button and suspend form hidden; forged export, suspend and edit requests refused |
| Super User | CSV export (BOM, audited); member detail; suspend with reason and actor, member then not entitled on the site; reactivate; plan created through the real Joomla form with preset interval, default currency, features and audit; invalid plan rejected; plan shown in the searchable list |
| Billing (Phase 3) | Coupon created through the admin form; checkout shows the server-computed price with `no-store`; order without a CSRF token rejected; forged `total`, `price`, `discount`, `status` and `user_id` ignored; the order stays pending and grants no membership; the coupon use is reserved; a second member gets 404 for the order and can't cancel, renew or cancel the subscription; an Administrator without *Manage Subscriptions* sees no lifecycle or maintenance controls and forged requests change nothing; the order page has no task besides cancel; the Super User sees the order in the list, the lifecycle form carries the version, and a maintenance run is audited; the member cancels their own unpaid order and the coupon is released; a free trial activates immediately; the member schedules and withdraws a cancellation |
| Access control (Phase 5) | Test articles, a category, a menu item and a module are created; the Super User adds the rules through the admin form (a rule redirecting to another site is refused; a Manager can't add one). Article in preview: guest and non-subscriber see introduction and notice, subscriber reads all; no leak through `tmpl=component&print=1`, `layout=edit`, `format=json/raw/feed`, the home page, the featured RSS feed (placeholder, no marker in links) or the Web Services API; Super User bypass. Category in full: guest to login, non-subscriber to plans, subscriber sees the listing; blog layout, RSS and Atom refused; article inherits the rule even with a wrong `catid`. Menu item hidden from guests and non-subscribers; its destination refused by Itemid, by query without Itemid and with the home Itemid. Module hidden. Page cache enabled: a guest after a subscriber gets no member content. Download uploaded through the admin form: stored outside the web root under a random name with checksum; subscriber downloads (attachment, octet-stream, `nosniff`, `no-store`); link without CSRF token, another member's request (IDOR, logged), guest, forged token and a path in the token refused; past end date and expired status lock articles, module, category and download at once, access returns when current again; limit of 2 enforced; every attempt logged; a download with history can't be deleted. All fixtures removed afterwards |
| Renewal and notifications (Phase 6) | The bank-transfer flow queued payment pending, confirmed and activation e-mails for the member's address (none sent during the request, no duplicate after a second approval). Notifications page lists them and links to Mail Templates. An Administrator without *Manage Subscriptions* sees no *Send again* or *Run now*, and forged requests change nothing; *Send again* without a token is refused; the Super User's *Send again* re-queues with fresh attempts and is audited. Automation page lists the routines and offers 9 *Run now* forms; an unknown routine is refused; *Run now* is recorded with trigger `admin`; the subscription page shows its e-mails. Nothing is sent: rows are skipped afterwards and removed |
| Reports and CSV exports (Phase 7) | The Super User sees the Reports page with export buttons; the payments export has a BOM and header, contains the payment approved in this run, is an `attachment` with `no-store`, has no token column, and is audited; the six other exports work; exports without a token, of an unknown type or with a malformed date are refused and leave no audit record; an invalid date on the page shows a warning and the default period. An Administrator without *View Reports* gets 403 on the page, and a forged export is refused and not audited |
| Joomla user deletion via com_users | Member row kept, flagged `user_deleted`, audited (plugin) |
| Every page fetched | No PHP warning, notice or deprecation in the HTML (the site runs with error reporting `maximum`) |

Last run (2026-12-11, 1.6.0, on the fresh Joomla 6.2.2 site and on Joomla 6.0.3): **202 passed, 0 failed** on each. Set `JSM_DUMP=<directory>` to keep
every HTTP response of a run for debugging.

Phase 3 browser check: the plan page's Subscribe / Start free trial button and the checkout page (trial
line, total, auto-renew option) as a logged-in member. The new admin screens were exercised through the
live HTTP test rather than viewed in the browser.

Also checked in the browser on the test site: Plans list, plan edit form (type-dependent fields, Features
tab, in-use notice), Members list and member detail in the administrator; plan listing and billing profile on
the site. No PHP warnings, notices or deprecations with error reporting at `maximum`, and nothing from JSM
in the Joomla error log.

Also checked by hand in a browser: the logged-in member page shows the status and subscriptions, the
response is `no-store`, `com_jsm.site` CSS loads through the Web Asset Manager, and the page title is
correct without a menu item. The th-TH strings were checked for parse errors and key parity with en-GB,
but weren't viewed in the browser because the Thai language pack isn't installed on the test site.

Caveat: when you reinstall after an uninstall, Joomla records the schema version of the package you install.
Reinstall the same or a newer version than the one that created the tables.