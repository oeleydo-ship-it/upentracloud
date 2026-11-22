# Phase 3 — Marketplace Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A team member opens the marketplace, picks one of 16 ready-made apps (WordPress, Ghost, n8n …), chooses a server and a name, and gets it running on HTTPS at its free address with one click. Super admins add, edit, retire and validate templates.

**Architecture:**
- A marketplace install is an ordinary `Application` with `source = template` and type `docker`. It reuses phase 2's deployment track, live logs, environment editor, free address, custom domains, certificates and delete.
- Instead of cloning Git, the Cloning stage writes the template's rendered `compose.yaml` and a 0600 interpolation `.env` into the release.
- Template apps are stateful (databases on named volumes), so they never run two copies at once. Activation is single-color:
  - `docker compose -p {slug} pull`, then `up -d --remove-orphans`, always on `port_blue`.
  - A long readiness wait.
  - No rollback; Redeploy is allowed.
- Templates are validated by a `ComposeValidator` at seed time and on admin save.

**Tech Stack:** Laravel 13, `symfony/yaml` (new dependency), the phase 1–2 SSH engine and pipeline, React and Inertia.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md` §11 Marketplace, §12 phase 3, §13 `templates`/`template_installs`, §14, §17 ("cards only for genuinely separate objects (marketplace templates)").

**Open review findings:** `docs/superpowers/reviews/2026-11-22-phase-2-review.md` (fix pass deferred by the product owner).
- This plan avoids depending on I5, I6 and I7: template apps get their own env format, port rule and readiness wait.
- **C1 (`http2 on`) still breaks HTTPS for every app, marketplace apps included,** until it is fixed.

## Global Constraints

- **Phase 0–2 rules still apply:**
  - Docker-only PHP and ULIDs in URLs.
  - Fail-closed `BelongsToTeam` with an explicit bypass in jobs.
  - `@sh()` for every value in a script.
  - Secrets are never logged or serialized, and never sent to the browser for Viewers.
  - Larastan level 8 and sentence-case copy.
- **Template fields exactly (spec §11):** `name, slug, icon, category, docker_template, environment_variables (JSON: key, label, default, required, generate: password|secret|none), web_port, min_ram_mb, version, is_active`.
  - Added fields: `description`, `ready_path` (default `/`) and `ready_timeout` (seconds, default 180).
- **Categories exactly:** CMS, ERP, CRM, Helpdesk, Ecommerce, Analytics, Automation, Dev tools.
- **Seeded templates exactly (16):** WordPress, Ghost, Flarum, NocoDB, Appsmith, ERPNext, Mautic, n8n, Chatwoot, Invoice Ninja, Plausible, OpenProject, Directus, Strapi, Penpot, Meilisearch.
- **Placeholders:**
  - `docker_template` uses `{{VAR}}` placeholders (spec). Rendering turns each into `${VAR}`.
  - Values live only in the release's `.env`, which compose reads for interpolation. That file is uploaded over SFTP with mode 0600, so values never appear in the compose file, scripts or output.
  - Reserved variables are filled by Upentra and can't be declared by templates:
    - `UPENTRA_PORT`: the app's port.
    - `UPENTRA_DOMAIN`: the free address hostname.
    - `UPENTRA_URL`: `https://` + the free address.
- **Generated values:** `password` and `secret` are 32 random alphanumeric characters (`Str::random` filtered to `[A-Za-z0-9]`).
- **User-entered values** are max 500 characters, with no newline, carriage return or `'`. Compose `.env` lines are written `KEY='value'` (single quotes are literal in compose).
- **The web service publishes exactly `127.0.0.1:${UPENTRA_PORT}:{web_port}`.** No other `ports` entries are allowed anywhere.
- Every install value becomes an encrypted variable in the app's production environment, so it is editable in the Environment tab and masked for Viewers.
- **Server layout:** `/home/upentra/apps/{slug}/releases/{deployment ulid}/compose.yaml`. Data lives in named volumes owned by compose project `{slug}`.

## Review Focus

1. **Escaping:** a template value or user input with `'`, `$`, newline, `${...}` or YAML specials can't break out of the `.env` line or the compose file. Rendered compose must still parse. → Tasks 2, 4.
2. **Unsafe templates:** an admin-saved template with `privileged`, host networking or PID, `cap_add`, `devices`, host bind mounts (including `/var/run/docker.sock`), extra published ports, unpinned or `latest` images, or undeclared placeholders is rejected with a reason. → Task 2.
3. **Install validation:** installing on another team's server, a server that isn't ready, or one with less memory than `min_ram_mb` is refused. An inactive template can't be installed. Viewers can't install. → Task 4.
4. **Data safety:** a redeploy of a template app never runs two copies against the same volumes. Deleting a template app removes its volumes only after the typed-name confirmation, and the copy says data is deleted. → Tasks 5, 7.
5. **Secrets:** generated passwords never appear in deployment output, page props for Viewers, audit logs or the marketplace pages. → Tasks 4, 5, 6.

---

## File structure

```
app/Domains/Marketplace/  Models/Template.php TemplateInstall.php  Enums/TemplateCategory.php
                          Services/ComposeValidator.php ComposeRenderer.php ServerMemory.php
                          Actions/InstallTemplate.php SaveTemplate.php  Policies/TemplatePolicy.php
                          MarketplaceServiceProvider.php
database/templates/{slug}.yaml   (metadata + compose per template)   database/seeders/TemplateSeeder.php
resources/scripts/deploy/{write-compose,activate-template}.sh.blade.php
app/Http/Controllers/MarketplaceController.php  Admin/TemplateController.php
resources/js/pages/marketplace/{index,show}.tsx  admin/templates/{index,edit}.tsx
```

---

### Task 1: Templates schema and template apps

**Files:**
- Migration `create_templates_tables`:
  - `templates`.
  - `template_installs (id, team_id, application_id unique, template_id, template_version, timestamps)`.
  - Alter `applications`: add `source` (`git|template`, default `git`), make `repository_url` nullable.
- Enum `TemplateCategory`, models, factories.
- Tests: `tests/Feature/Marketplace/TemplateModelTest.php`.

**Interfaces — Produces:**
- `Template` (not team-scoped) has:
  - Casts: `environment_variables` array, `is_active` bool.
  - `scopeActive()`.
  - `placeholders(): list<string>` (from `{{VAR}}`).
- `TemplateInstall` uses `BelongsToTeam`.
- `Application::isTemplate(): bool` and relation `templateInstall()`.

- [ ] Steps: failing tests (category enum values; placeholders parsed; inactive hidden by scope; template install team-scoped) → FAIL → implement → PASS → commit `feat(marketplace): templates schema`.

---

### Task 2: Compose validation and rendering

**Files:** `Services/ComposeValidator.php`, `Services/ComposeRenderer.php`, `composer require symfony/yaml`. Tests: `tests/Unit/Marketplace/ComposeValidatorTest.php` and `ComposeRendererTest.php`.

**Interfaces — Produces:**
- `ComposeValidator::errors(string $compose, array $variables, int $webPort): list<string>`. An empty list means valid. Each item is customer-facing admin copy, for example "Service db mounts a host path (/var/lib/mysql). Use a named volume."
- Rules:
  - The YAML parses and has `services`.
  - Each service has an `image` with an explicit tag that is not `latest`. `build:` is not allowed.
  - Forbidden keys: `privileged`, `network_mode: host`, `pid: host`, `ipc: host`, `cap_add`, `devices`, `security_opt`, `userns_mode`.
  - Volumes may only be named volumes: no `/`, `./`, `~` or `..` sources, and no `docker.sock`.
  - Exactly one `ports` entry in the whole file, equal to `127.0.0.1:${UPENTRA_PORT}:{webPort}` (written as `{{UPENTRA_PORT}}` in the template).
  - Every `{{VAR}}` is declared or reserved. Declared keys match `^[A-Z][A-Z0-9_]*$` and don't reuse reserved names.
- `ComposeRenderer::compose(Template): string` replaces `{{VAR}}` with `${VAR}`.
- `ComposeRenderer::envFile(array<string,string> $values): string` writes one `KEY='value'` line per value. It throws `InvalidArgumentException` on a value containing `'`, `\n` or `\r`.
- `ComposeRenderer::values(Template, Application, array $input): array<string,string>`. Generated values are applied first, then user input, then defaults, then reserved values. A required variable with no value fails validation for that key.

- [ ] Steps: failing tests (each rule with a rejecting and an accepting case; renderer output parses as YAML; `$` and `${X}` in values stay literal inside single quotes; `'` and newline rejected) → FAIL → implement → PASS → commit `feat(marketplace): compose validation and rendering`.

---

### Task 3: The 16 seeded templates

**Files:** `database/templates/*.yaml`, one file per template. Each holds the metadata fields plus a `compose:` block. Also `database/seeders/TemplateSeeder.php` (upsert by slug; also called from `DatabaseSeeder`) and `tests/Feature/Marketplace/SeededTemplatesTest.php`.

**Interfaces — Produces:** 16 active templates. Each must pass `ComposeValidator`.
- The web service listens on `web_port`.
- Databases use pinned official images (`mariadb:11.4`, `mysql:8.0`, `postgres:16`, `redis:7`) with generated passwords.
- URLs inside apps use `{{UPENTRA_URL}}`.

| Template | Category | Web image (pin a tag that exists) | web_port | min_ram_mb |
|---|---|---|---|---|
| WordPress | CMS | `wordpress:6.7-apache` + mariadb | 80 | 512 |
| Ghost | CMS | `ghost:5-alpine` + mysql | 2368 | 1024 |
| Flarum | CMS | `mondedie/flarum` + mariadb | 8888 | 512 |
| NocoDB | Dev tools | `nocodb/nocodb` + postgres | 8080 | 512 |
| Appsmith | Dev tools | `appsmith/appsmith-ce` | 80 | 2048 |
| ERPNext | ERP | `frappe/erpnext:v15` (backend, frontend, websocket, queue, scheduler, configurator, create-site) + mariadb + redis | 8080 | 4096 |
| Mautic | CRM | `mautic/mautic:5-apache` + mysql | 80 | 1024 |
| n8n | Automation | `n8nio/n8n` + postgres | 5678 | 512 |
| Chatwoot | Helpdesk | `chatwoot/chatwoot` (rails + sidekiq) + postgres + redis | 3000 | 2048 |
| Invoice Ninja | Ecommerce | `invoiceninja/invoiceninja-debian:5` + mysql | 80 | 1024 |
| Plausible | Analytics | `ghcr.io/plausible/community-edition` + postgres + clickhouse | 8000 | 2048 |
| OpenProject | Dev tools | `openproject/openproject` (all-in-one) | 80 | 4096 |
| Directus | Dev tools | `directus/directus:11` + postgres | 8055 | 512 |
| Strapi | CMS | maintained Strapi image (see step) + postgres | 1337 | 1024 |
| Penpot | Dev tools | `penpotapp/frontend`, `backend`, `exporter` + postgres + redis | 8080 | 2048 |
| Meilisearch | Dev tools | `getmeili/meilisearch` | 7700 | 256 |

- [ ] Steps:
  - Failing test: exactly 16 slugs, each passes the validator, categories valid, every required variable has `generate` or a default except admin email-style inputs.
  - Write the templates. Pin every image to a version tag and check each with `docker manifest inspect <image>` (record any that don't exist and pick the nearest existing tag).
  - Strapi has no official image. Use a maintained community image if `docker manifest inspect` confirms it. Otherwise ship 15 and record a ruling for the product owner.
  - PASS, then commit `feat(marketplace): seed 16 templates`.

---

### Task 4: One-click install

**Files:** `Services/ServerMemory.php`, `Actions/InstallTemplate.php`, `Policies/TemplatePolicy.php`, `MarketplaceController` (`GET /marketplace`, `GET /marketplace/{template:slug}`, `POST /marketplace/{template:slug}/install`). Tests: `tests/Feature/Marketplace/InstallTemplateTest.php`.

**Interfaces — Produces:**
- `ServerMemory::megabytes(Server): ?int`. Uses the latest agent metric `memory_total_mb`, else the provider size's memory, else `null` (unknown).
- `InstallTemplate::handle(Team, User, Template, array{server, name, values: array<string,string>}): Application`. It reuses `CreateApplication`'s rules (team's ready server, slug, ports, platform domain), with:
  - `source = template`, type `docker`, and `health_check_path = ready_path`.
  - Values stored as encrypted production env vars.
  - A `template_installs` row.
  - Audit `template.installed`, recording the template slug and variable *keys* only.
  - `QueueDeployment(trigger: 'manual')`.
- Refusals (validation errors):
  - Inactive template → 404.
  - Memory known and below `min_ram_mb` → 'server' "This app needs at least {n} GB of memory; {server} has {m} GB."
  - Invalid value → error on `values.{KEY}`.
- Page props never include generated values.

- [ ] Steps: failing tests (install creates the app, environment, domain, template install, queued deploy; generated passwords stored encrypted and absent from audit/props; under-memory refused; unknown memory allowed; inactive 404; viewer 403; another team's server refused; `'`/newline input rejected) → FAIL → implement → PASS → commit `feat(marketplace): one-click install`.

---

### Task 5: Deploying template apps

**Files:**
- `resources/scripts/deploy/{write-compose,activate-template}.sh.blade.php`.
- Changes to `CloneStage`, `ActivateStage`, `HealthCheckStage`, `RunDeployment::prepare` (template `.env` upload), `ReleaseHistory`/presenter (no rollback for templates) and `remove-app.sh` (template apps: `docker compose -p {slug} down -v`).
- Tests: `tests/Feature/Deployments/TemplateDeploymentTest.php`.

**Interfaces:**
- **Cloning:** write `compose.yaml` (base64 via the script, never interpolated) into the release, then move the uploaded 0600 compose `.env` next to it. Type is fixed to docker; Installing and Building are skipped.
- **Deploying:**
  - `docker compose -p {slug} pull`, then `docker compose -p {slug} up -d --remove-orphans` in the new release.
  - One project name across releases, so containers are replaced in place and volumes are kept.
  - Then the nginx site is installed as a proxy to `port_blue`, and the upstream is seeded and switched to `port_blue`.
- **Testing:** wait up to `ready_timeout` seconds polling `http://127.0.0.1:{port_blue}{ready_path}` (2xx/3xx/401/403 count as up, because many apps answer 302 or 401 at `/`).
  - Failure → "{Template} didn't start within {n} seconds. See the Testing output." Compose logs (`docker compose logs --tail 100`) are printed into the stage.
- **Rollback** is not offered for template apps; the deployments list shows Redeploy only.
- **Deletion** removes the containers *and volumes*.

- [ ] Steps: failing tests (stage statuses cloning done/installing skipped/building skipped/deploying done/testing done; compose and env not in any script text except base64 of compose; `.env` uploaded over SFTP with values; single project name across two deploys; readiness wait timeout message; canRollback false; delete runs `down -v`) → FAIL → implement → PASS → commit `feat(marketplace): deploy template apps`.

---

### Task 6: Marketplace UI

**Files:** `resources/js/pages/marketplace/{index,show}.tsx`, `components/upentra/template-card.tsx` (+ test), sidebar "Marketplace" enabled. Tests: `tests/Feature/Marketplace/MarketplacePagesTest.php`.

**Interfaces:**
- **Index:** a card grid (spec §17: templates are the one place cards are used) with:
  - Icon, name, one-line description, category and min memory.
  - Category filter chips and search by name, done client-side over the full list.
- **Show / install:**
  - Description and the requirement ("Needs 2 GB of memory").
  - Server picker: ready servers. Servers below the memory requirement are disabled with the reason.
  - App name (prefilled with the slug).
  - Inputs for user-facing variables (`generate: none`), labelled with `label` and required marks.
  - Generated variables are listed by label only: "Database password: generated for you".
  - Primary action "Install {name}", which redirects to the app page and its live deployment track.
- The app page for a template app shows "Installed from {template} {version}" and hides Git-only settings (branch, deploy key, auto-deploy).

- [ ] Steps: failing Vitest (card renders name/category/memory; filter by category) and PHP page tests (only active templates; props contain no compose or generated values; server memory flags) → FAIL → implement → PASS → visual check (light, dark, 375 px) → commit `feat(ui): marketplace`.

---

### Task 7: Template admin

**Files:** `Actions/SaveTemplate.php`, `Admin/TemplateController.php` (index, create, store, edit, update, toggle active), routes in `routes/admin.php`, `resources/js/pages/admin/templates/{index,edit}.tsx`. Tests: `tests/Feature/Admin/TemplateAdminTest.php`.

**Interfaces:**
- Super admins only, behind the existing `super-admin` middleware.
- Edit form fields:
  - Name, slug (immutable once installed anywhere), category, icon (Lucide icon name or https image URL), description, version, web_port, min_ram_mb, ready_path, ready_timeout, is_active.
  - `environment_variables` as rows (key, label, default, required, generate).
  - Compose as a monospace textarea.
- Save runs `ComposeValidator` and shows each error under the compose field.
- Retiring a template hides it from the marketplace. Existing installs keep working.
- No delete when installs exist.
- Audit `template.created|updated|retired`.

- [ ] Steps: failing tests (non-admin 403; invalid compose shows validator errors; valid save; slug locked after install; retire hides from marketplace; audit) → FAIL → implement → PASS → commit `feat(admin): marketplace templates`.

---

### Task 8: Phase 3 verification

- [ ] Run the full suite, the integration group, Larastan, Pint, `vp check`, `tsc`, Vitest and a build.
- [ ] Render every seeded template and run `docker compose -f - config -q` on it in a throwaway container, with a dummy `.env`, to prove compose accepts it.
- [ ] Do a real install where Docker is available.
  - The sshd test container has no Docker, so this needs a provider test server (needs real provider tokens from the product owner) or a Docker-in-Docker test container.
  - Otherwise, record that installs are verified only through compose validation and fakes.
- [ ] Run a fresh whole-phase review, and fix Critical and Important findings test-first (unless the product owner defers again).

## Rulings made while planning

- **An install is an `Application`, not a separate object.** It inherits deploy tracking, domains, SSL, env editing and delete with no duplicate code. It costs a `source` column and a few `isTemplate()` branches.
- **Template apps deploy single-color with brief downtime.** Two compose projects can't share a MySQL or Postgres volume safely. Spec §10.3 zero-downtime still holds for Git apps.
- **`{{VAR}}` renders to `${VAR}` with values in a 0600 `.env`**, rather than substituting values into YAML. Secrets stay out of the compose file and output, and YAML injection can't happen.
- **`UPENTRA_URL` uses the free address.** If a customer later adds a custom domain, they update the app's URL variable and redeploy. Automatic rewiring is out of scope.
- **No template version upgrades** for existing installs in phase 3. An install records `template_version`, and upgrading is a later feature.
