# com_membership (Joomla 3) to JSM migration

One-time CLI script that copies the data of the custom Joomla 3 component `com_membership` into JSM on a Joomla 6
site. It is a tool for the site operator and is **not** part of the JSM package (`build/build.php` only zips `src/`).

## Before you run it

- JSM 1.13.0 or later is installed on the J6 site, the J3 users and user groups were already copied with the same ids.
- The source J3 database is reachable from this machine. It is only read (the connection is set to
  `READ ONLY` transactions), but use a database user with SELECT only if you can.
- Back up the target database first.

## Usage

Put the source password in the environment so it does not land in your shell history:

```
set MIGRATE_SRC_PASS=...            (PowerShell: $env:MIGRATE_SRC_PASS = '...')
php migrate.php --site=D:\path\to\joomla6 --src-host=localhost --src-db=j3_db --src-user=root --src-prefix=v4um0_ --dry-run
php migrate.php --site=D:\path\to\joomla6 --src-host=localhost --src-db=j3_db --src-user=root --src-prefix=v4um0_
```

| Option | Meaning |
| --- | --- |
| `--site` | Path of the Joomla 6 site (booted in CLI like `cli/joomla.php`) |
| `--src-host --src-db --src-user --src-prefix` | Source J3 database (`--src-pass` also works; env `MIGRATE_SRC_PASS` is preferred) |
| `--dry-run` | Runs the whole import inside one transaction and rolls it back; prints the same report |
| `--today=YYYY-MM-DD` | "Today" for the active/expired decision (default: today in the site time zone) |
| `--only-verify` | Runs only the VERIFY section against what is already imported |

Exit code: `0` = everything imported/verified, `1` = errors or verify failed, `2` = mail guard tripped
(`#__jsm_notifications` grew), `3` = fatal error.

## What it does

- J3 plans become `custom` yearly JSM plans (alias from the J3 alias or title, with `-<J3 id>` added only if that
  alias is already taken; params `{"j3_plan_id", "price_baht"}`, USD price, unpublished stays unpublished)
  mapped to their Joomla group (13 Regular / 14 Student).
- Migrated plans get a fixed expiry date: 31 December, read from the J3 configuration (`expired_fix_day` /
  `expired_fix_month`, falling back to 31/12). In JSM a new purchase of such a plan ends on the next 31 December
  not yet passed, plus (years - 1) more years, and a renewal adds whole years to the current end date. Checkout shows
  "valid until". Plans that were already imported and have no fixed expiry are updated on a re-run (reported as
  "fixed expiry set on existing"); plans that already have one are left alone.
- One JSM member per user (skips J3 rows whose user no longer exists, and lists them).
- Every J3 subscription becomes an order `J3-<id>`, one order item, one subscription (ends 23:59:59 on `plan_end` in the
  site time zone, stored as UTC) and one `create` history row. Status mapping: active and `plan_end >= today` is
  `active`; active with a passed `plan_end` or expired is `expired`; any payment_status Fail/Cancel/Reject is
  `failed` (order `failed`); other pending rows are `pending` (order `cancelled`).
- Payments only for paid orders: 2C2P (one per distinct `tranRef`, sanitised response only), approved bank transfers
  (first approved item per subscription), PayPal (unpublished method `legacy_paypal`) and paid-without-evidence
  (unpublished method `legacy`). Every payment has one `charge` transaction. Payment numbers are `J3P-<sub id>-<n>`.
- Finally `UserGroupSync::syncUser()` runs for every imported member, so group 13/14 follow the active subscriptions.
  This **removes** the groups from members whose subscription lapsed in J3.
- Nothing queues mail: the script writes the JSM tables directly and never calls checkout, fulfilment or
  notification services.

## Idempotency

Rows are found by their deterministic keys (plan `j3_plan_id`, member `user_id`, order `J3-<id>`, payment idempotency
keys). A second run creates nothing and reports everything as skipped. Each subscription is imported in its own
transaction; a failing row is rolled back, listed under Errors, and the run continues.

## Dry run

The dry run opens JSM's `TransactionRunner` transaction (nested runs join it), imports everything, prints the
report and VERIFY, then throws to roll back. Per-row isolation uses savepoints. Auto-increment counters still advance.

## Receipts

J3 issued a numbered receipt for every approved subscription (`#__membership_invoices`, `000001` upward). The
script carries them over after the subscriptions:

1. Every J3 receipt becomes a `#__jsm_receipts` row with `source = j3`, the same number (`receipt_ref`), date, name,
   affiliation, country and e-mail as printed in J3 (spaces collapsed), linked to order `J3-<subscription id>` and
   that order's first payment. The line reads "Membership fee for N year(s) (Y1 - Y2)" from the J3 plan's
   `period_year` and the subscription's `plan_end`; the amount is the J3 subscription price in USD. Receipt
   `000965` exists twice in J3 (subscription 1271): it is imported once and listed under Notes.
2. J3 subscriptions that were treated as paid but have no J3 receipt (19 in the AsianPA data: 7 active, 12 expired)
   get new numbers, in J3 subscription id order, continuing after the highest existing number (`001085` onward).
   The date is the payment date in the site time zone; name, affiliation and country come from the J3 Easy Profile
   table `jsn_users` like J3's `createInvoice`, the e-mail from the J6 user. The ids are listed under Notes.
3. The `receipt` counter in `#__jsm_sequences` is set to the highest number, so JSM's next receipt follows
   (`001104` for the AsianPA data).

The report has a `Receipts:` line (imported / created / skipped counts) and VERIFY checks that every J3 receipt number
and every paid J3 order has a receipt. A second run changes nothing (a receipt is skipped when its number exists or
the order already has a `j3` receipt). No notification is queued, so the MAIL GUARD stays at 0 and no member gets an
e-mail.

**Order of work:** run the migration before JSM takes payments. If JSM must issue receipts first, set
Options, Receipts, "Receipt number starts at" to `1085` before the first payment, so the numbers do not collide
with the J3 series. The migration never reuses a taken number: new ones always start above the highest existing one.
