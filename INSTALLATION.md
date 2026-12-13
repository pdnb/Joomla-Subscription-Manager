# Installation

## Requirements

* Joomla 6.0 or later (6.x only; the installer refuses 5.x and 7.x)
* PHP 8.3 or later
* MySQL 8.0+ or MariaDB 10.4+ with InnoDB

## Install

1. Build the package with `php build/build.php`, or use a released `pkg_jsm.zip`.
2. In Joomla, go to **System → Install → Extensions** and upload `pkg_jsm.zip`.
3. Open **Components → Subscription Manager**.
4. Open **Options** and set the default currency and grace period. Under **Permissions**, grant
   **Approve Payments** only to your payment officers' group.
5. Configure the payment plugins and publish the methods you want (see
   [PAYMENT_INTEGRATION.md](PAYMENT_INTEGRATION.md)). The package installs and enables the three
   `jsmpayment` plugins, but every payment method starts unpublished.
6. Create the JSM routines in **System → Scheduled Tasks** and run Joomla's scheduler from cron (see
   [CONFIGURATION.md](CONFIGURATION.md#scheduled-tasks)). Without them, subscriptions don't expire,
   renewals aren't charged and e-mails stay queued.

## Upgrade

Install the newer `pkg_jsm.zip` over the existing one. `method="upgrade"` keeps your data. Joomla runs every
`sql/updates/mysql/<version>.sql` newer than the recorded schema version. Check the result in
**System → Database**.

**1.0.0 → 1.1.0** adds the plan-catalogue index (`1.1.0.sql`) and installs the *System - JSM Subscription
Manager* plugin, enabled automatically because it is new. On later upgrades the package never re-enables the
plugin if you disabled it. Verified on a live Joomla 6.0.3 site (see TESTING.md).

**1.1.0 → 1.2.0** adds `#__jsm_subscriptions.pending_plan_id` with its index and foreign key (`1.2.0.sql`),
the Subscriptions, Orders and Coupons admin menus and two options (*Renewal Lead Time*, *Maximum Renewal
Attempts*). A reinstall over tables retained from 1.1.0 adds the column in the install script. Verified as a
real 1.1.0 → 1.2.0 upgrade on a live Joomla 6.0.3 site.

**1.2.0 → 1.3.0** adds payment columns and the refund idempotency key (`1.3.0.sql`), seeds three unpublished
payment methods, installs the bank, PromptPay and payment gateway plugins (enabled because they are new), and
adds the Payments, Payment Methods and Webhook Events menus. Uninstalling removes the plugins but keeps all
payment records. Verified as a real 1.2.0 → 1.3.0 upgrade on the local Joomla 6.0.3 site.

**1.3.0 → 1.4.0** adds the protected download tables (`1.4.0.sql`), installs the *Content - JSM Subscription
Manager* plugin (enabled because it is new), adds the Access Rules and Protected Downloads menus, the *Bypass
Content Restrictions* permission and the *Maximum Download File Size* option. A reinstall over tables retained
from 1.3.0 creates the missing tables. Verified as a real 1.3.0 → 1.4.0 upgrade on the local Joomla 6.0.3
site.

**1.4.0 → 1.5.0** adds the charge attempt and task run tables and notification queue columns (`1.5.0.sql`),
installs the *Task - JSM Subscription Manager* plugin (enabled because it is new), registers 15 mail templates,
and adds the Notifications and Automation menus and the renewal and notification options. Create the
scheduled tasks after upgrading. A reinstall over tables retained from 1.4.0 creates the missing tables and
columns. Verified as a real 1.4.0 → 1.5.0 upgrade on the local Joomla 6.0.3 site, including every routine run
through `scheduler:run`.

**1.5.0 → 1.6.0** adds the Reports page and CSV exports. No schema change (`1.6.0.sql` only records the
version); one new admin menu entry. Grant *View Reports* (and *Export Data* for exports) to the groups that
need them. Verified as a real 1.5.0 → 1.6.0 upgrade on the local Joomla 6.0.3 site, and as a clean install on a
freshly installed Joomla 6.2.2 site.

**1.6.0 → 1.7.0** adds the *JSM Payment - 2C2P* plugin. It is installed and enabled because it is new, and its
payment method is seeded unpublished (`1.7.0.sql`; no schema change). Enter the 2C2P merchant ID and secret
key in the plugin, then publish the method under *Payment Methods* (see PAYMENT_INTEGRATION.md). Verified as a
real 1.6.0 → 1.7.0 upgrade on the local Joomla 6.0.3 site, and as a clean install on Joomla 6.2.2.

**1.14.0 → 1.15.0** adds the *Members by country and type* report and its two CSV exports. No schema change
(`1.15.0.sql` only records the version). Assign plans to plan categories to get the member types (see
ADMIN_GUIDE.md).

## Uninstall: data is retained

Uninstalling the package removes code, menus and options, but **it does not drop any `#__jsm_*` table**. JSM
ships no uninstall SQL, so orders, payments, transactions, invoices and audit logs survive. If you reinstall,
JSM uses the same tables again. Reinstall the same or a newer version than the one that created them:
Joomla records the schema version of the package you install without running the update files, so the
component's install script repairs known structural differences in retained tables (for example the 1.1.0
plan-catalogue index).

### Destructive cleanup (irreversible)

Only do this after you have exported and archived your financial records, and only if your legal and
accounting retention obligations allow it. Back up the database first, then run this in your SQL client
(replace `jos_` with your prefix):

```sql
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS jos_jsm_audit_logs, jos_jsm_webhook_events, jos_jsm_notifications, jos_jsm_invoices,
  jos_jsm_access_rules, jos_jsm_coupon_usages, jos_jsm_transactions, jos_jsm_payments, jos_jsm_order_items,
  jos_jsm_orders, jos_jsm_coupons, jos_jsm_subscription_history, jos_jsm_subscriptions, jos_jsm_payment_methods,
  jos_jsm_members, jos_jsm_plan_access, jos_jsm_plan_features, jos_jsm_plans;
SET FOREIGN_KEY_CHECKS = 1;
DELETE FROM jos_schemas WHERE extension_id NOT IN (SELECT extension_id FROM jos_extensions);
```

Also delete the private storage folder (see CONFIGURATION.md), which holds payment slips.
