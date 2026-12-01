# Phase 9: notification center

Gap report §5 (what Phase 2 left): in-app notices for every event, severity, SMS, per-server
preferences, backup-failure notices. Phase 8 leftovers (Pint, build, browser check) were finished first.

## In-app inbox
- `inbox_notices`: one row per member for each team event (deployment finished, server offline/online/
  suspended, certificate expiring, alert fired/resolved, backup failed): severity, title, body, link, read_at.
- Every member who can view resources gets in-app notices, independent of their email choices, unless they
  muted the server it is about.
- Header bell: unread count and the latest 8 notices (all events, not just alerts), "mark all read".
- `/notifications`: the inbox with unread/all and severity filters, pagination, mark read.
- Retention: read notices are deleted after 90 days, all after 180 (daily).

## Severity
critical: server offline, deployment failed, critical alert fired, backup failed · warning: certificate
expiring, server suspended, warning alert fired · info: everything else. Shown on every notice.

## Per-server muting
- Each member can mute servers in Team settings → Notifications. A muted server sends that member no email and
  no in-app notice (webhooks and SMS are team channels and are not affected).
- The server is found from the subject: server, alert, backup, deployment/domain (through the app).

## SMS (Twilio)
- New team channel type `sms`: Account SID, Auth Token, From, To (E.164), stored encrypted like the other
  channels; events chosen per channel (critical ones suggested). Sent with Twilio's Messages API.

## Backup failed
- New event `backup.failed` (on by default, backfilled for existing email channels), raised when a backup run
  fails, with the reason.
