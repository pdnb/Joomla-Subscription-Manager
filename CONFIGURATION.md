# Configuration

**Components → Subscription Manager → Options**

| Option | Default | Notes |
|---|---|---|
| Default Currency | THB | ISO 4217, 3 uppercase letters |
| Grace Period (days) | 3 | Access kept after the end date while a renewal is pending. Plans can override it. |
| Unpaid Order Expiry (hours) | 72 | Unpaid orders are cancelled after this, releasing any coupon. Orders with a payment slip awaiting review are kept. |
| Renewal Lead Time (days) | 7 | 0–60. How early the renewal order of an auto-renewing subscription is issued. |
| Maximum automatic charge attempts | 3 | 1–10. Automatic charges per billing period (first charge plus retries). After the last one fails, auto-renew is marked *failed* and the member is asked to pay the renewal order. |
| Order / Invoice Number Prefix | JSM / INV | 1–8 characters, A–Z and 0–9 |
| Upcoming Expirations Window | 14 days | Dashboard |
| Dashboard List Size | 10 | 1–50 |
| Private Storage Path | *(empty)* | An absolute path **outside the web root** for slips and protected files. Empty means `JPATH_ROOT/../jsm_private`. |
| Max Slip Size | 5120 KB | 100–20480. JPEG, PNG and PDF only. |
| Renewal reminders (days before end) | 7,1 | Up to 5 values, 1–60. One e-mail per value and period; a late run sends only the nearest one. Empty: none. |
| Automatic charge retry schedule (days) | 1,3 | Up to 9 values, 1–30, used in order; the last value repeats. |
| Charge ahead of the end date (hours) | 24 | 0–168. Automatic renewals are charged this early so access never lapses; the new period still starts at the old end date. |
| Send e-mail notifications | Yes | No: nothing is queued. Billing is unaffected. |
| Administrator e-mail addresses | *(empty)* | Comma-separated; told about new subscriptions. Empty: unblocked users set to *Receive System Emails*. |
| Site URL for e-mail links | *(empty)* | e.g. `https://www.example.com`. **Required when the scheduler runs from the command line**, where no request address exists; otherwise Joomla's *Live Site* is used. Without either, e-mails carry no links. |
| Delivery attempts per e-mail | 5 | 1–20. Failed e-mails are retried after 5, 10, 20… minutes (at most a day), then marked *abandoned*. |
| Maximum Download File Size | 200 MB | 1–2048. Largest protected download an administrator can upload. PHP `upload_max_filesize` and `post_max_size` must allow it. |

## Menu items

**Menus → Add Menu Item → Subscription Manager** offers:

| Menu item type | Shows | Login | Without a menu item (SEF) |
|---|---|---|---|
| Plan Listing | Published plans the visitor may see, optionally limited to one category | No | `/component/jsm/plans` |
| Single Plan | One plan (chosen in the menu item) | No | `/component/jsm/plan/<id>-<alias>` |
| Member Dashboard | The member's status and subscriptions | Yes | `/component/jsm/member` |
| Billing Profile | The member's billing details form | Yes | `/component/jsm/profile` |
| My Orders | The member's orders | Yes | `/component/jsm/orders` |
| Protected Downloads | Protected files, with a download button for those in the member's plans | Yes | `/component/jsm/downloads` |

Checkout (`/component/jsm/checkout?plan_id=<id>`), order detail (`/component/jsm/orders/<id>`) and plan change
(`/component/jsm/change?id=<subscription>`) need parameters, so they have no menu item type; plan pages and
the member dashboard link to them. All of them require login and are never cached.

Guests opening a login-only page are sent to the Joomla login and brought back afterwards. Plan pages honour
each plan's **Access** level and, on multilingual sites, its **Language**; a plan the visitor may not see
returns 404, exactly like a missing one. Plan pages may be served from Joomla's page cache for guests;
member pages never are.

Donations: a menu item of type *Donate* (component JSM) shows the donation form to logged-in users. It works once
donations are enabled in the component options (*Donations* tab) and an allowed payment method accepts USD: add `USD`
to the *Currencies* setting of the 2C2P plugin, whose default is `THB`.

## Timezone

Every timestamp is stored in UTC. JSM displays dates, and works out calendar periods such as "this month",
in the Joomla site timezone (**Global Configuration → Server → Website Time Zone**).

## Permissions

| Action | Purpose |
|---|---|
| Access Administration Interface | Opening JSM in the administrator. Joomla grants it to *Administrator* by default, not to *Manager* |
| Create / Edit / Edit State / Delete | Plans and coupons |
| Manage Members | Add and edit members, suspend and reactivate |
| Manage Subscriptions | Suspend, resume and cancel subscriptions, cancel unpaid orders, run billing maintenance and routines, send e-mails again |
| Approve Payments | **Payment officer.** Approve or reject manual payments. Every decision is written to the audit log. |
| Record Refunds | Refund payments (through the provider, or record a manual refund) |
| View Reports | Open *Subscription Manager → Reports* |
| Export Data | Member CSV export. Report CSV exports need *View Reports* and *Export Data* |

Only Super Users have the JSM-specific actions until you grant them.

## Scheduled tasks

JSM's background work runs as **Joomla Scheduled Tasks** from the plugin **Task - JSM Subscription Manager**
(installed and enabled by the package). Create one task per routine in **System → Scheduled Tasks → New
Task**:

| Routine | Suggested schedule | What it does |
|---|---|---|
| JSM - Check expired subscriptions | every 15 minutes | Active subscriptions past their end date move to the grace period (or expire when there is none); cancellations at period end take effect |
| JSM - Process grace period | every 15 minutes | Grace periods that have ended expire |
| JSM - Send renewal reminders | hourly | Queues the reminder e-mail for each configured threshold, automatic or manual wording |
| JSM - Create renewal orders | hourly | Issues the renewal order of auto-renewing subscriptions within *Renewal Lead Time*; manual renewers get it by e-mail |
| JSM - Process automatic renewal charges | hourly | Charges saved payment methods that are due, retries declines on schedule, settles charges still processing |
| JSM - Clean expired payment sessions | hourly | Closes payments and unpaid orders whose time ran out (provider payments only after asking the provider) and prunes task history older than 90 days |
| JSM - Send notifications | every 5 minutes | Sends queued e-mails |
| JSM - Retry failed notifications | every 15 minutes | Retries failed e-mails whose back-off has passed |

Each task has an optional *Batch size*; what is left is picked up by the next run. Every routine is safe to
run again or by hand (**Subscription Manager → Automation → Run now**), and two runs of the same routine never
overlap: the second is recorded as *skipped*.

**Run the scheduler independently of visitors.** Joomla's default *lazy* scheduler only runs when someone
opens a page. For reliable timing, disable *Lazy Scheduler* in **System → Scheduled Tasks → Options →
Lazy Scheduler** and run Joomla's scheduler from the server's cron every minute:

```
* * * * * php /path/to/joomla/cli/joomla.php scheduler:run --all
```

(or enable *Web Cron* in the same Options and call its URL). When you use the command line, set **Site URL for e-mail
links** in the JSM options. **Subscriptions → Run Maintenance** is still available and runs order expiry,
lifecycle and renewal-order issuing at once.

## E-mail templates

*JSM: Donation receipt* is sent with the donation receipt PDF; its tags are `{RECEIPT_NUMBER}`, `{AMOUNT}`, `{NAME}`,
`{USERNAME}`, `{SITENAME}`, `{SITEURL}` and `{LINK}`.

JSM registers 15 templates in **System → Mail Templates** (filter *Component: JSM*). Subject and body are
language strings by default (English and Thai shipped); edit them per language there. Each template lists its
tags, e.g. `{NAME}`, `{PLAN}`, `{END_DATE}`, `{AMOUNT}`, `{LINK}`, `{SITENAME}`. E-mails are sent with
Joomla's mail settings (**Global Configuration → Server → Mail**) in the member's language when that language
is installed, otherwise in the site language.

## Text on receipt PDFs

Membership and donation receipts print these, mixed freely, in names, addresses, plan titles, issuer lines and the
footer:

| Text | Font |
|---|---|
| English and Western European (Windows-1252) | Courier, built into PDF viewers |
| Thai | TH Sarabun New, embedded |
| Other Latin (Polish, Czech, Vietnamese ...), Greek, Cyrillic, symbols | DejaVu Sans Mono, embedded |
| Chinese, Japanese, Korean | The PDF viewer's Asian font, **not embedded** |

Emoji, right-to-left scripts (Arabic, Hebrew), Indic scripts and rare ideographs outside the Basic Multilingual Plane
print as `?`; the donation form refuses them. A viewer without Asian fonts (some need a language pack) cannot show
Chinese, Japanese or Korean text. A Japanese name written only in kanji is drawn with the Chinese font, so a few
characters can look slightly different.

The font files and their licences are in `administrator/components/com_jsm/fonts`. Only the glyphs a receipt uses are
embedded. If a file is missing or damaged, receipts are still issued and the affected characters print as `?`.
With PHP's `intl` extension, Thai lines break between words; without it, between syllables.

## Payment plugins

The package installs and enables **JSM Payment - Bank Transfer**, **JSM Payment - PromptPay QR**, **JSM
Payment - Payment Gateway** and (1.7.0) **JSM Payment - 2C2P**. Their settings (bank account, PromptPay ID,
provider keys, 2C2P merchant ID and secret key) are described in
[PAYMENT_INTEGRATION.md](PAYMENT_INTEGRATION.md). Publish the methods in **Payment Methods** once
configured.

Billing maintenance also closes payments whose window has passed (manual methods after a 24-hour slip
grace; provider payments only after asking the provider).

## System, content and task plugins

**System - JSM Subscription Manager**, **Content - JSM Subscription Manager** and (1.5.0) **Task - JSM
Subscription Manager** are installed and enabled by the package. The system plugin flags members whose Joomla user is deleted and, from 1.4.0, guards protected
categories, menu destinations, feeds and modules and keeps protected pages out of caches. The content plugin
locks article text. **Both must stay enabled for access rules to work.** If the content plugin is disabled,
protected article text is shown to everyone.

The System - Page Cache plugin and Joomla's conservative caching are safe to use: pages that touch a protected
resource are excluded from the page cache and sent with `no-store`, and Joomla caches module and view output
only for guests. Upgrades never re-enable it if you disabled it, but you should keep it enabled.
