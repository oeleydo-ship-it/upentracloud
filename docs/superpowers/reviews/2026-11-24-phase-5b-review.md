# Phase 5b review — outcome

A fresh whole-phase review of the admin panel (05b9944..2592d1a) found no critical issues and one important issue. The reviewer confirmed:
- every new route is for super admins only;
- admin lists see every team, including through eager loads;
- search treats `%` and `_` literally;
- no secrets reach the browser;
- one failing health check doesn't break the page or leak its error;
- suspension can't be bypassed with remember-me, Sanctum tokens or the two-factor step.

## Fixed

- **I1 — Admin actions were logged under the admin's own team.**
  - The audit logger falls back to the current team, which on admin pages is whichever team the super admin last selected. So suspensions, plan and markup edits and platform settings showed up under that team.
  - Once team owners can read their audit log, a customer team's owner could have seen another person's suspension and its reason.
  - `AuditLogger::recordPlatform()` now records these with no team. Suspensions, plan, markup and platform-setting changes use it.

## Checked and not a bug

- **A suspended user's next save or delete.** The reviewer expected a 405 error page. A test sending an Inertia PATCH shows the user gets a 303 to the sign-in page with the suspension message. The test stays as a guard.

## Deferred minors

- **Live updates after suspension.** Open websocket subscriptions keep receiving broadcasts until the tab makes its next request.
- **Subscription filters and resubscribers.** The Cancelled and Past due filters match any earlier subscription. A customer who left and came back shows under Cancelled with an Active row.
- **Subscriptions page queries.** It runs a plan lookup per row, about 100–200 queries at 50 rows.
- **Sign-in side effects.** The custom sign-in check skips password rehashing on sign-in, and doesn't log refused sign-ins of suspended accounts.
- **Misleading security events.** A passkey or two-factor sign-in by an account suspended mid-way still logs `login.succeeded`, then is signed out on the next request.
- **Agent metrics.** Each request from a server's metrics agent now does one token lookup that can never match.
- **Array search.** `?q[]=x` gives a 500 on admin lists.
- **Missing tests.** There are no dedicated tests for remember-me, passkey or two-factor sign-in after suspension, or for removing database-driver sessions.
- **Sidebar.** The "Super admin" item is never highlighted.
- **Double suspension.** Suspending an already-suspended account overwrites the reason and writes a second audit entry.

## Not judged by the reviewer

- **Failed-job errors on the health page.** They show the first 200 characters of the exception. Horizon already shows super admins the full text.
- **Health checks can hang.** Redis and Horizon checks have no 2-second cap. If Redis hangs, the whole app is down anyway, since sessions use it.
- **Admin sessions stay alive.** The health page's polling keeps an admin session active while its tab is open.
- **Suspension doesn't stop team automation.** A suspended user's GitHub connection still drives webhook deploys for their teams. This is deliberate: suspending a person doesn't take down their customers' sites.
- **Admin email in security events.** The `account.suspended` event records the admin's email. Decide what team owners may see when the team-facing security view is built (5d).
