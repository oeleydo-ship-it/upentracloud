# Roadmap: security hardening and next features (2026-12-04)

This plan is based on a review of `main` at `ae5254c` and the uncommitted work in the shared checkout. Every
finding below cites the code it comes from. Earlier plans live in `docs/superpowers/plans/`. Phases 0–9 of the
gap report (monitoring, real backups, deployment center, logs/processes, security center, cost analytics,
server tools, interactive terminal, notification center) are already built.

Order of work: **P0 security first, then the P1 security items and the first features together.**

---

## Part A — Security hardening

### Already in good shape (checked, no change needed)

- **Tenant isolation:**
  - `TeamScope` fails closed: with no team set it adds `1 = 0`, so jobs and guests see nothing unless they bypass explicitly.
  - Nested routes use `scopeBindings()`.
- **Authorization:**
  - Every team controller calls `Gate::authorize` (`view` / `operate` / `manage`).
  - The admin area sits behind the `super-admin` route middleware (`bootstrap/app.php:40`).
- **Inbound webhooks:**
  - GitHub push checks an HMAC with `hash_equals` (`GitHubWebhookController.php:30-36`) and records rejected calls.
  - Stripe goes through Cashier's signed webhook.
- **Shell safety:**
  - Values are quoted with `Shell::quote` / `escapeshellarg` (72 call sites). No interpolated `run("…$x")` was found.
  - The file manager resolves real paths with `readlink -m`, jails them to fixed roots and protects Upentra's own folders (`Servers/Tools/FileManager.php`).
  - SSH host keys are pinned (`PhpseclibSshService.php:228`).
- **Marketplace:** `ComposeValidator` is an allowlist. It rejects unknown keys and host-path mounts, and allows only one published port, `127.0.0.1:{{UPENTRA_PORT}}:<web>`.
- **Secrets at rest:** SSH private keys, provider credentials, Git tokens, env vars, DB user passwords, backup and notification credentials, and marketplace admin logins all use `encrypted` / `encrypted:array` casts.
- **Tokens:**
  - BYO install tokens are hashed, single-use and expire (`findByToken`).
  - Agent tokens are hashed and compared with `hash_equals`.
  - API tokens carry abilities and an optional expiry.
- **Accounts:**
  - Production passwords must be 12+ characters, mixed case, with a number and symbol, and not found in a breach (`AppServiceProvider.php:89`).
  - Passkeys and 2FA are available.
  - Routes carry throttles.
- **Headers:** HSTS, `X-Frame-Options: DENY`, nosniff, COOP, Referrer-Policy, Permissions-Policy and no-store (`SecurityHeaders.php`).

### P0 — fix before more customers onboard

**Status: done on 2026-12-04.**

- Symfony is now 8.2.0, and `composer audit` is clean.
- `WebhookUrl` checks addresses when a channel is saved and again before each send. Sends don't follow redirects. Backup S3 endpoints already go through `EndpointGuard`.
- Trusted proxies are configured in `config/trustedproxy.php` (`TRUSTED_PROXIES`).
- `/admin` now requires 2FA or a passkey.
- Teams have a "Require two-factor" setting, enforced by `RequireTeamTwoFactor` on web and API routes.

| # | Finding | Evidence | Fix | Size |
|---|---|---|---|---|
| 1 | **7 known advisories in Symfony packages** (http-kernel, mailer ×2, routing ×2, serializer ×2). One is "UrlGenerator lets host placeholder values send generated URLs to another host". | `composer audit` on 2026-12-04 | `composer update "symfony/*" --with-dependencies`, run the full test suite, deploy. Add `composer audit` to CI (see #12). | S |
| 2 | **Blind SSRF through notification webhooks.** Slack and Discord URLs are validated only as `url`. The panel then POSTs to them from its own network, so a team admin could make it call `169.254.169.254`, `127.0.0.1:6379` or internal hosts. | `Teams/NotificationController.php:109`, `Notifications/Services/Notifier.php:135-138` | Require `https`. Allow only `hooks.slack.com`, `discord.com` and `discordapp.com` (plus `api.telegram.org`, which is already fixed). Resolve the host and refuse private, loopback and link-local addresses. Send with redirects off (`withoutRedirecting()`). Apply the same guard to every user-supplied URL the panel fetches, including custom S3 endpoints in backup destinations. | S |
| 3 | **Proxy IPs aren't trusted.** `bootstrap/app.php` never calls `trustProxies`. Behind Cloudflare or a load balancer, `request()->ip()` is the proxy's address, which breaks the team IP allowlist, per-IP login throttles, the WAF and audit IPs. | `bootstrap/app.php` (no `trustProxies`) | `$middleware->trustProxies(at: env('TRUSTED_PROXIES'))`. Document setting `TRUSTED_PROXIES` to `127.0.0.1` (Nginx on the same box) or to Cloudflare's published ranges. Never use `*` on a host reachable directly. First confirm how app.upentra.com is fronted. | S |
| 4 | **Super admins aren't required to use 2FA.** `EnsureSuperAdmin` only checks `is_super_admin`, so one stolen password controls every team, provider token and server. | `Http/Middleware/EnsureSuperAdmin.php:18` | Block `/admin` until the user has confirmed 2FA or a passkey, redirecting to the security settings page. Add a team setting, "Require 2FA for members", enforced in middleware. | M |

### P1 — next two to three weeks

**Status: #5–#10 done on 2026-12-04** (57099dd, b9119a6, 991898f, fb114ba; review fixes ee09c6f). CSP ships report-only: set `CSP_MODE=enforce` after a clean week of `/csp-report` logs.

| # | Finding | Evidence | Fix | Size |
|---|---|---|---|---|
| 5 | **No Content-Security-Policy on the panel.** XSS anywhere in the UI could read API responses and act as the user. | `SecurityHeaders.php` sets no CSP | Nonce-based CSP (`script-src 'self' 'nonce-…'`, Vite `@vite` with nonce, `connect-src` for Reverb `wss:`). Ship it as `Report-Only` for a week, then enforce. | M |
| 6 | **Root-level tools need step-up authentication.** The interactive terminal, file writes, the one-shot console and server destroy only require the `manage` permission and a live session. A hijacked session gives root on every server. | `TerminalSessionController.php:34`, `ServerToolsController.php:66,200` | Ask for the password again (`password.confirm`, 15 min) before opening a terminal, writing files or destroying anything. Add a team toggle to turn the web terminal off. Store terminal session metadata (who, when, server, duration) in the audit log. | M |
| 7 | **One key protects every secret.** All encrypted columns depend on `APP_KEY`, and there's no rotation runbook. | casts listed above | Document `APP_PREVIOUS_KEYS`. Add an `upentra:reencrypt-secrets` command that re-saves every encrypted column under the new key. Longer term, consider a separate key or KMS for SSH private keys. | M |
| 8 | **Session hardening for production.** `.env.example` ships `SESSION_ENCRYPT=false`. | `.env.example:32`, `config/session.php` | Set `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true` in the production docs and the installer. Shorten idle lifetime for super admins. | S |
| 9 | **GitHub webhook replay.** A captured, validly signed push can be replayed to trigger deploys. | `GitHubWebhookController.php` | Store `X-GitHub-Delivery` IDs for 24 h and ignore repeats. | S |
| 10 | **Production config guard.** Nothing stops a deploy with `APP_DEBUG=true` or a missing `TRUSTED_PROXIES`. | `.env.example` defaults | Add a health check on the admin Health page that fails when `APP_DEBUG` is on in production, when the HTTPS or secure-cookie settings are missing, or when the queue / Horizon dashboards aren't gated. Have `deploy.sh` warn as well. | S |

### P2 — ongoing

| # | Item | Fix |
|---|---|---|
| 11 | Dependency and secret hygiene | Dependabot (composer, pnpm, GitHub Actions) and GitHub secret scanning or push protection. |
| 12 | Security CI | A GitHub Actions workflow running `composer audit`, `pnpm audit --prod`, Larastan and Pest on every PR. Make audit failures block merges. |
| 13 | Disclosure | Add `/.well-known/security.txt` and a short vulnerability disclosure policy. |
| 14 | Backups | Turn archive encryption on by default for new schedules. Run a monthly automated restore test. |
| 15 | External review | Get a third-party penetration test before a public launch or paid marketing. Focus areas: tenancy, terminal, file manager, marketplace compose and billing webhooks. |

---

## Part B — Next features

Ranked by value to customers and how much they unblock. The first three come from problems found while building recently.

| # | Feature | Why now | Scope | Size |
|---|---|---|---|---|
| 1 | **Finish and ship the pending marketplace work** | The WooCommerce, Bagisto, Saleor, nopCommerce and Modrix Commerce templates and their tests are uncommitted. Modrix's image isn't published yet, and four marketplace tests fail until the template lists are updated. | Publish the Modrix image. Update `SeededTemplatesTest` and `AdminLoginTest`. Smoke-test each template on a real server. Commit. | S |
| 2 | **Template updates reach existing installs** (done 2026-12-05) | Deploy sync never changes an existing template; Corteza needed a one-off migration. Existing installs also keep their old compose, so the Corteza fix needed a reinstall. | Give each template file a version. When the file is newer and an admin hasn't edited the template, update it on deploy; when they have, show "Update available" in Admin → Templates. Add a per-install **Re-apply template** action that re-renders the compose with the same variables, keeps volumes and redeploys. | M |
| 3 | **Nightly marketplace smoke tests** (done 2026-12-05) | Templates break when upstream images change (Corteza, ERPNext, Frappe CRM all needed fixes). | A scheduled job installs each template on a dedicated test server, waits for `ready_path`, signs in with the generated admin login, then tears it down. Failures go to super admins. | M |
| 4 | **Uptime checks and a public status page** | Monitoring today is agent-based from inside the server; nothing checks what customers actually see. | Per-app HTTP checks from the panel (interval, expected status and keyword, SSL expiry), wired into the existing alert center. An optional public status page per team at `status.<domain>` or `/status/<team>`. | M |
| 5 | **Preview environments for pull requests** | GitHub sign-in and the repository connection are done, and this is the next thing developer teams expect. | When a PR opens, deploy the branch to `pr-<n>.<app>.<free domain>` on the same server; destroy it when the PR closes. Comment the URL on the PR. Limit the count per plan. | L |
| 6 | **Team SSO (OIDC/SAML) and enforced 2FA** | Business plans need it, and it pairs with P0 #4. | Okta, Azure AD and Google Workspace via OIDC first; SAML later. Domain-verified auto-join. Plan-gated. | L |
| 7 | **Stored, searchable logs** | Logs are live tails only (no stored log table), so there's nothing to search after an incident. | Ship nginx, app and container logs from the agent to a capped store (ClickHouse or Loki later; start with a capped table). Search and filter by level and time. Retention per plan. | L |
| 8 | **Onboarding checklist** | The new "Add your first server" page helps step 1 only. | A dashboard checklist: add server → deploy an app or install from the Marketplace → add a domain → set up backups → invite the team. | S |
| 9 | **CLI and Terraform provider** | API v1 is hardened (phase 5c) and nothing consumes it yet. | `upentra` CLI (login with an API token, deploy, logs, env) and a Terraform provider for servers, apps and domains. | L |
| 10 | **Server capacity guidance** | The low-memory fix (`db60090`) stops false disconnects; the next step is preventing low-memory installs. | Create swap on provisioning when RAM is under 2 GB. Before an install, warn when `min_ram_mb` doesn't fit and offer a resize (managed and provider servers). | M |

Later: load balancers and multiple app servers, managed Redis, object storage buckets, per-region
replicas, invoices with tax handling and credit balances.

---

## Suggested sequence

1. **Week 1:** P0 #1–#4, plus feature #1.
2. **Week 2:** P1 #5–#6 and #9, plus feature #2.
3. **Week 3:** P1 #7, #8 and #10, plus feature #3. Set up security CI (#12).
4. **After that:** features #4 → #8 → #5 → #10, then #6, #7 and #9 as plan tiers need them. Book the external penetration test (#15) before a public launch.

Each item follows the usual loop: plan → TDD → review → browser check → commit.
