# Installing on cPanel (shared hosting)

Upentra can run on shared hosting with cPanel. There's no SSH, Composer or Node needed: you upload a
ready-built zip and a browser wizard does the rest.

> **Read the limits first.** Upentra manages servers over SSH. Many shared hosts block outgoing
> connections to port 22, and none of them run Redis, WebSockets (Reverb) or long-running workers. On
> shared hosting you get the control panel, but live updates, the interactive terminal and Horizon are
> unavailable, and provisioning only works if your host allows outgoing SSH. Ask your host, or use a
> VPS with [zero-downtime deploys](zero-downtime.md) for production.

## 1. Get the release zip

Download `upentra-<version>.zip` from the GitHub release, or build it yourself on any machine with PHP,
Composer, Node and pnpm:

```bash
bash bin/build-release            # writes dist/upentra-<version>.zip
```

The zip contains `vendor/` and the built assets in `public/build/`, and no `.env`.

## 2. Upload

**Option A — recommended: point the domain at `public/`**

1. cPanel → **File Manager**: upload the zip to your home folder (not `public_html`) and extract it, giving
   `/home/<user>/upentra`.
2. cPanel → **Domains** → your domain or subdomain → **Manage** → set **Document Root** to
   `upentra/public`.

Only `public/` is served; `.env`, `vendor/` and `storage/` are out of reach of the web.

**Option B — the host can't change the document root**

Extract the zip so its contents sit directly in `public_html` (`public_html/artisan`,
`public_html/public/…`). The root `.htaccess` that ships with Upentra sends every request into
`public/`, so `.env` and the code are never served. This needs Apache `mod_rewrite` (LiteSpeed is
fine). Option A is still safer: if `.htaccess` stops being read, your files are exposed.

## 3. PHP version and extensions

cPanel → **Select PHP Version** (CloudLinux) or **MultiPHP Manager**: choose **PHP 8.3 or newer** for the
domain and enable `bcmath, ctype, curl, dom, fileinfo, intl, mbstring, openssl, pdo_mysql, tokenizer,
xml, zip` (and `gd`). The wizard checks all of these.

## 4. Database

cPanel → **MySQL® Databases**:

1. create a database (e.g. `cpuser_upentra`),
2. create a user with a strong password,
3. add the user to the database with **ALL PRIVILEGES**.

## 5. Run the setup wizard

Open your domain. Every page sends you to **`/install`**:

1. **Server & database** — shows the requirements check, then asks for the database host (usually
   `localhost`), port, name, user and password. It tests the connection and writes `.env` with a new
   `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, and shared-hosting drivers
   (`SESSION_DRIVER=file`, `CACHE_STORE=file`, `QUEUE_CONNECTION=database`, `BROADCAST_CONNECTION=log`).
   Sessions are encrypted (`SESSION_ENCRYPT=true`), and their cookie is HTTPS-only
   (`SESSION_SECURE_COOKIE=true`) when you open the wizard over `https://`. If you installed over
   plain HTTP, set `SESSION_SECURE_COOKIE=true` in `.env` once SSL is on.
   It never overwrites an existing `.env`.
2. **Create tables** — runs the migrations from the browser.
3. **Super admin** — your app name, name, email (this is your username for signing in) and password.

You're signed in and taken to the dashboard. `/install` now returns 404 for good.

> Finish the wizard right after uploading: until it's done, whoever opens the site first can set it up.

To change mail settings and other options later, edit `.env` in File Manager (it's in the folder that
holds `artisan`). Set `MAIL_MAILER=smtp` and the `MAIL_*` values from cPanel → **Email Accounts** →
**Connect Devices**.

## 6. Cron: scheduler and queue

cPanel → **Cron Jobs**. Find the PHP binary path in **Select PHP Version** or ask your host
(often `/usr/local/bin/php` or `/opt/cpanel/ea-php84/root/usr/bin/php`). Add two jobs, both
**Once Per Minute** (`* * * * *`), replacing `<user>` and the PHP path:

Scheduler:

```
cd /home/<user>/upentra && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Queue worker (there's no Supervisor on shared hosting, so cron starts a worker that exits when the queue
is empty; `flock` keeps it to one at a time):

```
cd /home/<user>/upentra && flock -n storage/queue.lock /usr/local/bin/php artisan queue:work database --queue=provisioning,deployments,ssh,metrics,billing,notifications,default --stop-when-empty --max-time=55 --tries=3 >> /dev/null 2>&1
```

If your host has no `flock`, drop the `flock -n storage/queue.lock` part.

## Updating

1. Download or build the new zip.
2. Back up the database (cPanel → **Backup**) and your `.env`.
3. Upload and extract over the old files, **keeping your `.env` and `storage/` folder**.
4. Run the migrations: cPanel → **Terminal** (if available) `cd ~/upentra && php artisan migrate --force &&
   php artisan optimize:clear`, or add a one-off cron job with the same command. Migrating also adds any
   new marketplace apps; `php artisan upentra:sync-templates` does just that step and lists what it added.

## Troubleshooting

- **500 error right after upload** — check `storage/logs/laravel.log`; make sure `storage/` and
  `bootstrap/cache/` are writable (permissions 755 for folders, 644 for files).
- **"Can't reach the database"** — check the `DB_*` values in `.env`. Set `APP_DEBUG=true` temporarily to
  see the driver's error on the wizard page, then set it back to `false`.
- **Migrations time out** — run them from cPanel → Terminal: `php artisan migrate --force`, then reload
  `/install`.
- **Images/uploads 404** — some hosts block symlinks. Run `php artisan storage:link`, or ask the host to
  allow `FollowSymLinks`.
