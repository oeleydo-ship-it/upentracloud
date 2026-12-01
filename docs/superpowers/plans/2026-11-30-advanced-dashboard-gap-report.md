# Advanced Cloud Infrastructure Dashboard: gap report and phase plan

Date: 2026-11-30. Source: the "Implementation Prompt: Upentra – Advanced Cloud Infrastructure Dashboard &
Management Features" spec (17 sections). Audited against `main` at f59fb04 plus the uncommitted work in
the shared checkout. Earlier plans (phases 0–5c, plans/quotas) cover parts of this; they are noted where
they apply.

Legend: **Have** = built and wired; **Partial** = exists but short of the spec; **Missing** = not built.

## 1. Dashboard redesign: Phase 1 (built in this pass, see the end of this file)

- Have, before this pass: `DashboardController` + `pages/dashboard.tsx` with project header, Resources /
  Activity / Settings tabs, the first 10 servers and apps as rows, favorites (localStorage, `useFavorites`),
  a per-row dropdown menu, "Move resources", recent deployments and the team audit trail.
- Missing, before this pass: the 4 summary cards with breakdowns, infrastructure health, fleet utilization
  widgets with ranges, a unified resource list (filters, search, sort, pagination, databases in the list) and
  one merged activity feed.

## 2. Server monitoring: Partial

- Have: agent (`resources/scripts/upentra-agent.sh.blade.php`, installed by `AgentInstaller`), authenticated
  ingestion `POST /api/agent/metrics` (`AgentMetricsController`, bearer `ulid.secret`, hashed secret, clock-skew
  guard), Redis buffer + `FlushMetrics`, `RollupMetrics` (5m and 1h), `PruneMetrics`, `CheckHeartbeats`
  (offline/online events + notifications), `MetricSeries` (1h/24h/7d/30d/1y), `GET servers/{server}/metrics`,
  service status (nginx, php-fpm, mysql, redis, supervisor, postgres), server page "insights" tab with charts.
- Stored per sample: CPU %, load1, memory used/total, disk used/total (root only), net rx/tx counters.
- Missing: load5/load15, uptime, OS, core count, process count, per-partition disk, disk IO, swap; a
  dedicated health page; **per-server alert thresholds** (no threshold model, no evaluator job).

## 3. Deployment Center: Partial

- Have: `Deployment` + `DeploymentStage` models, pipeline (clone/install/build/activate/health check),
  blue-green, statuses queued…completed/failed/cancelled, `QueueDeployment` (cancels older queued ones),
  per-app `Cache::lock` in `RunDeployment` (safe concurrency), rollback + redeploy routes, live output over
  Reverb (`DeploymentOutput`, `DeploymentStageChanged`), deployment show page, admin deployments list.
- Missing: a cross-app Deployment Center page with stats (success rate, avg duration), user-facing
  **cancel** of a running deployment, log viewer search / copy / download, duration and triggered-by fields
  shown in a history table across apps.

## 4. Centralized logs: Partial

- Have: per-server log tail over SSH (`ServerActionController::logs`: nginx error/access, php-fpm, mysql,
  syslog), per-app container logs (`AppRuntimeController::logs`), deployment output, team audit log page.
- Missing: docker daemon, supervisor, redis, postgres, queue/worker, reverb logs; a central logs page across
  resources; level/date filters; any stored/indexed log data (everything is a live tail today).

## 5. Notification and alert center: Partial

- Have: `NotificationEvent` (deployment failed/completed, server offline/online, certificate expiring, server
  suspended), per-team subscriptions, email + Slack/Discord/Telegram webhooks (`NotificationChannels`,
  `Notifier`), team notifications page, plan-limit warning emails.
- Missing: in-app notifications (no `notifications` table / bell), SMS, per-project and per-server
  preferences, severity, acknowledge/resolve, alert history, dedupe and throttling, metric-threshold alerts.

## 6. Queue and process manager: Partial

- Have: supervisor `Worker` model, create/update/delete/start/stop/restart/sync, live status
  (`WorkerStatus`), cron jobs with sync; Laravel queue/horizon/reverb toggles per app.
- Missing: a team-wide process page, failed-job visibility per app, restart counts/uptime history.

## 7. Backups: Partial — and one acceptance problem

- Have: destinations (S3/R2/B2, credentials `encrypted:array`), schedules with `retention_days`,
  `RunScheduledBackups`, provider OS snapshots (DigitalOcean/Hetzner), restore job, backups hub page.
- **Problem:** `RunBackupJob` marks a backup `completed` and invents a `storage_path` without dumping or
  uploading anything. This is a simulated feature, which spec §7 and §17 forbid. Fixing it is the first item
  of the backups phase.
- Missing: real dump + upload, checksum verification, retention pruning, archive encryption, a verified
  restore test.

## 8. Security center: Partial

- Have: 2FA + passkeys, login hardening (headers, throttles, session revocation), `SecurityEvent` recorder,
  team IP allowlist (plan-gated), `WebApplicationFirewall` middleware for the panel, UFW + SSH hardening in
  provisioning, API token abilities.
- Missing: a security center page per server (open ports, firewall rules, fail2ban, pending updates, SSH
  keys), security score, team-visible security events.

## 9. File manager: Missing

Nothing exists. Needs SFTP-backed browse/read/edit/upload with path jailing and audit.

## 10. Browser terminal: Partial

- Have: one-shot command consoles (`servers/{server}/console`, `apps/{app}/console`), audited, 30 s timeout.
- Missing: an interactive PTY terminal (websocket relay), session recording/limits.

## 11. Cost analytics: Partial

- Have: `ServerPricing`, `monthly_cost` on servers, `UsageMeter`/`UsageRecord`, `AccrueManagedUsage`,
  `RecordBandwidth`, billing page, admin revenue.
- Missing: per-project cost dashboard comparing actual (provider invoice/usage) and estimated cost, trends.

## 12. Team permissions and audit: Partial

- Have: roles Owner/Admin/Developer/Viewer with a `Permission` enum, policies, team audit log page.
- Missing: an **Operator** role (operate/restart without editing config or billing), audit filters/export.

## 13. PHP / Docker / Cron / DB / SSL / Domain / Git managers, maintenance mode: Partial

- Have: cron manager, database + DB-user manager (MySQL, Postgres install), SSL issuance + renewal check,
  domains (verify, primary, force HTTPS, Cloudflare proxy), Git sources (GitHub/GitLab/Bitbucket), app
  maintenance mode, Docker compose apps (power, containers, logs).
- Missing: PHP version/extension/ini manager, Docker manager for the whole server (images, volumes, prune).

## 14. UI and navigation: Partial

- Have: light blue style, sidebar with Projects dropdown, favorites, profile menu top right, team tab bar.
- Missing: sidebar grouped as Workspace / Infrastructure / Operations / Management / Marketplace. Rule kept
  in this pass: nothing unbuilt is shown as an active module.

## 15. Architecture: Mostly in place

Domains with actions/services/jobs/events/policies, Reverb broadcasting, team scope (`BelongsToTeam`),
metric rollups and pruning, indexes on metric tables. Missing: caching of dashboard aggregates (not needed at
current sizes; see Phase 1 notes), a log/alert retention policy (no stored logs/alerts yet).

## 16–17. Phasing and acceptance

Proposed order after Phase 1 (each phase: plan → TDD → review → browser check):

1. **Phase 2 — Monitoring depth + alerts:** extend the agent (load5/15, uptime, OS, cores, processes,
   partitions, disk IO, swap), server health page, per-server thresholds, alert evaluator job, alerts with
   severity/ack/resolve/dedupe/throttle, in-app notifications (bell).
2. **Phase 3 — Backups made real:** real dump + upload, checksum verification, retention pruning,
   encryption, restore test. (Fixes the simulated `RunBackupJob`.)
3. **Phase 4 — Deployment Center:** cross-app page, stats, cancel, log search/copy/download.
4. **Phase 5 — Centralized logs + process manager.**
5. **Phase 6 — Security center, Operator role, audit filters/export, sidebar regrouping.**
6. **Phase 7 — Cost analytics.**
7. **Phase 8 — File manager, interactive terminal, PHP and Docker managers.**

## Phase 1 — what was built (2026-11-30)

- `App\Domains\Dashboard\Services\DashboardOverview`: summary cards (servers online/offline/other, apps
  running/deploying/failed/stopped, databases on online servers, deployments this month
  succeeded/failed/total), infrastructure health (healthy/degraded/critical with the reasons), the unified
  resource list and the merged activity feed. All counts come from the database; team scoping comes from
  `BelongsToTeam`.
- `App\Domains\Dashboard\Services\FleetUtilization`: CPU, memory, disk and network for the team's servers
  over 1h/24h/7d/30d, built from the stored agent samples and rollups (`MetricSeries`). With no agent data
  the widget says so instead of drawing zeros. Route: `GET dashboard/utilization?range=`.
- App status definitions (there is no stored run state for apps): **running** = latest deployment
  completed, server ready and not in maintenance; **deploying** = latest deployment in progress;
  **failed** = latest deployment failed; **stopped** = never deployed, maintenance mode or server not ready.
- Database health = the database's server is ready (no per-database probe exists yet; Phase 2).
- Resource list: servers, apps and databases in one list, filters All/Servers/Apps/Databases/Running/
  Stopped/Failed, search, sort (name, status, type, newest), 15 per page, favorites, context menu. It is
  filtered in the browser: plan quotas cap how many resources a team can have.
- `moveResources` moved into `App\Domains\Servers\Actions\MoveServersToTeam` so the controller no longer uses
  the `DB` facade (this fixed the failing "controllers do not use the DB facade" arch rule).
