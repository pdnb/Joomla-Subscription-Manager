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

Install, upgrade and uninstall on a live Joomla 6 site have **not** been run yet. See CHANGELOG.
