# Phase 2 review — outcome

A fresh whole-branch review of phase 2 (33db5e2..1df6723). The product owner deferred the fix pass on 2026-11-22 to start phase 3, then asked for it on 2026-11-23 after phase 4. Each fix below came with a test that failed first.

## Fixed

- **C1 — `http2 on;` broke every app with a certificate** (fixed in 964b5c3).
  - Ubuntu 24.04 ships nginx 1.24, which needs `listen 443 ssl http2;`. Verified on nginx 1.24.
- **C2 — A deploy waited for its app's lock inside the job.**
  - It held a shared deploy worker for up to an hour, and the wait ate into the job's timeout.
  - The job now takes the lock without waiting. If another deploy of the app is running, it goes back on the queue every 15 s, until it has waited `deployments.lock_wait`.
  - Any real exception still fails it at once (`maxExceptions = 1`).
- **I1 — Deleting an app didn't stop a running deploy.**
  - The deploy now stops before its next stage once the app is deleted.
  - Removing the app from the server is a queued job that takes the app's deploy lock, so a deploy can't re-create the site or processes afterwards.
- **I2 — An unverified hostname blocked its real owner forever.**
  - Only verified domains are exclusive. A new claim replaces another app's unverified one, and the replacement is recorded in the audit log.
- **I3 — Deleting a server left its apps' DNS records behind.**
  - A server with apps can't be deleted. Deleting each app removes its free address's DNS record.
- **I4 — php-fpm couldn't write Laravel storage or the bootstrap cache.**
  - Both are now group `www-data`, group-writable and setgid.
  - The Laravel scripts and Supervisor workers use `umask 002`, so files they create stay writable by php-fpm.
- **I5 — One env file format didn't fit every runtime.** Four formats are now written:

  | App type | File | Format |
  | --- | --- | --- |
  | Laravel | `.env` | phpdotenv, escaped |
  | Node | `.env.node` | dotenv; each value quoted with a character it doesn't contain |
  | Docker | `.env.docker` | `docker run --env-file`, literal |
  | Compose | `.env.compose` | `docker compose --env-file`, single-quoted |

  - A value a Node or Docker app's format can't hold stops the deploy with the variable's name, instead of starting the app without it.
- **I6 — Compose files with a fixed host port failed from the second deploy on.**
  - The web port must be published as `${PORT}`. This is checked before starting, with a clear message.
- **I7 — The health check gave up after about 6 s.**
  - It now waits up to 60 s for the app to answer, then makes its three tries.
- **I8 — `active_color` was saved only when the deploy completed.**
  - It is saved right after traffic switches to the new color.
- **I9 — An SSH drop during the PHP or static health check skipped the rollback.**
  - The rollback is still attempted (best-effort) before the deploy fails.

- **I10 — Let's Encrypt limits would cap new apps.** Every free address had its own certificate, and Let's Encrypt allows about 50 new certificates per registered domain per week.
  - **Decision (product owner, 2026-11-23): free addresses go through the Cloudflare proxy.** A shared wildcard certificate was rejected: its key would sit on every customer server, where customers have root, and browsers trust it for every free address.
  - **What browsers see:** Cloudflare's edge certificate covers every free address. Their DNS records are created proxied.
  - **What servers use:** a Cloudflare origin certificate for the platform domain, which only Cloudflare trusts. It is issued once by Upentra, stored with the key encrypted, and installed with each site (key `0600 root`). The zone is set to Full (strict).
  - **Custom domains** still get Let's Encrypt certificates.
  - **Switching over:** `php artisan domains:use-cloudflare-proxy` gets the origin certificate and moves existing free addresses behind the proxy. It is safe to run again.
  - **Cloudflare token permissions:** Zone DNS Edit, Zone Settings Edit, and SSL and Certificates Edit.
  - **Not yet done:**
    - nginx doesn't restore visitors' real IPs from `CF-Connecting-IP` (app logs show Cloudflare's addresses).
    - Free-address traffic is subject to the Cloudflare plan's request-size and timeout limits.
    - Not tried against a real Cloudflare account: the API calls are tested with recorded responses only.

## Minor (deferred)

- **M1 — GitHub clean-up uses the wrong account.** Deleting an app removes the GitHub key and webhook through the deleting user's connection; store the creator's account on the app instead.
- **M2 — The webhook reveals and replays.** It answers 404 for unknown apps and 401 for known ones, and doesn't de-duplicate `X-GitHub-Delivery`.
- **M3 — Slow calls inside a lock.** `CreateApplication` makes the GitHub and Cloudflare HTTP calls while holding the server row lock.
- **M4 — Changing the type leaves the old process running.** Switching away from a proxied type keeps its pm2 process or container (and ports) alive.
- **M5 — Run `switch-upstream` as root.** Today it runs as `upentra` with sudo.
- **M6 — Leftovers on partial failure.**
  - A failed `prepare` leaves the uploaded env files in `/root/.upentra/uploads`.
  - A failed `switch-upstream` leaves the new color running.
- **Sudo** — `upentra` has `NOPASSWD:ALL` (from phase 1) and is in the `docker` group.
  - Before general availability, run app processes and builds as a separate unprivileged user.
  - Then narrow sudo to `nginx -t`, `systemctl reload nginx` and `systemctl reload php8.4-fpm`.
