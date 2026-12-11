# Database Schema (v1.4.0)

The source of truth is [src/com_jsm/admin/sql/install.mysql.utf8.sql](src/com_jsm/admin/sql/install.mysql.utf8.sql).
Every table uses InnoDB and utf8mb4_unicode_ci. DATETIME values are UTC. Money is stored as `DECIMAL(15,2)`
with a `CHAR(3)` currency. Status columns are `VARCHAR(32)`, validated by PHP enums.

| # | Table | Purpose | Key constraints |
|---|---|---|---|
| 1 | `#__jsm_plans` | Plan definitions: type, price, interval, trial, lifetime, grace override | UNIQUE alias; `catid` → com_categories; `idx_catalog (state, access, language, ordering)` (1.1.0) |
| 2 | `#__jsm_plan_features` | Feature bullet list per plan | FK plan CASCADE |
| 3 | `#__jsm_plan_access` | Which plans grant which resource (article, category, download, menu, module) | UNIQUE (plan, type, resource); FK plan CASCADE |
| 4 | `#__jsm_members` | Billing and profile extras, 1:1 with `#__users` | UNIQUE user_id (no FK to `#__users`, by design) |
| 5 | `#__jsm_orders` | Orders: new, renewal, upgrade, downgrade | UNIQUE order_number; FK member, subscription, coupon, method RESTRICT |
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
| 18 | `#__jsm_notifications` | Outgoing mail queue with retry | UNIQUE dedupe_key |
| 19 | `#__jsm_webhook_events` | Raw provider events for replay protection and audit | UNIQUE (provider, event_id) |
| 20 | `#__jsm_audit_logs` | Append-only audit trail (secrets redacted) | Indexed by entity, action and created |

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
* Seeded `#__jsm_payment_methods` rows `bank`, `promptpay` and `gateway` (unpublished).
* Transaction `status` values: `succeeded`, `pending`, `failed`, `unapplied` (money received for a closed
  payment, to be refunded). Webhook event `status`: `received`, `processed`, `ignored`, `rejected`,
  `failed`.

## Revenue definition

Recognised revenue = `SUM(amount - refunded_amount)` over `#__jsm_payments` whose status is `succeeded` or
`partially_refunded`, grouped by currency and dated by `paid_at`.

## Migrations

| Version | File | Change |
|---|---|---|
| 1.0.0 | `1.0.0.sql` | Baseline (no-op) |
| 1.1.0 | `1.1.0.sql` | `ALTER TABLE #__jsm_plans ADD INDEX idx_catalog (state, access, language, ordering)` for the public plan listing |
| 1.2.0 | `1.2.0.sql` | `#__jsm_subscriptions.pending_plan_id` with `idx_pending_plan` and FK `fk_jsm_subscriptions_pending_plan` → plans (RESTRICT); 21 foreign keys in total |
| 1.3.0 | `1.3.0.sql` | `#__jsm_payments.instructions`; `#__jsm_transactions.idempotency_key` (UNIQUE `idx_idempotency`), `note`, `modified`; seeds the `bank`, `promptpay` and `gateway` payment methods (`INSERT IGNORE`) |

Each future version adds `sql/updates/mysql/<version>.sql` and, when the change is structural, an
idempotent repair in `script.php` (`INDEX_REPAIRS`, `COLUMN_REPAIRS`) for reinstalls over retained tables. Phase 5 will add the
protected-download tables this way.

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
