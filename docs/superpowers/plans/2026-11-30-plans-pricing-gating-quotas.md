# Plans, Feature Gating and Quotas Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Extend the phase 5a plans so each of the four tiers carries more quotas (databases, custom domains, backup schedules, backup retention, API tokens, API rate) and feature switches (API access, IP allowlist, hourly backups), all editable by the super admin, with an early warning at 80% and a hard block with an upgrade prompt at 100%.

**Architecture:** Keep plan data as columns on `plans` (as phase 5a does): nullable int = quota (null = unlimited), boolean = feature. `PlanLimitGuard` stays the one place that counts and enforces; it gains the new resources, `ensureFeature()` and a `nearing` flag on `quota()`. A daily job emails owners once per resource per month at ≥80%. No new tables except `plan_limit_warnings` (dedupe for those emails).

**Tech Stack:** Laravel 13, Inertia/React, Cashier, Sanctum, Pest. Tests run natively: `export PATH="/c/Users/Eleydo Family/.config/herd/bin/php84:$PATH"; DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact --filter=<name>`.

**Spec:** this plan; amends spec §9.1. Agreed with the user on 2026-11-30.

## Decisions (agreed)

Seeded defaults (all admin-editable; ∞ = null):

| | Free | Starter | Pro | Business |
|---|---|---|---|---|
| Servers / apps / deploys a month / members (unchanged) | 1 / 2 / 50 / 1 | 3 / 15 / 500 / 3 | 15 / ∞ / 5,000 / 10 | ∞ |
| `max_databases` | 2 | 10 | 50 | ∞ |
| `max_domains` (custom domains, whole team) | 2 | 20 | 100 | ∞ |
| `max_backup_schedules` | 1 | 5 | 25 | ∞ |
| `max_backup_retention_days` | 7 | 14 | 30 | 90 |
| `hourly_backups` | no | no | yes | yes |
| `api_access` / `max_api_tokens` | no / 0 | yes / 3 | yes / 10 | yes / ∞ |
| `api_requests_per_minute` | 60 | 60 | 120 | 300 |
| `ip_allowlist` | no | no | yes | yes |
| `priority_support` (unchanged) | no | no | no | yes |

- "Limits only" stays possible: the admin can switch every feature on for every plan.
- At the limit: banner from 80% (`quota.nearing`), hard block at 100% (`ValidationException` on `plan`, "Upgrade to add more"), email to team owners once per resource per calendar month when ≥80%.
- Downgrade never removes or disables anything:
  - IP allowlist: existing rules keep being enforced (security), can be deleted, none added.
  - Backups: existing schedules keep running; new ones must fit the plan (count, retention, hourly).
  - API: existing tokens keep working until they expire; a new token needs `api_access` and a free token slot. API calls from a team without `api_access` still work for tokens it already has (agreed: "existing tokens keep working").

## Builder's calls

- Database quota is enforced where a person adds a database (`DatabaseController::store`, `AppRuntimeController::autoDatabase`), not in the deploy pipeline's auto-provisioning (`CloneStage`): a deploy must never fail on a quota. Those databases still count toward usage.
- API token quota counts the team's unexpired tokens (any member's), since tokens are bound to a team (phase 5c).
- The API rate limit keys stay per token; only the per-minute number comes from the token team's plan. The write limiter (10/min) is unchanged.
- The 80% email is a daily scheduled job, not sent inline on create: one code path, no slowdown on create, and the banner already covers the moment.
- Messages name the cheapest active plan that has a feature: "IP allowlists are on the Pro plan and up. Upgrade to use them."

## Global Constraints

- Every quota check runs through `PlanLimitGuard::ensure()` inside the create's transaction (team row lock), like phase 5a.
- Errors use the `plan` key so the existing `PlanLimitAlert` shows them.
- Nothing existing is deleted, paused or revoked by a plan change.
- Don't commit: this checkout holds uncommitted phase 5c / Codex work in several files this plan touches. Commits wait for the user's OK.

## Review Focus

1. Two concurrent creates at `limit - 1` can't both succeed (team lock covers the new resources). (Task 2)
2. A Free team can't create an API token or add an IP rule, but a downgraded team's existing rules stay enforced and tokens keep working. (Tasks 3, 4)
3. Retention above the plan maximum and hourly frequency on Starter are refused server-side, not just hidden in the UI. (Task 5)
4. A warning email is sent at most once per team, resource and month. (Task 7)

---

### Task 1: Plan columns and seeded defaults

**Files:**
- Create: `database/migrations/2026_11_30_100000_add_quotas_and_features_to_plans_table.php` (adds the columns; backfills the four seeded slugs with the table above), `plan_limit_warnings` table (`team_id` FK cascade, `resource`, `period` `Y-m`, unique on all three)
- Modify: `app/Domains/Billing/Models/Plan.php` (fillable, casts, phpdoc), `database/seeders/PlanSeeder.php`
- Test: `tests/Feature/Billing/BillingSchemaTest.php`

- [x] **Step 1: Failing test** `seeded plans carry quotas and features`: after `PlanSeeder`, Pro has `max_databases` 50, `ip_allowlist` true, `api_requests_per_minute` 120; Free has `api_access` false, `max_api_tokens` 0.
- [x] **Step 2: Run** → FAIL (unknown column).
- [x] **Step 3: Implement** migration, model, seeder.
- [x] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(billing): plan quotas and feature switches` (after user OK)

### Task 2: Guard the new quotas; `nearing` on quota()

**Files:**
- Modify: `app/Domains/Billing/Services/PlanLimitGuard.php`, `app/Domains/Billing/Services/UsageMeter.php`, `app/Http/Controllers/Servers/DatabaseController.php`, `app/Http/Controllers/Apps/AppRuntimeController.php`, `app/Domains/Domains/Actions/AddDomain.php`, `app/Http/Controllers/BackupsController.php`
- Test: `tests/Feature/Billing/PlanQuotasTest.php`

**Interfaces:**
- `PlanLimitGuard::RESOURCES` = servers, apps, deploys, members, databases, domains, backup_schedules, api_tokens.
- `ensure(Team, 'databases'|'domains'|'backup_schedules'|'api_tokens')`. Counts: team `DatabaseInstance`s; team `Domain`s with `kind = custom`; team `BackupSchedule`s; team `personal_access_tokens` with `expires_at` null or future.
- `quota()` gains `nearing: bool` (limit > 0, not reached, used ≥ 80% of limit, rounded up).

- [x] **Step 1: Failing tests:** Free team's third database via `POST servers/{s}/databases` → `errors.plan` "Your Free plan includes 2 databases. Upgrade to add more."; third custom domain refused; second backup schedule refused; `quota()` for 4 of 5 → `nearing` true, `reached` false.
- [x] **Step 2: Run** → FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** → PASS, plus `--filter=PlanLimitsTest`.
- [ ] **Step 5: Commit** `feat(billing): quotas for databases, domains, backups and api tokens`

### Task 3: Feature gates (API tokens, IP allowlist)

**Files:**
- Modify: `PlanLimitGuard` (`ensureFeature`, `features`), `app/Http/Controllers/Settings/ApiTokenController.php` (store: `ensureFeature(api_access)` then `ensure(api_tokens)`; index passes `apiAccess` + `quota`), `app/Http/Controllers/Teams/IpRestrictionController.php` (store gated, destroy not; index passes `available`)
- Test: `tests/Feature/Billing/PlanFeaturesTest.php`

**Interfaces:**
- `PlanLimitGuard::ensureFeature(Team, 'api_access'|'ip_allowlist'|'hourly_backups', string $field = 'plan')` throws `ValidationException` naming the cheapest active plan that has it.
- `PlanLimitGuard::features(Team): array{apiAccess: bool, ipAllowlist: bool, hourlyBackups: bool}`.

- [x] **Step 1: Failing tests:** Free owner `POST settings/api-tokens` → `errors.plan` "API access is on the Starter plan and up. Upgrade to use it."; Starter team: 4th token refused; Free `POST teams/{t}/ip-restrictions` refused; downgraded team with an existing rule: request from outside still 403, `DELETE` of the rule succeeds.
- [x] **Step 2–4: Run / implement / run.**
- [ ] **Step 5: Commit** `feat(billing): gate api tokens and ip allowlists by plan`

### Task 4: Per-plan API rate limit

**Files:**
- Modify: `app/Providers/AppServiceProvider.php` (`api-v1` limiter reads the token team's plan `api_requests_per_minute`, floor 1)
- Test: `tests/Feature/Api/V1/PlanRateLimitTest.php`

- [x] **Step 1: Failing test:** Starter token (60/min): 60 `GET /api/v1/me` succeed, 61st → 429; Business token gets 300 (`X-RateLimit-Limit: 300`).
- [x] **Step 2–4.**
- [ ] **Step 5: Commit** `feat(api): rate limit follows the team plan`

### Task 5: Backup schedule rules

**Files:**
- Modify: `app/Http/Controllers/BackupsController.php` (`storeSchedule`: `ensure(backup_schedules)` in a transaction, retention ≤ `max_backup_retention_days`, hourly needs `hourly_backups`; `index` passes `backupRules: {maxRetentionDays, hourly, quota}`), `resources/js/pages/backups/*` (disable options outside the plan, show `PlanLimitAlert`)
- Test: `tests/Feature/Billing/PlanFeaturesTest.php`

- [x] **Step 1: Failing tests:** Starter: `retention_days` 30 → `errors.retention_days` "Your Starter plan keeps backups up to 14 days."; `frequency` hourly → `errors.frequency` "Hourly backups are on the Pro plan and up…"; Pro hourly 30 days → created.
- [x] **Step 2–4.**
- [ ] **Step 5: Commit** `feat(backups): schedules follow plan retention and frequency`

### Task 6: Admin and billing UI

**Files:**
- Modify: `app/Http/Controllers/Admin/PlanController.php` (validate + save new fields), `resources/js/pages/admin/plans.tsx` (inputs), `app/Http/Controllers/Teams/BillingController.php` (`limits` + `features` per plan; `quotas` for the team), `resources/js/pages/teams/billing.tsx` (usage bars for every quota, feature rows in the plan cards), `resources/js/components/upentra/plan-limit-alert.tsx` (caution style when `nearing`), `resources/js/components/upentra/usage-bar.tsx` (caution colour from 80%), create pages that already show quotas (show the nearing banner), databases / domains / api-tokens / ip-restrictions pages (quota or "upgrade" banner)
- Test: `tests/Feature/Admin/AdminBillingTest.php`, `tests/Feature/Billing/BillingPageTest.php`

- [x] **Step 1: Failing tests:** admin `PUT admin/plans/{pro}` with `max_databases` 60, `ip_allowlist` false saves both; billing page props carry `plans.*.features.ipAllowlist` and `quotas.databases.limit`.
- [x] **Step 2–4.** Plus `npm run types` (tsc) and `npm run lint` clean.
- [ ] **Step 5: Commit** `feat(billing): show and edit the new quotas and features`

### Task 7: 80% warning email

**Files:**
- Create: `app/Domains/Billing/Jobs/WarnNearPlanLimits.php`, `app/Domains/Billing/Notifications/PlanLimitNearing.php`
- Modify: `routes/console.php` (daily), `app/Domains/Billing/BillingServiceProvider.php` if schedules live there
- Test: `tests/Feature/Billing/PlanLimitWarningTest.php`

- [x] **Step 1: Failing tests:** Starter team at 12/15 apps → owners notified once with "You've used 12 of 15 apps"; job run twice same month → one notification; next month again → second; team at 11/15 → none; unlimited → none; admins/members not notified.
- [x] **Step 2–4.**
- [ ] **Step 5: Commit** `feat(billing): warn owners near a plan limit`

### Task 8: Verify

- [x] Full suite, `vendor/bin/phpstan`, `vendor/bin/pint --test` on touched files, `npm run types`, `npm run lint`.
- [x] Update spec §9.1 table to match.
