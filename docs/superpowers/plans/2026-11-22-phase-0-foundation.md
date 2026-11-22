# Phase 0 — Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A running Laravel 13 + Inertia + React app in Docker where a user can sign up, gets a personal team, creates teams, invites members with roles, and a super admin can flip the three server-mode switches, all inside the Upentra design system with CI green.

**Architecture:** Modular monolith. Laravel 13 React starter kit as the base; domain code under `app/Domains/<Module>` with one service provider per module; thin Inertia controllers under `app/Http/Controllers`. Row-level tenancy through `team_id` + a `BelongsToTeam` global scope driven by a `CurrentTeam` resolver.

**Tech Stack:** PHP 8.4, Laravel 13, Inertia 2, React 19, TypeScript, Tailwind 4, Fortify (starter kit auth), Sanctum, Horizon, Reverb, MySQL 8, Redis 7, Pest 4, Larastan, Pint, ESLint, Vitest, Docker Compose, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md` (sections 2, 4, 4.1–4.3, 5 switches, 13, 14, 16, 17)

## Global Constraints

- PHP 8.4 and Laravel 13 only; all PHP/Composer/Artisan commands run inside the `app` container (host PHP is 8.2 and must not be used).
- MySQL 8 and Redis 7; queues on Redis via Horizon; realtime via Reverb.
- Frontend is Inertia + React + TypeScript; no Livewire, no Alpine.
- Every model exposed in URLs/API has a `ulid` column used for route binding; numeric `id` never appears in URLs.
- Every tenant table has `team_id` (indexed FK, cascade on delete) and uses `BelongsToTeam`.
- Roles exactly: `owner`, `admin`, `developer`, `viewer` (spec §4.3 matrix).
- Platform setting keys exactly: `servers.managed.enabled`, `servers.own_provider.enabled`, `servers.byo.enabled` (all default `true`).
- Copy is sentence case; no all-caps labels; buttons name the action ("Create team", "Send invitation").
- Palette tokens exactly: Graphite `#1C232B`, Mist `#EEF1F3`, Paper `#FFFFFF`, Signal Blue `#2B59C3`, Live `#1E8A5A`, Caution `#B7791F`, Halt `#C23A2B`; dark canvas `#151A20`, dark panels `#1C232B`.
- Fonts: Instrument Sans (UI, 400/500/600), IBM Plex Mono (code/logs only), self-hosted via `@fontsource` (no Google Fonts CDN).
- Type scale: 13 / 14 / 16 / 20 / 28 px. Radius: 6 px controls, 10 px panels, 0 on tables.
- Larastan level 8 must pass; Pint must pass; `tsc --noEmit` must pass.

## Review Focus

1. A user whose `current_team_id` points to a team they were removed from (or that was deleted) must silently fall back to their personal team, never a 500 or another tenant's data. → test in Task 6.
2. A team must never end up without an owner: the last owner cannot leave, be removed, or be demoted. → test in Task 7.
3. An invitation link opened by a signed-in user whose email differs from the invited email is rejected with a clear message, not silently accepted. → test in Task 7.
4. Turning a server-mode switch off in the admin panel takes effect on the very next request (cached value is invalidated), not after cache TTL. → test in Task 9.
5. Guessing another team's resource ULID returns 404 (not 403, which leaks existence). → test in Task 6.

---

## File structure

```
compose.yaml                         dev stack
docker/php/Dockerfile                PHP 8.4-fpm dev/prod base
docker/nginx/default.conf
bin/dev                              helper: bin/dev artisan|composer|test|npm …
.github/workflows/ci.yml
app/Domains/
  Shared/                            HasPublicUlid trait, DomainServiceProvider base
  Teams/
    Models/Team.php, TeamMember.php, TeamInvitation.php
    Enums/TeamRole.php, Permission.php
    Contracts/TeamRepository.php
    Repositories/EloquentTeamRepository.php
    Actions/CreateTeam.php, CreatePersonalTeam.php, SwitchTeam.php,
            InviteMember.php, AcceptInvitation.php, ChangeMemberRole.php, RemoveMember.php
    Tenancy/CurrentTeam.php, BelongsToTeam.php, TeamScope.php
    Policies/TeamPolicy.php
    Mail/TeamInvitationMail.php
    TeamsServiceProvider.php
  Audit/
    Models/AuditLog.php, SecurityEvent.php
    Services/AuditLogger.php
    Listeners/RecordAuthSecurityEvents.php
    AuditServiceProvider.php
  Platform/
    Models/PlatformSetting.php
    Services/PlatformSettings.php
    Enums/PlatformSettingKey.php
    Console/MakeSuperAdminCommand.php
    PlatformServiceProvider.php
app/Http/Middleware/ResolveCurrentTeam.php, EnsureSuperAdmin.php
app/Http/Controllers/Teams/*, Admin/PlatformSettingsController.php, Settings/ApiTokenController.php
routes/web.php, routes/admin.php, routes/settings.php
resources/css/app.css                design tokens
resources/js/layouts/app-shell.tsx, admin-shell.tsx
resources/js/components/upentra/     status-dot, empty-state, deployment-track, team-switcher, command-palette
resources/js/pages/teams/*, admin/settings.tsx, settings/api-tokens.tsx
tests/Arch/, tests/Feature/Teams/, tests/Feature/Admin/, tests/Feature/Audit/, tests/Unit/
```

---

### Task 1: Scaffold the app and repository

**Files:**
- Create: whole Laravel 13 React starter kit at repo root (keeping existing `docs/`)
- Create: `.gitignore` additions, initial git repo

**Interfaces:**
- Produces: standard starter-kit layout (`app/`, `resources/js/pages`, `routes/web.php`, `routes/settings.php`, Fortify actions in `app/Actions/Fortify/`). Later tasks reference these paths; if the kit's paths differ, record the real ones in `docs/superpowers/notes/phase-0.md` and use them.

- [ ] **Step 1: Generate the starter kit into a temp folder using a PHP 8.4 container**

Run (PowerShell, repo root):
```powershell
docker run --rm -v "${PWD}:/work" -w /work composer:2 create-project laravel/react-starter-kit scaffold --no-interaction --ignore-platform-req=ext-*
```
Expected: `scaffold/artisan` exists and `scaffold/composer.json` requires `laravel/framework` `^13`.

- [ ] **Step 2: Move scaffold contents to the repo root and remove `scaffold/`**

Expected: `artisan` at root, `docs/superpowers/` untouched.

- [ ] **Step 3: `git init`, set default branch `main`, commit**

```bash
git init -b main
git add -A
git commit -m "chore: scaffold Laravel 13 React starter kit"
```

---

### Task 2: Docker development environment

**Files:**
- Create: `compose.yaml`, `docker/php/Dockerfile`, `docker/nginx/default.conf`, `bin/dev`, `bin/dev.ps1`
- Modify: `.env.example` (DB_HOST=mysql, REDIS_HOST=redis, QUEUE_CONNECTION=redis, CACHE_STORE=redis, SESSION_DRIVER=redis, MAIL_HOST=mailpit, BROADCAST_CONNECTION=reverb)

**Interfaces:**
- Produces: services `app` (php 8.4-fpm), `nginx` (port 8080), `mysql` (8.0, db `upentra`, test db `upentra_test`), `redis` (7), `horizon`, `reverb` (port 8081), `scheduler`, `vite` (node 22, port 5173), `mailpit` (8025). `bin/dev <artisan|composer|test|npm|pnpm> …` forwards into the right container. Every later "Run:" line uses `bin/dev`.

- [ ] **Step 1: Write `docker/php/Dockerfile`** — `php:8.4-fpm` with extensions `pdo_mysql redis pcntl bcmath intl zip gd sockets`, Composer 2 copied from `composer:2`, non-root user matching UID 1000. `horizon`/`reverb`/`scheduler` reuse this image with different commands (`php artisan horizon`, `php artisan reverb:start --host=0.0.0.0 --port=8081`, `php artisan schedule:work`).
- [ ] **Step 2: Write `compose.yaml`** with healthchecks on mysql and redis; `app` depends on both being healthy; mysql init script creates `upentra_test`.
- [ ] **Step 3: Bring the stack up and install**

Run: `docker compose up -d --build` then `bin/dev composer install`, `bin/dev artisan key:generate`, `bin/dev artisan migrate`, `bin/dev npm install`
Expected: `curl -s -o /dev/null -w "%{http_code}" http://localhost:8080/up` prints `200`.

- [ ] **Step 4: Run the starter kit's own tests**

Run: `bin/dev test`
Expected: all starter-kit tests PASS.

- [ ] **Step 5: Commit** — `chore: add Docker dev environment`

---

### Task 3: Platform packages, quality tooling and CI

**Files:**
- Modify: `composer.json`, `package.json`, `bootstrap/app.php`
- Create: `phpstan.neon`, `pint.json`, `vitest.config.ts`, `.github/workflows/ci.yml`, `tests/Arch/ArchitectureTest.php`

**Interfaces:**
- Produces: `laravel/horizon`, `laravel/reverb`, `laravel/sanctum` installed and configured; `larastan/larastan` (level 8), `pestphp/pest-plugin-arch`; npm `vitest`, `@testing-library/react`, `jsdom`. CI job names: `php` (pint, larastan, pest), `js` (eslint, tsc, vitest, vite build), `image` (docker build of `docker/php/Dockerfile`).

- [ ] **Step 1: Install packages** — `bin/dev composer require laravel/horizon laravel/reverb laravel/sanctum`, then `horizon:install`, `install:broadcasting --reverb`, `install:api`. Horizon queues configured: `default, provisioning, deployments, ssh, metrics, billing, notifications` (supervisor balance `auto`).
- [ ] **Step 2: Write arch tests**

```php
arch('no debug calls')->expect(['dd', 'dump', 'ray', 'var_dump'])->not->toBeUsed();
arch('controllers do not query models directly')
    ->expect('App\Http\Controllers')->not->toUse('Illuminate\Support\Facades\DB');
arch('domain enums are enums')->expect('App\Domains\*\Enums')->toBeEnums();
arch('strict types')->expect('App')->toUseStrictTypes();
```

- [ ] **Step 3: Run** `bin/dev test --filter=Architecture` — Expected: PASS (fix any `declare(strict_types=1)` gaps in kit files).
- [ ] **Step 4: Run** `bin/dev composer exec phpstan analyse` and `bin/dev composer exec pint --test` — Expected: no errors (baseline only for vendor-generated kit files if unavoidable, listed in `phpstan-baseline.neon`).
- [ ] **Step 5: Write `.github/workflows/ci.yml`** — services mysql:8 + redis:7, PHP 8.4 via `shivammathur/setup-php`, Node 22; runs the three jobs above on push and PR.
- [ ] **Step 6: Commit** — `chore: add Horizon, Reverb, Sanctum, quality tooling and CI`

---

### Task 4: Domain module skeleton and public ULIDs

**Files:**
- Create: `app/Domains/Shared/DomainServiceProvider.php`, `app/Domains/Shared/Concerns/HasPublicUlid.php`
- Modify: `bootstrap/providers.php`
- Test: `tests/Unit/Shared/HasPublicUlidTest.php`

**Interfaces:**
- Produces: `abstract class DomainServiceProvider extends ServiceProvider` with `protected array $bindings` (interface ⇒ implementation) and `protected array $policies` (model ⇒ policy) registered automatically. Trait `HasPublicUlid`: fills `ulid` on `creating`, `getRouteKeyName(): string` returns `'ulid'`. Every later model uses it; every later migration has `$table->ulid('ulid')->unique();`.

- [ ] **Step 1: Write failing test**

```php
it('assigns a ulid on create and routes by it', function () {
    $model = TestUlidModel::create(['name' => 'x']);   // test-only model + table in test
    expect($model->ulid)->toHaveLength(26)
        ->and($model->getRouteKeyName())->toBe('ulid');
});
```

- [ ] **Step 2: Run** `bin/dev test --filter=HasPublicUlid` — Expected: FAIL (trait missing).
- [ ] **Step 3: Implement trait and base provider.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(shared): domain service provider base and public ULIDs`

---

### Task 5: Teams, roles and personal team on registration

**Files:**
- Create: migrations `create_teams_table` (`id, ulid, owner_id FK users, name, personal_team bool, timestamps`), `create_team_members_table` (`team_id, user_id, role string, timestamps`, unique `[team_id,user_id]`), `add_team_fields_to_users_table` (`current_team_id` nullable FK nullOnDelete, `is_super_admin` bool default false)
- Create: `app/Domains/Teams/{Models,Enums,Contracts,Repositories,Actions,Policies}/…`, `TeamsServiceProvider.php`
- Modify: `app/Models/User.php`, `app/Actions/Fortify/CreateNewUser.php`
- Test: `tests/Unit/Teams/TeamRoleTest.php`, `tests/Feature/Teams/CreateTeamTest.php`, `tests/Feature/Teams/RegistrationCreatesPersonalTeamTest.php`

**Interfaces:**
- Produces:
  - `enum TeamRole: string { Owner='owner'; Admin='admin'; Developer='developer'; Viewer='viewer'; public function can(Permission $p): bool; }`
  - `enum Permission: string { ManageBilling; DeleteTeam; ManageMembers; ManageProviders; ManageServers; ManageApplications; Deploy; ManageDomains; ManageDatabases; ViewResources; }` — mapping exactly the spec §4.3 matrix (Owner all; Admin all but ManageBilling/DeleteTeam; Developer ManageApplications, Deploy, ManageDomains, ManageDatabases, ViewResources; Viewer ViewResources).
  - `User::teams(): BelongsToMany` (pivot `role`), `User::ownedTeams(): HasMany`, `User::currentTeam(): BelongsTo`, `User::roleOn(Team $team): ?TeamRole`, `User::hasPermission(Team $team, Permission $p): bool`, `User::personalTeam(): Team`.
  - `UserFactory::withPersonalTeam()` and `UserFactory::superAdmin()` states.
  - `interface TeamRepository { findForUser(User $u, string $ulid): ?Team; personalTeamOf(User $u): Team; ownersOf(Team $t): Collection; }`
  - `CreateTeam::handle(User $owner, string $name): Team` (adds owner as `owner` member, sets current team), `CreatePersonalTeam::handle(User $u): Team` (name "{first name}'s team", `personal_team=true`).

- [ ] **Step 1: Write failing tests**

```php
it('maps the RBAC matrix', function (TeamRole $role, Permission $p, bool $expected) {
    expect($role->can($p))->toBe($expected);
})->with([
    [TeamRole::Owner, Permission::ManageBilling, true],
    [TeamRole::Admin, Permission::ManageBilling, false],
    [TeamRole::Admin, Permission::ManageServers, true],
    [TeamRole::Developer, Permission::ManageServers, false],
    [TeamRole::Developer, Permission::Deploy, true],
    [TeamRole::Viewer, Permission::Deploy, false],
    [TeamRole::Viewer, Permission::ViewResources, true],
]);

it('creates a personal team on registration', function () {
    $this->post('/register', ['name' => 'Ada Lovelace', 'email' => 'ada@example.com',
        'password' => 'password-123!', 'password_confirmation' => 'password-123!']);
    $user = User::whereEmail('ada@example.com')->first();
    expect($user->currentTeam->name)->toBe("Ada's team")
        ->and($user->currentTeam->personal_team)->toBeTrue()
        ->and($user->roleOn($user->currentTeam))->toBe(TeamRole::Owner);
});

it('creates a team and switches to it', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $this->actingAs($user)->post('/teams', ['name' => 'Acme'])->assertRedirect();
    expect($user->fresh()->currentTeam->name)->toBe('Acme');
});
```

- [ ] **Step 2: Run** `bin/dev test --filter=Teams` — Expected: FAIL.
- [ ] **Step 3: Implement migrations, models (Team uses `HasPublicUlid`), enums, repository, actions, `UserFactory::withPersonalTeam()`, `TeamController@store` (validates name required, max 80) and hook `CreatePersonalTeam` into `CreateNewUser`.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(teams): teams, RBAC roles and personal team on registration`

---

### Task 6: Tenant context and team scoping

**Files:**
- Create: `app/Domains/Teams/Tenancy/CurrentTeam.php`, `BelongsToTeam.php`, `TeamScope.php`, `app/Domains/Teams/Actions/SwitchTeam.php`, `app/Http/Middleware/ResolveCurrentTeam.php`
- Modify: `bootstrap/app.php` (append middleware to `web` group after auth), `app/Http/Middleware/HandleInertiaRequests.php` (share `currentTeam {ulid,name,role}`, `teams[]`)
- Test: `tests/Feature/Teams/TenantScopingTest.php`

**Interfaces:**
- Consumes: `TeamRepository::personalTeamOf()`, `User::roleOn()`.
- Produces:
  - `CurrentTeam` (scoped singleton): `set(Team $t): void`, `get(): ?Team`, `id(): ?int`, `bypass(callable $fn): mixed`.
  - Trait `BelongsToTeam`: adds `TeamScope` (where `team_id = CurrentTeam::id()` when set), auto-fills `team_id` on creating, `team(): BelongsTo`, static `withoutTeamScope()`.
  - `ResolveCurrentTeam`: if user's `current_team_id` is null or user is no longer a member, reset it to personal team before setting `CurrentTeam`.
  - `PUT /current-team` (`SwitchTeam::handle(User $u, Team $t)`; 403 if not a member).
  - Inertia shared props: `currentTeam: {ulid, name, role}`, `teams: {ulid, name}[]`.

- [ ] **Step 1: Write failing tests** (use a test-only `Widget` model with `BelongsToTeam` + `HasPublicUlid` and a test route `GET /test/widgets/{widget}`)

```php
it('only lists the current team rows', function () { /* two teams, widgets in each, expect count 1 */ });

it('returns 404 for another team\'s ulid', function () {
    [$alice, $bob] = [User::factory()->withPersonalTeam()->create(), User::factory()->withPersonalTeam()->create()];
    $bobWidget = CurrentTeam::bypass(fn () => Widget::create(['team_id' => $bob->current_team_id, 'name' => 'b']));
    $this->actingAs($alice)->get("/test/widgets/{$bobWidget->ulid}")->assertNotFound();
});

it('falls back to the personal team when removed from the current team', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $other = Team::factory()->create();
    $user->forceFill(['current_team_id' => $other->id])->save();   // not a member
    $this->actingAs($user)->get('/dashboard')->assertOk();
    expect($user->fresh()->current_team_id)->toBe($user->personalTeam()->id);
});

it('refuses to switch to a team the user is not in', function () { /* PUT /current-team → 403 */ });
```

- [ ] **Step 2: Run** `bin/dev test --filter=TenantScoping` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(teams): current team resolution and row-level tenant scoping`

---

### Task 7: Members and invitations

**Files:**
- Create: migration `create_team_invitations_table` (`id, ulid, team_id, email, role, token_hash, expires_at, timestamps`, unique `[team_id,email]`)
- Create: `Actions/InviteMember.php`, `AcceptInvitation.php`, `ChangeMemberRole.php`, `RemoveMember.php`, `Policies/TeamPolicy.php`, `Mail/TeamInvitationMail.php`, `app/Http/Controllers/Teams/{TeamMemberController,TeamInvitationController}.php`
- Test: `tests/Feature/Teams/InvitationTest.php`, `tests/Feature/Teams/MembershipTest.php`

**Interfaces:**
- Consumes: `Permission::ManageMembers`, `CurrentTeam`.
- Produces:
  - `InviteMember::handle(Team $t, User $by, string $email, TeamRole $role): TeamInvitation` (role cannot be `owner`; expires in 7 days; mails signed link `/invitations/{ulid}?token=…`; token stored hashed).
  - `AcceptInvitation::handle(TeamInvitation $i, User $u, string $token): Team`.
  - `ChangeMemberRole::handle(Team $t, User $by, User $member, TeamRole $role): void`.
  - `RemoveMember::handle(Team $t, User $by, User $member): void` (also used for "leave team" when `$by === $member`).
  - Exception `LastOwnerException` → validation error "A team needs at least one owner. Make someone else an owner first."

- [ ] **Step 1: Write failing tests**

```php
it('lets an admin invite a developer and the invitee accept', function () { /* Mail::fake, assert sent, accept → member with developer role */ });
it('forbids developers from inviting', function () { /* 403 */ });
it('rejects acceptance by a different signed-in email', function () {
    // invite x@example.com, act as y@example.com, accept → 403 with
    // "This invitation was sent to x@example.com. Sign in with that email to accept it."
});
it('rejects expired invitations', function () { /* travel 8 days → 410 */ });
it('keeps at least one owner', function () {
    // sole owner tries: leave team, demote self to admin, be removed → each fails with LastOwnerException message
});
it('cannot remove or leave a personal team', function () { /* 403 */ });
```

- [ ] **Step 2: Run** `bin/dev test --filter="Invitation|Membership"` — Expected: FAIL.
- [ ] **Step 3: Implement actions, policy (`manageMembers`, `delete`, `update`), controllers, routes under `/teams/{team}/members` and `/teams/{team}/invitations`, mail (markdown, sentence-case subject "You're invited to join {team} on Upentra").**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(teams): invitations, role changes and member removal`

---

### Task 8: Audit log and security events

**Files:**
- Create: migrations `create_audit_logs_table` (`id, team_id nullable, user_id nullable, action, subject_type, subject_id, changes json nullable, ip, user_agent, created_at`, index `[team_id, created_at]`), `create_security_events_table` (`id, user_id nullable, type, ip, user_agent, meta json, created_at`, index `[user_id, created_at]`)
- Create: `app/Domains/Audit/{Models,Services,Listeners}/…`, `AuditServiceProvider.php`
- Modify: Task 5–7 actions to call `AuditLogger`
- Test: `tests/Feature/Audit/AuditLogTest.php`, `tests/Feature/Audit/SecurityEventsTest.php`

**Interfaces:**
- Produces:
  - `AuditLogger::record(string $action, ?Model $subject = null, array $changes = [], ?Team $team = null): AuditLog` — fills user, ip, UA from request; team defaults to `CurrentTeam`. Action names are dotted: `team.created`, `team.member_invited`, `team.member_role_changed`, `team.member_removed`, `platform.setting_changed`.
  - Security event types: `login.failed`, `login.succeeded`, `two_factor.enabled`, `two_factor.disabled`, `api_token.created`, `api_token.revoked`, `password.reset`.
  - Values for keys matching `/password|secret|token|key/i` in `$changes` are stored as `"[redacted]"`.

- [ ] **Step 1: Write failing tests**

```php
it('records team.member_role_changed with before/after', function () { /* expect changes ['role' => ['developer','admin']] */ });
it('redacts secret-looking keys', function () {
    app(AuditLogger::class)->record('x.test', null, ['api_key' => 'abc', 'name' => 'n']);
    expect(AuditLog::latest('id')->first()->changes)->toBe(['api_key' => '[redacted]', 'name' => 'n']);
});
it('records failed logins as security events', function () { /* POST /login bad password → login.failed row */ });
```

- [ ] **Step 2: Run** `bin/dev test --filter=Audit|SecurityEvents` — Expected: FAIL.
- [ ] **Step 3: Implement; listeners on `Illuminate\Auth\Events\Failed|Login|PasswordReset` and Fortify 2FA events.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(audit): audit log and security events`

---

### Task 9: Platform settings and super admin

**Files:**
- Create: migration `create_platform_settings_table` (`key string primary, value json, updated_by nullable FK users, timestamps`)
- Create: `app/Domains/Platform/{Models/PlatformSetting.php, Services/PlatformSettings.php, Enums/PlatformSettingKey.php, Console/MakeSuperAdminCommand.php}`, `PlatformServiceProvider.php`
- Create: `app/Http/Middleware/EnsureSuperAdmin.php`, `routes/admin.php`, `app/Http/Controllers/Admin/PlatformSettingsController.php`
- Modify: `bootstrap/app.php` (register `routes/admin.php` with prefix `admin`, middleware `web, auth, verified, super-admin`)
- Test: `tests/Feature/Admin/PlatformSettingsTest.php`

**Interfaces:**
- Produces:
  - `enum PlatformSettingKey: string { ManagedServersEnabled='servers.managed.enabled'; OwnProviderServersEnabled='servers.own_provider.enabled'; ByoServersEnabled='servers.byo.enabled'; public function default(): mixed; }` (all default `true`).
  - `PlatformSettings::get(PlatformSettingKey $k): mixed`, `set(PlatformSettingKey $k, mixed $v, User $by): void`, `serverModes(): array{managed: bool, ownProvider: bool, byo: bool}`. Cache key `platform_settings:{key}`, forever, **forgotten on `set`**.
  - `php artisan upentra:make-super-admin {email}`.
  - `GET /admin/settings`, `PUT /admin/settings` (booleans for the three keys); audit `platform.setting_changed`.
  - Inertia shared prop `serverModes: {managed: bool, ownProvider: bool, byo: bool}` (consumed in phase 1).

- [ ] **Step 1: Write failing tests**

```php
it('blocks non super admins from /admin', function () { /* 403 */ });
it('defaults every server mode to enabled', function () {
    expect(app(PlatformSettings::class)->get(PlatformSettingKey::ByoServersEnabled))->toBeTrue();
});
it('applies a switch on the next request', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    app(PlatformSettings::class)->get(PlatformSettingKey::ByoServersEnabled);   // warm cache
    $this->actingAs($admin)->put('/admin/settings', ['managed' => true, 'own_provider' => true, 'byo' => false]);
    $this->get('/dashboard')->assertInertia(fn ($page) => $page->where('serverModes.byo', false));
});
it('audits setting changes', function () { /* audit row platform.setting_changed */ });
```

- [ ] **Step 2: Run** `bin/dev test --filter=PlatformSettings` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** — `feat(platform): platform settings, server-mode switches and super admin`

---

### Task 10: Design system and app shell

**Files:**
- Modify: `resources/css/app.css` (Tailwind 4 `@theme` tokens + dark variant), `package.json` (`@fontsource/instrument-sans`, `@fontsource/ibm-plex-mono`, `lucide-react` if absent)
- Create: `resources/js/layouts/app-shell.tsx`, `resources/js/layouts/admin-shell.tsx`
- Create: `resources/js/components/upentra/{status-dot,empty-state,deployment-track,team-switcher,command-palette}.tsx`
- Modify: starter-kit shadcn primitives (`button`, `input`, `card`, `table`, `badge`) to use tokens and the radius rules
- Modify: `resources/js/pages/dashboard.tsx` (empty state)
- Test: `resources/js/components/upentra/__tests__/deployment-track.test.tsx`, `status-dot.test.tsx`

**Interfaces:**
- Consumes: Inertia shared props `currentTeam`, `teams` (Task 6).
- Produces (used by every later phase):
  - Tokens: `--color-graphite, --color-mist, --color-paper, --color-signal, --color-live, --color-caution, --color-halt`; `--font-sans: "Instrument Sans"`, `--font-mono: "IBM Plex Mono"`; `--radius-control: 6px`, `--radius-panel: 10px`.
  - `<StatusDot status: 'ready'|'running'|'pending'|'failed'|'offline' label?: string />` — ready→live, running/pending→caution, failed/offline→halt; always renders text label (colour is never the only signal).
  - `<EmptyState title: string description: string action?: ReactNode />`.
  - `<DeploymentTrack stages: {key: string; label: string; status: 'pending'|'running'|'done'|'failed'}[] />` — horizontal stations joined by a line; running station pulses (disabled under `prefers-reduced-motion`); `aria-current="step"` on the running station; failed station uses halt colour and stops the line.
  - `<TeamSwitcher />` (PUT `/current-team`), `<CommandPalette />` (⌘K / Ctrl+K, navigates to Dashboard, Team settings, API tokens; admins also Admin settings).
  - `AppShell` layout: Graphite sidebar (team switcher, nav: Servers, Apps, Databases, Domains, Marketplace — disabled items show "Coming soon" tooltip until their phase — Settings), top bar with breadcrumb, ⌘K, theme toggle (light/dark/system), user menu. `AdminShell`: same with a Graphite header band reading "Super admin".

- [ ] **Step 1: Write failing Vitest tests**

```tsx
it('marks the running stage as current and stops the line at failure', () => {
  render(<DeploymentTrack stages={[
    { key: 'queued', label: 'Queued', status: 'done' },
    { key: 'cloning', label: 'Cloning', status: 'failed' },
    { key: 'installing', label: 'Installing', status: 'pending' },
  ]} />);
  expect(screen.getByText('Cloning').closest('[data-status]')).toHaveAttribute('data-status', 'failed');
  expect(screen.queryByRole('listitem', { current: 'step' })).toBeNull();
});
it('always renders a text label for status', () => {
  render(<StatusDot status="offline" />);
  expect(screen.getByText('Offline')).toBeInTheDocument();
});
```

- [ ] **Step 2: Run** `bin/dev npm run test -- --run` — Expected: FAIL.
- [ ] **Step 3: Implement tokens, fonts, components and shells; swap starter-kit layout for `AppShell`.** Dashboard empty state copy: title "Connect your first server", description "Create a managed server, use your own provider account or connect a server you already have. You'll deploy apps to it next.", action button "Add server" (disabled until phase 1).
- [ ] **Step 4: Run** Vitest, `bin/dev npm run lint`, `bin/dev npm run types` (tsc) — Expected: PASS.
- [ ] **Step 5: Visual check** — open `http://localhost:8080` in the browser pane, screenshot dashboard in light and dark and at 375 px width; confirm: no all-caps labels, focus ring visible on Tab, sidebar collapses to a drawer on mobile.
- [ ] **Step 6: Commit** — `feat(ui): Upentra design tokens, app shell and core components`

---

### Task 11: Team settings and API token pages

**Files:**
- Create: `resources/js/pages/teams/{create,settings}.tsx` (name, members table with role select, invite form, pending invitations, leave/delete team), `resources/js/pages/admin/settings.tsx` (three switches with one-line explanations), `resources/js/pages/settings/api-tokens.tsx`
- Create: `app/Http/Controllers/Settings/ApiTokenController.php`
- Test: `tests/Feature/Settings/ApiTokenTest.php`, `tests/Feature/Teams/TeamSettingsPageTest.php`

**Interfaces:**
- Consumes: Task 5–9 routes and actions; `AuditLogger`/security event `api_token.created|revoked`.
- Produces: `POST /settings/api-tokens` (`name`, `abilities[]` ⊆ `['read','write','deploy']`) returning the plain token once via flash; `DELETE /settings/api-tokens/{id}`. Token abilities are intersected with team role at request time in later phases.

- [ ] **Step 1: Write failing tests**

```php
it('creates a token, shows it once and logs a security event', function () { /* flash has token; security_events api_token.created */ });
it('rejects unknown abilities', function () { /* abilities ['admin'] → 422 */ });
it('renders team settings with members for a viewer but hides management actions', function () {
    // assertInertia: component 'teams/settings', prop 'can.manageMembers' false
});
```

- [ ] **Step 2: Run** `bin/dev test --filter="ApiToken|TeamSettingsPage"` — Expected: FAIL.
- [ ] **Step 3: Implement controllers and pages** (pages receive `can: {manageMembers, deleteTeam}` from the policy; viewers see members read-only).
- [ ] **Step 4: Run full suite** `bin/dev test` and `bin/dev npm run test -- --run` — Expected: all PASS.
- [ ] **Step 5: Commit** — `feat(teams): team settings, admin settings and API token pages`

---

### Task 12: Phase 0 verification

- [ ] **Step 1:** `bin/dev test --parallel`, `bin/dev composer exec phpstan analyse`, `bin/dev composer exec pint --test`, `bin/dev npm run lint`, `bin/dev npm run types`, `bin/dev npm run build` — Expected: all succeed.
- [ ] **Step 2:** Manual walkthrough in the browser pane: register → verify email in Mailpit (`:8025`) → personal team → create team "Acme" → invite second user as developer → accept in another session → developer cannot see invite form → `bin/dev artisan upentra:make-super-admin <email>` → `/admin/settings` toggle BYO off → value reflected immediately.
- [ ] **Step 3:** Horizon dashboard loads at `/horizon` for super admin only (gate in `HorizonServiceProvider` uses `is_super_admin`).
- [ ] **Step 4:** Commit any fixes — `chore: phase 0 verification fixes`

---

## Next plans

Phase 1 (Servers: providers, managed/own/BYO modes, SSH engine, provisioning, agent) gets its own plan in `docs/superpowers/plans/` once phase 0 is merged, followed by phases 2–6 per spec §12.
