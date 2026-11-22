# Phase 2 review — open findings

Fresh whole-branch review of phase 2 (33db5e2..1df6723). The product owner deferred the fix pass on 2026-11-22 ("later") to start phase 3. Every Critical and Important item below must be fixed with a failing test first before real customers deploy.

## Critical

- **C1 — FIXED (`listen 443 ssl http2;`, verified on nginx 1.24).** `http2 on;` broke every app once it had a certificate.
  - Ubuntu 24.04 ships nginx 1.24, and `http2 on` needs 1.25.1 or later.
  - The free platform address gets a certificate after the first deploy, so the next `install-site` fails `nginx -t` and every later deploy fails.
  - Fix: `listen 443 ssl http2;` in `NginxSite`, plus a real nginx 1.24 check.
- **C2 — `RunDeployment` waits for the per-app lock inside the job** (`block(3600)`).
  - Queued deploys of one app tie up the shared long-queue workers, stalling every customer's deploys.
  - The wait also eats into the job timeout, so the job can be killed mid-deploy. The lock then stays held until it expires.
  - Fix: if the lock is taken, `release()` the job with a delay (with `retryUntil` and `maxExceptions = 1`) instead of waiting.

## Important

- **I1 — Deleting an app doesn't stop a running deploy.**
  - The deploy keeps going and can re-create the nginx site or pm2 processes after `remove-app` ran.
  - Fix: queue server clean-up as a job that takes the deploy lock, and check `trashed()` before each stage.
- **I2 — An unverified custom hostname blocks its real owner forever.**
  - Fix: let a new claim replace another app's unverified claim; only verified domains are exclusive.
- **I3 — Deleting a server leaves its apps' platform A records in Cloudflare.**
  - Once the provider reassigns the IP, someone else can take over those addresses.
  - Fix: refuse to delete a server while it has apps (or delete them, including DNS).
- **I4 — php-fpm (`www-data`) can't write to Laravel `shared/storage` or `bootstrap/cache`.**
  - Fix: group `www-data`, setgid and g+w on those folders, and `umask 002` in the Laravel scripts.
- **I5 — Env file format is wrong for Docker and Node apps.**
  - `docker run --env-file` reads the escaped, quoted `.env` literally.
  - Compose apps get no `.env` at all.
  - Node `dotenv` keeps `\$` escapes.
  - Fix: render the env file per app type.
- **I6 — Compose files with fixed host ports fail from the second deploy on.**
  - Fix: require `${PORT}` and check for it.
- **I7 — The health check gives up after about 6 s.**
  - pm2 and compose cold starts often take longer.
  - Fix: wait up to about 60 s for the port to answer, then do the HTTP tries.
- **I8 — `active_color` is only saved when the deploy completes.**
  - If the job dies after the upstream switch, the next deploy treats the live color as idle and stops it.
  - Fix: save it right after `switch-upstream`.
- **I9 — An SSH drop during the PHP/static health check skips the rollback.**
  - Fix: roll back best-effort, then rethrow.
- **I10 — Let's Encrypt limits will cap new apps.**
  - Every app's free address gets its own certificate under one registered domain.
  - Fix: a wildcard certificate via Cloudflare DNS-01, or a Public Suffix List entry. This is a product decision.

## Minor (deferred)

- **M1 — GitHub clean-up uses the wrong account.** Deleting an app removes the GitHub key and webhook through the deleting user's connection; store the creator's account on the app instead.
- **M2 — The webhook reveals and replays.** It answers 404 for unknown apps and 401 for known ones, and doesn't de-duplicate `X-GitHub-Delivery`.
- **M3 — Slow calls inside a lock.** `CreateApplication` makes the GitHub and Cloudflare HTTP calls while holding the server row lock.
- **M4 — Changing the type leaves the old process running.** Switching away from a proxied type keeps its pm2 process or container (and ports) alive.
- **M5 — Run `switch-upstream` as root.** Today it runs as `upentra` with sudo.
- **M6 — Leftovers on partial failure.**
  - A failed `prepare` leaves the uploaded `.env` in `/root/.upentra/uploads`.
  - A failed `switch-upstream` leaves the new color running.
- **Sudo** — `upentra` has `NOPASSWD:ALL` (from phase 1) and is in the `docker` group.
  - Before general availability, run app processes and builds as a separate unprivileged user.
  - Then narrow sudo to `nginx -t`, `systemctl reload nginx` and `systemctl reload php8.4-fpm`.
