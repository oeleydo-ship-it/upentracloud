# Installer, cPanel install and zero-downtime deploys — plan

Status: built (not committed). Scope confirmed: all three parts, order A → C → B; the super admin's
"username" is their email (the app signs in with email).

As built:
- A: `EnsureInstalled` middleware, `InstallState`, `CompleteInstallation`, `InstallController`,
  `routes/install.php` on a slim `installer` middleware group, `install/index.tsx`, App name in Admin →
  Settings. Tests: `tests/Feature/Install/*`.
- B: `InstallerEnvironment` (file sessions/cache + `storage/installer.key` until `.env` exists),
  `Requirements`, `EnvironmentFile` (create-only), `DatabaseStatus`; wizard steps environment → migrate →
  account; `bin/build-release`, root `.htaccess`, `.github/workflows/release.yml`, `docs/install/cpanel.md`.
- C: `deploy/deploy.sh` (with `--rollback`), `docs/install/zero-downtime.md`.

Scope: installing **Upentra itself** (this Laravel 13 + Inertia/React app), not customers' apps.

## Part A — First-run setup wizard (`/install`)

**Goal:** a fresh install with no super admin sends every web request to `/install`. The person enters
the app name and the super admin's name, email and password. The wizard creates the account, saves the
app name, marks the install complete and locks `/install` for good.

### Design

- **"Installed" means** a `platform_settings` row `install.completed_at` exists **or** any user has
  `is_super_admin = true`. The second condition keeps every existing install (the dev install, prod)
  working with no migration or manual step.
- `App\Domains\Install\InstallState` — `isInstalled(): bool`, cached forever once true (`Cache::forever`),
  never cached while false (so the first request after setup sees it). Catches `QueryException` /
  missing tables and reports "not installed / database not ready".
- `App\Http\Middleware\RedirectToInstaller` — prepended to the `web` group. When not installed,
  redirects everything except `install*`, `up`, `build/*` and the Vite assets to `/install`.
  When installed, `/install*` returns 404 (lock).
- `App\Domains\Install\Actions\CompleteInstallation` (one DB transaction):
  1. create the user via the existing registration logic (`CreateNewUser` → personal team),
  2. `forceFill(['is_super_admin' => true, 'email_verified_at' => now()])`,
  3. `PlatformSettings::set(AppName, …)` and `set(InstallCompletedAt, now())`,
  4. audit `platform.installed`.
  A `lockForUpdate` / unique insert of the `install.completed_at` row stops two browsers racing.
- New `PlatformSettingKey` cases: `AppName = 'app.name'` (default `config('app.name')`),
  `InstallCompletedAt = 'install.completed_at'` (default `null`).
- `PlatformServiceProvider::boot` overrides `config(['app.name' => …])` from the setting (guarded so it
  never breaks boot when the DB isn't ready). Mail "from" name, Inertia `name` prop and page titles then
  follow it. The admin settings page gets an "App name" field so it can be changed later.
- After setup the person is logged in and sent to the dashboard.
- **Login field:** the app signs in with email (Fortify). The wizard asks for name + email + password
  (+ confirmation). "Username" = the email. *(Question 2 below.)*
- UI: `resources/js/pages/install/*` using the existing `auth-layout` card, one page with steps.
- **Tests (Pest):** redirect when not installed; no redirect when a super admin exists (existing installs);
  validation; creates super admin + team + app name; logs in; `/install` 404 afterwards; second submit
  refused; app name shows in the Inertia `name` prop.

## Part B — cPanel / shared-hosting install

Shared hosting has no SSH-run `composer`/`npm`, so it ships as a built release zip and the wizard does
the server-side steps.

- **Release zip:** `bin/build-release` (bash) + `.github/workflows/release.yml` — `composer install
  --no-dev -o`, `npm ci && npm run build`, strip dev files, zip as `upentra-<version>.zip`
  (includes `vendor/` and `public/build/`, no `.env`, no `node_modules`).
- **`public` folder:** two documented options — (1) point the domain's document root at `…/public`
  (preferred, cPanel → Domains); (2) upload to `public_html` and use the shipped root `.htaccess` that
  rewrites everything into `public/` and denies `.env`, `storage`, `vendor`, etc.
- **Pre-database stage of the wizard** (only when there is no `.env` / no `APP_KEY` / DB unreachable):
  1. *Requirements* — PHP ≥ 8.4, extensions (pdo_mysql, mbstring, openssl, bcmath, intl, curl,
     fileinfo, tokenizer, xml, zip, gd), `proc_open` note, writable `storage/` and `bootstrap/cache/`.
  2. *Database* — host/port/name/user/password; tests the connection; writes `.env` from `.env.example`
     with `APP_KEY` generated and shared-hosting-safe drivers (`SESSION_DRIVER=file`,
     `CACHE_STORE=file`, `QUEUE_CONNECTION=database`, `BROADCAST_CONNECTION=log`).
  3. *Migrate* — `migrate --force` from the wizard, then `storage:link` (with a copy fallback).
  4. continues into Part A's account step.
  Runs with file sessions forced for `/install` so it works before Redis/DB exist. Writes `.env`
  **only** when none exists — never overwrites an existing one.
- **Docs** `docs/install/cpanel.md`: upload, document root, wizard, cron (`* * * * * php artisan
  schedule:run`), queue via cron (`queue:work --stop-when-empty --max-time=55` every minute), what
  doesn't work on shared hosting (Reverb websockets, Horizon, interactive terminal) and the fallbacks.

## Part C — Zero-downtime git deploys (Ploi / Laravel Cloud style)

- `deploy/deploy.sh` — layout `releases/<timestamp>`, `shared/` (`.env`, `storage/`), `current` symlink:
  clone/fetch branch → link shared → `composer install --no-dev -o` → `npm ci && npm run build` →
  `php artisan migrate --force` → `optimize` → atomic swap (`ln -sfn` into a temp link + `mv -Tf`) →
  `queue:restart` / `horizon:terminate` / `reverb:restart` → `php-fpm` reload (optional) → keep N
  releases (default 5). `--rollback` switches `current` to the previous release.
- `deploy/README.md` + `docs/install/zero-downtime.md`: first-time server setup, using it from Ploi /
  Forge deploy hooks, a GitHub Actions workflow (`.github/workflows/deploy.yml`, SSH), Laravel Cloud
  notes (build/deploy commands, it handles the swap itself), and the first deploy landing on `/install`.

## Order

1. Part A (wizard, tests, browser check on a fresh DB).
2. Part C (script + docs — no app code risk).
3. Part B (pre-DB wizard stage, release zip, `.htaccess`, docs).

## Done

- Wizard works in the browser on a fresh database; the existing dev install is unaffected.
- `DB_CONNECTION=sqlite DB_DATABASE=":memory:" php artisan test` passes.
- cPanel and zero-downtime docs/scripts exist. Nothing committed unless asked.
