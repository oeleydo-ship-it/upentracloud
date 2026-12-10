# WordPress Security, Phase 1: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Security tab on WordPress/WooCommerce apps with an overview and score, version inventory, Wordfence-backed vulnerability scans, a security plugin manager, scan history and basic alerts.

**Architecture:**
- A new domain, `app/Domains/WordPressSecurity`, reuses `SshService` + `ScriptRenderer` (WP-CLI in a disposable `wordpress:cli` container), `AlertManager`, `AuditLogger`, `ApplicationPolicy` and the long queue.
- Advisory data is a global table synced daily from the Wordfence v3 feed. Tenant data is keyed by `team_id` + `application_id`.
- The UI is a new tab in `resources/js/pages/apps/show.tsx` that loads JSON endpoints.

**Tech Stack:** Laravel 13, PHP 8.5, Pest, MySQL, Inertia v3 + React/TS, Tailwind.

**Spec:** `docs/superpowers/specs/2026-12-10-wordpress-security-design.md` (the user's requirements are in `docs/superpowers/specs/2026-12-10-wordpress-security-spec.md`)

## Global Constraints

- The Security tab and every `apps/{app}/security/*` route exist only for apps that pass `WordPressApps::isWordPress()` (template slug `wordpress` or `woocommerce`). Other apps get 404.
- No arbitrary shell: WP-CLI arguments come only from `WpCliCommand` factories. Plugin slugs come from `SecurityPluginCatalog`; update slugs must match `^[a-z0-9][a-z0-9-]{0,99}$` **and** be in the stored inventory.
- The WP-CLI container never mounts the Docker socket, is never `--privileged`, and runs with `--user 33:33 --cap-drop ALL --security-opt no-new-privileges --memory 256m --cpus 0.5 --pids-limit 128`.
- The DB password and Wordfence key never appear in logs, audit entries, `wp_security_*` rows or JSON responses.
- Never auto-activate a plugin. Activation with a conflict-group overlap returns 409 unless `confirm_conflicts=true`.
- No score is shown until a vulnerability scan has completed (`score` null means "Not Scanned"). Ratings: 90–100 Excellent, 75–89 Good, 50–74 Needs Attention, 25–49 High Risk, 0–24 Critical.
- One scan or plugin action per app at a time (`Cache::lock("wp-security:{appId}")`). A conflicting request gets 409 "A scan or plugin change is already running."
- Deploying copy, exactly: "Security monitoring will become available after WordPress deployment is completed."
- Tests: `DB_DATABASE=upentra_test_wpsec "/c/Users/Eleydo Family/.config/herd/bin/php85.bat" artisan test --compact <files>`. Run them in the background, since setup takes 4–5 min.
- Never touch `.env`. Commit only this feature's files.

## Review Focus

1. **A plugin or theme version string that isn't semver** (`5.0-beta`, `1.2.3.4`, empty, `trunk`). The matcher must not crash, and must not flag a component as vulnerable when the version is empty. Test in Task 3.
2. **The Wordfence feed with strings containing `{`, `}`, `"` or `\\`.** The streaming splitter must not split records wrongly. Test in Task 2.
3. **WP-CLI printing PHP warnings before its JSON** (common with old plugins). The inventory parser must take the JSON line, not fail. Test in Task 5.
4. **Another team's user calling any security endpoint with a guessed app or finding ULID.** They get 404. Test in Task 7.
5. **A scan started while a plugin install runs, or a second scan double-clicked.** It gets 409, and no second job is queued. Test in Task 7.

---

### Task 1: Detection, tables and models

**Files:**
- Create: `app/Domains/WordPressSecurity/WordPressSecurityServiceProvider.php` (register in `bootstrap/providers.php`, like the other domain providers)
- Create: `app/Domains/WordPressSecurity/Services/WordPressApps.php`
- Create: `database/migrations/2026_12_10_100000_create_wordpress_security_tables.php`
- Create: these models in `app/Domains/WordPressSecurity/Models/`:
  - `WpSecurityState`
  - `WpSecurityScan`
  - `WpSecurityFinding`
  - `WpSecurityAction`
  - `WpVulnerability`
  - `WpVulnerabilitySoftware`
- Create: enums in `app/Domains/WordPressSecurity/Enums/`:
  - `ScanStatus` (`queued`, `running`, `completed`, `failed`, `cancelled`)
  - `FindingStatus` (`open`, `ignored`, `resolved`)
  - `Severity` (`critical`, `high`, `medium`, `low`, `info`, with `rank(): int` and `label(): string`)
  - `ActionStatus` (`queued`, `running`, `succeeded`, `failed`)
- Test: `tests/Feature/WordPressSecurity/WordPressAppsTest.php`

**Interfaces:**
- Produces:
  - `WordPressApps::isWordPress(Application $app): bool`
  - `WordPressApps::SLUGS = ['wordpress', 'woocommerce']`
  - `WpSecurityState::for(Application $app): WpSecurityState` (`firstOrCreate`)
  - The tenant models use `BelongsToTeam` + `HasPublicUlid` where they have a `ulid`.
  - Columns as in the design doc §Data. `wp_security_scans` also gets a `cancel_requested` bool, `progress` tinyint and `stage` string(40).
  - `WpSecurityFinding` gets `vulnerability_uuid` (string 36) + `component_type` + `component_slug` + `fixed_version` nullable.
  - `wp_vulnerability_software.vulnerability_uuid` cascades on delete.

- [ ] **Step 1: Write the failing test.**
  - `it('treats wordpress and woocommerce template apps as WordPress')`: create a `Template` with slug `wordpress` (and another with `woocommerce`) and an app with `source=template` + `TemplateInstall`; expect `true`.
  - `it('does not treat other apps as WordPress')`: a git app → `false`; a template app with slug `ghost` → `false`; a template app with no install row → `false`.
- [ ] **Step 2: Run it and confirm it fails** (class not found).
- [ ] **Step 3: Write the migration, enums, models and `WordPressApps`** (load `templateInstall.template` with `loadMissing`).
- [ ] **Step 4: Run the test and confirm it passes.**
- [ ] **Step 5: Commit:** `feat(wp-security): WordPress detection and security tables`

### Task 2: Wordfence feed sync and admin key

**Files:**
- Create:
  - `app/Domains/WordPressSecurity/Intel/FeedRecordSplitter.php`
  - `app/Domains/WordPressSecurity/Intel/WordfenceFeed.php`
  - `app/Domains/WordPressSecurity/Jobs/SyncWordfenceFeed.php`
- Modify:
  - `app/Domains/Platform/Enums/PlatformSettingKey.php`: add `WordfenceApiKey = 'wordpress_security.wordfence.api_key'` (encrypted with `Crypt::encryptString`), `WordfenceSyncedAt`, `WordfenceSyncCount` and `WordfenceSyncError`, all defaulting to null.
  - `routes/admin.php` and the admin settings controller/page that holds the Cloudflare/GitHub keys (find it via the `CloudflareApiToken` usages): a Wordfence card with the key field, "Sync now", last sync, count and error.
  - `routes/console.php`: `Schedule::job(new SyncWordfenceFeed)->dailyAt('04:10')->onOneServer()->withoutOverlapping()`.
- Test:
  - `tests/Unit/WordPressSecurity/FeedRecordSplitterTest.php`
  - `tests/Feature/WordPressSecurity/WordfenceSyncTest.php`

**Interfaces:**
- Produces:
  - `FeedRecordSplitter::records(string $path): \Generator<string, array>`: yields `uuid => decoded record`, reading 64 KB chunks and tracking depth, in-string and escape state. Only the depth-1 objects are `json_decode`d.
  - `WordfenceFeed::sync(): int`: returns the advisory count. It throws `WordfenceFeedFailed` (create it in `Exceptions/`) with a message "The Wordfence API key was rejected." (401/403) / "Wordfence is rate-limiting requests; the next sync will retry." (429) / "Wordfence's feed could not be downloaded (HTTP {code})."
  - `const URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production'`.

- [ ] **Step 1: Write the failing unit tests.**
  - A two-record fixture in which `description` contains `"{ \"a\": \"}\" }\\"` yields exactly 2 records with the right ids.
  - Empty `{}` yields 0 records.
- [ ] **Step 2: Write the failing feature tests:**
  - `it('stores advisories and software rows from the feed')`: `Http::fake` with a fixture of 2 records (one with a CVE and CVSS High, one informational without CVSS); assert the rows and `affected_versions` json.
  - `it('removes advisories that left the feed')`.
  - `it('keeps existing data and records the error when the key is rejected')`: a 401 leaves the old rows, and `WordfenceSyncError` = "The Wordfence API key was rejected.".
  - `it('sends the key as a bearer token')`: `Http::assertSent` checks the header.
  - `it('never returns the key to the admin page')`: the Inertia props have `wordfence.hasKey === true` and no key string anywhere in the JSON.
  - `it('lets only super admins set the key')`: 403 for a normal user.
- [ ] **Step 3: Run them and confirm they fail.**
- [ ] **Step 4: Implement.**
  - The download uses `Http::withToken($key)->timeout(120)->sink($tmp)->get(URL)`.
  - Upserts in chunks of 500 run in a transaction per chunk; stale rows are deleted by `uuid NOT IN` the seen set, collected in a temp table or in chunks.
  - The job runs on `queue.long_connection`, queue `ssh`, with timeout 900.
- [ ] **Step 5: Run the tests and confirm they pass.**
- [ ] **Step 6: Commit:** `feat(wp-security): sync Wordfence Intelligence vulnerability feed`

### Task 3: Version matching

**Files:**
- Create:
  - `app/Domains/WordPressSecurity/Intel/VersionRange.php`
  - `app/Domains/WordPressSecurity/Intel/VulnerabilityMatcher.php`
- Test: `tests/Feature/WordPressSecurity/VulnerabilityMatcherTest.php`

**Interfaces:**
- Produces:
  - `VersionRange::contains(array $range, string $version): bool`. `$range` is a Wordfence range object; `*` means unbounded; versions are normalised (trim, drop a leading `v`, pad to 3 parts).
  - `VulnerabilityMatcher::match(array $inventory): list<MatchedVulnerability>`. `$inventory` is `['core' => ?string, 'plugins' => list<array{slug,name,version}>, 'themes' => list<...>]`.
  - `MatchedVulnerability` is a readonly DTO with `uuid`, `componentType`, `componentSlug`, `componentName`, `installedVersion`, `Severity severity` and `?string fixedVersion`.

- [ ] **Step 1: Write the failing tests:**
  - `1.2.3` is in `{from:*, to:1.2.3, to_inclusive:true}`, but not when `to_inclusive=false`.
  - `1.0` equals `1.0.0`.
  - `1.2.3.4` is in `1.2.3 - 1.2.4`.
  - An empty version or `trunk` matches nothing.
  - Severity: rating `High` → `Severity::High`; `informational` → `Info`; no CVSS → `Medium`.
  - Fixed version: `patched_versions ['1.2.4','2.0.1']` with installed `1.5` → `2.0.1`.
  - A core match uses type `core` and slug `wordpress`.
- [ ] **Step 2: Run them and confirm they fail.**
- [ ] **Step 3: Implement**, using `version_compare` on normalised strings. Non-numeric versions return false.
- [ ] **Step 4: Run the tests and confirm they pass.**
- [ ] **Step 5: Commit:** `feat(wp-security): match installed versions against advisories`

### Task 4: WP-CLI runner and readiness

**Files:**
- Create:
  - `resources/scripts/wordpress/wp-cli.sh.blade.php`
  - `app/Domains/WordPressSecurity/Cli/WpCliCommand.php`
  - `app/Domains/WordPressSecurity/Cli/WpCli.php`
  - `app/Domains/WordPressSecurity/Services/WordPressReadiness.php`
- Modify: `config/upentra.php`: `'wordpress' => ['cli_image' => env('UPENTRA_WP_CLI_IMAGE', 'wordpress:cli-3.0.1-php8.3')]`
- Test: `tests/Feature/WordPressSecurity/WpCliTest.php` and `tests/Feature/WordPressSecurity/ReadinessTest.php`

**Interfaces:**
- Produces:
  - `WpCliCommand`: private constructor (`list<string> $args`, `bool $loadsPlugins`). Named factories:
    - `coreVersion()`, `coreCheckUpdate()`, `isInstalled()`, `siteUrl()`;
    - `pluginList()`, `themeList()`;
    - `pluginInstall(string $catalogSlug)`, `pluginActivate(string)`, `pluginDeactivate(string)`, `pluginUpdate(string)`, `themeUpdate(string)`.

    The slug factories throw `InvalidArgumentException` when the slug fails `^[a-z0-9][a-z0-9-]{0,99}$`.
  - `WpCli::run(Application $app, list<WpCliCommand> $commands, int $timeout = 120): WpCliResult`. The result has `bool $running` and `list<array{exit:int, output:string}> $results`. Output is capped at 64 KB each.
  - `WordPressReadiness::check(Application $app, bool $fresh = false): array{state: string, message: string, checks: list<array{key,label,ok}>}`, with states as in the design doc. It caches for 60 s under `wp-security:readiness:{id}` and saves to `WpSecurityState->readiness`.

- **Script behaviour:**
  - `cid=$(docker ps --filter label=com.docker.compose.project=<project> --filter label=com.docker.compose.service=wordpress -q | head -n1)`; with no container, it prints `@@UPENTRA_NOT_RUNNING` and exits 0.
  - `envf=$(mktemp)`, `chmod 600`, `trap 'rm -f "$envf"' EXIT`, then `docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$cid" | grep '^WORDPRESS_' > "$envf"`.
  - For each command it prints `@@UPENTRA_CMD <n>`, runs the docker command, then prints `@@UPENTRA_EXIT <n> $?`. It runs under `set +e` so one failure doesn't stop the batch.
  - The script never `echo`es the env file.

- [ ] **Step 1: Write the failing tests:**
  - The rendered script contains `--user 33:33`, `--cap-drop ALL`, `--memory 256m`, `--network container:` and `--volumes-from`, and does not contain `docker.sock` or `--privileged`.
  - Read commands include `--skip-plugins --skip-themes`; `pluginActivate` doesn't.
  - `WpCliCommand::pluginUpdate('x; rm -rf /')` throws.
  - The parser splits fake output into results with exit codes.
  - Fake output `@@UPENTRA_NOT_RUNNING` gives `running=false`.
- [ ] **Step 2: Write the failing readiness tests:**
  - A deployment in `Deploying` gives state `deploying` with the exact copy, and no SSH call.
  - A server that isn't Ready gives `server_unavailable`.
  - Not running gives `not_running`.
  - `isInstalled` exit 1 with `siteUrl` exit 0 gives `not_installed`.
  - `siteUrl` output containing "Error establishing a database connection" gives `db_unreachable`.
  - Everything OK plus HTTP code `200` from the curl section gives `ready`.
- [ ] **Step 3: Run them and confirm they fail.**
- [ ] **Step 4: Implement.**
  - Readiness runs `isInstalled` + `siteUrl` + a final curl section in the same script.
  - The curl runs as a separate `@@UPENTRA_HTTP` marker: `curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:<port>/`. The port comes from the template's `UPENTRA_PORT`, as `ComposeRenderer` uses it; check `port_blue`.
- [ ] **Step 5: Run the tests and confirm they pass.**
- [ ] **Step 6: Commit:** `feat(wp-security): run WP-CLI in an isolated container and check readiness`

### Task 5: Inventory, vulnerability scan, score and alerts

**Files:**
- Create in `app/Domains/WordPressSecurity/`:
  - `Services/Inventory.php`
  - `Services/SecurityScore.php`
  - `Services/SecurityAlerts.php`
  - `Jobs/RunVulnerabilityScan.php`
  - `Actions/StartScan.php`
- Modify: `app/Domains/Monitoring/Models/Alert.php`: add `TYPE_WORDPRESS_SECURITY = 'wordpress_security'`.
- Test: in `tests/Feature/WordPressSecurity/`:
  - `ScanTest.php`
  - `ScoreTest.php`
  - `SecurityAlertsTest.php`

**Interfaces:**
- Consumes: `WpCli`, `WpCliCommand`, `WordPressReadiness`, `VulnerabilityMatcher`.
- Produces:
  - `Inventory::refresh(Application $app): array`: runs `coreVersion`, `coreCheckUpdate`, `pluginList`, `themeList`, and saves it to the state with `inventory_at`. JSON is taken from the last output line that starts with `[` or `{`.
  - `StartScan::handle(Application $app, ?User $by, string $trigger = 'manual'): WpSecurityScan`. It throws `ScanAlreadyRunning` (HTTP 409 via `render()`) while the lock is held or a scan is queued/running.
  - `SecurityScore::compute(Application $app): array{score:int, rating:string, checks: list<array{key,label,ran:bool,deduction:int,detail:string}>}`, with weights as in the design §Score.
  - `SecurityScore::rating(int $score): string`.
  - `SecurityAlerts::sync(Application $app): void`.
  - `SecurityAlerts::scanFailed(Application $app)` / `scanSucceeded(Application $app)`.

- [ ] **Step 1: Write the failing tests:**
  - **Scan stores the inventory and opens findings:** a fake WP-CLI output with core `6.7.1` and plugin `contact-form-7 5.0`, plus a seeded advisory covering `* - 5.3.1` → one open finding, High, fixed version set; the scan is `completed` with progress 100.
  - **Re-scan resolves fixed findings:** the plugin is now `5.9` → the finding is `resolved`.
  - **Ignored findings stay ignored but get `last_seen_at`.**
  - **No advisory data:** the scan is `failed` with "The vulnerability database isn't set up yet.", the inventory is saved, `score` stays null.
  - **Not ready:** the scan is `failed` with the readiness message, and no WP-CLI commands run beyond readiness.
  - **WP-CLI output with `PHP Warning:` lines before the JSON** still parses.
  - **Cancel requested before matching** → `cancelled`, no findings written.
  - **Score:**
    - no scan → null;
    - 1 Critical + 1 Medium + core update + no login plugin + valid SSL → 100−25−6−5−5 = 59, "Needs Attention";
    - the cap at −70 holds;
    - ratings at the boundaries 90/89/75/74/50/49/25/24;
    - `checks` lists `malware`, `integrity`, `hardening` and `permissions` with `ran=false`.
  - **Alerts:**
    - a High finding opens a critical alert with fingerprint `wp-vuln:{app}:{uuid}:plugin:{slug}`, deduped on a re-scan (`occurrences` 2);
    - Medium → warning;
    - Low → no alert;
    - resolving or ignoring a finding resolves its alert;
    - 2 failures in a row → `wp-scan-failed:{app}` warning (1 failure → none), and success resolves it.
- [ ] **Step 2: Run them and confirm they fail.**
- [ ] **Step 3: Implement.**
  - The job runs on the long connection, queue `ssh`, with `timeout 300`, `tries 1`, `failed()` marking the scan `failed` with a generic message, and `uniqueId` = app id.
  - Stages update `progress`/`stage` and check `cancel_requested` between them.
  - Consecutive failures are counted from the last 2 scans.
- [ ] **Step 4: Run the tests and confirm they pass.**
- [ ] **Step 5: Commit:** `feat(wp-security): vulnerability scans, score and alerts`

### Task 6: Security plugin manager

**Files:**
- Create in `app/Domains/WordPressSecurity/`:
  - `Plugins/SecurityPluginCatalog.php`
  - `Plugins/PluginDirectory.php` (the WordPress.org lookup, cached for 12 h)
  - `Actions/QueuePluginAction.php`
  - `Jobs/RunPluginAction.php`
- Test: `tests/Feature/WordPressSecurity/PluginManagerTest.php`

**Interfaces:**
- Produces:
  - `SecurityPluginCatalog::all(): list<array{slug,name,developer,description,features:list<string>,groups:list<string>,settings_path:string}>` with the 6 plugins and groups from the design table.
  - `SecurityPluginCatalog::find(string $slug): ?array`.
  - `SecurityPluginCatalog::conflicts(string $slug, list<string> $activeSlugs): list<string>`.
  - `PluginDirectory::latestVersion(string $slug): ?string`: `Http::get('https://api.wordpress.org/plugins/info/1.2/', ['action'=>'plugin_information','slug'=>$slug])`, or null on any failure.
  - `QueuePluginAction::handle(Application $app, User $by, string $slug, string $action, bool $confirmConflicts = false): WpSecurityAction`.
    - It throws `ValidationException` for an unknown slug or action.
    - It throws `PluginConflict` (409, with `conflicts`) for activate with an overlap and no confirmation.
    - It throws `ScanAlreadyRunning` (409) when the lock is held.
  - `RunPluginAction` (long queue): readiness must be `ready` → fresh `pluginList` → act → fresh `pluginList` to verify → `Inventory` state update → action `succeeded`/`failed` → `AuditLogger::record("wordpress.plugin_{$action}", $app, ['plugin' => $slug], $team)`.

- [ ] **Step 1: Write the failing tests:**
  - **Install** runs `plugin install wordfence` with no `--activate`; the action `succeeded`, it's audited, and the state shows it installed + inactive.
  - **Already installed:** the action `succeeded` with message "Wordfence is already installed." and no install command.
  - **Install fails** (WP-CLI exit 1 "Could not create directory"): the action `failed` with that message trimmed; the state is unchanged.
  - **Install "succeeds" but the plugin isn't in the verify list** → `failed` "WordPress didn't report Wordfence as installed after the install."
  - **Activate `better-wp-security` while `wordfence` is active** → 409 with conflicts `['wordfence']`. With `confirm_conflicts` → queued.
  - **Deactivate and update** run the right commands.
  - **An unknown slug** (`hello-dolly`) → 422. An arbitrary string never reaches SSH.
  - **Not ready** → the action `failed` with the readiness message.
  - **Directory lookup failure** → `available_version` null.
- [ ] **Step 2: Run them and confirm they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests and confirm they pass.**
- [ ] **Step 5: Commit:** `feat(wp-security): security plugin manager`

### Task 7: HTTP endpoints, overview and finding actions

**Files:**
- Create in `app/Http/Controllers/Apps/Security/`:
  - `SecurityOverviewController.php`
  - `SecurityScanController.php`
  - `SecurityFindingController.php`
  - `SecurityPluginController.php`
- Create: `app/Domains/WordPressSecurity/Presenters/SecurityPresenter.php`
- Modify:
  - `routes/web.php`, inside the authenticated app group: the routes from the design table, with `scopeBindings()`, throttles `6,1` (scans) / `10,1` (plugins, readiness), and the `{finding}` and `{scan}` bindings by ulid.
  - `app/Http/Controllers/Apps/AppController.php` (`show`): add `wordpress: bool` to the app props.
- Test: `tests/Feature/WordPressSecurity/SecurityEndpointsTest.php`

**Interfaces:**
- Produces JSON:
  - `GET apps/{app}/security` → `{readiness, score:{value:int|null,rating:string|null,basedOn:int,of:int,checks}, cards:{activeThreats, vulnerabilities:{open,bySeverity}, plugins:{installed,active,of:6}, lastScan, firewall:{active:bool,plugin:?string}, ssl:{status,expiresAt}, core:{version,update:?string}}, runningScan, attribution}`
  - `GET …/findings` → paginated rows with every field from spec §4 (title, component, installed, affected range keys, severity, cve, description, remediation, fixed, detected, references, advisoryUrl, attribution).
  - `GET …/plugins` → the catalog merged with the inventory and directory versions, and `conflicts` per plugin.
- Each controller method:
  - starts with `Gate::authorize(...)`;
  - then `abort_unless(app(WordPressApps::class)->isWordPress($app), 404)`;
  - takes finding and scan models through `where('application_id', $app->id)`.

- [ ] **Step 1: Write the failing tests:**
  - **Viewer:**
    - a viewer gets the overview (200);
    - a viewer gets 403 on start scan, ignore and plugin actions.
  - **Non-WordPress app:** 404 on every route, and `show` has `wordpress=false`.
  - **Another team's user:** 404 on the app, finding and scan.
  - **Start scan:**
    - it queues `RunVulnerabilityScan` once (`Queue::fake`);
    - a second POST gets 409;
    - a POST while a plugin action holds the lock gets 409.
  - **Ignore:**
    - it needs a reason of 10–500 characters (422 otherwise);
    - it sets `ignored` and is audited;
    - unignore → `open`.
  - **Verify** queues a scan with trigger `verify`.
  - **Update** on a finding for an inventory plugin queues a `plugin_update`. On core it gets 422 "Update WordPress core from the app's Updates panel."
  - **Overview before any scan:** `score.value` null, `lastScan` null.
  - **The overview JSON** never contains the DB password or the Wordfence key: seed both and assert `not->toContain`.
  - **Throttle:** the 7th scan POST in a minute → 429.
- [ ] **Step 2: Run them and confirm they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests and confirm they pass.**
- [ ] **Step 5: Commit:** `feat(wp-security): security endpoints and overview`

### Task 8: Security tab UI

**Files:**
- Create in `resources/js/components/upentra/wordpress-security/`:
  - `security-panel.tsx` (sub-nav + data loading)
  - `overview.tsx`
  - `findings.tsx`
  - `plugins.tsx`
  - `activity.tsx`
  - `types.ts`
- Modify: `resources/js/pages/apps/show.tsx`: add the tab key `'security'` between `cron` and `settings`, shown only when `app.wordpress`, and render `<SecurityPanel app={app} />`.
- Test: `resources/js/components/upentra/__tests__/security-panel.test.tsx` (follow the existing `__tests__` setup)

- **UI rules:**
  - Use `json-request.ts` for calls.
  - Use the existing card, status-dot, empty-state, confirm-dialog and toast components.
  - Skeletons while loading; poll every 2 s while `runningScan` or a plugin action is queued/running.
  - The deploying, readiness and non-ready states show the message and disable every button.
  - The activate conflict 409 opens a confirm dialog naming the overlapping plugins.
  - The ignore dialog requires a reason.
  - Attribution line under the findings.
  - Sub-tabs: Overview, Vulnerabilities, Security Plugins, Activity & Alerts.

- [ ] **Step 1: Write the failing component tests:**
  - **"Not Scanned"** shows when `score.value` is null.
  - **Deploying:** the exact copy shows and "Run Security Scan" is disabled.
  - **Score:** 59 shows "Needs Attention".
  - **Conflict:** the 409 response opens the dialog listing "Wordfence".
- [ ] **Step 2: Run** `npm run test -- security-panel` **and confirm it fails.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the component tests, `npm run types` and `npm run lint`, and confirm they pass.**
- [ ] **Step 5: Commit:** `feat(wp-security): Security tab`

### Task 9: Retention, docs and full verification

**Files:**
- Create: `app/Domains/WordPressSecurity/Jobs/PruneSecurityHistory.php` (scans older than 180 days, and resolved findings older than 1 year). Schedule it daily in `routes/console.php`.
- Create: `docs/wordpress-security.md`, covering:
  - the Wordfence key setup;
  - the WP-CLI container;
  - what Phase 1 checks;
  - outstanding integrations (ClamAV, Trivy, login events, scheduled scans).
- Test: `tests/Feature/WordPressSecurity/PruneTest.php`

- [ ] **Step 1: Write the failing prune test:** old scans and old resolved findings go; open findings and recent scans stay.
- [ ] **Step 2: Implement, then run** `tests/Feature/WordPressSecurity` **and the existing** `tests/Feature/Applications tests/Feature/Marketplace tests/Feature/Monitoring` **(regressions).** Expected: new tests pass, and only the known pre-existing failures remain.
- [ ] **Step 3: Run** `vendor/bin/pint --dirty`**,** `vendor/bin/phpstan` **(if configured),** `npm run types` **and** `npm run build`**.**
- [ ] **Step 4: Browser check** on localhost: a WordPress app shows the Security tab between Cron and Settings, and a non-WordPress app doesn't.
- [ ] **Step 5: Commit:** `feat(wp-security): retention and docs`
