# Configuration

**Components → Subscription Manager → Options**

| Option | Default | Notes |
|---|---|---|
| Default Currency | THB | ISO 4217, 3 uppercase letters |
| Grace Period (days) | 3 | Access kept after the end date while a renewal is pending. Plans can override it. |
| Unpaid Order Expiry (hours) | 72 | Unpaid orders are cancelled after this, releasing any coupon. Orders with a payment slip awaiting review are kept. |
| Renewal Lead Time (days) | 7 | 0–60. How early the renewal order of an auto-renewing subscription is issued. |
| Maximum Renewal Attempts | 3 | 1–10. Unpaid renewal orders allowed before auto-renew is marked *failed*. |
| Order / Invoice Number Prefix | JSM / INV | 1–8 characters, A–Z and 0–9 |
| Upcoming Expirations Window | 14 days | Dashboard |
| Dashboard List Size | 10 | 1–50 |
| Private Storage Path | *(empty)* | An absolute path **outside the web root** for slips and protected files. Empty means `JPATH_ROOT/../jsm_private`. |
| Max Slip Size | 5120 KB | 100–20480. JPEG, PNG and PDF only. |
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

## Timezone

Every timestamp is stored in UTC. JSM displays dates, and works out calendar periods such as "this month",
in the Joomla site timezone (**Global Configuration → Server → Website Time Zone**).

## Permissions

| Action | Purpose |
|---|---|
| Access Administration Interface | Opening JSM in the administrator. Joomla grants it to *Administrator* by default, not to *Manager* |
| Create / Edit / Edit State / Delete | Plans and coupons |
| Manage Members | Add and edit members, suspend and reactivate |
| Manage Subscriptions | Suspend, resume and cancel subscriptions, cancel unpaid orders, run billing maintenance |
| Approve Payments | **Payment officer.** Approve or reject manual payments. Every decision is written to the audit log. |
| Record Refunds | Refund payments (through the provider, or record a manual refund) |
| View Reports / Export Data | Reports and CSV export (member export needs *Export Data*) |

Only Super Users have the JSM-specific actions until you grant them.

## Billing maintenance

Expiring unpaid orders, moving subscriptions into the grace period and to *expired*, ending subscriptions
cancelled at period end, and issuing renewal orders all run in **Subscriptions → Run Maintenance**. Each run
is recorded in the audit log. Phase 6 runs the same service from a Joomla scheduled task.

## Payment plugins

The package installs and enables **JSM Payment - Bank Transfer**, **JSM Payment - PromptPay QR** and **JSM
Payment - Payment Gateway**. Their settings (bank account, PromptPay ID, provider keys) are described in
[PAYMENT_INTEGRATION.md](PAYMENT_INTEGRATION.md). Publish the methods in **Payment Methods** once
configured.

Billing maintenance also closes payments whose window has passed (manual methods after a 24-hour slip
grace; provider payments only after asking the provider).

## System and content plugins

**System - JSM Subscription Manager** and **Content - JSM Subscription Manager** are installed and enabled by
the package. The system plugin flags members whose Joomla user is deleted and, from 1.4.0, guards protected
categories, menu destinations, feeds and modules and keeps protected pages out of caches. The content plugin
locks article text. **Both must stay enabled for access rules to work.** If the content plugin is disabled,
protected article text is shown to everyone.

The System - Page Cache plugin and Joomla's conservative caching are safe to use: pages that touch a protected
resource are excluded from the page cache and sent with `no-store`, and Joomla caches module and view output
only for guests. Upgrades never re-enable it if you disabled it, but you should keep it enabled.
