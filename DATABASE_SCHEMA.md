# Database Schema (v1.15.0)

The source of truth is [src/com_jsm/admin/sql/install.mysql.utf8.sql](src/com_jsm/admin/sql/install.mysql.utf8.sql).
Every table uses InnoDB and utf8mb4_unicode_ci. DATETIME values are UTC. Money is stored as `DECIMAL(15,2)`
with a `CHAR(3)` currency. Status columns are `VARCHAR(32)`, validated by PHP enums.

| # | Table | Purpose | Key constraints |
|---|---|---|---|
| 1 | `#__jsm_plans` | Plan definitions: type, price, interval, trial, lifetime, grace override | UNIQUE alias; `catid` → com_categories; `idx_catalog (state, access, language, ordering)` (1.1.0) |
| 2 | `#__jsm_plan_features` | Feature bullet list per plan | FK plan CASCADE |
| 3 | `#__jsm_plan_access` | Which plans grant which resource (article, category, download, menu, module) | UNIQUE (plan, type, resource); FK plan CASCADE |
| 4 | `#__jsm_members` | Billing and profile extras, 1:1 with `#__users` | UNIQUE user_id (no FK to `#__users`, by design) |
| 5 | `#__jsm_orders` | Orders: new, renewal, upgrade, downgrade, donation (1.13.0; `member_id` is NULL and there is no order item) | UNIQUE order_number; FK member, subscription, coupon, method RESTRICT |
| 6 | `#__jsm_order_items` | **Price and plan snapshot** at order time | FK order, plan RESTRICT |
| 7 | `#__jsm_subscriptions` | Subscription state. `status` and `auto_renew_status` are separate columns. `version` is used for optimistic locking. `pending_plan_id` (1.2.0) holds a scheduled downgrade. | FK member, plan, pending plan RESTRICT |
| 8 | `#__jsm_subscription_history` | Every state change, with actor and reason | UNIQUE (payment_id, action) blocks duplicate activation from one payment |
| 9 | `#__jsm_payments` | Payment attempts, slip metadata, verification | UNIQUE payment_number, idempotency_key, (provider, provider_reference) |
| 10 | `#__jsm_transactions` | Money movements: charge, refund, adjustment, chargeback | UNIQUE (provider, provider_reference, type) |
| 11 | `#__jsm_payment_methods` | Enabled methods, mapped to plugins | UNIQUE plugin |
| 12 | `#__jsm_coupons` | Percent or fixed discounts, date window, limits, applicable plans (JSON) | UNIQUE code |
| 13 | `#__jsm_coupon_usages` | Reserved, applied or released usage per order | UNIQUE (coupon, order) |
| 14 | `#__jsm_access_rules` | Restriction mode (full, preview, hide), preview length and message per resource | UNIQUE (type, resource) |
| 15 | `#__jsm_downloads` | Protected files (1.4.0): title, public `file_token`, private `stored_path`, original name, MIME type, size, SHA-256, per-member `download_limit` | UNIQUE file_token; plans in `#__jsm_plan_access` (type `download`) |
| 16 | `#__jsm_download_logs` | Every download attempt (1.4.0): user, status `served`/`denied`/`limit`, reason, IP, user agent | FK download RESTRICT |
| 17 | `#__jsm_invoices` | Issued invoices with a billing snapshot | UNIQUE invoice_number, (order, payment) |
| 18 | `#__jsm_notifications` | Outgoing mail queue and history (1.5.0: claim lock, related-record index): event, template, language, recipient, tags (JSON), status, attempts, next attempt, last error | UNIQUE dedupe_key; `idx_related (related_type, related_id)` |
| 19 | `#__jsm_webhook_events` | Raw provider events for replay protection and audit | UNIQUE (provider, event_id) |
| 20 | `#__jsm_audit_logs` | Append-only audit trail (secrets redacted) | Indexed by entity, action and created |
| 21 | `#__jsm_charge_attempts` | Automatic renewal charges (1.5.0): subscription, period end, attempt number, order, payment, provider, idempotency key, status, retryable, error code, provider reference and reduced response | UNIQUE (subscription, period_end, attempt_no), UNIQUE idempotency_key; FK subscription, order, payment RESTRICT |
| 22 | `#__jsm_task_runs` | Scheduled routine history (1.5.0): routine, trigger (`scheduler`, `cli`, `admin`), status (`running`, `ok`, `failed`, `skipped`), summary counts (JSON), error, start and finish; pruned after 90 days | `idx_routine_started` |
| 23 | `#__jsm_plan_usergroups` | Joomla user groups granted by a plan (1.8.0). A member is kept in the union of the groups of their entitled plans; only groups mapped to some plan are ever removed | UNIQUE (plan, group); FK plan CASCADE; no FK to `#__usergroups` (core table, stale ids ignored) |
| 24 | `#__jsm_receipts` | Numbered payment receipts (1.10.0): `receipt_number` (printed, e.g. `001085`), numeric `seq`, `payment_id` (NULL for some imported J3 receipts), order, user, `issued_on` (date in the site time zone), `source` (`jsm`, `j3` = from com_membership), a frozen snapshot of what was printed (payer name, affiliation, e-mail, country, description, amount, currency), `emailed_at`; since 1.13.0 `series` (`membership`, `donation`) and, on donation receipts, `payer_tax_id` and `payer_address` | UNIQUE receipt_number, (series, seq), payment_id; FK order, payment RESTRICT; indexes user, order, issued_on |
| 25 | `#__jsm_sequences` | Named counters (1.10.0). The `receipt` row holds the last receipt number handed out and is locked `FOR UPDATE` inside the payment transaction; `donation_receipt` (1.13.0) does the same for donation receipts | PK name |
| 26 | `#__jsm_donations` | One row per donation order (1.13.0): donor `user_id`, `payment_id` (NULL until paid), and what the donor typed: `donor_name`, `donor_country` (ISO alpha-2), `tax_id` (Thai donors only), `address`, `amount`, `currency` | UNIQUE order_id, payment_id; FK order, payment RESTRICT; indexes user, created |

1.14.0 and 1.15.0: no schema change.

### 1.13.0 additions

* `#__jsm_donations` (above); 30 foreign keys in total.
* `#__jsm_receipts`: `series`, `payer_tax_id`, `payer_address`; the UNIQUE key on `seq` alone is replaced by one on
  (`series`, `seq`), so each series counts on its own.
* `#__jsm_orders.member_id` accepts NULL: a donor need not be a member.

### 1.12.0 additions (registration plan)

* `#__jsm_members.signup_plan_id` (`int unsigned NULL`) and `signup_plan_at` (`datetime NULL`, UTC): the plan a visitor
  picked on the Joomla registration form. It is cleared when used at the first login, and ignored (and cleared)
  once it is older than 30 days. No foreign key: a plan deleted since then is simply not offered. Audit action
  `member.signup_plan` (actor: the new user). `script.php` repairs both columns on retained tables.

### 1.11.0 additions

* No schema change. The payment method `offline` ("Recorded by staff (offline)", unpublished, ordering 99) is seeded
  by `1.11.0.sql` and the install SQL. It has no plugin: it labels the `#__jsm_payments` rows that
  `PaymentService::recordOffline()` writes for money staff received outside the system (`provider` = `offline`,
  `provider_reference` = the optional staff reference, UNIQUE per provider, `status` = `succeeded`,
  `verified_by` = the staff member, `verification_note` = their note, `instructions` = `{"type":"offline","display":[]}`).
  `PaymentService::methods()` skips it, so it is never listed, offered at checkout or published.
  Audit actions: `subscription.admin_grant` (entity subscription), `payment.recorded_offline`.

### 1.10.0 additions

* `#__jsm_receipts` and `#__jsm_sequences` (above); 28 foreign keys in total. `ReceiptService` issues one receipt per
  successful payment with an amount above zero, inside the fulfilment transaction. Next number =
  `max(counter, receipt_start - 1) + 1`, formatted `%06d`; a rolled-back payment hands its number back. The printed
  values are frozen, so later profile or plan edits never change an issued receipt. Imported J3 receipts
  (`source = j3`) keep their J3 number; the migration also sets the counter to the highest `seq`.
  Audit actions: `receipt.issued`, `receipt.resend`.

### 1.8.0 additions

* `#__jsm_plan_usergroups` (above); 26 foreign keys in total. `UserGroupSync` writes `#__user_usergroup_map`
  inside the transaction of each subscription or member status change (hooked in `SubscriptionHistory::record()`
  and `MemberService`), so a rollback reverts group changes too. Groups with `core.admin` or `core.login.admin`
  can't be mapped. Audit actions: `member.groups_sync` (one member's groups changed by a status change),
  `plan.groups_change` (entity plan; one row per saved mapping change, old/new `groups` plus `users`, `added`,
  `removed` of the members re-synced) and `member.groups_reconcile` (no entity; one row per reconcile sweep that
  changed anything, with the same totals).

### 1.5.0 additions

* `#__jsm_charge_attempts` and `#__jsm_task_runs` (above); 25 foreign keys in total.
* `#__jsm_notifications.locked_until` (a sender's claim; expired claims are taken over) and `modified`;
  `status` values `queued`, `sending`, `sent`, `failed`, `abandoned`, `skipped`. Dedupe keys are built from the
  event and the state that caused it, e.g. `payment_confirmed:<payment id>`,
  `renewal_reminder:<sub>:<end date>:<days>`.
* `#__jsm_charge_attempts.status` values: `pending` (called, no answer yet), `processing`, `succeeded`,
  `failed`, `requires_action`, `error`, `cancelled` (withdrawn before the call). The payment created for an
  attempt has `instructions.type = automatic`.
* `#__mail_templates` rows for `com_jsm.*` (15, language `''`) are registered on install and update and
  removed on uninstall; JSM data tables are kept as before.

### 1.4.0 additions

* `#__jsm_downloads` and `#__jsm_download_logs` (above). `stored_path` is relative to the private storage
  path and must match `downloads/YYYY/MM/<32 hex>.bin`; anything else is refused before the file system is
  touched. A download that has log rows can't be deleted (unpublish or trash it).
* `#__jsm_access_rules.restriction_mode` values: `full`, `preview` (articles, categories), `hide` (menu items,
  modules). `resource_type` values: `article`, `category`, `menu`, `module`. `#__jsm_plan_access` also holds
  `download` rows.

### 1.3.0 additions

* `#__jsm_payments.instructions` (text): JSON with the instruction type (`redirect`, `instructions`, `qr`)
  and the display data shown to the payer (bank details, QR payload). No secrets.
* `#__jsm_transactions.idempotency_key` (varchar 64, UNIQUE `idx_idempotency`): key sent to the provider
  for a refund. `note` (varchar 500): reason, officer note or provider failure reason. `modified`
  (datetime).
* Seeded `#__jsm_payment_methods` rows `bank`, `promptpay` and `gateway` (unpublished); `twoctwop` since 1.7.0 and `offline` (not a plugin) since 1.11.0.
* Transaction `status` values: `succeeded`, `pending`, `failed`, `unapplied` (money received for a closed
  payment, to be refunded). Webhook event `status`: `received`, `processed`, `ignored`, `rejected`,
  `failed`.

## Revenue definition

Recognised revenue = `SUM(amount - refunded_amount)` over `#__jsm_payments` whose status is `succeeded` or
`partially_refunded`, grouped by currency and dated by `paid_at`.

The reports (1.6.0, `ReportService`) use the same net figure. They also show gross (`SUM(amount)`) and
refunded (`SUM(refunded_amount)`), and for those include fully `refunded` payments too, whose net is zero; so
gross − refunded = the net above. Periods are calendar days or months in the site time zone, converted to UTC
ranges on `paid_at`. Amounts are summed as integers in minor units, never as floats.

## Migrations

| Version | File | Change |
|---|---|---|
| 1.0.0 | `1.0.0.sql` | Baseline (no-op) |
| 1.1.0 | `1.1.0.sql` | `ALTER TABLE #__jsm_plans ADD INDEX idx_catalog (state, access, language, ordering)` for the public plan listing |
| 1.2.0 | `1.2.0.sql` | `#__jsm_subscriptions.pending_plan_id` with `idx_pending_plan` and FK `fk_jsm_subscriptions_pending_plan` → plans (RESTRICT); 21 foreign keys in total |
| 1.3.0 | `1.3.0.sql` | `#__jsm_payments.instructions`; `#__jsm_transactions.idempotency_key` (UNIQUE `idx_idempotency`), `note`, `modified`; seeds the `bank`, `promptpay` and `gateway` payment methods (`INSERT IGNORE`) |
| 1.4.0 | `1.4.0.sql` | `#__jsm_downloads`, `#__jsm_download_logs` |
| 1.5.0 | `1.5.0.sql` | `#__jsm_notifications.locked_until`, `modified`, `idx_related`; `#__jsm_charge_attempts`; `#__jsm_task_runs` |
| 1.6.0 | `1.6.0.sql` | None (comments only). Reports read existing tables; the file makes `#__schemas` record 1.6.0 |
| 1.7.0 | `1.7.0.sql` | Seeds the unpublished `twoctwop` row in `#__jsm_payment_methods` (2C2P plugin). No schema change |
| 1.8.0 | `1.8.0.sql` | `#__jsm_plan_usergroups` (plan to Joomla user group mapping), FK `fk_jsm_plan_usergroups_plan` CASCADE |
| 1.9.0 | `1.9.0.sql` | `#__jsm_plans` and `#__jsm_order_items` gain `fixed_end_month` / `fixed_end_day` (fixed expiry date) |
| 1.10.0 | `1.10.0.sql` | `#__jsm_sequences` (seeded with the `receipt` counter at 0), `#__jsm_receipts` with FKs to orders and payments (RESTRICT) |
| 1.11.0 | `1.11.0.sql` | Seeds the unpublished `offline` row in `#__jsm_payment_methods` (payments recorded by staff). No schema change |
| 1.12.0 | `1.12.0.sql` | `#__jsm_members` gains `signup_plan_id` / `signup_plan_at` (plan chosen on the registration form) |
| 1.13.0 | `1.13.0.sql` | `#__jsm_donations`; receipt series and donor columns; nullable `#__jsm_orders.member_id`; `donation_receipt` counter |
| 1.14.0 | `1.14.0.sql` | No schema change (Unicode receipts) |
| 1.15.0 | `1.15.0.sql` | No schema change (report of members by country and type) |

Each future version adds `sql/updates/mysql/<version>.sql` and, when the change is structural, an
idempotent repair in `script.php` (`INDEX_REPAIRS`, `COLUMN_REPAIRS`) for reinstalls over retained tables; new
tables use `CREATE TABLE IF NOT EXISTS` in the install SQL.

### Order and coupon values

* `#__jsm_orders.status`: `pending` → `paid`, `failed`, `cancelled` or `expired`; `paid` → `refunded`
  (Phase 4). `order_type`: `new`, `renewal`, `upgrade`, `downgrade`. Order numbers are `<prefix>-<6-digit id>`.
* `#__jsm_order_items` copies the plan's title, type, price, currency, interval, duration, trial and lifetime
  flag at order time; billing reads the snapshot, never the live plan.
* `#__jsm_coupon_usages.status`: `reserved` (open order) → `applied` (paid) or `released` (cancelled or
  expired). `#__jsm_coupons.usage_count` counts reserved and applied uses.
* `#__jsm_subscription_history.action`: `create`, `activate`, `renew`, `upgrade`, `downgrade`,
  `change_scheduled`, `change_cleared`, `cancel`, `cancel_scheduled`, `cancel_undone`, `auto_renew`, `suspend`,
  `resume`, `grace`, `expire`, `fail`, `renewal_failed`.

### Member status values

`#__jsm_members.status`: `active`, `suspended` (with `suspended_at`, `suspended_by`, `suspend_reason`),
`user_deleted` (terminal; set when the Joomla user is deleted).
