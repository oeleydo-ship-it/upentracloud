# Upentra Cloud Platform — Design

Date: 2026-11-22
Status: Draft for approval

## 1. Intent

Upentra Cloud is a production SaaS that lets **PHP developers, Next.js/Node developers and solo freelancers** get an app from a Git repo (or a one-click template) onto a working, SSL-secured server in minutes, without knowing how to run Linux.

It is a commercial product meant for real paying customers at launch. Everything is judged by that: reliability of the core loop ("get a server → deploy → it's live on HTTPS") beats breadth of features.

Comparable products: Laravel Forge, Ploi, Coolify, Easypanel, Railway, Render.

### Success at launch
- A freelancer signs up, gets a server (managed, own provider key, or own IP), connects GitHub, and has a Laravel / Next.js / Node / React app live on HTTPS in under 10 minutes.
- Push to `main` redeploys automatically with zero downtime; a bad deploy can be rolled back in one click.
- One-click install of a marketplace app (e.g. WordPress, n8n, Ghost) works end to end.
- The platform earns money from subscriptions **and** from marked-up managed servers.

### Goals
- Full feature set from the original spec, delivered in phases (§12). Nothing in the spec is dropped.
- Laravel 13 + Inertia + React as the single dashboard (customer dashboard and super-admin panel).
- Agentless control over SSH for actions; small push agent for metrics.
- Multi-tenant teams with RBAC.
- Modular, testable, SOLID, domain-organised codebase; scale target 100k users / 50k servers / 500k apps.

### Non-goals (for v1 launch; built in later phases)
- Kubernetes as the *customer* runtime (the *platform* is Kubernetes-ready, customer apps run on VMs).
- Our own server agent that replaces SSH (option B from brainstorming; revisit after traction).
- Multi-region active-active for the control plane.

### Anti-goals (failure even if it "works")
- A deploy that takes the customer's site down while building (must be zero-downtime via release directories).
- Customer secrets (SSH keys, provider tokens, env vars) readable in the DB or logs in plaintext.
- The platform paying a cloud provider for servers a customer never pays for.
- One tenant able to see or touch another tenant's resources.
- A generic "AI SaaS template" look; the UI must feel like a precise tool for developers.

## 2. Constraints

| Area | Decision |
|---|---|
| Backend | Laravel 13, PHP 8.4 |
| Frontend | Inertia.js 2 + React 19 + TypeScript, TailwindCSS 4 (Laravel React starter kit, shadcn/ui primitives restyled to our tokens). **Livewire/Alpine from the original spec are replaced by Inertia+React** (user decision). |
| Data | MySQL 8, Redis 7 |
| Queues | Redis queues + Laravel Horizon |
| Realtime | Laravel Reverb (+ Laravel Echo React hooks) |
| Auth | Starter kit auth (Fortify): register, login, email verification, password reset, 2FA. Sanctum for API tokens. |
| SSH | phpseclib v3 |
| Billing | Laravel Cashier (Stripe) at launch; Paddle behind the same `BillingGateway` contract later |
| Server OS | Ubuntu 24.04 LTS only |
| Local dev | Docker (local PHP is 8.2; all dev runs in containers with PHP 8.4) |
| Tests | Pest 4 (unit + feature), Vitest for critical React logic |

## 3. Approaches considered

**A. Modular Laravel monolith + SSH for actions + lightweight metrics agent — CHOSEN.**
One codebase split into domain modules sharing one MySQL database, Redis and Horizon. All server actions (provisioning, deploys, SSL, cron, databases) are queued jobs over SSH (phpseclib). Each server gets a tiny agent (bash + systemd timer) that *pushes* metrics/heartbeat every 30 s. Fastest route to paying customers; queue workers scale horizontally.

**B. Monolith + full Go agent on every server.** Best scale and works behind NAT, but it is a second product to build and contradicts the phpseclib SSH engine in the spec. Deferred.

**C. Microservices.** Kubernetes-native from day one but far slower to ship and costly pre-revenue. Rejected; A is made Kubernetes-ready instead (stateless web, separate worker/reverb/scheduler processes).

Why the agent at all: 50k servers polled over SSH every 30 s ≈ 1,700 SSH connections/s — infeasible. Servers push instead.

## 4. Architecture

```
            ┌──────────────── Control plane (Kubernetes-ready) ────────────────┐
 Browser ──►│ web (Inertia/React, /api/v1)   reverb (websockets)   scheduler    │
 CLI/API ──►│        │                            ▲                            │
 GitHub  ──►│ webhooks          Horizon workers ──┘ (broadcast events)          │
            │        ▼          queues: provisioning, deployments, ssh,         │
            │   MySQL 8  ◄──►   metrics, billing, notifications, default       │
            │   Redis 7 (cache, sessions, queues, metric buffer, locks)         │
            └──────────┬───────────────────────────────▲───────────────────────┘
          provider APIs │ SSH (phpseclib)               │ HTTPS push (agent token)
                        ▼                               │
          DigitalOcean / Hetzner / …  ──►  Customer servers (Ubuntu 24.04)
                                           nginx · php-fpm · pm2 · docker · agent
```

### 4.1 Code organisation (domain modules)

```
app/
  Domains/
    Identity/        users, 2FA, API tokens, super-admin flag
    Teams/           teams, members, roles, invitations, current team
    Providers/       provider drivers, credentials, sizes/regions/prices sync
    Servers/         server aggregate, lifecycle state machine, BYO-IP
    Provisioning/    provisioning pipeline jobs, script rendering
    Ssh/             SshService, connection factory, key generation
    SourceControl/   GitHub OAuth, repos, branches, webhooks (GitLab/Bitbucket later)
    Applications/    applications, environments/env vars, project detection
    Deployments/     pipeline engine, stages, logs, releases, rollback
    Marketplace/     templates, one-click installs
    Domains/         domains, DNS records, platform subdomains, DNS drivers
    Ssl/             certificates issue/renew/revoke
    Databases/       database instances, users, password rotation
    Workers/         cron jobs, queue workers (supervisor programs)
    Backups/         backup schedules, storage drivers, restore   (phase 6)
    Monitoring/      agent ingest, metrics buffer, rollups, offline detection
    Notifications/   channels + event subscriptions
    Billing/         plans, limits, Cashier, managed-server pricing & usage
    Platform/        platform settings, feature switches, markup rules
    Audit/           audit log, security events
  Http/
    Controllers/Web/…      thin Inertia controllers
    Controllers/Api/V1/…   thin JSON controllers (Sanctum)
    Controllers/Admin/…    super-admin controllers
    Middleware/            team context, WAF, IP restriction, super-admin
resources/js/
  pages/…  components/…  layouts/…  hooks/…  lib/…  types/…
resources/scripts/        Blade-rendered bash scripts (provision, deploy, nginx…)
```

Each domain module contains, as needed: `Models/`, `Actions/` (single-purpose use cases), `Services/`, `Jobs/`, `Events/`, `Listeners/`, `Policies/`, `Data/` (DTOs), `Enums/`, `Contracts/`, `Repositories/`.

**Repository pattern (as the spec asks), applied with judgement:** each aggregate root (Server, Application, Deployment, Team, Template, DatabaseInstance, Domain) gets a `Contracts\XRepository` interface + `Eloquent\XRepository` implementation bound in the module's service provider. Repositories own non-trivial queries and tenant-scoped lookups; trivial reads inside Actions may use the model directly. Controllers never query; they call Actions.

### 4.2 Multi-tenancy
- Single database, row-level tenancy via `team_id`.
- `BelongsToTeam` trait adds a global scope from the resolved current team + `team_id` auto-fill. Admin and queue contexts bypass explicitly with `withoutTeamScope()`.
- `users.current_team_id`; team switcher in the UI. Users may own and belong to many teams. Personal team created on registration.
- Every policy checks team membership **and** role. Route-model binding is always team-scoped, so `/servers/{id}` of another team returns 404.

### 4.3 RBAC

| Capability | Owner | Admin | Developer | Viewer |
|---|---|---|---|---|
| Billing, delete team, transfer ownership | ✓ | | | |
| Manage members & roles | ✓ | ✓ | | |
| Provider credentials, create/delete servers | ✓ | ✓ | | |
| Create apps, deploy, rollback, env vars, domains, DBs, cron, workers | ✓ | ✓ | ✓ | |
| View everything (env var values masked) | ✓ | ✓ | ✓ | ✓ |

Implemented as an enum `TeamRole` with `can(Permission)` and Laravel policies. API tokens carry Sanctum abilities that are intersected with the user's role.

## 5. Ways to get a server

Three modes. Each mode has an on/off switch in the super-admin **Platform settings**; turning a mode off hides it in the UI and rejects it in the API, but existing servers keep working.

1. **Managed server** — created in the *platform's* provider account. Customer pays provider price + markup (§9.2).
2. **Own provider account** — customer connects their DigitalOcean/Hetzner API token (encrypted). They pay the provider directly; we charge only the subscription.
3. **Bring your own server (BYO IP)** — any Ubuntu 24.04 machine. We generate an SSH keypair and show a one-time command:
   `curl -fsSL https://<platform>/byo/<token>.sh | sudo bash`
   which installs our public key for root and calls back. Token is single-use, expires after 60 min. Then the normal provisioning pipeline runs over SSH. If the customer prefers, they can paste the public key manually and click "Connect".

## 6. Providers

Contract (all drivers implement it, per spec):

```php
interface CloudProvider {
    public function createServer(CreateServerData $data): ProviderServer;
    public function deleteServer(string $providerId): void;
    public function powerOn(string $providerId): void;
    public function powerOff(string $providerId): void;
    public function reboot(string $providerId): void;
    public function resize(string $providerId, string $size): void;
    public function getMetrics(string $providerId): ProviderMetrics;
    public function getServer(string $providerId): ProviderServer;      // status + IPs
    public function listRegions(): Collection;
    public function listSizes(): Collection;                            // incl. hourly/monthly price
    public function uploadSshKey(string $name, string $publicKey): string;
    public function validateCredentials(): bool;
}
```

- `ProviderManager` (Laravel `Manager`) resolves drivers by `ProviderType` enum. A `FakeProvider` driver exists for tests and local dev.
- Launch: **DigitalOcean, Hetzner Cloud**. Later phases: Vultr, Linode, AWS EC2, UpCloud, Oracle Cloud — same contract, no core changes.
- `SyncProviderCatalogJob` runs daily: regions, sizes, provider prices → `provider_sizes` table (used for pricing and the create-server form).
- HTTP clients use Laravel's `Http` with retries, timeouts and rate-limit handling (429 → release job with backoff).

## 7. Server provisioning engine

State machine (`ServerStatus`): `pending → creating → waiting_for_ip → connecting → provisioning → ready`; side states `failed`, `offline`, `suspended`, `deleting`, `deleted`. Every transition is recorded in `server_events` and broadcast on `private-server.{id}`.

Job chain (Laravel `Bus::chain`, queue `provisioning`):
1. `CreateProviderServer` — upload platform SSH key, call `createServer()` with cloud-init that installs only our public key. (Skipped for BYO.)
2. `WaitForServerActive` — polls `getServer()`; `release(15s)` with exponential backoff, max 10 min.
3. `StoreServerAddress` — IPv4/IPv6.
4. `GenerateServerKeys` — per-server ed25519 keypair (phpseclib), private key stored encrypted.
5. `WaitForSsh` — `checkConnection()` until reachable.
6. `RunProvisioningScript` — renders `resources/scripts/provision.sh.blade.php`, uploads, runs with output streamed (line-buffered, throttled to the Reverb channel, persisted to `server_tasks`). Installs: Nginx, PHP 8.4 (+fpm, common extensions), MySQL 8, Redis, Composer, Supervisor, Certbot, Docker + Compose plugin, Git, Node.js 22, PNPM, Bun, PM2, UFW (22/80/443), fail2ban, unattended-upgrades, a non-root `upentra` user with the per-server key, password SSH disabled.
7. `InstallAgent` — metrics agent + per-server ingest token.
8. `MarkServerReady` — status `ready`, notify.

Failure in any step → status `failed`, the failing step and output are shown, "Retry from failed step" available. Each step is idempotent so retries are safe.

## 8. SSH engine

```php
interface SshService {
    public function execute(Server $server, string $command, ?callable $onOutput = null, int $timeout = 300): CommandResult;
    public function runScript(Server $server, string $script, ?callable $onOutput = null, int $timeout = 1800): CommandResult;
    public function upload(Server $server, string $contents, string $remotePath): void;
    public function download(Server $server, string $remotePath): string;
    public function checkConnection(Server $server): bool;
    public function restartService(Server $server, string $service): CommandResult;
    public function readLog(Server $server, string $path, int $lines = 200): string;
}
```

- phpseclib3 `SSH2` + `SFTP`; connection factory loads the decrypted key from `ssh_keys` only in memory.
- Host key pinned on first connection (TOFU) and verified afterwards.
- Per-server Redis lock so two jobs never run conflicting scripts on one server concurrently (deploys of different apps may run in parallel; provisioning/package installs are exclusive).
- Every command execution is logged in `server_tasks` (who, what script, exit code, duration, output capped at 1 MB) — this is the spec's `jobs` table, renamed because Laravel owns `jobs`.
- `FakeSshService` records commands for tests.

## 9. Billing

### 9.1 Subscriptions (Cashier Stripe)

| Plan | Servers | Apps | Deploys / month | Team members | Marketplace |
|---|---|---|---|---|---|
| Free | 1 | 2 | 50 | 1 | ✓ |
| Starter | 3 | 15 | 500 | 3 | ✓ |
| Pro | 15 | unlimited | 5,000 | 10 | ✓ |
| Business | unlimited | unlimited | unlimited | unlimited | ✓ + priority |

Added 2026-11-30 (plan `2026-11-30-plans-pricing-gating-quotas.md`): databases 2 / 10 / 50 / ∞, custom domains 2 / 20 / 100 / ∞, backup schedules 1 / 5 / 25 / ∞, backup retention 7 / 14 / 30 / 90 days, hourly backups Pro+, API access Starter+ with 0 / 3 / 10 / ∞ tokens and 60 / 60 / 120 / 300 requests a minute, IP allowlist Pro+. A banner shows from 80% of a quota and owners get one email per quota a month; at 100% new items are refused with an upgrade prompt. A downgrade never removes, pauses or revokes anything.

Limits live in a `plans` table (editable by super admin), enforced by `PlanLimitGuard` in Actions. Prices are placeholders the super admin sets. Usage (server count, deployment count, bandwidth from agent) is tracked in `usage_records`.

### 9.2 Managed servers & markup
- Super admin connects platform provider accounts (`provider_accounts` with `owner = platform`).
- Daily catalog sync stores provider **cost** per size (hourly + monthly).
- **Markup rules** (`markup_rules`): type `percent` or `fixed`, scope `global` → `provider` → `provider_size` (most specific wins). Super admin edits them in the admin panel with a live preview table "provider cost → markup → customer price".
- The customer's price is **snapshotted onto the server** at creation (`hourly_price`, `monthly_cap`), so later markup or provider changes don't silently reprice running servers.
- Billing: hourly accrual, capped at the monthly price, reported to Stripe as metered usage; charged monthly in arrears on the same invoice as the subscription. Card required before the first managed server.
- Bad-debt protection: Stripe billing threshold (charge early when accrued usage exceeds a configurable amount); on failed payment → 7-day grace → servers powered off (`suspended`) → after a further 14 days deleted, with emails at each step. Durations configurable by super admin.
- Admin revenue view shows: subscription MRR, managed-server revenue, provider cost, gross margin.

## 10. Applications & deployments

### 10.1 Supported app types & detection
Detection (user can override):

| Signal | Type | Runtime on server |
|---|---|---|
| `artisan` + `composer.json` | Laravel | Nginx + PHP-FPM 8.4 |
| `package.json` with `next` | Next.js | `npm run start -- -p $PORT` under PM2, Nginx reverse proxy |
| `package.json` with `react` + Vite/CRA, no server | React (SPA) | build → static files served by Nginx |
| `package.json` with `start` script | Node.js | PM2 (`ecosystem.config.js` generated if missing), Nginx proxy |
| `docker-compose.yml` / `Dockerfile` | Docker | `docker compose up -d`, Nginx proxy to 127.0.0.1 port |
| `index.html` only | Static | Nginx |

Package manager chosen from lockfile (pnpm / bun / yarn / npm). Each proxied app gets a port from 3000–3999 unique per server.

### 10.2 Layout on server — zero-downtime releases
```
/home/upentra/apps/{app-slug}/
  releases/{YYYYMMDDHHMMSS}/
  shared/   (.env, storage/, uploads)
  current -> releases/…   (atomic symlink swap)
```
Keep last 5 releases. **Rollback** = re-point `current` to an older release + reload (no rebuild).

### 10.3 Pipeline engine
Stages (spec): `Queued → Cloning → Installing → Building → Deploying → Testing → Completed | Failed`.

- `Deployment` aggregate with `deployment_stages` rows (status, started/finished, output). Each stage is a class implementing `DeploymentStage` with `run(DeploymentContext)`; a `PipelineFactory` assembles stage lists per app type (strategy pattern).
- Runs on queue `deployments`, one deployment per application at a time (Redis lock); newer queued deploys for the same app supersede older queued ones.
- Output streamed to `private-deployment.{id}` via Reverb, persisted per stage.
- Testing stage = HTTP health check against the app (configurable path, expected 2xx/3xx, 3 retries) **before** the symlink swap for proxied apps (started on a temporary port) and right after swap for PHP apps with automatic rollback on failure.
- Laravel steps (spec): `composer install --no-dev --optimize-autoloader`, `php artisan optimize`, `php artisan migrate --force`, `php artisan storage:link`, `php artisan queue:restart`, reload php-fpm. Steps are editable as a deploy script per app.
- Node: `install`, `build`, `pm2 startOrReload ecosystem.config.js`. Next.js: `install`, `build`, PM2 runs `npm run start`.
- Docker: `docker compose pull/build`, `up -d`, container IDs/ports stored in `containers` metadata.

### 10.4 Source control
- GitHub OAuth (Socialite, scopes `repo admin:repo_hook`), token encrypted per user.
- Repo + branch pickers; per-app deploy key added to the repo; per-app webhook with HMAC secret at `/webhooks/github/{app}`.
- Auto-deploy on push (toggle), deployment history, rollback.
- Public Git URLs supported without OAuth. GitLab and Bitbucket in phase 6 behind a `SourceControlProvider` contract.

### 10.5 Environments & env vars
`environments` (production by default, staging optional) each hold encrypted env vars; written to `shared/.env` at deploy. Values masked for Viewers.

## 11. Other modules

- **Marketplace** — `templates` table: `name, slug, icon, category (CMS, ERP, CRM, Helpdesk, Ecommerce, Analytics, Automation, Dev tools), docker_template (compose YAML with {{VARS}}), environment_variables (JSON: key, label, default, required, generate: password|secret|none), web_port, min_ram_mb, version, is_active`. Seeded with: WordPress, Ghost, Flarum, NocoDB, Appsmith, ERPNext, Mautic, n8n, Chatwoot, Invoice Ninja, Plausible, OpenProject, Directus, Strapi, Penpot, Meilisearch. Installing = render compose → upload → `docker compose up -d` → Nginx proxy → domain/SSL. Super admin CRUDs templates.
- **Domains** — add/remove domains, subdomains; verify via DNS lookup that A/CNAME points to the server; every app also gets a free platform subdomain `{app}-{hash}.<platform-domain>` created via Cloudflare API on the platform's own zone (so freelancers get HTTPS instantly). Customer-side Cloudflare / Route53 automation and wildcard domains in phase 6 (`DnsProvider` contract).
- **SSL** — Let's Encrypt via certbot (HTTP-01) at launch; renew via certbot timer on the server; platform checks expiry daily and alerts 14 days ahead; revoke on domain removal. Wildcard (DNS-01) in phase 6.
- **Databases** — create MySQL databases & users on a server (PostgreSQL installed on demand); password rotation; Redis available. Backups/restore in phase 6.
- **Cron & queue workers** — cron entries managed in the `upentra` crontab; queue workers as Supervisor programs (Laravel `queue:work` / Horizon or any command).
- **Monitoring** — agent posts CPU, RAM, disk, network in/out and process status every 30 s to `/api/agent/metrics`. Ingest writes to a Redis buffer; `FlushMetricsJob` bulk-inserts every 30 s. Raw `server_metrics` kept 48 h (MySQL daily partitions dropped by a job); `server_metric_rollups` at 5 min (30 d) and 1 h (1 y). No heartbeat for 3 min → server `offline` + notification. Graphs with Recharts.
- **Notifications** — Email at launch; Slack, Discord, Telegram in phase 6 behind channel drivers. Events: deployment completed/failed, server offline/online, SSL expiring, payment failed, server suspended.
- **Backups** (phase 6) — schedules, storage drivers S3 / Cloudflare R2 / Backblaze B2, retention 7/14/30/90 days, DB dumps, file archives, app snapshots, restore.

## 12. Delivery phases

| Phase | Contents | Ships |
|---|---|---|
| 0 Foundation | Laravel 13 React starter kit in Docker dev env, CI, design system & app shell, teams + RBAC, audit log, platform settings, super-admin skeleton | Sign up, create team, invite members |
| 1 Servers | Provider contract + DigitalOcean + Hetzner + Fake, own-key mode, managed mode (platform accounts), BYO-IP mode with admin switches, SSH engine, provisioning pipeline, agent + basic metrics | Create & provision real servers |
| 2 Deploy | GitHub, apps (Laravel, Node, React, Next.js, Static, Docker), env vars, pipeline engine with realtime logs, zero-downtime releases, rollback, auto-deploy, domains + platform subdomains, SSL | Push-to-deploy on HTTPS |
| 3 Marketplace | Templates, seed 16 apps, one-click install, admin template CRUD | One-click apps |
| 4 Operate | Databases, cron, queue workers, monitoring graphs + offline detection, email notifications | Day-2 operations |
| 5 Business & launch | Stripe subscriptions + plan limits, managed-server pricing/markup/usage billing, admin panel (users, servers, deployments, revenue, subscriptions, templates, logs, system health), API v1 + OpenAPI docs, security hardening (WAF, IP restrictions, rate limits, security events), production Docker image, deploy scripts, load test | **Public launch** |
| 6 Post-launch | Backups, Cloudflare/Route53 customer DNS, wildcard domains/SSL, GitLab, Bitbucket, Slack/Discord/Telegram, Paddle, Vultr/Linode/AWS/UpCloud/Oracle, Kubernetes manifests + HPA | Full spec |

Each phase gets its own implementation plan (writing-plans) when it starts; this document is the master design.

## 13. Data model (key tables)

All tables: `id` (bigint), `ulid` public identifier used in URLs/API, timestamps. Tenant tables carry `team_id` (indexed, FK).

- `users`, `teams`, `team_members (team_id, user_id, role)`, `team_invitations`, `personal_access_tokens`
- `subscriptions`, `subscription_items` (Cashier), `plans`, `usage_records`
- `platform_settings (key, value json)`, `markup_rules (scope, provider, size_slug, type, value)`
- `provider_accounts (team_id nullable, owner: platform|team, type, credentials encrypted)`, `provider_sizes`, `provider_regions`
- `ssh_keys (server_id, public_key, private_key encrypted, fingerprint)`
- `servers (team_id, provider_account_id, mode: managed|own|byo, status, ip, region, size, hourly_price, monthly_cap, agent_token hash, host_key, …)`, `server_events`, `server_tasks`
- `source_control_accounts`, `applications (team_id, server_id, type, repository, branch, port, deploy_script, auto_deploy, …)`, `environments`, `environment_variables (encrypted)`
- `deployments (application_id, commit, status, triggered_by, release_path)`, `deployment_stages`, `containers`
- `templates`, `template_installs`
- `domains`, `dns_records`, `certificates`
- `database_instances`, `database_users`
- `cron_jobs`, `workers`
- `server_metrics` (partitioned), `server_metric_rollups`
- `notification_channels`, `notification_subscriptions`
- `backups`, `backup_schedules`, `backup_destinations` (phase 6)
- `audit_logs (team_id, user_id, action, subject, ip, user_agent, changes json)`, `security_events`, `ip_restrictions`

Indexes: `(team_id, status)` on servers/applications/deployments, `(application_id, created_at)` on deployments, `(server_id, recorded_at)` on metrics.

## 14. Security
- Encrypted casts for SSH private keys, provider tokens, OAuth tokens, env vars, DB passwords (`APP_KEY` + `APP_PREVIOUS_KEYS` rotation).
- CSRF (Inertia default), Sanctum abilities, rate limiting per route group (login, API, webhooks, agent ingest).
- WAF middleware: request size limits, blocklists, common injection/traversal patterns, bad-bot UA rules; configurable by super admin.
- IP restrictions: optional team allowlist for dashboard and API.
- Audit logs for every mutating action; security events (login failures, 2FA changes, token create/revoke, role changes, provider credential changes) visible to team owners and super admin.
- Shell safety: every value interpolated into a script is `escapeshellarg`-ed; scripts are Blade templates with an `@sh()` escaping directive; no raw user strings concatenated into commands.
- Agent ingest authenticated with per-server token (stored hashed).
- Webhooks verified with HMAC.

## 15. API
- `/api/v1` with Sanctum tokens: servers, applications, deployments, databases, domains, templates (+ actions: deploy, rollback, reboot).
- JSON:API-style resources, cursor pagination, consistent error envelope.
- OpenAPI generated with **Scramble**, published at `/docs/api`.

## 16. Platform operations (the control plane itself)
- **Dev:** `compose.yaml` with app (PHP 8.4-fpm), nginx, mysql, redis, horizon, reverb, scheduler, vite, mailpit.
- **Prod image:** multi-stage Dockerfile (composer + node build → php-fpm/nginx runtime). One image, roles selected by command: `web`, `horizon`, `reverb`, `scheduler`.
- **Launch hosting:** Docker Compose on VPS hosts behind a load balancer, with managed MySQL & Redis recommended. Deploy scripts (zero-downtime, migrations, Horizon terminate).
- **Kubernetes-ready:** stateless processes, config from env, health/readiness endpoints (`/up`, `/ready`), logs to stdout; manifests/Helm in phase 6.
- **CI/CD (GitHub Actions):** Pint, Larastan (level 8), Pest (parallel), ESLint + `tsc`, Vite build, Docker build & push to GHCR, deploy on tag.

## 17. Dashboard design direction

Audience: developers who live in terminals and editors and want a tool that feels precise, fast and honest about what's happening on their servers.

**Concept: "signal line."** The one memorable element is the **deployment track**: the pipeline stages drawn as a horizontal line of stations that light up as each stage runs, with the live log streaming directly beneath it. Everything else stays quiet and dense so the track carries the personality.

**Palette**
| Name | Hex | Role |
|---|---|---|
| Graphite | `#1C232B` | text, sidebar background |
| Mist | `#EEF1F3` | app canvas |
| Paper | `#FFFFFF` | panels, tables |
| Signal Blue | `#2B59C3` | primary actions, links, focus ring |
| Live | `#1E8A5A` | ready / deployed / healthy |
| Caution | `#B7791F` | building / provisioning / warning |
| Halt | `#C23A2B` | failed / offline / destructive |

Dark mode is a first-class theme (Graphite canvas `#151A20`, panels `#1C232B`, same signal colours lifted for contrast). Status colours are used only for status, never as decoration.

**Type**
- UI: **Instrument Sans** (400/500/600), scale 13 / 14 / 16 / 20 / 28 px.
- Logs, commands, IPs, commit SHAs (genuinely code): **IBM Plex Mono** 13 px. Not used for decorative labels.
- Sentence case everywhere; no all-caps eyebrows.

**Layout**
```
┌──────────┬───────────────────────────────────────────────┐
│ Team ▾   │  Servers / web-01                    ⌘K  ◐  👤│
│          ├───────────────────────────────────────────────┤
│ Servers  │  web-01   ● Ready   Hetzner · fsn1 · 4 GB      │
│ Apps     │  [Overview] [Apps] [Databases] [Cron] [Logs]  │
│ Databases│  ┌─────────── CPU / RAM / Disk (24 h) ───────┐ │
│ Domains  │  └───────────────────────────────────────────┘ │
│ Market   │  Apps on this server (table, dense rows)      │
│          │                                               │
│ Settings │                                               │
└──────────┴───────────────────────────────────────────────┘

Deployment view:
  ●━━━━●━━━━●━━━━◐────○────○────○
  Queued Cloning Installing Building Deploying Testing Done
  ┌ live log (Plex Mono, auto-scroll, search) ───────────┐
```
- Left-aligned, tables over card grids for lists of servers/apps/deployments; cards only for genuinely separate objects (marketplace templates).
- Radius by hierarchy: 6 px controls, 10 px panels, none on tables.
- Motion only for the deployment track and state changes the user caused.
- Command palette (⌘K) for jumping to servers/apps and triggering deploys.
- Empty states tell you the next action ("Connect a server to deploy your first app").
- Super-admin uses the same system with a distinct Graphite header band so admins always know they're in the admin area.

## 18. Left to the builder
- Exact PHP extension list, Nginx templates, PM2/ecosystem defaults, Supervisor configs.
- Exact Horizon queue balancing, timeouts and retry counts (within the stated intent).
- Library choices not named here (charts = Recharts, icons = Lucide are suggestions).
- Copy text throughout, following §17's voice.

## 19. Open items for the product owner
1. Platform domain for free app subdomains (e.g. `*.upentra.app`) and that its DNS is on Cloudflare.
2. Plan prices and the default markup percentage (admin-editable; placeholders until set).
3. Where the control plane will be hosted at launch (affects the deploy scripts in phase 5).
