# Administrator Guide

This guide covers what exists in JSM 1.2.0 (Phases 1–3). Later phases add sections as they ship
subscriptions, payments, access rules, renewals and reports.

Open **Components → Subscription Manager**. The submenu has Dashboard, Plans, Members, Subscriptions, Orders,
Coupons, Plan Categories and Configuration.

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

## Subscriptions

**Subscriptions** lists every subscription with its member, plan, status, dates and auto-renew state. Filter
by status, plan, auto-renew state or *Ending soon* (7 or 30 days); search by name, e-mail or plan, or `id:12`.
A badge marks subscriptions with a scheduled plan change, and a note marks those that end at period end.

The subscription page shows the terms, trial, grace and next-billing dates, the scheduled plan (if any), the
subscription's orders and its full history (who did what, when, status and end-date changes, reason).

With *Manage Subscriptions* you can:

* **Suspend** an active or grace subscription (reason required). Access stops at once; the end date is kept.
* **Resume** a suspended subscription. If its end date has passed meanwhile, it becomes expired.
* **Cancel now** (reason required). Access stops at once and auto-renew is switched off. Members who only
  want to stop renewing use *Cancel* on the site instead, which keeps access to the end of the paid period.

If someone else changed the subscription after you opened the page, the action is refused; reload and try
again.

**Run Maintenance** (toolbar) expires unpaid orders past their payment window, moves subscriptions past
their end date into the grace period and then to *expired*, ends subscriptions cancelled at period end, and
issues renewal orders for auto-renewing subscriptions within the renewal lead time. It is safe to run any
time; each run is audited. Phase 6 runs it automatically from a scheduled task.

### How subscription dates work

* A new paid or free subscription starts when its order is fulfilled: on payment, or at once when the total
  is zero (free plan, trial, 100% coupon). Placing an order never starts it.
* Renewing early adds a full period to the current end date. Renewing during the grace period or after
  expiry starts a new period from the moment of payment.
* Monthly and yearly periods keep the billing day: a subscription ending 31 January renews to 28 (or 29)
  February and then 31 March.
* After the end date a subscription stays usable for the grace period (the plan's override, or the global
  setting) while a renewal can still be paid, then expires.
* **Upgrades** are charged now: the unused part of the current period is credited against the new plan's
  price and the member pays the difference. The new plan and a fresh period start when it is paid.
  **Downgrades** cost nothing now and take effect at the next renewal; nothing is refunded.

## Orders

**Orders** lists every order (number, member, plan, total, coupon, status, date). Filter by status and type
(new, renewal, upgrade, downgrade) or search by order number, name or e-mail.

The order page shows the **item as sold**: title, terms and price copied from the plan when the order was
placed. Editing the plan later never changes it. It also shows the discount and coupon, the payment window,
the payments made against the order, the IP address it was placed from and a link to its subscription.

Orders are marked paid **only by a verified payment** (see *Payments*). There is no mark-as-paid button. With *Manage Subscriptions* you can cancel an unpaid order (with an optional reason) unless a
payment for it is awaiting verification; this also releases its coupon use.

## Payments

**Payment Methods** lists the bank transfer, PromptPay and payment gateway methods. Configure each plugin
first (**System → Plugins**, type *jsmpayment*; the *Configure plugin* link goes there), then **Publish** the
method. A method whose plugin is disabled or missing settings can't be published, and the page tells you
what is missing. You can rename a method, add a description shown to payers and change the order. The
payment gateway's **webhook URL** is shown here for your provider dashboard. See
[PAYMENT_INTEGRATION.md](PAYMENT_INTEGRATION.md) for the provider setup.

**Payments** lists every payment (number, order, member, method, amount, refunded, status, provider
reference, date). Filter by status and method, or search by payment number, provider reference, order
number, name or e-mail. Payments **awaiting verification** are the payment officer's work queue.

The payment page shows the amount, method, what the payer was shown (bank details or QR), the slip, the
verification, the transactions (charges and refunds), the provider's webhook events and the audit trail.

**Verifying a manual payment** (*Approve Payments*): open the slip, check your bank statement for the exact
amount with the payment reference, then enter the **amount received** and approve. If the amount differs,
approval is refused: reject the payment with a reason the payer will see, or contact them. A warning appears
when the same slip file was uploaded for another payment. Approval activates the member's subscription at
once. Provider (gateway) payments can't be approved by hand; **Check status with provider** asks the
provider again.

**Refunds** (*Record Refunds*): for gateway payments JSM asks the provider and the refund stays *pending*
until confirmed; for bank and PromptPay payments you record a refund you have already transferred, with its
reference. A refund doesn't end the subscription; cancel it separately if access should end.

**Webhook Events** shows every notification received from providers, with its status (processed, ignored,
rejected, failed) and number of deliveries. *Rejected* means the signature or timestamp check failed.

## Coupons

**Coupons** (create, edit, publish and delete permissions) holds discount codes:

| Field | Notes |
|---|---|
| Code | 3–64 letters, digits, `-` or `_`; stored in upper case; members may type it in any case |
| Discount | A percentage (0–100) or a fixed amount in the coupon's currency |
| Valid from / until | Optional, in your timezone |
| Total uses / Uses per member | Optional limits. An unpaid order holds a use until it is paid, cancelled or expires |
| Minimum order amount | Optional |
| Plans | Optional; empty means every plan |

Coupons can't be combined with a free trial. Once a coupon has been used, its code, type, value and currency
are locked and it can't be deleted; unpublish it to stop new uses.

## Permissions

Set them in **Options → Permissions** (or on a category). The relevant ones in this release:

| Permission | Allows |
|---|---|
| Access Administration Interface (`core.manage`) | Open JSM in the administrator. By default only *Administrator* and *Super Users* have it |
| Create / Edit / Edit State / Delete | Plan and coupon management |
| Manage Subscriptions (`jsm.subscription.manage`) | Suspend, resume and cancel subscriptions; cancel unpaid orders; run maintenance |
| Manage Members (`jsm.member.manage`) | Add and edit members, suspend, reactivate |
| Export Data (`jsm.export`) | Member CSV export |
| Approve Payments (`jsm.payment.approve`) | View slips, approve or reject manual payments, check provider status |
| Record Refunds (`jsm.payment.refund`) | Refund payments |

The *Manage Members*, *Manage Subscriptions*, *Export Data*, *Approve Payments* and *Record Refunds* permissions are not
granted to any group by default except Super Users. Grant them explicitly.
