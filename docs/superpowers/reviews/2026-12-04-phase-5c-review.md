# Phase 5c review: outcome

A fresh review of the API v1 hardening found no critical issues. It reviewed the working tree on 2026-12-04, after the work landed in b63463b, 7799907, addb281 and 1f257c4.

The reviewer confirmed all five Review Focus items:
- a token acts only on its own team, whichever team the UI has selected;
- the IP allowlist applies to bearer tokens;
- a token whose user was removed from its team gets a 403;
- `per_page` and `page` are clamped, and array values don't cause a 500;
- another team's ULID gives the same 404 as a missing record.

It also confirmed:
- abilities never widen a role;
- no response contains secrets;
- rate-limit keys can't collide.

## Fixed (tests in `tests/Feature/Api/V1/ReviewFixesTest.php`)

- **I1: API reboot needed `manage`, while the dashboard needs `operate`.**
  - An Operator with a `write` token got a 403.
  - The route now authorizes `operate`.
- **I2: the databases list included databases whose server was deleted.**
  - Deleting a server leaves its database rows behind.
  - The list now includes only databases on servers that still exist.
  - The reviewer expected a 500 here. The test showed the rows were listed instead, because the relation ignores soft deletes.
  - The web Databases page has the same leftover rows. They are not fixed here.

## Deferred minors

- **404 bodies name the model class**, for example `No query results for model [App\Domains\Servers\Models\Server]`. This doesn't reveal whether a record exists, but it isn't the uniform `Not found.` message.
- **N+1 queries on the server and application lists.** At `per_page=100`, one request runs about 300–500 queries.
- **Rate limits are per token, not per team.** A team can multiply `api_requests_per_minute` by its number of tokens.
- **The WAF and security headers only see authenticated requests.** Auth runs first after the middleware priority sort, so a 401 gets neither.
- **`EnsureAccountActive`'s sanctum fallback is stale.** It is harmless, but its comment is misleading.
- **The deployments list may have an N+1.** Not traced.
- **Token creation uses two writes.** It inserts the token, then sets `team_id`. If the second write fails, the token can't be used, but it still shows in the user's list.

## Not judged by the reviewer

- **Existing tokens keep working after a downgrade** to a plan without API access. This is deliberate and tested.
- **"Never expires" is offered for tokens.** This is deliberate.
- **Teams suspended for non-payment can still use the API**, the same as the dashboard. This is billing behaviour; decide it with billing.
- **App details echo `repository_url` and `deployScript`**, the same as the dashboard.
- **If `statefulApi()` is ever enabled, browser sessions would pass every ability check.** Add a guard if that changes.
