# Phase 6: Operator role, audit filters/export, security center, sidebar sections

Gap report §8, §12, §14.

## Operator role
- New role `operator` (assignable like admin/developer/viewer) and permission `operate_servers`.
- Operator = view + deploy + operate: reboot / power on / power off, restart a service, start/stop/restart
  workers, acknowledge/resolve alerts, cancel/redeploy/roll back deployments, run a security scan.
- Not allowed: anything that changes configuration (create/delete servers, web console, workers' commands,
  alert rules, backups, databases, domains, apps' settings), members, providers, billing.
- `ServerPolicy::operate` = manage_servers or operate_servers; the server page shows the actions menu to
  operators with only the operate items.

## Audit log
- Filters: action (prefix, from the team's own actions), member, from/to dates, text search (existing).
- CSV export of the filtered rows (max 10,000), same authorization (owners/admins), streamed.

## Security center (`/security`)
- Team: members without two-factor auth, API tokens (count, never used, expiring), IP allowlist on/off.
- Per server: last scan and findings from a read-only SSH scan, stored in `server_security_scans`:
  UFW active + rules, fail2ban jails and banned count, pending updates (security / total), SSH
  PermitRootLogin and PasswordAuthentication, listening public ports, reboot required.
- A score from those findings (each failed check costs points by severity); nothing invented when a check
  can't run (it shows "unknown" and doesn't count).
- Scan on demand (operate permission), throttled; results kept (last 20 per server).

## Sidebar
Sections: Workspace (Home), Infrastructure (Servers, App Platform, Databases, Networking & Domains,
Backups & Snapshots), Operations (Deployments, Alerts, Logs, Processes, Security), Marketplace, Management
(Billing, Team Settings, API Reference, Super Admin).
