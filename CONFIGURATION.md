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

**Menus → Add Menu Item → Subscription Manager → Member Dashboard.** This shows the logged-in member's
status and subscriptions. Guests are sent to the Joomla login and then brought back. Without a menu item,
the page is reachable at `index.php?option=com_jsm&view=member` (SEF: `/component/jsm/member`).

## Timezone

Every timestamp is stored in UTC. JSM displays dates, and works out calendar periods such as "this month",
in the Joomla site timezone (**Global Configuration → Server → Website Time Zone**).

## Permissions

| Action | Purpose |
|---|---|
| Manage Members | Suspend and reactivate members |
| Manage Subscriptions | Lifecycle changes |
| Approve Payments | **Payment officer.** Approve or reject manual payments. Every decision is written to the audit log. |
| Record Refunds | Refunds |
| View Reports / Export Data | Reports and CSV export |
