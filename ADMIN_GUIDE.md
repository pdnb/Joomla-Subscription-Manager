# Administrator Guide

This guide covers what exists in JSM 1.1.0 (Phases 1–2). Later phases add sections as they ship
subscriptions, payments, access rules, renewals and reports.

Open **Components → Subscription Manager**. The submenu has Dashboard, Plans, Members, Plan Categories and
Configuration.

## Plans

**Subscription Manager → Plans** lists every plan with its type, billing terms, price, the number of
subscribers currently entitled (active or in grace) and its access level.

* **Search** matches title or alias. Type `id:12` to jump to plan 12.
* **Filters**: status, plan type, category. Sort by any column heading.
* **Status actions** (publish, unpublish, archive, trash, check-in) need *Edit State*.

### Creating and editing a plan

| Field | Rules |
|---|---|
| Plan Type | Free, One-time, Monthly, Quarterly, Semi-annual, Annual, Lifetime, Custom interval |
| Price | Up to two decimals. Free plans must be 0; paid recurring and one-time plans must be above 0; lifetime may be 0 or more |
| Currency | Three-letter ISO code. Empty uses the default currency from Options |
| Every / Interval Unit | Only for *Custom interval*: 1–999 days, weeks, months or years. The preset types set this for you (Quarterly = every 3 months) |
| Duration (days) | Required for One-time (1–36500). Optional for Free (empty = unlimited) |
| Trial Days | 0–365, recurring plans only |
| Grace Days | 0–365, or empty to use the global grace period |
| Allow Auto-Renewal | Recurring plans only |
| Features | Up to 50 rows (title required, description optional). Empty rows are ignored |
| Status, Category, Access, Language, Ordering | Standard Joomla meaning. Access and Language decide who sees the plan on the site |

Fields that don't apply to the chosen type are hidden, and JSM clears them on save, so a monthly plan can't
carry a stray duration. Every save is validated on the server and recorded in the audit log with the old and
new values of each changed field.

**Price changes never rewrite history.** Orders keep a snapshot of the plan title, type, interval and price
at the time of sale. When a plan is in use, the edit form says how many order items and subscriptions refer
to it.

### Deleting a plan

Trash the plan, filter by *Trashed*, then **Delete**. A plan that any order or subscription refers to is
**never deleted**: JSM reports which plans were kept and why. Unpublish or archive those instead. Deletion
of an unused plan removes its features and is audited.

### Plan access rules

Linking a plan to articles, categories, downloads, menu items and modules is part of Phase 5 (access
control). The `#__jsm_plan_access` table already exists.

## Members

A member is a Joomla user with a JSM billing record. JSM never creates logins or stores passwords: name,
username, email, password and blocking all stay in **Users**.

**Subscription Manager → Members** lists members with their Joomla account, status, number of entitled
subscriptions, company and join date.

* **Search** matches name, username, email, phone or company; `id:5` finds member 5.
* **Filters**: member status (Active, Suspended, User deleted) and subscription (has / has no active
  subscription).
* **Export CSV** (needs *Export Data*) downloads the current filtered list. The file is UTF-8 with a BOM,
  spreadsheet-formula characters are neutralised, and each export is audited.

### Member record

Click a name to open the member page: Joomla account, status, billing profile, administrator notes,
subscriptions, payments and subscription history.

* **New** (needs *Manage Members*) links an existing Joomla user as a member. Most members are created
  automatically the first time they save their billing profile on the site.
* **Edit** changes the billing profile and the internal notes. Notes are never shown to the member.
* **Suspend** requires a reason. A suspended member keeps all data but is not entitled to anything until
  reactivated. **Reactivate** clears the suspension. Both are audited with the acting administrator.

Members can't be deleted, because orders, payments and invoices refer to them.

### When a Joomla user is deleted

The *System - JSM Subscription Manager* plugin (installed and enabled by the package) keeps the member row
and marks it **User deleted**. That state is final. The financial history stays intact and the event is
audited. If you disable the plugin, deleted users leave active-looking member rows behind.

## Permissions

Set them in **Options → Permissions** (or on a category). The relevant ones in this release:

| Permission | Allows |
|---|---|
| Access Administration Interface (`core.manage`) | Open JSM in the administrator. By default only *Administrator* and *Super Users* have it |
| Create / Edit / Edit State / Delete | Plan management |
| Manage Members (`jsm.member.manage`) | Add and edit members, suspend, reactivate |
| Export Data (`jsm.export`) | Member CSV export |

The *Manage Members* and *Export Data* permissions are not granted to any group by default except Super
Users. Grant them explicitly.
