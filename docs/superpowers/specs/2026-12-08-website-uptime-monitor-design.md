# Website uptime monitor: design

**Status:** approved 2026-12-08
**Why:** teams find out their site is down from their customers. Upentra already deploys and serves the site, so it should notice first and tell them.

## Decided with the user
- Check every 5 minutes, and alert after 2 failed checks in a row (about 10 minutes).
- **Down** means no answer, a timeout (10 s), a connection or certificate error, or a 5xx response. 2xx, 3xx and 4xx count as up, because the site answered: a login-protected app returning 401 or 403 must not page anyone.
- Display:
  - **Apps list:** status dot, 30-day uptime and last response time.
  - **App page:** an Uptime card with one row per address (status code, response time, 30-day uptime), 24 hourly bars for the last 24 hours, and recent incidents.

## Approaches considered
- **Every 5 minutes with 2 failures (chosen):** cheap, few false alarms, and the same pace as the server SSH check.
- **Every minute with 3 failures:** faster, but 5 times the requests and stored rows.
- **A per-app interval:** needs extra settings and plan limits; can come later.

## Scope
- Every **verified** domain of an app is checked, both the platform (`*.upentra.com`) address and custom domains, on the app's `health_check_path`.
- An address uses https when its certificate is `issued` or `cloudflare`, otherwise http. Redirects are not followed, since a 3xx counts as up.
- Apps are skipped when they've never deployed successfully, when they're in maintenance mode, or when their server isn't ready. A server that is down already has its own alert.
- Out of scope: checks from several regions, keyword checks, a per-app interval, and public status pages.

## How it works (builder's calls)
- **Table `uptime_checks`:** `domain_id`, `application_id`, `checked_at`, `up`, `status_code`, `response_ms`, `error`. Rows older than 30 days are pruned daily.
- **On `domains`:** `uptime_status` (up/down/null), `uptime_checked_at`, `uptime_failures`.
- **Scheduling:** `CheckUptime` runs every 5 minutes on one server and dispatches `CheckDomainUptime` per domain. That job requests the address through Laravel's HTTP client (`Http::fake` in tests).
- **Going down:** on the 2nd failure in a row, the domain is marked down and `AlertManager::trigger` raises fingerprint `uptime:{domain}`, type `app_down`, severity critical, on the app's server. That sends the in-app notice, email and the other alert channels.
- **Recovery:** the first check that succeeds marks the domain up and resolves the alert, which sends the recovery notice.
- **Incidents** are these alerts: `opened_at` to `resolved_at`. No separate incidents table.
- **Presenter:** `uptime(app)` for the app page; a light `uptime` field in the list summary.

## Plan
1. Failing Pest tests for: the schedule entry; which domains get checked; the down and up rules; alerting on the 2nd failure; resolving on recovery; pruning; the presenter output.
2. Migration, model, `CheckUptime` and `CheckDomainUptime` jobs, prune job, schedule entries.
3. Presenter output, then the Uptime card and the list column.
4. pint, phpstan, tsc, `vp check`, the tests and a browser check; commit and push.
