# Template Updates and Nightly Smoke Tests Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Template file changes reach the marketplace and existing installs, and every template is installed, checked and removed every night so upstream breakage is found before customers find it.

**Architecture:** `SyncTemplates` tracks each template's source file by hash. A changed file updates a template no admin has edited, and flags an edited one as "Update available" in Admin → Templates. A new `ReapplyTemplate` action re-renders an install's compose from its template with the app's existing values, then redeploys. The existing "apply updates" button uses it, and so does a new per-app **Re-apply template** action. The smoke test is a self-continuing job chain on a dedicated server: install → poll the deployment → probe the admin sign-in page over SSH → delete → next template. Results are stored per run, and super admins get one summary mail when anything fails.

**Tech Stack:** Laravel 13, PHP 8.5, Pest, Inertia v3 + React, MySQL.

**Spec:** `docs/superpowers/plans/2026-12-04-roadmap-and-security-hardening.md`, Part B rows #2 and #3.

## Global Constraints

- Template files live in `database/templates/*.yaml`. Sync runs on every deploy (`deploy.sh`, `migrate`) and must never block a deploy: one bad file is skipped and reported.
- Existing installs never change on their own. Only a user action (apply updates or Re-apply template) re-renders a compose.
- Re-apply keeps volumes and the app's existing values. Secrets are never logged, audited by value, or sent to the browser.
- The smoke test only runs when `MARKETPLACE_SMOKE_SERVER` names a ready server. That server's team must be on a plan with unlimited deploys, because roughly 60 installs a night exceed Free.
- Copy is sentence case, plain verbs, no apologies.
- Commit locally on `main`; the user asked for a push at the end.

## Review Focus

1. **A file update that drops a variable.** Re-apply must keep the app's existing environment variables, not delete one because the new template no longer declares it. *Test: Task 3, "keeps variables the template no longer declares".*
2. **A file update that adds a required variable with no default.** Re-apply refuses with a message naming the variable, and doesn't deploy. *Test: Task 3, "refuses when a new required value is missing".*
3. **A changed file that fails validation.** The template stays as it was, the error is reported, and sync goes on with the other files. *Test: Task 1, "leaves a template alone when its new file is invalid".*
4. **The smoke server is gone or not ready mid-run.** The current run is marked failed with a reason, the chain stops cleanly, and the summary still goes out. *Test: Task 4, "fails the run when the smoke server isn't ready".*
5. **A smoke app left behind by a crashed job.** The next nightly run first deletes leftover `smoke-` apps on the smoke server. *Test: Task 4, "removes apps left over from an earlier run".*

---

### Task 1: Sync updates unedited templates from their files

**Files:**
- Create: `database/migrations/2026_12_05_000000_add_source_tracking_to_templates.php`
- Modify: `app/Domains/Marketplace/Models/Template.php`, `app/Domains/Marketplace/Actions/SyncTemplates.php`, `app/Domains/Marketplace/Actions/SaveTemplate.php`, `app/Domains/Marketplace/Console/SyncTemplatesCommand.php`
- Test: `tests/Feature/Marketplace/SyncTemplateUpdatesTest.php`

**Interfaces:**
- Produces:
  - `templates` columns: `source_file` (string 120, nullable, the YAML basename), `source_hash` (char 64, nullable, sha256 of the file bytes), `edited_at` (timestamp, nullable), `update_available` (bool, default false).
  - `SyncTemplates::handle(?string $directory = null): array{added: list<string>, updated: list<string>, held: list<string>, skipped: list<string>, errors: array<string,string>}`.
  - `SyncTemplates::attributesFromFile(string $path): array` (public, throws `InvalidArgumentException` with the problem message). It returns the Template attributes (everything but `is_active`) plus `source_file` and `source_hash`. Task 2 uses it.

- [ ] **Step 1: Write the failing tests** in `SyncTemplateUpdatesTest.php`, each writing YAML into a temp directory (follow `SyncTemplatesOnDeployTest.php`):
  - `records the source file and hash when adding`: after a sync, `source_file` is `'demo.yaml'` and `source_hash` is `hash_file('sha256', $path)`.
  - `updates an unedited template when its file changes`: change `version` and the compose → result `updated === ['demo']`; the template has the new version and `docker_template`; `is_active` is unchanged (it stays false if it was retired).
  - `leaves an unchanged file alone`: a second sync gives `skipped === ['demo']` and `updated_at` is unchanged.
  - `holds an edited template and flags the update`: set `edited_at`, change the file → `held === ['demo']`, `update_available` is true, and the version is unchanged.
  - `leaves a template alone when its new file is invalid`: the compose fails validation → `errors` has `demo.yaml`, and the template is unchanged.
  - `marks a template edited when an admin saves it`: a PUT to `admin.templates.update` as a super admin sets `edited_at`.

- [ ] **Step 2: Run** `php85.bat artisan test --compact tests/Feature/Marketplace/SyncTemplateUpdatesTest.php`. Expected: FAIL (the columns don't exist).

- [ ] **Step 3: Implement.**
  - Add the migration and casts (`edited_at` datetime, `update_available` boolean); the columns aren't fillable.
  - Move parsing, required keys, variable mapping and validation into `attributesFromFile`.
  - In `handle`:
    - new slug → create;
    - same hash → skipped;
    - `edited_at` null → `forceFill` the attributes, set `update_available` false, save → updated;
    - otherwise set `update_available` true → held.
    - Keep `backfillAdminLogin` for held templates.
  - `SaveTemplate::handle` sets `edited_at = now()` on update, not on create.
  - The command prints `updated`/`held` lines, and its summary reads `%d added, %d updated, %d held for review, %d unchanged, %d skipped with errors.`
  - Update the class docblock, and the `deploy.sh` comment at line 211.

- [ ] **Step 4: Run** the new test file plus `tests/Feature/Marketplace/SyncTemplatesOnDeployTest.php tests/Feature/Marketplace/SeededTemplatesTest.php`. Expected: PASS. Fix existing assertions on the result shape or the summary line, and ledger each change.

- [ ] **Step 5: Commit** `feat(marketplace): template files update unedited templates on deploy`.

### Task 2: Admin → Templates shows and applies file updates

**Files:**
- Create: `app/Domains/Marketplace/Actions/ApplyTemplateFile.php`
- Modify: `app/Http/Controllers/Admin/TemplateController.php`, `routes/admin.php`, `resources/js/pages/admin/templates/index.tsx`, `resources/js/pages/admin/templates/edit.tsx`
- Test: `tests/Feature/Marketplace/ApplyTemplateFileTest.php`

**Interfaces:**
- Consumes: `SyncTemplates::attributesFromFile()`, `update_available`, `source_file`.
- Produces:
  - `ApplyTemplateFile::handle(Template $template, ?string $directory = null): void`. It throws `ValidationException` under the key `file`.
  - Route `POST admin/templates/{template}/apply-file`, name `admin.templates.apply-file`.
  - Index props gain `updateAvailable: bool`; the edit `template` prop gains `updateAvailable: bool`.

- [ ] **Step 1: Write the failing tests:**
  - `applies the file over an admin's edits`: the template now matches the file, `edited_at` is null, `update_available` is false, audit `template.file_applied` is recorded, and the toast reads "Updated {name} from its template file."
  - `refuses when the file is gone`: 422 with `file` = "{slug}'s template file isn't in this release any more."
  - `is for super admins only`: 403 for a team owner.
  - `lists update available on the index`: the Inertia prop `templates.0.updateAvailable` is true.

- [ ] **Step 2: Run** the file. Expected: FAIL (route missing).

- [ ] **Step 3: Implement** the action (keep `is_active`), the controller method, and the route.
  - Frontend, index: an "Update available" badge next to the version.
  - Frontend, edit: a banner reading "This template's file changed since you edited it. Applying the file replaces your edits; existing installs aren't changed until their owners re-apply." with an **Apply file update** button. It posts with `router.post`, and `onBefore` asks for confirmation with "Replace your edits with the template file?"

- [ ] **Step 4: Run** the tests, `npx tsc --noEmit` and `npx vp check` on both pages. Expected: PASS and clean.

- [ ] **Step 5: Commit** `feat(admin): show and apply template file updates`.

### Task 3: Re-apply a template to an existing install

**Files:**
- Create: `app/Domains/Marketplace/Actions/ReapplyTemplate.php`
- Modify: `app/Http/Controllers/Apps/AppRuntimeController.php` (`checkUpdates`, `applyUpdates`), `routes/web.php`, `resources/js/pages/apps/show.tsx`
- Test: `tests/Feature/Marketplace/ReapplyTemplateTest.php`

**Interfaces:**
- Consumes: `ComposeRenderer::compose()`, `ComposeRenderer::values()` semantics, `AppDatabaseProvisioner::syncTemplateDatabaseEnv()`, `QueueDeployment::handle()`.
- Produces:
  - `ReapplyTemplate::handle(Application $app, User $by): Deployment`. It throws `ValidationException` under `template` when the app isn't a template install, or when a new required value is missing.
  - Route `POST apps/{app}/template/reapply`, name `apps.template.reapply`, `throttle:10,1`, Gate `deploy`.
  - The `checkUpdates` `templateUpdate.hasUpdate` is true when the version is older **or** the install's compose differs from the template's rendered compose.

- [ ] **Step 1: Write the failing tests** (`Queue::fake()`, a template factory, then install through `InstallTemplate` the way `InstallTemplateTest.php` does):
  - `re-renders the compose and redeploys with the same values`: change the template's `docker_template` and `version` → the install's `compose` equals the new rendered compose and `template_version` is the new version; the app's existing env values are unchanged; one queued deployment has the message "Re-applied {name} {version}"; audit `app.template_reapplied` lists only variable keys.
  - `fills new variables from generate and defaults`: the template gains `NEW_SECRET` (generate password) and `NEW_MODE` (default `fast`) → both are app variables afterwards, and the secret is 32 characters.
  - `keeps variables the template no longer declares`: drop a variable from the template → the app variable still exists.
  - `refuses when a new required value is missing`: a new required variable with no default → 422 `template` = "Set ADMIN_EMAIL in the app's environment first, then re-apply." No deployment and no compose change.
  - `apply updates uses the re-rendered compose`: a POST to `apps.updates.apply` when the version is newer → the install's compose changed (this pins the bug where only the version moved).
  - `reports an update when only the compose changed`: `checkUpdates`, driven through `FakeSshService` the way the app runtime tests do, gives `templateUpdate.hasUpdate` true with the version unchanged.

- [ ] **Step 2: Run** the file. Expected: FAIL.

- [ ] **Step 3: Implement** the action in a DB transaction:
  - Load the existing values from the production environment's variables.
  - For each declared variable missing from them, generate it, use its default, or collect it as missing.
  - Create the new variables.
  - Run `syncTemplateDatabaseEnv` with the merged values.
  - `forceFill` the compose and the version, and audit.
  - Then queue the deploy outside the transaction.
  - `applyUpdates` calls the action in its template branch.
  - App page: in the template update area, add a **Re-apply template** button with a confirm. The confirm reads "Re-render {name}'s compose from the current template and redeploy? Data volumes and your settings are kept."

- [ ] **Step 4: Run** this file plus `tests/Feature/Marketplace/InstallTemplateTest.php` and the app runtime tests that cover updates; find them with `grep -rl "apps.updates" tests`. Then run `tsc` and `vp check` on `show.tsx`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(marketplace): re-apply a template to an existing install`.

### Task 4: Nightly smoke test of every template

**Files:**
- Create:
  - `config/marketplace.php` (`smoke_server` = env `MARKETPLACE_SMOKE_SERVER`, a server ULID, nullable)
  - migration `2026_12_05_000100_create_template_smoke_runs_table.php`
  - `app/Domains/Marketplace/Models/TemplateSmokeRun.php`
  - `app/Domains/Marketplace/Jobs/StartTemplateSmokeTest.php`
  - `app/Domains/Marketplace/Jobs/FinishTemplateSmokeTest.php`
  - `app/Domains/Marketplace/Console/SmokeTestTemplatesCommand.php`
  - `app/Domains/Marketplace/Notifications/TemplateSmokeTestsFailed.php`
- Modify: `app/Domains/Marketplace/MarketplaceServiceProvider.php` (register the command), `routes/console.php` (schedule `upentra:smoke-templates` `dailyAt('02:30')->onOneServer()`), `.env.example`
- Test: `tests/Feature/Marketplace/TemplateSmokeTestTest.php`

**Interfaces:**
- Produces:
  - `template_smoke_runs` columns:
    - `id`, `batch` (uuid, indexed);
    - `template_id` (FK, cascade on delete);
    - `application_id` (nullable, no FK, because the app is deleted afterwards);
    - `status` (`running|passed|failed`), `message` (text, nullable);
    - `started_at`, `finished_at` (nullable).
  - `StartTemplateSmokeTest(string $batch, list<int> $templateIds)` takes the head of the list.
  - `FinishTemplateSmokeTest(int $runId, list<int> $remaining)` re-dispatches itself after 30 s until the deployment is terminal or `ready_timeout + 900` s have passed.
  - Command `upentra:smoke-templates {--template=* : slugs}`.

- [ ] **Step 1: Write the failing tests.** Use `Queue::fake()` where only dispatch is asserted, and `FakeSshService::install()` for SSH. Set the deployment status by hand instead of running the pipeline.
  - `does nothing without a smoke server`: the command exits 0 with "MARKETPLACE_SMOKE_SERVER isn't set; skipping." and dispatches nothing.
  - `refuses a smoke team with limited deploys`: exits 1 with "The smoke server's team needs a plan with unlimited deploys."
  - `starts a batch over the active templates`: on the Business plan, dispatches `StartTemplateSmokeTest` with the active template ids in name order; retired templates are left out.
  - `installs the template and waits for its deploy`: running Start creates a `running` run with an `application_id`, the app is named `smoke-{slug}`, and `FinishTemplateSmokeTest` is dispatched with a 30 s delay.
  - `passes when the deploy completes and the sign-in page answers`: deployment Completed, and fake SSH answers the curl probe with `200` → the run is `passed`, the app is deleted (`DeleteApplication`), and Start is dispatched for the next id.
  - `fails when the deploy fails`: the run is `failed` with the deployment's failure reason as `message`, and the app is still deleted.
  - `fails the run when the smoke server isn't ready`: the server status is not Ready at Start → the run is `failed` with "The smoke server isn't ready.", nothing is installed, and the batch ends.
  - `removes apps left over from an earlier run`: a `smoke-old` app on the smoke server is deleted when the command starts.
  - `mails super admins once when the batch had failures`: the last Finish with one failed run sends `TemplateSmokeTestsFailed` to each super admin (`Notification::fake()`), listing "{name}: {message}" lines and linking to `/admin/templates`. With no failures, nothing is sent.

- [ ] **Step 2: Run** the file. Expected: FAIL.

- [ ] **Step 3: Implement.**
  - Start installs through `InstallTemplate` as the smoke team's owner. Values are template defaults, plus `smoke@upentra.invalid` for keys containing `EMAIL` and `Smoke test` for other required keys with no default. The server must be Ready.
  - The Finish probe runs `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:{port_blue}{login_path}` over `SshService::execute`. It uses `admin_login.login_path`, or `ready_path` when there's no admin login. A `2xx`/`3xx` passes; otherwise the message is "The sign-in page answered {code}."
  - Each job wraps its work in try/finally, so the app is deleted and the next template is dispatched even when a step throws. `failed()` marks the run failed.
  - The notification is a mail-only `Notification`.

- [ ] **Step 4: Run** the file. Expected: PASS.

- [ ] **Step 5: Commit** `feat(marketplace): nightly smoke test of every template`.

### Task 5: Show smoke results and document both features

**Files:**
- Modify: `app/Http/Controllers/Admin/TemplateController.php` (index), `resources/js/pages/admin/templates/index.tsx`, `docs/install/zero-downtime.md`, `docs/superpowers/plans/2026-12-04-roadmap-and-security-hardening.md`
- Test: `tests/Feature/Marketplace/TemplateSmokeTestTest.php` (add)

- [ ] **Step 1: Write the failing test** `shows each template's last smoke result on Admin → Templates`: the index prop `templates.N.smoke` equals `{status: 'failed', message: '…', finishedAt: ISO string}` for the latest finished run, or null when there's none.

- [ ] **Step 2: Run** it. Expected: FAIL.

- [ ] **Step 3: Implement.**
  - The prop comes from one query for the latest run per template.
  - Index column "Last smoke test": a green "Passed", or a red "Failed" with the message as a tooltip, plus a relative time; "Not run" when there's none.
  - Docs: a "Marketplace updates and smoke tests" section in `zero-downtime.md` covering:
    - what sync updates and what it holds;
    - Re-apply;
    - `MARKETPLACE_SMOKE_SERVER`, the unlimited-plan requirement, and that the server should run nothing else.
  - Mark roadmap rows #2–#3 done.

- [ ] **Step 4: Run** the Task 4 and 5 test file, then `tsc` and `vp check`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(admin): smoke test results on the templates page`.
