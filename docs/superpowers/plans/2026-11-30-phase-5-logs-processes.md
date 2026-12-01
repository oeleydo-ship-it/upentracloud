# Phase 5: centralized logs and process manager

Gap report §4 and §6. Logs are read live over SSH (nothing is copied into the panel), filtered on the server.

## Logs (`/logs`)
- Sources per server: nginx error/access, PHP-FPM, MySQL, PostgreSQL, Redis, Supervisor, Docker (journal),
  system journal. Per app: application log (laravel.log, or `docker compose logs` for container apps), the
  site's nginx error/access logs, and each worker's log (queue, Horizon, Reverb, custom). Deploy logs live in
  the Deployment Center and are linked, not duplicated.
- Filters, applied on the server before the last N lines are taken:
  - level: errors / warnings and up / everything. Journal sources use `journalctl -p`; files use a pattern.
  - since (date and time): journal (`--since`), docker (`--since`), and files whose lines start with an ISO-like
    timestamp (nginx error, laravel, MySQL, Postgres, worker logs that print one); other files say it doesn't apply.
  - text search (fixed string, case-insensitive), lines 50–1000.
- Every value reaches the shell quoted; the search is `grep -F`. Output capped at 512 KB.
- Team isolation: servers, apps and workers are looked up through the team scope (other teams get 404);
  `view` policy on the server/app.

## Processes (`/processes`)
- Every worker of the team: server, app, kind (queue / Horizon / Reverb / custom), command, process count,
  live state per process with pid and uptime (`supervisorctl status`), start / stop / restart (existing
  actions, `manage`), and its log.
- Per server: top 20 processes by CPU (`ps`), refreshed on demand.

## Not in this phase
Storing/indexing logs in the panel, log retention, Laravel failed-job lists.
