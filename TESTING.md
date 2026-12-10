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
minimal `jt_users`, `jt_categories` and `jt_viewlevels` stand-in. If MySQL can't be reached, they are skipped.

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
    --php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe --reset
```

The script drives the Joomla CLI and checks the database, the deployed files and HTTP responses:

1. Build `pkg_jsm.zip`.
2. With `--reset`: uninstall, then **drop every `#__jsm_*` table**. Use this on a disposable test site only.
3. Clean install (or upgrade over existing tables): extension rows enabled, 18 InnoDB/utf8mb4 tables, 20
   FKs, schema version, 6 admin menu entries, ACL asset, `plg_system_jsm` installed and enabled, the
   `idx_catalog` index, admin, site and plugin files including th-TH, and Web Asset registry entries.
4. HTTP: a guest opening the member page is redirected (via Joomla's SEF redirect) to the login with a
   return URL, and an unknown view returns 404.
5. HTTP, public catalogue: seeded published, unpublished and Special-access plans. Guests see only the
   published public plan and its feature, prices render from decimal storage, the detail page works, hidden
   plans return 404, and the profile page sends guests to login.
6. Upgrade: a temporary build one patch version higher, with a probe migration. Checks that the schema
   version advances, the SQL is applied, data is kept, menus aren't duplicated, and an administrator-disabled
   plugin stays disabled.
7. Uninstall: removing `com_jsm` alone is blocked. Removing the package removes code, media, menus and the
   plugin, keeps all 18 tables and their data, and shows the retention warning.
8. Reinstall over the retained data, after dropping `idx_catalog` to simulate tables from 1.0.0: the
   install script restores the index and the plugin is enabled again.

It exits with code 0 only if every check passes. Last Phase 2 run (2026-12-10, Joomla 6.0.3, MySQL 8.4.13):
**62 passed, 0 failed**, starting from a genuine **1.0.0 install** (built from the Phase 1 commit, with
the 1.0.0 schema) — so the run is a real 1.0.0 → 1.1.0 upgrade.

## Live ACL and integration test

```
php tests/Live/acl-test.php --joomla=D:/laragon/www/joomla --url=http://joomla.test \
    --php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe
```

Creates throwaway Manager, Administrator, Super User and Registered users with random passwords through the
Joomla CLI, drives the real forms over HTTP with session cookies and CSRF tokens, checks the database, and
removes everything it created (users, members, plans, audit rows). Use a disposable site.

| Role | Checked |
|---|---|
| Registered member (site) | Profile form shown with `no-store`; whitelisted fields saved for the session user; injected `status`, `notes` and `user_id` ignored; no-token request rejected; invalid phone rejected; dashboard links |
| Manager | JSM admin pages return 403 (no `core.manage` by default) |
| Administrator without JSM actions | Member list visible; export button and suspend form hidden; forged export, suspend and edit requests refused |
| Super User | CSV export (BOM, audited); member detail; suspend with reason and actor, member then not entitled on the site; reactivate; plan created through the real Joomla form with preset interval, default currency, features and audit; invalid plan rejected; plan shown in the searchable list |
| Joomla user deletion via com_users | Member row kept, flagged `user_deleted`, audited (plugin) |

Last run (2026-12-10): **40 passed, 0 failed**.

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