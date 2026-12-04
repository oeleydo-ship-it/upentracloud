# Zero-downtime deploys from git

This is how to run Upentra itself on a VPS and ship every `git push` without downtime, the way Ploi,
Forge/Envoyer and Laravel Cloud do it. The script is [`deploy/deploy.sh`](../../deploy/deploy.sh).

## How it works

```
/home/upentra/upentra/
├── repo/                    bare mirror of your git repository (fetched each deploy)
├── releases/
│   ├── 20261201120000/      older release (kept for rollback)
│   └── 20261201130000/      newest release
├── shared/
│   ├── .env                 lives across releases
│   └── storage/             logs, sessions, uploads, install marker
└── current -> releases/20261201130000
```

Each deploy:

1. clones the branch into a new `releases/<timestamp>` folder,
2. links `shared/.env` and `shared/storage` into it,
3. runs `composer install --no-dev`, builds the assets (`pnpm`/`npm`), then deletes `node_modules`,
4. runs `php artisan migrate --force`, `php artisan upentra:sync-templates` (adds new marketplace apps from
   `database/templates`; `migrate` does this too) and `php artisan optimize`, **while the old release is still live**,
5. swaps `current` to the new release atomically (`ln -sfn` + `mv -T`),
6. restarts queue workers, Horizon and Reverb, optionally reloads PHP-FPM, and checks `HEALTHCHECK_URL`
   (rolls back if it fails),
7. deletes all but the newest `KEEP_RELEASES` releases (default 5).

If any step before the swap fails, the half-built release is deleted and the live site is untouched.
Only one deploy runs at a time (`flock`).

> Migrations run before the swap, so the old code briefly runs against the new schema. Write
> migrations that the previous release can live with (add columns before using them, drop them a
> release later).

## First-time server setup

Ubuntu 24.04 with Nginx, PHP 8.4-FPM, MySQL or PostgreSQL, Redis, Node 22 + pnpm, Composer and
Supervisor. (Ploi / Forge provision all of this for you.)

```bash
sudo mkdir -p /home/upentra/upentra/shared && sudo chown -R upentra: /home/upentra/upentra
cd /home/upentra/upentra/shared
curl -o .env https://raw.githubusercontent.com/<you>/<repo>/main/.env.example   # or copy it in
php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"                 # paste as APP_KEY
nano .env   # APP_ENV=production, APP_DEBUG=false, APP_URL, DB_*, REDIS_*, MAIL_*, REVERB_*
```

**Live updates (Reverb).** The browser connects to Reverb through Nginx on the panel's own HTTPS
address, while the app talks to Reverb directly. The `VITE_*` values are baked into the assets when they
are built, so set them before deploying (changing them later needs a new deploy):

```dotenv
REVERB_APP_ID=upentra
REVERB_APP_KEY=<random string>          # e.g. openssl rand -hex 16
REVERB_APP_SECRET=<random string>
REVERB_HOST=127.0.0.1                   # how the app reaches Reverb
REVERB_PORT=8081
REVERB_SCHEME=http
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8081
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST=panel.example.com      # how browsers reach Reverb: your panel's domain
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
```

and proxy WebSockets to it in the Nginx site. Match `/app/` **with the trailing slash**: a bare
`location /app` is a prefix match that also catches the panel's own `/apps` pages and hands them to
Reverb, which answers "Not found.". `deploy.sh` repairs an old bare `location /app {` by itself on each
deploy: it rewrites it, runs `nginx -t`, reloads, and puts the old file back if anything fails. That
needs passwordless `sudo` for the deploy user (otherwise it only warns); set `NGINX_FIX=0` to turn it off.

Reverb is optional. Without the `REVERB_*`/`VITE_REVERB_*` values the panel still works: pages poll
for changes instead of updating live, and the web terminal is off.

```nginx
location ^~ /app/ {
    proxy_pass http://127.0.0.1:8081;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header Host $host;
}
```

Without `VITE_REVERB_APP_KEY` the panel still works, but pages poll for changes instead of updating
live and the web terminal is off; the deploy script warns about it.

The deploy user needs read access to the repository (a deploy key in GitHub → Settings → Deploy keys).

First deploy:

```bash
DEPLOY_PATH=/home/upentra/upentra \
DEPLOY_REPO=git@github.com:<you>/<repo>.git \
DEPLOY_BRANCH=main \
bash deploy/deploy.sh          # run from a checkout, or copy deploy.sh to the server
```

Then:

- **Nginx** `root /home/upentra/upentra/current/public;` (Nginx resolves the symlink per request).
  Use `fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;` and
  `fastcgi_param DOCUMENT_ROOT $realpath_root;` so PHP-FPM and opcache see the real release path
  after a swap.
- **Scheduler** (crontab of the deploy user):
  `* * * * * cd /home/upentra/upentra/current && php artisan schedule:run >> /dev/null 2>&1`
- **Supervisor** programs pointing at `current`:
  `php /home/upentra/upentra/current/artisan horizon` and
  `php /home/upentra/upentra/current/artisan reverb:start`.
  The deploy script sends `horizon:terminate` / `reverb:restart`; Supervisor starts them again from
  the new release.
- **Proxies in front of the panel.** With Nginx and PHP-FPM alone, leave `TRUSTED_PROXIES` empty: PHP
  already sees the visitor's address. Behind Cloudflare, a load balancer or an Nginx `proxy_pass`,
  set `TRUSTED_PROXIES` in `.env` to that proxy's addresses, comma separated, CIDR allowed
  (Cloudflare's ranges are at <https://www.cloudflare.com/ips/>; `127.0.0.1` for a proxy on the same
  box). Otherwise every visitor looks like the proxy, which breaks the team IP allowlist, login
  throttles, the firewall and audit IPs. Use `*` only if the panel can't be reached except through
  the proxy; on a directly reachable host it lets anyone fake their address.
- **Production session settings.** Set `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true` (the
  panel must be served over HTTPS). Super admins are signed out after 30 minutes without activity;
  change that with `SUPER_ADMIN_IDLE_MINUTES`. The deploy script warns when these settings,
  or `APP_DEBUG` look unsafe, and **Admin → Health** shows the same check.
- **Content-Security-Policy.** The panel sends a nonce-based policy. It starts in report-only mode
  (`CSP_MODE=report-only`): browsers report violations without blocking anything, and they're logged
  as `CSP violation` in `storage/logs`. After a week with no unexpected violations, set
  `CSP_MODE=enforce` and reload PHP-FPM. If the browser reaches Reverb at an address other than
  `VITE_REVERB_HOST`, add it to `CSP_CONNECT_SRC` (comma-separated). `CSP_MODE=off` removes the
  header, for troubleshooting only.
- Open the site: the first visit goes to **`/install`**, where you name the app and create the super
  admin. After that `/install` is gone for good.

Settings the script reads: `DEPLOY_PATH`, `DEPLOY_REPO`, `DEPLOY_BRANCH`, `DEPLOY_COMMIT`,
`KEEP_RELEASES`, `PHP_BIN`, `COMPOSER_BIN`, `NODE_PM`, `SKIP_ASSETS`, `SKIP_MIGRATE`,
`PHP_FPM_SERVICE` (e.g. `php8.4-fpm`, needs passwordless `sudo systemctl reload`) and `HEALTHCHECK_URL`
(e.g. `https://panel.example.com/up`).

## Marketplace updates and smoke tests

Every deploy brings the marketplace in line with the files in `database/templates`:

- A **new file** adds its template.
- A **changed file** updates its template, unless a super admin has created or edited that
  template in **Admin → Templates**. An edited template is held and shows **Update available**; open it and
  choose **Apply file update** to replace the edits with the file.
- **Existing installs never change on their own.** Their owners choose **Re-apply template** on
  the app's settings tab (or **Apply updates** when a newer version is out). That re-renders the
  compose from the current template with the app's own values and redeploys; data volumes and
  environment variables are kept, and new variables are generated or take their default. A new
  required variable without a default must be set in the app's environment first.

The **nightly smoke test** installs every listed template on one server, waits for its deploy,
checks that its sign-in page answers, then removes it. Super admins get one email when any
template fails, and **Admin → Templates** shows each template's last result. To turn it on, set
`MARKETPLACE_SMOKE_SERVER` in `.env` to the ULID of a server that runs nothing else, in a team on a
plan with unlimited deploys. It runs at 02:30 through the scheduler; run it now with
`php artisan upentra:smoke-templates` (add `--template=ghost` to test one template).

## Rolling back

```bash
DEPLOY_PATH=/home/upentra/upentra bash /home/upentra/upentra/current/deploy/deploy.sh --rollback
```

This points `current` at the previous release and restarts workers. It does **not** undo migrations.

## Deploying on push

### Ploi

Ploi has zero-downtime deployments built in: Site → Settings → enable **Zero downtime deployment**, and use
this deploy script (Ploi provides the release folder as the working directory):

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
corepack enable && pnpm install --frozen-lockfile && pnpm run build && rm -rf node_modules
php artisan migrate --force
php artisan optimize
php artisan storage:link --force
{RELOAD_PHP_FPM}
php artisan queue:restart
php artisan horizon:terminate
php artisan reverb:restart
```

Mark `.env` and `storage` as shared (Ploi does this by default) and turn on **Quick deploy** to deploy on
every push. Alternatively point a plain Ploi/Forge site at `deploy/deploy.sh` with the variables above.

### Laravel Forge + Envoyer

Same commands as Ploi in Envoyer's deployment hooks ("After activate new release": queue/horizon/reverb
restarts). With Forge's built-in zero-downtime deployments, paste the Ploi script into the deploy script.

### Laravel Cloud

Laravel Cloud builds and swaps releases itself; no script needed.

- **Build commands:** `composer install --no-dev --optimize-autoloader` and
  `corepack enable && pnpm install --frozen-lockfile && pnpm run build`
- **Deploy commands:** `php artisan migrate --force`, `php artisan optimize`
- Add a database, a KV/Redis cache, and a queue worker cluster (`php artisan horizon` or
  `queue:work`). Reverb: use Laravel Cloud's managed WebSockets and set the `REVERB_*` variables.
- Cloud injects environment variables instead of a `.env` file; that's fine — the installer only offers
  its database step when there is neither a `.env` nor an `APP_KEY`. The first visit still goes to
  `/install` to create the super admin.
- Storage is ephemeral: point uploads at an S3-compatible bucket (`FILESYSTEM_DISK=s3`). The install lock
  also lives in the database (`install.completed_at`), so it survives redeploys.

### GitHub Actions (any VPS)

```yaml
# .github/workflows/deploy.yml
name: Deploy
on:
  push:
    branches: [main]
concurrency: deploy-production
jobs:
  deploy:
    runs-on: ubuntu-latest
    steps:
      - uses: appleboy/ssh-action@v1
        with:
          host: ${{ secrets.DEPLOY_HOST }}
          username: ${{ secrets.DEPLOY_USER }}
          key: ${{ secrets.DEPLOY_SSH_KEY }}
          script: |
            DEPLOY_PATH=/home/upentra/upentra \
            DEPLOY_BRANCH=main DEPLOY_COMMIT=${{ github.sha }} \
            HEALTHCHECK_URL=https://panel.example.com/up \
            bash /home/upentra/upentra/current/deploy/deploy.sh
```

(For the very first deploy run the script by hand, since `current/` doesn't exist yet.)
