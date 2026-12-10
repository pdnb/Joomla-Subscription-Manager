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
minimal `jt_users` stand-in. If MySQL can't be reached, they are skipped.

## Phase 1 coverage

| Area | Tests |
|---|---|
| Money: parsing, rounding, currency guard, rejection of invalid input | `MoneyTest` |
| Status transitions: no double activation, no revival of terminal states, revenue statuses | `StatusTransitionTest` |
| Timezone month boundaries | `DateRangeTest` |
| Output escaping and secret redaction | `JsmHtmlTest` |
| Dashboard figures on real rows: revenue exclusions, net refunds, site-timezone month, grace counted as active | `DashboardStatsServiceTest` |
| Audit log persistence, redaction, SQL injection stored literally, FK protection of history | `AuditLogServiceTest` |
| Member data isolation (no other user's rows; suspended member is not entitled; guest id rejected) | `MemberPortalServiceTest` |

Last run: 41 tests, 114 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
level 6 reports no errors.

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
3. Clean install: extension rows enabled, 18 InnoDB/utf8mb4 tables, 20 FKs, schema version, 4 admin menu
   entries, ACL asset, admin and site files including th-TH, and Web Asset registry entries.
4. HTTP: a guest opening the member page is redirected (via Joomla's SEF redirect) to the login with a
   return URL, and an unknown view returns 404.
5. Upgrade: a temporary build one patch version higher, with a probe migration. Checks that the schema
   version advances, the SQL is applied, data is kept and menus aren't duplicated.
6. Uninstall: removing `com_jsm` alone is blocked. Removing the package removes code, media and menus,
   keeps all 18 tables and their data, and shows the retention warning.
7. Reinstall over the retained data.

It exits with code 0 only if every check passes. Last run (2026-12-10, Joomla 6.0.3 / PHP 8.3.13 /
MySQL 8.4.13): **40 passed, 0 failed** with `--reset`, and 39 passed, 0 failed without it (the
reset-only check is skipped).

Also checked by hand in a browser: the logged-in member page shows the status and subscriptions, the
response is `no-store`, `com_jsm.site` CSS loads through the Web Asset Manager, and the page title is
correct without a menu item. The th-TH strings were checked for parse errors and key parity with en-GB,
but weren't viewed in the browser because the Thai language pack isn't installed on the test site.

Caveat: when you reinstall after an uninstall, Joomla records the schema version of the package you install.
Reinstall the same or a newer version than the one that created the tables.