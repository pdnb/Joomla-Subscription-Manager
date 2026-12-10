# Configuration

**Components → Subscription Manager → Options**

| Option | Default | Notes |
|---|---|---|
| Default Currency | THB | ISO 4217, 3 uppercase letters |
| Grace Period (days) | 3 | Access kept after the end date while a renewal is pending. Plans can override it. |
| Unpaid Order Expiry (hours) | 72 | |
| Order / Invoice Number Prefix | JSM / INV | 1–8 characters, A–Z and 0–9 |
| Upcoming Expirations Window | 14 days | Dashboard |
| Dashboard List Size | 10 | 1–50 |
| Private Storage Path | *(empty)* | An absolute path **outside the web root** for slips and protected files. Empty means `JPATH_ROOT/../jsm_private`. |
| Max Slip Size | 5120 KB | |

## Menu items

**Menus → Add Menu Item → Subscription Manager** offers:

| Menu item type | Shows | Login | Without a menu item (SEF) |
|---|---|---|---|
| Plan Listing | Published plans the visitor may see, optionally limited to one category | No | `/component/jsm/plans` |
| Single Plan | One plan (chosen in the menu item) | No | `/component/jsm/plan/<id>-<alias>` |
| Member Dashboard | The member's status and subscriptions | Yes | `/component/jsm/member` |
| Billing Profile | The member's billing details form | Yes | `/component/jsm/profile` |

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
| Create / Edit / Edit State / Delete | Plans |
| Manage Members | Add and edit members, suspend and reactivate |
| Manage Subscriptions | Lifecycle changes |
| Approve Payments | **Payment officer.** Approve or reject manual payments. Every decision is written to the audit log. |
| Record Refunds | Refunds |
| View Reports / Export Data | Reports and CSV export (member export needs *Export Data*) |

Only Super Users have the JSM-specific actions until you grant them.

## System plugin

**System - JSM Subscription Manager** is installed and enabled by the package. It flags members whose Joomla
user is deleted. Upgrades never re-enable it if you disabled it, but you should keep it enabled.
