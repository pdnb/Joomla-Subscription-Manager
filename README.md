# Joomla Subscription Manager (JSM)

A Joomla 6 extension package for memberships, subscription plans, billing, payments and content access
control. It is built on Joomla's own users, ACL, MVC, database, events, mail and Web Asset Manager, and it does
not modify Joomla core.

**Status: Phase 1 of 7 (Foundation) complete.** See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the
phase plan.

| Phase | Status |
|---|---|
| 1 Foundation and component | ✅ done |
| 2 Plans and members | planned |
| 3 Subscription lifecycle and checkout | planned |
| 4 Payment architecture and providers | planned |
| 5 Access control and content restriction | planned |
| 6 Renewal and notifications | planned |
| 7 Reports, testing and release | planned |

## What Phase 1 delivers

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
JOOMLA6_PATH=/path/to/joomla6 vendor/bin/phpstan analyse -c phpstan.neon.dist
```

## Documentation

[INSTALLATION](INSTALLATION.md) · [CONFIGURATION](CONFIGURATION.md) · [SECURITY](SECURITY.md) ·
[DATABASE_SCHEMA](DATABASE_SCHEMA.md) · [TESTING](TESTING.md) · [CHANGELOG](CHANGELOG.md) ·
[Compatibility](docs/COMPATIBILITY.md) · [Architecture](docs/ARCHITECTURE.md)

ADMIN_GUIDE, MEMBER_GUIDE, PAYMENT_INTEGRATION and API_DOCUMENTATION will be written in the phases that
build those features, so they never describe behaviour that doesn't exist yet.
