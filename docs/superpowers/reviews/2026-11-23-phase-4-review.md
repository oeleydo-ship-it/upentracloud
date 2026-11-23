# Phase 4 review — outcome

A fresh whole-phase review of Operate (1724dbf..4c3ed6e) found no critical issues. It rated five issues important. Two of its minors were promoted because they can hurt a real customer. Each fix below came with a test that failed first.

## Fixed

- **I1 — A powered-off server could be revived.**
  - A server marked offline for missing heartbeats, then powered on and off from the panel, kept its "missed heartbeat" marker. A late metrics post brought it back to Ready and emailed "back online".
  - Powering on or off from the panel now clears the marker.
- **I2 — An outage on Upentra's side emailed every team.**
  - If Upentra stopped receiving samples (a deploy, maintenance mode), every server was marked offline at once.
  - The heartbeat check now does nothing when no sample has arrived for 90 seconds.
  - It also holds back, with a warning in the log, when more than half of five or more monitored servers would go offline in one run.
  - It walks servers by id, so a large fleet isn't skipped part-way.
- **I3 — A failed "Update agent" disconnected the agent.** The new token was stored before the install ran. It is now stored only after the install succeeds.
- **I4 — Dropped MySQL databases kept their grants.**
  - Before dropping a database, every panel user's access to it is revoked, so a later database with the same name starts clean.
  - Underscores in database names are escaped in grants, so access to `a_b` no longer opens `axb`.
- **I5 — The Laravel scheduler could be added twice.** A second one is refused, and the button is hidden for apps that already have one.
- **Promoted — PostgreSQL passwords could reach task output.**
  - Roles get a pre-hashed SCRAM-SHA-256 verifier instead of the plain password.
  - The verifier is checked against what PostgreSQL 16 itself stores for the same password and salt.
- **Promoted — Existing logins and databases could be taken over.**
  - Creating a database or user whose name already exists on the server (on a bring-your-own server, the customer's own) used to adopt it. That reset its password and access, and deleting it in the panel would drop data Upentra never created.
  - Creation now fails with "It may already exist there", on both MySQL and PostgreSQL.

The changed SQL was run against real MySQL 8 and PostgreSQL 16 in the SSH test container:
- creating a database or user that already exists is refused;
- the underscore escaping holds;
- dropping a database clears old access;
- logins work with the SCRAM verifier, and rotating the password locks out the old one.

## Deferred minors

- **Concurrent cron or worker edits.** Two edits at the same moment can push the older set last, because the block is rendered before the per-server SSH lock is taken.
- **Control characters in commands.** Only line breaks and NUL are refused in cron and worker commands; other control characters and Unicode line separators are allowed.
- **Deleting an app leaves its scheduler and workers.** The workers crash-loop until removed, and a new app with the same slug inherits the scheduler.
- **Worker status polling.** It opens an SSH session every 10 s per open tab, with no cache, and doesn't pause in hidden tabs.
- **Databases page and deleted servers.** `/databases` lists databases on soft-deleted servers, and their links 404.
- **Rollups after a long scheduler outage.** The rollup can load up to 48 hours of raw samples in one run.
- **PostgreSQL shown as "Stopped".** The service list shows this when PostgreSQL isn't installed.
- **One-time password in browser history.** It is in page props, so it may stay in the history state unless history encryption is on.

## Not judged by the reviewer

- **Shared PostgreSQL databases.** When several users share one, tables created by one user aren't accessible to the others (no default privileges are set).
- **Commands are visible to Viewers.** Cron and worker commands, which may contain tokens, are shown to Viewers and in the audit log.

## Still unverified

Not runnable in the SSH test container (it has no systemd):
- the systemd parts: enabling PostgreSQL after install, and the service states the agent reports;
- cron actually running a job.

The agent's service loop was checked with a stand-in `systemctl`.
