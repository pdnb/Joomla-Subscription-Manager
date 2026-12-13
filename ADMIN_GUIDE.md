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
| User Groups | Joomla groups members are put in while subscribed (1.8.0). Removed again when the subscription ends, never any group not chosen on a plan. Groups that can administer the site are refused. Saving a changed set re-syncs existing members at once |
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

Plans are linked to content in **Access Rules** and **Protected Downloads** (below).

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

### Granting a membership by hand

For members who paid outside the system (cash at a conference, a transfer to another account) or who should
get a membership free of charge (honorary members), use **Grant membership**: the toolbar button on *Members*
and *Subscriptions*, or the button on a member's page. It works for any existing Joomla user; a member record
is created if the user has none.

1. Choose the **user** and the **plan**. If the user already holds that plan (active, in grace or expired),
   the grant **renews** it; otherwise a new subscription starts. The page lists the user's current
   subscriptions.
2. Choose the type:
   * **Paid outside the system** (*Approve Payments*): type the **amount received**. It must equal the plan
     price exactly; part payments can't be recorded. An optional **reference** (receipt book number, transfer
     reference) can be used only once. JSM records a succeeded payment with the method *Recorded by staff
     (offline)*, issues a numbered receipt and e-mails it to the member, like any other payment.
   * **Complimentary** (*Manage Subscriptions*): a **reason** is required. The order total is 0, there is no
     payment and no receipt. Plans with price 0 can only be granted this way.
3. **Grant membership.** The end date can't be typed in: it follows the plan's rules, as for a normal
   payment (a fixed expiry date such as 31 December; renewing early adds whole years; renewing after expiry
   starts a new period). User groups, history, the audit log and notification e-mails work as usual.

A grant is refused (and nothing is saved) when the member or the subscription is suspended, the plan is
archived or trashed, a plan change is scheduled for the subscription's next renewal, an order of the
subscription has a payment waiting for verification (approve or reject that payment instead), or the
reference was already used. A paid-outside grant can later be refunded with **Record refund** on its payment
page. The offline method never appears under *Payment Methods* or at checkout.
## Plan choice on the registration form

The Joomla registration form gets an optional **Membership plan** list (added by the System - JSM plugin), showing the
published plans that guests can see in the current language. It depends on two options of **Users > Options**:

* **Allow User Registration** must be Yes, or there is no registration form. The plan page then hides its
  "Register to subscribe" button.
* **New User Account Activation** decides what happens next. *None*: the new user is signed in right after
  registering and sent to checkout for the chosen plan. *Self* or *Administrator*: the choice is stored on the member
  and the user is sent to checkout the first time they log in after activation. Users who chose no plan are
  not signed in automatically.

The choice is used once, expires after 30 days, and is ignored for suspended members or a plan the user already
holds. A plan id that is hidden, unpublished or archived is ignored without an error. The list is not shown when no
plan is visible to guests. Registration mails are Joomla's own and are not changed.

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

## Donations

Logged-in users can donate in USD through 2C2P and receive a numbered donation receipt.

To switch donations on:

1. In the 2C2P payment plugin, add `USD` to *Currencies* (for example `THB,USD`). Your 2C2P merchant account must
   accept USD.
2. In the component options, *Donations* tab, enable donations and set the smallest and largest amount, the amount
   buttons, the text above the form and the receipt footer.
3. Create a menu item of type *Donate*.

The **Donations** view shows a warning naming the reason when nobody can donate. It lists every donation with donor,
country, tax ID, amount, order status, payment method and receipt, filtered by date, status or a search over name,
e-mail, tax ID, receipt number and order number. The line above the table totals the paid donations of the filtered
list. *Export CSV* needs the *Export* permission.

A donation is also an order of type *Donation*, so approving a slip, recording a refund or recording money received
by hand works as for any order. Donation receipts are numbered in their own series (`D000001`), are issued even when
membership receipts are switched off, and are listed under **Receipts** (filter *Series*). The logo and issuer lines
are the ones of the *Receipts* options.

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

## Access Rules

**Access Rules** protects one article, category, menu item or module per rule. Choose the resource type, the
item, the **plans with access** and the **restriction**:

| Resource | Restriction | Visitors without access |
|---|---|---|
| Article | Full | See the notice instead of the article (no introduction) |
| Article | Preview | See the introduction (text before *Read More*), or the first *N* characters as plain text, then the notice |
| Category | Full | Can't open the category listing (sent to login or the plans page); every article in it and in its subcategories is locked |
| Category | Preview | Can browse the listing; articles show the preview |
| Menu item | Hide | Don't see the item in menus; its page is refused however it is reached |
| Menu item | Full | See the item, but its page is refused |
| Module | Hide | Don't see the module |

* Members with an active (or in-grace) subscription to **any** of the rule's plans have access. A rule
  without plans locks everyone out, except users with **Bypass Content Restrictions**.
* An article's own rule beats its category's rule; a subcategory's rule beats its parent's.
* **Notice** is plain text. Leave it empty for the default text with *View membership plans* (and *Log in*
  for guests).
* **Redirect to** sends visitors without access to a page of this site instead (`/path` or `index.php?…`).
  Other sites are refused.
* Only published rules apply. Changes apply on the next page load.
* Joomla's own **Access** level still applies first: a member-only rule can't make a *Special* article
  public.
* **Smart Search**: re-index (**Smart Search → Index**) after adding rules to existing articles. The index then
  holds only the preview of protected articles.
* Feeds show a placeholder for protected articles. Protected category feeds and other formats return 403.

## Protected Downloads

**Protected Downloads** holds files that only members of chosen plans may download.

1. **New**: title, file, description, **plans**, optional **downloads per member** (empty means unlimited).
2. The file goes to the private storage path (outside the web root) under a random name. The maximum size is
   set in **Options → Maximum Download File Size** (PHP's upload limits must allow it).
3. Members see the list on the *Protected Downloads* menu item. The download link works only for the logged-in
   member it was shown to.
4. The edit screen shows the latest 50 attempts: downloaded, refused, limit reached, with member, IP and time.

Choosing a new file on an existing download replaces it (the old file is removed). A download that has been
downloaded can't be deleted, so its log stays; unpublish or trash it instead.

## Renewals: manual or automatic

The subscription page shows how a subscription renews:

* **Automatic charge of the saved payment method** — auto-renew is on and the member paid with a gateway that
  can charge a saved method (Stripe with *Save payment methods for automatic renewal*). JSM charges it ahead of
  the end date and lists every attempt (status, code, provider reference) under *Automatic charge attempts*.
  Declines are retried on the configured schedule. A permanent decline, a bank asking the member to
  authenticate, or the last attempt failing turns auto-renew to *failed*, deletes the saved reference and
  e-mails the member to pay the renewal order.
* **Manual** — everyone else, including all bank transfer and PromptPay members. JSM issues the renewal order
  within *Renewal Lead Time* (for auto-renewing subscriptions), e-mails it, and sends reminders. The order stays
  payable until the grace period ends; you approve the slip as usual.

Auto-renew status is separate from the subscription status: a subscription can be *active* with auto-renew
*failed*.

## Notifications

**Subscription Manager → Notifications** lists every e-mail JSM queued: event, recipient, status, attempts,
last error and when it was sent. Statuses: *Queued*, *Sending*, *Sent*, *Failed* (retried automatically after
a back-off), *Abandoned* (gave up after *Delivery attempts per e-mail*) and *Skipped* (no valid address, or a
blocked user). Users with *Manage Subscriptions* can **Send again** a failed, abandoned or skipped e-mail; it is
queued with fresh attempts and the action is audited. The toolbar links to **Mail Templates**, where the
wording is edited.

## Automation

**Subscription Manager → Automation** shows the nine routines, the Joomla scheduled task each is attached to
(with its next run), and the last result. **Run now** (needs *Manage Subscriptions*) runs a routine
immediately; the result appears in *Recent runs*. If a routine says *Not scheduled*, create its task in
**System → Scheduled Tasks** (see [CONFIGURATION.md](CONFIGURATION.md#scheduled-tasks)). The page also lists
recent automatic charge attempts.

## Reports

Revenue in these reports is membership revenue. Donations have their own card (number, donors, gross, refunded, net,
average and totals by period) with two CSV exports. The payment, refund and order exports list everything.

**Subscription Manager → Reports** (needs *View Reports*). Pick a period (*From* and *To* are whole days in
the site time zone, both included, up to ten years) and group by day or month.

* **Revenue** is money actually received: paid payments dated by when they were paid. *Paid* is the amount
  paid, *Refunded* the part of those payments refunded so far, *Net revenue* the difference. Net revenue
  matches the dashboard. Each currency has its own line; currencies are never added together.
* **Refunds made in this period** counts refunds by the date they were made, so a January refund of a
  December payment lowers December's net revenue and appears in January's refunds.
* **Revenue by plan** uses the plan sold on the order (its title at the time of sale if the plan was renamed
  or deleted). **Revenue by payment method** groups by the payment plugin.
* **Payments by status** counts every payment created in the period, including failed and abandoned ones.
* **Subscriptions** shows the lifecycle events recorded in the period, and a snapshot of current active, grace,
  auto-renewing and pending subscriptions per plan.
* **Members**: all members, members with access now, suspended now, new in the period, and members who paid
  in the period.
* **Members by country and type** (1.15.0): see below.

**Export CSV** (needs *View Reports* and *Export Data*) downloads the report or its detail rows: revenue by
period, by plan or by method, payments, refunds, orders (created in the period) and subscriptions (that
overlapped the period). Dates in the files are UTC (columns end in `_utc`), amounts are plain decimals in the
row's currency. Every export is recorded in the audit log with the period and the type.

### Members by country and type

This card counts the members as they are **now**; the period at the top of the page does not apply to it.
Choose *Current members* (the default: active account with an active or in-grace subscription) or *All members*
(everyone with any subscription, expired and unpaid ones and suspended accounts included, deleted accounts left out).

* **Plan categories are the member type.** The plan type (monthly, annual, lifetime, …) is the billing
  interval, not the member type. Create categories under *Plan Categories* and assign each plan to one. Plans
  without a category are counted under *No category*.
* **Country** is the user custom field named in the options (*Country field*, default
  `country_of_citizenship`). English country names, two-letter codes and common other spellings (for example
  *United States of America* or *Korea, South*) are counted together. Any other text is listed as typed and
  marked *(not a recognised country)*; correct it in the user's profile. An empty value is *Not given*.
* Each member is counted **once**, under the plan category of the current subscription that runs longest
  (lifetime first), otherwise of the latest one.

Two exports (*View Reports* and *Export Data*, audited): **counts** (`country_code, country, type, members`)
and the **member list** (one row per member with name, e-mail, country, type, plan, subscription and account
status, end and member-since dates in UTC; the end is empty for lifetime and for subscriptions never started).
The member list holds personal data: handle the file accordingly.

**After migrating from com_membership (AsianPA):** the migration leaves every plan without a category. Once,
create the categories *Regular* and *Student* under *Plan Categories*, then assign the six Regular plans to
*Regular* and the six Student plans to *Student*.

## Permissions

Set them in **Options → Permissions** (or on a category). The relevant ones in this release:

| Permission | Allows |
|---|---|
| Access Administration Interface (`core.manage`) | Open JSM in the administrator. By default only *Administrator* and *Super Users* have it |
| Create / Edit / Edit State / Delete | Plan, coupon, access rule and download management |
| Manage Subscriptions (`jsm.subscription.manage`) | Suspend, resume and cancel subscriptions; cancel unpaid orders; run maintenance; grant a membership free of charge |
| Manage Members (`jsm.member.manage`) | Add and edit members, suspend, reactivate |
| View Reports (`jsm.reports.view`) | Open the Reports page |
| Export Data (`jsm.export`) | Member CSV export; report exports also need *View Reports* |
| Approve Payments (`jsm.payment.approve`) | View slips, approve or reject manual payments, check provider status; grant a membership paid outside the system |
| Record Refunds (`jsm.payment.refund`) | Refund payments |
| Bypass Content Restrictions (`jsm.access.bypass`) | Read protected content and download protected files without a subscription (editors, support). Super Users always can |

The *Manage Members*, *Manage Subscriptions*, *View Reports*, *Export Data*, *Approve Payments*, *Record Refunds* and *Bypass Content Restrictions* permissions are not
granted to any group by default except Super Users. Grant them explicitly.
