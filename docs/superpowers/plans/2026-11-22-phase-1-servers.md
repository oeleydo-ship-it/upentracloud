# Phase 1 — Servers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A team member can get a server three ways — managed (platform provider account), own provider account (DigitalOcean/Hetzner token) or bring-your-own IP — and watch Upentra provision it over SSH to `ready`, with live output, power actions and a metrics agent reporting in.

**Architecture:** New `Providers` and `Servers` domain modules plus `Ssh` and `Provisioning` modules (spec §4.1). Providers implement one `CloudProvider` contract resolved by a `ProviderManager`. Provisioning is a `Bus::chain` of idempotent step jobs on a long-timeout Redis connection; each SSH run is recorded as a `ServerTask` and its output is streamed to the browser over Reverb. Servers are tenant rows (`BelongsToTeam`, fail-closed scope from phase 0).

**Tech Stack:** Laravel 13, phpseclib 3, Laravel HTTP client (`Http::fake` in tests), Horizon, Reverb + `@laravel/echo-react`, Inertia/React.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md` (§5, §6, §7, §8, §11 Monitoring, §13, §14, §17)

## Global Constraints

- Everything from the phase 0 plan's Global Constraints still applies (PHP 8.4/Laravel 13 in Docker, ULIDs in URLs, sentence-case copy, palette, Larastan 8, `BelongsToTeam` on tenant tables).
- Ubuntu 24.04 LTS only. Provider images: DigitalOcean `ubuntu-24-04-x64`, Hetzner `ubuntu-24.04`.
- Provider types exactly: `digitalocean`, `hetzner`, `fake` (fake only when `app()->environment(['local','testing'])`).
- Server modes exactly: `managed`, `own_provider`, `byo`; each requires its platform switch (`PlatformSettings::serverModes()`) to be on at creation time. Existing servers keep working when a switch is turned off.
- Server statuses exactly (spec §7): `pending, creating, waiting_for_ip, connecting, provisioning, ready, failed, offline, suspended, deleting, deleted`.
- Provisioning stack (spec §7 step 6): Nginx, PHP 8.4 (+fpm), MySQL 8, Redis, Composer, Supervisor, Certbot, Docker + Compose plugin, Git, Node.js 22, PNPM, Bun, PM2, UFW (22/80/443), fail2ban, unattended-upgrades, user `upentra`, password SSH disabled.
- Secrets (private keys, provider tokens, agent tokens) are never logged, never sent to the browser, never stored unencrypted/unhashed. Every value interpolated into a shell script goes through `@sh()` (escapeshellarg).
- Long jobs run on queue connection `redis-long` (`retry_after` 3700) with queues `provisioning` and `ssh`; job `timeout` ≤ 3600.
- Permissions: create/delete/power servers and manage provider accounts need `Permission::ManageServers` / `Permission::ManageProviders`; viewing needs `ViewResources`.
- Managed servers store the provider cost snapshot (`hourly_cost`, `monthly_cost`); customer pricing/markup and billing are phase 5 — until then managed creation is controlled only by the platform switch.

## Review Focus

1. A server name or any user-supplied value containing shell metacharacters (`'; rm -rf / #`, `$(id)`, newlines) must never execute on the server — every script value is escaped. → test in Task 7.
2. A provider API 429/5xx or a worker crash mid-create must not create a second VM: `CreateProviderServer` is idempotent (skips when `provider_server_id` is set) and retries with backoff. → test in Task 8.
3. A mode switched off after servers exist: creating in that mode is refused with a clear message, existing servers still show and act. → test in Task 9.
4. An agent token for server A cannot post metrics for server B; tokens for deleted servers are rejected. → test in Task 11.
5. Another team's server ULID returns 404 on show/actions, and its broadcast channel is unauthorised. → tests in Tasks 9 and 12.

---

## File structure

```
app/Domains/Providers/
  Contracts/CloudProvider.php            Enums/ProviderType.php, ProviderServerStatus.php
  Data/CreateServerData.php ProviderServer.php ProviderRegion.php ProviderSize.php ProviderMetrics.php
  Drivers/DigitalOceanProvider.php HetznerProvider.php FakeProvider.php
  Exceptions/ProviderException.php ProviderRateLimited.php
  Models/ProviderAccount.php ProviderRegion.php ProviderSize.php
  Repositories/ProviderAccountRepository.php
  Jobs/SyncProviderCatalog.php
  ProviderManager.php ProvidersServiceProvider.php
app/Domains/Ssh/
  Contracts/SshService.php  Data/CommandResult.php  Services/PhpseclibSshService.php
  Testing/FakeSshService.php  KeyGenerator.php  Exceptions/SshException.php HostKeyMismatch.php
  SshServiceProvider.php
app/Domains/Servers/
  Enums/ServerMode.php ServerStatus.php ServerTaskStatus.php
  Models/Server.php SshKey.php ServerEvent.php ServerTask.php ServerMetric.php
  Actions/CreateServer.php RebootServer.php PowerServer.php DeleteServer.php
  Events/ServerStatusChanged.php ServerTaskOutput.php
  Policies/ServerPolicy.php  ServersServiceProvider.php
app/Domains/Provisioning/
  Steps/ProvisioningStep.php (abstract job) CreateProviderServer.php WaitForServerActive.php
        WaitForSsh.php RunProvisioningScript.php InstallAgent.php MarkServerReady.php
  ProvisioningPipeline.php  ScriptRenderer.php  TaskRunner.php
app/Domains/Monitoring/
  Http/AgentMetricsController.php  Jobs/FlushMetrics.php PruneMetrics.php  MetricsBuffer.php
resources/scripts/provision.sh.blade.php install-agent.sh.blade.php byo-bootstrap.sh.blade.php upentra-agent.sh.blade.php
app/Http/Controllers/Servers/*  Teams/ProviderAccountController.php  Admin/PlatformProviderController.php  ByoController.php
resources/js/pages/servers/{index,create,show}.tsx  teams/providers.tsx  admin/providers.tsx
resources/js/components/upentra/{provisioning-steps,task-log}.tsx
docker/sshd/Dockerfile  tests/Support/ssh/test_ed25519{,.pub}  tests/Support/fixtures/{digitalocean,hetzner}/*.json
```

---

### Task 1: Servers schema, enums and models

**Files:** migrations `create_provider_tables` (provider_accounts, provider_regions, provider_sizes), `create_servers_tables` (servers, ssh_keys, server_events, server_tasks, server_metrics); `app/Domains/Servers/{Enums,Models}/*`, `app/Domains/Providers/{Enums,Models}/*`; `tests/Unit/Servers/ServerStatusTest.php`, `tests/Feature/Servers/ServerModelTest.php`; remove the `BelongsToTeam` ignore from `phpstan.neon`.

**Interfaces — Produces:**
- `provider_accounts(id, ulid, team_id nullable FK cascade, type, name, credentials text encrypted, last_validated_at, timestamps)`; `team_id null` = platform account. Model `ProviderAccount` (not `BelongsToTeam`; reached only via `ProviderAccountRepository`), cast `credentials` → `encrypted:array`, `$hidden = ['credentials']`, `isPlatform(): bool`.
- `provider_regions(id, provider_type, slug, name, available bool, unique[provider_type,slug])`; `provider_sizes(id, provider_type, slug, name, cpus, memory_mb, disk_gb, price_hourly decimal(10,5), price_monthly decimal(10,2), currency char3, regions json, available bool, unique[provider_type,slug])`.
- `servers(id, ulid, team_id, provider_account_id nullable nullOnDelete, mode, provider_type nullable, provider_server_id nullable, name, region nullable, size nullable, status, ipv4 nullable, ipv6 nullable, ssh_port default 22, host_key_fingerprint nullable, agent_token_hash nullable, byo_token_hash nullable, byo_token_expires_at nullable, failed_step nullable, failure_reason text nullable, hourly_cost decimal nullable, monthly_cost decimal nullable, provisioned_at, last_seen_at, timestamps, softDeletes)`, index `[team_id, status]`, unique `[provider_type, provider_server_id]`.
- `ssh_keys(id, server_id unique FK cascade, public_key text, private_key text encrypted, fingerprint)`; `server_events(id, server_id, from_status nullable, to_status, message nullable, created_at)`; `server_tasks(id, ulid, server_id, user_id nullable, name, status, exit_code nullable, output longtext, started_at, finished_at, timestamps)`; `server_metrics(id, server_id, recorded_at, cpu_percent, load1, memory_used_mb, memory_total_mb, disk_used_gb, disk_total_gb, net_rx_bytes bigint, net_tx_bytes bigint)` index `[server_id, recorded_at]`.
- `enum ServerStatus: string` with `canTransitionTo(self $to): bool`, `isTerminal()`, `label()`; allowed transitions: pending→creating|connecting|deleting, creating→waiting_for_ip|failed|deleting, waiting_for_ip→connecting|failed|deleting, connecting→provisioning|failed|deleting, provisioning→ready|failed|deleting, ready→offline|suspended|deleting|provisioning, offline→ready|deleting, suspended→ready|deleting, failed→creating|connecting|provisioning|deleting, deleting→deleted|failed.
- `enum ServerMode: string { Managed='managed'; OwnProvider='own_provider'; Byo='byo'; }`; `enum ProviderType: string { DigitalOcean='digitalocean'; Hetzner='hetzner'; Fake='fake'; label(); }`; `enum ServerTaskStatus { Pending, Running, Finished, Failed, TimedOut }`.
- `Server` uses `BelongsToTeam, HasPublicUlid, SoftDeletes`; `transitionTo(ServerStatus $to, ?string $message = null): void` (throws `InvalidArgumentException` on a disallowed move, writes `server_events`, dispatches `ServerStatusChanged`); relations `sshKey(): HasOne`, `events(): HasMany`, `tasks(): HasMany`, `providerAccount(): BelongsTo`, `latestMetric(): HasOne`.

- [ ] **Step 1: Write failing tests** — `ServerStatusTest` (dataset of allowed/disallowed transitions incl. `ready→creating` false, `deleted→anything` false); `ServerModelTest`: `transitionTo` writes an event row and fires `ServerStatusChanged` (Event::fake([ServerStatusChanged::class]) only); disallowed transition throws and writes nothing; `ProviderAccount` credentials are encrypted at rest (`DB::table('provider_accounts')->value('credentials')` does not contain the token) and absent from `toArray()`; `SshKey` private key encrypted at rest; servers of another team invisible via scope.
- [ ] **Step 2: Run** `bin/dev test --filter="ServerStatus|ServerModel"` — Expected: FAIL.
- [ ] **Step 3: Implement migrations, enums, models; drop the phpstan `trait.unused` ignore.**
- [ ] **Step 4: Run** — Expected: PASS; `phpstan` OK.
- [ ] **Step 5: Commit** — `feat(servers): servers and provider schema, status machine`

---

### Task 2: Provider contract, manager and fake driver

**Files:** `app/Domains/Providers/{Contracts,Data,Drivers/FakeProvider.php,Exceptions,ProviderManager.php,ProvidersServiceProvider.php}`; `tests/Unit/Providers/FakeProviderTest.php`, `tests/Feature/Providers/ProviderManagerTest.php`.

**Interfaces — Produces:**
- `interface CloudProvider` — exactly spec §6 methods: `createServer(CreateServerData): ProviderServer`, `deleteServer(string)`, `powerOn(string)`, `powerOff(string)`, `reboot(string)`, `resize(string $id, string $size)`, `getMetrics(string): ProviderMetrics`, `getServer(string): ProviderServer`, `listRegions(): Collection<ProviderRegion>`, `listSizes(): Collection<ProviderSize>`, `uploadSshKey(string $name, string $publicKey): string`, `validateCredentials(): bool`.
- `final readonly class CreateServerData(string $name, string $region, string $size, string $userData, array $labels = [])`; `ProviderServer(string $id, ProviderServerStatus $status, ?string $ipv4, ?string $ipv6)`; `enum ProviderServerStatus { Provisioning, Active, Off, Unknown }`; `ProviderRegion(string $slug, string $name, bool $available)`; `ProviderSize(string $slug, string $name, int $cpus, int $memoryMb, int $diskGb, string $priceHourly, string $priceMonthly, string $currency, list<string> $regions)`; `ProviderMetrics(?float $cpuPercent, ?int $memoryUsedMb)`.
- `ProviderException` (wraps HTTP errors, never includes the token), `ProviderRateLimited extends ProviderException { public int $retryAfter; }`.
- `ProviderManager::for(ProviderAccount $account): CloudProvider`, `::forType(ProviderType, array $credentials): CloudProvider`; refuses `fake` outside local/testing.
- `FakeProvider`: in-memory state shared through the container (`FakeProvider::$servers`), `createServer` returns `Provisioning` then `getServer` returns `Active` with IP `203.0.113.10` after one poll; `failNextCreate(ProviderException)` helper for tests.

- [ ] **Step 1: Failing tests** — fake create→get transitions; manager resolves by type; `fake` refused in production env (`app()->detectEnvironment(fn () => 'production')`).
- [ ] **Step 2–4:** run (FAIL) → implement → run (PASS).
- [ ] **Step 5: Commit** — `feat(providers): cloud provider contract, manager and fake driver`

---

### Task 3: DigitalOcean driver

**Files:** `Drivers/DigitalOceanProvider.php`; fixtures `tests/Support/fixtures/digitalocean/{droplet-create,droplet-new,droplet-active,regions,sizes,account}.json`; `tests/Feature/Providers/DigitalOceanProviderTest.php`.

**Interfaces:** base `https://api.digitalocean.com/v2`, `Authorization: Bearer {token}`, timeout 20s, `retry(2, 500)` on connection errors only. `createServer` → `POST /droplets {name, region, size, image: "ubuntu-24-04-x64", user_data, tags: ["upentra"], ipv6: true}`; status map `new→Provisioning, active→Active, off→Off`; IPv4 = `networks.v4[type=public].ip_address`. Power → `POST /droplets/{id}/actions {type: power_on|power_off|reboot}`; resize `{type: resize, size, disk: false}`; `listSizes` from `/sizes?per_page=200` (`price_hourly`, `price_monthly`, `memory`, `vcpus`, `disk`, `regions`, `available`), currency `USD`; `validateCredentials` = `GET /account` 200. HTTP 429 → `ProviderRateLimited(retryAfter from ratelimit-reset or 30)`; 401 → `ProviderException('The DigitalOcean token was rejected. Check it has read and write scope.')`.

- [ ] **Step 1: Failing tests** with `Http::fake()` + fixtures: request body/headers asserted (`Http::assertSent`), status/IP mapping, 429 → `ProviderRateLimited`, 401 message, token never appears in exception message.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(providers): DigitalOcean driver`

---

### Task 4: Hetzner Cloud driver

**Files:** `Drivers/HetznerProvider.php`; fixtures `tests/Support/fixtures/hetzner/{server-create,server-initializing,server-running,locations,server-types}.json`; `tests/Feature/Providers/HetznerProviderTest.php`.

**Interfaces:** base `https://api.hetzner.cloud/v1`, bearer token. `createServer` → `POST /servers {name, server_type, location, image: "ubuntu-24.04", user_data, labels: {managed_by: "upentra"}}`; status map `initializing|starting→Provisioning, running→Active, off→Off`; IPv4 `public_net.ipv4.ip`, IPv6 `public_net.ipv6.ip`. Power → `POST /servers/{id}/actions/{poweron|poweroff|reboot}`; resize → `/actions/change_type {server_type, upgrade_disk: false}`; sizes from `/server_types` — price = first `prices[]` entry's `price_hourly.gross`/`price_monthly.gross`, regions = locations in `prices[]`, currency `EUR`, `memory` GB→MB, `disk` GB; regions from `/locations`; validate = `GET /servers?per_page=1`. Same 429/401 handling as Task 3 (401 copy names Hetzner).

- [ ] Steps 1–5 as Task 3. Commit — `feat(providers): Hetzner Cloud driver`

---

### Task 5: Provider accounts and catalog sync

**Files:** `Repositories/ProviderAccountRepository.php`, `Jobs/SyncProviderCatalog.php`, `app/Http/Controllers/Teams/ProviderAccountController.php`, `app/Http/Controllers/Admin/PlatformProviderController.php`, routes; `routes/console.php` schedule; tests `tests/Feature/Providers/ProviderAccountsTest.php`, `CatalogSyncTest.php`.

**Interfaces — Produces:**
- `ProviderAccountRepository`: `forTeam(Team): Collection`, `findForTeam(Team, string $ulid): ?ProviderAccount`, `platform(): Collection`, `platformFor(ProviderType): ?ProviderAccount`, `createForTeam(Team, ProviderType, string $name, string $token): ProviderAccount`, `createPlatform(ProviderType, string $name, string $token): ProviderAccount` — both call `validateCredentials()` first and throw `ValidationException(['token' => 'That token was rejected by {Provider}.'])` on failure.
- Routes: `GET/POST /teams/{team}/providers`, `DELETE /teams/{team}/providers/{account}` (ManageProviders; refuses with "Delete or move the servers using this account first." while servers reference it); `GET/POST /admin/providers`, `DELETE /admin/providers/{account}`, `POST /admin/providers/sync`.
- `SyncProviderCatalog(ProviderType)` job: upserts regions/sizes from any account of that type (platform first), marks missing ones `available=false`; scheduled daily 03:00 per type; dispatched after the first account of a type is created. Audit: `provider_account.created|deleted`.

- [ ] **Step 1: Failing tests** — team owner adds a DO token (Http faked) → stored encrypted, listed without token; invalid token → error `token`; developer → 403; non-member → 404; platform account only by super admin; another team's account ULID → 404; catalog sync upserts prices and marks removed sizes unavailable; delete blocked while a server uses it.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(providers): provider accounts and catalog sync`

---

### Task 6: SSH engine

**Files:** `composer require phpseclib/phpseclib:^3.0`; `app/Domains/Ssh/*`; `docker/sshd/Dockerfile`, compose service `sshd` (profile `testing`), `tests/Support/ssh/test_ed25519{,.pub}`; tests `tests/Unit/Ssh/KeyGeneratorTest.php`, `tests/Feature/Ssh/FakeSshServiceTest.php`, `tests/Integration/Ssh/PhpseclibSshServiceTest.php` (group `integration`, skipped unless `SSH_TEST_HOST` set).

**Interfaces — Produces:**
- `KeyGenerator::ed25519(string $comment): array{public: string, private: string, fingerprint: string}` (OpenSSH formats, SHA256 fingerprint).
- `interface SshService` exactly spec §8: `execute(Server, string $command, ?callable $onOutput = null, int $timeout = 300): CommandResult`, `runScript(Server, string $script, ?callable $onOutput = null, int $timeout = 1800): CommandResult`, `upload(Server, string $contents, string $remotePath): void`, `download(Server, string $remotePath): string`, `checkConnection(Server): bool`, `restartService(Server, string $service): CommandResult`, `readLog(Server, string $path, int $lines = 200): string`.
- `final readonly class CommandResult(int $exitCode, string $output, bool $timedOut)` with `successful(): bool`.
- `PhpseclibSshService`: connects as `root` to `ipv4:ssh_port` with the decrypted key; **TOFU host key**: first connect stores `host_key_fingerprint`, later mismatch throws `HostKeyMismatch` ("The server's identity changed. Reconnect it from the server page if you rebuilt it."); `runScript` uploads to `/root/.upentra/{uuid}.sh` and runs `bash -lc` with `set -euo pipefail`, deleting it after; per-server `Cache::lock("ssh:{$id}", 3600)` for `runScript` (exclusive), none for `execute`.
- `FakeSshService` (bound in tests via `SshService::fake()` helper on the provider): records `commands`/`scripts`/`uploads`, `respondTo(string $pattern, CommandResult)`, `failConnections()`, `assertRan(string $needle)`.

- [ ] **Step 1: Failing tests** — key generator returns parseable keys with matching fingerprint; fake records and scripted responses; integration test (local only): connect, `execute('echo hi')`, upload/download round-trip, host key pinned then mismatch detected after changing stored fingerprint, exit codes propagate, timeout flagged.
- [ ] **Step 2–4:** FAIL → implement → PASS (`bin/dev test`; integration: `docker compose --profile testing up -d sshd` then `SSH_TEST_HOST=sshd bin/dev test --group=integration`).
- [ ] **Step 5: Commit** — `feat(ssh): phpseclib SSH engine with host key pinning`

---

### Task 7: Provisioning scripts

**Files:** `ScriptRenderer.php` (Blade `@sh` directive), `resources/scripts/{provision,install-agent,byo-bootstrap,upentra-agent}.sh.blade.php`; `tests/Feature/Provisioning/ScriptRendererTest.php`.

**Interfaces — Produces:** `ScriptRenderer::render(string $script, array $data): string` (views from `resources/scripts`, namespace `scripts`, `@sh($value)` → `escapeshellarg`, output starts with `#!/usr/bin/env bash` + `set -euo pipefail`). `provision.sh` installs the Global Constraints stack idempotently (`apt-get install -y`, guard files under `/root/.upentra/`), creates `upentra` (sudo NOPASSWD, same authorized key), disables `PasswordAuthentication`, sets `PermitRootLogin prohibit-password`, enables UFW 22/80/443, prints `::step:: <name>` markers per section. `install-agent.sh` writes `/usr/local/bin/upentra-agent` + systemd service/timer (30 s) with the agent token in `/etc/upentra/agent.env` (0600). `byo-bootstrap.sh` appends the platform public key to `/root/.ssh/authorized_keys` (once) and POSTs to the ready URL.

- [ ] **Step 1: Failing tests** — rendered provision script contains each package of the stack and `::step::` markers; a server name `x'; rm -rf / #` and `$(id)` appear only inside single quotes (assert exact escaped form); agent token written only to the 0600 env file, never echoed; scripts pass `bash -n` syntax check (run `bash -n` on rendered output via `Process`).
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(provisioning): provisioning, agent and BYO scripts`

---

### Task 8: Provisioning pipeline and live output

**Files:** `config/queue.php` (`redis-long`), `config/horizon.php` (supervisor `long`: queues `provisioning, ssh`, timeout 3600); `app/Domains/Provisioning/{Steps/*,ProvisioningPipeline.php,TaskRunner.php}`, `app/Domains/Servers/Events/*`; tests `tests/Feature/Provisioning/PipelineTest.php`, `TaskRunnerTest.php`.

**Interfaces — Produces:**
- `ProvisioningPipeline::start(Server): void` and `::retry(Server): void` (restarts at `failed_step`); step order `CreateProviderServer, WaitForServerActive, WaitForSsh, RunProvisioningScript, InstallAgent, MarkServerReady` (BYO starts at `WaitForSsh`; keys are generated by `CreateServer` — see ruling). Step names are their `class-basename` in kebab case (`create-provider-server`, …).
- `abstract class ProvisioningStep implements ShouldQueue` — connection `redis-long`, queue `provisioning`, `tries` 1 (steps that poll set their own), `failed(Throwable)` → `transitionTo(failed)`, `failed_step`, `failure_reason` (sanitised, no secrets).
- `CreateProviderServer`: **idempotent** (no-op when `provider_server_id` set); stores id before anything else; on `ProviderRateLimited` → `release($e->retryAfter)` (tries 5).
- `WaitForServerActive`: polls `getServer`, `release(min(15 * attempt, 60))`, gives up after 10 min → failed "The provider didn't start the server within 10 minutes."
- `TaskRunner::run(Server, string $name, string $script, ?User $by): ServerTask` — creates `ServerTask`, streams output in ≤4 KB chunks every ≥1 s via `ServerTaskOutput` (ShouldBroadcastNow, channel `private-servers.{ulid}`), appends to `output` capped at 1 MB (keeps the tail), sets status/exit code.
- Events: `ServerStatusChanged(server ulid, status, step)` and `ServerTaskOutput(server ulid, task ulid, chunk)` on `PrivateChannel("servers.{$ulid}")`; channel auth in `routes/channels.php`: user belongs to the server's team.

- [ ] **Step 1: Failing tests** (FakeProvider + FakeSshService, queue `sync`): own-provider server goes `pending→…→ready` with `server_events` in order and agent token hash set; second dispatch of `CreateProviderServer` after `provider_server_id` is set does not call `createServer` again; `ProviderRateLimited` releases instead of failing; failing provisioning script (exit 1) → `failed`, `failed_step = run-provisioning-script`, output kept; `retry()` resumes at that step (create not called again); `TaskRunner` caps output at 1 MB and broadcasts chunks (`Event::fake([ServerTaskOutput::class])`); channel auth: other team's user denied.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(provisioning): provisioning pipeline with live task output`

---

### Task 9: Creating servers (three modes)

**Files:** `Actions/CreateServer.php`, `Policies/ServerPolicy.php`, `app/Http/Controllers/Servers/ServerController.php` (index, create, store, show), `app/Http/Controllers/ByoController.php`, `Http/Requests/Servers/StoreServerRequest.php`, routes; tests `tests/Feature/Servers/CreateServerTest.php`, `ByoServerTest.php`, `ServerAccessTest.php`.

**Interfaces — Produces:**
- `CreateServer::handle(Team, User $by, ServerMode, array $input): Server` — input: managed/own → `name, provider_account (ulid, own only), region, size`; byo → `name, ipv4, ssh_port?`. Checks: mode switch on (else `ValidationException(['mode' => 'This way of adding servers is turned off right now.'])`), own account belongs to the team, managed requires a platform account of the chosen type, region/size exist and are available in the catalog. Generates the server keypair immediately (cloud-init injects it; BYO shows it). Snapshots `hourly_cost`/`monthly_cost` from `provider_sizes` for managed/own. Dispatches the pipeline (managed/own) or issues a BYO token (byo). Audit `server.created`.
- Name rule: `required, max:63, regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/` (hostname-safe), unique per team (ignoring deleted).
- BYO: `byo_token` = 40 random chars (stored hashed, 60 min); `GET /byo/{token}.sh` (public, `throttle:20,1`) renders `byo-bootstrap.sh` or 404 if expired/used; `POST /byo/{token}/ready` (public, throttle) marks used, verifies the request IP equals `ipv4` (else 422 "Run the command on the server you added."), transitions `pending→connecting` and starts the pipeline at `WaitForSsh`. A "Check connection" button (`POST /servers/{server}/connect`) does the same for users who added the key by hand.
- `ServerPolicy`: `viewAny/view` (ViewResources + same team, else 404 via scope), `create/delete/power` (ManageServers).
- Pages receive: create → `modes` (switches + whether a platform account exists per type), `providerAccounts` (team's own), `catalog` (`regions[]`, `sizes[]` with monthly cost per type), show → `server`, `steps` (name + state), `tasks` (latest 5 with output), `byoCommand` (only while pending, only for ManageServers), `latestMetric`.

- [ ] **Step 1: Failing tests** — own-provider create dispatches pipeline (Bus::fake) and snapshots cost; managed create uses platform account; mode switched off → error `mode` (Review Focus 3) and existing server still viewable; region/size not in catalog → error; account of another team → 404/validation; name with spaces/uppercase → error; developer → 403; BYO: script served once, contains the public key (and no private key), expired token → 404, ready from wrong IP → 422, ready from right IP → `connecting` + pipeline from `WaitForSsh`; another team's server show → 404.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(servers): create managed, own-provider and BYO servers`

---

### Task 10: Server actions — reboot, power, delete, retry

**Files:** `Actions/{RebootServer,PowerServer,DeleteServer}.php`, `Jobs/DeleteProviderServer.php`, controller methods + routes (`POST /servers/{server}/reboot`, `/power-off`, `/power-on`, `/retry`, `DELETE /servers/{server}`); `tests/Feature/Servers/ServerActionsTest.php`.

**Interfaces:** managed/own power actions go through `CloudProvider`; BYO reboot via `SshService::execute('shutdown -r now')`, BYO power off/on not offered (422 "Power controls need a provider. Reboot works over SSH."). Delete: managed/own → `deleting` + `DeleteProviderServer` job (provider 404 treated as already gone) → `deleted` + soft delete; BYO → "Disconnect" = `deleted` + soft delete immediately (nothing removed on the machine; copy says so). `retry` only from `failed`. All audited (`server.rebooted`, `server.powered_off`, `server.powered_on`, `server.deleted`, `server.provisioning_retried`).

- [ ] **Step 1: Failing tests** — each action calls the fake provider / fake SSH; developer → 403; delete of provider-404 server still completes; retry from non-failed → 422; actions on another team's server → 404.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(servers): reboot, power, delete and retry`

---

### Task 11: Metrics agent ingest

**Files:** `app/Domains/Monitoring/*`, `routes/api.php` (`POST /api/agent/metrics`), scheduler entries; tests `tests/Feature/Monitoring/AgentMetricsTest.php`.

**Interfaces:** agent token format `{server_ulid}.{40 random}`; server stores `sha256` of the secret part. `AgentMetricsController` resolves the server by ULID **with team scope bypassed**, checks `hash_equals`, rejects deleted/soft-deleted servers (401), validates payload (`cpu_percent 0–100, load1 ≥0, memory_used_mb, memory_total_mb, disk_used_gb, disk_total_gb, net_rx_bytes, net_tx_bytes`, `recorded_at` within ±5 min else server time), pushes to `MetricsBuffer` (Redis list `metrics:buffer`), updates `last_seen_at` (at most once per 30 s). Rate limit `throttle:agent` = 6/min per server ULID. `FlushMetrics` (scheduled every 30 s, `withoutOverlapping`) bulk-inserts up to 5,000 buffered rows per run. `PruneMetrics` daily deletes `server_metrics` older than 48 h.

- [ ] **Step 1: Failing tests** — valid token stores metric after flush; token for server A with server B's ULID → 401 (Review Focus 4); deleted server's token → 401; malformed payload → 422; 7th call in a minute → 429; prune removes >48 h rows only.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5: Commit** — `feat(monitoring): agent metrics ingest, buffer and pruning`

---

### Task 12: Servers UI with live provisioning

**Files:** `resources/js/pages/servers/{index,create,show}.tsx`, `teams/providers.tsx`, `admin/providers.tsx`, `components/upentra/{provisioning-steps,task-log}.tsx` (+ tests), enable "Servers" in `app-sidebar.tsx`, dashboard "Add server" → `/servers/create`, admin nav link; `tests/Feature/Servers/ServerPagesTest.php`.

**Interfaces — Produces:**
- `<ProvisioningSteps steps: {key, label, state: 'pending'|'running'|'done'|'failed'}[] />` — vertical list reusing DeploymentTrack tokens; failed step shows "Retry from this step" for ManageServers.
- `<TaskLog lines: string[] live?: boolean />` — IBM Plex Mono, auto-scroll unless the user scrolled up, `aria-live="polite"` off while streaming fast (announces only completion).
- `servers/show` subscribes with `useEcho(\`servers.${ulid}\`, ['.ServerStatusChanged', '.ServerTaskOutput'], …)` and appends chunks; on `ServerStatusChanged` reloads `server`/`steps` props (`router.reload({ only: [...] })`).
- `servers/create`: step 1 choose a way (only enabled modes; disabled ones hidden; if none, EmptyState "Adding servers is turned off. Contact support."), step 2 form (managed/own: provider account → region → size table with monthly price; byo: name + IP), submit → show page. BYO show page displays the one-line command with Copy button and "Waiting for your server to call in…" state.
- `servers/index`: table (name, status dot, way, provider · region, IPv4, created) + EmptyState linking to create.

- [ ] **Step 1: Failing tests** — Vitest: ProvisioningSteps marks the failed step and renders retry only when `canRetry`; TaskLog renders lines and keeps scroll pinned; PHP: index/create/show render with expected props and never include `private_key`, `credentials`, `agent_token_hash`, `byo_token_hash` (assert JSON of page props), create page hides disabled modes.
- [ ] **Step 2–4:** FAIL → implement → PASS; `pnpm run check`, `types:check`, build.
- [ ] **Step 5: Visual check** in the browser pane: create a server with the `fake` provider (local) and watch it reach Ready with live output; BYO page shows the command; light/dark/375 px.
- [ ] **Step 6: Commit** — `feat(ui): servers list, create wizard and live provisioning view`

---

### Task 13: Phase 1 verification

- [ ] `bin/dev test --parallel`, Larastan, Pint, `pnpm run check`, `types:check`, `pnpm run test`, `pnpm run build` — all green.
- [ ] Integration: `SSH_TEST_HOST=sshd bin/dev test --group=integration` against the sshd container — green.
- [ ] Manual: start Horizon (`docker compose --profile workers up -d`), create a fake-provider server end to end in the browser; confirm Horizon shows the `long` supervisor.
- [ ] Final whole-branch review (fresh reviewer), fix Critical/Important with RED→GREEN tests, commit.

## Rulings made while planning

- Per-server keys are generated at creation (before the VM exists) and injected via cloud-init `ssh_authorized_keys`, instead of spec §7's order (key after IP) — avoids a shared platform key and provider key-list clutter; `uploadSshKey` stays on the contract for later use. Cost if wrong: none to the customer; simpler secret model.
- The platform keeps managing servers as `root` with key-only login (`PermitRootLogin prohibit-password`), like Forge; `upentra` is the deploy user.
- `ProviderAccount` is not a `BelongsToTeam` model (platform accounts have `team_id = null`); all access goes through `ProviderAccountRepository` with explicit team filters.
- Real-provider tests use recorded JSON fixtures with `Http::fake`; live API smoke tests need real tokens and are left to the product owner.
- The SSH integration test runs locally against a Docker sshd container with a committed test-only key; CI runs unit/feature tests only until a self-built sshd service is added.
