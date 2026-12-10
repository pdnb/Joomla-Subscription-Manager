# Security

These controls exist as of 1.1.0 (Phases 1–2). Later phases add their own controls to this document.

| Control | Implementation |
|---|---|
| Authentication | Joomla users and sessions only. JSM has no login of its own. |
| Authorisation | Joomla ACL (`access.xml`). The admin dispatcher enforces `core.manage`. There are dedicated payment-officer, refund, report and export actions. Member tasks (add, edit, save, suspend, reactivate) need `jsm.member.manage` and CSV export needs `jsm.export`, resolved through one map (`Helper\Acl`) where unknown tasks are denied. Controllers check the permission server-side; hidden buttons are only cosmetic. A live HTTP test confirms forged requests from an Administrator without these permissions are refused. |
| SQL injection | Services use `DatabaseQuery` with bound parameters (`bind`, `whereIn`). An integration test confirms that an injection payload is stored literally. |
| XSS | Templates escape every value with `htmlspecialchars`. `JsmHtml` helpers return escaped HTML. A unit test covers this. |
| Secrets in logs | `AuditLogService::redact()` replaces values whose keys contain secret, token, password, apikey, signature or authorization, or have a key segment pan, card, cvv, cvc, pin or key (`card_number`, `privateKey`). Ordinary fields such as `company` are not redacted; a unit test covers both lists. |
| Card data | No table has a column for card data. `subscriptions.provider_token_ref` holds only a provider-side reference. |
| Financial history | Foreign keys use `ON DELETE RESTRICT`, and no uninstall SQL ships. An integration test confirms that a plan with orders cannot be deleted. |
| Idempotency (schema) | Unique keys on `payments.idempotency_key`, `(provider, provider_reference)`, `webhook_events (provider, event_id)`, `transactions (provider, provider_reference, type)`, `subscription_history (payment_id, action)` and `notifications.dedupe_key`. |
| State integrity | Enum transition tables, so an active subscription cannot be activated twice and a terminal state cannot be revived. Unit tests cover this. |
| Mass assignment | The billing profile accepts only the whitelisted fields in `MemberProfile::FIELDS`; `user_id`, `status`, `notes` and suspension columns in a POST are ignored. The user id always comes from the session. Covered by an integration test and a live HTTP test with injected fields. |
| CSRF | Every state-changing task (`profile.save`, `member.suspend`, `member.reactivate`, `members.export`, plan and member saves) calls `checkToken()`. The live test confirms a request without a token changes nothing. |
| Input validation | Plans (`PlanDefinition`) and profiles (`MemberProfile`) are validated on the server with explicit rules; failures write nothing. Admin list ordering comes from a whitelist and search terms are bound parameters (an integration test feeds injection payloads). |
| CSV injection | Exported cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` (`CsvCell`). Exports are audited with the row count and filters. |
| History preservation | Plans referenced by orders or subscriptions can't be deleted (row lock + usage check). Members can't be deleted; a deleted Joomla user flags the member `user_deleted` and keeps its financial history. |
| Member data isolation (IDOR) | `MemberPortalService` takes the user id from the session identity only (`MemberModel`), never from the request. An integration test confirms each user sees exactly their own rows. A suspended member is never shown as entitled. |
| Login gate | The site `Dispatcher` redirects guests on member views to `com_users` login with a return URL. The view re-checks identity (defence in depth). The install test covers this over HTTP. |
| Cache | Member and profile views call `allowCache(false)` and send `Cache-Control: private, no-store`. The controller allows Joomla caching only for the public plan views and only for guests. |
| Information disclosure | Unpublished plans and plans above the visitor's access level return the same 404 as missing ones. |
| File storage | Slips go to a configurable private path outside the web root (implemented in Phase 4). |

To report a vulnerability, contact the maintainers privately; don't open a public issue.
