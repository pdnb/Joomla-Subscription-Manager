# Changelog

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
