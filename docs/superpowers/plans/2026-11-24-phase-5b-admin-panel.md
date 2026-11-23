# Phase 5b — Admin Panel Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A super admin can see the whole platform in one place and act on abuse:
- users, servers, deployments, subscriptions and activity logs across all teams;
- a system health page;
- suspending a user account.

**Architecture:**
- **Read models:** one query service per list in `app/Domains/Platform/Directory/`. Each one bypasses the team scope explicitly (`withoutTeamScope()`), eager-loads what it shows, and returns plain arrays through a shared `Page` helper. Controllers stay thin: they validate filters, call the service and render.
- **Pages:** each list is an Inertia page under `resources/js/pages/admin/`, inside `AdminLayout`. The layout gains a secondary admin navigation, and the sidebar's six admin links collapse to one.
- **Suspension:** a column on `users`, two Actions, a check at sign-in (password and passkey) and a middleware that ends live sessions and refuses API tokens.
- **Health:** `SystemHealth` runs independent checks, and each check catches its own failure. A scheduled heartbeat lets the page tell whether the scheduler is running.

**Tech Stack:** Laravel 13, Fortify, Sanctum, Horizon, Cashier (local `subscriptions` table), React + Inertia, Vitest.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md`:
- §12 phase 5: the admin panel lists users, servers, deployments, revenue, subscriptions, templates, logs and system health;
- §4.1: Admin controllers;
- §4.2: admin contexts bypass the team scope explicitly;
- §14: security events are visible to the super admin;
- §17: the Graphite band, and tables rather than cards.

Revenue, templates, plans and markup already exist (phases 3 and 5a). Here they only move into the new admin navigation.

## Global Constraints

- **Phase 0–5a rules still apply:**
  - Docker-only PHP; ULIDs in URLs; `@sh()` in scripts;
  - secrets are never logged or sent to the browser;
  - Larastan level 8; sentence-case copy; status colours only for status.
- **No querying in controllers.** Controllers never use the DB facade (enforced by `tests/Arch/ArchitectureTest.php`); queries live in the Directory services.
- **Explicit props only.** Every row is built field by field. Never `toArray()` a model.
  - Never send `two_factor_secret`, `two_factor_recovery_codes`, `password`, `remember_token`, provider credentials, private keys, env vars or token hashes.
- **Every admin route is behind the existing `super-admin` middleware**, through `routes/admin.php`.
- **Lists:**
  - 50 rows per page, through `Page::paginate`;
  - newest first unless stated;
  - a search `q` is trimmed, capped at 100 characters and matched with `LIKE`, with `%`, `_` and `\` escaped.
- **Tables, not cards (§17).** Dense rows; empty states say what would appear there.

## Review Focus

1. **A non-super-admin reaching any new route, including the suspend/unsuspend POSTs.** Expect 403 and no change. Pinned by Task 1's access test, which loops every new URL.
2. **Secrets leaking through admin props.** A user with 2FA and a server with tokens must not expose their secrets. Pinned in Task 2 (user detail JSON has no `two_factor` or `password` substring) and Task 3 (server rows have no `token` or `key` values).
3. **A suspended user who is already signed in, remembered, or using a Sanctum token.** Expect them to be signed out on the next request and refused on the API. Pinned by Task 2's session and token tests.
4. **Search input with `%` or `_`.** Expect a literal match, not a wildcard. Pinned in Task 1.
5. **One health dependency failing.** Expect the page to render, mark that check "Down" with a reason, and leave the other checks unaffected. Pinned in Task 6 with a failing check bound in the container.

---

### Task 1: Admin navigation, pager and the users list

**Files:**
- Create: `app/Domains/Platform/Directory/Page.php`, `app/Domains/Platform/Directory/UserDirectory.php`, `app/Http/Controllers/Admin/UserController.php`
- Create: `resources/js/components/upentra/admin-nav.tsx`, `resources/js/components/upentra/pager.tsx`, `resources/js/components/upentra/__tests__/pager.test.tsx`, `resources/js/pages/admin/users/index.tsx`
- Modify: `routes/admin.php`, `resources/js/layouts/admin-layout.tsx`, `resources/js/components/app-sidebar.tsx`
- Test: `tests/Feature/Admin/AdminDirectoryTest.php` (new; Tasks 1, 3, 4 and 5 add to it)

**Interfaces:**
- Produces:
  - `Page::paginate(Builder $query, callable $row, int $perPage = 50): array{data: list<array<string,mixed>>, meta: array{page: int, lastPage: int, total: int}}`. It uses `paginate()->withQueryString()`.
  - `Page::like(string $q): string`: returns `'%'.escaped.'%'`.
  - `Page::search(Request $request): ?string`: trims, returns null when empty, `Str::limit(…, 100, '')`.
- Produces: `UserDirectory::list(?string $q): array`. Each row:

  ```
  {ulid, name, email, verified: bool, twoFactor: bool, superAdmin: bool,
   suspended: bool, teams: int, createdAt: ISO string}
  ```

  - `q` matches name or email.
  - `suspended` reads `suspended_at`, which Task 2 adds; until then the row returns `false`. Task 2 replaces it.
- Produces (React):
  - `<Pager meta={...} />` renders "Page {page} of {lastPage}" plus Previous/Next links. Each link keeps the current query string and changes only `page`.
  - Pager renders nothing when `lastPage <= 1`.
  - `AdminNav` items: Overview `/admin`, Users, Servers, Deployments, Subscriptions, Revenue, Logs, Plans, Markup, Templates, Providers, Settings.

- [ ] **Step 1: Write the failing tests** in `AdminDirectoryTest.php`:
  - `it('keeps every admin directory page for super admins only')`:
    - a plain user gets `assertForbidden()` on each GET:
      - `/admin/users`, `/admin/users/{ulid}`, `/admin/servers`, `/admin/deployments`, `/admin/subscriptions`, `/admin/logs`, `/admin/health`;
    - and on `POST /admin/users/{ulid}/suspend` and `/unsuspend`;
    - afterwards the target user's `suspended_at` is still null.
    - This test stays RED until Task 6 (it names later routes). Mark it `->todo()` now and remove the `todo` in Task 6.
  - `it('lists users newest first with their team count, 50 per page')`:
    - 51 users;
    - page 1 has 50 rows, `meta.total` 52 (51 plus the admin), `meta.lastPage` 2;
    - the first row is the newest;
    - `teams` counts memberships.
  - `it('searches users by name or email, treating % and _ literally')`:
    - users `ana_b@x.test`, `anaXb@x.test`, `100%@x.test`;
    - `q=ana_b` returns only the first;
    - `q=%` returns only `100%@x.test`.
  - `it('never sends password or two-factor secrets in user rows')`:
    - user with `two_factor_secret` set;
    - `json_encode($page->toArray()['props'])` does not contain the secret value or `"password"`.
- [ ] **Step 2: Run** `bin/dev test --filter=AdminDirectoryTest`.
  - Expected: FAIL with 404 on `/admin/users`.
- [ ] **Step 3: Implement** `Page`, `UserDirectory`, `UserController::index(Request, UserDirectory): Response` and the route `GET users` → `admin.users.index`.
  - The page `admin/users/index` gets props `users` and `filters: {q}`.
  - The page has a search field (GET form), a table (Name/email, Teams, 2FA, Joined, Status badge "Suspended" / "Super admin") and a Pager.
  - Rows link to `/admin/users/{ulid}`.
- [ ] **Step 4: Navigation:**
  - `AdminLayout` renders `AdminNav` (a horizontal, scrollable link row under the Graphite band; the active link uses `aria-current="page"`).
  - The sidebar's admin items collapse to one: "Super admin" → `/admin`.
  - `routes/admin.php`: `Route::redirect('/', '/admin/users')` for now (Task 6 points it at health).
- [ ] **Step 5: Write the Vitest** `pager.test.tsx`:
  - renders "Page 2 of 3";
  - Previous points to `?q=a&page=1` when `window.location.search` is `?q=a&page=2`;
  - nothing is rendered for `lastPage` 1.
  - Run `bin/dev pnpm run test`. Expected: PASS.
- [ ] **Step 6: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: PASS (the access test is todo).
- [ ] **Step 7: Commit** `feat(admin): admin navigation and users directory`.

### Task 2: User detail and suspension

**Files:**
- Create: `database/migrations/2026_11_24_100000_add_suspension_to_users.php`, `app/Domains/Platform/Actions/SuspendUser.php`, `app/Domains/Platform/Actions/UnsuspendUser.php`, `app/Http/Middleware/EnsureAccountActive.php`, `resources/js/pages/admin/users/show.tsx`
- Modify: `app/Models/User.php`, `app/Providers/FortifyServiceProvider.php`, `bootstrap/app.php`, `routes/admin.php`, `app/Http/Controllers/Admin/UserController.php`, `app/Domains/Platform/Directory/UserDirectory.php`
- Test: `tests/Feature/Admin/UserSuspensionTest.php`

**Interfaces:**
- Consumes: `UserDirectory`, `Page` (Task 1); `AuditLogger::record(string $action, ?Model $subject, array $changes, ?Team $team)`; `SecurityEventRecorder::record(string $type, ?User $user, array $meta)`.
- Produces:
  - `users.suspended_at` (timestamp, nullable) and `users.suspension_reason` (string 500, nullable);
  - `User::isSuspended(): bool`.
- Produces: `SuspendUser::handle(User $admin, User $user, string $reason): void`.
  - Throws `ValidationException` on `user`:
    - `"You can't suspend your own account."` for yourself;
    - `"Remove super admin from this account before suspending it."` for another super admin.
  - Sets the two columns.
  - Deletes the user's Sanctum tokens and their sessions in the session store, via `DB::table('sessions')` only when `config('session.driver') === 'database'`. For Redis the middleware covers it.
  - Records audit `admin.user_suspended` (`{reason}`) and security event `account.suspended`.
- Produces: `UnsuspendUser::handle(User $admin, User $user): void`. Clears both columns and records audit `admin.user_unsuspended` and security event `account.unsuspended`.
- Produces: `UserDirectory::detail(User $user): array`:

  ```
  {ulid, name, email, verified, twoFactor, superAdmin, suspended,
   suspendedAt, suspensionReason, createdAt,
   teams: list<{ulid, name, role, owner: bool, servers: int, plan: string}>,
   securityEvents: list<{type, ip, at}> (latest 20)}
  ```

  `plan` comes from `TeamPlan::for($team)->name`.

- [ ] **Step 1: Write the failing tests** in `UserSuspensionTest.php`:
  - `it('shows a user with their teams, plan and recent security events')`. Asserts `user.teams.0` `{name, role: 'owner', owner: true, servers: 1, plan: 'Free'}` and `user.securityEvents.0.type`.
  - `it('suspends a user with a reason, revoking their API tokens')`:
    - POST `/admin/users/{ulid}/suspend` `{reason: 'Crypto mining'}`;
    - `suspended_at` is set and `suspension_reason` is 'Crypto mining';
    - `$user->tokens()->count()` is 0;
    - audit `admin.user_suspended` exists;
    - security event `account.suspended` exists.
  - `it('requires a reason up to 500 characters')`: an empty reason gives `assertSessionHasErrors('reason')`.
  - `it('refuses to suspend yourself or another super admin')`: both messages above.
  - `it('refuses sign-in for a suspended account with a clear message')`:
    - POST `/login` with the right password;
    - `assertSessionHasErrors(['email' => 'This account is suspended. Contact support if you think this is a mistake.'])`;
    - `assertGuest()`.
  - `it('signs out a suspended user on their next request')`:
    - `actingAs($user)`, suspend, GET `/dashboard`;
    - `assertRedirect('/login')`, `assertGuest()`;
    - the session has the error message above.
  - `it('refuses API tokens of a suspended user')`:
    - `Sanctum::actingAs($user)` with `suspended_at` set;
    - `getJson('/api/user')` gives `assertForbidden()`;
    - JSON `message` is the same text.
    - If `/api/user` doesn't exist, add a `Route::middleware('auth:sanctum')->get('/user', …)` returning `{ulid, name}` in `routes/api.php`; 5c replaces it.
  - `it('unsuspends a user')`: columns cleared; audit `admin.user_unsuspended`.
  - `it('never sends secrets on the user page')`: no `two_factor_secret` value, no `"password"`, no `remember_token` in props JSON.
- [ ] **Step 2: Run** `bin/dev test --filter=UserSuspensionTest`. Expected: FAIL (404 and missing column).
- [ ] **Step 3: Implement** the migration, the model cast and `isSuspended()`, then the two Actions.
  - Controller methods `show(User $user)`, `suspend(Request, User)` (validates `reason` required, string, max 500) and `unsuspend(User)`.
  - Routes `GET users/{user}`, `POST users/{user}/suspend`, `POST users/{user}/unsuspend`, bound by ULID.
  - Toasts: "{name} is suspended." and "{name} can sign in again."
- [ ] **Step 4: Block sign-in:**
  - `Fortify::authenticateUsing` looks the user up by email and checks the password (`Hash::check`).
    - Wrong credentials: return null, which gives Fortify's usual failure.
    - Right password but suspended: throw `ValidationException::withMessages(['email' => …])` with the message above.
    - Otherwise: return the user.
  - Passkey sign-in goes through the same `EnsureAccountActive` middleware on its next request, so no separate hook is needed.
  - Ledger a ruling if the passkey route signs in without `authenticateUsing`.
- [ ] **Step 5: `EnsureAccountActive`**, appended to the `web` and `api` groups in `bootstrap/app.php`. When the user is suspended:
  - **web:** `Auth::guard('web')->logout()`, invalidate the session, redirect to `/login` with the `email` error;
  - **API and JSON:** 403 `{message}`.
- [ ] **Step 6: Page** `admin/users/show`:
  - header with name, email and badges;
  - a Teams table and a Security events table;
  - a "Suspend account" form (reason textarea, destructive button) or an "Unsuspend" button, with the reason and date shown while suspended;
  - the form is hidden for your own account and for super admins.
- [ ] **Step 7: Run** `bin/dev test --filter='UserSuspensionTest|AdminDirectoryTest|AuthenticationTest'`. Expected: PASS.
- [ ] **Step 8: Commit** `feat(admin): user detail and account suspension`.

### Task 3: Servers and deployments across teams

**Files:**
- Create: `app/Domains/Platform/Directory/ServerDirectory.php`, `app/Domains/Platform/Directory/DeploymentDirectory.php`, `app/Http/Controllers/Admin/ServerController.php`, `app/Http/Controllers/Admin/DeploymentController.php`, `resources/js/pages/admin/servers.tsx`, `resources/js/pages/admin/deployments.tsx`
- Modify: `routes/admin.php`
- Test: `tests/Feature/Admin/AdminDirectoryTest.php`

**Interfaces:**
- Consumes: `Page` (Task 1).
- Produces: `ServerDirectory::list(?string $q, ?ServerStatus $status, ?ServerMode $mode): array`. Each row:

  ```
  {ulid, name, team: {name, ulid}, owner: email, mode, provider: label|null,
   region, size, ip, status, monthlyPrice: string|null, createdAt}
  ```

  - Includes soft-deleted servers only when `status=deleted`.
  - `q` matches the server name, IP or team name.
  - Props also carry `statuses` and `modes` (`{value, label}` lists) for the filters.
- Produces: `DeploymentDirectory::list(?string $q, ?DeploymentStatus $status): array`. Each row:

  ```
  {ulid, application: name, server: name, team: name, status, trigger, branch,
   commit: short sha|null, failureReason: string|null, duration: seconds|null, createdAt}
  ```

  `q` matches the application or team name.

- [ ] **Step 1: Write the failing tests:**
  - `it('lists servers from every team with filters')`:
    - two teams;
    - one managed Ready server, one BYO Failed server;
    - `status=failed` returns the one row with `team.name`;
    - `mode=managed` returns the other;
    - an unknown `status=bogus` gives `assertSessionHasErrors('status')`.
  - `it('never sends server secrets')`: props JSON contains neither the agent token nor the private key value of a server's SSH key.
  - `it('lists deployments from every team, failed ones with their reason')`:
    - a failed deployment with `failure_reason` 'Build failed';
    - `status=failed` returns it with `failureReason`;
    - `duration` is `finished_at - started_at` in seconds.
- [ ] **Step 2: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: FAIL (404).
- [ ] **Step 3: Implement** the services (eager-load `team.owner`, `providerAccount`, `application.server.team`), the controllers (validate `status`/`mode` with `Rule::enum`) and the routes `GET servers` → `admin.servers.index` and `GET deployments` → `admin.deployments.index`.
- [ ] **Step 4: Pages:**
  - tables with filter selects and search; status shown with the existing `ServerStatus` / `DeploymentStatus` components;
  - server rows show the team and owner email;
  - deployment rows show `failureReason` beneath the status for failed rows;
  - empty states: "No servers match these filters." and "No deployments match these filters."
- [ ] **Step 5: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: PASS.
- [ ] **Step 6: Commit** `feat(admin): servers and deployments across teams`.

### Task 4: Subscriptions

**Files:**
- Create: `app/Domains/Platform/Directory/SubscriptionDirectory.php`, `app/Http/Controllers/Admin/SubscriptionController.php`, `resources/js/pages/admin/subscriptions.tsx`
- Modify: `routes/admin.php`
- Test: `tests/Feature/Admin/AdminDirectoryTest.php`

**Interfaces:**
- Consumes: `Page`, `TeamPlan::for(Team)`, the `onPlan(Team, price, status)` test helper in `tests/Pest.php`.
- Produces: `SubscriptionDirectory::list(?string $q, ?string $state): array`, with `state` one of `active | past_due | canceled | dunning`. Each row:

  ```
  {team: {ulid, name}, owner: email, plan: name, status: stripe_status,
   endsAt: ISO|null, dunning: {step, reason, since}|null,
   stripeUrl: 'https://dashboard.stripe.com/customers/{stripe_id}'|null, createdAt}
  ```

  - One row per `default` subscription.
  - `dunning` state means teams whose `dunning_step` is not null, including teams with no subscription (reason `no_subscription`). They appear with `plan` 'Free' and `status` null.
  - Props also carry `counts: {active, pastDue, dunning}`.
- [ ] **Step 1: Write the failing tests:**
  - `it('lists subscriptions with plan, status and dunning')`:
    - an active Pro team (`onPlan($t, 'price_pro')`);
    - a past-due team;
    - a team in dunning with `dunning_reason` `no_subscription`;
    - `counts` is `{active: 1, pastDue: 1, dunning: 1}`;
    - `state=dunning` returns the third with `dunning.reason`.
  - `it('links to the Stripe customer')`: a team with `stripe_id` `cus_9` has `stripeUrl` 'https://dashboard.stripe.com/customers/cus_9'.
- [ ] **Step 2: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the service, the controller (`state` validated with `in:`) and the route `GET subscriptions` → `admin.subscriptions.index`.
  - The page has three counts above the table, filter tabs, and an "Open in Stripe" link (`rel="noreferrer"`, new tab).
  - Empty state: "No subscriptions yet. Teams appear here after their first checkout."
- [ ] **Step 4: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(admin): subscriptions directory`.

### Task 5: Activity logs

**Files:**
- Create: `app/Domains/Platform/Directory/ActivityLog.php`, `app/Http/Controllers/Admin/LogController.php`, `resources/js/pages/admin/logs.tsx`
- Modify: `routes/admin.php`
- Test: `tests/Feature/Admin/AdminDirectoryTest.php`

**Interfaces:**
- Consumes: `Page`, `AuditLog`, `SecurityEvent` (the `audit_logs` changes are already redacted by `AuditLogger`).
- Produces: `ActivityLog::audit(?string $q, ?string $team): array`. Each row:

  ```
  {id, action, team: name|null, user: email|null, subject: "Type #ulid"|null,
   changes: array|null, ip, at}
  ```

  - `q` is a prefix match on `action` or a match on the user's email.
  - `team` is a team ULID.
- Produces: `ActivityLog::security(?string $q): array`. Each row: `{id, type, user: email|null, ip, userAgent, meta, at}`.
  - `q` matches the type prefix or the email.
- Route: `GET logs?tab=audit|security` → `admin.logs.index`. Props: `tab`, `rows`, `filters`.
- [ ] **Step 1: Write the failing tests:**
  - `it('shows audit logs from every team, filtered by action prefix and team')`:
    - entries `billing.plan_edited` (no team) and `team.member_role_changed` (team A);
    - `q=billing.` returns the first;
    - `team={A ulid}` returns the second.
  - `it('shows security events, including failed logins without a user')`:
    - `tab=security`;
    - a `login.failed` event with no user shows `user` null;
    - its meta email is present and no password is.
- [ ] **Step 2: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the service, the controller and the route.
  - The page has two tabs (Audit log / Security events), search, and a team filter (ULID text field that a team link fills).
  - `changes` and `meta` are shown in an expandable `<details>` with formatted JSON.
- [ ] **Step 4: Run** `bin/dev test --filter=AdminDirectoryTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(admin): platform activity logs`.

### Task 6: System health overview

**Files:**
- Create: `app/Domains/Platform/Health/HealthCheck.php` (interface), `app/Domains/Platform/Health/Checks/{DatabaseCheck,RedisCheck,HorizonCheck,SchedulerCheck,ReverbCheck,FailedJobsCheck}.php`, `app/Domains/Platform/Health/SystemHealth.php`, `app/Http/Controllers/Admin/HealthController.php`, `resources/js/pages/admin/health.tsx`
- Modify: `routes/admin.php`, `routes/console.php`, `app/Providers/AppServiceProvider.php` (tag the checks)
- Test: `tests/Feature/Admin/SystemHealthTest.php`

**Interfaces:**
- Produces: `interface HealthCheck { public function name(): string; public function run(): CheckResult; }`, with `final readonly class CheckResult { public function __construct(public string $status /* ok|warning|down */, public string $summary) {} }`.
- Produces: `SystemHealth::report(): array`:

  ```
  {checks: list<{name, status, summary}>,
   queues: list<{name, size}>,
   servers: {ready, offline, failed, suspended},
   recentFailedJobs: list<{uuid, queue, job, error: first line ≤ 200 chars, failedAt}> (latest 10),
   platform: {users, teams, deploymentsToday}}
  ```

  - Each check runs in `try/catch (Throwable)`. A throw becomes `down` with the summary "Check failed: {class basename of exception}"; never the exception message, which may carry a DSN.
- Check rules (each check takes at most 2 s):
  - **Database:** `select 1`.
  - **Redis:** `PING`.
  - **Horizon:** `MasterSupervisorRepository::all()`.
    - empty → down "Horizon isn't running";
    - any paused → warning "Horizon is paused";
    - otherwise ok "{n} supervisors".
  - **Scheduler:** cache key `platform:scheduler-heartbeat`.
    - set every minute by `Schedule::call(...)->everyMinute()->name('Scheduler heartbeat')` in `routes/console.php`;
    - missing or older than 3 minutes → down "No scheduler run since {time|ever}";
    - otherwise ok "Ran {n}s ago".
  - **Reverb:** `fsockopen(config('reverb.servers.reverb.host'), port, timeout 2)`. Ok or down "Can't reach Reverb at host:port".
  - **Failed jobs:** count in `failed_jobs` over the last 24 h.
    - 0 → ok;
    - 1–9 → warning "{n} failed in 24 h";
    - 10 or more → down.
- Queues: `Queue::size()` for `default, metrics, billing, notifications` on `redis` and `provisioning, ssh, deployments` on `redis-long`. A failure gives size null.
- Route: `GET health` → `admin.health`. `Route::redirect('/', '/admin/health')` replaces Task 1's redirect.
- [ ] **Step 1: Write the failing tests** in `SystemHealthTest.php`:
  - `it('reports each dependency and platform counts')`:
    - `checks` names are `['Database', 'Redis', 'Horizon', 'Scheduler', 'Reverb', 'Failed jobs']`;
    - Database is ok;
    - `platform.users` matches the count.
  - `it('shows the scheduler as down until its heartbeat runs, then ok')`:
    - initially down "No scheduler run since ever";
    - run the heartbeat callback (`Artisan::call('schedule:test', ['--name' => 'Scheduler heartbeat'])`, or call `SchedulerCheck::beat()` exposed for the schedule);
    - then ok.
  - `it('keeps rendering when one check fails, without its error message')`:
    - bind a failing `RedisCheck` stub whose `run()` throws `RuntimeException('redis://secret@host')`;
    - the page renders;
    - the Redis status is down with summary "Check failed: RuntimeException";
    - props JSON does not contain `secret@host`;
    - Database is still ok.
  - `it('counts failed jobs in the last day and shows the latest')`:
    - insert 2 `failed_jobs` rows (one 2 days old);
    - status warning "1 failed in 24 h";
    - `recentFailedJobs` has 2 rows, with the error trimmed to its first line.
  - Remove the `->todo()` from Task 1's access test.
- [ ] **Step 2: Run** `bin/dev test --filter='SystemHealthTest|AdminDirectoryTest'`. Expected: FAIL.
- [ ] **Step 3: Implement** the checks, `SystemHealth` (checks resolved by container tag `health.checks`, so tests can swap one), the controller, the routes and the heartbeat schedule.
- [ ] **Step 4: Page** `admin/health` (the admin "Overview"):
  - a checks table (status dot, name, summary);
  - three counts (users, teams, deployments today);
  - servers by status;
  - queue sizes;
  - recent failed jobs with a link to `/horizon/failed`.
  - Polls with `router.reload({ only: ['report'] })` every 30 s while the tab is visible.
- [ ] **Step 5: Run** `bin/dev test --parallel`, `bin/dev pnpm run check:fix`, `types:check`, `test`, `build`, PHPStan and Pint.
  - Expected: all green.
  - Visual check, light and dark, at 375 px: health, users and the user page.
- [ ] **Step 6: Commit** `feat(admin): system health overview`.
