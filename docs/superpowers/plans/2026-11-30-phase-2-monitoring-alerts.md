# Phase 2: monitoring depth and alerts

Follows the gap report (2026-11-30-advanced-dashboard-gap-report.md, sections 2 and 5). Real data only.

## Agent and ingestion
- Agent also sends load5/load15, swap used/total, uptime, process count, cumulative disk read/write bytes
  (whole disks from /proc/diskstats), CPU cores, OS name, kernel and mounted partitions (df, real filesystems).
- All new fields are optional, so agents that are not updated yet keep working.
- Time-series fields go into `server_metrics` (nullable columns). OS, kernel, cores and partitions go on
  `servers` and are written only when they change.

## Alerts
- `alert_rules`: per server; metric cpu | memory | disk | load | swap, threshold, duration (minutes),
  severity warning | critical, enabled.
- `alerts`: severity, status open | acknowledged | resolved, fingerprint, occurrences, opened/last seen/
  acknowledged/resolved timestamps and users, last_notified_at.
- `EvaluateAlertRules` (every minute): average of raw samples over the rule's window, at least 2 samples.
  Over threshold → open, or bump the existing unresolved alert (dedupe). Under → resolve.
- Throttling: one notification when an alert opens. An alert that resolved less than 15 minutes ago and
  breaches again is reopened without a new notification (flapping).
- Server offline/online (existing heartbeat events) open and resolve a critical "offline" alert; the
  existing offline email stays the notification for it.
- New notification events `alert.triggered` (on by default, backfilled for existing email channels) and
  `alert.resolved` (off by default), over email, Slack, Discord and Telegram.
- Resolved alerts older than 90 days are pruned daily.

## UI
- Alerts page (`/alerts`): status and severity filters, pagination, acknowledge and resolve for members who
  can manage servers.
- Header bell: count of open alerts and the latest five (in-app notifications for alerts).
- Server Insights tab: system info (OS, kernel, cores, uptime, load 1/5/15, processes, swap, disk IO),
  partitions, the server's open alerts and its alert rules (add, enable/disable, delete).

## Not in this phase
SMS, per-project notification preferences, in-app notices for non-alert events, history charts for the new
fields (rollups unchanged), per-database probes.
