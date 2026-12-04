# P1 Security Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Close the six P1 findings (#5–#10) from the 2026-12-04 security roadmap: webhook replay, a production config guard, session hardening, key rotation, a Content-Security-Policy, and step-up authentication for root-level tools.

**Architecture:** Each finding is its own task and commit, ordered smallest first. Step-up authentication is split into a backend task, a frontend task and a team toggle task. The CSP ships in `report-only` mode behind a config switch. Enforcing it a week later is a one-line env change, which the runbook documents.

**Tech Stack:** Laravel 13, PHP 8.4, Fortify (2FA, passkeys, confirm-password), Inertia/React, Reverb, Pest.

**Spec:** `docs/superpowers/plans/2026-12-04-roadmap-and-security-hardening.md`, Part A, P1 table rows #5–#10.

## Global Constraints

- Commit locally on `main` only. Never push.
- The checkout is shared with Codex. Never touch `.env`. Stage only your own hunks: the file list is explicit, and Codex-modified files are staged with the `git hash-object` / `update-index` method.
- Secrets are never logged, put in audit `changes`, or sent to the browser. This covers passwords, 2FA codes, webhook secrets, decrypted column values and CSP report query strings.
- **Precondition:** P0 work (`RequireTeamTwoFactor`, the `require_two_factor` migration, `config/trustedproxy.php`, `tests/Feature/Security/`) is still uncommitted. Commit it before Task 6, because Task 8 edits the same `Team.php` / `TeamController.php`.
- Run tests natively:
  - `"/c/Users/Eleydo Family/.config/herd/bin/php85.bat" artisan test --compact <files>`
  - no spaces in `--filter`.
- Lint and type-check:
  - PHP: `vendor/bin/pint <files>` and `vendor/bin/phpstan analyse --no-progress --memory-limit=1G --error-format=raw <files>`;
  - frontend: `npx vp check --fix <files>` and `npx tsc --noEmit`. Never plain prettier.
- User-facing copy is sentence case and plain. Errors say what happened and what to do.

## Review Focus

1. **Users with no known password.** GitHub sign-in users have a random 40-character password, so step-up must also accept a 2FA code. A user with neither sees how to set a password, not a dead end. *Test: Task 6, "accepts a 2FA code instead of a password".*
2. **A retried request after step-up.** The terminal and file editor must replay the original request once after the dialog succeeds, not lose the user's edit. *Test: Task 7, browser check of a file save across a step-up.*
3. **Webhook redelivery from GitHub's own UI.** A manual "Redeliver" in GitHub reuses the same `X-GitHub-Delivery` ID, so it gets the duplicate answer. That is the intended trade-off, and it must say so in the response. *Test: Task 1, "answers a repeated delivery without deploying".*
4. **Key rotation with a row that won't decrypt.** One corrupt row must not abort the rotation or be overwritten. It is counted and named by model and id. *Test: Task 4, "skips and reports rows it cannot decrypt".*
5. **A CSP that silently breaks pages.** The dark-mode inline script, Vite dev server, Reverb socket, xterm styles and Stripe/GitHub form redirects must all work under the policy. *Test: Task 5 unit assertions plus the Task 5 browser check with zero console CSP violations.*

---

### Task 1: Ignore replayed GitHub webhook deliveries (#9)

**Files:**
- Modify: `app/Http/Controllers/SourceControl/GitHubWebhookController.php`
- Test: `tests/Feature/SourceControl/GitHubWebhookTest.php` (add cases)

**Interfaces:**
- Produces: the cache key `github-delivery:{app_id}:{delivery_id}`, kept for 24 hours.

- [ ] **Step 1: Write the failing tests** (reuse the file's existing signed-request helper):
  - `answers a repeated delivery without deploying`:
    - send the same signed push twice with `X-GitHub-Delivery: 72d3162e-cc78-11e3-81ab-4c9367dc0958`;
    - the second response is `200`, with JSON `['status' => 'duplicate']`;
    - exactly one deployment exists.
  - `rejects a signed push without a delivery id`: no `X-GitHub-Delivery` header gives `400`, with JSON `['message' => 'Missing delivery ID.']` and no deployment.
  - `treats the same delivery id for two apps as separate`: both apps queue a deployment.
- [ ] **Step 2: Run it.** `artisan test --compact tests/Feature/SourceControl/GitHubWebhookTest.php`. Expected: the 3 new tests FAIL.
- [ ] **Step 3: Implement.**
  - The check goes after the signature check and before the `ping` branch. An unsigned request must never write the cache.
  - Read the header and trim it. If it's empty or longer than 100 characters, return 400.
  - `Cache::add("github-delivery:{$app->id}:{$id}", true, now()->addDay())`. If it returns false, answer `200 {"status":"duplicate"}`.
- [ ] **Step 4: Run it.** Expected: the whole file passes.
- [ ] **Step 5: Commit.** `fix(webhooks): ignore replayed GitHub deliveries`

### Task 2: Production config health check and deploy warning (#10)

**Files:**
- Create: `app/Domains/Platform/Health/Checks/ProductionConfigCheck.php`
- Modify: `app/Providers/AppServiceProvider.php:33-40` (tag the check with `SystemHealth::TAG`), `deploy/deploy.sh`
- Test: `tests/Feature/Admin/ProductionConfigCheckTest.php`

**Interfaces:**
- Produces: `ProductionConfigCheck implements HealthCheck`, with `name(): 'Production config'` and `run(): CheckResult`.
- Produces: `ProductionConfigCheck::problems(): list<string>`. It already covers the session keys Task 3 sets, so Task 3 doesn't change it.

- [ ] **Step 1: Write the failing tests.**
  - Each test sets `app.env` to `production` with `config()`, then asserts `run()`:

    | Test | Config | Expected status | Summary contains |
    |---|---|---|---|
    | `is down when debug is on in production` | `app.debug=true` | `down` | `APP_DEBUG is on` |
    | `warns when cookies aren't secure` | `session.secure=false` | `warning` | `SESSION_SECURE_COOKIE` |
    | `warns when sessions aren't encrypted` | `session.encrypt=false` | `warning` | `SESSION_ENCRYPT` |
    | `warns when no proxies are trusted` | `trustedproxy.proxies=null` | `warning` | `TRUSTED_PROXIES` |
    | `warns when APP_URL isn't https` | `app.url=http://…` | `warning` | `APP_URL` |
    | `is ok when everything is set` | all of the above set correctly | `ok` | — |
    | `is ok outside production` | `app.env=local`, `app.debug=true` | `ok` | — |

  - `shows on the admin health page`: a super admin GET `/admin/health`, and the Inertia `checks` contain the name `Production config`.
  - Horizon is already gated by `viewHorizon` → super admin (`HorizonServiceProvider.php:31`). It needs no check; record that in the class docblock.
- [ ] **Step 2: Run.** Expected: FAIL (class missing).
- [ ] **Step 3: Implement.**
  - Each problem is one short sentence naming the env key and the value to set.
  - `down` if debug is on in production, `warning` if any other problem is found, otherwise `ok('Production settings look right')`.
  - The summary joins the problems with a space.
- [ ] **Step 4: `deploy/deploy.sh`.** After the release's `.env` is linked, warn without failing:
  - grep `shared/.env` for `^APP_DEBUG=true`, `^SESSION_SECURE_COOKIE=true` (absent) and `^TRUSTED_PROXIES=.` (absent);
  - print `warning: …` lines to stderr.
- [ ] **Step 5: Run the tests and `bash -n deploy/deploy.sh`.** Expected: PASS, no syntax errors.
- [ ] **Step 6: Commit.** `feat(admin): warn about unsafe production settings`

### Task 3: Session hardening (#8)

**Files:**
- Modify:
  - `.env.example` (only the `SESSION_*` hunk; the file has Codex changes);
  - `app/Domains/Platform/Install/EnvironmentFile.php:50`;
  - `docs/install/zero-downtime.md` (env section) and `docs/install/cpanel.md`;
  - `bootstrap/app.php` (web group, right after `AuthenticateSession`).
- Create:
  - `config/security.php`;
  - `app/Http/Middleware/ExpireIdleSuperAdminSessions.php`.
- Test: `tests/Feature/Security/SuperAdminIdleTest.php`, `tests/Feature/Install/EnvironmentFileTest.php` (add a case or create the file)

**Interfaces:**
- Produces: `config('security.super_admin_idle_minutes')`, from env `SUPER_ADMIN_IDLE_MINUTES`, default `30`.
- Produces: `config('security.step_up_seconds')` = `900` (used by Task 6). Both keys live in the new `config/security.php`.
- Produces: the session key `security.last_seen_at` (a unix timestamp).

- [ ] **Step 1: Write the failing tests.**
  - `signs a super admin out after 30 idle minutes`:
    1. Sign in a super admin and GET `/dashboard`.
    2. `travel(31)->minutes()`, then GET `/dashboard`.
    3. The response redirects to `/login` with session status `You were signed out after 30 minutes without activity.`, and the user is a guest.
  - `keeps an active super admin signed in`: requests 20 minutes apart keep the session.
  - `leaves regular members alone`: a non-super-admin is still signed in after 31 idle minutes.
  - `answers JSON requests with 401`: on the same idle super admin, `getJson`/`postJson` gives `401`.
  - `writes secure session settings`:
    - `EnvironmentFile::write(...)` with an `https://` URL gives `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true`;
    - an `http://` URL gives `SESSION_SECURE_COOKIE=false`, so a plain-HTTP first install can still sign in.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Middleware: only for authenticated `is_super_admin` users.
    - Compare `security.last_seen_at` with `now()`. On expiry, `Auth::guard('web')->logout()`, invalidate the session, regenerate the token, and redirect to `login` with the status above (or return 401 for JSON).
    - Otherwise store the current timestamp.
  - `.env.example`: `SESSION_ENCRYPT=true`, and add `SESSION_SECURE_COOKIE=false` with the comment `# true in production (HTTPS)`.
  - Docs: one "Production session settings" paragraph in each install doc.
- [ ] **Step 4: Run** the two test files and `tests/Feature/Install`. Expected: PASS.
- [ ] **Step 5: Commit.** `feat(security): secure session defaults and super admin idle sign-out`

### Task 4: Re-encrypt secrets after an APP_KEY rotation (#7)

**Files:**
- Create:
  - `app/Console/Commands/ReencryptSecrets.php` (signature `upentra:reencrypt-secrets {--dry-run}`);
  - `docs/install/key-rotation.md`.
- Test: `tests/Feature/Security/ReencryptSecretsTest.php`

**Interfaces:**
- Produces: `ReencryptSecrets::COLUMNS`, a `array<class-string<Model>, array<string, 'string'|'serialized'>>` constant. It maps each model to its encrypted columns and how each column is stored. It covers:

  | Model | Columns |
  |---|---|
  | `Application` | `webhook_secret`, `deploy_key_private`, `horizon_password`, `pulse_password` |
  | `EnvironmentVariable` | `value` |
  | `BackupDestination` | `credentials`, `encryption_key` |
  | `DatabaseUser` | `password` |
  | `TemplateInstall` | `admin_login` |
  | `NotificationChannel` | `config` |
  | `ProviderAccount` | `credentials` |
  | `SshKey` | `private_key` |
  | `SourceControlAccount` | `token` |
  | `User` | `two_factor_secret`, `two_factor_recovery_codes` |

  All are `'string'`, except the two `User` columns: Fortify uses `encrypt()`, so they are `'serialized'`.

- [ ] **Step 1: Write the failing tests.**
  - `re-encrypts every column under the new key`:
    1. Under key A, create one row per model with a known secret.
    2. Set `app.key` to B and `app.previous_keys` to `[A]`, then `app()->forgetInstance('encrypter')`.
    3. Run the command. It exits 0, and the output contains `Re-encrypted` with the row count.
    4. Set `app.previous_keys` to `[]` and forget the encrypter. Every model reads back its original value.
  - `changes nothing with --dry-run`: the raw DB values are identical before and after.
  - `skips and reports rows it cannot decrypt`:
    - set one row's raw column to `'not-a-payload'`;
    - the command exits 1, and its output names `SshKey #<id>`;
    - the other rows are re-encrypted, and the bad row is unchanged.
  - `covers every encrypted cast in app/`: a regex scan of `app/**/*.php` for `=> 'encrypted` casts finds no model/column missing from `COLUMNS`. This guards future columns.
  - Never print a value. Assert the known secrets don't appear in the output.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Per model: `Model::query()->withoutGlobalScopes()->select(['id', ...cols])->chunkById(200, ...)`.
  - Read the raw values with `getRawOriginal`, decrypt with `Crypt::decryptString` (or `decrypt` for serialized columns), and re-encrypt with the matching encrypt call. The decrypt accepts previous keys.
  - Write with `DB::table($model->getTable())->where('id', …)->update([...])`, which skips casts, events and `updated_at`. Skip null columns.
  - Wrap each row in its own try. `DecryptException` adds the row to the failure list.
- [ ] **Step 4: Write `docs/install/key-rotation.md`.** Steps:
  1. Back up the database.
  2. `php artisan key:generate --show`.
  3. Set the new `APP_KEY`, and move the old one into `APP_PREVIOUS_KEYS` (comma-separated).
  4. Deploy and restart workers.
  5. Run `php artisan upentra:reencrypt-secrets --dry-run`, then run it for real.
  6. When it reports 0 failures, remove `APP_PREVIOUS_KEYS`.

  Also note:
  - sessions and remember-me cookies are signed out when the previous key is removed;
  - a separate key or KMS for SSH keys is future work.
- [ ] **Step 5: Run the tests.** Expected: PASS.
- [ ] **Step 6: Commit.** `feat(security): re-encrypt secrets after rotating APP_KEY`

### Task 5: Content-Security-Policy, report-only first (#5)

**Files:**
- Create:
  - `config/csp.php`;
  - `app/Http/Middleware/ContentSecurityPolicy.php`;
  - `app/Http/Controllers/CspReportController.php`.
- Modify:
  - `bootstrap/app.php` (add to the `web` and `installer` groups next to `SecurityHeaders`; CSRF-exempt `csp-report`);
  - `routes/web.php` (`POST csp-report`, `throttle:30,1`, name `csp.report`, outside `auth`);
  - `resources/views/app.blade.php` (add `nonce="{{ Vite::cspNonce() }}"` to the inline `<script>` and `<style>`);
  - `docs/install/zero-downtime.md`.
- Test: `tests/Feature/Security/ContentSecurityPolicyTest.php`

**Interfaces:**
- Produces: `config('csp.mode')`, from env `CSP_MODE`. It is one of `report-only | enforce | off`, default `report-only`.
- Produces: `config('csp.connect_src')`, a list. It is built from `VITE_REVERB_SCHEME`/`HOST`/`PORT` as `wss://host:port` when the scheme is `https`, else `ws://host:port`, plus a comma list from `CSP_CONNECT_SRC`.
- Produces: `ContentSecurityPolicy::policy(string $nonce): string`.

- [ ] **Step 1: Write the failing tests.**
  - `sends a report-only policy by default`:
    - GET `/login` has `Content-Security-Policy-Report-Only` and no `Content-Security-Policy`;
    - the header contains, exactly:
      - `script-src 'self' 'nonce-`
      - `object-src 'none'`
      - `base-uri 'self'`
      - `frame-ancestors 'none'`
      - `form-action 'self' https://github.com https://checkout.stripe.com https://billing.stripe.com`
      - `report-uri /csp-report`
  - `uses the same nonce in the page`: the nonce in the header equals the `nonce="…"` on the page's inline script and on Vite's script tags.
  - `enforces when CSP_MODE is enforce`: the header is `Content-Security-Policy`.
  - `sends nothing when off`.
  - `allows the Reverb socket`: with `VITE_REVERB_*` config set to https / `ws.example.com` / 443, `connect-src` contains `wss://ws.example.com:443`.
  - `allows the Vite dev server only while it runs`: with `public/hot` faked via `Vite::useHotFile()` pointing at a temp file containing `http://localhost:5173`:
    - `script-src` contains `http://localhost:5173`;
    - `connect-src` contains `ws://localhost:5173`;
    - without the hot file, neither appears.
  - `logs a report without its query string`:
    - POST `/csp-report` JSON `{"csp-report":{"document-uri":"https://app.test/x?token=abc","violated-directive":"script-src","blocked-uri":"https://evil.test/a.js?k=1"}}` returns `204`;
    - `Log::shouldReceive('channel->warning')` gets URIs without `?…`;
    - a body over 8 KB gives `413`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** The middleware calls `Vite::useCspNonce()` before `$next`, then sets the header from `policy(Vite::cspNonce())`. The policy, joined with `; `:

  ```
  default-src 'self'
  script-src 'self' 'nonce-{n}' {vite-dev-origin}
  style-src 'self' 'unsafe-inline'
  img-src 'self' data: blob: https:
  font-src 'self' data:
  connect-src 'self' {connect_src…} {vite-dev-ws}
  frame-ancestors 'none'
  base-uri 'self'
  form-action 'self' https://github.com https://checkout.stripe.com https://billing.stripe.com
  object-src 'none'
  report-uri /csp-report
  ```

  - `style-src 'unsafe-inline'` stays on purpose. React `style` props, Radix and xterm inject styles without a nonce, and script injection is the risk this policy closes.
  - If the `@fonts` output loads from another origin, add that origin to `style-src`/`font-src`, with a test assertion for it.
  - Report controller: read `csp-report` (or a Reporting API array), strip query strings and fragments from the URIs, and log to the default channel at `warning` with directive, blocked and document URIs. No other fields.
- [ ] **Step 4: Run the tests.** Expected: PASS.
- [ ] **Step 5: Browser check.** With `npm run dev` and the native server, sign in as `admin@upentra.test`. Visit:
  - dashboard,
  - a server's tools page (open the terminal),
  - apps,
  - billing,
  - Settings → Security (passkeys),
  - dark mode.

  `read_console_messages` must show zero `Content-Security-Policy` violations. Repeat once with a `vite build` (no hot file).
- [ ] **Step 6: Document.** In `zero-downtime.md`: run report-only for a week, check `storage/logs` for `CSP violation`, then set `CSP_MODE=enforce` and reload PHP.
- [ ] **Step 7: Commit.** `feat(security): content security policy in report-only mode`

### Task 6: Step-up confirmation for root-level actions — backend (#6)

**Files:**
- Create:
  - `app/Http/Middleware/RequireStepUp.php` (alias `step-up` in `bootstrap/app.php`);
  - `app/Http/Controllers/Settings/StepUpController.php`.
- Modify:
  - `routes/settings.php` (`POST user/confirm-identity`, `throttle:6,1`, name `identity.confirm`);
  - `routes/web.php`: add `step-up` to the route names `terminal-sessions.store`, `servers.tools.terminal`, `servers.console`, `apps.console`, `servers.tools.files.write`, `servers.tools.files.upload`, `servers.tools.files.move`, `servers.tools.files.delete`, `servers.tools.files.directory`, `servers.destroy`, `apps.destroy`, `servers.databases.destroy`, `teams.destroy` and `teams.providers.destroy`.
- Test: `tests/Feature/Security/StepUpTest.php`

**Interfaces:**
- Consumes: `config('security.step_up_seconds')` = 900 (Task 3).
- Produces: the session key `auth.password_confirmed_at`. This is Laravel's own key, so Fortify's `/user/confirm-password` page also satisfies step-up.
- Produces: the JSON refusal `423 {"error": "Confirm it's you to continue.", "confirm": true}`.
- Produces: the Inertia refusal, a redirect back with the error bag key `confirm_identity` and the same message.
- Produces: `POST /user/confirm-identity` takes `{password}` or `{code}` and returns `204`. Failures are a 422 on `password` (`That password isn't right.`) or `code` (`That code isn't right.`).

- [ ] **Step 1: Write the failing tests.**
  - `asks to confirm before opening a terminal`: `postJson` to `terminal-sessions.store` without confirmation gives `423`, `confirm: true`, and no `TerminalSession` row.
  - `opens the terminal right after confirming the password`:
    1. POST `identity.confirm` `{password: 'password'}` gives 204.
    2. The same terminal request now gives 201.
  - `accepts a 2FA code instead of a password`:
    - a user with confirmed 2FA posts `{code}` from `Google2FA::getCurrentOtp(decrypt($user->two_factor_secret))` and gets 204;
    - a user without 2FA posting `{code}` gets 422 on `code`.
  - `asks again after 15 minutes`: confirm, `travel(16)->minutes()`, and the request gives 423.
  - `refuses a wrong password and is throttled`: a wrong password gives 422 on `password`; the 7th attempt in a minute gives 429.
  - `asks before destroying a server from the panel`: an Inertia `delete` to `servers.destroy` redirects back with errors `confirm_identity`, and the server isn't deleted.
  - Dataset over every listed route name: each one refuses without confirmation, and its first middleware entries include `step-up` (check via `Route::getRoutes()->getByName($name)->gatherMiddleware()`).
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Middleware passes when `time() - session('auth.password_confirmed_at', 0) < config('security.step_up_seconds')`.
    - Otherwise: `expectsJson()` gets the JSON 423, `X-Inertia` gets a redirect back with errors, anything else `redirect()->guest(route('password.confirm'))`.
  - Controller: validate exactly one of `password` (string, max 255) or `code` (digits, size 6).
    - Check the password with `Hash::check`.
    - Check the code with Fortify's `TwoFactorAuthenticationProvider::verify(decrypt(secret), code)`, only when `two_factor_confirmed_at` is set.
    - On success, `session()->put('auth.password_confirmed_at', time())`, then audit `user.identity_confirmed` (method only, never the value).
  - Passkey confirmation is out of scope. Users without 2FA who signed in with GitHub set a password via "Forgot your password?", and the dialog in Task 7 says so.
- [ ] **Step 4: Run** `StepUpTest` and the existing terminal, server-tools, server-action and app tests. Those tests now need the confirmation: add a `confirmedIdentity()` helper to `tests/Pest.php` that sets the session key, and call it in their `beforeEach`. Expected: all pass.
- [ ] **Step 5: Commit.** `feat(security): confirm identity before terminals, file writes and deletes`

### Task 7: Step-up confirmation — frontend (#6)

**Files:**
- Modify: `resources/js/lib/json-request.ts`, `resources/js/layouts/app-layout.tsx` (mount the provider)
- Create:
  - `resources/js/components/upentra/confirm-identity-dialog.tsx` (exports `StepUpProvider` and `useStepUp`);
  - `resources/js/lib/step-up.ts`.
- Modify (callers):
  - `resources/js/components/upentra/server-tools/interactive-terminal.tsx`;
  - the server-tools file manager and one-shot terminal components;
  - the server/app console components;
  - the server, app, database, team and provider-account delete dialogs.

**Interfaces:**
- Consumes: the 423 JSON and the `confirm_identity` error key from Task 6. `identity.confirm` comes from the Wayfinder routes (`@/routes/identity`).
- Produces: `class ConfirmIdentityRequired extends Error` in `step-up.ts`. `jsonRequest` throws it on a 423 with `confirm: true`.
- Produces: `useStepUp(): { withStepUp<T>(run: () => Promise<T>): Promise<T>; afterConfirm(run: () => void): void }`.
  - `withStepUp` catches `ConfirmIdentityRequired`, opens the dialog, and retries `run` once after success. If the dialog is cancelled, it rejects with `Error('Cancelled.')`.
  - `afterConfirm` opens the dialog and calls `run` on success; it's used by Inertia `onError` when `errors.confirm_identity` is set.

- [ ] **Step 1: Build the dialog.**
  - Title: `Confirm it's you`.
  - Body: `You're about to use a tool with root access. Enter your password to continue.`
  - Password field. If `auth.user.two_factor_enabled` (shared Inertia prop; add it if it's missing), show a "Use an authentication code instead" toggle.
  - Footer hint: `Signed in with GitHub and never set a password? Use "Forgot your password?" on the sign-in page to set one.`
  - Button: `Confirm`. Errors come from the 422 field.
- [ ] **Step 2: Wire the callers.**
  - Wrap the terminal start, file save/upload/move/delete/mkdir and console send in `withStepUp`.
  - Delete dialogs pass `onError: (e) => e.confirm_identity && afterConfirm(() => submitAgain())`.
- [ ] **Step 3: Check.** `npx vp check --fix <changed files>` and `npx tsc --noEmit`. Expected: no errors.
- [ ] **Step 4: Browser check** as `admin@upentra.test` on the local fake server:
  1. Open the terminal: the dialog appears. Enter the password, and the terminal opens without clicking again.
  2. Edit a file and save: dialog, then saved with the edit kept.
  3. Within 15 minutes, a second save shows no dialog.
  4. Delete a test server: dialog, then the existing type-name confirmation proceeds.
  5. A wrong password shows `That password isn't right.`
- [ ] **Step 5: Commit.** `feat(security): confirm-identity dialog for root-level tools`

### Task 8: Team setting to turn off the web terminal (#6)

**Files:**
- Create:
  - `database/migrations/2026_12_05_100000_add_web_terminal_enabled_to_teams.php` (boolean, default `true`, after `require_two_factor`);
  - `app/Http/Middleware/EnsureWebTerminalEnabled.php` (alias `web-terminal`).
- Modify:
  - `app/Domains/Teams/Models/Team.php` (property doc and boolean cast);
  - `app/Http/Controllers/Teams/TeamController.php` (`show` adds `webTerminalEnabled`; new `updateWebTerminal`);
  - `routes/web.php` (`PUT teams/{team}/web-terminal`, name `teams.web-terminal.update`, next to `two-factor.update`; `web-terminal` middleware on `terminal-sessions.store`, `terminal-sessions.input`, `servers.tools.terminal`, `servers.console` and `apps.console`);
  - the team settings page (a switch under "Require two-factor").
- Test: `tests/Feature/Teams/WebTerminalSettingTest.php`

**Interfaces:**
- Produces: `Team::$web_terminal_enabled` (bool).
- Produces: the JSON refusal `403 {"error": "The web terminal is turned off for this team. An owner or admin can turn it on in Team settings."}`.
- Already done, no work needed: terminal session audit records (`server.terminal_opened`, and `server.terminal_closed` with `seconds`) in `app/Domains/Servers/Terminal/TerminalRelay.php:102,208`. The roadmap's "store terminal session metadata" is covered.

- [ ] **Step 1: Write the failing tests.**
  - `lets an owner turn the web terminal off`: PUT `{enabled: false}` saves the setting and audits `team.web_terminal_disabled`.
  - `refuses members who can't manage the team`: a member gets 403.
  - `blocks opening a terminal while it's off`: with the identity confirmed, `terminal-sessions.store` gives 403 with the message above. Also for `servers.console` and `apps.console`.
  - `ends open terminals when turned off`:
    - an `open` session becomes `closed`, with `end_reason` `The web terminal was turned off for this team.`;
    - its next `input` gets 403.
  - `leaves other teams' terminals alone`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Gate `manageMembers` on the team.
  - When turning it off, update the team's sessions in `TerminalSession::ACTIVE` to `closed` with `ended_at` and the reason, using the same mailbox `forget` as `TerminalSessionController::destroy`.
  - The middleware resolves the team from the route's `server`, `app` or `session` model and refuses when the setting is off.
  - Switch copy: label `Web terminal`, description `Members with server access can open a root shell in the browser. Turn this off to allow SSH only.`
- [ ] **Step 4: Run** the test file and `tests/Feature/Servers` (terminal tests). Expected: PASS.
- [ ] **Step 5: Browser check.** Turn it off on the team settings page. The server tools Terminal tab shows the 403 message, and turning it back on restores it.
- [ ] **Step 6: Commit.** `feat(teams): setting to turn off the web terminal`

---

## After the plan

- Update the roadmap's P1 table with a "Status" block like P0's.
- Update `project-phase-status` memory.
- About a week after Task 5 ships, set `CSP_MODE=enforce` in production. That's an env change, with no code.
