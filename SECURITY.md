# Security

These controls exist in Phase 1. Later phases add their own controls to this document.

| Control | Implementation |
|---|---|
| Authentication | Joomla users and sessions only. JSM has no login of its own. |
| Authorisation | Joomla ACL (`access.xml`). The admin dispatcher enforces `core.manage`. There are dedicated payment-officer, refund, report and export actions. |
| SQL injection | Services use `DatabaseQuery` with bound parameters (`bind`, `whereIn`). An integration test confirms that an injection payload is stored literally. |
| XSS | Templates escape every value with `htmlspecialchars`. `JsmHtml` helpers return escaped HTML. A unit test covers this. |
| Secrets in logs | `AuditLogService::redact()` replaces values whose keys match secret, token, password, api_key, signature, card, cvv, pan or authorization. |
| Card data | No table has a column for card data. `subscriptions.provider_token_ref` holds only a provider-side reference. |
| Financial history | Foreign keys use `ON DELETE RESTRICT`, and no uninstall SQL ships. An integration test confirms that a plan with orders cannot be deleted. |
| Idempotency (schema) | Unique keys on `payments.idempotency_key`, `(provider, provider_reference)`, `webhook_events (provider, event_id)`, `transactions (provider, provider_reference, type)`, `subscription_history (payment_id, action)` and `notifications.dedupe_key`. |
| State integrity | Enum transition tables, so an active subscription cannot be activated twice and a terminal state cannot be revived. Unit tests cover this. |
| File storage | Slips go to a configurable private path outside the web root (implemented in Phase 4). |

To report a vulnerability, contact the maintainers privately; don't open a public issue.
