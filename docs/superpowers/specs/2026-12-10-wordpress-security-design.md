# WordPress Security & Threat Detection: design

Spec: [2026-12-10-wordpress-security-spec.md](2026-12-10-wordpress-security-spec.md), the user's requirements, saved verbatim.
This doc covers all three phases at the level of decisions, and Phase 1 in buildable detail.

## Intent

Customers who deploy WordPress or WooCommerce through Upentra get one place to see whether their site is safe, and to act on it:
known vulnerabilities in core, plugins and themes, security plugins they can install safely, and alerts when something needs attention.
Everything shown comes from real checks against the running site. Where Upentra hasn't checked something, it says so instead of guessing.

## Decisions made with the user (2026-12-10)

| Question | Decision |
|---|---|
| Vulnerability data | **Wordfence Intelligence v3 feed.** Free API key, commercial use allowed with attribution. The full production feed is downloaded daily and matched locally, so there are no per-site API calls. |
| Malware scanner (Phase 2) | **Built-in checks + ClamAV.** WP-CLI checksums, PHP in uploads and obfuscation patterns flag files as *suspicious*. Only a ClamAV signature match (ClamAV runs as a short-lived container) counts as *confirmed malware*. |
| Trivy (Phase 3) | **On-demand container** (`aquasec/trivy`) with a cached DB volume per server. Nothing stays running, and the WordPress containers never get the Docker socket. |
| Plans | **Core free, extras paid.** Every plan gets the overview, plugin manager and manual vulnerability scans. A new plan feature, `wordpress_security_pro`, unlocks scheduled scans, malware scanning and container scanning. It is added in Phase 2, when the first gated feature ships. |

## Goals, non-goals, anti-goals

- **Goals:** the spec's 17 sections, delivered in three phases (§15). Phase 1: Security tab, overview and score, version detection, plugin manager, vulnerability scan, scan history, basic alerts.
- **Non-goals (for now):** WordPress sites not installed from the marketplace (Git-deployed WordPress); multisite network-level management; editing plugin settings from Upentra ("Open Settings" links to wp-admin).
- **Anti-goals:**
  - a score or finding that isn't backed by a check that ran;
  - claiming monitoring is on when no event source exists;
  - any free-form shell reaching a customer's server;
  - a scan or plugin action that takes the site down;
  - secrets (DB password, API key) in logs, audit entries or the browser.

## Which apps are WordPress

One test, `WordPressApps::isWordPress(Application)`, used everywhere (tab visibility, every route, every job):
the app's `source` is `template` and its `templateInstall->template->slug` is `wordpress` or `woocommerce` (a constant list).
At run time, readiness (below) also confirms WordPress really is installed (`wp core is-installed`) before any action is enabled.
Every other app gets no Security tab, and its security routes return 404.

## How Upentra runs WP-CLI (no arbitrary shell)

The WordPress image has no WP-CLI. Every WP-CLI call runs in a **disposable `wordpress:cli` container** next to the site's container. The script is `resources/scripts/wordpress/wp-cli.sh.blade.php`, rendered by `ScriptRenderer` and run over `SshService`. It:

1. Finds the running container of the compose project's `wordpress` service (label `com.docker.compose.service=wordpress`). If there isn't one, it exits with a "not running" marker.
2. Writes the container's `WORDPRESS_*` environment variables into a `mktemp` file (mode 0600, removed on exit by `trap`).
   This keeps the DB password on the server: it never passes through Upentra, its logs or the browser.
3. `docker run --rm` with:
   - `--network container:<cid>` and `--volumes-from <cid>`, to share the site's network and files;
   - `--user 33:33` (`www-data`), `--cap-drop ALL`, `--security-opt no-new-privileges`;
   - `--memory 256m --cpus 0.5 --pids-limit 128`;
   - `--env-file`, plus `-e WP_CLI_CACHE_DIR=/tmp/wp-cli` and `--tmpfs /tmp`;
   - no Docker socket, not privileged.

   The image tag comes from `config('upentra.wordpress.cli_image')`, the same pinned tag as the WooCommerce template's setup service.
4. Runs `wp` with arguments that Upentra builds from a fixed set (`WpCliCommand`): never from user text.
   Slugs are allowlisted by the security plugin catalog, or for updates must match `^[a-z0-9][a-z0-9-]{0,99}$` **and** be present in the stored inventory.
   Every argument is `Shell::quote`d anyway. Read-only commands add `--skip-plugins --skip-themes`, so a compromised plugin's code isn't run by our reads.

Several reads are batched into one SSH round trip, with output sections separated by markers. Output is capped at 64 KB per command.

## Readiness and lifecycle (§13)

`WordPressReadiness::check(app)` returns one state, cached for 60 s:

| State | Condition | UI |
|---|---|---|
| `deploying` | latest deployment is queued/running | "Security monitoring will become available after WordPress deployment is completed." All actions disabled. |
| `server_unavailable` | server not Ready / SSH unreachable | explains, actions disabled |
| `not_running` | no running `wordpress` container | "Start the app" hint, actions disabled |
| `not_installed` | `wp core is-installed` fails, but `wp-config.php` exists | "Finish WordPress's installer first" (the plain WordPress template is installed on first visit) |
| `db_unreachable` | `wp option get siteurl` fails with a DB error | explains, actions disabled |
| `ready` | all of the above pass, WP-CLI ran, and the site answers on its local port (`curl` to `127.0.0.1:<port>`, any status below 500) | actions enabled |

**Redeploys:** findings, scans, settings and history are keyed by app, so they persist.
The inventory is **never** assumed after a deploy: on the first readiness check after a deployment finishes, a fresh inventory is taken (plugin status reconciled from WP-CLI, not from our install records).

## Phase 1 in detail

### Data (all rows carry `team_id` + `application_id`, indexed; tenant = team, as everywhere in Upentra)

- `wp_security_states`: one row per app.
  - Fields: `wp_version`, `core_update` (json: latest version and whether it is a security release, when known), `plugins` (json), `themes` (json), `inventory_at`, `readiness` (json: state and checks), `score` (nullable), `score_breakdown` (json), `last_scan_id`, `scanned_at`.
  - This is the snapshot the overview reads; it is cheap to show and never fabricated.
- `wp_security_scans`: `ulid`, `type` (`vulnerability`, plus `malware`/`integrity`/`container` later), `trigger` (`manual`, `verify` later `scheduled`/`deploy`), `status` (`queued`, `running`, `completed`, `failed`, `cancelled`), `progress` (0–100) + `stage`, `started_at`, `finished_at`, `summary` (json counts), `error` (plain, secret-free), `requested_by`.
  Index `(application_id, id)`. Retention: 180 days, pruned daily.
- `wp_security_findings`: one row per (app, advisory, component). Unique `(application_id, vulnerability_id, component_type, component_slug)`.
  - Fields: `component_name`, `installed_version`, `severity`, `status` (`open`, `ignored`, `resolved`), `ignore_reason`, `ignored_by`, `ignored_at`, `resolved_at`, `first_scan_id`, `first_detected_at`, `last_seen_at`.
  - Retention: resolved findings kept 1 year.
- `wp_security_actions`: the plugin-install and remediation history.
  - Fields: `ulid`, `kind` (`plugin_install`, `plugin_activate`, `plugin_deactivate`, `plugin_update`, `theme_update`, `finding_ignore`, …), `target` (slug), `status` (`queued`, `running`, `succeeded`, `failed`), `message` (short, secret-free), `user_id`, timestamps.
  - Also written to `AuditLogger` (`wordpress.plugin_installed`, etc.).
- Global advisory data (not tenant data):
  - `wp_vulnerabilities`: `uuid` PK, `title`, `description`, `cve`, `cve_link`, `cvss_score`, `cvss_rating`, `cvss_vector`, `references` (json), `informational`, `published_at`, `updated_at_source`, `copyright` (json: Defiant + MITRE notices to display);
  - `wp_vulnerability_software`: `vulnerability_uuid`, `type` (`core`, `plugin`, `theme`), `slug`, `name`, `affected_versions` (json), `patched_versions` (json), `remediation`. Index `(type, slug)`.

### Wordfence feed sync

- Super admin pastes the API key in Admin → Settings → **Integrations** (new `PlatformSettingKey::WordfenceApiKey`, stored with `Crypt::encryptString`, never sent back to the browser: the form shows "saved").
- `SyncWordfenceFeed` job (long queue, daily at 04:10, plus a "Sync now" button):
  - downloads `GET https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production` with `Authorization: Bearer <key>`, streamed to a temp file (`Http::sink`);
  - parses it with a small **streaming record splitter**: the root is one object of records, and each record is decoded on its own, so memory stays flat with no new dependency;
  - upserts in chunks of 500, then deletes advisories that disappeared;
  - records `wordfence.synced_at`, the count and the last error in platform settings.

  A 401 means "API key rejected" and a 429 means "rate limited, retry later": both are shown on the admin page, and the existing data is kept.
- **Attribution:** every finding links to its Wordfence record and shows "Vulnerability data © Defiant Inc. (Wordfence Intelligence)", plus the MITRE notice when the record has a CVE (required by the feed's licence).

### Version matching (`VulnerabilityMatcher`)

- For each installed component (core `wordpress`, each plugin and theme slug), it loads `wp_vulnerability_software` rows by `(type, slug)`.
- A version is affected when it falls in any `affected_versions` range:
  - `from_version`/`to_version` with `*` meaning unbounded;
  - inclusivity from `from_inclusive`/`to_inclusive`;
  - comparison with PHP `version_compare` after normalising (trim a leading `v`, treat `1.2` as `1.2.0`).
- `informational` advisories are kept as severity Info.
- **Severity:** from `cvss_rating` (Critical, High, Medium, Low; None counts as Info). With no CVSS, the severity is Medium with "severity not rated" shown, never higher.
- **Fixed version:** the lowest entry of `patched_versions` above the installed version.

### Vulnerability scan (`RunVulnerabilityScan`, long queue, `timeout 300`, `tries 1`, `ShouldBeUnique` per app)

1. Progress 10%: readiness check. If not ready, the scan fails with the readiness message and no findings change.
2. Progress 40%: inventory in one WP-CLI batch:
   - `core version`;
   - `core check-update --format=json`;
   - `plugin list --format=json --fields=name,title,status,version,update_version,update`;
   - `theme list --format=json --fields=name,title,status,version,update_version`.

   The result is saved to the state.
3. Progress 70%: matching. If the advisory DB has never synced, the scan **fails** with "The vulnerability database isn't set up yet". The inventory is still saved, and the overview shows "Not Scanned".
4. Progress 90%: upsert findings.
   - New ones are `open`.
   - Open ones that no longer match are `resolved`; that is the re-verification.
   - `ignored` ones stay ignored, but get `last_seen_at`, or are resolved if they no longer match.
5. Progress 100%: score (below) and alerts. Status `completed`.

- **Cancellation:** `POST …/scans/{scan}/cancel` sets `cancel_requested`; the job checks it between stages. A queued scan is cancelled at once.
- **Concurrency:** `Cache::lock("wp-security:{app}")` is shared by scans and plugin actions, so a second conflicting request gets 409 "A scan or plugin change is already running".
- **Rate limits:** scans are `throttle:6,1` and plugin actions `throttle:10,1`.
- A failed scan raises a Warning alert, `wp-scan-failed:{app}`, after **2 failures in a row**; it resolves on the next success.

### Score (`SecurityScore`, Phase 1 checks only)

The score is computed **only when a vulnerability scan has completed**; until then it shows "Not Scanned".
It starts at 100, takes off points per check that ran, and is clamped to 0–100.

| Check | Deduction |
|---|---|
| Open vulnerabilities | Critical −25, High −15, Medium −6, Low −2, Info 0 (capped at −70 total) |
| WordPress core | an update available −5; a known-vulnerable core version is counted by the vulnerability rows above |
| Plugins with updates | −2 each, cap −10 |
| SSL | no verified domain with a valid certificate −15; a certificate expiring within 14 days −5 (uses existing Domain data) |
| Login protection | none of Wordfence / Solid Security / Limit Login Attempts Reloaded active −5 |

- **Ratings:** 90–100 Excellent, 75–89 Good, 50–74 Needs Attention, 25–49 High Risk, 0–24 Critical.
- `score_breakdown` lists every check with its result, and also lists the checks **not yet run** (file integrity, malware, hardening, permissions). The UI says "Based on N of M checks". In Phase 2 those checks join the score.

### Security plugin manager

**Catalog** (`SecurityPluginCatalog`, in code): slug, name, developer, description, features, conflict groups and wp-admin settings path.

| Plugin | Slug | Conflict groups |
|---|---|---|
| Wordfence | `wordfence` | firewall, login_limit, two_factor |
| Solid Security | `better-wp-security` | firewall, login_limit, two_factor |
| Sucuri Security | `sucuri-scanner` | (none: an auditing/scanner plugin; its firewall is a separate paid cloud service) |
| WP Activity Log | `wp-security-audit-log` | (none) |
| Limit Login Attempts Reloaded | `limit-login-attempts-reloaded` | login_limit |
| Two-Factor | `two-factor` | two_factor |

**What each plugin shows:**

- **Available version, description and an icon:** the version is fetched from the WordPress.org plugin API (`api.wordpress.org/plugins/info/1.2/`) by Upentra and cached for 12 h. If that lookup fails, it shows "unknown". It never makes up a number.
- **Installed version and status:** from the inventory.
- **Icon:** a local icon per plugin, with no hotlinked images.

**Install flow (`ManageSecurityPlugin`, queued on the long queue):**

1. The policy check (`update` on the app) and the WordPress test both pass.
2. Readiness must be `ready`.
3. A fresh WP-CLI `plugin list` is taken.
4. If the plugin is already installed, there's nothing to install: say so.
5. Conflicts with **active** plugins in the same groups are computed and returned as warnings.
6. `wp plugin install <slug>`. It **never** passes `--activate`.
7. A second `plugin list` must show it installed. If not, the action is `failed` with WP-CLI's error (trimmed, secret-free).
8. Activation is a separate action. If an active plugin shares a conflict group, the API refuses with 409 and the conflict list unless the request carries `confirm_conflicts: true`. The UI shows a confirm dialog naming the overlap.
9. The state is refreshed from WP-CLI, never from what we asked for.
10. An `AuditLogger` entry plus a `wp_security_actions` row are written.

Deactivate and update use the same lock and readiness checks, and the same verify-after step.

### Findings actions

- **View:** shows the full record and its attribution.
- **Update component:** runs a plugin or theme update via the same queued action.
  Core updates are not done through WP-CLI in Phase 1, because the Docker image owns core. The remediation points to the app's existing "Updates" (template update) flow.
- **Ignore:**
  - needs a reason (10–500 characters), audited;
  - can be un-ignored.
- **Mark resolved:** starts a `verify` scan. The finding is resolved only if that scan no longer matches it.
- **View advisory:** an external link to Wordfence's page for the record.

### Alerts (basic, Phase 1)

They reuse `AlertManager` (dedupe by fingerprint, acknowledge, resolve, in-app/email/webhook through `Notifier`), with a new `Alert::TYPE_WORDPRESS_SECURITY`.
Severity maps onto the existing two levels: Critical/High → `critical`, Medium → `warning`. Low and Info raise no alert and show only in the tab.

| Fingerprint | Raised by | Severity |
|---|---|---|
| `wp-vuln:{app}:{uuid}:{type}:{slug}` | an open Critical or High finding | critical |
| `wp-vuln:{app}:{uuid}:{type}:{slug}` | a Medium finding | warning |
| `wp-scan-failed:{app}` | 2 scan failures in a row | warning |

Ignoring or resolving a finding resolves its alert. Muting uses the existing inbox mutes.

### Endpoints (all under `apps/{app}/security`; team-scoped binding, `ApplicationPolicy`, 404 for non-WordPress apps)

| Method & path | Policy | Purpose |
|---|---|---|
| GET `/` | view | overview: state, readiness, score, cards, catalog status (JSON) |
| POST `/readiness` | view, throttle 10/min | re-run the readiness checks now |
| POST `/scans` | update, throttle 6/min | start a vulnerability scan |
| GET `/scans` | view | history (paginated) |
| GET `/scans/{scan}` | view | progress and summary |
| POST `/scans/{scan}/cancel` | update | cancel |
| GET `/findings` | view | list, filterable by status/severity |
| POST `/findings/{finding}/ignore` · `/unignore` · `/verify` · `/update` | update | finding actions |
| GET `/plugins` | view | catalog + installed state + conflicts |
| POST `/plugins/{slug}/{action}` (`install`, `activate`, `deactivate`, `update`) | update, throttle 10/min | queued plugin action |
| GET `/actions/{action}` | view | plugin action status |

Admin: `PUT admin/settings/wordfence` (key) and `POST admin/settings/wordfence/sync` (super admin).

### UI

- A new tab key `security` in `show.tsx`, between Cron and Settings. It appears only when the page prop `app.wordpress` is true.
- Its contents are `components/upentra/wordpress-security/` (overview, findings, plugins, activity), using the existing cards, status dots, skeletons, empty states, confirm dialogs, toasts and dark-mode classes.
- **Sub-navigation in Phase 1:** Overview · Vulnerabilities · Security Plugins · Activity & Alerts (scan history, actions, this app's alerts).
  Malware Scanner, Hardening and Settings are added when their phase ships, so the tab never shows a feature that doesn't exist.
- **Overview cards:**
  - Score;
  - Active Threats (open Critical/High findings; "Malware: not scanned" until Phase 2);
  - Vulnerabilities;
  - Security Plugins Installed;
  - Last Scan;
  - Firewall Status ("Wordfence/Solid firewall active", or "No WordPress firewall plugin");
  - SSL Status;
  - WP Update Status.

  A prominent **Run Security Scan** button. Scan progress is polled every 2 s while a scan runs.

## Phase 2 (after Phase 1 review)

- Malware and integrity: `wp core verify-checksums`, `wp plugin verify-checksums --all`, PHP in uploads, obfuscation heuristics, and ClamAV in a short-lived container. Quarantine moves files into `/var/www/html/.upentra-quarantine/` with a manifest, after a snapshot backup.
- Hardening checks, with safe Fix buttons such as `DISALLOW_FILE_EDIT` via `wp config set`.
- Login events from WP Activity Log or Wordfence through a signed webhook mu-plugin.
- Scheduled scans and the plan feature `wordpress_security_pro`.
- The Settings sub-tab.

## Phase 3

- Trivy on-demand container scanning.
- Runtime detection, shown only when deployed.
- Analytics and advanced remediation.

## Left to the builder (my calls, flagged)

- Score weights above.
- Retention periods: 180 days for scans, 1 year for resolved findings.
- 60 s readiness cache.
- 256 MB and 0.5 CPU limits for the WP-CLI container.
- WordPress.org lookup cached for 12 h.
- Admin settings live with the existing platform settings page.
- No core updates via WP-CLI in Phase 1.
