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

Last run: 36 tests, 101 assertions, all passing on PHP 8.5.13 and PHP 8.3.13 with MySQL 8.4.13. PHPStan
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

To repeat on another Joomla 6 site: build, then run `php cli/joomla.php extension:install --path=<abs path to pkg_jsm.zip>`,
then `extension:remove <pkg extension_id>`.

Caveat: when you reinstall after an uninstall, Joomla records the schema version of the package you install.
Reinstall the same or a newer version than the one that created the tables.