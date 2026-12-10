# WordPress Security

A **Security** tab on apps installed from the WordPress or WooCommerce marketplace
templates. Every other app has no Security tab, and its `/apps/{app}/security/*`
routes return 404.

Phase 1 covers: the overview and score, version detection, vulnerability scans
against Wordfence Intelligence, scan history, security plugin management and alerts.
Malware scanning, file integrity, hardening checks and Trivy image scans are later
phases (see `docs/superpowers/specs/2026-12-10-wordpress-security-design.md`).

## Setup (super admin)

1. Create a free Wordfence Intelligence API key in your wordfence.com account.
2. Go to **Admin → Settings → WordPress security**, paste the key, and **Save key**.
3. Click **Sync now**, or wait for the daily sync at 04:10. The first download is
   about 100 MB and takes a few minutes on the `ssh` queue (long connection).

Until a sync has finished, scans fail with "The vulnerability database isn't set up
yet…". The key is stored encrypted in platform settings and never sent to the
browser.

| Setting | Where | Default |
|---|---|---|
| Wordfence API key | Admin → Settings → WordPress security | none |
| WP-CLI image | `UPENTRA_WP_CLI_IMAGE` (`config/wordpress_security.php`) | `wordpress:cli-3.0.1-php8.3` |
| Readiness cache | `config('wordpress_security.readiness_ttl')` | 60 s |

## How it reaches WordPress

Upentra never installs anything inside the site's container. Each WP-CLI call is a
throwaway `docker run --rm` of the WP-CLI image joined to the site's container
(`--network container:… --volumes-from …`). It runs as `www-data` (33:33) with all
capabilities dropped, `no-new-privileges`, 256 MB of memory, half a CPU, 128 pids
and no Docker socket. The `WORDPRESS_*` database settings are copied from the
container into a 0600 temp file that is removed on exit. Only fixed commands built by
`WpCliCommand` run; plugin and theme slugs must match `^[a-z0-9][a-z0-9-]{0,99}$`.

The server needs the WP-CLI image. The first scan pulls it, which can take a minute.

## Readiness

Before any scan or plugin change, Upentra checks in order: the deployment finished,
the server is reachable, the container is running, WP-CLI works, the database
answers, WordPress is installed, and the site answers over HTTP. The first check that
fails is shown at the top of the tab with a **Check again** button.

## Score

The score is 100 minus deductions for checks that actually ran. It shows **Not
Scanned** until a vulnerability scan completes.

| Check | Deduction |
|---|---|
| Open vulnerabilities | Critical −25, High −15, Medium −6, Low −2 (at most −70) |
| WordPress core update available | −5 |
| Plugin updates | −2 each (at most −10) |
| No valid SSL certificate on a verified domain | −15 (−5 if it expires within 14 days) |
| No login protection (Wordfence, Solid Security or Limit Login Attempts active) | −5 |

Malware, file integrity, hardening and permissions are listed as "Not checked" until
later phases add them. Ratings: 90+ Excellent, 75+ Good, 50+ Needs Attention,
25+ High Risk, below 25 Critical.

## Alerts

Through the existing alert system (bell, Alerts page, notifications):

- Critical or High finding: critical alert, one per finding.
- Medium finding: warning.
- Two failed scans in a row: warning.

Alerts resolve when the finding is fixed or ignored, or when a scan succeeds.

## Retention

`PruneSecurityHistory` runs daily at 04:40. It keeps scans and security changes for
180 days, and resolved findings for a year. The scan behind an app's current score,
and open or ignored findings, are never pruned.

## Not built yet (needs integrations)

- **Scheduled scans.** Phase 1 scans only on demand.
- **Malware scanning with ClamAV** (Phase 2, paid `wordpress_security_pro` feature).
- **File integrity** against WordPress.org checksums (Phase 2).
- **Hardening and permissions checks** (Phase 2).
- **Login event monitoring** (Phase 2; needs a log source from the site).
- **Trivy container image scans** (Phase 3, on-demand container).
- **WordPress core updates from the Security tab.** These go through the app's
  Overview & Updates panel.

## Data attribution

Vulnerability data © Defiant Inc. (Wordfence Intelligence), used under its community
licence. CVE identifiers © The MITRE Corporation. The Vulnerabilities tab shows both
notices.
