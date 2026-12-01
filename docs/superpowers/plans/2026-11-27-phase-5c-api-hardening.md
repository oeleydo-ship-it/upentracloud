# Phase 5c: API v1 Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Make the existing (uncommitted) API v1 safe and predictable for real bearer-token clients: correct tenant and IP-allowlist enforcement, tokens bound to one team, uniform abilities, errors, pagination, rate limits, expiry, and an OpenAPI spec that matches the routes.

**Architecture:** Keep the existing controllers in `app/Http/Controllers/Api/V1`. Move cross-cutting concerns out of controllers: Sanctum's `ability` route middleware replaces the per-method `abort_unless(tokenCan(...))`, a small `ApiPagination` helper shapes every list, and named rate limiters key on the token. Tenancy for API requests comes from the token's own `team_id`, not the user's current UI team.

**Tech Stack:** Laravel 12, Sanctum personal access tokens, Pest, PHPStan, Pint. Tests run in Docker: `docker compose exec -T app php artisan test --compact --filter=<name>`.

**Spec:** this plan (no separate spec). Scope agreed with the user on 2026-11-27: "harden the existing api". Builds on the uncommitted API in `routes/api.php`, `app/Http/Controllers/Api/V1/*`, `app/Http/Controllers/ApiDocsController.php`.

## Global Constraints

- Every list endpoint returns `{"data": [...], "meta": {"currentPage", "lastPage", "perPage", "total"}}`.
- Every error body is `{"message": string}` (plus `errors` for 422). Never HTML for `api/*`.
- Abilities stay exactly `read`, `write`, `deploy` (`ApiTokenController::ABILITIES`). Abilities never widen the team role: Gate checks stay in controllers.
- Presenters keep `withSecrets = false` on every API path. No env values, DB passwords, webhook secrets or private keys in any API response.
- Tests use real bearer tokens (`$this->withToken($plainText)`), not `Sanctum::actingAs`, wherever middleware order matters. `Sanctum::actingAs` sets the user before group middleware runs and hides the bugs this phase fixes.
- Out of scope (phase 5d): trusted-proxy / Cloudflare real-IP restore, preventing an owner from locking themselves out via the IP allowlist, WAF tuning.

## Review Focus

1. A token created while the user was on team A, used after they switched the UI to team B, must still act on team A only. (Task 2)
2. A team with an IP allowlist must reject API calls from outside it, with a real bearer token. (Task 1)
3. A token whose user was removed from the token's team must get 403, not data from another team. (Task 2)
4. `per_page=0`, `per_page=1000`, `per_page=abc` must clamp to 1..100 (default 25), never 500. (Task 4)
5. Another team's ULID on any `{server}`, `{application}` or `{deployment}` must be a JSON 404 that doesn't reveal the record exists. (Task 3)

---

### Task 1: Resolve tenant and IP allowlist for real bearer tokens

> **Result (2026-11-27):** both tests passed with no code change. The middleware priority list already sorts `auth:sanctum` ahead of `ResolveCurrentTeam` and `EnforceTeamIpAllowlist`. The hypothesis below was wrong. The tests stay as regression guards; `RequestUser` was not created. Task 2 reads the token from `$request->user()->currentAccessToken()`.

`ResolveCurrentTeam` and `EnforceTeamIpAllowlist` run in the `api` group before route-level `auth:sanctum`, so `$request->user()` is null for bearer tokens: no team resolves (every list is empty, every binding 404s) and the IP allowlist is skipped. `EnsureAccountActive` already handles this by also asking the `sanctum` guard.

**Files:**
- Create: `app/Http/Support/RequestUser.php`
- Modify: `app/Http/Middleware/ResolveCurrentTeam.php`, `app/Http/Middleware/EnforceTeamIpAllowlist.php`, `app/Http/Middleware/EnsureAccountActive.php`
- Test: `tests/Feature/Api/V1/BearerTokenTenancyTest.php`

**Interfaces:**
- Produces: `RequestUser::resolve(Request $request): ?User`. Returns `$request->user()`, or for `api/*` requests `Auth::guard('sanctum')->user()`. Used by all three middleware.

- [x] **Step 1: Write the failing tests**
  - `test('bearer token lists the token team servers')`: user with personal team plus one Ready server, `createToken('t', ['read'])`, `withToken($plain)->getJson('/api/v1/servers')` → 200, `assertJsonCount(1, 'data')`.
  - `test('bearer token is blocked outside the team ip allowlist')`: add `IpRestriction` `203.0.113.0/24` for the team, request from `withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])` → 403, `assertJsonPath('message', "Your IP address is not on this team's allowlist.")`; same request from `203.0.113.9` → 200.
- [x] **Step 2: Run them.** `--filter=BearerTokenTenancyTest`. Expected: FAIL (count 0; allowlist returns 200).
- [x] **Step 3: Implement `RequestUser::resolve`** and use it in the three middleware (replace `EnsureAccountActive`'s inline fallback).
- [x] **Step 4: Run them.** Expected: PASS. Also run `--filter=AddedFeaturesTest` (still PASS).
- [x] **Step 5: Commit** `fix(api): resolve team and ip allowlist for bearer tokens`

### Task 2: Bind each token to one team

**Files:**
- Create: `database/migrations/2026_11_27_100000_add_team_id_to_personal_access_tokens_table.php` (nullable `team_id` FK → `teams`, `cascadeOnDelete`. Sanctum's table already has `expires_at`; Task 6 uses it.)
- Modify: `app/Http/Controllers/Settings/ApiTokenController.php` (store sets `team_id` = current team; index shows the team name), `app/Http/Middleware/ResolveCurrentTeam.php`, `resources/js/pages/settings/api-tokens.tsx`
- Test: `tests/Feature/Api/V1/TokenTeamBindingTest.php`

**Interfaces:**
- Consumes: nothing from Task 1 (see its result note).
- Produces: personal access tokens carry `team_id`. For a Sanctum `PersonalAccessToken` request, `ResolveCurrentTeam` sets the current team to `Team::find($token->team_id)` when the user still belongs to it. When the user no longer belongs to it, or `team_id` is null (legacy token), it responds `403 {"message": "This token is not valid for any of your teams."}`.

- [x] **Step 1: Write the failing tests**
  - `test('token keeps acting on the team it was created for after the user switches team')`: user in teams A and B, token created via `POST settings/api-tokens` while on A, then `current_team_id` = B; `GET /api/v1/servers` returns only A's server.
  - `test('token is refused after its user leaves the token team')` → 403 with the message above.
  - `test('legacy token without a team is refused')` → 403.
  - `test('api tokens page shows each token team')`: Inertia prop `tokens.0.team` equals team A's name.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** the migration, the store change, and the resolver branch. Membership check uses the existing team membership relation on `User`.
- [x] **Step 4: Run them.** Expected: PASS.
- [x] **Step 5: Commit** `feat(api): bind personal access tokens to a team`

### Task 3: Abilities as route middleware, uniform JSON errors

**Files:**
- Modify: `bootstrap/app.php` (alias `ability` → `Laravel\Sanctum\Http\Middleware\CheckForAnyAbility`, `abilities` → `CheckAbilities`), `routes/api.php`, all four `Api/V1` controllers (delete the `abort_unless(tokenCan(...))` lines)
- Test: `tests/Feature/Api/V1/AbilitiesAndErrorsTest.php`

**Interfaces:**
- Produces: GET routes use `ability:read`; `servers/{server}/reboot` uses `ability:write`; `deploy` and `rollback` use `ability:deploy`. Missing ability → `403 {"message": "Invalid ability provided."}` (Sanctum's `MissingAbilityException`, rendered as JSON).

- [x] **Step 1: Write the failing tests** (a Pest dataset over every `api.v1.*` route name, built from `Route::getRoutes()`, so new routes are covered automatically)
  - `test('every v1 route rejects a token without its ability')`: token with no abilities (`[]`) → 403 JSON on each route.
  - `test('unauthenticated v1 request is a json 401')` → `assertExactJson(['message' => 'Unauthenticated.'])`.
  - `test('another team ulid is a json 404')` for `servers.show`, `applications.show`, `applications.deployments.rollback` (deployment belongs to another app on the same team: also 404 via `scopeBindings`).
  - `test('reboot of a non-ready server is a json 422')` → `assertJsonValidationErrors('server')`.
  - `test('viewer role with a deploy token cannot deploy')` → 403 (Gate still applies).
- [x] **Step 2: Run them.** Expected: the ability dataset may already PASS (controllers check `tokenCan` today); it is the safety net for the refactor. Record which of the 401/404/422/viewer tests fail; those are the real gaps.
- [x] **Step 3: Implement** the aliases and route middleware; delete controller ability checks.
- [x] **Step 4: Run them**, plus `--filter=AddedFeaturesTest`. Expected: PASS.
- [x] **Step 5: Commit** `refactor(api): enforce token abilities as route middleware`

### Task 4: Consistent pagination on every list

> **Result (2026-11-30):** done. `per_page` also clamps negatives to 1; `page` falls back to 1 when not a number and is capped at 1,000,000 so the OFFSET cannot overflow. The deployments list keeps `canRollback` through the new `ApplicationPresenter::deploymentRow()` closure instead of making `deployment()` public.

**Files:**
- Create: `app/Http/Controllers/Api/V1/Concerns/PaginatesResponses.php`
- Modify: `ServerController::index`, `ApplicationController::index`, `DeploymentController::index`, `ResourceController::{databases,domains,templates}`
- Test: `tests/Feature/Api/V1/PaginationTest.php`

**Interfaces:**
- Produces: trait method `paginated(Request $request, Builder $query, callable $present): JsonResponse`. Reads `per_page` (int, clamp 1..100, default 25, non-numeric → 25) and `page`; returns the Global Constraints shape. `DeploymentController::index` paginates the deployments query directly instead of `$presenter->deployments()` (latest first; expose a public `ApplicationPresenter::deployment(Deployment $d): array` by making the existing private method public).

- [x] **Step 1: Write the failing tests**
  - `test('lists clamp per_page')` with dataset `['0' => 1, '1000' => 100, 'abc' => 25, '' => 25]` asserting `meta.perPage` on `/api/v1/domains`.
  - `test('every v1 list returns data and meta')` over the six list routes: `assertJsonStructure(['data', 'meta' => ['currentPage', 'lastPage', 'perPage', 'total']])`.
  - `test('deployments list pages newest first')`: 30 deployments, `per_page=10` → `meta.lastPage` 3, first item is the newest ULID.
- [x] **Step 2: Run them.** Expected: FAIL (no `meta` on databases/domains/templates, no `perPage`).
- [x] **Step 3: Implement** the trait and switch the six actions to it.
- [x] **Step 4: Run them.** Expected: PASS.
- [x] **Step 5: Commit** `feat(api): paginate every v1 list`

### Task 5: Per-token rate limits

> **Result (2026-11-30):** done. The limiters live in `AppServiceProvider::configureApiRateLimits`, and write/deploy routes get both limiters. There is no IP-fallback test: `auth:sanctum` runs before `throttle`, so a request with no token gets a 401 before any limiter sees it. The IP key only matters if that order ever changes. The per-token test calls `forgetGuards()` between tokens because the test client caches the first token's user.

**Files:**
- Modify: `app/Providers/AppServiceProvider.php` (or the existing provider that registers limiters for the app: follow `FortifyServiceProvider`'s pattern), `routes/api.php` (replace `throttle:60,1` with `throttle:api-v1`; add `throttle:api-v1-writes` to the three POST routes)
- Test: `tests/Feature/Api/V1/RateLimitTest.php`

**Interfaces:**
- Produces: limiter `api-v1`: 120/min by `'token:'.$token->id`, fallback `'ip:'.$request->ip()`. Limiter `api-v1-writes`: 10/min by the same key. 429 body `{"message": "Too Many Attempts."}` with `Retry-After` header.

- [x] **Step 1: Write the failing tests**
  - `test('reads are limited per token')`: 120 GETs OK, 121st → 429 with `Retry-After`; a second token for the same user is still 200.
  - `test('writes have a tighter limit')`: 11th `POST .../reboot` in a minute → 429 (use `FakeProvider` so reboots succeed).
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** the two limiters.
- [x] **Step 4: Run them.** Expected: PASS.
- [x] **Step 5: Commit** `feat(api): per-token rate limits`

### Task 6: Token expiry and a safe `/me` endpoint

> **Result (2026-11-30):** done. If `expires_in_days` is left out (an older client), the token gets the 90-day default; an empty value means it never expires. `UserSuspensionTest` now checks a suspended user against `/api/v1/me` with a real bearer token. Also fixed a Task 2 bug: the tokens page passed its own `currentTeam` string prop, which overrode the shared `currentTeam` object and crashed the sidebar header. It is now `tokenTeam`.

**Files:**
- Modify: `ApiTokenController::store` (validate `expires_in_days` in `[30, 90, 365]` or null for never; pass `now()->addDays(...)` as `createToken`'s third argument), `resources/js/pages/settings/api-tokens.tsx` (expiry select, default 90; show expiry in the list), `routes/api.php` (delete the `/user` closure; add `GET v1/me` with `ability:read`)
- Create: `app/Http/Controllers/Api/V1/MeController.php`
- Test: `tests/Feature/Api/V1/TokenExpiryAndMeTest.php`

**Interfaces:**
- Produces: `GET /api/v1/me` → `{"data": {"name", "email", "team": {"ulid", "name"}, "abilities": [...], "tokenExpiresAt": iso8601|null}}`. Nothing else from `User`.

- [x] **Step 1: Write the failing tests**
  - `test('expired token is a 401')`: token created with 30 days, `travel(31)->days()` → 401.
  - `test('token expiry must be an allowed value')`: `expires_in_days=7` → validation error.
  - `test('me returns only safe fields')`: `assertExactJsonStructure` on the shape above; `/api/user` → 404.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run them.** Expected: PASS.
- [x] **Step 5: Commit** `feat(api): token expiry and /me endpoint`

### Task 7: OpenAPI spec matches the routes

> **Result (2026-11-30):** done. Shared `components.parameters` (Page, PerPage), `components.responses` (401/403/404/422/429) and schemas (Error, ValidationError, PaginationMeta). `OpenApiSpecTest` also fails when the spec documents an operation with no matching route.

**Files:**
- Modify: `app/Http/Controllers/ApiDocsController.php` (add `/me`; `per_page`/`page` query parameters on lists; `401/403/404/422/429` responses referencing a shared `components.schemas.Error`; `Paginated` meta schema)
- Test: `tests/Feature/Api/V1/OpenApiSpecTest.php`

**Interfaces:**
- Consumes: route middleware from Tasks 3 and 5.

- [x] **Step 1: Write the failing tests**
  - `test('spec documents every v1 route with its ability')`: for each `api.v1.*` route, the path (with `/api/v1` stripped) and method exist in `GET /docs/api.json` `paths`, and its `x-ability` equals the route's `ability:` middleware value. Fails on `/me` and on any drift.
  - `test('spec lists are documented as paginated')`: each GET list operation has `per_page` and `page` parameters.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** the spec changes.
- [x] **Step 4: Run them.** Expected: PASS.
- [x] **Step 5: Commit** `docs(api): keep the OpenAPI spec in step with the routes`

### Task 8: Final verification

> **Result (2026-11-30):** run natively (Herd PHP 8.4, SQLite in-memory; Docker was down). All 65 API, token and suspension tests pass. PHPStan on the changed files: no errors. Pint: clean. `tsc`: 0 errors. Full suite: 968 passed, 15 failed, all outside the API: the known SQLite gaps (4 lock tests, 2 SeededTemplates, Cloudflare/certbot, DashboardController DB-facade arch rule) and 7 in billing/admin/deploy code with uncommitted edits from other work (plan edit, admin user search, managed-server card message, hostile repo URL quoting, Laravel deploy stages, metrics sample buffering, admin settings page). Manual check on the native app: created a token in the UI (90-day expiry shown), called `/api/v1/me` and `/api/v1/servers?per_page=abc` with it, then deleted the test tokens. The dev SQLite database needed `php artisan migrate` for the Task 2 `team_id` column.

- [x] Run the full suite: `docker compose exec -T app php artisan test --compact` → all pass (any pre-existing failures from the uncommitted work are listed for the user, not silently fixed).
- [x] `docker compose exec -T app vendor/bin/phpstan analyse` → no new errors.
- [x] `docker compose exec -T app vendor/bin/pint --test` → clean.
- [x] Manual check: create a token in the UI at http://localhost:8080/settings/api-tokens and run `curl -H "Authorization: Bearer <token>" http://localhost:8080/api/v1/servers`. Expect the team's servers.
