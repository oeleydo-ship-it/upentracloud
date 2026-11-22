# Phase 3 review — outcome

A fresh whole-phase review of the marketplace (a07e67a..72ea781) found no critical issues. The fix pass is in 56db085, each fix with a test that failed first.

## Fixed

- **I1 — Compose project names could collide.** A marketplace app could share another app's compose project, and deleting it could wipe that app's volumes.
  - Projects are now `{slug}-app` for marketplace apps and `{slug}-blue` / `{slug}-green` for Git apps, so the names can never coincide.
- **I2 — Deleted apps' slugs were reused.**
  - Slugs of deleted apps are never reused on the same server.
  - Leftover volumes from an incomplete clean-up can no longer be picked up by a new install.
- **I3 — The template safety check had bypasses.** `ComposeValidator` is now allow-list based. Settings it now refuses include:
  - volume `driver_opts` binds and external volumes or networks;
  - host, `macvlan` and `ipvlan` networks;
  - `use_api_socket`, `device_cgroup_rules`, `gpus` and `deploy`;
  - `uts`, `cgroup` and `runtime`;
  - lifecycle hooks.
- **I4 — A value ending in `\` broke the compose `.env`.** It is now refused at install and at deploy. Confirmed with `docker compose config`.
- **I5 — The delete warning didn't mention data.** Deleting a marketplace app now warns that its databases and uploaded files are deleted.
- **I6 — Penpot's frontend couldn't reach its backend.** Services now use the names the frontend expects, and the backend and exporter addresses are set explicitly.
- **I7 — Invoice Ninja had no web server.** Its image is php-fpm only, so the template now runs nginx in front of it with an inline config.
- **M2 (promoted) — Re-seeding overwrote admin changes.**
  - The seeder only adds missing templates and validates them.
  - Admin edits and retirements survive re-seeding.

## Deferred minors

- **M1 — Type changes are still accepted.** A marketplace app's type can still be changed through the settings endpoint; the page hides the field.
- **M2 — `UPENTRA_URL`/`UPENTRA_DOMAIN` keep the free address.** They don't follow a custom domain; the customer updates the variable and redeploys.
- **M3 — The memory check is loose.**
  - Unknown memory (bring-your-own servers with no metrics yet) passes.
  - It compares total memory, ignoring other installs.
- **M4 — Readiness reads the live template.** The readiness timeout comes from the current template, not the install snapshot.
- **M5 — ERPNext password handling.**
  - The admin password is passed on a command line inside its container.
  - Editing it after install has no effect.
- **M6 — Icon addresses load outside images.** Admin-set icon addresses can load external images in customers' browsers.
- **M7 — Appsmith's custom domain setting.** `APPSMITH_CUSTOM_DOMAIN` may make Appsmith's built-in Caddy request its own certificate.
- **M8 — No CI check for image tags.** Add a check that pinned image tags exist (they were verified once through the Docker Hub API).
- **M9 — Failed-start logs.** The logs in a failed start's deploy output can include secrets that an app prints.

## Still unverified

No marketplace app has been started on a real server: the test server has no Docker. Only `docker compose config` and simulated deploys cover them.
