# Phase 4 — Operate Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Day-2 operations on a team's servers:
- Create MySQL and PostgreSQL databases and users, and rotate passwords.
- Schedule cron jobs and run queue workers, with Laravel presets.
- See CPU, memory, disk and network graphs.
- Be told by email when a deploy fails, a server goes offline or comes back, or a certificate is about to expire.

**Architecture:**
- **New domain modules:** `Databases`, `Scheduling` (cron + workers) and `Notifications`. `Monitoring` (phase 1) gains rollups, graphs and heartbeat checks.
- **Server changes:** every change on a server is a rendered root script run through the phase 1 SSH engine as a `ServerTask`, so it shows up in the server's activity log.
- **Secrets on servers:** passwords travel only inside scripts uploaded over SFTP and are never echoed.
- **Desired state:** the database tables are the desired state.
  - The crontab block and Supervisor programs are re-rendered from them in full on every change (idempotent sync).
  - Databases and users are changed with idempotent SQL (`IF NOT EXISTS` / `IF EXISTS`).
- **Notifications:** Laravel notifications on the `notifications` queue, sent to per-team email channels. Each channel points at a team member, so no unverified address is ever mailed.

**Tech Stack:** Laravel 13, phase 1 `SshService` / `ScriptRenderer` / `TaskRunner`, `dragonmantank/cron-expression` (ships with Laravel), Recharts (new frontend dependency, named in spec §18), Laravel Notifications (mail), React + Inertia.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md`: §11 Databases, Cron & queue workers, Monitoring, Notifications; §12 phase 4; §13 tables; §14; §17.

**Open review findings, deferred by the product owner (to be fixed later):**
- `docs/superpowers/reviews/2026-11-22-phase-2-review.md`. Its I4 (php-fpm can't write Laravel storage) also affects the Laravel queue-worker and scheduler presets here: they run as `upentra` and are unaffected, but the web side still is.
- `docs/superpowers/reviews/2026-11-22-phase-3-review.md` (minors).

## Global Constraints

- **Phase 0–3 rules still apply:** Docker-only PHP, ULIDs in URLs, fail-closed `BelongsToTeam` (with explicit bypass in jobs), `@sh()` for every script value, secrets never logged, serialized or sent to Viewers, Larastan level 8, sentence-case copy.
- **Permissions:** existing `Permission::ManageDatabases` covers databases. Cron jobs and workers use `ManageServers`. Viewers see everything except passwords.
- **Names:**
  - Database and user names match `^[a-z][a-z0-9_]{0,31}$`.
  - Refuse reserved names: `mysql`, `sys`, `information_schema`, `performance_schema`, `postgres`, `template0`, `template1`, `root`, `upentra`, `admin`, `debian-sys-maint`, `mysql.sys`, `mysql.session`, `mysql.infoschema`.
  - Unique per server and engine.
- **Passwords:** 32 random letters and digits, encrypted at rest. They are shown to the person who created or rotated the user exactly once (flash), and can't be read back afterwards.
- **SQL:** sent inside the uploaded script, never on a command line or in output.
  - MySQL runs as root over its socket (`mysql --protocol=socket`).
  - PostgreSQL runs as `sudo -u postgres psql -v ON_ERROR_STOP=1`.
  - Identifiers are already restricted by the name rule; they are also quoted (backticks / double quotes).
- **Engines:**
  - MySQL is installed by provisioning.
  - PostgreSQL 16 is installed on demand per server, as a task.
  - Both listen on localhost only (the default); connection details shown are `127.0.0.1:3306` / `127.0.0.1:5432`.
  - Redis is shown as available on `127.0.0.1:6379`.
- **Cron:**
  - Five-field expressions validated with `CronExpression::isValidExpression`, or presets: every minute, hourly, daily at 00:00, weekly, monthly.
  - Commands: 1–1000 characters, no line breaks; they run as `upentra`.
  - Upentra owns only the lines between `# BEGIN UPENTRA` and `# END UPENTRA` in the `upentra` crontab; anything else there is kept.
  - Laravel scheduler preset: `cd /home/upentra/apps/{slug}/current && php artisan schedule:run >> /dev/null 2>&1`, every minute.
- **Workers:**
  - Supervisor programs `upentra-worker-{id}` in `/etc/supervisor/conf.d/upentra-worker-{id}.conf`, run as `upentra`.
  - `numprocs` between 1 and 10.
  - `%` in the command is written as `%%` (Supervisor interpolation). No line breaks.
  - Laravel preset: `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` in the app's `current` directory.
- **Metrics retention (spec §11):** raw for 48 h (exists), 5-minute rollups for 30 days, 1-hour rollups for 1 year.
- **Network:** rates are computed from counter deltas within a bucket. A counter reset (reboot) is treated as a delta of 0.
- **Offline detection:**
  - A `ready` server with an agent and no metrics for 3 minutes becomes `offline` ("No heartbeat for 3 minutes") with `unreachable_since` set.
  - Its next metrics post makes it `ready` again.
  - Servers powered off from the panel (no `unreachable_since`) are never brought back by metrics.
  - One notification per transition.
- **Notification events:**
  - `deployment.failed` (default on)
  - `deployment.completed` (default off)
  - `server.offline` (on)
  - `server.online` (on)
  - `certificate.expiring` (on; 14 days before expiry, once per certificate)
  - `server.suspended` (on; sent from phase 5 billing, defined now)
- **Email content:** emails name the team, the resource and a link. They never contain secrets or output.

## Review Focus

1. **Injection through names and values:** database and user names, cron expressions and commands, and worker commands can't break SQL, the crontab file or the Supervisor ini (newlines, quotes, `%`, `;`, backticks). Passwords never reach output, logs or Viewer props. → Tasks 2, 3, 4, 5.
2. **Destructive actions:**
   - Dropping a database or user needs the typed name.
   - Another team's server, database, cron job or worker → 404.
   - Viewers can't change anything.
   - → Tasks 2–5.
3. **Offline detection:**
   - No flapping and one notification per transition.
   - A powered-off server isn't revived by a late metrics post.
   - A server without an agent is never marked offline.
   - → Task 7.
4. **Recipients:** notifications go only to current members of the team. A removed member stops getting them. A channel can't point at someone outside the team. → Task 8.
5. **Re-sync:** re-syncing the crontab or Supervisor after a failed or partial run converges, and users' own crontab lines survive. → Tasks 4, 5.

---

## File structure

```
app/Domains/Databases/   Models/DatabaseInstance.php DatabaseUser.php  Enums/DatabaseEngine.php
                         Actions/{CreateDatabase,DeleteDatabase,CreateDatabaseUser,UpdateDatabaseUser,
                                  RotateDatabasePassword,DeleteDatabaseUser,InstallPostgres}.php
                         Services/DatabaseNames.php  Policies/DatabasePolicy.php
app/Domains/Scheduling/  Models/CronJob.php Worker.php  Actions/{SaveCronJob,DeleteCronJob,SyncCrontab,
                         SaveWorker,DeleteWorker,ControlWorker,SyncWorkers}.php  Services/CronSchedule.php
app/Domains/Monitoring/  Models/ServerMetricRollup.php  Jobs/{RollupMetrics,CheckHeartbeats}.php
                         Services/MetricSeries.php
app/Domains/Notifications/ Models/NotificationChannel.php NotificationSubscription.php  Enums/NotificationEvent.php
                         Services/Notifier.php  Notifications/*.php
resources/scripts/databases/{mysql,postgres,install-postgres}.sh.blade.php
resources/scripts/scheduling/{sync-crontab,sync-workers,control-worker}.sh.blade.php
resources/js/pages/servers/show.tsx (tabs)  pages/databases/index.tsx  pages/teams/notifications.tsx
components/upentra/{metric-chart,databases-panel,cron-panel,workers-panel}.tsx
```

---

### Task 1: Schema

**Files:**
- Migration `create_operate_tables`:
  - `database_instances`, `database_users`, `database_user_grants` (pivot).
  - `cron_jobs`, `workers`.
  - `server_metric_rollups`.
  - `notification_channels`, `notification_subscriptions`.
  - Alter `servers`: `unreachable_since` nullable, `postgres_installed_at` nullable.
  - Alter `domains`: `expiry_notified_at` nullable.
- Enums and models with factories.
- Tests: `tests/Feature/Operate/OperateModelsTest.php`.

**Interfaces — Produces:**
- `database_instances(id, ulid, team_id, server_id, engine mysql|postgresql, name, timestamps)`, unique `[server_id, engine, name]`.
- `database_users(id, ulid, team_id, server_id, engine, username, password text encrypted hidden, timestamps)`, unique `[server_id, engine, username]`.
- `database_user_grants(database_user_id, database_instance_id)`.
- `cron_jobs(id, ulid, team_id, server_id, application_id nullable, command, expression, description nullable, timestamps)`.
- `workers(id, ulid, team_id, server_id, application_id nullable, command, directory, processes default 1, timestamps)`.
- `server_metric_rollups(id, server_id, resolution 5m|1h, bucket_at, cpu_avg, cpu_max, memory_used_avg_mb, memory_total_mb, disk_used_gb, disk_total_gb, net_rx_bps, net_tx_bps)`, unique `[server_id, resolution, bucket_at]`.
- `notification_channels(id, ulid, team_id, type email, user_id, timestamps)`, unique `[team_id, type, user_id]`.
- `notification_subscriptions(id, notification_channel_id, event, unique pair)`.
- All tenant models use `BelongsToTeam` and `HasPublicUlid`.

- [ ] Steps: failing tests (encrypted password hidden from `toArray`; uniqueness; team scope hides other teams' rows; enums list the spec values) → FAIL → implement → PASS → commit `feat(operate): schema`.

---

### Task 2: MySQL databases

**Files:**
- `Services/DatabaseNames.php`.
- `Actions/CreateDatabase.php`, `DeleteDatabase.php`.
- `resources/scripts/databases/mysql.sh.blade.php`: one template, with a list of statements rendered from typed operations.
- `Policies/DatabasePolicy.php`.
- `Http/Controllers/Servers/DatabaseController.php`: `POST /servers/{server}/databases`, `DELETE /servers/{server}/databases/{database}` with `confirm`.
- Tests: `tests/Feature/Databases/MysqlDatabaseTest.php`.

**Interfaces — Produces:**
- `DatabaseNames::validate(string $name, string $field): void`: throws a `ValidationException` with "Use lowercase letters, numbers and underscores, starting with a letter." or "{name} is reserved. Choose another name."
- `CreateDatabase::handle(Server, string $name, DatabaseEngine): DatabaseInstance`. The server must be the team's and `ready`; PostgreSQL also requires `postgres_installed_at`.
  - MySQL runs ``CREATE DATABASE IF NOT EXISTS `name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci``.
  - It runs as a `ServerTask` "Create database {name}". If the task fails, the row is removed and the error is shown.
  - Audit `database.created`.
- `DeleteDatabase` requires `confirm === name`, then runs `` DROP DATABASE IF EXISTS `name` ``. Audit `database.deleted`.

- [ ] Steps: failing tests (create on own ready server; reserved and invalid names refused; duplicate refused; SQL appears only in the uploaded script; other team's server 404; viewer 403; delete needs the typed name; a failed task leaves no row) → FAIL → implement → PASS → commit `feat(databases): MySQL databases`.

---

### Task 3: Users, access, passwords and PostgreSQL

**Files:**
- `Actions/{CreateDatabaseUser,UpdateDatabaseUser,RotateDatabasePassword,DeleteDatabaseUser,InstallPostgres}.php`.
- `resources/scripts/databases/{postgres,install-postgres}.sh.blade.php`.
- Controller actions:
  - `POST /servers/{server}/database-users`
  - `PUT /servers/{server}/database-users/{user}` (grants)
  - `POST …/{user}/rotate`
  - `DELETE …/{user}` (`confirm`)
  - `POST /servers/{server}/postgres` (install)
- Tests: `tests/Feature/Databases/DatabaseUsersTest.php`, `PostgresTest.php`.

**Interfaces:**
- **MySQL:**
  - `CREATE USER IF NOT EXISTS 'u'@'%' IDENTIFIED BY 'pw'`, then `ALTER USER … IDENTIFIED BY` to rotate.
  - Grants: revoke all, then ``GRANT ALL PRIVILEGES ON `db`.* TO 'u'@'%'`` per granted database, then `FLUSH PRIVILEGES`.
  - Users are bound to `'%'`, which only matters if MySQL listens beyond localhost (it doesn't by default).
- **PostgreSQL:**
  - `CREATE ROLE "u" LOGIN PASSWORD 'pw'`, inside a `DO` block when it doesn't exist.
  - `CREATE DATABASE "db" OWNER postgres`.
  - Grants: `GRANT ALL PRIVILEGES ON DATABASE "db" TO "u"` and `GRANT ALL ON SCHEMA public TO "u"` (connecting to that database).
- **`InstallPostgres`:**
  - Runs `apt-get install -y postgresql postgresql-contrib`, `systemctl enable --now postgresql`, and checks `psql --version`.
  - Sets `postgres_installed_at`.
  - Idempotent.
- **Password flash:** create and rotate flash `databasePassword` (once) to the requester. Props never include passwords.

- [ ] Steps: failing tests (password only in the uploaded script and the one-time flash, never in task output, audit or props; grants re-rendered fully on update; rotate changes the stored encrypted value; PostgreSQL refused until installed; install is a task and sets the timestamp; delete user needs the typed name) → FAIL → implement → PASS → commit `feat(databases): users, grants and PostgreSQL`.

---

### Task 4: Cron jobs

**Files:**
- `Services/CronSchedule.php`.
- `Actions/{SaveCronJob,DeleteCronJob,SyncCrontab}.php`.
- `resources/scripts/scheduling/sync-crontab.sh.blade.php`.
- Controller: `POST/PUT/DELETE /servers/{server}/cron-jobs[/{cronJob}]`.
- Tests: `tests/Feature/Scheduling/CronJobsTest.php`.

**Interfaces:**
- `CronSchedule::presets(): array<string,string>`, and `CronSchedule::validate(string $expression): void`, which throws "Use five fields, like */5 * * * *, or pick a preset."
- `SyncCrontab::handle(Server)`:
  - Renders all the server's cron rows as `{expression} {command}` lines inside the markers.
  - The script reads the current `crontab -u upentra -l` (empty if none), removes the old block, appends the new one and installs it with `crontab -u upentra file`.
  - The new block is passed base64-encoded.
- Saving or deleting a job runs the sync as a task. If the sync fails, the change is kept and marked "Not on the server yet" with a Retry action, so the database stays the desired state.
- The app picker offers the Laravel scheduler preset for Laravel apps on the same server.

- [ ] Steps: failing tests (invalid expression/newline refused; block replaces only the marked section and keeps other lines (assert the script's sed/awk logic with a bash run on a fixture crontab); preset command for an app; another team's server 404; viewer 403) → FAIL → implement → PASS → commit `feat(scheduling): cron jobs`.

---

### Task 5: Queue workers

**Files:**
- `Actions/{SaveWorker,DeleteWorker,ControlWorker,SyncWorkers}.php`.
- `resources/scripts/scheduling/{sync-workers,control-worker}.sh.blade.php`.
- Controller:
  - `POST/PUT/DELETE /servers/{server}/workers[/{worker}]`
  - `POST …/{worker}/{restart|stop|start}`
  - `GET …/workers/status` (JSON)
- Tests: `tests/Feature/Scheduling/WorkersTest.php`.

**Interfaces:**
- `SyncWorkers::handle(Server)`:
  - Writes one ini file per worker:
    - `command`: `%` escaped as `%%`.
    - `directory`: the app's `current` folder, or `/home/upentra`.
    - `user=upentra`, `numprocs`, `process_name=%(program_name)s_%(process_num)02d`, `autostart=true`, `autorestart=true`, `stopwaitsecs=3600`, `stdout_logfile=/home/upentra/.upentra/workers/{id}.log`.
  - Removes ini files for deleted workers, then runs `supervisorctl reread && supervisorctl update`.
- `ControlWorker` runs `supervisorctl {start|stop|restart} upentra-worker-{id}:*`.
- Status: parses `supervisorctl status upentra-worker-*` into `{worker ulid: running|stopped|starting|fatal|unknown}`.

- [ ] Steps: failing tests (ini rendering escapes `%`, refuses newlines; deleted worker's file removed by the sync script; processes 1–10; Laravel preset; control actions; status parsing; another team's server 404; viewer 403) → FAIL → implement → PASS → commit `feat(scheduling): queue workers`.

---

### Task 6: Metric rollups and graphs

**Files:**
- `Jobs/RollupMetrics.php` (every 5 minutes; hourly rollups once an hour is complete).
- `PruneMetrics` extended with rollup retention.
- `Services/MetricSeries.php`.
- `GET /servers/{server}/metrics?range=1h|24h|7d|30d|1y` (JSON).
- Tests: `tests/Feature/Monitoring/MetricRollupsTest.php`, `MetricSeriesTest.php`.

**Interfaces:**
- `RollupMetrics`:
  - Aggregates each completed 5-minute bucket per server from raw metrics, and each completed hour from 5-minute rollups.
  - Upserts by the unique key, so re-running it is harmless.
- `MetricSeries::for(Server, string $range)`: `list<{t, cpu, cpuMax, memoryPercent, diskPercent, rxBps, txBps}>`.
  - Ranges: 1h from raw; 24h and 7d from 5-minute rollups; 30d from 5-minute rollups downsampled to 1 h; 1y from hourly rollups.
  - Missing buckets are omitted.
- Pruning: 5-minute rollups older than 30 days and hourly rollups older than 1 year are deleted.

- [ ] Steps: failing tests (bucket averages/max; rates from counter deltas with a reset → 0; idempotent rerun; each range picks the right source; prune windows; other team 404) → FAIL → implement → PASS → commit `feat(monitoring): metric rollups and series`.

---

### Task 7: Offline detection and service status

**Files:**
- `Jobs/CheckHeartbeats.php` (every minute).
- `AgentMetricsController` (online again; optional `services` map).
- `resources/scripts/upentra-agent.sh.blade.php` reports `systemctl is-active` for nginx, php8.4-fpm, mysql, redis-server, supervisor and postgresql.
- New server action "Update agent", which re-runs `install-agent` as a task.
- `servers.service_status` json.
- Tests: `tests/Feature/Monitoring/HeartbeatTest.php`.

**Interfaces:**
- `CheckHeartbeats`:
  - Applies to `ready` servers with `agent_token_hash` and `last_seen_at < now - 3 min`.
  - Transitions them to `offline` via the existing compare-and-set `transitionTo`, sets `unreachable_since`, and dispatches the `server.offline` notification.
- Ingest:
  - If the status is `offline` and `unreachable_since` is set, transition to `ready`, clear `unreachable_since` and notify `server.online`.
  - Store `services` (only known names; values `active|inactive|failed|unknown`).

- [ ] Steps: failing tests (offline after 3 min, not before; never for servers without an agent or never seen; powered-off server not revived; one notification per transition even when the job runs twice; online on next post; services stored and unknown names dropped) → FAIL → implement → PASS → commit `feat(monitoring): offline detection and service status`.

---

### Task 8: Email notifications

**Files:**
- `Enums/NotificationEvent.php`.
- Models, `Services/Notifier.php`.
- Notifications: `DeploymentFinished`, `ServerOffline`, `ServerOnline`, `CertificateExpiring`, `ServerSuspended`.
- Wiring:
  - `RunDeployment` → Notifier.
  - `CheckHeartbeats` and ingest → Notifier.
  - `CheckCertificates` → expiring check.
- Defaults: when a team is created or a member joins, an email channel for that member, subscribed to the default-on events.
- `Http/Controllers/Teams/NotificationController.php`: `GET/PUT /teams/{team}/notifications`, with the current member's own subscriptions; owners and admins can see everyone's.
- Tests: `tests/Feature/Notifications/NotificationsTest.php`.

**Interfaces:**
- `Notifier::send(Team, NotificationEvent, object $subject)`:
  - Finds the team's channels subscribed to the event.
  - Skips users who are no longer team members.
  - Queues the notification (queue `notifications`).
- Each email has a sentence-case subject, the resource name, what happened, and a button to the resource page.
  - A failed deployment includes `failure_reason`; it never includes output or env values.
- Certificate expiring: once per certificate (`expiry_notified_at`), reset when it renews.

- [ ] Steps: failing tests (defaults created for owner and new members; removed member gets nothing; subscriptions editable only for own channel; each event wired and sent once; email body has no secrets; cert notice once per window) → FAIL → implement → PASS → commit `feat(notifications): email notifications`.

---

### Task 9: Operate UI

**Files:**
- `resources/js/pages/servers/show.tsx`: tabs Overview (graphs + service status), Databases, Cron, Workers, Activity.
- `components/upentra/{metric-chart,databases-panel,cron-panel,workers-panel}.tsx` (+ tests).
- `pages/databases/index.tsx`: all team databases across servers; sidebar "Databases" enabled.
- `pages/teams/notifications.tsx` and a team settings link.
- `pnpm add recharts`.
- Tests: Vitest for the chart (empty state, units) and panels; PHP page tests for props and that passwords and secrets are absent.

**Interfaces:**
- **Graphs:** range switcher (1h, 24h, 7d, 30d, 1y); CPU %, memory %, disk %, network in/out.
  - Status colours are only used for status, never as chart decoration (spec §17). Charts use Graphite and Signal Blue.
- **Databases panel:**
  - Create database or user.
  - Shows connection details: host, port, user and database names.
  - The one-time password box has a Copy button and the text "You won't see it again".
  - Grants are checkboxes; delete needs the typed name.
- **Cron panel:** presets plus a custom expression with a human-readable preview ("Every 5 minutes"), and the app preset.
- **Workers panel:** live status (polled every 10 s while the tab is open), plus start, stop and restart.

- [ ] Steps: failing Vitest and page tests → FAIL → implement → PASS → visual check (light, dark, 375 px) → commit `feat(ui): operate tabs, databases and notifications`.

---

### Task 10: Phase 4 verification

- [ ] Run the full suite, the integration group, Larastan, Pint, `vp check`, `tsc`, Vitest and a build.
- [ ] Run `bash -n` on every new script, and run the crontab and Supervisor scripts against fixtures in the sshd test container. It has cron and can install supervisor and mysql-server for the check; record what it can't run (no systemd).
- [ ] Get a fresh whole-phase review, then fix the critical and important findings test-first (unless the product owner defers).

## Rulings made while planning

- **Databases and users are separate**, with explicit grants, as in Forge and Ploi. This matches spec §13 `database_instances` / `database_users`.
- **Passwords are shown once and can't be retrieved.** Rotation is the recovery path. This keeps passwords out of every page load and the server can't leak them back.
- **The database tables are the desired state.** Crontab and Supervisor configs are fully re-rendered on each change, so drift and partial failures fix themselves on the next sync.
- **Email channels point at team members (by user id)**, not free-form addresses. No address verification is needed, no outsiders get mailed, and removed members stop automatically. Free-form, Slack, Discord and Telegram channels are phase 6.
- **`server.suspended` is defined and wired into the notification system now**, but only sent once phase 5 billing can suspend servers.
- **Docker containers reaching the host's MySQL or PostgreSQL is out of scope.** Both listen on localhost. Marketplace apps bring their own databases.
