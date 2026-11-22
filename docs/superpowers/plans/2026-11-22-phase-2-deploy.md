# Phase 2 — Deploy Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A team member connects GitHub (or pastes a public Git URL), creates an app on a ready server, and gets it live on HTTPS with push-to-deploy, zero-downtime releases, a live deployment track with per-stage logs, one-click rollback, environment variables, a free platform subdomain and custom domains with Let's Encrypt.

**Architecture:** New domain modules `SourceControl`, `Applications`, `Deployments`, `Domains` (spec §4.1, §10, §11). One `RunDeployment` job per deployment (queue `deployments` on `redis-long`, one at a time per application) drives stage objects built by a `PipelineFactory` per app type (strategy pattern). Every stage is a rendered bash script run over the phase 1 SSH engine; output streams into `deployment_stages` and to the browser over Reverb. Releases live in `/home/upentra/apps/{slug}/releases/{id}` with an atomic `current` symlink; proxied apps (Node, Next.js, Docker) use blue/green ports so the new release is health-checked before traffic moves.

**Tech Stack:** Laravel 13, laravel/socialite (GitHub OAuth), Laravel HTTP client (GitHub, Cloudflare APIs, `Http::fake` in tests), phase 1 `SshService`/`ScriptRenderer`/`TaskOutputStream`, Reverb + `useEcho`, React.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md` (§10.1–10.5, §11 Domains/SSL, §13, §14, §17 deployment track)

## Global Constraints

- Everything from the phase 0 and phase 1 Global Constraints still applies (Docker-only PHP, ULIDs in URLs, `BelongsToTeam` with fail-closed scope and explicit bypass in jobs, `@sh()` for every script value, secrets never logged/serialized/sent to the browser, Larastan 8, sentence-case copy).
- App types exactly: `laravel`, `nextjs`, `react`, `node`, `docker`, `static` (+ `auto` at creation, resolved by detection — spec §10.1 table, user can override).
- Deployment stages exactly (spec §10.3): `queued, cloning, installing, building, deploying, testing, completed, failed` (+ `cancelled` for superseded queued deployments).
- Server layout exactly: `/home/upentra/apps/{slug}/releases/{deployment ulid}`, `/home/upentra/apps/{slug}/shared` (`.env`, Laravel `storage/`), `/home/upentra/apps/{slug}/current` (symlink). Keep the last 5 successful releases.
- Deploys run as the `upentra` user (sudo only for `nginx -t`/reload, `php8.4-fpm` reload, certbot).
- Proxied app ports come from 3000–3999, two per app (blue/green), unique per server.
- Package manager from the lockfile: `pnpm-lock.yaml` → pnpm, `bun.lockb`/`bun.lock` → bun, `yarn.lock` → yarn, else npm.
- Laravel deploy commands exactly (spec §10.3): `composer install --no-dev --optimize-autoloader --no-interaction`, `php artisan optimize`, `php artisan migrate --force`, `php artisan storage:link`, `php artisan queue:restart`, reload `php8.4-fpm`.
- Environment variable values are encrypted at rest; Viewers see keys with masked values; values never appear in deployment output (the `.env` is uploaded over SFTP, not echoed).
- Platform subdomain: `{app-slug}-{6 lowercase ulid chars}.{config('domains.platform_domain')}`; DNS through a `DnsProvider` contract (`cloudflare`, `fake`); the fake is used when no Cloudflare token is configured.
- Webhooks verified with HMAC SHA-256 (`X-Hub-Signature-256`) using a per-app secret; constant-time compare.

## Review Focus

1. A push webhook with a wrong/missing signature, for another app, or for a different branch must not deploy. → Task 6.
2. Two deploys of the same app at once never run concurrently; a newer queued deploy supersedes older queued ones. → Task 9.
3. A failing health check never leaves traffic on the broken release (proxied: old color keeps serving; PHP/static: symlink rolled back). → Tasks 10–11.
4. Env var values and the deploy key never appear in deployment output, page props for Viewers, or logs. → Tasks 4, 9, 14.
5. A hostname belonging to another team's app (or already in use) can't be attached; another team's app ULID → 404 everywhere, including the deployment broadcast channel and webhook. → Tasks 3, 6, 12.

---

## File structure

```
app/Domains/SourceControl/  Models/SourceControlAccount.php  Services/GitHubClient.php  Http/GitHubOAuthController.php
                            Http/GitHubWebhookController.php  SourceControlServiceProvider.php
app/Domains/Applications/   Enums/AppType.php  Models/Application.php Environment.php EnvironmentVariable.php
                            Actions/CreateApplication.php UpdateEnvironment.php DeleteApplication.php
                            Services/PortAllocator.php  Policies/ApplicationPolicy.php  Presenters/ApplicationPresenter.php
app/Domains/Deployments/    Enums/DeploymentStatus.php StageStatus.php  Models/Deployment.php DeploymentStage.php Container.php
                            Actions/QueueDeployment.php Rollback.php  Jobs/RunDeployment.php
                            Pipeline/DeploymentContext.php PipelineFactory.php StageRunner.php
                            Pipeline/Stages/{Clone,Detect,Install,Build,Activate,HealthCheck,Cleanup}Stage.php
                            Events/DeploymentStageChanged.php DeploymentOutput.php  Channels/ApplicationChannel.php
app/Domains/Domains/        Contracts/DnsProvider.php  Drivers/CloudflareDns.php FakeDns.php  Models/Domain.php
                            Actions/AddDomain.php VerifyDomain.php RemoveDomain.php  Jobs/IssueCertificate.php
                            Services/DnsResolver.php  Services/NginxConfig.php
resources/scripts/deploy/{clone,detect,install-laravel,install-node,build-node,activate-laravel,activate-static,
                          activate-node,activate-docker,health-check,cleanup,rollback}.sh.blade.php
resources/scripts/nginx-site.conf.blade.php  resources/scripts/issue-certificate.sh.blade.php
resources/js/pages/apps/{index,create,show}.tsx  components/upentra/{deployment-log,env-editor}.tsx
```

---

### Task 1: Applications, environments and deployments schema

**Files:** migrations `create_applications_tables` (applications, environments, environment_variables), `create_deployments_tables` (deployments, deployment_stages, containers), `create_source_control_accounts_table`, `create_domains_table`; enums `AppType`, `DeploymentStatus`, `StageStatus`; models + factories; `tests/Unit/Deployments/DeploymentStatusTest.php`, `tests/Feature/Applications/ApplicationModelTest.php`.

**Interfaces — Produces:**
- `applications(id, ulid, team_id, server_id FK cascade, name, slug unique per server, type, detected_type nullable, repository_url, repository_provider (github|git), repository_full_name nullable, branch, auto_deploy bool, webhook_secret text encrypted, deploy_key_public text, deploy_key_private text encrypted, github_deploy_key_id nullable, github_hook_id nullable, port_blue nullable, port_green nullable, active_color nullable (blue|green), web_directory nullable, health_check_path default '/', deploy_script text nullable, timestamps, softDeletes)`, unique `[server_id, slug]`, index `[team_id]`. `Application` uses `BelongsToTeam, HasPublicUlid, SoftDeletes`; `$hidden = [webhook_secret, deploy_key_private]`; casts encrypted.
- `environments(id, application_id, name)`, `environment_variables(id, environment_id, key, value text encrypted, unique[environment_id,key])`.
- `deployments(id, ulid, team_id, application_id, status, trigger (manual|push|rollback|redeploy), commit_sha nullable, commit_message nullable, branch, triggered_by nullable FK users, rollback_of nullable FK deployments, release_path nullable, failure_reason nullable, started_at, finished_at, timestamps)` index `[application_id, id]`; `deployment_stages(id, deployment_id, stage, status (pending|running|done|failed|skipped), output longtext, started_at, finished_at)`; `containers(id, application_id, deployment_id, container_id, name, image, color, timestamps)`.
- `source_control_accounts(id, user_id unique per provider, provider, provider_user_id, username, token text encrypted, scopes, timestamps)`.
- `domains(id, ulid, team_id, application_id, hostname unique, kind (platform|custom), verified_at, certificate_status (none|pending|issued|failed), certificate_expires_at, failure_reason, timestamps)`.
- `enum DeploymentStatus` (cases above) with `isFinished()`, `stages(): list<self>` (`cloning…testing`), `canTransitionTo()`; `Deployment::transitionTo()` compare-and-set like `Server` (throws `StaleDeploymentState`).

- [ ] Steps: failing tests (status machine; encrypted columns not plaintext in DB and hidden from `toArray()`; scope hides other teams' apps/deployments; hostname unique) → run (FAIL) → implement → run (PASS) → commit `feat(apps): applications, deployments and domains schema`.

---

### Task 2: App type detection and package manager rules

**Files:** `app/Domains/Applications/Services/ProjectDetector.php`, `tests/Unit/Applications/ProjectDetectorTest.php`.

**Interfaces — Produces:** `ProjectDetector::detect(array $files, ?array $packageJson): AppType` and `packageManager(array $files): string` — `$files` = top-level file names (from the detect script's `ls -A`), `$packageJson` decoded. Rules (spec §10.1, first match wins): `artisan`+`composer.json` → laravel; `docker-compose.yml|compose.yaml|Dockerfile` → docker; package.json with `next` (deps or devDeps) → nextjs; package.json with `react` and (`vite` or `react-scripts`) and no `start` script other than vite/react-scripts → react; package.json with `scripts.start` → node; `index.html` → static; else throw `DetectionFailed("Couldn't tell what kind of app this is. Choose the type in the app settings.")`. Docker wins over Node when both exist (explicit container setup). Build output dir for react: `dist` (vite) or `build` (react-scripts).

- [ ] Steps: dataset test per row incl. precedence cases → FAIL → implement → PASS → commit `feat(apps): project type detection`.

---

### Task 3: Creating applications

**Files:** `Actions/CreateApplication.php`, `Services/PortAllocator.php`, `Policies/ApplicationPolicy.php`, `Http/Controllers/Apps/AppController.php` (index, create, store, show stub props), routes, `StoreAppRequest`; tests `tests/Feature/Applications/CreateApplicationTest.php`.

**Interfaces — Produces:**
- `CreateApplication::handle(Team, User, array{name, server, type, repository_url?, repository_full_name?, branch}): Application` — server must be the team's and `ready`; slug = `Str::slug(name)` unique per server (suffix `-2`…); generates ed25519 deploy key (KeyGenerator), webhook secret (40 random), production environment; ports via `PortAllocator::allocate(Server): array{int,int}` (two free ports in 3000–3999 across non-deleted apps on that server, row-locked to avoid races) for proxied types; creates the platform domain (Task 12 action, called here) ; if GitHub repo + account: adds deploy key and webhook through `GitHubClient` (Task 5) — failures there are shown as a validation error and roll back the app. Audit `app.created`.
- Name: `required, max:50, regex hostname-safe`; repository URL: `https://` or `git@` forms only (no `file://`, no local paths) — validated by a strict regex.
- `ApplicationPolicy`: `viewAny/view` ViewResources, `create/update/deploy` per spec matrix (ManageApplications / Deploy), `delete` ManageApplications.

- [ ] Steps: failing tests (create on ready server; refused on another team's server → validation 'server'; refused on non-ready server; slug uniqueness per server; ports unique per server incl. concurrent allocation; `file:///etc` URL rejected; developer allowed, viewer 403; other team app 404) → FAIL → implement → PASS → commit `feat(apps): create applications`.

---

### Task 4: Environment variables

**Files:** `Actions/UpdateEnvironment.php`, `Http/Controllers/Apps/EnvironmentController.php`, `components/upentra/env-editor.tsx` (+ test); `tests/Feature/Applications/EnvironmentTest.php`.

**Interfaces — Produces:** `PUT /apps/{app}/environment` with `variables: list<{key, value|null}>` (null = keep existing value, so the browser never needs plaintext); keys `^[A-Z_][A-Z0-9_]*$`, max 200 vars, value max 32 KB; audit `app.env_updated` with keys only. `EnvRenderer::render(Application): string` produces a `.env` (values quoted/escaped per dotenv rules, newlines escaped). Page props: Developers+ get values; Viewers get `value: null, masked: true`.

- [ ] Steps: failing tests (round-trip; encrypted at rest; viewer masked; null keeps value; invalid key rejected; dotenv escaping of quotes/newlines/`$`; audit has no values) → FAIL → implement → PASS → commit `feat(apps): environment variables`.

---

### Task 5: GitHub connection

**Files:** `composer require laravel/socialite`; `SourceControl/*`, routes `GET /auth/github`, `GET /auth/github/callback`, `DELETE /settings/github`, `GET /github/repositories`, `GET /github/repositories/{owner}/{repo}/branches`; config `services.github`; tests `tests/Feature/SourceControl/GitHubConnectionTest.php`, `GitHubClientTest.php` (Http::fake).

**Interfaces — Produces:** `GitHubClient(token)`: `repositories(): list<{fullName, private, defaultBranch}>` (paginated, max 300), `branches(fullName)`, `addDeployKey(fullName, title, publicKey): int`, `removeDeployKey`, `createPushWebhook(fullName, url, secret): int`, `deleteWebhook`, `latestCommit(fullName, branch): {sha, message}`. Errors map to `SourceControlException` with customer copy; 401 → "Reconnect GitHub: the connection expired." OAuth scopes `repo admin:repo_hook`; state param verified (Socialite default); token encrypted; audit + security event `github.connected|disconnected`.

- [ ] Steps: failing tests (callback stores encrypted token for the signed-in user; client request shapes; 401 message; disconnect deletes token) → FAIL → implement → PASS → commit `feat(git): GitHub connection`.

---

### Task 6: Push webhooks and auto-deploy

**Files:** `Http/GitHubWebhookController.php`, route `POST /webhooks/github/{application}` (CSRF-exempt, throttled 60/min, team scope bypassed explicitly); tests `tests/Feature/SourceControl/GitHubWebhookTest.php`.

**Interfaces:** verifies `X-Hub-Signature-256 = sha256=HMAC(body, secret)` with `hash_equals`; `ping` → 200; `push` to `refs/heads/{branch}` of the app's branch with `auto_deploy` → `QueueDeployment::handle(app, trigger: push, sha: after, message: head_commit.message)`; other branch/tag/deleted ref → 202 ignored; unknown app → 404; bad signature → 401 (and security event `webhook.rejected`).

- [ ] Steps: failing tests (Review Focus 1 cases, ping, branch filter, auto_deploy off) → FAIL → implement → PASS → commit `feat(git): push-to-deploy webhooks`.

---

### Task 7: Deployment scripts

**Files:** `resources/scripts/deploy/*.sh.blade.php`, `resources/scripts/nginx-site.conf.blade.php`; tests `tests/Feature/Deployments/DeployScriptsTest.php` (bash -n on every rendered script, hostile repo URL/branch/env stays escaped, Laravel commands exactly as Global Constraints, `.env` never echoed, nginx template `nginx -t`-safe constructs).

**Interfaces — Produces (rendered by `ScriptRenderer`, all run as `upentra` via `sudo -u upentra -H bash` from root):**
- `clone`: `git clone --depth 50 --branch @sh(branch) @sh(url) @sh(release)` using `GIT_SSH_COMMAND="ssh -i {keyfile} -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"` for SSH URLs; checks out `commit_sha` when given; prints `::sha:: <sha>` and `::message:: <subject>`.
- `detect`: prints `::files:: <base64 json of top-level names>` and `::package:: <base64 package.json>`.
- `install-laravel`, `install-node` (pm from lockfile, `--frozen-lockfile`/`ci` when a lockfile exists), `build-node` (runs `build` script if present).
- `activate-laravel` (link shared `.env`/`storage`, artisan commands, atomic `ln -sfn` + `mv -T`, reload fpm), `activate-static` (atomic swap), `activate-node` (pm2 start/reload `{slug}-{color}` with `PORT`), `activate-docker` (`docker compose -p {slug}-{color} up -d --build` with `PORT`), `switch-upstream` (rewrite nginx upstream port, `nginx -t`, reload), `health-check` (curl with retries, prints `::http:: <code>`), `cleanup` (keep 5 releases, stop idle color), `rollback` (re-point `current` to a given release).
- `nginx-site.conf`: server_names from the app's domains; `php` (root current/public, fastcgi to php8.4-fpm), `static` (root current/{web_directory}, SPA `try_files … /index.html` for react), `proxy` (to `127.0.0.1:{active port}` with websocket upgrade headers); ACME `/.well-known/acme-challenge` always served.

- [ ] Steps: failing tests → FAIL → implement → PASS → commit `feat(deploy): deployment and nginx scripts`.

---

### Task 8: Pipeline engine — stages and runner

**Files:** `Deployments/Pipeline/*`, `Events/*`, `Channels/ApplicationChannel.php`, `routes/channels.php`; tests `tests/Feature/Deployments/PipelineFactoryTest.php`, `StageRunnerTest.php`.

**Interfaces — Produces:**
- `interface DeploymentStage { public function name(): DeploymentStatus; public function run(DeploymentContext $context): void; }` (throws `DeploymentFailed` with customer copy).
- `DeploymentContext` (deployment, application, server, release path, env file, resolved `AppType`, color, port, `output(string)`), `StageRunner::run(DeploymentContext, DeploymentStage)` — marks the stage row running/done/failed, streams output via a `TaskOutputStream`-style writer into `deployment_stages.output` (1 MB cap, UTF-8 safe) and broadcasts `DeploymentOutput` + `DeploymentStageChanged` on `private-apps.{ulid}` (best-effort `LiveUpdate`).
- `PipelineFactory::for(AppType): list<DeploymentStage>` — every type: Clone(+detect) → Install → Build → Deploying(Activate) → Testing(HealthCheck) → Cleanup; types with nothing to install/build mark those stages `skipped`.
- `ApplicationChannel::join(User, ulid)` — team members only.

- [ ] Steps: failing tests (factory stage lists per type; runner records status/output/broadcasts with FakeSshService; channel auth) → FAIL → implement → PASS → commit `feat(deploy): pipeline engine`.

---

### Task 9: Queueing and running deployments

**Files:** `Actions/QueueDeployment.php`, `Jobs/RunDeployment.php`, `Http/Controllers/Apps/DeploymentController.php` (`POST /apps/{app}/deployments`, `GET /apps/{app}/deployments/{deployment}`); tests `tests/Feature/Deployments/RunDeploymentTest.php`.

**Interfaces — Produces:** `QueueDeployment::handle(Application, trigger, ?User, ?sha, ?message, ?rollbackOf): Deployment` — marks older `queued` deployments of the app `cancelled`, creates the row + stage rows, dispatches `RunDeployment` (connection `queue.long_connection`, queue `deployments`, timeout 3600, tries 1). `RunDeployment` takes `Cache::lock("deploy:app:{id}")` (blocks up to the timeout; a deployment cancelled while waiting exits), writes `shared/.env` over SFTP (never echoed), runs the factory stages, sets `completed`/`failed` with `failure_reason`, records `release_path`, updates `applications.active_color`/`detected_type`. Interrupted job → deployment `failed` with "The deploy was interrupted. Deploy again." Server not `ready` → fails fast with a clear reason.

- [ ] Steps: failing tests (end-to-end with FakeSshService scripted outputs for a Laravel app → completed, stages done, sha/message recorded; superseding; concurrent lock — second waits/cancelled; env never in any stage output; failing install stage → failed with stage marked) → FAIL → implement → PASS → commit `feat(deploy): queue and run deployments`.

---

### Task 10: Zero-downtime activation and health checks

**Files:** `Pipeline/Stages/ActivateStage.php`, `HealthCheckStage.php`; tests `tests/Feature/Deployments/ActivationTest.php`.

**Interfaces:** proxied types start the new release on the idle color's port, health-check `127.0.0.1:{port}{health_check_path}` (3 tries, 2xx/3xx), then `switch-upstream` and stop the old color; failure → idle color stopped, upstream untouched, deployment failed "The new release didn't pass its health check (HTTP {code}). The previous release is still serving." PHP/static: swap symlink, health-check through nginx with the platform hostname `Host` header; failure → `rollback` script to the previous release, same message.

- [ ] Steps: failing tests (Review Focus 3 for proxied and PHP, first deploy with no previous release fails cleanly, active_color flips only on success) → FAIL → implement → PASS → commit `feat(deploy): zero-downtime activation`.

---

### Task 11: Rollback and redeploy

**Files:** `Actions/Rollback.php`, controller actions `POST /apps/{app}/deployments/{deployment}/rollback`, `POST /apps/{app}/deployments/{deployment}/redeploy`; tests `tests/Feature/Deployments/RollbackTest.php`.

**Interfaces:** rollback only to a `completed` deployment whose release still exists (one of the last 5) → new deployment `trigger=rollback`, skips clone/install/build, activates that release path (proxied: start it on the idle color + health check); redeploy = same commit, full pipeline. Audit `app.rolled_back`.

- [ ] Steps: failing tests (rollback reuses release path and skips stages; rollback to pruned release refused; permissions) → FAIL → implement → PASS → commit `feat(deploy): rollback and redeploy`.

---

### Task 12: Domains, platform subdomains and DNS

**Files:** `Domains/*` (contract, Cloudflare + Fake drivers, actions, resolver), config `domains.php` (`platform_domain`, `dns_driver`, `cloudflare.token`, `cloudflare.zone_id`), controller `DomainController` (`POST/DELETE /apps/{app}/domains`, `POST /apps/{app}/domains/{domain}/verify`); tests `tests/Feature/Domains/*`.

**Interfaces — Produces:** `DnsProvider::upsertA(string $name, string $ipv4): void`, `delete(string $name): void`. Platform domain created with the app (`kind=platform`, verified immediately, A record → server IPv4). Custom: hostname validated (FQDN, not under the platform domain, globally unique — "This domain is already connected to an app."), `VerifyDomain` uses `DnsResolver::aRecords(host)` (fakeable) and requires the server IPv4; then regenerates nginx config (Task 7 template) and queues `IssueCertificate`. Remove: deletes nginx server_name, platform A record (platform kind), certificate via `certbot delete`. Audit `domain.added|verified|removed`.

- [ ] Steps: failing tests (Review Focus 5 hostname rules; Cloudflare request shapes via Http::fake; fake driver used without token; verification success/failure copy) → FAIL → implement → PASS → commit `feat(domains): platform subdomains and custom domains`.

---

### Task 13: Let's Encrypt certificates

**Files:** `Jobs/IssueCertificate.php`, `resources/scripts/issue-certificate.sh.blade.php`, scheduled `CheckCertificates` (daily: `certbot certificates` per server → expiry dates; marks `certificate_expires_at`); tests `tests/Feature/Domains/CertificateTest.php`.

**Interfaces:** `certbot --nginx -d @sh(host) --non-interactive --agree-tos -m @sh(config('domains.acme_email')) --redirect --keep-until-expiring`; success → `issued`, expires +90 days (refined by the daily check); failure → `failed` with the certbot error summary ("Let's Encrypt couldn't reach {host}. Check the A record points to {ip} and port 80 is open."). Renewal is certbot's own timer; spec's 14-day expiry alert email ships in phase 4 notifications (status shown in UI now).

- [ ] Steps: failing tests (success/failure parsing, escaping, expiry update) → FAIL → implement → PASS → commit `feat(domains): Let's Encrypt certificates`.

---

### Task 14: Apps UI with the live deployment track

**Files:** `resources/js/pages/apps/{index,create,show}.tsx`, `components/upentra/deployment-log.tsx` (+ tests), enable "Apps" in the sidebar, server page lists its apps; `tests/Feature/Applications/AppPagesTest.php`.

**Interfaces:** create: server picker (ready servers only), source (GitHub repo + branch pickers when connected, else "Connect GitHub" or public URL), type (Auto + six types), name. Show: header (status of latest deploy, URL of platform domain), **DeploymentTrack** for the latest deployment (live via `useEcho('apps.{ulid}')` + 5 s fallback poll while running), per-stage log (click a station to see its output, IBM Plex Mono, live append), deployments table (commit, trigger, who, when, duration, Rollback/Redeploy), tabs: Environment (env editor), Domains (list + add + verify + certificate status), Settings (branch, auto-deploy, health path, delete). Props never include `webhook_secret`, deploy private key, or env values for Viewers.

- [ ] Steps: failing Vitest (deployment-log stage switching + live append) and PHP page tests (props, secrets absent, viewer masking) → FAIL → implement → PASS → visual check (light/dark/375 px) → commit `feat(ui): apps and live deployment track`.

---

### Task 15: Phase 2 verification

- [ ] Full suite, integration group, Larastan, Pint, `vp check`, `tsc`, Vitest, build.
- [ ] End to end on the docker test server (Ubuntu 24.04, no systemd): deploy a public static site and a Node app from public GitHub repos with nginx/pm2 run without systemd where possible; record what the container can't exercise.
- [ ] Fresh whole-branch review; fix Critical/Important with RED→GREEN; commit.

## Rulings made while planning

- Phase 2 builds custom-domain DNS verification by lookup (spec §11: customers' Cloudflare/Route53 automation is phase 6); only the platform zone is automated.
- Webhook secret per app (not per account) so a leaked secret affects one app.
- Blue/green ports for proxied apps (two allocated ports) to honour spec §10.3 "health check before the switch" without a temporary-port dance per deploy.
- One `RunDeployment` job per deployment (stages run inside it) instead of a job per stage: stages share a lock and a release directory; per-stage rows still give the UI the spec's stage-by-stage view.
- GitHub App (fine-grained) is a later improvement; OAuth with `repo admin:repo_hook` is what the spec names.
